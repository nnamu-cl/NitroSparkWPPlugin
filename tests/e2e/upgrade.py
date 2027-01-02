#!/usr/bin/env python3
"""End-to-end test without WooCommerce: upgrade from the released version (nothing is
turned on), the defaults of a new site and how they follow the code, who may change the choices, counting, page cache, uninstall
and fresh install, on a throwaway WordPress in docker.

Usage: NS_ZIP=/path/to/nitrospark.zip PLAYWRIGHT_DIR=/dir/with/playwright tests/e2e/upgrade.py
Writes out/upgrade.json and exits non-zero when a check fails.
"""
import base64
import concurrent.futures
import json
import os
import re
import secrets
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

HERE = Path(__file__).resolve().parent
OUT = HERE / "out"
SITE = f"http://localhost:{os.environ.get('WP_PORT', '8089')}"
API = SITE + "/wp-json/nitrospark/v1"
RELEASED = "1.2.1"
VERSION = json.loads((HERE.parents[1] / "package.json").read_text())["version"]
KEY = "e2e-" + secrets.token_hex(24)
PASSWORD = secrets.token_hex(12)
AT_ONCE = 12
CHROME = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36"
BOT = "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)"
OFF = {"page_views": False, "raw_events": False, "future_activity": True, "sales": False, "order_attribution": False, "future_sales": True,
       "connected": True, "version": VERSION}
# Connected by something that does not know visitor events and order links: those wait until the owner was told (see events.py).
DEFAULTS = {**OFF, "page_views": True, "sales": True}
UNCONNECTED = {**DEFAULTS, "raw_events": True, "order_attribution": True, "connected": False}
TABLES = 5
SETTINGS = "nitrospark_insights_settings"
FEATURES = "nitrospark_data_features"

results = []


def check(name, actual, expected=True):
    ok = actual == expected
    results.append({"check": name, "ok": ok, **({} if ok else {"expected": repr(expected), "got": repr(actual)[:600]})})
    print(("ok    " if ok else "FAIL  ") + name + ("" if ok else f": expected {expected!r}, got {repr(actual)[:600]}"), flush=True)


def compose(*args, **kw):
    return subprocess.run(["docker", "compose", "-f", str(HERE / "docker-compose.yml"), *args], text=True, **kw)


def wp(*args, fail_ok=False):
    r = compose("exec", "-T", "cli", "php", "-d", "memory_limit=512M", "/usr/local/bin/wp", *args, capture_output=True)
    if r.returncode and not fail_ok:
        sys.exit(f"wp {args[0]} {args[1] if len(args) > 1 else ''} failed:\n{r.stdout}\n{r.stderr}")
    return r.stdout.strip()


def php(code):
    """Runs PHP inside WordPress without loading plugins, so looking never changes anything."""
    return json.loads(wp("eval", f"global $wpdb; echo wp_json_encode({code});", "--skip-plugins", "--skip-themes"))


def http(method, url, body=None, headers=None, ua=CHROME, raw=None):
    data = raw.encode() if raw is not None else json.dumps(body).encode() if body is not None else None
    h = {"User-Agent": ua, **({"Content-Type": "application/json"} if body is not None else {}), **(headers or {})}
    req = urllib.request.Request(url, data=data, headers=h, method=method)
    try:
        with urllib.request.urlopen(req, timeout=90) as res:
            status, text, head = res.status, res.read().decode(), res.headers
    except urllib.error.HTTPError as e:
        status, text, head = e.code, e.read().decode(), e.headers
    try:
        return status, json.loads(text), head
    except ValueError:
        return status, text, head


def with_key(method, path, body=None, key=KEY):
    return http(method, API + path, body, {"X-NitroSpark-Key": key})


def key_works(key):
    return with_key("GET", "/actions/categories?per_page=1", key=key)[0] == 200


connect_answers = []


def connect(body, headers=None):
    """Status and answer of admin/connect, or the error code when it refuses."""
    status, answer, _ = http("POST", API + "/admin/connect", body, headers)
    connect_answers.append(json.dumps(answer))
    return status, answer if status == 200 else answer.get("code") if isinstance(answer, dict) else "not JSON"


def new_key():
    return "e2e-" + secrets.token_hex(24)


