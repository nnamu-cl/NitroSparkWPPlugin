#!/usr/bin/env python3
"""End-to-end test of visitor events: what is recorded, sending and every way it can be interrupted, changes made outside
WordPress, the notice on sites that were connected before, updates from older versions, and orders with WooCommerce.

Usage: NS_ZIP=/path/to/nitrospark.zip PLAYWRIGHT_DIR=/dir/with/playwright [WOO=latest] tests/e2e/events.py
Writes out/events.json and exits non-zero when a check fails.
"""
import json
import os
import re
import subprocess
import time

import upgrade as e2e
from platform_stub import Platform, site_id
from upgrade import API, KEY, OUT, SITE, VERSION, basic, beacon, callback, check, choices, compose, http, php, visit, with_key, wp

WOO = os.environ.get("WOO", "")
FEATURES = "nitrospark_data_features"
ALL = {c: True for c in ("page_views", "raw_events", "future_activity", "sales", "order_attribution", "future_sales")}
NEW = ("raw_events", "order_attribution")
PHONE = "Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1"
DAY = 86400
FIELDS = {
    "page_view": {"seq", "id", "type", "at", "visit", "page", "path", "post_id", "post_type", "ref_host", "ref_path", "utm_source", "utm_medium",
                  "utm_campaign", "ad_platform", "device", "browser", "os", "language", "time_zone", "screen", "ip", "country"},
    "page_leave": {"seq", "id", "type", "at", "visit", "page", "visible_ms", "scroll"},
    "link_internal": {"seq", "id", "type", "at", "visit", "page", "target"},
    "link_outbound": {"seq", "id", "type", "at", "visit", "page", "target"},
}
platform = Platform(KEY)


def queue():
    """Every waiting event, oldest first."""
    rows = php("$wpdb->get_results(\"SELECT seq, event_id, body FROM {$wpdb->prefix}nitrospark_queue ORDER BY seq\", ARRAY_A)")
    return [{"seq": int(r["seq"]), "id": r["event_id"], **json.loads(r["body"])} for r in rows or []]


def plugin(code):
    """Runs PHP with the plugin loaded."""
    return wp("eval", f"use NitroSpark\\Insights\\{{Sender, Queue, Settings, Features, Schema, Recorder}}; global $wpdb; {code}")


def send():
    plugin("delete_option('nitrospark_sending'); Sender::run();")


def sending():
    return php("get_option('nitrospark_sending')") or {}


def sent(what, url=SITE + "/", ua=e2e.CHROME, **headers):
    """One beacon, as the script sends it."""
    return http("POST", API + "/insights/hit", raw=json.dumps({"u": url, "r": "", **what}), headers={"Content-Type": "text/plain", **headers}, ua=ua)[0]


def page(number):
    return f"{number:016x}"


def views(count, start=1, **more):
    for number in range(start, start + count):
        sent({"t": "view", "i": page(number), **more})


def clear():
    plugin("Queue::clear();")
    platform.reset()


def journey(url, **opts):
    r = subprocess.run(["node", str(e2e.HERE / "browser.mjs"), "journey", url, json.dumps(opts)], capture_output=True, text=True, timeout=180)
    if r.returncode:
        raise SystemExit("browser failed:\n" + r.stderr[-3000:])
    return json.loads(r.stdout.strip().splitlines()[-1])


def notice(press=""):
    r = subprocess.run(["node", str(e2e.HERE / "browser.mjs"), "notice", SITE, json.dumps(
        {"user": "admin", "password": e2e.PASSWORD, "press": press, "out": str(OUT / "screens-events")})], capture_output=True, text=True, timeout=180)
    if r.returncode:
        raise SystemExit("browser failed:\n" + r.stderr[-3000:])
    return json.loads(r.stdout.strip().splitlines()[-1])


def settings(headers):
    return choices(headers=headers)[1]


def install_package():
    wp("plugin", "install", "/package/nitrospark.zip", "--force")
    time.sleep(3)  # The image's opcache may serve the old files for 2 seconds.


def remove():
    wp("plugin", "deactivate", "nitrospark", fail_ok=True)
    wp("plugin", "uninstall", "nitrospark", fail_ok=True)


def days_pass(days):
    """Moves the time the owner was told into the past."""
    plugin(f"$s = get_option('{FEATURES}'); foreach ($s['waiting'] as $k => $t) {{ $s['waiting'][$k] = $t ? $t - {int(days * DAY)} : 0; }} update_option('{FEATURES}', $s);")


