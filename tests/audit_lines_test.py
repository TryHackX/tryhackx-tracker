"""The log of the panel: one act is one line, which says what was done to what in the reader's language, and never a secret.  python tests/run.py audit_lines"""
import json
import os

import _lib
from _lib import change, check, rows, settings, value

_lib.guard()
settings(users_enabled=1, rate_limit_user_login=1000, tracker_mode="whitelist", api_enabled=1, shout_enabled=1, shout_emotes_enabled=1, tags_enabled=1, comments_enabled=1,
         pm_enabled=1, backup_cmd="", wl_req_enabled=1, index_enabled=1, wl_allow_description=1, default_language="pl", login_lockout_attempts=50, site_email="site@example.org")
BASE = _lib.site()
OWNER = value("SELECT id FROM users WHERE username = ?", _lib.ADMIN_USER)
PASS, NEW = _lib.ADMIN_PASS, "Another-Pass-9x!"
SENDER = "Zgloszona Osoba"
SECRETS = [PASS, NEW, _lib.MEMBER_PASS, "zgloszona@example.org", SENDER, "bardzo prywatne slowa"]

for name in ("al_ann", "al_bob", "al_eve"):
    _lib.account(name)
id_of = lambda name: value("SELECT id FROM users WHERE username = ?", name)
owner = _lib.Browser(BASE).sign_in()
last = lambda: value("SELECT COALESCE(MAX(id), 0) FROM audit_log")
no_act, no_words, no_target, double, unfiled, leaked, wrong = [], [], [], [], [], [], []


def act(endpoint, body=None, action=None, target=None, who=None, expect=200):
    """One request; what it left in the log is looked at together with all the others, at the end."""
    before = last()
    code, answer = (who or owner).post(endpoint, body or {})
    new = rows("SELECT * FROM audit_log WHERE id > ? ORDER BY id", before)
    here = "%s %s" % (endpoint, json.dumps({k: v for k, v in (body or {}).items() if k in ("op", "action", "status")}))
    if code != expect:
        wrong.append("%s answered %s %s" % (here, code, str(answer)[:200]))
    if len(new) != 1:
        double.append("%s: %d lines (%s)" % (here, len(new), ", ".join(r["action"] for r in new)))
        if not new:
            return answer
    line = new[-1]
    if action and line["action"] != action or bool(line["ok"]) != (expect < 400):
        no_act.append("%s: %s, ok %s" % (here, line["action"], line["ok"]))
    if line["action_group"] == "other":
        unfiled.append("%s: %s" % (here, line["action"]))
    if not line["target_id"] or (target is not None and str(target) not in line["target_id"]):
        no_target.append("%s: %r" % (here, line["target_id"]))
    if not line["summary"].strip() or line["summary"] == endpoint or endpoint.split("/")[-1] in line["summary"]:
        no_words.append("%s: %r" % (here, line["summary"]))
    found = [s for s in SECRETS + [answer.get("bearer"), answer.get("secret")] if s and s in json.dumps(new, ensure_ascii=False).replace("\\/", "/")]
    if found:
        leaked.append("%s: %s" % (here, len(found)))
    return answer