def connection():
    """Fingerprint of everything the plugin stores, so 'nothing changed' can be checked without showing a key."""
    return php("md5(serialize($wpdb->get_results(\"SELECT option_name, option_value, autoload FROM $wpdb->options "
               "WHERE option_name LIKE 'nitrospark%' ORDER BY option_name\", ARRAY_A)))")


def callback(key, by=1, **allowed):
    """The connect flow that starts in wp-admin, with what was allowed on the approval screen. by: the administrator."""
    state = secrets.token_hex(16)
    wp("eval", f"set_transient('nitrospark_connect_state_{state}', {by}, 600);")
    return http("POST", API + "/callback", {"auth_key": key, "state": state, **allowed})[0]


def signed_in_admin():
    """Cookie and REST nonce of an administrator signed in to wp-admin."""
    browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor())
    form = urllib.parse.urlencode({"log": "admin", "pwd": PASSWORD}).encode()
    browser.open(SITE + "/wp-login.php", form, timeout=60).read()
    nonce = browser.open(SITE + "/wp-admin/admin-ajax.php?action=rest-nonce", timeout=60).read().decode()
    jar = next(h.cookiejar for h in browser.handlers if hasattr(h, "cookiejar"))
    return "; ".join(f"{c.name}={c.value}" for c in jar), nonce


def basic(user, app_password):
    return {"Authorization": "Basic " + base64.b64encode(f"{user}:{app_password}".encode()).decode()}


def choices(method="GET", body=None, headers=None):
    return http(method, API + "/admin/insights", body, headers)[:2]


def at_once(fn):
    with concurrent.futures.ThreadPoolExecutor(AT_ONCE) as pool:
        return list(pool.map(lambda _: fn(), range(AT_ONCE)))


def tables():
    return php("$wpdb->get_col(\"SHOW TABLES LIKE '%nitrospark%'\")")


def options():
    return php("$wpdb->get_col(\"SELECT option_name FROM $wpdb->options WHERE option_name LIKE '%nitrospark%' ORDER BY option_name\")")


def creates():
    return int(php("$wpdb->get_row(\"SHOW GLOBAL STATUS LIKE 'Com_create_table'\")->Value"))


def cron_events():
    return php("count(array_filter(_get_cron_array(), fn($e) => is_array($e) && isset($e['nitrospark_insights_daily'])))")


def rows():
    return php("$wpdb->get_results(\"SELECT * FROM {$wpdb->prefix}nitrospark_events ORDER BY id\", ARRAY_A)")


def publishers():
    return php("array_map('intval', get_users(['role' => 'nitrospark_publisher', 'fields' => 'ID']))")


def beacon(url, post_id=0, headers=None, ua=CHROME):
    body = json.dumps({"u": url, "r": "", "p": post_id})
    return http("POST", API + "/insights/hit", raw=body, headers={"Content-Type": "text/plain", **(headers or {})}, ua=ua)[0]


def visit(url, **opts):
    r = subprocess.run(["node", str(HERE / "browser.mjs"), "visit", url, json.dumps(opts)], capture_output=True, text=True, timeout=180)
    if r.returncode:
        sys.exit("browser failed:\n" + r.stderr[-3000:])
    return json.loads(r.stdout.strip().splitlines()[-1])


def stored_by(action):
    """How many page views the action stored, and what it returned."""
    before = len(rows())
    result = action()
    time.sleep(0.5)
    return len(rows()) - before, result


def publish(title, key=KEY):
    status, body, _ = with_key("POST", "/actions/posts", {"title": title, "content": "<p>Text.</p>", "status": "publish"}, key)
    return status, body if isinstance(body, dict) else {}


def debug_log():
    log = compose("exec", "-T", "cli", "sh", "-c", "cat wp-content/debug.log 2>/dev/null || true", capture_output=True).stdout
    return [line for line in log.splitlines() if re.search(r"fatal|database error|nitrospark", line, re.I)
            and "[NitroSpark] Auth" not in line]


def start():
    compose("down", "-v", "--remove-orphans", capture_output=True)
    if compose("up", "-d", "--quiet-pull").returncode:
        sys.exit("docker compose up failed")
    for _ in range(90):
        try:
            urllib.request.urlopen(SITE + "/wp-login.php", timeout=5)
            break
        except OSError:
            time.sleep(2)
    wp("core", "install", f"--url={SITE}", "--title=NS upgrade", "--admin_user=admin", f"--admin_password={PASSWORD}",
       "--admin_email=admin@example.test", "--skip-email")
    wp("rewrite", "structure", "/%postname%/")
    wp("user", "create", "editor", "editor@example.test", "--role=editor", f"--user_pass={PASSWORD}")


