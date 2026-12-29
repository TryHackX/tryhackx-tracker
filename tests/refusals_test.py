"""Comments, messages, people, the shoutbox and the moderators' panel: who is refused, and that a refusal changes nothing.  python tests/run.py refusals"""
import base64
import json
import subprocess

import _lib
from _lib import check, change, rows, settings, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, comments_enabled=1, pm_enabled=1, friends_enabled=1,
         profiles_enabled=1, directory_enabled=1, shout_enabled=1, wl_allow_description=1, wl_allow_source_url=1, lists_enabled=1, rep_enabled=1, antispam_enabled=0,
         rate_limit_user_login=1000, rate_limit_pm=100000, pm_who="all")
BASE = _lib.site()
HASH, LISTED = "a1" * 20, "b2" * 20
change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at) VALUES (?, 'In the index', 'done', NOW())", HASH)
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket) VALUES (?, 'On the list', 'admin', '', '')", LISTED)
ann, bob, cat, dan = (_lib.account("rf_" + n) for n in ("ann", "bob", "cat", "dan"))
_lib.account("rf_quiet", ["index.browse", "comment.view", "shout.view"])
_lib.account("rf_mod", ["index.browse", "comment.view", "comment.moderate", "shout.view", "shout.post", "shout.moderate", "js.shout.pin", "panel.access",
                        "panel.messages.view", "panel.messages.handle", "panel.moderation.view", "panel.moderation.handle"])
as_ann, as_bob, as_cat, as_quiet, as_mod = (_lib.Browser(BASE).member("rf_" + n) for n in ("ann", "bob", "cat", "quiet", "mod"))
owner, guest = _lib.Browser(BASE).sign_in(), _lib.Browser(BASE)
reason = lambda answer: str(answer.get("error"))