def recording(admin, post):
    print("\n== A new connection that names everything records at once")
    check("nothing is recorded or sent before connecting", (visit(SITE + "/")["beacons"], e2e.tables(), len(platform.requests)), (0, [], 0))
    check("connected with everything allowed", callback(KEY, **ALL), 200)
    check("everything is on", settings(admin), {**ALL, "connected": True, "version": VERSION})
    times = [php("wp_next_scheduled('nitrospark_send_events')") for _ in range(2)]
    check("its own time to send is inside 12 hours and stays the same", (times[0] == times[1], 0 <= times[0] - time.time() + 60 <= 12 * 3600 + 120), (True, True))

    clear()
    seen = journey(post + "?utm_source=News&gclid=SECRETCLICK&email=someone@example.test")
    # sbjs_ cookies are WooCommerce's own order attribution.
    check("no cookies of ours and nothing stored in the browser", ([c for c in seen["cookies"] if not (WOO and c.startswith("sbjs_"))], seen["storage"]), ([], []))
    events = queue()
    by_type = {}
    for event in events:
        by_type.setdefault(event["type"], []).append(event)
    check("page views, leaves and both kinds of clicks", {t: len(e) for t, e in by_type.items()},
          {"page_view": 2, "page_leave": 2, "link_internal": 1, "link_outbound": 1})
    check("only the listed fields", [(e["type"], sorted(set(e) - FIELDS[e["type"]])) for e in events if set(e) - FIELDS[e["type"]]], [])
    check("one visit", len({e.get("visit") for e in events}), 1)
    first, second = by_type["page_view"]
    check("the article, its campaign and ad platform", (first["post_type"], first["utm_source"], first["ad_platform"], first["device"], first["browser"]),
          ("post", "news", "google", "desktop", "chrome"))
    check("the second page knows where it was opened from", (second["ref_path"], by_type["link_internal"][0]["target"]), (first["path"], second["path"]))
    check("time and scroll were measured", [e.get("visible_ms", 0) > 500 and e.get("scroll", 0) > 0 for e in by_type["page_leave"]], [True, True])
    text = json.dumps(events)
    check("no click id, no query, no full address", [w for w in ("SECRETCLICK", "someone", "gclid", "Mozilla") if w in text], [])
    check("the address is shortened", bool(re.fullmatch(r"\d+\.\d+\.\d+\.0", first["ip"])))
    stored = php("$wpdb->get_results(\"SELECT * FROM {$wpdb->prefix}nitrospark_visits\", ARRAY_A)")
    check("the hash that recognises a visit is never on an event", any(r["hash"] in text for r in stored), False)
    check("nothing goes into the old tables", len(e2e.rows()), 0)

    print("\n== Who is not recorded")
    clear()
    for name, kw in {"Do Not Track": {"DNT": "1"}, "Global Privacy Control": {"Sec-GPC": "1"}, "prefetch": {"Sec-Purpose": "prefetch"}}.items():
        check(f"{name}: nothing", (sent({"t": "view", "i": page(1)}, **kw), len(queue())), (204, 0))
    check("a bot: nothing", (sent({"t": "view", "i": page(1)}, ua=e2e.BOT), len(queue())), (204, 0))
    check("a signed-in editor: no script", visit(SITE + "/", user="editor", password=e2e.PASSWORD)["script"], 0)
    for bad in ({"t": "view", "i": page(1), "u": "https://other.example/"}, {"t": "spy", "i": page(1)}, {"t": "leave"}, {"t": "click", "i": page(1), "h": "javascript:1"}):
        sent(bad)
    check("another site, unknown types and broken events: nothing", len(queue()), 0)
    for _ in range(70):
        sent({"t": "view", "i": page(9)}, ua=PHONE)
    check("at most 60 a minute for one visitor", len(queue()), 60)
    clear()
    sent({"t": "view", "i": page(1)}, ua=PHONE)
    sent({"t": "object"}, ua=PHONE)
    views(1)
    for what in ({"t": "view", "i": page(2)}, {"t": "leave", "i": page(1), "v": 5, "d": 5}):
        sent(what, ua=PHONE)
    check("a visitor who objects is not recorded any more, others are", [e["browser"] for e in queue()], ["safari", "chrome"])
    plugin("$wpdb->query(\"DELETE FROM {$wpdb->prefix}nitrospark_visits\");")

    print("\n== A page cache that still has the older script")
    clear()
    check("its page view is recorded", (beacon(post), [(e["type"], e["path"].strip("/") in post) for e in queue()]), (204, [("page_view", True)]))


