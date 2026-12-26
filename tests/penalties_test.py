"""What a silence closes, what a banned member is told, and that a penalty is the one the moderator meant.  python tests/run.py penalties"""
import base64
import re

import _lib
from _lib import change, check, mails, rows, settings, value

_lib.guard()
H = ("a" * 40, "b" * 40, "c" * 40)
settings(users_enabled=1, users_require_email_verify=0, rate_limit_user_login=1000, site_email="help@example.org", site_timezone="Europe/Warsaw", antispam_enabled=0,
         tracker_mode="whitelist", whitelist_public_enabled=1, whitelist_submit_mode="users", wl_allow_description=1, comments_enabled=1, lists_enabled=1, lists_public_enabled=1, tags_enabled=1,
         avatars_enabled=1, shout_enabled=1, shout_emotes_enabled=1, profile_bio_enabled=1, profiles_enabled=1, images_enabled=1, pm_enabled=1, index_enabled=1, index_search_enabled=1,
         torrent_reports_enabled=1, auto_penalties_enabled=0, whitelist_path=_lib.FILES.replace("\\", "/") + "/whitelist")
EVERYTHING = ["index.view", "index.browse", "index.search", "content.view", "content.submit", "content.propose", "comment.view", "comment.post", "comment.edit_own", "lists.use", "lists.public", "tags.add", "tags.create",
              "profile.avatar", "profile.cover", "profile.bio", "shout.view", "shout.post", "shout.upload_emote", "content.images", "pm.send", "whitelist.view", "whitelist.add", "content.report"]
BASE = _lib.site()
settings(site_url=BASE)
owner = _lib.Browser(BASE).sign_in()
ela, ola = _lib.account("pn_ela", EVERYTHING), _lib.account("pn_ola", EVERYTHING)
for n, h in enumerate(H):
    change("INSERT INTO whitelist (info_hash, name, submitter_id) VALUES (?, ?, ?)", h, "Torrent number %d" % n, ola if n == 2 else ela)
me = _lib.Browser(BASE).member("pn_ela", session="1h")
penalty = lambda who, action, days=None, **more: owner.post("admin/moderation_action", dict({"op": "apply", "user_id": who, "action": action, "reason": "Too loud"}, **({} if days is None else {"days": days}), **more))
lift = lambda who, what: owner.post("admin/moderation_action", {"op": "lift", "user_id": who, "what": what})
ends = lambda who, column="pm_muted_until": value("SELECT TIMESTAMPDIFF(HOUR, NOW(), %s) FROM users WHERE id = ?" % column, who)
notice = lambda who: rows("SELECT title, body, link FROM user_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 1", who)[0]


def member(name, password=_lib.MEMBER_PASS):
    b = _lib.Browser(BASE)
    b.page("?action=login")
    return b.post("user_login", {"login": name, "password": password, "session": "1h"})