code, answer = as_ann.post("comment_post", {"hash": HASH, "body": "Words of Ann about it"})
mine = value("SELECT id FROM hash_comments WHERE user_id = ?", ann)
check("a member can comment", code == 200 and mine is not None, (code, answer))
state = lambda number: rows("SELECT status, body FROM hash_comments WHERE id = ?", number)[0]
was = state(mine)
code, answer = as_bob.post("comment_delete", {"id": mine})
check("another member cannot delete it", code == 403 and state(mine) == was, (code, answer))
code, answer = as_bob.post("comment_edit", {"id": mine, "body": "Changed by Bob"})
check("… nor change it", code == 403 and state(mine) == was, (code, answer))
code, answer = as_ann.without_token("comment_delete", {"id": mine})
check("deleting needs the token", code == 403 and answer.get("code") == "csrf" and state(mine) == was, (code, answer))
code, answer = as_ann.without_token("comment_edit", {"id": mine, "body": "Without a token"})
check("changing needs the token", code == 403 and answer.get("code") == "csrf" and state(mine) == was, (code, answer))
waiting = change("INSERT INTO hash_comments (info_hash, user_id, guest_tag, body, body_format, status) VALUES (?, NULL, 'a1b2', 'Words of a guest', 'bbcode', 'pending')", HASH)
code, answer = as_mod.without_token("comment_approve", {"id": waiting})
check("letting a guest's comment in needs the token", code == 403 and state(waiting)["status"] == "pending", (code, answer))
code, answer = as_ann.post("comment_approve", {"id": waiting})
check("… and the right", code == 403 and state(waiting)["status"] == "pending", (code, answer))
code, answer = as_mod.post("comment_approve", {"id": waiting})
check("… with both it is shown", code == 200 and state(waiting)["status"] == "visible", (code, answer))
told = lambda user, kind: value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND type = ?", user, kind)
before = value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", bob)
code, answer = as_ann.post("comment_edit", {"id": mine, "body": "Words of Ann, and @rf_bob knows more"})
check("somebody named in a correction is told", code == 200 and value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", bob) == before + 1, (code, answer))
change("INSERT INTO hash_comments (info_hash, user_id, body, body_format, status) VALUES (?, ?, 'Under the listed one', 'bbcode', 'visible')", LISTED, ann)
code, answer = as_ann.call("comment_list&hash=" + LISTED)
check("comments under a torrent of the whitelist are read", code == 200 and "Under the listed one" in json.dumps(answer), (code, str(answer)[:200]))
change("UPDATE whitelist SET banned = 1 WHERE info_hash = ?", LISTED)
code, answer = as_ann.call("comment_list&hash=" + LISTED)
check("… and not once it is banned", code == 404 and "Under the listed one" not in json.dumps(answer), (code, str(answer)[:200]))

LINES = ["line one", "line two", "line three", "line four", "line five"]
for line in LINES:
    code, answer = as_ann.post("user_messages", {"op": "send", "to": "rf_bob", "body": line})
messages = [r["id"] for r in rows("SELECT id FROM user_messages ORDER BY id")]
check("messages arrive", len(messages) == 5, (code, answer))
code, answer = as_cat.post("user_messages", {"op": "report", "message": messages[3], "reason": "not mine"})
check("a message of somebody else's conversation cannot be reported", code == 404 and value("SELECT COUNT(*) FROM message_reports") == 0, (code, answer))
code, answer = as_quiet.post("user_messages", {"op": "send", "to": "rf_bob", "body": "Hello"})
check("writing needs the right to it", code == 403 and reason(answer) == "no_permission" and value("SELECT COUNT(*) FROM user_messages") == 5, (code, answer))
code, answer = as_bob.post("user_messages", {"op": "report", "message": messages[3], "reason": "rude"})
check("your own can be reported", code == 200 and value("SELECT COUNT(*) FROM message_reports") == 1, (code, answer))
code, answer = as_mod.call("admin/fetch_message_reports")
shown = json.dumps(answer)
check("a moderator reads the reported line and the one before it, not the conversation",
      code == 200 and [line in shown for line in LINES] == [False, False, True, True, False], (code, shown[:300]))
as_ann.post("user_messages", {"op": "send", "to": "rf_quiet", "body": "For the quiet one"})
last = value("SELECT MAX(id) FROM user_messages")
code, answer = as_quiet.post("user_messages", {"op": "report", "message": last, "reason": "x"})
check("reporting needs the right to it", code == 403 and reason(answer) == "no_permission" and value("SELECT COUNT(*) FROM message_reports") == 1, (code, answer))

friends = lambda: rows("SELECT user_id, friend_id, status FROM user_friends ORDER BY user_id, friend_id")
block = change("INSERT INTO user_blocks (user_id, blocked_id, hide_profile) VALUES (?, ?, 0)", bob, ann)
code, answer = as_ann.post("user_people", {"op": "follow", "user": "rf_bob"})
check("a blocked member cannot ask to be friends", code == 403 and reason(answer) == "blocked" and friends() == [], (code, answer))
change("DELETE FROM user_blocks")
code, answer = as_cat.post("user_people", {"op": "follow", "user": "rf_bob"})
check("another one can", code == 200 and friends() == [{"user_id": cat, "friend_id": bob, "status": "pending"}], (code, answer))
code, answer = as_bob.post("user_people", {"op": "decline", "user": "rf_cat"})
check("Decline takes the request away", code == 200 and friends() == [], (code, answer, friends()))
code, answer = as_quiet.post("user_people", {"op": "follow", "user": "rf_bob"})
check("friends need the right to them", code == 403 and reason(answer) == "no_permission" and friends() == [], (code, answer))
who = lambda: value("SELECT pm_who FROM users WHERE id = ?", ann)
code, answer = as_ann.post("user_privacy", {"pm_who": "friends"})
check("who may write to me is remembered", code == 200 and who() == "friends", (code, answer, who()))
code, answer = as_ann.post("user_privacy", {"pm_who": ""})
check("… and taken back", code == 200 and who() is None, (code, answer, who()))
change("UPDATE users SET profile_listed = (id <> ?) WHERE username LIKE 'rf\\_%'", cat)
code, answer = as_ann.call("user_directory&per_page=100")
shown = json.dumps(answer)
check("the directory lists who agreed, and nobody else", code == 200 and "rf_bob" in shown and "rf_cat" not in shown, (code, shown[:300]))
change("UPDATE user_notifications SET read_at = NOW()")
for one in (ann, bob):
    change("INSERT INTO user_notifications (user_id, type, title, read_at) VALUES (?, 'account', 'Read already', NOW())", one)
kept = value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", bob)
code, answer = as_ann.post("user_notifications", {"delete_read": True})
check("Delete the read ones deletes mine and nobody else's", code == 200 and value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", ann) == 0
      and value("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", bob) == kept > 0, (code, answer))

line = change("INSERT INTO shouts (user_id, body, body_format) VALUES (?, 'A line of Ann', 'bbcode')", ann)
state = lambda: rows("SELECT pinned_at IS NOT NULL AS pinned, deleted_at IS NOT NULL AS gone FROM shouts WHERE id = ?", line)[0]
code, answer = as_mod.without_token("shout_pin", {"id": line})
check("pinning a line needs the token", code == 403 and state() == {"pinned": 0, "gone": 0}, (code, answer))
code, answer = as_ann.post("shout_pin", {"id": line})
check("… and the right", code == 403 and state() == {"pinned": 0, "gone": 0}, (code, answer))
code, answer = as_mod.post("shout_pin", {"id": line})
check("… with both it is pinned", code == 200 and state() == {"pinned": 1, "gone": 0}, (code, answer))
code, answer = as_ann.without_token("shout_delete", {"id": line})
check("deleting a line needs the token", code == 403 and state()["gone"] == 0, (code, answer))
code, answer = as_bob.post("shout_delete", {"id": line})
check("… and has to be yours", code == 403 and state()["gone"] == 0, (code, answer))
code, answer = as_ann.post("shout_delete", {"id": line})
check("… then it goes", code == 200 and state()["gone"] == 1, (code, answer))
code, answer = as_quiet.call("shout_mentions&q=rf_")
check("names are suggested only to those who may write", code == 403 and "names" not in answer, (code, answer))
change("UPDATE users SET profile_listed = 1 WHERE username LIKE 'rf_%'")
change("INSERT INTO user_blocks (user_id, blocked_id, hide_profile) VALUES (?, ?, 1)", bob, ann)
code, answer = as_ann.call("shout_mentions&q=rf_")
check("… and never one who hides from you", code == 200 and "rf_cat" in answer["names"] and "rf_bob" not in answer["names"], (code, answer))
change("DELETE FROM user_blocks")

ban = lambda: rows("SELECT status, banned_until IS NULL AS for_good FROM users WHERE id = ?", dan)[0]
change("UPDATE users SET status = 'banned', banned_until = NULL WHERE id = ?", dan)
code, answer = as_mod.post("admin/moderation_action", {"op": "lift", "user_id": dan, "what": "ban"})
check("a ban without an end stays the owner's", code == 403 and reason(answer) == "ban_is_permanent" and ban() == {"status": "banned", "for_good": 1}, (code, answer))
change("UPDATE users SET banned_until = NOW() + INTERVAL 3 DAY WHERE id = ?", dan)
code, answer = as_mod.post("admin/moderation_action", {"op": "lift", "user_id": dan, "what": "ban"})
check("one with an end can be lifted", code == 200 and ban()["status"] == "active", (code, answer))

page = lambda: guest.page("?action=tos&lang=en")[1]
code, answer = owner.post("admin/page_content", {"page": "tos", "lang": "en", "op": "save", "format": "markdown", "body": "# Terms\n\nSecret draft of the owner", "enabled": False})
check("a draft of the Terms is kept", code == 200 and value("SELECT COUNT(*) FROM page_content WHERE page = 'tos' AND lang = 'en' AND enabled = 0") == 1, (code, answer))
check("… and no visitor sees it", "Secret draft" not in page())
code, answer = owner.post("admin/page_content", {"page": "tos", "lang": "en", "op": "save", "format": "markdown", "body": "# Terms\n\nSecret draft of the owner", "enabled": True})
check("published, they do", code == 200 and "Secret draft" in page(), (code, answer))
owner.post("admin/page_content", {"page": "tos", "lang": "pl", "op": "save", "format": "markdown", "body": "# Regulamin\n\nPo polsku", "enabled": True})
code, answer = owner.post("admin/page_content", {"page": "tos", "lang": "pl", "op": "reset"})
left = [r["lang"] for r in rows("SELECT lang FROM page_content WHERE page = 'tos'")]
check("Restore puts back one language and leaves the other", code == 200 and left == ["en"], (code, answer, left))

described = change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, description, description_format, content_status, content_user_id)"
                   " VALUES (?, 'Described', 'admin', '', '', 'Words of a member', 'bbcode', 'approved', ?)", "c3" * 20, ann)
