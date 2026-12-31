#!/usr/bin/env python3
"""End-to-end test of the author of NitroSpark's articles: both ways to connect,
updates from released versions, every choice of the setting, a lost author, an
author named in the request, view counting and uninstall, on a throwaway
WordPress in docker.

Usage: NS_ZIP=/path/to/nitrospark.zip PLAYWRIGHT_DIR=/dir/with/playwright [WOO=latest|VERSION] tests/e2e/author.py
Writes out/author.json and exits non-zero when a check fails.
"""
import json
import os
import subprocess
import sys
import time

import upgrade as e2e
from upgrade import API, KEY, SITE, VERSION, basic, callback, check, compose, connect, http, new_key, php, with_key, wp

WOO = os.environ.get("WOO", "")
UPDATE_FROM = ("1.0.2", "1.1.1")
NO_SUCH_USER = 2147483647
PNG = bytes.fromhex("89504e470d0a1a0a0000000d4948445200000001000000010802000000907753de0000000c49444154789c6348f6fe090002bc01a8697cb41f0000000049454e44ae426082")
CAPABILITIES = ["edit_others_posts", "edit_posts", "edit_published_posts", "manage_product_terms", "publish_posts",
                "read", "read_private_products", "upload_files"]
users = {}


def user(login, name, role):
    users[login] = int(wp("user", "create", login, f"{login}@example.test", f"--role={role}", f"--display_name={name}",
                          f"--user_pass={e2e.PASSWORD}", "--porcelain"))
    return basic(login, wp("user", "application-password", "create", login, "e2e", "--porcelain"))


def nitrospark():
    """The restricted user."""
    return (e2e.publishers() or [0])[0]


def author_of(post_id):
    return php(f"(int) get_post_field('post_author', {post_id})")


def article(title, status="publish", **fields):
    """Creates an article the way the platform does. Returns its answer."""
    code, body, _ = with_key("POST", "/actions/posts", {"title": title, "content": "<p>Text.</p>", "status": status, **fields})
    return {**(body if isinstance(body, dict) else {}), "http": code}


