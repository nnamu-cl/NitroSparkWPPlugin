#!/usr/bin/env bash
# End-to-end test for NitroSpark Insights against a throwaway WordPress +
# WooCommerce in docker. Upgrade and no-WooCommerce checks are in upgrade.py.
# Usage: NS_ZIP=/path/nitrospark.zip PLAYWRIGHT_DIR=/dir/with/playwright tests/e2e/run.sh [--keep]
# Prints a JSON summary to tests/e2e/out/summary.json and exits non-zero on
# any failed check. Containers and volumes are removed unless --keep.
set -euo pipefail
cd "$(dirname "$0")"
export WP_PORT="${WP_PORT:-8089}"
SITE="http://localhost:${WP_PORT}"
OUT=out; mkdir -p "$OUT"
DC="docker compose -f docker-compose.yml"
KEEP="${1:-}"
cleanup() {
  if [ $? -ne 0 ]; then $DC exec -T cli sh -c 'tail -n 25 wp-content/debug.log' || true; fi
  if [ "$KEEP" != "--keep" ]; then $DC down -v --remove-orphans >/dev/null 2>&1 || true; fi; }
trap cleanup EXIT

wp() { $DC exec -T cli php -d memory_limit=512M /usr/local/bin/wp "$@"; }

# Test-only key; random per run, never printed.
KEY="e2e-$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
echo "$KEY" > "$OUT/key"; chmod 600 "$OUT/key"
PASS="$(head -c 12 /dev/urandom | od -An -tx1 | tr -d ' \n')"

$DC up -d
for i in $(seq 1 60); do curl -fs -o /dev/null "$SITE/wp-login.php" && break; sleep 2; done

wp core install --url="$SITE" --title="NS E2E" --admin_user=admin --admin_password="$PASS" --admin_email=admin@example.test --skip-email
wp option update timezone_string UTC
wp rewrite structure '/%postname%/'
wp plugin install woocommerce --activate
# WooCommerce answers the first wp-admin request after its own activation with a
# redirect to its setup page, which silently ends the first wp plugin command.
wp plugin list > /dev/null || true
# Only log what happens from here on: WooCommerce logs errors of its own while it installs.
$DC exec -T cli sh -c ': > wp-content/debug.log'
wp plugin install /package/nitrospark.zip --activate
wp plugin is-active nitrospark
# What the Connect button offers on a shop where nothing was decided yet.
wp eval 'echo wp_json_encode(NitroSpark\Insights\Settings::connect_choices());' > "$OUT/offered.json"
wp option update woocommerce_cheque_settings '{"enabled":"yes","title":"Cheque"}' --format=json
wp option update woocommerce_coming_soon no
wp option update woocommerce_currency USD
# No mail server in the test stack: stop WooCommerce sending order emails.
for e in new_order customer_processing_order customer_completed_order customer_on_hold_order customer_refunded_order; do
  wp option update "woocommerce_${e}_settings" '{"enabled":"no"}' --format=json >/dev/null
done

# Connect the site the way the platform callback does: store the key and
# create the restricted publisher account.
wp option update nitrospark_auth_key "$KEY" >/dev/null
wp eval 'NitroSpark\Core\ServiceUser::ensure();'

wp eval-file /e2e/seed.php > "$OUT/seed.json"
POST_URL=$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["post_url"])' "$OUT/seed.json")
POST_ID=$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["post_id"])' "$OUT/seed.json")
GAMMA=$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["products"]["gamma"])' "$OUT/seed.json")

UA1='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'
UA2='Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'
BOT='Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'
HIT="$SITE/wp-json/nitrospark/v1/insights/hit"
beacon() { # ua, json, extra curl args...
  local ua="$1" body="$2"; shift 2
  curl -fsS -o /dev/null -w '%{http_code}\n' -X POST -H 'Content-Type: text/plain' -A "$ua" "$@" --data-binary "$body" "$HIT"
}

api() { curl -sS -H "X-NitroSpark-Key: $KEY" "$SITE/wp-json/nitrospark/v1/insights/$1"; }

