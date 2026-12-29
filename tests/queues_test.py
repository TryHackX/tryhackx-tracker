"""What waits for a decision: one count for the owner's mail, the health check and the panel's menu.  python tests/run.py queues"""
import html
import json
import re
import urllib.error
import urllib.request

import _lib
from _lib import account, change, check, php, rows, settings, value

_lib.guard()
_lib.keep_settings()
ON = dict(users_enabled="1", pm_enabled="1", comments_enabled="1", content_reports_comments="1", content_reports_descriptions="1", content_reports_shouts="1", tags_enabled="1", shout_enabled="1", torrent_reports_enabled="1", wl_allow_description="1",
          shout_emotes_enabled="1", wl_requests_enabled="1", whitelist_enabled="1", index_enabled="1", default_language="pl", site_name="Strona", site_email="wlasciciel@example.org",
          digest_enabled="1", digest_to="", digest_hours="1", digest_min="1", digest_last_at="0", health_token="monitor-token-0123456789")
settings(**ON)
site = _lib.site()
owner = _lib.Browser(site).sign_in()
kasia, ola = account("qu_kasia"), account("qu_ola")
H = ["%040x" % (0xabc000 + n) for n in range(9)]
asked = "require_once 'includes/queues.php'; "
counts = lambda: json.loads(php(asked + "echo json_encode(queueCounts($db, $cfg));"))
known = json.loads(php(asked + "echo json_encode(array_keys(queueList($cfg)));"))
for table in ("whitelist", "hash_content", "reports", "appeals", "message_reports", "content_reports", "hash_comments", "wl_content_edits", "wl_requests", "hash_tags", "tag_cat_suggestions", "tag_forum_map", "shout_emotes"):
    change("DELETE FROM `%s`" % table)
change("DELETE FROM tags WHERE status = 'pending'")
check("nothing waits on an empty site", set(counts().values()) == {0} and len(known) > 15, counts())

change("INSERT INTO reports (id, name, representative, company, email, objectTitle, link, infoHash, ip, checked) VALUES (1, 'A', 'B', 'C', 'a@example.org', 'T', '', ?, '127.0.0.1', 0)", H[0])
change("INSERT INTO appeals (report_id, name, email, message, infoHash, ip, status) VALUES (1, 'A', 'a@example.org', 'why', ?, '127.0.0.1', 'pending')", H[0])
change("INSERT INTO message_threads (id, u_low, u_high) VALUES (71, ?, ?)", min(kasia, ola), max(kasia, ola))
change("INSERT INTO user_messages (id, thread_id, sender_id, body, body_format) VALUES (701, 71, ?, 'x', 'bbcode')", kasia)
change("INSERT INTO message_reports (message_id, thread_id, reporter_id, reported_user_id, reason, status) VALUES (701, 71, ?, ?, 'why', 'open')", ola, kasia)
for n, kind in enumerate(("comment", "description", "shout", "image", "torrent")):
    change("INSERT INTO content_reports (kind, target_id, info_hash, author_id, reporter_id, reason, snapshot, status) VALUES (?, ?, ?, ?, ?, 'why', 'x', 'open')", kind, 0 if kind in ("description", "torrent") else 50 + n, H[1], kasia, ola)
for n in range(2):
    change("INSERT INTO hash_comments (id, info_hash, guest_tag, body, body_format, status, created_at) VALUES (?, ?, 'ab12', ?, 'plain', 'pending', NOW())", 901 + n, H[2], "Komentarz gościa <b>%d</b>" % n)