def transfer():
    print("\n== Sending")
    clear()
    views(5)
    send()
    request = platform.requests[0]
    check("everything arrived and is deleted here", (len(platform.events), queue()), (5, []))
    check("a compressed POST to one address", (request["path"], request["headers"].get("Content-Encoding"), request["status"]), ("/site-events/receive", "gzip", 200))
    check("the key is nowhere in the request", KEY in json.dumps(request["headers"]) + request["path"] + json.dumps(request["body"]), False)
    check("no second request for a small batch", len(platform.requests), 1)
    check("it says what is on", {k: v["on"] for k, v in request["body"]["settings"].items()}, ALL)
    send()
    check("without events the settings still go out", (len(platform.requests), platform.requests[-1]["body"]["events"]), (2, []))

    print("\n== Interrupted at every point")
    for name, mode, arrived in (("server down", "down", 0), ("saved, but the answer was lost", "lost", 4), ("an answer that is not signed", "unsigned", 4)):
        clear()
        views(4)
        platform.mode = mode
        send()
        check(f"{name}: nothing is deleted", (len(platform.events), len(queue()), sending()["failures"]), (arrived, 4, 1))
        platform.mode = "ok"
        send()
        check(f"{name}: next time all arrive once", (len(platform.events), queue(), sending()["failures"]), (4, [], 0))

    clear()
    views(3)
    platform.mode = "down"
    pauses = []
    plugin("delete_option('nitrospark_sending');")
    for _ in range(9):
        plugin("Sender::run();")
        pauses.append(round((sending()["paused_until"] - time.time()) / 60))
    check("pauses grow to 12 hours and not further", [abs(pause - want) <= 2 for pause, want in
          zip(pauses, (10, 30, 60, 120, 240, 480, 720, 720, 720))], [True] * 9)
    check("one retry is planned", php("count(array_filter(_get_cron_array(), fn($e) => is_array($e) && isset($e['nitrospark_send_again'])))"), 1)
    platform.mode = "ok"
    send()
    check("after days without the server all arrive", (len(platform.events), queue()), (3, []))

    clear()
    views(20)
    e2e.at_once(lambda: plugin("Sender::run();"))
    check("many senders at once: one at a time, every event once", (len(platform.events), platform.copies, platform.busiest, queue()), (20, 20, 1, []))

    clear()
    views(1)
    sent({"t": "leave", "i": page(1), "v": 100, "d": 10})
    platform.during = lambda: sent({"t": "leave", "i": page(1), "v": 900, "d": 90})
    send()
    check("a page that reports again while sending is not lost", [(e["type"], e["visible_ms"]) for e in queue()], [("page_leave", 900)])
    send()
    check("and replaces the older report", sorted(e.get("visible_ms", 0) for e in platform.events.values()), [0, 900])

    clear()
    views(10)
    platform.mode = "small"
    send()
    check("too large: smaller batches", (len(platform.events), queue()), (10, []))
    clear()
    views(2)
    platform.mode = "clock"
    send()
    check("wrong clock: corrected with the server's time", (len(platform.events), [r["status"] for r in platform.requests]), (2, [401, 200]))

    print("\n== Limits")
    clear()
    views(12)
    check("above the limit the oldest go", (plugin("echo Queue::enforce_limits(5, PHP_INT_MAX);"), [e["page"] for e in queue()]), ("7", [page(n) for n in range(8, 13)]))
    send()
    check("and the server hears how many", platform.requests[-1]["body"]["dropped"]["total"], 7)
    clear()
    wp("cron", "event", "delete", "nitrospark_send_again", fail_ok=True)
    fill = ("INSERT INTO {$wpdb->prefix}nitrospark_queue (event_id, body) SELECT LPAD(HEX(seq), 16, '0'), "
            "CONCAT('{\\\"type\\\":\\\"page_view\\\",\\\"at\\\":1,\\\"page\\\":\\\"', LPAD(HEX(seq), 16, '0'), '\\\"}') FROM seq_1_to_20001")
    plugin(f"$wpdb->query(\"{fill}\"); $m = new ReflectionMethod(Queue::class, 'check_size'); $m->setAccessible(true); $m->invoke(null);")
    check("20,000 waiting: sends early", bool(php("wp_next_scheduled('nitrospark_send_again')")))
    runs = 0
    while queue_size() and runs < 20:
        send()
        runs += 1
    check("a long queue is sent completely", (len(platform.events), queue_size()), (20001, 0))
    print(f"      20,001 events took {len(platform.requests)} requests in {runs} run(s)")

    print("\n== Without WP-Cron (this site has DISABLE_WP_CRON)")
    clear()
    plugin("wp_clear_scheduled_hook('nitrospark_send_again'); wp_clear_scheduled_hook('nitrospark_send_events'); "
           "wp_schedule_event(time() - 1800, 'twicedaily', 'nitrospark_send_events'); delete_option('nitrospark_sending');")
    views(1)
    time.sleep(1)
    check("half an hour late: still waits for cron", len(platform.requests), 0)
    plugin("wp_clear_scheduled_hook('nitrospark_send_events'); wp_schedule_event(time() - 7200, 'twicedaily', 'nitrospark_send_events');")
    views(1, 2)
    time.sleep(2)
    check("an hour late: the next visitor event sends", (len(platform.events), queue()), (2, []))
    check("and the next time is in the future again", 0 < php("wp_next_scheduled('nitrospark_send_events')") - time.time() <= 12 * 3600)