def connect_checks(admin, editor, url):
    """admin/connect on a fresh, unconnected site. Leaves it connected with every choice off."""
    print("\n== Connecting without wp-admin")
    connected = (200, {"connected": True, "version": VERSION})
    taken = (409, "nitrospark_already_connected")
    before = connection()
    key = new_key()
    check("signed out: refused", connect({"auth_key": key})[0], 401)
    check("editor: refused", connect({"auth_key": key}, editor)[0], 403)
    for name, bad in {"missing": {}, "empty": {"auth_key": ""}, "blank": {"auth_key": "  "}, "a list": {"auth_key": [key]},
                      "513 characters": {"auth_key": "k" * 513}}.items():
        check(f"key {name}: refused", connect(bad, admin), (400, "nitrospark_invalid_key"))
    status, answer, _ = http("POST", f"{API}/admin/connect?auth_key={key}", {"replace": True}, admin)
    check("key in the address: refused", (status, answer.get("code")), (400, "nitrospark_invalid_key"))
    check("refused calls store nothing", (connection(), publishers()), (before, []))

    keys = [new_key() for _ in range(AT_ONCE)]
    with concurrent.futures.ThreadPoolExecutor(AT_ONCE) as pool:
        answers = list(pool.map(lambda k: connect({"auth_key": k}, admin), keys))
    check(f"{AT_ONCE} different keys at once: one connects, the others get 409", (answers.count(connected), answers.count(taken)), (1, AT_ONCE - 1))
    check("only the key that was accepted works", [key_works(k) for k in keys], [a == connected for a in answers])
    account = publishers()
    check("one publisher account", len(account), 1)
    wp("option", "delete", "nitrospark_auth_key")
    wp("user", "delete", str(account[0]), "--yes")
    check(f"{AT_ONCE} calls at once with the same key all work", at_once(lambda: connect({"auth_key": key}, admin)), [connected] * AT_ONCE)
    account = publishers()
    check("one publisher account, and the key works", (len(account), key_works(key)), (1, True))
    status, article = publish("Published after connecting", key)
    check("publishing works with the new key", (status in (200, 201), http("GET", article.get("link", SITE + "/missing"))[0]), (True, 200))
    check("key is not loaded on every page, administrator noted",
          php("[$wpdb->get_var(\"SELECT autoload FROM $wpdb->options WHERE option_name = 'nitrospark_auth_key'\"), (int) get_option('nitrospark_connected_by')]"), ["off", 1])

    stored = connection()
    other = new_key()
    by_key = {"X-NitroSpark-Key": key}
    check("site key alone: refused, also with replace", [connect({"auth_key": other, "replace": r}, by_key)[0] for r in (False, True)], [401, 401])
    check("same key again: fine", connect({"auth_key": key}, admin), connected)
    check("a different key: 409", connect({"auth_key": other}, admin), taken)
    check("replace false or unclear: 409", [connect({"auth_key": other, "replace": r}, admin) for r in (False, "maybe", 2)], [taken] * 3)
    check("nothing changed, the old key still works, the other does not", (connection() == stored, key_works(key), key_works(other)), (True, True, False))
    check("replace: accepted", connect({"auth_key": other, "replace": True}, admin), connected)
    check("the new key works, the old one stopped", (key_works(other), key_works(key)), (True, False))
    check("same publisher account", publishers(), account)

    cookie, nonce = signed_in_admin()
    longest = "k" * 512
    body = {"auth_key": longest, "replace": True}
    check("signed-in administrator without a nonce: refused", connect(body, {"Cookie": cookie})[0], 401)
    check("signed-in administrator with a nonce, 512 characters: accepted", connect(body, {"Cookie": cookie, "X-WP-Nonce": nonce}), connected)
    check("the 512 character key works", key_works(longest))
    check("connecting from wp-admin still replaces the key", (callback(key), key_works(key), key_works(longest)), (200, True, False))

    check("a new site starts with the defaults, on", choices(headers=admin), (200, DEFAULTS))
    check("the defaults are not stored", php(f"get_option('{SETTINGS}')"), False)
    check("tables, daily job and script are there", (len(tables()), cron_events(), visit(url)["script"]), (TABLES, 1, 1))
    settings = API + "/admin/insights/settings"
    http("POST", settings, {"page_views": True, "sales": True, "order_attribution": True}, admin)
    check("replacing the key keeps choices that are on", (
        connect({"auth_key": other, "replace": True}, admin),
        [http("GET", settings, headers=admin)[1].get(c) for c in ("page_views", "sales", "order_attribution")]), (connected, [True] * 3))
    http("POST", settings, {"page_views": False, "sales": False, "order_attribution": False}, admin)
    used = [key, other, longest, *keys]
    check("no answer contained a key", [a for a in connect_answers if any(k in a for k in used)], [])
    log = compose("exec", "-T", "cli", "sh", "-c", "cat wp-content/debug.log 2>/dev/null || true", capture_output=True).stdout
    check("no key in the log", any(k in log for k in used), False)