H = ["%02x" % n * 20 for n in range(1, 40)]
act("admin/user_create", {"username": "al_made", "email": "al_made@example.org", "password": NEW, "status": "active", "verify": "auto"}, "user.create", "al_made")
act("admin/user_update", {"id": id_of("al_made"), "status": "banned"}, "user.update", "al_made")
act("admin/user_update", {"id": id_of("al_made"), "password": NEW + "x"}, "user.update", "al_made")
act("admin/user_update", {"id": id_of("al_made"), "email": "taken@example.org", "status": "active"}, "user.update", "al_made")
act("admin/user_notify", {"id": id_of("al_made"), "title": "Hej", "body": "bardzo prywatne slowa"}, "user.notify", "al_made")
made = act("admin/group_save", {"slug": "al_club", "name": "Klub", "permissions": {"index.browse": True}}, "group.save", "al_club")["id"]
act("admin/group_save", {"id": made, "slug": "al_club", "name": "Klub", "permissions": {"index.view": True}}, "group.save", "al_club")
act("admin/user_grant", {"id": id_of("al_made"), "group": "al_club", "duration": "7d"}, "user.grant", "al_made")
refused = act("admin/user_grant", {"id": id_of("al_made"), "group": "al_club", "duration": "nigdy"}, "user.grant", "al_made", expect=400)
check("a refused grant says why, not that it was given", value("SELECT summary FROM audit_log ORDER BY id DESC LIMIT 1") == refused["error"], (refused, rows("SELECT summary FROM audit_log ORDER BY id DESC LIMIT 1")))
act("admin/user_revoke", {"id": id_of("al_made"), "group_id": made}, "user.revoke", "al_made")
act("admin/group_delete", {"id": made}, "group.delete", "al_club")
act("admin/moderation_action", {"op": "apply", "action": "mute", "user_id": id_of("al_bob"), "days": 3, "loud": True, "reason": "spam"}, "user.warn", "al_bob")
act("admin/moderation_action", {"op": "lift", "what": "mute", "user_id": id_of("al_bob"), "loud": True}, "user.lift", "al_bob")
act("admin/moderation_action", {"op": "revoke", "id": value("SELECT MAX(id) FROM user_warnings WHERE user_id = ?", id_of("al_bob"))}, "warning.revoke", "al_bob")
act("admin/moderation_rules", {"rules": [{"warnings": 3, "window_days": 30, "action": "mute", "duration_days": 7, "enabled": True}], "enabled": False}, "autopenalty.rules")
act("admin/user_delete", {"id": id_of("al_made"), "confirm_password": PASS}, "user.delete", "al_made")
key = act("admin/api_client_create", {"label": "al_key", "scope": "whitelist"}, "api_client.create", "al_key")["id"]
act("admin/api_client_update", {"id": key, "enabled": 0}, "api_client.update", "al_key")
act("admin/api_client_rotate", {"id": key}, "api_client.rotate", "al_key")
act("admin/api_client_delete", {"id": key}, "api_client.delete", "al_key")
act("admin/api_ban_add", {"ip": "203.0.113.5", "days": 3}, "api_ban.add", "203.0.113.5")
act("admin/api_ban_lift", {"id": value("SELECT MAX(id) FROM api_bans")}, "api_ban.lift", "203.0.113.5")
act("admin/whitelist_add", {"input": "\n".join(H[:6])}, "whitelist.add", H[0])
act("admin/whitelist_ban", {"hashes": H[:2], "reason": "test"}, "whitelist.ban", H[0])
act("admin/whitelist_unban", {"hash": H[0]}, "whitelist.unban", H[0])
act("admin/banned_add", {"input": H[2]}, "blacklist.add", H[2])
act("admin/whitelist_delete", {"ids": [value("SELECT id FROM whitelist WHERE info_hash = ?", H[3])]}, "whitelist.delete", H[3])
change("UPDATE whitelist SET review_status = 'pending' WHERE info_hash IN (?, ?)", H[4], H[5])
act("admin/whitelist_review", {"op": "approve", "hashes": [H[4]]}, "whitelist.review", H[4])
act("admin/whitelist_review", {"op": "reject", "ids": [value("SELECT id FROM whitelist WHERE info_hash = ?", H[5])]}, "whitelist.review", H[5])
for n, op in enumerate(("approve", "reject")):
    asked = change("INSERT INTO wl_requests (info_hash, name, status, open_slot, user_id, note, supporters, created_at) VALUES (?, 'Film', 'open', 1, ?, 'x', 1, NOW())", H[6 + n], id_of("al_ann"))
    act("admin/wl_request_act", {"op": op, "id": asked}, "whitelist.request_" + op, H[6 + n])
change("INSERT INTO index_hashes (info_hash, name) VALUES (?, 'x'), (?, 'y')", H[8], H[9])
act("admin/index_promote", {"hashes": [H[8]]}, "index.promote", H[8])
act("admin/index_delete", {"hashes": [H[9]]}, "index.delete", H[9])
for n in range(5):
    change("INSERT INTO reports (id, name, representative, company, email, objectTitle, link, infoHash, ip) VALUES (?, ?, 'x', 'Firma', 'zgloszona@example.org', 'Film', '', ?, '203.0.113.9')", 71 + n, SENDER, H[10 + n])
