#!/usr/bin/env bash
# End-to-end test for NitroSpark Insights against a throwaway WordPress +
# WooCommerce in docker. Usage: tests/e2e/run.sh [--keep]
# Prints a JSON summary to tests/e2e/out/summary.json and exits non-zero on
# any failed check. Containers and volumes are removed unless --keep.
set -euo pipefail
cd "$(dirname "$0")"
export WP_PORT="${WP_PORT:-8089}"
SITE="http://localhost:${WP_PORT}"
OUT=out; mkdir -p "$OUT"
DC="docker compose -f docker-compose.yml"
KEEP="${1:-}"
cleanup() { if [ "$KEEP" != "--keep" ]; then $DC down -v --remove-orphans >/dev/null 2>&1 || true; fi; }
trap cleanup EXIT

wp() { $DC exec -T cli php -d memory_limit=512M /usr/local/bin/wp "$@"; }

# Test-only key; random per run, never printed.
KEY="e2e-$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
echo "$KEY" > "$OUT/key"; chmod 600 "$OUT/key"

$DC up -d
for i in $(seq 1 60); do curl -fs -o /dev/null "$SITE/wp-login.php" && break; sleep 2; done

wp core install --url="$SITE" --title="NS E2E" --admin_user=admin --admin_password="e2e-admin-$RANDOM" --admin_email=admin@example.test --skip-email
wp option update timezone_string UTC
wp rewrite structure '/%postname%/'
wp plugin install woocommerce --activate
wp plugin activate nitrospark
wp plugin is-active nitrospark || { echo 'nitrospark did not activate'; wp plugin activate nitrospark; wp plugin is-active nitrospark; }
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

wp eval-file wp-content/plugins/nitrospark/tests/e2e/seed.php > "$OUT/seed.json"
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

# 1. Tracking is OFF by default: the script is not on the page and hits are dropped.
curl -fsS -A "$UA1" "$POST_URL" > "$OUT/page_off.html"
beacon "$UA1" "{\"u\":\"$POST_URL\",\"r\":\"\",\"p\":$POST_ID}" > /dev/null

# 2. Turn tracking on (what the admin toggle saves).
wp eval 'NitroSpark\Insights\Settings::update(["tracking_enabled"=>true,"retention_days"=>30]);'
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
HDRS="$OUT/h.txt"
curl -fsS -D "$HDRS" -o /dev/null -A "$UA1" "$SITE/wp-json/wc/store/v1/cart"
CT=$(grep -i '^cart-token:' "$HDRS" | cut -d' ' -f2 | tr -d '\r')
NONCE=$(grep -i '^nonce:' "$HDRS" | cut -d' ' -f2 | tr -d '\r')
curl -fsS -o /dev/null -A "$UA1" -H "Cart-Token: $CT" -H "Nonce: $NONCE" -H 'Content-Type: application/json' \
  -d "{\"id\":$GAMMA,\"quantity\":1}" "$SITE/wp-json/wc/store/v1/cart/add-item"
curl -fsS -A "$UA1" -H "Cart-Token: $CT" -H "Nonce: $NONCE" -H 'Content-Type: application/json' \
  -d '{"billing_address":{"first_name":"Test","last_name":"Buyer","address_1":"1 Test St","city":"Testville","postcode":"12345","country":"US","state":"CA","email":"buyer@example.test","phone":"555"},"payment_method":"cheque"}' \
  "$SITE/wp-json/wc/store/v1/checkout" > "$OUT/checkout.json"
CHECKOUT_ORDER=$(python3 -c 'import json,sys;print(json.load(open(sys.argv[1]))["order_id"])' "$OUT/checkout.json")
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
api() { curl -sS -H "X-NitroSpark-Key: $KEY" "$SITE/wp-json/nitrospark/v1/insights/$1"; }
api "status" > "$OUT/status.json"
api "sales?after=$AFTER&before=$BEFORE&refresh=1&source=lookup" > "$OUT/sales_lookup.json"
api "sales?after=$AFTER&before=$BEFORE&refresh=1&source=orders" > "$OUT/sales_orders.json"
api "sales?after=$AFTER&before=$BEFORE&refresh=1" > "$OUT/sales_auto.json"
api "sales?after=$AFTER&before=$BEFORE&interval=week&refresh=1" > "$OUT/sales_week.json"
api "traffic?after=$AFTER&before=$BEFORE&refresh=1" > "$OUT/traffic.json"
curl -sS -o /dev/null -w '%{http_code}' "$SITE/wp-json/nitrospark/v1/insights/sales" > "$OUT/nokey_status"
curl -sS -o /dev/null -w '%{http_code}' -H 'X-NitroSpark-Key: wrong' "$SITE/wp-json/nitrospark/v1/insights/traffic" > "$OUT/badkey_status"
curl -sS -o /dev/null -w '%{http_code}' -H "X-NitroSpark-Key: $KEY" "$SITE/wp-json/nitrospark/v1/insights/sales?after=bad" > "$OUT/baddate_status"
curl -sS -o /dev/null -w '%{http_code}' -X POST "$SITE/wp-json/nitrospark/v1/admin/insights/settings" -d '{"tracking_enabled":false}' > "$OUT/settings_anon_status"
wp db query "SELECT COUNT(*) FROM wp_nitrospark_order_attr" --skip-column-names > "$OUT/attr_rows"
wp db query "SHOW COLUMNS FROM wp_nitrospark_events" --skip-column-names > "$OUT/event_columns"

python3 check.py "$OUT" "$CHECKOUT_ORDER" "$POST_ID"

if [ "${NS_E2E_BACKEND:-}" = "1" ]; then
  echo "Site left running for the backend check at $SITE"
  KEEP="--keep"
fi