def offered():
    """The choices in the address behind the Connect button, read from the real admin page."""
    cookie, _ = signed_in_admin()
    page = http("GET", SITE + "/wp-admin/admin.php?page=nitrospark", headers={"Cookie": cookie})[1]
    found = re.search(r'"connectUrl":("(?:[^"\\]|\\.)*")', page)
    query = urllib.parse.parse_qs(urllib.parse.urlparse(json.loads(found[1])).query) if found else {}
    return {c: query[c][0] for c in ("page_views", "sales") if c in query}


def approval_checks(admin, url):
    """Choices approved while connecting. Starts and ends on an unconnected site without saved choices."""
    print("\n== Approving the choices while connecting")

    def forget():
        for option in ("nitrospark_auth_key", SETTINGS, FEATURES):
            wp("option", "delete", option, fail_ok=True)

    forget()
    key = new_key()
    check("never decided: article views start on, no shop so no sales", offered(), {"page_views": "1"})
    check("opening the connect page connects and stores nothing", (choices(headers=admin), php(f"get_option('{SETTINGS}')")), ((200, UNCONNECTED), False))
    status = http("POST", API + "/callback", {"auth_key": key, "state": "0" * 32, "page_views": True, "sales": True})[0]
    check("without a valid token: refused, not connected", (status, choices(headers=admin)), (401, (200, UNCONNECTED)))
    check("allowed: connected and on", (callback(key, page_views=True, sales=True), key_works(key), choices(headers=admin)),
          (200, True, (200, {**OFF, "page_views": True, "sales": True})))
    check("counting works at once", (visit(url)["script"], len(tables()) > 0), (1, True))
    check("connecting again without an answer keeps them on", (callback(key), choices(headers=admin)), (200, (200, {**OFF, "page_views": True, "sales": True})))
    check("the site key cannot change them", with_key("POST", "/admin/insights", {"page_views": False}, key)[0], 401)
    check("switched off while connecting: off", (callback(key, page_views=False, sales=False), choices(headers=admin)), (200, (200, OFF)))
    check("and the next connect starts from that answer", offered(), {"page_views": "0"})
    forget()
    check("unclear answer: connected, both off", (callback(key, page_views="maybe", sales=True), choices(headers=admin)), (200, (200, OFF)))
    forget()


def defaults_checks(admin, url):
    """The defaults live in the code only. Starts and ends on an unconnected site without saved choices."""
    print("\n== Defaults come from the code, choices from the database")
    settings = API + "/admin/insights/settings"

    def sales_start(on):
        """What a plugin update with another default would do."""
        old, new = ("false", "true") if on else ("true", "false")
        compose("exec", "-T", "cli", "sed", "-i", f"s/'sales'  *=> {old},/'sales' => {new},/",
                "wp-content/plugins/nitrospark/includes/Insights/Settings.php", check=True)
        time.sleep(3)  # The image's opcache may serve the old file for 2 seconds.

    def all_choices():
        answer = http("GET", settings, headers=admin)[1]
        return [answer[c] for c in ("page_views", "sales", "order_attribution")]

    def forget():
        for option in ("nitrospark_auth_key", SETTINGS, FEATURES):
            wp("option", "delete", option, fail_ok=True)

    forget()
    key = new_key()
    check("a no sent along with the key: connected, that one off", (connect({"auth_key": key, "page_views": False}, admin)[0], choices(headers=admin)),
          (200, (200, {**DEFAULTS, "page_views": False})))
    check("only that answer is stored", php(f"get_option('{SETTINGS}')"), {"page_views": False})
    check("nothing is counted", (visit(url)["script"], stored_by(lambda: beacon(url))), (0, (0, 204)))
    check("before: sales start on", all_choices(), [False, True, False])
    sales_start(False)
    check("a new default reaches a setting that was never chosen, the no stays", all_choices(), [False, False, False])
    http("POST", settings, {"sales": True}, admin)
    check("a choice wins over the new default", all_choices(), [False, True, False])
    sales_start(True)
    forget()
    check("an unclear answer with the key: refused, not connected", (connect({"auth_key": key, "page_views": "maybe"}, admin), choices(headers=admin)),
          ((400, "nitrospark_invalid_choice"), (200, UNCONNECTED)))
    forget()