words = lambda: value("SELECT description FROM whitelist WHERE id = ?", described)
code, answer = owner.post("admin/wl_content", {"op": "clear", "kind": "wl", "id": described, "password": ""})
check("deleting a description asks for the password", code == 403 and words() == "Words of a member", (code, answer))
code, answer = owner.post("admin/wl_content", {"op": "clear", "kind": "wl", "id": described, "password": _lib.ADMIN_PASS})
check("… and then deletes it", code == 200 and not words(), (code, answer, words()))
settings(bulk_mail_enabled=1)
change("UPDATE users SET bulk_optout = 1 WHERE id = ?", bob)
letter = {"op": "queue", "audience": {"mode": "selected", "ids": [ann, bob, cat]}, "subject": "News", "body": "Something new", "format": "plain", "email": True}
queue = lambda: [(r["email"], r["status"]) for r in rows("SELECT email, status FROM mail_queue ORDER BY email")]
code, answer = owner.post("admin/bulk_send", letter)
check("a letter to many asks for the password", code == 403 and queue() == [], (code, answer))
code, answer = owner.post("admin/bulk_send", {**letter, "password": _lib.ADMIN_PASS})
check("… and goes to everybody who did not sign off, once", code == 200 and (answer.get("queued"), answer.get("skipped")) == (2, 1)
      and queue() == [("rf_ann@example.org", "queued"), ("rf_cat@example.org", "queued")], (code, answer, queue()))