change("INSERT INTO whitelist (info_hash, name, content_status, description) VALUES (?, 'Opis', 'pending', 'x')", H[3])
change("INSERT INTO whitelist (id, info_hash, name, review_status) VALUES (8001, ?, 'Partner', 'pending')", H[4])
change("INSERT INTO wl_content_edits (whitelist_id, info_hash, description, status) VALUES (8001, ?, 'y', 'pending')", H[4])
change("INSERT INTO wl_requests (info_hash, name, user_id, created_at) VALUES (?, 'Prosba', ?, NOW())", H[5], kasia)
change("INSERT INTO tags (slug, name, status, origin, created_at) VALUES ('qu-new', 'Nowy', 'pending', 'member', NOW())")
change("INSERT INTO hash_tags (info_hash, tag, origin, added_by, created_at, pending) VALUES (?, 'x:qu-new', 1, ?, NOW(), 1)", H[3], kasia)
change("INSERT INTO tag_cat_suggestions (tag_slug, new_name, user_id, created_at) VALUES ('qu-new', 'Kat', ?, NOW())", kasia)
forum = change("INSERT INTO api_clients (label, key_id, secret_hash, tags_import) VALUES ('Forum', ?, ?, 1)", "f" * 16, "0" * 64)
change("INSERT INTO tag_forum_map (client_id, forum_slug, name, seen_at) VALUES (?, 'news', 'News', NOW())", forum)
change("INSERT INTO shout_emotes (id, code, name, mime, bytes, sha1, data, uploaded_by, approved_at) VALUES (31, 'quack', 'Quack', 'image/png', 3, ?, 'abc', ?, NULL)", "1" * 40, kasia)
now = counts()
check("every queue there is has something in it, counted once", set(now) == set(known) and all(n == (2 if q == "guests" else 1) for q, n in now.items()), now)

OWNER = "wlasciciel@example.org"


def tick():
    before = len(_lib.mails(OWNER))
    said = json.loads(php("langInit($cfg); echo json_encode(digestTick($db, $cfg));"))
    return said, _lib.mails(OWNER)[before:]


said, got = tick()
body = got[0]["text"] if got else ""
check("one mail names them all, in the language of the site", isinstance(said, dict) and said.get("sent") and len(re.findall(r"^  \* ", body, re.M)) == len(known) and "Komentarze gości do zatwierdzenia: 2" in body
      and "Odwołania: 1" in body and "digest." not in body, (said, body[:600]))
check("… with the number in good Polish", got and got[0]["subject"] == "[Strona] czeka na Ciebie %d spraw" % (len(known) + 1), got[0]["subject"] if got else "")
forms = json.loads(php("require_once 'includes/digest.php'; langInit(['default_language' => 'pl'] + $cfg); echo json_encode([plural(1, 'digest.subject', ['site' => 'S']), plural(3, 'digest.subject', ['site' => 'S']), plural(5, 'digest.subject', ['site' => 'S'])]);"))
check("one, three and five are three different sentences", forms == ["[S] czeka na Ciebie 1 sprawa", "[S] czekają na Ciebie 3 sprawy", "[S] czeka na Ciebie 5 spraw"], forms)
settings(tags_enabled="0", comments_enabled="0", digest_last_at="0")
said, got = tick()
check("what is switched off is not in it", got and "agi" not in got[0]["text"] and "omentarze" not in got[0]["text"] and "Emotki" in got[0]["text"], got[0]["text"] if got else said)
settings(tags_enabled="1", comments_enabled="1")

try:
    health = json.loads(urllib.request.urlopen(site + "?action=health&token=monitor-token-0123456789", timeout=30).read())
except urllib.error.HTTPError as e:
    health = json.loads(e.read())
check("the monitor sees the same numbers", {k: health["queues"].get(k) for k in now} == now, health["queues"])

badges = lambda who, page="admin-users": {m[0]: (json.loads(html.unescape(m[1])), m[2]) for m in re.findall(r'data-waits-page="([^"]+)" data-waits="([^"]+)" title="[^"]*">(\d*)<', who.page("?action=" + page)[1])}
mine = badges(owner)
check("each page of the panel has its own number, the same ones as in the mail", {p: v[1] for p, v in mine.items()} == {"admin": "10", "admin-whitelist": "2", "admin-moderation": "2", "admin-tags": "4", "settings": "1"}, mine)
helper = account("qu_tagger", ["panel.access", "panel.users.view", "panel.tags.view"])
seen = badges(_lib.Browser(site).member("qu_tagger"))
check("a helper sees only the number of what they may open", {p: v[1] for p, v in seen.items()} == {"admin-tags": "4"}, seen)