def upload(name, **fields):
    """Uploads an image the way the platform does: multipart, in the field 'file'."""
    edge = "e2e-boundary"
    parts = [f'--{edge}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k, v in fields.items()]
    parts.append(f'--{edge}\r\nContent-Disposition: form-data; name="file"; filename="{name}.png"\r\nContent-Type: image/png\r\n\r\n'.encode() + PNG + b"\r\n")
    body = b"".join(parts) + f"--{edge}--\r\n".encode()
    req = e2e.urllib.request.Request(API + "/actions/media", data=body, method="POST", headers={
        "X-NitroSpark-Key": KEY, "Content-Type": f"multipart/form-data; boundary={edge}", "User-Agent": e2e.CHROME})
    try:
        with e2e.urllib.request.urlopen(req, timeout=90) as res:
            return {**json.loads(res.read()), "http": res.status}
    except e2e.urllib.error.HTTPError as e:
        return {"http": e.code, "body": e.read().decode()[:300]}


def everything_shows(name, author):
    """An article, a draft, a scheduled article with its image: all stored, all with this author."""
    image = upload(name.replace(" ", "-"))
    made = {
        "image": image,
        "article": article(f"{name} article", featured_media=image.get("id", 0)),
        "draft": article(f"{name} draft", "draft"),
        "scheduled": article(f"{name} scheduled", "future", date="2031-01-01T10:00:00"),
    }
    check(f"{name}: image, article, draft and scheduled article are stored",
          {k: (v["http"], v.get("status", "")) for k, v in made.items()},
          {"image": (201, "inherit"), "article": (201, "publish"), "draft": (201, "draft"), "scheduled": (201, "future")})
    check(f"{name}: and have the right author", {k: author_of(v.get("id", 0)) for k, v in made.items()}, dict.fromkeys(made, author))
    return made["article"]


def setting(headers, author=None):
    status, body, _ = http("GET" if author is None else "POST", API + "/admin/author", None if author is None else {"author": author}, headers)
    return status, body


def seen(headers):
    """Author, lost and lost name of the setting."""
    body = setting(headers)[1]
    return body["author"], body["lost"], body["lost_name"]


def browser(command, name, **opts):
    r = subprocess.run(["node", str(e2e.HERE / "browser.mjs"), command, SITE, json.dumps(
        {"user": "admin", "password": e2e.PASSWORD, "out": str(e2e.OUT / "screens-author"), "name": name, **opts})],
        capture_output=True, text=True, timeout=180)
    if r.returncode:
        sys.exit("browser failed:\n" + r.stderr[-3000:])
    return json.loads(r.stdout.strip().splitlines()[-1])


def update_to_package():
    """WordPress' own updater."""
    compose("exec", "-T", "cli", "sh", "-c", "mkdir -p wp-content/mu-plugins && cp /e2e/update-offer.php wp-content/mu-plugins/", check=True)
    wp("plugin", "update", "nitrospark")
    compose("exec", "-T", "cli", "rm", "wp-content/mu-plugins/update-offer.php", check=True)
    time.sleep(3)  # The image's opcache may serve the old files for 2 seconds.


def options_left():
    return [o for o in e2e.options() if "user_roles" not in o]


def update_checks(released, admin):
    """A site connected by Olivia on a released version, updated. Ends without the plugin."""
    print(f"\n== Update from {released}")
    wp("plugin", "install", "nitrospark", f"--version={released}", "--activate")
    time.sleep(3)
    check(f"{released}: connected by Olivia", (wp("plugin", "get", "nitrospark", "--field=version"), callback(KEY, by=users["olivia"])), (released, 200))
    old, waiting = article(f"Before the update from {released}"), article(f"Draft from {released}", "draft")
    check(f"{released}: articles show NitroSpark", (author_of(old["id"]), author_of(waiting["id"])), (nitrospark(),) * 2)

    update_to_package()
    check(f"{released}: updated", wp("plugin", "get", "nitrospark", "--field=version"), VERSION)
    new = everything_shows(f"Updated from {released}", users["olivia"])
    check(f"{released}: earlier articles keep their author", (author_of(old["id"]), author_of(waiting["id"])), (nitrospark(),) * 2)
    status, changed, _ = with_key("POST", f"/actions/posts/{waiting['id']}", {"title": "Draft now public", "status": "publish"})
    check(f"{released}: publishing the earlier draft keeps its author", (status, changed.get("status"), author_of(waiting["id"])), (200, "publish", nitrospark()))
    check(f"{released}: the setting shows Olivia", seen(admin), (users["olivia"], False, ""))
    check(f"{released}: nothing was chosen for the owner", "nitrospark_author" in e2e.options(), False)

    e2e.choices("POST", {"page_views": True}, admin)
    for item in (old, new):
        e2e.beacon(item["link"], item["id"])
    top = with_key("GET", "/insights/traffic?refresh=1&limit=100")[1]["top"]["post"]
    check(f"{released}: views are counted for old and new articles, both NitroSpark's",
          {r["post_id"]: (r["pageviews"], r["is_nitrospark"]) for r in top}, {old["id"]: (1, True), new["id"]: (1, True)})

    wp("plugin", "deactivate", "nitrospark")
    wp("plugin", "uninstall", "nitrospark")
    check(f"{released}: deleted, all articles stay and show Olivia", (author_of(old["id"]), author_of(waiting["id"]), author_of(new["id"])), (users["olivia"],) * 3)
    check(f"{released}: nothing left behind", (options_left(), e2e.publishers(), php("(int) $wpdb->get_var(\"SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = '_nitrospark'\")")), ([], [], 0))


def main():
    e2e.start()
    wp("user", "update", "1", "--display_name=Adam Admin")
    admin = basic("admin", wp("user", "application-password", "create", "admin", "e2e", "--porcelain"))
    editor = basic("editor", wp("user", "application-password", "create", "editor", "e2e", "--porcelain"))
    wp("user", "update", "editor", "--display_name=Eddie Editor")
    olivia = user("olivia", "Olivia Owner", "administrator")
    user("wendy", "Wendy Writer", "author")
    user("carl", "Carl Contributor", "contributor")
    user("sam", "Sam Subscriber", "subscriber")
    if WOO:
        wp("plugin", "install", "woocommerce", "--activate", *([] if WOO == "latest" else [f"--version={WOO}"]))
        wp("plugin", "list", fail_ok=True)  # WooCommerce's setup redirect ends the first command.
        check("WooCommerce is active", wp("plugin", "get", "woocommerce", "--field=status"), "active")
        compose("exec", "-T", "cli", "sh", "-c", ": > wp-content/debug.log", check=True)  # It logs errors of its own while it installs.

    for released in UPDATE_FROM:
        update_checks(released, admin)

    print("\n== New connection from wp-admin")
    wp("plugin", "install", "/package/nitrospark.zip", "--activate")
    time.sleep(3)
    page = browser("connect", "1-connect")
    check("the Connect screen names the person who is about to connect", page, {"text": "New articles show Adam Admin as the author. You can change this later.", "wide": []})
    check("connected by Olivia", callback(KEY, by=users["olivia"]), 200)
    first = everything_shows("Connected in wp-admin", users["olivia"])
    check("an image with a title keeps its author", author_of(upload("titled", title="Boots").get("id", 0)), users["olivia"])

    print("\n== New connection by our server")
    wp("option", "delete", "nitrospark_auth_key")
    wp("option", "delete", "nitrospark_connected_by")
    check("connected with Adam's application password", connect({"auth_key": KEY}, admin)[0], 200)
    everything_shows("Connected by the server", 1)
    check("connected again by Olivia: her name from now on", connect({"auth_key": KEY + "x", "replace": True}, olivia)[0], 200)
    check("back to the first key", connect({"auth_key": KEY, "replace": True}, olivia)[0], 200)
    check("the setting shows Olivia", seen(admin), (users["olivia"], False, ""))

    print("\n== Requests stay restricted")
    unsafe = article("Unsafe", content="<p>Text.</p><script>alert(1)</script>")
    check("script is removed although the author is an administrator", (author_of(unsafe["id"]), "script" in php(f"get_post_field('post_content', {unsafe['id']})")), (users["olivia"], False))
    check("the NitroSpark role is the same as before", sorted(php("array_keys(array_filter(get_role('nitrospark_publisher')->capabilities))")), CAPABILITIES)

    print("\n== Who may change the setting")
    wendy = users["wendy"]
    check("signed out, site key, editor: read refused", [setting(h)[0] for h in ({}, {"X-NitroSpark-Key": KEY}, editor)], [401, 401, 403])
    check("signed out, site key, editor: change refused", [setting(h, wendy)[0] for h in ({}, {"X-NitroSpark-Key": KEY}, editor)], [401, 401, 403])
    refused = {"a subscriber": users["sam"], "nobody": NO_SUCH_USER, "text": "wendy", "a negative number": -1, "the NitroSpark user's own id": nitrospark()}
    check("cannot be chosen", {k: setting(admin, v)[0] for k, v in refused.items()}, dict.fromkeys(refused, 400))
    check("a change without an author is refused", http("POST", API + "/admin/author", {}, admin)[0], 400)
    check("nothing changed", (seen(admin), "nitrospark_author" in e2e.options()), ((users["olivia"], False, ""), False))

    print("\n== The setting in a browser")
    names = ["Adam Admin", "Carl Contributor", "Eddie Editor", "Olivia Owner", "Wendy Writer", "NitroSpark"]
    fine = {"options": names, "note": "", "alerts": 0, "wide": []}  # wide: what runs off the phone screen
    check("starts on Olivia, lists who can write", browser("author", "2-default"), {**fine, "shown": "Olivia Owner"})
    check("Wendy picked", browser("author", "3-other-user", pick="Wendy Writer"), {**fine, "shown": "Wendy Writer"})
    everything_shows("Wendy chosen", wendy)
    check("connected again by Adam: the choice stays", (callback(KEY), seen(admin)), (200, (wendy, False, "")))
    check("NitroSpark picked", browser("author", "4-nitrospark", pick="NitroSpark"), {**fine, "shown": "NitroSpark"})
    everything_shows("NitroSpark chosen", nitrospark())
    check("a contributor picked", (setting(admin, users["carl"])[0], author_of(article("Carl chosen")["id"])), (200, users["carl"]))
    wp("user", "update", "wendy", "--display_name=Olivia Owner")
    check("two people with one name can be told apart", [o for o in browser("author", "5-same-name")["options"] if "Olivia" in o], ["Olivia Owner (olivia)", "Olivia Owner (wendy)"])
    long_name = "Wilhelmina-Alexandra Featherstonehaugh-Cholmondeley van der Westhuizen"
    wp("user", "update", "wendy", f"--display_name={long_name}")
    setting(admin, wendy)
    long_account = {"wpc_user_name": long_name, "wpc_user_email": "wilhelmina.alexandra.featherstonehaugh.cholmondeley@westhuizen-publishing.example",
                    "wpc_total": 1, "wpc_content_items": [{"content_id": "1", "title": "How to choose walking boots that last for many winters", "status": "published",
                    "description": "What to look for before you buy.", "word_count": 1500, "created_at": "2026-12-01T10:00:00Z", "updated_at": "2026-12-02T10:00:00Z"}]}
    long_page = browser("author", "9-long-name", platform=long_account)
    check("a long name and email fit a phone", (long_page["shown"], long_page["wide"]), (long_name, []))
    wp("user", "set-role", "wendy", "subscriber")
    long_page = browser("author", "10-long-name-demoted", platform=long_account)
    check("also in the warning", (long_page["note"], long_page["wide"]), (f"{long_name} can no longer write posts. Using NitroSpark.", []))
    wp("user", "set-role", "wendy", "author")
    wp("user", "update", "wendy", "--display_name=Wendy Writer")

    print("\n== The author is named in the request")
    setting(admin, wendy)
    check("the request wins over the choice", author_of(article("Named, chosen", author=1)["id"]), 1)
    check("also for an image", author_of(upload("named", author=1).get("id", 0)), 1)
    wp("option", "delete", "nitrospark_author")
    callback(KEY, by=users["olivia"])
    check("the request wins over the default", author_of(article("Named, default", author=wendy)["id"]), wendy)
    check("an empty author counts as none", author_of(article("Empty author", author=0)["id"]), users["olivia"])
    before = php("(int) wp_count_posts()->publish")
    unknown = article("Unknown author", author=NO_SUCH_USER)
    check("an unknown author is still refused the way our server expects", (unknown["http"], unknown.get("code")), (400, "rest_invalid_author"))
    code, body, _ = with_key("POST", "/actions/posts", {"status": "publish", "author": NO_SUCH_USER})
    check("our server's test request is still refused the same way", (code, body.get("code")), (400, "rest_invalid_author"))
    code, body, _ = with_key("POST", "/actions/media")
    check("and so is its test upload", (code, body.get("code")), (400, "rest_upload_no_data"))
    check("none of them stored anything", php("(int) wp_count_posts()->publish"), before)

    print("\n== The author is only suggested, as our server does for sites that used a password before")
    suggested = {"author": 1, "author_is_default": True}
    check("no choice: the user who connected", author_of(article("Suggested, default", **suggested)["id"]), users["olivia"])
    unknown = article("Suggested, unknown", author=NO_SUCH_USER, author_is_default=True)
    check("a suggestion that does not exist stops nothing", (unknown["http"], author_of(unknown.get("id", 0))), (201, users["olivia"]))
    check("not a suggestion: the request wins", author_of(article("Not suggested", author=1, author_is_default=False)["id"]), 1)
    setting(admin, wendy)
    made = [article(f"Suggested, chosen, {status}", status, **suggested, **more) for status, more in
            (("publish", {}), ("draft", {}), ("future", {"date": "2031-01-01T10:00:00"}))]
    check("a chosen user: article, draft and scheduled article", [(m.get("status"), author_of(m["id"])) for m in made],
          [("publish", wendy), ("draft", wendy), ("future", wendy)])
    check("a plain author still wins over the choice", author_of(article("Plain, chosen", author=1)["id"]), 1)
    setting(admin, 0)
    check("NitroSpark chosen", author_of(article("Suggested, NitroSpark", **suggested)["id"]), nitrospark())
    code, body, _ = with_key("POST", "/actions/posts", {"status": "publish", "author": NO_SUCH_USER})
    check("our server's test request is refused as before", (code, body.get("code")), (400, "rest_invalid_author"))
    check("the extra field is not stored", [php(f"(int) $wpdb->get_var(\"SELECT COUNT(*) FROM {where} LIKE '%author_is_default%'\")") for where in (
        "$wpdb->posts WHERE CONCAT(post_title, post_excerpt, post_content)", "$wpdb->postmeta WHERE CONCAT(COALESCE(meta_key, ''), COALESCE(meta_value, ''))")], [0, 0])

    print("\n== Changing an existing article never changes its author")
    setting(admin, wendy)
    code, body, _ = with_key("POST", f"/actions/posts/{first['id']}", {"title": "New title"})
    check("changed, same author", (code, php(f"get_post_field('post_title', {first['id']})"), author_of(first["id"])), (200, "New title", users["olivia"]))
    code, body, _ = with_key("POST", f"/actions/posts/{first['id']}", {"title": "Newer title", "author": 1})
    check("also when the request names one", (code, php(f"get_post_field('post_title', {first['id']})"), author_of(first["id"])), (200, "Newer title", users["olivia"]))
    by_hand = int(wp("post", "create", "--post_title=By hand", "--post_status=publish", f"--post_author={wendy}", "--porcelain"))
    with_key("POST", f"/actions/posts/{by_hand}", {"content": "<p>With a link.</p>"})
    check("an article somebody wrote keeps its author", author_of(by_hand), wendy)

    print("\n== Views")
    e2e.choices("POST", {"page_views": True}, admin)
    for post_id in (first["id"], by_hand):
        e2e.beacon(f"{SITE}/?p={post_id}", post_id)
    top = with_key("GET", "/insights/traffic?refresh=1&limit=100")[1]["top"]["post"]
    check("NitroSpark's article is told apart from one written by hand", {r["post_id"]: r["is_nitrospark"] for r in top}, {first["id"]: True, by_hand: False})

    print("\n== The author may no longer write posts, or is gone")
    wp("user", "set-role", "wendy", "subscriber")
    everything_shows("Chosen user demoted", nitrospark())
    lost = {"shown": "Choose", "alerts": 0, "wide": []}
    check("the setting says so", browser("author", "6-demoted"), {**lost, "options": ["Choose", *[n for n in names if n != "Wendy Writer"]], "note": "Wendy Writer can no longer write posts. Using NitroSpark."})
    wp("user", "set-role", "wendy", "author")
    check("may write again: her name again", (seen(admin), author_of(article("Wendy is back")["id"])), ((wendy, False, ""), wendy))
    wp("option", "delete", "nitrospark_author")
    wp("user", "set-role", "olivia", "subscriber")
    everything_shows("Connected user demoted", nitrospark())
    check("also with a suggested author", author_of(article("Demoted, suggested", **suggested)["id"]), nitrospark())
    check("the setting names the connected user", seen(admin), (0, True, "Olivia Owner"))
    wp("user", "delete", "olivia", "--reassign=1", "--yes")
    everything_shows("Connected user deleted", nitrospark())
    check("also with a suggested author", author_of(article("Deleted, suggested", **suggested)["id"]), nitrospark())
    check("the setting says so", browser("author", "7-deleted"), {**lost, "options": ["Choose", *[n for n in names if n != "Olivia Owner"]], "note": "The author was deleted. Using NitroSpark."})
    check("NitroSpark picked: settled", browser("author", "8-settled", pick="NitroSpark"), {**fine, "options": [n for n in names if n != "Olivia Owner"], "shown": "NitroSpark"})
    setting(admin, wendy)
    wp("cap", "remove", "nitrospark_publisher", "edit_others_posts")
    everything_shows("Role without the right to name an author", nitrospark())
    wp("cap", "add", "nitrospark_publisher", "edit_others_posts")

    print("\n== Uninstall after the connected user is gone")
    mine = article("Kept by an administrator", author=nitrospark())["id"]
    wp("option", "update", "nitrospark_connected_by", str(users["sam"]))
    hers = article("Kept by Wendy")["id"]
    wp("plugin", "deactivate", "nitrospark")
    wp("plugin", "uninstall", "nitrospark")
    check("NitroSpark's articles go to an administrator, not to a user who cannot write; Wendy keeps hers", (author_of(mine), author_of(hers)), (1, wendy))
    check("nothing left behind", (options_left(), e2e.publishers(), php("(int) $wpdb->get_var(\"SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = '_nitrospark'\")")), ([], [], 0))
    check("no PHP or database errors logged", e2e.debug_log(), [])


if __name__ == "__main__":
    e2e.run(main, "author")