# A new site starts with the defaults. The admin switches all of them off. Visitor events
# stay off in this test: it covers the totals that are counted without them (see events.py).
wp eval 'echo wp_json_encode(NitroSpark\Insights\Settings::get());' > "$OUT/defaults.json"
wp eval 'NitroSpark\Insights\Settings::update(["page_views"=>false,"raw_events"=>false,"sales"=>false,"order_attribution"=>false]);'

# 1. Everything is off: no script, hits are dropped, the site key cannot read sales.
api "sales" > "$OUT/sales_off.json"
curl -fsS -A "$UA1" "$POST_URL" > "$OUT/page_off.html"
beacon "$UA1" "{\"u\":\"$POST_URL\",\"r\":\"\",\"p\":$POST_ID}" > /dev/null

# 2. An administrator turns counting and sales on with the real switches.
# Linking orders to articles stays off for now.
settings() { # click ids as JSON, output folder
  node browser.mjs settings "$SITE" "{\"user\":\"admin\",\"password\":\"$PASS\",\"out\":\"$2\",\"click\":$1}"
}
settings '["ns-page-views","ns-sales"]' "$OUT/screens" > "$OUT/settings_1.json"
curl -fsS -A "$UA1" "$POST_URL" > "$OUT/page_on.html"

# Visitor 1 lands on the NitroSpark article from Google with UTM tags, then visits the shop.
beacon "$UA1" "{\"u\":\"$POST_URL?utm_source=Newsletter&utm_medium=email&utm_campaign=winter\",\"r\":\"https://www.google.com/search?q=boots\",\"p\":$POST_ID}"
beacon "$UA1" "{\"u\":\"$SITE/shop/\",\"r\":\"$POST_URL\",\"p\":0}"
# Visitor 2 on a phone from Facebook.
beacon "$UA2" "{\"u\":\"$SITE/\",\"r\":\"https://m.facebook.com/\",\"p\":0}"
# Dropped: bot, Do Not Track, Global Privacy Control, another site's URL, garbage.
beacon "$BOT" "{\"u\":\"$SITE/\",\"r\":\"\",\"p\":0}"
beacon "$UA1" "{\"u\":\"$SITE/dnt/\",\"r\":\"\",\"p\":0}" -H 'DNT: 1'
beacon "$UA1" "{\"u\":\"$SITE/gpc/\",\"r\":\"\",\"p\":0}" -H 'Sec-GPC: 1'
beacon "$UA1" '{"u":"https://evil.example/","r":"","p":0}'
beacon "$UA1" 'not json'

# Visitor 1 buys 1 x Gamma Sock (5.00) through the WooCommerce Store API checkout.
checkout() { # prints the order id
  local hdrs="$OUT/h.txt" ct nonce
  curl -fsS -D "$hdrs" -o /dev/null -A "$UA1" "$SITE/wp-json/wc/store/v1/cart"
  ct=$(grep -i '^cart-token:' "$hdrs" | cut -d' ' -f2 | tr -d '\r')
  nonce=$(grep -i '^nonce:' "$hdrs" | cut -d' ' -f2 | tr -d '\r')
  curl -fsS -o /dev/null -A "$UA1" -H "Cart-Token: $ct" -H "Nonce: $nonce" -H 'Content-Type: application/json' \
    -d "{\"id\":$GAMMA,\"quantity\":1}" "$SITE/wp-json/wc/store/v1/cart/add-item"
  curl -fsS -A "$UA1" -H "Cart-Token: $ct" -H "Nonce: $nonce" -H 'Content-Type: application/json' \
    -d '{"billing_address":{"first_name":"Test","last_name":"Buyer","address_1":"1 Test St","city":"Testville","postcode":"12345","country":"US","state":"CA","email":"buyer@example.test","phone":"555"},"payment_method":"cheque"}' \
    "$SITE/wp-json/wc/store/v1/checkout" | python3 -c 'import json,sys;print(json.load(sys.stdin)["order_id"])'
}
count_attr() { wp db query "SELECT COUNT(*) FROM wp_nitrospark_order_attr" --skip-column-names; }