def queue_size():
    return int(php("$wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->prefix}nitrospark_queue\")"))


def outside_changes(admin):
    print("\n== What the owner changed outside WordPress")
    seed = "str_repeat('k', 32)"
    public = plugin(f"echo base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair({seed})));")
    wp("config", "set", "NITROSPARK_OWNER_KEY", public)
    time.sleep(3)

    def approval(feature, at, site=site_id(KEY)):
        text = f"nitrospark-owner-1\\n{site}\\n{feature}\\non\\n{at}"
        return plugin(f"echo base64_encode(sodium_crypto_sign_detached(\"{text}\", sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair({seed}))));")

    clear()
    views(3)
    now = int(time.time()) + 5
    platform.changes = [{"feature": "raw_events", "on": False, "at": now, "by": "email"}]
    send()
    check("off by email: off, and what was waiting is deleted", (settings(admin)["raw_events"], settings(admin)["page_views"], queue()), (False, True, []))
    check("and confirmed at once", [(r["body"]["settings"]["raw_events"]["chosen"], r["body"]["settings"]["raw_events"]["changed_at"] == now) for r in platform.requests],
          [(True, False), (False, True)])
    check("the site only counts totals again", visit(SITE + "/")["script"], 1)
    views(1)
    check("nothing is recorded", queue(), [])

    at = now + 10
    other = "0" * 32
    for name, change in {
        "without an approval": {}, "with nonsense": {"signature": "x"}, "signed for another site": {"signature": approval("raw_events", at, other)},
        "signed for another feature": {"signature": approval("sales", at)}, "signed for another time": {"signature": approval("raw_events", at + 1)},
        "too old": {"at": now - 15 * DAY, "signature": approval("raw_events", now - 15 * DAY)},
    }.items():
        platform.reset()
        platform.changes = [{"feature": "raw_events", "on": True, "at": at, "by": "app", **change}]
        send()
        check(f"on, {name}: refused", settings(admin)["raw_events"], False)
    platform.changes = [{"feature": "raw_events", "on": True, "at": at, "by": "app", "signature": approval("raw_events", at)}]
    send()
    check("on, approved by the owner in the app: on", settings(admin)["raw_events"], True)
    status, body, _ = http("GET", API + "/admin/insights/settings", headers=admin)
    check("and WordPress says so", bool(body["on_from_app"].get("raw_events")))

    choices("POST", {"raw_events": True}, admin)
    platform.reset()
    platform.changes = [{"feature": "raw_events", "on": False, "at": 1000, "by": "app"}]
    plugin(f"$s = get_option('{FEATURES}'); $s['answers']['raw_events'] = ['at' => time(), 'by' => 'wordpress']; update_option('{FEATURES}', $s);")
    send()
    check("an older change never overrules a newer answer in WordPress", settings(admin)["raw_events"], True)
    wp("config", "delete", "NITROSPARK_OWNER_KEY")
    time.sleep(3)
    platform.reset()
    platform.changes = [{"feature": "raw_events", "on": False, "at": at + 100, "by": "app"}]
    send()
    platform.changes = [{"feature": "raw_events", "on": True, "at": at + 200, "by": "app", "signature": approval("raw_events", at + 200)}]
    send()
    check("no public key in the plugin: nobody can switch on from outside", settings(admin)["raw_events"], False)
    choices("POST", {"raw_events": True}, admin)
    check("the site key cannot change anything", with_key("POST", "/admin/insights", {"raw_events": False})[0], 401)