made = me.post("user_lists", {"op": "create", "name": "Before"})[1]
places = {
    "a description": lambda: me.post("content_submit", {"hash": H[0], "description": "Words about this torrent, long enough.", "description_format": "bbcode"}),
    "a registration with words": lambda: me.post("whitelist_submit", {"input": "d" * 40, "description": "Words about this torrent, long enough."}),
    "a comment": lambda: me.post("comment_post", {"hash": H[0], "body": "A comment"}),
    "a new list": lambda: me.post("user_lists", {"op": "create", "name": "Rude name"}),
    "a list's new name": lambda: me.post("user_lists", {"op": "edit", "id": made["id"], "name": "Rude name", "description": ""}),
    "a list's old way to a new name": lambda: me.post("user_lists", {"op": "rename", "id": made["id"], "name": "Rude name"}),
    "a list shown to everybody": lambda: me.post("user_lists", {"op": "visibility", "id": made["id"], "value": "public"}),
    "a tag": lambda: me.post("tag_add", {"hash": H[0], "name": "rude tag"}),
    "an avatar": lambda: me.upload("user_avatar", _lib.png(40, 128), op="upload"),
    "an emote": lambda: me.post("shout_emote_upload", {"code": "pnrude", "name": "x", "data": base64.b64encode(_lib.png(90, 32)).decode()}),
    "a picture": lambda: me.upload("images", _lib.png(70, 64)),
    "a line in the shoutbox": lambda: me.post("shout_post", {"body": "A line"}),
    "a message": lambda: me.post("user_messages", {"op": "send", "to": "pn_ola", "body": "A message"}),
    "the profile's description": lambda: me.post("profile_bio", {"bio": "About me"}),
}
check("a silence of a day", penalty(ela, "mute", 1)[1].get("success") is True and ends(ela) in (23, 24))
until = _lib.php("echo userDisplayTime(strtotime($db->query('SELECT pm_muted_until FROM users WHERE id = ' . (int)$data)->fetchColumn()), new DateTimeZone('Europe/Warsaw'), 'Y-m-d H:i');", ela)
said = {}
for name, do in places.items():
    code, answer = do()
    said[name] = answer.get("message") or answer.get("error")
    check("silenced: %s is refused" % name, code == 403 and "muted" in (answer.get("error"), answer.get("code")), (code, answer))
check("… everywhere with the same words, and the end in the member's own time", len(set(said.values())) == 1 and until in said["a comment"], (until, said))
check("the shoutbox and the account page say it too", said["a comment"] in me.page("")[1] + me.page("?action=shoutbox")[1] and said["a comment"] in me.page("?action=account")[1])
for what, do in {
    "hiding a list": lambda: me.post("user_lists", {"op": "visibility", "id": made["id"], "value": "private"}),
    "a report": lambda: me.post("content_report", {"kind": "torrent", "hash": H[2], "reason": "This one is broken"}),
    "a torrent without words": lambda: me.post("whitelist_submit", {"input": "e" * 40}),
    "deleting a list": lambda: me.post("user_lists", {"op": "delete", "id": made["id"]}),
}.items():
    code, answer = do()
    check("silenced: %s still works" % what, code == 200 and answer.get("success") is True, (code, answer))
check("until lifted has no date in it", penalty(ela, "mute", 0)[1].get("forever") is True and "2099" not in str(places["a comment"]()) and "2099" not in me.page("?action=account")[1] and "2099" not in str(places["a line in the shoutbox"]()))
lift(ela, "mute")
code, answer = places["a comment"]()
check("lifted, the member writes again", code == 200, (code, answer))

for bad in ("", "abc", -5, 0.9, 3651, None, True, [7]):
    code, answer = penalty(ela, "ban", **({} if bad is None else {"days": bad}))
    check("days %r are refused, nobody is banned" % (bad,), code == 400 and answer.get("error") == "days_invalid" and value("SELECT status FROM users WHERE id = ?", ela) == "active", (code, answer))
rule = {"warnings": 3, "window_days": 30, "action": "ban", "duration_days": None, "enabled": 1}
code, answer = owner.post("admin/moderation_rules", {"rules": [rule], "enabled": False})
check("nor is an empty one a rule", code == 400 and answer.get("error") == "rule_duration" and answer.get("row") == 0, (code, answer))

penalty(ela, "mute", 30)
code, answer = penalty(ela, "mute", 1)
check("a silence that would end sooner asks, and changes nothing", code == 409 and answer.get("error") == "would_shorten" and answer.get("what") == "mute" and answer.get("until") and answer.get("new") < answer.get("until") and ends(ela) > 700, (code, answer))
check("… and does it when that is meant", penalty(ela, "mute", 1, shorten=True)[1].get("success") is True and ends(ela) in (23, 24))
check("a longer one needs no question", penalty(ela, "mute", 30)[1].get("success") is True and ends(ela) > 700)
penalty(ela, "mute", 0)
code, answer = penalty(ela, "mute", 30)
check("a month is shorter than until lifted", code == 409 and answer.get("until", 0) > 4070908800, (code, answer))
lift(ela, "mute")

