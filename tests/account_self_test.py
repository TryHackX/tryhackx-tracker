"""A member takes their data with them, and ends the account themselves.  python tests/run.py account_self"""
import json
import re
import time
import urllib.parse
import urllib.request

import _lib
from _lib import change, check, mails, php, rows, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, account_mail_per_hour=100, account_delete_days=7, account_export_enabled=1, account_alert_days=7, comments_enabled=1, shout_enabled=1, users_require_email_verify=0)
BASE = _lib.site()
settings(site_url=BASE)
HASH = "ab" * 20
NEW = "Quiet-River-58!"


def forget_limits():
    php("foreach (glob('config/ratelimit/*') as $f) @unlink($f); @unlink('config/rate_limits.json');")


def export(who, password=_lib.MEMBER_PASS):
    """(status, headers, what came)"""
    body = json.dumps({"csrf_token": who.csrf, "current_password": password}).encode()
    try:
        with who.opener.open(urllib.request.Request(BASE + "api.php?endpoint=user_export", data=body, headers={"Content-Type": "application/json"}), timeout=60) as answer:
            return answer.status, dict(answer.headers), answer.read().decode()
    except urllib.error.HTTPError as refused:
        return refused.code, dict(refused.headers), refused.read().decode()


ann = _lib.account("se_ann", bio="A few words about me", timezone="Europe/Warsaw")
bob = _lib.account("se_bob")
me = _lib.Browser(BASE).member("se_ann")
me.page("?action=account")
low, high = sorted((ann, bob))
thread = change("INSERT INTO message_threads (u_low, u_high) VALUES (?, ?)", low, high)
for who, text in ((ann, "my own letter"), (bob, "a secret of somebody else")):
    change("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, ?, 'bbcode')", thread, who, text)
change("INSERT INTO hash_comments (info_hash, user_id, body, body_format, status, created_at) VALUES (?, ?, 'my comment', 'bbcode', 'visible', '2026-01-15 12:00:00')", HASH, ann)
change("INSERT INTO hash_comments (info_hash, user_id, body, body_format, status) VALUES (?, ?, 'their comment', 'bbcode', 'visible')", HASH, bob)
change("INSERT INTO user_favourites (user_id, info_hash) VALUES (?, ?)", ann, HASH)
made = change("INSERT INTO user_lists (user_id, name, slug, visibility, created_at) VALUES (?, 'For winter', 'for-winter', 'private', NOW())", ann)
change("INSERT INTO user_list_items (list_id, info_hash, name, added_at) VALUES (?, ?, 'Something warm', NOW())", made, HASH)
change("INSERT INTO user_friends (user_id, friend_id, status) VALUES (?, ?, 'accepted')", bob, ann)
change("INSERT INTO user_notifications (user_id, type, title, body, sender_id) VALUES (?, 'comment', 'Somebody replied', 'quoted words of theirs', ?)", ann, bob)
change("INSERT INTO shouts (user_id, body, body_format) VALUES %s" % ", ".join("(%d, 'line %d', 'bbcode')" % (ann, n) for n in range(1230)))
status, head, text = export(me, "wrong")
check("the file asks for the password", status == 403 and json.loads(text).get("code") == "wrong_password", (status, text[:200]))
status, head, text = export(me)
data = json.loads(text)
check("the file comes whole, under a name of its own", status == 200 and data.get("complete") is True and re.search(r'filename="[\w-]*se_ann-\d{4}-\d\d-\d\d\.json"', head.get("Content-Disposition", "")), (status, head))
check("… with the account and what one wrote", data["account"]["username"] == "se_ann" and data["account"]["bio"] == "A few words about me" and [c["text"] for c in data["comments"]] == ["my comment"]
      and data["favourites"][0]["info_hash"] == HASH and data["lists"][0]["name"] == "For winter" and data["list_items"][0]["torrent"] == "Something warm" and data["friends"] == [
          {**data["friends"][0], "name": "se_bob", "asked_by": "they", "status": "accepted"}] and data["messages_sent"][0]["to"] == "se_bob", data.get("friends"))