def existing_sites(admin):
    print("\n== The notice on a site that was connected before")
    remove()
    wp("plugin", "install", "nitrospark", "--version=1.2.1", "--activate")
    time.sleep(3)
    callback(KEY, page_views=True, sales=True)
    beacon(SITE + "/")
    platform.reset()
    install_package()
    old = {**ALL, "raw_events": False, "order_attribution": False, "connected": True, "version": VERSION}
    check("after the update it works as before", (settings(admin), visit(SITE + "/")["script"], len(e2e.rows()) > 1), (old, 1, True))
    send()
    waiting = platform.requests[-1]["body"]
    check("no event is sent, only the settings: waiting, owner not told", (waiting["events"], waiting["settings"]["raw_events"]["starts_at"]), ([], 0))
    days_pass(400)
    check("never told: never starts, however long it takes", settings(admin), old)
    shown = notice()
    check("the notice says what, where to, from when and how to stop it",
          [w for w in ("Record visitor events", "shortened IP address", "Sent to NitroSpark", "new from", "Switch ") if w not in shown["text"]], [])
    days_pass(6.9)
    check("6.9 days after it was shown: not yet", settings(admin)["raw_events"], False)
    told = php(f"get_option('{FEATURES}')['waiting']['raw_events']")
    notice()
    check("showing it again does not move the date", php(f"get_option('{FEATURES}')['waiting']['raw_events']"), told)
    days_pass(0.2)
    check("7 days after: starts by itself", settings(admin)["raw_events"], True)
    views(1)
    count = len(queue())
    send()
    totals = [e for e in platform.events.values() if e["type"] == "daily_total"]
    check("events are recorded, the old counts go along once and are deleted here",
          (count, any(e["data"]["dim"] == "total" for e in totals), len(e2e.rows()), php("(int) $wpdb->get_var(\"SELECT COUNT(*) FROM {$wpdb->prefix}nitrospark_daily\")")),
          (1, True, 0, 0))
    status, traffic, _ = with_key("GET", "/insights/traffic")
    check("the old endpoint answers off and says why", (status, traffic["tracking_enabled"], traffic["raw_events"]), (200, False, True))

    plugin(f"delete_option('{FEATURES}'); $s = get_option(Settings::OPTION); unset($s['raw_events'], $s['order_attribution']); update_option(Settings::OPTION, $s); "
           "Features::told(['raw_events']);")
    platform.reset()
    platform.changes = [{"feature": "raw_events", "on": False, "at": int(time.time()) + 5, "by": "app"}]
    send()
    days_pass(8)
    check("kept off in the app while it was waiting: never starts", (settings(admin)["raw_events"], platform.requests[-1]["body"]["settings"]["raw_events"]["chosen"]), (False, False))

    for press, expected, again in (("off", False, False), ("seen", True, False), ("cross", True, False)):
        plugin(f"delete_option('{FEATURES}'); $s = get_option(Settings::OPTION); unset($s['raw_events'], $s['order_attribution']); update_option(Settings::OPTION, $s); "
               "delete_metadata('user', 0, 'nitrospark_notice_seen', '', true);")
        notice(press)
        days_pass(8)
        check(f"pressed {press}: {'starts' if expected else 'stays off'}", settings(admin)["raw_events"], expected)
        check(f"pressed {press}: not shown again", notice()["text"] != "", again)

    plugin(f"delete_option('{FEATURES}'); $s = get_option(Settings::OPTION); unset($s['raw_events'], $s['order_attribution']); update_option(Settings::OPTION, $s);")
    platform.reset()
    platform.told = {"raw_events": int(time.time()) - 8 * DAY}
    send()
    check("told by email 8 days ago: on", settings(admin)["raw_events"], True)

    print("\n== New features of this kind switched off")
    plugin(f"delete_option('{FEATURES}'); $s = get_option(Settings::OPTION); unset($s['raw_events']); $s['future_activity'] = false; update_option(Settings::OPTION, $s);")
    platform.reset()
    platform.told = {"raw_events": int(time.time()) - 30 * DAY}
    send()
    check("the feature is held, and the server knows", (settings(admin)["raw_events"], platform.requests[-1]["body"]["settings"]["raw_events"]["held"]), (False, True))
    choices("POST", {"future_activity": True}, admin)
    check("switching new features on again does not start a held one", settings(admin)["raw_events"], False)
    choices("POST", {"raw_events": True}, admin)
    check("its own switch does", settings(admin)["raw_events"], True)

    print("\n== Updates straight to this version")
    for version in ("1.0.3", "1.1.1", "1.2.0", "1.2.1"):
        for name, answer in (("never chosen", {}), ("chosen on", {"page_views": True, "sales": True}), ("chosen off", {"page_views": False, "sales": False})):
            if version == "1.0.3" and answer:
                continue  # It has no choices.
            remove()
            wp("plugin", "install", "nitrospark", f"--version={version}", "--activate")
            time.sleep(3)
            callback(KEY, **answer)
            platform.reset()
            install_package()
            # 1.2.1 starts on where nothing was chosen, older versions start off.
            before = answer.get("page_views", version == "1.2.1")
            now = settings(admin)
            check(f"{version}, {name}: unchanged by the update", [now[k] for k in ("page_views", "sales", *NEW)], [before, before, False, False])
            plugin("Features::told(array_keys(Features::announced()));")
            days_pass(7.1)
            http("GET", SITE + "/")
            now = settings(admin)
            after = name != "chosen off"
            check(f"{version}, {name}: {'on after notice and 7 days' if after else 'stays off'}", (now["page_views"], now["raw_events"]), (after, after))
            if WOO:
                check(f"{version}, {name}: sales and order links too", (now["sales"], now["order_attribution"]), (after, after))
            if e2e.tables():
                clear()
            views(1)
            check(f"{version}, {name}: {'records' if after else 'records nothing'}", queue_size() if e2e.tables() else 0, int(after))