sent = len(mails("pn_ola@example.org"))
check("a ban of a week, as a warning", penalty(ola, "ban", 7, loud=True, reason="Spam in the comments")[1].get("success") is True)
until = _lib.php("echo userDisplayTime(strtotime($db->query('SELECT banned_until FROM users WHERE id = ' . (int)$data)->fetchColumn()), new DateTimeZone('Europe/Warsaw'), 'Y-m-d H:i');", ola)
code, answer = member("pn_ola", "Wrong-password-1!")
check("a wrong password tells nobody that the account is banned", code == 401 and "banned" not in str(answer) and until not in str(answer), (code, answer))
code, answer = member("pn_ola")
check("the right one says until when, why and where to write", code == 403 and until in answer.get("error", "") and answer.get("reason") == "Spam in the comments" and answer.get("contact") == "help@example.org", (code, answer))
box = mails("pn_ola@example.org")[sent:]
check("the same goes to the confirmed address", len(box) == 1 and all(word in box[0]["text"] for word in (until, "Spam in the comments", "help@example.org")), box)
lift(ola, "ban")
sent = len(mails("pn_ola@example.org"))
penalty(ola, "ban", 0, loud=False, reason="A note of ours")
code, answer = member("pn_ola")
check("a silent ban says neither why nor 2099, and sends nothing", code == 403 and answer.get("reason") == "" and "2099" not in str(answer) and "note of ours" not in str(answer) and len(mails("pn_ola@example.org")) == sent, (code, answer))
settings(contact_visible=0)
check("… and no address where the site shows none", member("pn_ola")[1].get("contact") == "")
settings(contact_visible=1)
lift(ola, "ban")
change("UPDATE users SET email_verified = 0 WHERE id = ?", ola)
penalty(ola, "ban", 7, loud=True)
check("no mail to an address nobody confirmed", len(mails("pn_ola@example.org")) == sent)
lift(ola, "ban")
change("UPDATE users SET email_verified = 1 WHERE id = ?", ola)
change("DELETE FROM user_warnings")
settings(auto_penalties_enabled=1)
owner.post("admin/moderation_rules", {"rules": [dict(rule, warnings=2, duration_days=30)], "enabled": True})
for _ in range(2):
    penalty(ola, "warn", loud=True)
code, answer = member("pn_ola")
check("a ban by the rules says so, at sign-in and in the mail", code == 403 and "2 " in answer.get("reason", "") and "2|30" not in str(answer) and answer["reason"] in mails("pn_ola@example.org")[-1]["text"], (code, answer))
settings(auto_penalties_enabled=0)
lift(ola, "ban")

KINDS = {"comment": "Torrent number 1", "description": "Torrent number 1", "torrent": "Torrent number 1", "shout": "", "image": "", "message": ""}
for kind, name in KINDS.items():
    for action in ("warn", "remove"):
        out = _lib.php("require_once 'includes/richtext.php'; require_once 'includes/reports.php'; userModerate($db, $cfg, $data);", {"user_id": ela, "action": action, "loud": True, "reason": "Words", "src": {"kind": kind, "id": 1, "hash": H[1] if name else "", "name": name}})
        got = notice(ela)
        wanted = _lib.php("echo langFor('en', 'notify.warn_' . $data[0] . '_' . $data[1], ['name' => $data[2]]);", ["removed" if action == "remove" else "about", kind, name])
        check("%s, %s: the notice speaks of it" % (kind, action), got["title"] == wanted and name in got["title"] and value("SELECT source_kind FROM user_warnings ORDER BY id DESC LIMIT 1") == kind
              and bool(got["link"]) == (name != "" and (kind, action) != ("torrent", "remove")), (got, wanted, out))