check("… and every one of many", [s["text"] for s in data["shouts"]] == ["line %d" % n for n in range(1230)], len(data["shouts"]))
check("a time says on which clock it is", re.fullmatch(r"2026-01-15T12:00:00[+-]\d\d:\d\d", data["comments"][0]["created_at"]), data["comments"][0])
check("nothing that somebody else wrote is in it", not any(words in text for words in ("a secret of somebody else", "their comment", "quoted words of theirs", "se_bob@example.org")) and "Somebody replied" in text)
check("no password is in it, and no secret of the second factor", value("SELECT pass_hash FROM users WHERE id = ?", ann) not in text and "pass_hash" not in text and "secret" not in {k for k in data})
broken = json.loads(php("$bad = []; foreach (ACCOUNT_EXPORT as $name => $sql) { try { $db->query(accountDataSql($sql, (int)$data)); } catch (Throwable $e) { $bad[$name] = $e->getMessage(); } } echo json_encode((object)$bad);", ann))
check("every section of the file can be read", broken == {}, broken)

COVERED = {"groups": "groups", "orders": "orders", "tokens": "devices", "panel_sessions": "panel_sessions", "bridge_links": "other_sites", "favourites": "favourites", "saved_searches": "saved_searches", "saved_search_hits": "saved_search_hits", "tag_favourites": "favourite_tags", "lists": "lists",
           "list_items": "list_items", "votes": "votes", "shouts": "shouts", "torrents": "torrents", "proposals": "proposals", "requests": "requests", "request_votes": "requests_supported", "tags_added": "tags",
           "tag_suggestions": "tag_suggestions", "messages": "messages_sent", "friends": "friends", "blocks": "blocked", "notifications": "notifications", "warnings": "warnings", "reports_filed": "reports",
           "message_reports": "message_reports", "pictures": "profile_pictures", "images": "images", "emotes": "emotes"}
NOT = {"mentions": "a line somebody else wrote", "shout_mentions": "who was named in a line: the line is there", "shout_pins": "a moderator's act", "shout_removals": "a moderator's act",
       "notifications_sent": "an invitation, told as a friendship", "notifications_from": "a line in somebody else's list", "tag_log": "the tags are there", "tags_blocked": "a moderator's act", "tags_made": "a name in the common list",
       "tag_categories_made": "a name in the common list", "tag_decisions": "a moderator's act", "request_support": "a counter", "request_decisions": "a moderator's act", "second_factor": "a secret", "bridge_tickets": "a key for a minute",
       "typing": "a sign for a few seconds", "conversations": "the messages are there", "image_removals": "a picture that is gone", "image_uploads": "a counter", "forum_descriptions": "the words are the forum's", "reports_about": "a report of somebody else",
       "reports_unlinked": "a report of somebody else", "warnings_given": "a moderator's act", "warnings_revoked": "a moderator's act", "antispam": "a counter", "mail": "a letter on its way", "cleanup_items": "what a moderator took down",
       "cleanups": "what a moderator took down", "cleanups_by": "a moderator's act"}
labels = json.loads(php("echo json_encode(array_keys(ACCOUNT_DATA));"))
sections = json.loads(php("echo json_encode(array_keys(ACCOUNT_EXPORT));"))
check("everything the site keeps about an account is in the file, or has a reason", [l for l in labels if l not in COVERED and l not in NOT] == [], [l for l in labels if l not in COVERED and l not in NOT])
check("… and the reasons are about things that are there", [l for l in (*COVERED, *NOT) if l not in labels and l not in ("orders",)] == [] and set(COVERED.values()) <= set(sections), [l for l in (*COVERED, *NOT) if l not in labels])
COLUMNS_NOT = {"id", "pass_hash", "pass_set", "sessions_valid_from", "shout_seen_id", "avatar_sha", "avatar_x", "avatar_y", "avatar_zoom", "cover_sha", "cover_x", "cover_y", "cover_zoom", "fav_seen_id", "comments_seen_id"}
told = json.loads(php("echo json_encode(ACCOUNT_EXPORT_USER);"))
columns = [r["Field"] for r in rows("SHOW COLUMNS FROM users")]
check("so is every column of the account itself", [c for c in columns if c not in told and c not in COLUMNS_NOT] == [] and [c for c in told if c not in columns] == [], [c for c in columns if c not in told and c not in COLUMNS_NOT])
check("the log says that the file was taken", value("SELECT COUNT(*) FROM audit_log WHERE action = 'user.export' AND target_id = 'se_ann'") == 1)
for _ in range(4):
    export(me)