def measure():
    # MySQL reserves space in blocks, so a small table takes more than its text.
    print("\n== Storage per 1,000 page views")
    clear()
    code = """$n = 0;
for ($i = 1; $i <= 1000; $i++) {
  $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/143.0.0.0 Safari/537.36 T' . intdiv($i, 3);
  $p = sprintf('%016x', $i); $ip = '198.51.' . ($i % 250) . '.7';
  $path = ['best-winter-boots-for-wet-weather', 'how-to-clean-suede-shoes', 'size-guide', 'contact'][$i % 4];
  Recorder::record(['t' => 'view', 'i' => $p, 'u' => home_url("/$path/?utm_source=newsletter"), 'r' => 'https://www.google.com/', 'p' => 1, 'l' => 'en-GB', 'z' => 'Europe/London', 's' => 'l'], $ua, $ip, '');
  Recorder::record(['t' => 'leave', 'i' => $p, 'v' => 48200 + $i, 'd' => 85], $ua, $ip, '');
  if ($i % 2) { Recorder::record(['t' => 'click', 'i' => $p, 'h' => home_url('/size-guide/')], $ua, $ip, ''); }
}
$t = $wpdb->prefix . 'nitrospark_queue';
$text = (int) $wpdb->get_var("SELECT SUM(LENGTH(body)) FROM $t");
$rows = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t");
$wpdb->query("OPTIMIZE TABLE $t"); $wpdb->query("ANALYZE TABLE $t");
$disk = (int) $wpdb->get_var("SELECT DATA_LENGTH + INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t'");
echo wp_json_encode(compact('rows', 'text', 'disk'));"""
    size = json.loads(plugin(code).splitlines()[-1])
    # The same events again, up to the most a site ever keeps.
    full = json.loads(plugin("""$t = $wpdb->prefix . 'nitrospark_queue';
$wpdb->query("INSERT INTO $t (event_id, body) SELECT LPAD(HEX(q.seq * 1000 + s.seq), 16, 'f'), q.body FROM $t q JOIN seq_1_to_39 s");
$wpdb->query("ANALYZE TABLE $t");
$rows = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t");
$disk = (int) $wpdb->get_var("SELECT DATA_LENGTH + INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t'");
$wpdb->query("DELETE FROM $t WHERE event_id LIKE 'f%'");
echo wp_json_encode(compact('rows', 'disk'));""").splitlines()[-1])
    send()
    size["at_most"] = full
    size["sent"] = sum(r["bytes"] for r in platform.requests)
    print("      " + json.dumps(size))
    (OUT / "storage.json").write_text(json.dumps(size))
    check("2,500 events, under 2 MB on disk, under 200 KB sent", (size["rows"], size["disk"] < 2 * 1024 ** 2, size["sent"] < 200 * 1024), (2500, True, True))