owner.post("admin/moderation_action", {"op": "apply", "user_id": ela, "action": "warn", "reason": "Words", "src": {"kind": "description", "id": 1, "hash": H[2]}})
check("a warning from the review queue names the torrent", "Torrent number 2" in notice(ela)["title"], notice(ela))
code, answer = owner.post("admin/moderation_action", {"op": "lift", "user_id": ela, "what": "mute", "loud": True, "note_format": "bbcode", "note": "[img]" + BASE + "i/abc.png[/img]"})
check("a note about a lift takes no picture the member could not open", code == 400 and answer.get("error") == "invalid_text", (code, answer))

change("DELETE FROM user_warnings")
change("INSERT INTO user_warnings (user_id, reason, action, loud, source_kind, by_name, created_at) VALUES (?, 'Old spam', 'ban', 1, 'manual', 'somebody', NOW() - INTERVAL 40 DAY)", ola)
change("UPDATE users SET status = 'banned', banned_until = NULL WHERE id = ?", ola)
held = lambda who: next(r for r in owner.call("admin/fetch_moderation&tab=restricted")[1]["rows"] if r["id"] == who)["ban"]
check("a ban with no end date is not blamed on an old one", held(ola)["dateless"] is True and held(ola)["warning"] is None, held(ola))
owner.post("admin/user_update", {"id": ola, "status": "active"})
owner.post("admin/user_update", {"id": ola, "status": "banned"})
check("one set on the Users page is in the log, silent, with who and when", (held(ola)["warning"] or {}).get("kind") == "users" and held(ola)["warning"]["loud"] is False and held(ola)["warning"]["by"] == "panel", held(ola))
badge = re.search(r'id="mod-restricted-badge"[^>]*>(\d*)<', owner.page("?action=admin-moderation")[1])
check("the page counts them before the tab is opened", badge and badge.group(1) == "1", badge and badge.group(0))
owner.post("admin/user_update", {"id": ola, "status": "active"})

twin = _lib.account("pn_elaxyz")
penalty(ela, "warn"), penalty(twin, "warn")
got = owner.call("admin/fetch_moderation&tab=warnings&user=%d" % ela)[1]
check("the log of one member has nobody else in it", got["total"] == 1 and {r["user"] for r in got["rows"]} == {"pn_ela"}, got["total"])

mod = _lib.account("pn_mod")
penalty(mod, "mute", 0), penalty(mod, "warn")
change("INSERT INTO user_group_members (user_id, group_id, granted_at) SELECT ?, id, NOW() - INTERVAL 1 DAY FROM user_groups WHERE slug = 'moderator'", mod)
mate = _lib.account("pn_mate")
penalty(mate, "mute", 0)
change("INSERT INTO user_group_members (user_id, group_id, granted_at) SELECT ?, id, NOW() - INTERVAL 1 DAY FROM user_groups WHERE slug = 'moderator'", mate)
panel = _lib.Browser(BASE).member("pn_mod", session="1h")
code, answer = panel.post("admin/moderation_action", {"op": "lift", "user_id": mod, "what": "mute"})
check("a moderator does not lift their own silence", code == 403 and answer.get("error") == "target_is_you" and ends(mod) is not None, (code, answer))
code, answer = panel.post("admin/moderation_action", {"op": "revoke", "id": value("SELECT id FROM user_warnings WHERE user_id = ? AND action = 'warn'", mod)})
check("… nor withdraw their own warning", code == 403 and answer.get("error") == "target_is_you" and value("SELECT COUNT(*) FROM user_warnings WHERE user_id = ? AND revoked_at IS NOT NULL", mod) == 0, (code, answer))
code, answer = panel.post("admin/moderation_action", {"op": "lift", "user_id": mate, "what": "mute"})
check("… but may lift a colleague's", code == 200 and ends(mate) is None, (code, answer))
check("and the owner lifts anybody's", lift(mod, "mute")[1].get("success") is True and ends(mod) is None)

_lib.finish()