code, listed = owner.call("admin/content_reports&kind=comment")
check("guests' comments stand above the reported ones, as text", code == 200 and listed["held_total"] == 2 and [r["id"] for r in listed["held"]] == [901, 902] and "&lt;b&gt;0" in listed["held"][0]["html"], listed.get("held"))
reader = _lib.Browser(site)
account("qu_reader", ["panel.access", "panel.reports.comments.view"])
reader.member("qu_reader").page("?action=admin")
check("… and who may only read them decides nothing", reader.post("admin/guest_comment", {"id": 901, "op": "approve"})[0] == 403)
ok = owner.post("admin/guest_comment", {"id": 901, "op": "approve"})
gone = owner.post("admin/guest_comment", {"id": 902, "op": "delete"})
states = {r["id"]: r["status"] for r in rows("SELECT id, status FROM hash_comments")}
check("one press lets a comment through, another takes it away", ok[0] == 200 and gone[0] == 200 and states == {901: "visible", 902: "deleted"} and counts()["guests"] == 0, (ok, gone, states))
check("… a second press finds nothing to decide", owner.post("admin/guest_comment", {"id": 901, "op": "approve"})[0] == 409)
check("both are in the log, once each", value("SELECT COUNT(*) FROM audit_log WHERE action IN ('comment.approve', 'comment.delete') AND ok = 1") == 2, rows("SELECT action, summary FROM audit_log ORDER BY id DESC LIMIT 4"))

owner.page("?action=settings")
answer = owner.post("admin/shout_emotes", {"op": "enable", "id": 31})
told = rows("SELECT title FROM user_notifications WHERE user_id = ? AND type = 'emote'", kasia)
check("whoever uploaded an emote hears that it was approved", answer[0] == 200 and [t["title"] for t in told] == [":quack: jest zatwierdzona"], (answer[0], told))
change("INSERT INTO shout_emotes (id, code, name, mime, bytes, sha1, data, uploaded_by, approved_at) VALUES (32, 'quack2', 'Quack', 'image/png', 3, ?, 'abd', ?, NULL)", "2" * 40, kasia)
owner.post("admin/shout_emotes", {"op": "delete", "id": 32})
owner.post("admin/shout_emotes", {"op": "delete", "id": 31})
told = [t["title"] for t in rows("SELECT title FROM user_notifications WHERE user_id = ? AND type = 'emote' ORDER BY id", kasia)]
check("… and that it was not; an approved one that goes later is no such news", told == [":quack: jest zatwierdzona", ":quack2: nie została zatwierdzona"], told)

before = len(_lib.mails(OWNER))
out = json.loads(php("langInit($cfg); $at = time(); $was = whitelistStateRead();"
                     " $try = function (array $s, int $now) use ($db, $cfg) { whitelistStateUpdate(function (array &$x) use ($s) { $x = array_merge($x, $s); }); return whitelistFileAlarm($db, $cfg, $now); };"
                     " $out = [$try(['regen_needed' => true, 'regen_needed_since' => $at - 600, 'last_error' => 'no space', 'alarm_at' => 0], $at), $try(['regen_needed_since' => $at - 1200], $at), $try([], $at + 600), $try([], $at + 3700),"
                     " $try(['regen_needed' => false, 'regen_needed_since' => 0], $at + 9000)]; whitelistStateUpdate(function (array &$x) use ($was) { $x = $was; }); echo json_encode($out);"))
got = _lib.mails(OWNER)[before:]
check("after a quarter of an hour the owner gets one mail with the reason, then one an hour, and none when it works", out == [False, True, False, True, False] and len(got) == 2
      and "no space" in got[0]["text"] and "20 min" in got[0]["text"], (out, got))

page = _lib.window(owner)
if page is None:
    _lib.skip("the menu in a browser", "Playwright is not installed")
    _lib.finish()
change("UPDATE hash_comments SET status = 'pending' WHERE id = 902")
page.goto(site + "?action=admin")
page.click('.source-tab[data-crep-kind="comment"]')
page.wait_for_selector(".crep-guests .btn-outline-success")
number = lambda p="admin": page.locator('[data-waits-page="%s"]' % p).inner_text()
before = number()
page.click(".crep-guests .btn-outline-success")
page.wait_for_function("!document.querySelector('.crep-guests')")
check("a comment let through leaves the list and the number in the menu", int(number()) == int(before) - 1, (before, number()))
page.goto(site + "?action=admin-tags")
page.wait_for_selector("#tags-body tr td .btn-outline-success, #tags-tbody tr td .btn-outline-success, table tr td .btn-outline-success")
before = number("admin-tags")
page.locator("table tr td .btn-outline-success").first.click()
page.wait_for_function("(was) => document.querySelector('[data-waits-page=\"admin-tags\"]').innerText !== was", arg=before)
check("… and so does a tag", before == "4" and number("admin-tags") in ("3", "2"), (before, number("admin-tags")))
check("no script broke on the way", page.errors == [], page.errors)
_lib.finish()