code, answer = owner.post("admin/bulk_send", {"op": "cancel", "batch_id": answer.get("batch_id"), "password": _lib.ADMIN_PASS})
check("Cancel stops it", code == 200 and [s for _, s in queue()] == ["skipped", "skipped"], (code, answer, queue()))

settings(antispam_enabled=1, antispam_new_days=0, antispam_captcha_after=0, tracker_mode="whitelist", whitelist_public_enabled=1, whitelist_submit_mode="users",
         whitelist_path=(_lib.FILES + "/whitelist").replace("\\", "/"),
         **{"antispam_%s_%s" % (c, k): v for c in ("description", "vote", "emote", "list") for k, v in (("burst", 1), ("steps", "600"), ("reset", 3600))})
change("DELETE FROM antispam_state")

_lib.account("rf_artist", ["shout.view", "shout.post", "shout.upload_emote"])
as_artist = _lib.Browser(BASE).member("rf_artist")
for name, user, endpoint, first, second in (
        ("ratings", as_ann, "rate_hash", {"hash": HASH, "vote": 1}, {"hash": HASH, "vote": -1}),
        ("lists", as_ann, "user_lists", {"op": "create", "name": "First"}, {"op": "create", "name": "Second"}),
        ("descriptions", as_ann, "content_submit", {"hash": HASH, "description": "What it is and why"}, {"hash": "c3" * 20, "description": "Another one, just as quickly"}),
        ("emotes", as_artist, "shout_emote_upload", {"code": "rfone", "name": "Rf one", "data": base64.b64encode(_lib.png(3)).decode()}, {"code": "rftwo", "name": "Rf two", "data": base64.b64encode(_lib.png(7)).decode()}),
        ("registrations with words", as_cat, "whitelist_submit", {"input": "d4" * 20, "description": "First words"}, {"input": "e5" * 20, "description": "Second words"})):
    code, answer = user.post(endpoint, first)
    check("%s: the first one passes" % name, code == 200, (code, str(answer)[:200]))
    code, answer = user.post(endpoint, second)
    check("%s: the next one a moment later waits" % name, code == 429, (code, str(answer)[:200]))
check("… and what was refused is not there", value("SELECT COUNT(*) FROM user_lists WHERE name = 'Second'") == 0
      and value("SELECT COUNT(*) FROM whitelist WHERE info_hash = ?", "e5" * 20) == 0)

settings(shout_keep_days=1, pm_trash_days=1)
old = change("INSERT INTO shouts (user_id, body, body_format, created_at) VALUES (?, 'From last week', 'bbcode', NOW() - INTERVAL 7 DAY)", ann)
fresh = change("INSERT INTO shouts (user_id, body, body_format) VALUES (?, 'From today', 'bbcode')", ann)
thread = rows("SELECT id, u_low FROM message_threads ORDER BY id LIMIT 1")[0]
for side in ("low", "high"):
    change("UPDATE message_threads SET u_%s_trash_upto = ?, u_%s_trashed_at = NOW() - INTERVAL 7 DAY WHERE id = ?" % (side, side), messages[-1], thread["id"])
done = subprocess.run([_lib.PHP, "tools/janitor.php"], cwd=_lib.ROOT, capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=300)
left = [r["body"] for r in rows("SELECT body FROM shouts WHERE id IN (?, ?)", old, fresh)]
check("the minute job deletes lines past their time and only those", left == ["From today"], (done.returncode, left, done.stdout[-300:]))
sides = rows("SELECT u_low_cleared_id, u_high_cleared_id, u_low_trashed_at, u_high_trashed_at FROM message_threads WHERE id = ?", thread["id"])[0]
check("… and empties the Trash of messages", list(sides.values()) == [messages[-1], messages[-1], None, None], sides)
_lib.finish()