act("admin/change_status", {"id": 71}, "report.status", 71)
act("admin/update_field", {"id": 71, "field": "company", "value": "Firma Druga"}, "report.edit", 71)
act("admin/delete_report", {"id": 71}, "report.delete", 71)
act("admin/restore_report", {"id": 71}, "report.restore", 71)
act("admin/block_hash", {"id": 72}, "report.block", 72)
act("admin/delete_permanently", {"id": 73, "password": PASS, "source": "reports", "reason": ""}, "report.erase", 73)
act("admin/send_email", {"id": 74, "message": "bardzo prywatne slowa"}, "report.email", 74)
act("admin/forget_person", {"kind": "report", "id": 72}, "report.forget", 72)
change("UPDATE reports SET checked = 1 WHERE id = 71")
act("admin/delete_all", {}, "report.delete_all", 71)
for n, status in enumerate(("accepted", "rejected")):
    change("INSERT INTO appeals (id, infoHash, name, email, message, ip) VALUES (?, ?, ?, 'zgloszona@example.org', 'x', '203.0.113.9')", 81 + n, H[16 + n], SENDER)
    act("admin/resolve_appeal", {"id": 81 + n, "status": status}, "appeal.resolve", 81 + n)
act("admin/restore_appeal", {"id": 82}, "appeal.restore", 82)
change("INSERT INTO whitelist (info_hash, name, description, description_format, content_status, content_user_id, created_at) VALUES (?, 'Opisany', 'slowa', 'bbcode', 'pending', ?, NOW())", H[20], id_of("al_ann"))
item = value("SELECT id FROM whitelist WHERE info_hash = ?", H[20])
act("admin/wl_content", {"op": "reject", "id": item, "kind": "wl"}, "content.reject", H[20])
act("admin/wl_content", {"op": "approve", "id": item, "kind": "wl"}, "content.approve", H[20])
act("admin/wl_content", {"op": "bulk", "action": "reject", "items": [{"kind": "wl", "id": item}]}, "content.bulk_reject", H[20])
act("admin/wl_content", {"op": "clear", "id": item, "kind": "wl", "password": PASS}, "content.delete", H[20])
tag = change("INSERT INTO tags (slug, name, status, origin, created_at) VALUES ('al-tag', 'Nowy tag', 'pending', 'member', NOW())")
for op in ("approve", "hide", "unhide", "delete"):
    act("admin/tag_action", {"op": op, "ids": [tag]}, "tags." + op, "Nowy tag")
act("admin/tag_action", {"op": "cat_add", "name": "Nowa kategoria"}, "tags.cat_add", "Nowa kategoria")
emote = rows("SELECT id, code FROM shout_emotes LIMIT 1")
if emote:
    act("admin/shout_emotes", {"op": "disable", "id": emote[0]["id"]}, "shout.emote_change", emote[0]["code"])
    act("admin/shout_emotes", {"op": "enable", "id": emote[0]["id"]}, "shout.emote_change", emote[0]["code"])
held = change("INSERT INTO shout_emotes (code, name, mime, bytes, enabled, uploaded_by, sha1, data) VALUES ('alheld', 'Czeka', 'image/png', 1, 0, ?, ?, 'x')", id_of("al_ann"), "a" * 40)
act("admin/shout_emotes", {"op": "enable", "id": held}, "shout.emote_approve", "alheld")
act("admin/shout_emotes", {"op": "rename", "id": held, "name": "Inna"}, "shout.emote_change", "alheld")
act("admin/shout_emotes", {"op": "delete", "id": held}, "shout.emote_delete", "alheld")
act("admin/shout_purge", {"password": PASS}, "shout.purge")
sound = change("INSERT INTO sounds (name, mime, bytes, sha1, data) VALUES ('Dzwonek', 'audio/ogg', 1, ?, 'x')", "b" * 40)
act("admin/sounds", {"op": "rename", "id": sound, "name": "Gong"}, "sounds.rename", "Gong")
act("admin/sounds", {"op": "delete", "id": sound}, "sounds.delete", "Gong")
act("admin/backup_action", {"op": "delete", "id": "tracker-db-20260201-000000", "password": PASS}, "backup.delete", "tracker-db-20260201", expect=400)
settings(bulk_mail_enabled=1, site_email="site@example.org")
act("admin/bulk_send", {"op": "test", "subject": "Hej", "body": "slowa"}, "bulk.test")
act("admin/bulk_send", {"op": "queue", "password": PASS, "audience": {"mode": "all"}, "subject": "Do wszystkich", "body": "slowa", "email": True}, "bulk.queue")
_lib.refuse_mail()
code, answer = owner.post("admin/bulk_send", {"op": "test", "subject": "Hej", "body": "slowa"})
_lib.refuse_mail(False)
line = rows("SELECT ok, summary FROM audit_log ORDER BY id DESC LIMIT 1")[0]
check("a mail the server refused is written down as refused, with its reason", code == 200 and not answer.get("success") and line == {"ok": 0, "summary": answer["message"]}, (answer, line))
act("admin/save_settings", {"site_name": "Inna nazwa"}, "settings.save", "site_name")
act("admin/languages", {"op": "toggle", "code": "pl", "scope": "switcher", "enabled": False}, "language.manage", "pl")
act("admin/languages", {"op": "toggle", "code": "pl", "scope": "switcher", "enabled": True}, "language.manage", "pl")
act("admin/page_content", {"op": "save", "page": "tos", "lang": "pl", "format": "markdown", "body": "Regulamin", "enabled": False}, "page.edit", "tos/pl")
act("admin/page_content", {"op": "reset", "page": "tos", "lang": "pl"}, "page.edit", "tos/pl")
act("admin/home_layout", {"op": "reset"}, "page.layout")
act("admin/csp_reports", {"op": "clear"}, "csp.clear")