check("the file is not for taking all day", export(me)[0] == 429)
settings(account_export_enabled=0)
check("switched off, there is no file and no button", export(me)[0] == 404 and 'id="acc-export"' not in me.page("?action=account")[1])
settings(account_export_enabled=1)
forget_limits()


def look(link):
    return _lib.Browser(BASE).page(link[len(BASE):] + "&lang=en")[1]


def press(link, token=None):
    who = _lib.Browser(BASE)
    who.page(link[len(BASE):] + "&lang=en")
    body = urllib.parse.urlencode({"csrf_token": who.csrf if token is None else token}).encode()
    with who.opener.open(link + "&lang=en", data=body, timeout=60) as answer:
        return answer.read().decode("utf-8", "replace")


day = lambda user: value("SELECT TIMESTAMPDIFF(HOUR, NOW(), delete_after) FROM users WHERE id = ?", user)
there = lambda user: value("SELECT COUNT(*) FROM users WHERE id = ?", user) == 1
ask = lambda who, password=_lib.MEMBER_PASS: who.post("user_delete", {"op": "ask", "current_password": password})
tick = lambda: php("accountDeleteTick($db, $cfg);")
letters = lambda name, words: [m for m in mails(name + "@example.org") if words in m["link"]]


def set_day(name):
    """An account whose day is set, and its browser."""
    user = _lib.account(name)
    who = _lib.Browser(BASE).member(name)
    who.page("?action=account")
    ask(who)
    press(letters(name, "deleteaccount")[-1]["link"])
    return user, who


check("deleting asks for the password", ask(me, "wrong")[1].get("code") == "wrong_password" and letters("se_ann", "deleteaccount") == [])
code, answer = ask(me)
letter = letters("se_ann", "deleteaccount")
check("… and sends a link; nothing is set yet", code == 200 and len(letter) == 1 and day(ann) is None, (code, answer))
page = look(letter[0]["link"])
press(letter[0]["link"], "wrong")
check("opening the link sets nothing, and neither does a press from another site", "Delete my account" in page and "se_ann" in page and day(ann) is None, page[-500:])
page = press(letter[0]["link"])
check("the button sets the day", 7 * 24 - 2 <= day(ann) <= 7 * 24 and "will be deleted on" in page and there(ann), (day(ann), page[-400:]))
warned = letters("se_ann", "action=notme")
check("a mail says so, with the day and a way back", len(warned) == 1 and "going to be deleted" in warned[0]["text"] and re.search(r"It goes on \d{4}-\d\d-\d\d", warned[0]["text"]), warned)
check("every page of the site says so to the account", all('data-account-keep' in me.page(p)[1] for p in ("", "?action=account", "?action=info")) and 'data-account-keep' not in _lib.Browser(BASE).page("")[1])
tick()
check("before the day nothing goes", there(ann))
check("one button keeps the account", me.post("user_delete", {"op": "keep"})[0] == 200 and day(ann) is None and "data-account-keep" not in me.page("")[1])
check("… and the used link does not set another day", "expired or was already used" in press(letter[0]["link"]) and day(ann) is None)

cid, theirs = set_day("se_cid")
press(letters("se_cid", "action=notme")[0]["link"])
check("“It was not me” calls it off, and the stranger is out", day(cid) is None and theirs.call("user_me")[0] == 401)
dan, own = set_day("se_dan")
own.post("user_update", {"current_password": _lib.MEMBER_PASS, "new_password": NEW})
check("so does a new password", day(dan) is None)