# With only views and sales on, an order is not linked to anything.
UNLINKED=$(checkout)
count_attr > "$OUT/attr_rows_off"
wp eval "wc_get_order($UNLINKED)->delete(true);"

# The owner also turns on linking orders to articles.
settings '["ns-order-attribution"]' "$OUT/screens-linked" > "$OUT/settings_2.json"
CHECKOUT_ORDER=$(checkout)
# Cheque orders start on-hold; mark it paid.
wp eval "wc_get_order($CHECKOUT_ORDER)->update_status('processing');"

# Yesterday's raw page views (visitor X, one session of 2 pages) and a raw row
# older than the retention period, then run the daily job (rollup + prune).
wp eval '
global $wpdb; $t = NitroSpark\Insights\Schema::events_table();
$y = wp_date("Y-m-d", time() - DAY_IN_SECONDS); $old = wp_date("Y-m-d", time() - 400 * DAY_IN_SECONDS);
foreach ([[$y,1,"/old-post/"],[$y,0,"/shop/"],[$old,1,"/ancient/"]] as [$d,$e,$p]) {
  $wpdb->insert($t, ["ts"=>"$d 12:00:00","day"=>$d,"visitor"=>"xxxxxxxxxxxxxxxx","is_entry"=>$e,"path"=>$p,"device"=>"desktop","referrer"=>"bing.com"]);
}'
wp eval 'echo wp_json_encode(NitroSpark\Insights\Traffic::run_daily());' > "$OUT/cron.json"

# Let WooCommerce Analytics import the orders into its lookup tables.
wp action-scheduler run --quiet || true
wp action-scheduler run --quiet || true

AFTER=$(date -u -d '-2 days' +%F); BEFORE=$(date -u +%F)
api "status" > "$OUT/status.json"
api "sales?after=$AFTER&before=$BEFORE&refresh=1&source=lookup" > "$OUT/sales_lookup.json"
api "sales?after=$AFTER&before=$BEFORE&refresh=1&source=orders" > "$OUT/sales_orders.json"
api "sales?after=$AFTER&before=$BEFORE&refresh=1" > "$OUT/sales_auto.json"
api "sales?after=$AFTER&before=$BEFORE&interval=week&refresh=1" > "$OUT/sales_week.json"
api "traffic?after=$AFTER&before=$BEFORE&refresh=1" > "$OUT/traffic.json"
curl -sS -o /dev/null -w '%{http_code}' "$SITE/wp-json/nitrospark/v1/insights/sales" > "$OUT/nokey_status"
curl -sS -o /dev/null -w '%{http_code}' -H 'X-NitroSpark-Key: wrong' "$SITE/wp-json/nitrospark/v1/insights/traffic" > "$OUT/badkey_status"
curl -sS -o /dev/null -w '%{http_code}' -H "X-NitroSpark-Key: $KEY" "$SITE/wp-json/nitrospark/v1/insights/sales?after=bad" > "$OUT/baddate_status"
curl -sS -o /dev/null -w '%{http_code}' -X POST "$SITE/wp-json/nitrospark/v1/admin/insights/settings" -d '{"page_views":false}' > "$OUT/settings_anon_status"
count_attr > "$OUT/attr_rows"
wp db query "SHOW COLUMNS FROM wp_nitrospark_events" --skip-column-names > "$OUT/event_columns"

# Switching a choice off closes its data at once, also when a result was cached.
wp eval 'NitroSpark\Insights\Settings::update(["order_attribution"=>false]);'
api "sales?after=$AFTER&before=$BEFORE" > "$OUT/sales_unlinked.json"
wp eval 'NitroSpark\Insights\Settings::update(["sales"=>false]);'
api "sales?after=$AFTER&before=$BEFORE" > "$OUT/sales_off_again.json"
$DC exec -T cli sh -c 'grep -iE "fatal|database error|plugins/nitrospark" wp-content/debug.log || true' > "$OUT/errors.txt"

python3 check.py "$OUT" "$CHECKOUT_ORDER" "$POST_ID"

if [ "${NS_E2E_BACKEND:-}" = "1" ]; then
  echo "Site left running for the backend check at $SITE"
  KEEP="--keep"
fi