ann, eve = _lib.Browser(BASE).member("al_ann"), _lib.Browser(BASE).member("al_eve")
words = []
for n in range(6):
    low, high = sorted((id_of("al_ann"), id_of("al_bob")))
    talk = value("SELECT id FROM message_threads WHERE u_low = ? AND u_high = ?", low, high) or change("INSERT INTO message_threads (u_low, u_high) VALUES (?, ?)", low, high)
    words.append(change("INSERT INTO user_messages (thread_id, sender_id, body) VALUES (?, ?, 'bardzo prywatne slowa')", talk, id_of("al_bob")))
settings(antispam_enabled=0)
act("user_messages", {"op": "report", "id": words[0], "message": words[0], "reason": "x"}, "pm.report", who=ann)
comment = change("INSERT INTO hash_comments (info_hash, user_id, body, body_format, status, created_at) VALUES (?, ?, 'slowa', 'plain', 'visible', NOW())", H[4], id_of("al_bob"))
act("content_report", {"kind": "comment", "id": comment, "reason": "bo tak"}, "creport.file", comment, who=ann)
reports = [value("SELECT id FROM message_reports WHERE message_id = ?", words[0])]
for message in words[1:]:
    reports.append(change("INSERT INTO message_reports (message_id, thread_id, reporter_id, reported_user_id, reason) VALUES (?, ?, ?, ?, 'x')", message, talk, id_of("al_ann"), id_of("al_bob")))
act("admin/message_report_action", {"id": reports[1], "action": "close"}, "pm.report.close", "al_bob")
act("admin/message_report_action", {"id": reports[1], "action": "reopen"}, "pm.report.reopen", "al_bob")
act("admin/message_report_action", {"id": reports[2], "action": "warn", "reason": "nieladnie"}, "pm.user.warn", "al_bob")
act("admin/message_report_action", {"id": reports[3], "action": "mute", "days": 2, "mode": "silent"}, "pm.user.mute", "al_bob")
act("admin/message_report_action", {"id": reports[4], "action": "delete_message"}, "pm.message.delete", "al_bob")
act("admin/message_report_action", {"id": reports[4], "action": "nic"}, None, reports[4], expect=400)
act("admin/content_report_action", {"kind": "comment", "target_id": comment, "hash": H[4], "action": "remove", "mode": "silent"}, "creport.remove", comment)

check("every request was answered as this file expects", wrong == [], "\n     ".join(wrong))
check("one act is one line", double == [], "\n     ".join(double))
check("the line is named for what was done, and whether it worked", no_act == [], "\n     ".join(no_act))
check("it has a target: the account, the torrent, the group, the key", no_target == [], "\n     ".join(no_target))
check("it says what happened, not the name of a file", no_words == [], "\n     ".join(no_words))
check("it is filed under an area the page can filter by", unfiled == [], "\n     ".join(unfiled))
check("no password, no key and nothing of whoever sent a report or wrote a message", leaked == [], "\n     ".join(leaked))