eva, _ = set_day("se_eva")
change("INSERT INTO hash_comments (info_hash, user_id, body, body_format, status) VALUES (?, ?, 'words that go', 'bbcode', 'visible')", HASH, eva)
change("UPDATE users SET delete_after = NOW() - INTERVAL 1 MINUTE WHERE id = ?", eva)
change("UPDATE users SET delete_after = NOW() - INTERVAL 1 MINUTE, pm_muted_until = NOW() + INTERVAL 1 DAY WHERE id = ?", bob)
tick()
check("on its day the account goes with what was its own", not there(eva) and value("SELECT COUNT(*) FROM hash_comments WHERE body = 'words that go'") == 0 and value("SELECT COUNT(*) FROM audit_log WHERE action = 'user.delete_own' AND target_id = 'se_eva'") == 1)
check("… and a last mail says so", "has been deleted" in mails("se_eva@example.org")[-1]["subject"], mails("se_eva@example.org")[-1])
check("one that is silenced by then waits", there(bob))
change("UPDATE users SET pm_muted_until = NOW() - INTERVAL 1 MINUTE WHERE id = ?", bob)
settings(account_delete_days=0)
tick()
check("switched off, nobody goes and nobody can ask", there(bob) and ask(me)[1].get("code") == "off" and 'id="acc-delete"' not in me.page("?action=account")[1])
settings(account_delete_days=7)
tick()
check("… and when the silence is over, the account goes", not there(bob))

mod = _lib.account("se_mod", ["panel.access"])
gus = _lib.account("se_gus", pm_muted_until="2099-01-01 00:00:00")
hal = _lib.account("se_hal", email_verified=0)
ida = _lib.account("se_ida")
why = {}
for name in ("se_mod", "se_gus", "se_hal", "se_ida"):
    who = _lib.Browser(BASE).member(name)
    who.page("?action=account")
    if name == "se_ida":
        change("UPDATE users SET pass_set = 0 WHERE id = ?", ida)
    why[name] = (ask(who)[1].get("code"), 'id="acc-delete" disabled' in who.page("?action=account")[1])
check("the staff, a silenced account, one without a confirmed address and one without a password cannot", why == {"se_mod": ("staff", True), "se_gus": ("restricted", True), "se_hal": ("no_address", True), "se_ida": ("no_password", True)}, why)

page = _lib.window(me)
if page:
    page.goto(BASE + "?action=account")
    page.click("#acc-export")
    page.fill("#acc-own-box input[type=password]", _lib.MEMBER_PASS)
    with page.expect_download() as got:
        page.click("#acc-own-box .btn:not(.btn-secondary)")
    with open(got.value.path(), encoding="utf-8") as f:
        check("the button on the account page saves the file", json.load(f)["account"]["username"] == "se_ann" and got.value.suggested_filename.endswith(".json"), got.value.suggested_filename)
    before = len(letters("se_ann", "deleteaccount"))
    page.click("#acc-delete")
    page.fill("#acc-own-box input[type=password]", _lib.MEMBER_PASS)
    page.click("#acc-own-box .btn:not(.btn-secondary)")
    page.wait_for_function("() => document.querySelector('#acc-own-said').textContent !== ''")
    check("… and the other one sends the link and says where to", len(letters("se_ann", "deleteaccount")) == before + 1 and "se_ann@example.org" not in page.inner_text("#acc-own-said") and "@" in page.inner_text("#acc-own-said"), page.inner_text("#acc-own-said"))
    press(letters("se_ann", "deleteaccount")[-1]["link"])
    page.goto(BASE)
    with page.expect_navigation():
        page.click("[data-account-keep]")
    check("the notice's button keeps the account", day(ann) is None and page.locator("[data-account-keep]").count() == 0 and page.errors == [], page.errors)
_lib.finish()
