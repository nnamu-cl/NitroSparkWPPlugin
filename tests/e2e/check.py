"""Assertions for tests/e2e/run.sh. Usage: check.py OUT_DIR CHECKOUT_ORDER POST_ID"""
import json
import sys
from pathlib import Path

out, checkout_order, post_id = Path(sys.argv[1]), int(sys.argv[2]), int(sys.argv[3])
load = lambda n: json.loads((out / n).read_text())
failures, checks = [], 0
SWITCHES = ("page_views", "raw_events", "future_activity", "sales", "order_attribution", "future_sales")


def check(name, actual, expected):
    global checks
    checks += 1
    if actual != expected:
        failures.append(f"{name}: expected {expected!r}, got {actual!r}")


off, on = (out / "page_off.html").read_text(), (out / "page_on.html").read_text()
check("script absent while tracking is off", "ns-insights.js" in off, False)
check("script present once tracking is on", "ns-insights.js" in on, True)
import re
tag = re.search(r'<script[^>]*ns-insights\.js[^>]*>', on)
check("script loads async", bool(tag) and " async" in tag.group(0), True)
check("script is small (< 2 KB)", (Path(__file__).resolve().parents[2] / "assets/insights/ns-insights.js").stat().st_size < 2048, True)

check("connecting a shop offers every choice, on", load("offered.json"), dict.fromkeys(SWITCHES, True))
check("a connected shop starts with the defaults", load("defaults.json"), {**dict.fromkeys(SWITCHES, True), "retention_days": 30})
off_settings = {"ns-group-activity": "false", "ns-page-views": "false", "ns-future-activity": "true",
                "ns-group-sales": "false", "ns-sales": "false", "ns-future-sales": "true"}
counting = {**off_settings, "ns-group-activity": "true", "ns-page-views": "true", "ns-raw-events": "false"}
clicks = load("settings_1.json")
check("settings screen: all off first, then each switch works", clicks["log"], [
    off_settings,
    counting,
    {**counting, "ns-group-sales": "true", "ns-sales": "true", "ns-order-attribution": "false"},
])
check("settings screen fits a phone", clicks["sideways"], False)
check("settings screen: order linking switched on", load("settings_2.json")["log"][-1]["ns-order-attribution"], "true")
for name in ("sales_off.json", "sales_off_again.json"):
    check(f"{name}: refused without the owner's choice", load(name).get("code"), "nitrospark_sales_off")
check("order not linked while linking is off", (out / "attr_rows_off").read_text().strip(), "0")
unlinked = load("sales_unlinked.json")
check("linking off again: totals yes, links no", (unlinked["totals"]["orders"], unlinked["attribution"]["attributed_orders"]), (4, 0))
check("no PHP or database errors logged", (out / "errors.txt").read_text(), "")

status = load("status.json")
check("status: woocommerce active", status["woocommerce_active"], True)
check("status: tracking enabled", status["tracking_enabled"], True)

# 4 counted orders: 45 + 5 + 75 + 5 (store API checkout); 25 refunded.
expected_totals = {"orders": 4, "gross_sales": 130, "refunds": 25, "net_revenue": 105, "items_sold": 8, "avg_order_value": 26.25}
for name in ("sales_lookup.json", "sales_orders.json", "sales_auto.json"):
    s = load(name)
    for k, v in expected_totals.items():
        check(f"{name} totals.{k}", s["totals"][k], v)
    check(f"{name} currency", s["currency"], "USD")
    tp = {p["name"]: (p["items_sold"], p["net_revenue"]) for p in s["top_products"]}
    check(f"{name} top products", tp, {"Beta Boot": (4, 100), "Alpha Boot": (2, 20), "Gamma Sock": (2, 10)})
    tc = {c["name"]: (c["items_sold"], c["net_revenue"]) for c in s["top_categories"]}
    check(f"{name} top categories", tc, {"Boots": (6, 120), "Socks": (2, 10)})
    a = s["attribution"]
    check(f"{name} attributed orders", a["attributed_orders"], 1)
    check(f"{name} attributed revenue", a["attributed_net_revenue"], 5)
    lp = a["by_landing_page"][0]
    check(f"{name} landing page", (lp["post_id"], lp["is_nitrospark"], lp["orders"]), (post_id, True, 1))
    check(f"{name} by utm_source", a["by_utm_source"][0]["value"], "newsletter")
    check(f"{name} by referrer", a["by_referrer"][0]["value"], "google.com")
    check(f"{name} daily series has 3 days", len(s["intervals"]), 3)
    check(f"{name} series sums to totals", sum(i["orders"] for i in s["intervals"]), 4)
    blob = json.dumps(s)
    check(f"{name} contains no PII", any(x in blob for x in ("@example.test", "Buyer", "Test St", "555")), False)
check("lookup source used", load("sales_lookup.json")["source"], "wc_order_stats")
check("orders source used", load("sales_orders.json")["source"], "wc_get_orders")
check("weekly series sums to totals", sum(i["orders"] for i in load("sales_week.json")["intervals"]), 4)

t = load("traffic.json")
# Today: visitor 1 (2 pages, 1 session) + visitor 2 (1 page). Yesterday (rolled up): 2 pages, 1 visitor, 1 session.
check("traffic totals", {k: t["totals"][k] for k in ("pageviews", "visitors", "sessions")}, {"pageviews": 5, "visitors": 3, "sessions": 3})
top = t["top"]
check("traffic referrers", sorted((r["value"], r["pageviews"]) for r in top["referrer"]), [("", 1), ("bing.com", 2), ("google.com", 1), ("m.facebook.com", 1)])
check("traffic utm_source", [r["value"] for r in top["utm_source"] if r["value"]], ["newsletter"])
check("traffic devices", sorted((r["value"], r["pageviews"]) for r in top["device"]), [("desktop", 4), ("mobile", 1)])
check("traffic landing pages sessions", sum(r["sessions"] for r in top["landing"]), 3)
post_rows = [r for r in top["post"] if r["post_id"] == post_id]
check("NitroSpark article listed", (len(post_rows), post_rows[0]["is_nitrospark"] if post_rows else None), (1, True))
check("no dropped hits stored", any(r["value"] in ("/dnt/", "/gpc/") for r in top["page"]), False)

cron = load("cron.json")
check("cron rolled up yesterday and the old day", len(cron["rolled_up"]), 2)
check("cron pruned the old raw row", cron["pruned"], 1)
check("no key -> 401", (out / "nokey_status").read_text(), "401")
check("wrong key -> 401", (out / "badkey_status").read_text(), "401")
check("bad date -> 400", (out / "baddate_status").read_text(), "400")
check("anonymous settings change -> 401", (out / "settings_anon_status").read_text(), "401")
check("one attribution row", (out / "attr_rows").read_text().strip(), "1")
cols = (out / "event_columns").read_text()
check("events table has no ip/ua columns", any(c in cols for c in ("\tip", "ip\t", "user_agent")), False)

summary = {
    "checks": checks,
    "failures": failures,
    "sales_totals": load("sales_auto.json")["totals"],
    "sales_source_auto": load("sales_auto.json")["source"],
    "traffic_totals": t["totals"],
    "attribution": load("sales_auto.json")["attribution"]["by_landing_page"],
}
(out / "summary.json").write_text(json.dumps(summary, indent=2))
print(json.dumps(summary, indent=2))
sys.exit(1 if failures else 0)