_lib.account("al_look", ["panel.access", "panel.audit.view"])
helper = _lib.Browser(BASE).member("al_look")
read = lambda who, **q: who.post("admin/audit_log", {"op": "list", "per_page": 200, **q})[1]
sent = [r for r in read(owner, group="reports")["rows"] if r["action"] in ("pm.report", "creport.file")]
check("the owner reads who sent a report", len(sent) == 2 and all(r["actor_name"] == "al_ann" and r["ip"] == "127.0.0.1" for r in sent), sent)
seen = read(helper, group="reports")["rows"]
check("a helper reads that a report came, and from nobody", len([r for r in seen if r["action"] in ("pm.report", "creport.file")]) == 2 and "al_ann" not in json.dumps(seen), [r for r in seen if "al_ann" in json.dumps(r)])
check("… cannot find it by searching for the sender", [r for r in read(helper, search="al_ann")["rows"] if r["action_group"] == "reports"] == [] and [r for r in read(helper, actor="al_ann")["rows"] if r["action_group"] == "reports"] == [])
check("… nor in the list of who is in the log", "al_ann" not in [a["actor_name"] for a in helper.post("admin/audit_log", {"op": "actors"})[1]["actors"]])
check("the owner finds a torrent among many in one line", len([r for r in read(owner, search=H[1])["rows"] if r["action"] == "whitelist.ban"]) == 1)
check("… and an action by its name on the page", {r["action"] for r in read(owner, search="konto usunięte")["rows"]} >= {"user.delete"}, read(owner, search="konto usunięte")["total"])


def said(lang, action):
    owner.page("?action=admin-audit&lang=" + lang)
    return next(r["summary"] for r in read(owner)["rows"] if r["action"] == action)


both = said("pl", "user.delete"), said("en", "user.delete")
check("a line is read in the language of the page", both == ("Usunięto konto al_made.", "Deleted the account al_made."), both)
both = said("pl", "report.status"), said("en", "report.status")
check("… also when the endpoint only answered with a sentence", both[0] != both[1] and all(both), both)
owner.page("?action=admin-audit&lang=pl")
change("INSERT INTO audit_log (actor_type, actor_name, action, action_group, target_type, target_id, summary, ok) VALUES ('owner', 'panel', 'user.update', 'users', 'user', ?, 'an older line', 1)", str(id_of("al_eve")))
old = read(owner)["rows"][0]
check("an older line stays as it was written, and its account is shown by name", old["summary"] == "an older line" and old["target"] == "al_eve", old)
check("the page can filter by everything that has no area", "other" in read(owner)["groups"])

stranger = _lib.Browser(BASE)
stranger.page("?action=admin")
stranger.post("admin/login", {"username": _lib.ADMIN_USER, "password": "Somebody-Elses-1x!"})
line = read(owner)["rows"][0]
check("a stranger's wrong password is written down as nobody's, not as the site's own doing", (line["action"], line["actor_type"], line["actor_name"], line["ip"]) == ("login.fail", "guest", "", "127.0.0.1"), line)
before = last()
owner.post("admin/user_delete", {"id": id_of("al_eve")})
check("a question for the password is no line", last() == before, rows("SELECT action, summary FROM audit_log WHERE id > ?", before))
state = os.path.join(_lib.ROOT, "config", "admin_2fa.json")
try:
    secret = _lib.php("$b = twofaBeginSetup($cfg); $c = twofaConfirmSetup(twofaCodeAt($b['secret'], time())); $s = twofaState(); $s['last_step'] = 0; twofaStateWrite($s); echo $b['secret'];")
    near = json.loads(_lib.php("$o = []; for ($i = -4; $i <= 4; $i++) $o[] = twofaCodeAt($data, time() + 30 * $i); echo json_encode($o);", secret))
    before = last()
    stranger = _lib.Browser(BASE)
    stranger.page("?action=admin")
    stranger.post("admin/login", {"username": _lib.ADMIN_USER, "password": PASS})
    stranger.post("admin/login_2fa", {"code": next(d * 6 for d in "0123456789" if d * 6 not in near)})
    lines = [(r["action"], r["ok"], r["action_group"]) for r in rows("SELECT * FROM audit_log WHERE id > ? ORDER BY id", before)]
    check("the right password without a code is not a sign-in, and a wrong code is a failure among the sign-ins", lines == [("login.password_ok", 1, "auth"), ("login.2fa_fail", 0, "auth")], lines)
    stranger.post("admin/login_2fa", {"code": near[4]})
    line = rows("SELECT action, ok, summary FROM audit_log ORDER BY id DESC LIMIT 1")[0]
    check("… and the right code is one", (line["action"], line["ok"]) == ("login.ok", 1) and "kod" in line["summary"], line)
finally:
    if os.path.isfile(state):
        os.remove(state)

_lib.finish()