def shop(admin):
    print("\n== Orders")
    wp("option", "update", "woocommerce_cheque_settings", '{"enabled":"yes","title":"Cheque"}', "--format=json")
    wp("option", "update", "woocommerce_coming_soon", "no")
    product = int(wp("eval", "$p = new WC_Product_Simple(); $p->set_name('Gamma Sock'); $p->set_regular_price('5'); $p->set_virtual(true); "
                             "$p->set_status('publish'); echo $p->save();"))

    def buy():
        h = http("GET", SITE + "/wp-json/wc/store/v1/cart")[2]
        cart = {"Cart-Token": h["Cart-Token"], "Nonce": h["Nonce"]}
        http("POST", SITE + "/wp-json/wc/store/v1/cart/add-item", {"id": product, "quantity": 2}, cart)
        address = {"first_name": "Test", "last_name": "Buyer", "address_1": "1 Test St", "city": "Testville", "postcode": "12345",
                   "country": "US", "state": "CA", "email": "buyer@example.test", "phone": "555"}
        return http("POST", SITE + "/wp-json/wc/store/v1/checkout", {"billing_address": address, "payment_method": "cheque"}, cart)[1].get("order_id")

    clear()
    views(1)
    order = buy()
    events = {e["type"]: e for e in queue()}
    check("view, add to cart and order", sorted(events), ["add_to_cart", "order", "page_view"])
    data = events["order"]["data"]
    check("total, currency and products", (float(data["total"]), data["currency"], data["products"]), (10.0, php("get_option('woocommerce_currency')"), [{"id": product, "quantity": 2}]))
    check("linked to the visit", events["order"]["visit"] == events["page_view"]["visit"] == events["add_to_cart"]["visit"])
    text = json.dumps(queue())
    check("nothing about the customer, no order number", [w for w in ("Buyer", "buyer@", "Test St", "Testville", '"555"', f'"{order}"') if w in text], [])
    send()
    plugin(f"Recorder::order_placed(wc_get_order({order}));")
    check("nothing is recorded from the command line, which has no visitor", queue_size(), 0)
    choices("POST", {"order_attribution": False}, admin)
    clear()
    views(1)
    buy()
    check("order link off: the order has no visit", [("visit" in e) for e in queue() if e["type"] == "order"], [False])
    choices("POST", {"sales": False}, admin)
    clear()
    views(1)
    buy()
    check("sales off: no shop events", [e["type"] for e in queue()], ["page_view"])
    choices("POST", {"sales": True, "order_attribution": True}, admin)


def main():
    e2e.start()
    admin = basic("admin", wp("user", "application-password", "create", "admin", "e2e", "--porcelain"))
    if WOO:
        wp("plugin", "install", "woocommerce", "--activate", *([] if WOO == "latest" else [f"--version={WOO}"]))
        wp("plugin", "list", fail_ok=True)  # WooCommerce redirects the first request after its activation.
        compose("exec", "-T", "cli", "sh", "-c", ": > wp-content/debug.log")
    wp("post", "create", "--post_title=Page two", "--post_name=page-two", "--post_status=publish", "--post_content=" + "<p>Text.</p>" * 80)
    wp("post", "create", "--post_title=Boots", "--post_name=boots", "--post_status=publish",
       f'--post_content=<p><a id="in" href="{SITE}/page-two/">In</a> <a id="out" href="https://other.example/shoes/?ref=secret">Out</a></p>' + "<p>Text.</p>" * 80)
    wp("plugin", "install", "/package/nitrospark.zip", "--activate")
    time.sleep(3)
    recording(admin, SITE + "/boots/")
    if WOO:
        shop(admin)
    else:
        transfer()
        outside_changes(admin)
        measure()
    existing_sites(admin)
    check("no PHP or database errors logged", e2e.debug_log(), [])
    remove()
    check("uninstall leaves nothing", (e2e.tables(), [o for o in e2e.options() if "user_roles" not in o],
          php("count(array_filter(_get_cron_array(), fn($e) => is_array($e) && preg_grep('/nitrospark/', array_keys($e))))")), ([], [], 0))


if __name__ == "__main__":
    e2e.run(main, "events")