def main():
    start()
    admin = basic("admin", wp("user", "application-password", "create", "admin", "e2e", "--porcelain"))
    editor = basic("editor", wp("user", "application-password", "create", "editor", "e2e", "--porcelain"))

    print("\n== The released version, connected and publishing")
    wp("plugin", "install", "nitrospark", f"--version={RELEASED}", "--activate")
    check("released version installed from WordPress.org", wp("plugin", "get", "nitrospark", "--field=version"), RELEASED)
    check("connected through the real callback, both switched off", callback(KEY, page_views=False, sales=False), 200)
    status, first = publish("Published before the update")
    check("publishing works before the update", status in (200, 201) and first.get("id", 0) > 0)
    users_before, publisher = php("(int) count_users()['total_users']"), publishers()
    check("one publisher account", len(publisher), 1)

    print("\n== Update with WordPress' own updater, then many requests at the same moment")
    compose("exec", "-T", "cli", "sh", "-c", "mkdir -p wp-content/mu-plugins && cp /e2e/update-offer.php wp-content/mu-plugins/", check=True)
    wp("plugin", "update", "nitrospark")
    compose("exec", "-T", "cli", "rm", "wp-content/mu-plugins/update-offer.php", check=True)
    created = creates()
    time.sleep(3)  # The image's opcache may serve the old files for 2 seconds.
    check("updated to the packaged version", wp("plugin", "get", "nitrospark", "--field=version"), VERSION)
    check("still active", wp("plugin", "get", "nitrospark", "--field=status"), "active")
    check(f"{AT_ONCE} requests at once after the update all work",
          at_once(lambda: with_key("GET", "/actions/categories?per_page=1")[0]), [200] * AT_ONCE)
    check(f"{AT_ONCE} page views at once after the update all work", at_once(lambda: http("GET", SITE + "/")[0]), [200] * AT_ONCE)
    check("same publisher account, no duplicates", publishers(), publisher)
    check("no users added", php("(int) count_users()['total_users']"), users_before)
    status, second = publish("Published after the update")
    check("publishing works after the update", status in (200, 201) and second.get("id", 0) > 0)
    check("the new article is public", http("GET", second.get("link", SITE + "/missing"))[0], 200)
    check("the earlier article is still public", http("GET", first.get("link", SITE + "/missing"))[0], 200)

    print("\n== Nothing new is switched on by the update")
    check("choices are off, still connected", choices(headers=admin), (200, OFF))
    check("the owner chose that, so connecting again offers the same", offered(), {"page_views": "0"})
    check("no tables created", tables(), [])
    check("no CREATE TABLE ran", creates() - created, 0)
    check("only the owner's choice is stored", [o for o in options() if "insights" in o or "nitrospark_ins" in o], ["nitrospark_insights_checked", SETTINGS])
    check("no daily job", cron_events(), 0)
    url, post_id = second["link"], second["id"]
    seen = visit(url)
    check("no script and no request in a real browser", (seen["script"], seen["beacons"]), (0, 0))
    check("a direct beacon is ignored", (beacon(url, post_id), tables()), (204, []))
    status, traffic, _ = with_key("GET", "/insights/traffic")
    check("views endpoint answers off and empty", (status, traffic.get("tracking_enabled"), traffic["top"]["post"], traffic["totals"]["pageviews"]), (200, False, [], 0))
    status, sales, _ = with_key("GET", "/insights/sales")
    check("sales endpoint refuses the site key", (status, sales.get("code")), (403, "nitrospark_sales_off"))

    print("\n== Who may read and change the choices")
    on = {"page_views": True}
    check("signed out: read refused", choices()[0], 401)
    check("signed out: change refused", choices("POST", on)[0], 401)
    check("site key: read refused", choices(headers={"X-NitroSpark-Key": KEY})[0], 401)
    check("site key: change refused", choices("POST", on, {"X-NitroSpark-Key": KEY})[0], 401)
    check("site key: change of the extra settings refused", http("POST", API + "/admin/insights/settings", on, {"X-NitroSpark-Key": KEY})[0], 401)
    check("editor: read refused", choices(headers=editor)[0], 403)
    check("editor: change refused", choices("POST", on, editor)[0], 403)
    check("administrator: unclear value refused", choices("POST", {"page_views": "maybe"}, admin)[0], 400)
    check("administrator: one bad value changes nothing", (choices("POST", {"page_views": True, "sales": "x"}, admin)[0], choices(headers=admin)), (400, (200, OFF)))
    check("administrator: empty change is harmless", choices("POST", {}, admin), (200, OFF))
    check("administrator: sales alone", choices("POST", {"sales": True}, admin), (200, {**OFF, "sales": True}))
    check("sales choice does not start counting", (visit(url)["script"], tables()), (0, []))
    status, sales, _ = with_key("GET", "/insights/sales")
    check("sales allowed, WooCommerce missing: clear answer", (status, sales.get("code")), (503, "nitrospark_no_woocommerce"))
    check("administrator: sales off again", choices("POST", {"sales": False}, admin), (200, OFF))
    check("sales refused again at once", with_key("GET", "/insights/sales")[0], 403)

    print("\n== Turning counting on creates the tables once")
    created = creates()
    answers = at_once(lambda: choices("POST", on, admin))
    check(f"{AT_ONCE} switch-on requests at once all work", answers, [(200, {**OFF, "page_views": True})] * AT_ONCE)
    check("all tables", len(tables()), TABLES)
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        lost = 0
        for _ in range(10):  # Two different switches at the same moment, from both off.
            choices("POST", {"page_views": False, "sales": False}, admin)
            list(pool.map(lambda change: choices("POST", change, admin), ({"page_views": True}, {"sales": True})))
            lost += choices(headers=admin) != (200, {**OFF, "page_views": True, "sales": True})
    check("two switches changed at once: both are kept, 10 times out of 10", lost, 0)
    choices("POST", {"sales": False}, admin)
    check("each table was created exactly once", creates() - created, TABLES)
    check("one daily job", cron_events(), 1)
    php("array_map([$wpdb, 'query'], array_map(fn($t) => \"DROP TABLE $t\", $wpdb->get_col(\"SHOW TABLES LIKE '%nitrospark%'\")))")
    php("delete_option('nitrospark_insights_db_version')")
    created = creates()
    check(f"tables missing: {AT_ONCE} page views at once all work", at_once(lambda: http("GET", url)[0]), [200] * AT_ONCE)
    check("tables came back, each created exactly once", (len(tables()), creates() - created), (TABLES, TABLES))

    print("\n== What is counted, in a real browser")
    n, seen = stored_by(lambda: visit(url + "?utm_source=News&email=someone@example.test"))
    check("a normal visit is counted once", (seen["script"], seen["beacons"], n), (1, 1, 1))
    check("no cookies and nothing stored in the browser", (seen["cookies"], seen["storage"]), ([], []))
    row = rows()[-1]
    check("stored fields", sorted(row), sorted(["id", "ts", "day", "visitor", "is_entry", "path", "post_id", "referrer", "utm_source", "utm_medium", "utm_campaign", "device", "country"]))
    check("article, path and tag stored, other query parts dropped",
          (int(row["post_id"]), row["path"], row["utm_source"], "someone" in json.dumps(row)), (post_id, "/published-after-the-update/", "news", False))
    for name, opts in {
        "Do Not Track": {"navigator": {"doNotTrack": "1"}},
        "Global Privacy Control": {"navigator": {"globalPrivacyControl": True}},
        "automated browser": {"automation": True},
    }.items():
        n, seen = stored_by(lambda: visit(url, **opts))
        check(f"{name}: nothing sent, nothing stored", (seen["beacons"], n), (0, 0))
    n, _ = stored_by(lambda: beacon(url, post_id))
    check("control: a plain beacon is stored", n, 1)
    for name, kw in {
        "Do Not Track header": {"headers": {"DNT": "1"}},
        "Global Privacy Control header": {"headers": {"Sec-GPC": "1"}},
        "known bot": {"ua": BOT},
        "prefetch": {"headers": {"Sec-Purpose": "prefetch"}},
    }.items():
        n, status = stored_by(lambda: beacon(url, post_id, **kw))
        check(f"{name}: refused by the server too", (status, n), (204, 0))
    n, _ = stored_by(lambda: beacon("https://other.example/", post_id))
    check("another site's address is refused", n, 0)
    for user in ("editor", "admin"):
        n, seen = stored_by(lambda: visit(url, user=user, password=PASSWORD))
        check(f"signed-in {user}: no script, nothing stored", (seen["script"], n), (0, 0))
    n, _ = stored_by(lambda: visit(url, user="editor", password=PASSWORD, forceBeacon=post_id))
    check("signed-in editor on a cached page that has the script: not stored", n, 0)
    draft = int(wp("post", "create", "--post_title=Secret plan", "--post_status=draft", "--porcelain"))
    beacon(SITE + "/?p=1", draft)
    check("an unpublished post id is not kept", int(rows()[-1]["post_id"]), 0)

    print("\n== Reading views per article")
    beacon(first["link"], first["id"])
    status, traffic, _ = with_key("GET", "/insights/traffic?refresh=1&limit=100")
    by_id = {p["post_id"]: p for p in traffic["top"]["post"]}
    want = {pid: sum(int(r["post_id"]) == pid for r in rows()) for pid in (first["id"], post_id)}
    check("schema 1, counting on", (status, traffic["schema"], traffic["tracking_enabled"]), (200, 1, True))
    check("views per article match the stored views", {k: v["pageviews"] for k, v in by_id.items()}, want)
    a = by_id[post_id]
    check("article has id, address and path", (a["url"], a["path"], a["is_nitrospark"]), (url, "/published-after-the-update/", True))
    check("path is the same as in the page list", a["path"] in [p["value"] for p in traffic["top"]["page"]])
    check("the unpublished title is not sent", "Secret plan" in json.dumps(traffic), False)
    check("visitor codes are not sent", any(r["visitor"] in json.dumps(traffic) for r in rows()), False)
    pages = [with_key("GET", f"/insights/traffic?limit=1&page={p}")[1] for p in (1, 2, 3)]
    check("one article per page, none twice", [[r["post_id"] for r in p["top"]["post"]] for p in pages], [[post_id], [first["id"]], []])
    check("number of articles given", pages[0]["paging"], {"page": 1, "limit": 1, "posts_total": 2})
    (OUT / "traffic-upgrade.json").write_text(json.dumps(traffic, indent=2))

    print("\n== Page cache")
    wp("plugin", "install", "cache-enabler", "--activate")
    time.sleep(3)  # It changes wp-config.php, which the opcache keeps for 2 seconds.
    http("GET", url)
    status, html, head = http("GET", url)
    check("the page comes from the cache", (head.get("X-Cache-Handler"), "ns-insights.js" in html), ("cache-enabler-engine", True))
    n, _ = stored_by(lambda: [visit(url), visit(url)])
    check("two visits to a cached page are both counted", n, 2)
    n, _ = stored_by(lambda: visit(url, navigator={"doNotTrack": "1"}))
    check("Do Not Track works on a cached page", n, 0)

    print("\n== Turning counting off")
    check("switched off", choices("POST", {"page_views": False}, admin), (200, OFF))
    n, seen = stored_by(lambda: visit(url))
    check("a cached page that still has the script stores nothing", (seen["script"], n), (1, 0))
    wp("cache-enabler", "clear")
    wp("plugin", "deactivate", "cache-enabler")
    seen = visit(url)
    check("script gone", (seen["script"], seen["beacons"]), (0, 0))
    status, traffic, _ = with_key("GET", "/insights/traffic")
    check("stored views can no longer be read", (status, traffic["tracking_enabled"], traffic["top"]["post"]), (200, False, []))

    print("\n== Going back to the released version, and forward again")
    choices("POST", {"page_views": True, "sales": True}, admin)
    wp("plugin", "install", "nitrospark", f"--version={RELEASED}", "--force")
    time.sleep(3)
    status, third = publish("Published after going back")
    check("released version works again, no reconnect needed",
          (wp("plugin", "get", "nitrospark", "--field=version"), status in (200, 201), publishers()), (RELEASED, True, publisher))
    check("and still counts", (visit(third["link"])["script"], with_key("GET", "/insights/traffic")[0]), (1, 200))
    wp("plugin", "install", "/package/nitrospark.zip", "--force")
    time.sleep(3)
    check("forward again: connected, the owner's choices kept", choices(headers=admin), (200, DEFAULTS))

    print("\n== Uninstall")
    wp("plugin", "deactivate", "nitrospark")
    check("daily job stopped on deactivation", cron_events(), 0)
    wp("plugin", "uninstall", "nitrospark")
    check("tables removed", tables(), [])
    check("options removed", [o for o in options() if "user_roles" not in o], [])
    check("publisher account removed", publishers(), [])
    check("articles kept", (http("GET", first["link"])[0], http("GET", url)[0]), (200, 200))

    print("\n== Update from 1.2.0, where a setting that was never chosen was off")
    for name, answer, after, starts in (
        ("never chosen: off until the owner was told", {}, OFF, "1"),
        ("both chosen on: stays on", {"page_views": True, "sales": True}, DEFAULTS, "1"),
        ("both chosen off: stays off", {"page_views": False, "sales": False}, OFF, "0"),
    ):
        wp("plugin", "install", "nitrospark", "--version=1.2.0", "--activate")
        time.sleep(3)
        check(f"1.2.0 connected, {name.split(':')[0]}", (callback(KEY, **answer), choices(headers=admin)), (200, (200, {**{k: after[k] for k in ("page_views", "sales", "connected")}, "version": "1.2.0"})))
        wp("plugin", "install", "/package/nitrospark.zip", "--force")
        time.sleep(3)
        check(name, choices(headers=admin), (200, after))
        check("the key still works, and connecting again starts from that", (key_works(KEY), offered()), (True, {"page_views": starts}))
        wp("plugin", "deactivate", "nitrospark")
        wp("plugin", "uninstall", "nitrospark")

    print("\n== Fresh install")
    wp("plugin", "install", "/package/nitrospark.zip", "--activate")
    time.sleep(3)
    check("starts on, not connected", choices(headers=admin), (200, UNCONNECTED))
    check("nothing is counted before the site is connected", (visit(url)["script"], beacon(url), tables(), cron_events()), (0, 204, [], 0))
    connect_checks(admin, editor, url)
    wp("option", "delete", "nitrospark_auth_key")
    fresh = {**OFF, "connected": False}  # connect_checks switched both off
    check("without a key the site is not connected", choices(headers=admin), (200, fresh))
    check("choice can be made before connecting", choices("POST", on, admin), (200, {**fresh, "page_views": True}))
    check("but nothing is counted until connected", stored_by(lambda: (visit(url)["script"], beacon(url, post_id))), (0, (0, 204)))
    approval_checks(admin, url)
    defaults_checks(admin, url)
    # approval_checks sends one unclear answer on purpose; nothing else may be in the log.
    check("no PHP or database errors logged, only the refused answer", [line.split("[NitroSpark] ")[-1] for line in debug_log()],
          ["Connected, but the data choices were not saved: page_views must be true or false."])


def run(test, name):
    """Runs a test, removes the containers, writes out/<name>.json and exits non-zero when a check failed."""
    OUT.mkdir(exist_ok=True)
    try:
        test()
    finally:
        compose("logs", "--no-color", "--tail=60", "wordpress") if any(not r["ok"] for r in results) else None
        if "--keep" not in sys.argv:
            compose("down", "-v", "--remove-orphans", capture_output=True)
        failed = [r for r in results if not r["ok"]]
        (OUT / f"{name}.json").write_text(json.dumps({"checks": len(results), "failed": failed, "results": results}, indent=2))
        print(f"\n{len(results)} checks, {len(failed)} failed")
    sys.exit(1 if failed else 0)


if __name__ == "__main__":
    run(main, "upgrade")
