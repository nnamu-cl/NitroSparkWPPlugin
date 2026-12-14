# NitroSpark Insights: WooCommerce sales data and first-party site analytics

Status: MVP on branch `woo-insights` (plugin 1.1.0, not released). Plugin-connected sites only.

Goal: show NitroSpark users (a) what their WooCommerce store sells and (b) how people reach their site, and connect the two so we can say which NitroSpark articles lead to revenue.

## 1. Sales data

### Options compared

| Option | How it works | Works through our plugin without WC API keys? | HPOS | Large stores | Notes |
|---|---|---|---|---|---|
| WooCommerce Analytics REST (`/wc-analytics/reports/revenue/stats`, `orders/stats`, `products/stats`, `categories`, `coupons`) | REST controllers over the Analytics lookup tables | Only via `rest_do_request` as a user with `view_woocommerce_reports`. Our restricted publisher role does not have it, and adding it would also expose customer reports (`/wc-analytics/customers` returns names and emails) | Yes (lookup tables are storage independent) | Fast | Needs wc-admin Analytics enabled; data is filled by a background import and can lag |
| Legacy `wc/v3/reports/*` (sales, top_sellers, totals) | Old report classes | Same capability problem (`view_woocommerce_reports`) | Built on legacy reports | Slow (loads orders) | Superseded by Analytics; the docs list a small set of fixed periods |
| Direct, inside the plugin: Analytics lookup tables (`wc_order_stats`, `wc_order_product_lookup`) with `wc_get_orders()` fallback | Our own PHP, aggregates only | Yes, runs server side inside WordPress, no WC keys | Yes: lookup tables do not depend on order storage, and `wc_get_orders()` is the HPOS-safe CRUD API | One `GROUP BY` per metric on the lookup tables; paginated CRUD fallback | We control the output shape and can guarantee no PII |

### Decision

Query the WooCommerce Analytics lookup tables directly from the plugin, and fall back to paginated `wc_get_orders()` when they cannot be trusted. Reasons:

* It runs inside WordPress through our existing authenticated plugin route, so no WooCommerce consumer keys and no extra capabilities for the NitroSpark publisher role (the hardening from 1.0.x stays intact).
* `wc_order_stats` and `wc_order_product_lookup` are what WooCommerce > Analytics itself reads; they hold per-order totals, net totals, item counts, tax, shipping and refunds as negative rows, and they work the same under HPOS and posts storage ([installed database tables](https://woocommerce.com/document/installed-database-tables/), [Analytics data store](https://woocommerce.github.io/code-reference/files/woocommerce-src-admin-api-reports-orders-datastore.html)).
* The lookup tables are filled by an Action Scheduler import, so they can lag. Before using them the plugin checks that the newest paid order in the range is already in `wc_order_stats`; otherwise (or when Analytics is disabled, `woocommerce_analytics_enabled = no`, or the table is missing) it uses `wc_get_orders()`, which is the supported, HPOS-compatible query API ([wc_get_orders and order queries](https://developer.woocommerce.com/docs/features/orders/wc-get-orders/), [HPOS](https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/), [HPOS query APIs](https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/wc-order-query-improvements/)). It pages 200 orders at a time.
* The plugin now declares HPOS compatibility (`FeaturesUtil::declare_compatibility('custom_order_tables', ...)`).
* Results are cached in a transient for 10 minutes per parameter set (`refresh=1` skips it), date ranges are capped at 366 days, and the backend adds its own 30 minute Mongo cache.

Legacy `wc/v3/reports` was rejected: limited periods and slow ([Reports](https://developer.woocommerce.com/docs/apis/rest-api/v3/reports/)).

### Metrics (same definitions on both paths, matching WooCommerce Analytics)

* Statuses counted: `wc_get_is_paid_statuses()` (processing, completed) plus `refunded`, filterable with `nitrospark_insights_sales_statuses`.
* `orders`, `gross_sales` (order totals incl. tax and shipping), `refunds` (refunds created in range, positive), `net_revenue` (totals minus tax and shipping, minus net refunds), `items_sold`, `avg_order_value` (net_revenue / orders), `tax`, `shipping`.
* `intervals`: day, ISO week (Monday start) or month buckets, in the site timezone. Lookup tables store `date_created` in site time; the CRUD path converts with `wp_timezone()`.
* `top_products`, `top_categories` (a product in two categories counts in both, as in Analytics), `currency`, `timezone`.
* `attribution`: orders linked to a landing page / referrer / UTM source by the tracker (section 2).

### Privacy

Only aggregates leave the site. The endpoint never returns customer names, emails, addresses, phone numbers, IPs, order notes or order ids. The backend also normalises the response through a field allowlist, so even a modified plugin cannot push extra fields into NitroSpark. The e2e test asserts the buyer's name, email, street and phone do not appear in any response.

## 2. Site analytics script

### Options compared

| Option | Privacy / consent | Weight | Caching plugins | Links sales to content | Verdict |
|---|---|---|---|---|---|
| Embed GA4 by measurement ID | Sets cookies and sends data to Google, so needs a consent banner in the EU; WordPress.org guideline 7 requires opt-in for contacting external servers | gtag.js is tens of KB | Fine | Only if the store also sends GA4 ecommerce events; we would need the GA Data API and per-site OAuth to read it back | Rejected as default. Could be an optional "connect GA4" later |
| First-party cookieless tracker served by the plugin (Plausible/Umami style) | No cookies, no personal data; the daily-salted hash approach is the one Plausible documents ([Plausible data policy](https://plausible.io/data-policy)) | under 1 KB, async | Works: static script plus a REST beacon, nothing rendered per request | Yes: same-day visitor id joins the checkout to the landing session server side | **Chosen** |
| Server-side page-view logging (PHP on each request) | Can be cookieless | No script | Breaks: full-page caches (WP Rocket, LiteSpeed, Cloudflare APO, Varnish) serve pages without running PHP, so counts are silently wrong; also counts bots | Partially | Rejected |

### Decision: first-party cookieless tracker, data stored in the site's own database

* **Opt-in, off by default.** A switch in the NitroSpark admin page (React) saves `nitrospark_insights_settings.tracking_enabled`. The tracker only runs when that is on and the site is connected (`nitrospark_auth_key` set). This follows WordPress.org [guideline 7](https://github.com/wordpress/wporg-plugin-guidelines/blob/trunk/guideline-07.md): "Plugins may not track users without their consent ... commonly done via an 'opt in' method ... a checkbox within the plugin settings. Documentation on how any user data is collected, and used, should be included in the plugin's readme". The readme now documents exactly what is collected.
* **Script:** `assets/insights/ns-insights.js`, 844 bytes, `wp_enqueue_script` with `strategy => async` in the footer, one `navigator.sendBeacon` (fetch keepalive fallback) per page view. No cookies or storage. Skips when `navigator.doNotTrack` or `navigator.globalPrivacyControl` is set ([GPC spec](https://www.w3.org/TR/gpc/), [Sec-GPC](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Headers/Sec-GPC)), for webdriver, and waits for prerendered pages to become visible. Not enqueued for logged-in users who can `edit_posts`.
* **Beacon endpoint:** `POST /wp-json/nitrospark/v1/insights/hit`, public by design (anonymous visitors; page caches make nonces unusable). Always answers 204. Validates: body under 4 KB, JSON, URL host must be this site, http(s) only, path under 255 chars with no control characters. Drops: query strings except `utm_source/medium/campaign` (lowercased, charset limited, 100 chars), referrer reduced to host, internal referrers, bots by UA pattern, prefetch/prerender requests, DNT and Sec-GPC headers, and more than 60 hits per visitor per minute (object cache when present, transients otherwise).
* **Visitor id:** `HMAC-SHA256(truncated IP (/24 v4, /48 v6) | UA | site host, daily salt)`, first 16 hex chars. The salt is random, stored in an option for the current UTC day only, and replaced (not kept) at day change. IPs and UAs are never stored. Sessions: a hit starts a session when the same visitor id has no hit in the previous 30 minutes.
* **Country:** only from a header a CDN already sets (`CF-IPCountry`, CloudFront) or WooCommerce's local MaxMind database if the store configured it. No external geolocation calls.
* **Order attribution:** on `woocommerce_checkout_order_processed` (classic checkout) and `woocommerce_store_api_checkout_order_processed` (block checkout) the plugin recomputes the visitor id from the checkout request and copies the landing path, post id, referrer host and UTM tags of that visitor's latest session today into `wp_nitrospark_order_attr`. No customer data. Limits: same UTC day only (the salt rotates), and a buyer who changes network or browser between visit and checkout is not linked. WooCommerce's own Order Attribution feature (cookie based, sbjs) is complementary; we do not depend on it.
* **Storage (in WordPress, not on our backend):**
  * `wp_nitrospark_events`: raw hits (ts, day, visitor, is_entry, path, post_id, referrer, utm_*, device, country). Pruned after the retention setting (default 30 days, 1 to 365).
  * `wp_nitrospark_daily`: rollups per day and dimension (total, page, post, referrer, utm_source, utm_medium, utm_campaign, device, country, landing) with pageviews, visitors and sessions, top 500 values per dimension per day. Kept until uninstall.
  * `wp_nitrospark_order_attr`: order id to landing page / referrer / UTM.
  * Created with `dbDelta` on activation and on load when `nitrospark_insights_db_version` is behind (updates do not run the activation hook).
  * Daily WP-Cron job `nitrospark_insights_daily` rolls up finished days and prunes; the traffic endpoint computes any not-yet-rolled day (today) live from raw rows.
  * `uninstall.php` drops the tables and deletes settings, salt, cron and transients.
* **Why pull through the plugin rather than a new ingest endpoint on our backend:** no public write endpoint on NitroSpark to protect from spam, no visitor data leaving the site, the beacon is same-origin (no CORS, fewer blockers), and the backend already has an authenticated channel to each plugin site. The cost is that data is only as fresh as our pull and needs the site to be up, which is fine for daily reporting.
* Unique visitors over several days are a sum of daily uniques (ids cannot link days); the API says so in `visitors_note`.

## 3. API

### Plugin (X-NitroSpark-Key, same permission callback as the other proxy routes, runs as the restricted publisher)

* `GET /wp-json/nitrospark/v1/insights/status`: plugin version, WooCommerce active/version, tracking on/off, retention, timezone, currency.
* `GET /wp-json/nitrospark/v1/insights/sales?after=YYYY-MM-DD&before=YYYY-MM-DD&interval=day|week|month&limit=10&refresh=1&source=auto|lookup|orders`
* `GET /wp-json/nitrospark/v1/insights/traffic?after=&before=&interval=&limit=&refresh=1`
* Defaults: last 30 days in the site timezone. Errors: 400 bad dates/range/interval, 401 bad key, 503 WooCommerce inactive (sales).

Admin only (cookie + REST nonce, `manage_options`): `GET|POST /wp-json/nitrospark/v1/admin/insights/settings` with `{tracking_enabled, retention_days}`.

Public: `POST /wp-json/nitrospark/v1/insights/hit` (beacon, see above).

### Backend (internal key, user scoped)

* `GET /wpc/insights/status|sales|traffic?user_id=&site_url=&after=&before=&interval=&limit=&refresh=1`
* Looks up the site in `connected_wp_sites` for that user; non plugin sites get `404 {"code": "not_plugin_connected"}`.
* Calls the plugin with the site's active key in `X-NitroSpark-Key`, validates `schema == 1` and `kind`, normalises through an allowlist, caches in Mongo `wpcInsightsCache` (TTL index on `expiresAt`; status 5 min, sales and traffic 30 min).
* Errors: 400 bad params, 409 `plugin_outdated` (plugin route missing), `site_key_rejected`, `woocommerce_inactive`, `no_site_key`, 502 bad plugin response, 504 site unreachable. Failures are logged with `log_event("wpc.insights.fetch_failed", ...)`.

## 4. How it was tested

Unit (plugin): `php tests/unit/HitTest.php` (33 checks: bot filter, device, IP truncation, visitor id, URL/UTM/referrer parsing, buckets).

Unit (backend): `tests/test_wpc_insights.py` (25 tests with the plugin HTTP call and Mongo faked) plus the existing route sweep, run with `./nsdev test backend` (57 passed).

End to end (plugin): `tests/e2e/run.sh` starts WordPress (php 8.3) + MariaDB + WP-CLI in docker, installs WooCommerce, activates the branch plugin, connects it with a random test key, seeds 3 products in 2 categories, 4 orders and 1 refund (`tests/e2e/seed.php`), checks the script is absent while tracking is off, turns tracking on, sends beacons with curl (2 real visitors, plus bot, DNT, GPC, foreign URL and junk that must be dropped), places a real Store API checkout as visitor 1, inserts yesterday's and a 400 day old raw hit, runs the daily job, runs the Action Scheduler so Analytics imports the orders, then asserts 75 checks in `tests/e2e/check.py`. The same script runs in the plugin's GitHub Actions CI.

```
cd plugin && composer install && npm ci && npm run build
tests/e2e/run.sh            # or --keep to leave the site up on :8089
```

Expected and observed (range: two days ago to today):

| Metric | Created | Returned (lookup tables and wc_get_orders) |
|---|---|---|
| Orders | 45 + 5 + 75 + 5 (checkout) = 4 counted, 1 pending excluded | 4 |
| Gross sales | 130 | 130 |
| Refunds | 25 | 25 |
| Net revenue | 105 | 105 |
| Items sold | 8 | 8 |
| AOV | 26.25 | 26.25 |
| Top products | Beta 4 / 100, Alpha 2 / 20, Gamma 2 / 10 | same |
| Attribution | checkout after landing on the NitroSpark post from google.com with utm_source=newsletter | 1 order, 5.00, `/best-boots-for-winter/`, is_nitrospark true |
| Traffic | 3 hits today (2 visitors) + 2 rolled-up hits yesterday (1 visitor) | 5 page views, 3 visitors, 3 sessions |

End to end (backend against that site):

```
tests/e2e/run.sh --keep                                    # plugin repo
docker run -d --rm --name ns-e2e-mongo -p 127.0.0.1:27018:27017 mongo:8.0
cd backend && db_host=mongodb://localhost:27018 db_username= db_password= db_database=ns_e2e \
  WP_SITE=http://localhost:8089 WP_SITE_KEY_FILE=../plugin/tests/e2e/out/key \
  .venv/bin/python scripts/e2e_wpc_insights.py
docker rm -f ns-e2e-mongo; (cd plugin/tests/e2e && docker compose down -v)
```

Result: `/wpc/insights/sales` returned the same totals (4 orders, 130 gross, 25 refunds, 105 net, 8 items, 26.25 AOV, source `wc_order_stats`), the second call came from the Mongo cache, `/wpc/insights/traffic` returned 5 / 3 / 3, a non plugin site got 404 `not_plugin_connected`, another user's id and a missing internal key got 404.

## 5. Open decisions

1. First-party tracker vs GA4: implemented first-party. GA4 could be added later as an optional read-only connection for sites that already use it.
2. Attribution window: same UTC day only (privacy trade-off of the daily salt). A longer window would need a first-party cookie or storage, which would require consent.
3. Tracking default: off, admin opt-in in WordPress. Should NitroSpark also offer to turn it on from the app (it would need an authenticated settings route for the platform)?
4. Retention default 30 days raw, rollups until uninstall.
5. Plan gating: the backend exposes the routes to every user with a plugin-connected site. Should Insights be limited to some plans?

## 6. Left before shipping

* Frontend UI (after the HeroUI v3 migration).
* Release 1.1.0 to WordPress.org (readme and version are ready; not published).
* Try on a real store with HPOS on and a page cache, and with a large order history (performance of the CRUD fallback).
* Backfill: lookup tables only cover what Analytics has imported; very old stores may need WooCommerce's "Import historical data".
* The existing WPC proxy in `wordpress_helper.py` sends the site key as `Authorization`, while the plugin checks `X-NitroSpark-Key`; Insights uses `X-NitroSpark-Key`. Worth checking whether the older proxy path works against plugin 1.0.x.
