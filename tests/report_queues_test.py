"""The queues of reports: the one who wrote the reported words answers for them, one thing is one offence, and nothing written there is lost.  python tests/run.py report_queues"""
import _lib
from _lib import change, check, rows, settings, value

_lib.guard()
H, G = "a1" * 20, "b2" * 20
settings(users_enabled=1, users_require_email_verify=0, rate_limit_user_login=1000, antispam_enabled=0, pm_enabled=1, wl_allow_description=1, comments_enabled=1, shout_enabled=1, lists_enabled=1,
         lists_public_enabled=1, profiles_enabled=1, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, torrent_reports_enabled=1, auto_penalties_enabled=0,
         tracker_mode="whitelist", whitelist_path=_lib.FILES.replace("\\", "/") + "/whitelist", blacklist_path="", items_per_page=100)
RIGHTS = ["index.view", "index.browse", "index.search", "whitelist.view", "content.view", "comment.view", "comment.post", "content.report", "pm.send", "pm.report", "shout.view", "shout.post", "lists.use", "lists.public"]
BASE = _lib.site()
settings(site_url=BASE)
owner = _lib.Browser(BASE).sign_in()
ala, bob, cel, dan = (_lib.account(n, RIGHTS) for n in ("rq_ala", "rq_bob", "rq_cel", "rq_dan"))
for h, name in ((H, "Film 2026"), (G, "Another film")):
    change("INSERT INTO whitelist (info_hash, name, submitter_id) VALUES (?, ?, ?)", h, name, bob)
words = lambda text, who, h=H: change("UPDATE whitelist SET description = ?, description_format = 'bbcode', content_user_id = ?, content_status = 'approved' WHERE info_hash = ?", text, who, h)
sees = {n: _lib.Browser(BASE).member(n, session="1h") for n in ("rq_ala", "rq_bob", "rq_cel", "rq_dan")}
report = lambda who, **what: sees[who].post("content_report", {"reason": "Rude", **what})
queue = lambda kind="description", status="open": owner.call("admin/content_reports&kind=%s&status=%s" % (kind, status))[1]
act = lambda g, action, **more: owner.post("admin/content_report_action", {"kind": g["kind"], "target_id": g["target_id"], "hash": g["hash"], "reports": [r["id"] for r in g["reports"]], "open": g["open"], "action": action, **more})
warned = lambda who: value("SELECT COUNT(*) FROM user_warnings WHERE user_id = ?", who)
told = lambda who, kind: rows("SELECT title, body FROM user_notifications WHERE user_id = ? AND type = ? ORDER BY id", who, kind)

words("Ala is rude here", ala)
check("a description is reported", report("rq_cel", kind="description", hash=H)[1].get("success") is True)
words("A decent description", bob)
card = queue()["groups"][0]
check("the card names whoever wrote the reported words, and shows them", card["author"] == "rq_ala" and card["exists"] is False and card["state"] == "replaced" and "Ala is rude here" in card["reported_html"] and card["html"] == "", card)
code, answer = act(card, "remove")
check("somebody else's description is not removed for it", code == 409 and value("SELECT description FROM whitelist WHERE info_hash = ?", H) == "A decent description", (code, answer))
check("and the penalty is theirs", act(card, "warn", reason="Mind your words")[1].get("success") is True and warned(ala) == 1 and warned(bob) == 0)
report("rq_cel", kind="description", hash=H)
words("Third time, again rude", ala)
report("rq_dan", kind="description", hash=H)
got = queue()["groups"]
check("words of two people are two cards", sorted((g["author"], len([r for r in g["reports"] if r["status"] == "open"])) for g in got) == [("rq_ala", 1), ("rq_bob", 1)] and queue()["open"] == 2, got)
_lib.php("userDeleteCascade($db, (int)$data);", bob)
orphan = next(g for g in queue()["groups"] if g["author"] != "rq_ala")
code, answer = act(orphan, "ban", days=7)
check("the author of the reported words is gone: nobody is punished in their place", code == 400 and answer.get("error") == "no_author" and value("SELECT COUNT(*) FROM users WHERE status = 'banned'") == 0, (code, answer))
act(orphan, "close")

card = next(g for g in queue()["groups"] if g["author"] == "rq_ala")
before = warned(ala)
first, second = act(card, "warn", reason="Enough"), act(card, "warn", reason="Enough")
check("the second click hears what the first did, and by whom", first[0] == 200 and second[0] == 409 and second[1].get("error") == "handled" and second[1].get("outcome") == "warned" and second[1].get("by") and second[1].get("at"), (first, second))
check("… one warning, one notice", warned(ala) == before + 1)
for action in ("close", "mute", "ban", "remove"):
    code, answer = act(card, action, days=7)
    check("an old card cannot %s either" % action, code == 409 and answer.get("error") == "handled", (code, answer))
closed = next(g for g in queue(status="closed")["groups"] if g["author"] == "rq_ala")
check("a closed card can still take the words away", closed["open"] == 0 and act(closed, "remove")[0] == 200 and value("SELECT description FROM whitelist WHERE info_hash = ?", H) is None)

change("DELETE FROM user_warnings")
change("DELETE FROM content_reports")
said = [sees["rq_ala"].post("comment_post", {"hash": G, "body": "Rude comment number %d" % n})[1]["comment"]["id"] for n in range(4)]
settings(auto_penalties_enabled=1)
owner.post("admin/moderation_rules", {"rules": [{"warnings": 3, "window_days": 30, "action": "mute", "duration_days": 3, "enabled": 1}], "enabled": True})
silent = lambda: value("SELECT pm_muted_until IS NOT NULL FROM users WHERE id = ?", ala) == 1
report("rq_cel", kind="comment", id=said[0])
card = queue("comment")["groups"][0]
check("a comment removed as a warning", act(card, "remove", mode="loud", reason="No")[0] == 200)
again = queue("comment", "closed")["groups"][0]
act(again, "reopen")
again = queue("comment")["groups"][0]
act(again, "warn", reason="No, again")
count = lambda: next(r for r in owner.call("admin/fetch_users&search=rq_ala")[1]["rows"] if r["username"] == "rq_ala")["warnings"]
check("… and a warning for the same comment: two rows, one offence", warned(ala) == 2 and count() == 1 and not silent(), (warned(ala), count()))
for n in (1, 2):
    report("rq_cel", kind="comment", id=said[n])
    act(next(g for g in queue("comment")["groups"] if g["target_id"] == said[n]), "warn", reason="No")
check("three different ones do set the rules off", count() == 3 and silent(), (count(), silent()))
settings(auto_penalties_enabled=0)
change("UPDATE users SET pm_muted_until = NULL")

report("rq_cel", kind="comment", id=said[3])
card = queue("comment")["groups"][0]
act(card, "close", note="Third this week", reply="Thank you, seen")
closed = next(g for g in queue("comment", "closed")["groups"] if g["target_id"] == said[3])
act(closed, "reopen")
act(queue("comment")["groups"][0], "close")
kept = lambda table: rows("SELECT note, reply FROM %s ORDER BY id DESC LIMIT 1" % table)[0]
check("closed once more without a word: the note and the answer stay", kept("content_reports") == {"note": "Third this week", "reply": "Thank you, seen"}, kept("content_reports"))
act(closed, "reopen")
act(queue("comment")["groups"][0], "close", reply="A better answer")
check("… and a new answer takes the place of the old one", kept("content_reports") == {"note": "Third this week", "reply": "A better answer"}, kept("content_reports"))

change("DELETE FROM user_warnings")
change("DELETE FROM user_notifications")
change("UPDATE users SET pm_who = 'all'")
sent = [sees["rq_ala"].post("user_messages", {"op": "send", "to": "rq_cel", "body": text}) for text in ("Good evening", "A threat in a message", "Another one")]
check("three messages", [code for code, _ in sent] == [200] * 3, sent)
talk = lambda who, other: sees[who].call("user_messages&with=" + other)[1]["rows"]
threat = next(m for m in talk("rq_cel", "rq_ala") if "threat" in m["html"])["id"]
code, answer = sees["rq_cel"].post("user_messages", {"op": "report", "message": threat, "reason": " \n "})
check("a report of a message needs a reason, as every report does", code == 400 and answer.get("error") == "reason_required" and answer.get("message"), (code, answer))
sees["rq_cel"].post("user_messages", {"op": "report", "message": threat, "reason": "She threatens me"})
check("whoever reported a message sees that it is reported", [m["id"] for m in talk("rq_cel", "rq_ala") if m["reported"]] == [threat])
check("its author learns nothing of it", not any(m["reported"] for m in talk("rq_ala", "rq_cel")) and not any(m["reported"] for m in sees["rq_ala"].call("user_messages&poll=1&with=rq_cel&after=0")[1]["rows"]))
change("DELETE FROM audit_log")
page = owner.page("?action=admin")[1]
check("opening the Reports page reads nobody's messages, and still says how many wait", value("SELECT COUNT(*) FROM audit_log WHERE action = 'pm.report.read'") == 0 and '&quot;messages&quot;:1' in page)
mail = lambda status="open": owner.call("admin/fetch_message_reports&status=" + status)[1]["reports"]
one = mail()[0]
mail()
check("reading them leaves one line an hour", rows("SELECT actor_name, detail FROM audit_log WHERE action = 'pm.report.read'")[0]["detail"].count(str(one["id"])) >= 1 and value("SELECT COUNT(*) FROM audit_log WHERE action = 'pm.report.read'") == 1)
do = lambda r, action, **more: owner.post("admin/message_report_action", {"id": r["id"], "open": 1 if r["status"] == "open" else 0, "action": action, **more})
code, answer = do(one, "mute", days=7, note="Third in a week", reply="Thank you, dealt with")
check("a silence closes the report, with what was done", code == 200 and rows("SELECT status, outcome FROM message_reports")[0] == {"status": "closed", "outcome": "muted"} and mail() == [], (code, answer))
check("… and its reporter hears once", len(told(cel, "report")) == 1)
code, answer = do(one, "close")
check("the old card is told that it is done", code == 409 and answer.get("error") == "handled" and answer.get("outcome") == "muted" and kept("message_reports") == {"note": "Third in a week", "reply": "Thank you, dealt with"} and len(told(cel, "report")) == 1, (code, answer))
closed = mail("closed")[0]
do(closed, "unmute")
check("lifting the silence leaves the note and the answer alone", kept("message_reports") == {"note": "Third in a week", "reply": "Thank you, dealt with"} and value("SELECT pm_muted_until FROM users WHERE id = ?", ala) is None)
check("the button is free again once the report is closed", not any(m["reported"] for m in talk("rq_cel", "rq_ala")))
sees["rq_cel"].post("user_messages", {"op": "report", "message": threat, "reason": "She does it again"})
back = mail()
check("reported once more, it waits again", len(back) == 1 and back[0]["reason"] == "She does it again" and back[0]["note"] == "Third in a week", back)
answers = [do(back[0], "delete_message", mode="loud", reason="No threats") for _ in range(3)]
check("three clicks on Delete are one deletion", [a[0] for a in answers] == [200, 409, 409] and warned(ala) == 2 and count() == 1 and len(told(ala, "warning")) == 1, (answers, warned(ala), count()))
gone = mail("closed")[0]
check("a deleted message is still there to be judged, as a copy", gone["message"] is not None and gone["message"]["copy"] is True and "threat" in gone["message"]["html"], gone["message"])
code, answer = do(dict(gone, status="closed"), "delete_message")
check("… and cannot be deleted twice", code == 409 and answer.get("error") == "gone", (code, answer))
change("UPDATE message_reports SET handled_at = NOW() - INTERVAL 89 DAY")
_lib.php("require_once 'includes/people.php'; pmReportsPrune($db, getSettings($db, true));")
check("the copy stays for ninety days", value("SELECT snapshot FROM message_reports") is not None)
change("UPDATE message_reports SET handled_at = NOW() - INTERVAL 91 DAY")
_lib.php("require_once 'includes/people.php'; pmReportsPrune($db, getSettings($db, true));")
check("… and not longer", value("SELECT COUNT(*) FROM message_reports WHERE snapshot IS NULL") == 1 and mail("closed")[0]["message"] is None)

settings(tracker_mode="blacklist")
report("rq_cel", kind="torrent", hash=G)
code, answer = act(queue("torrent")["groups"][0], "remove")
check("a ban that the tracker will not see says so", code == 200 and bool(answer.get("warning_text")), (code, answer))
settings(tracker_mode="whitelist")

made = sees["rq_ala"].post("user_lists", {"op": "create", "name": "A rude name"})[1]["id"]
sees["rq_ala"].post("user_lists", {"op": "edit", "id": made, "name": "A rude name", "description": "A rude description", "visibility": "public"})
secret = sees["rq_ala"].post("user_lists", {"op": "create", "name": "A secret list"})[1]["id"]
seen = owner.call("admin/user_lists&id=%d" % ala)[1]["lists"]
check("the panel shows the public lists of an account, and no other", [(l["name"], l["excerpt"]) for l in seen] == [("A rude name", "A rude description")], seen)
code, answer = owner.post("admin/user_lists", {"op": "clear", "list": made})
check("the description can be taken away", code == 200 and value("SELECT description FROM user_lists WHERE id = ?", made) == "" and "A rude name" in told(ala, "account")[-1]["title"], (code, answer))
code, answer = owner.post("admin/user_lists", {"op": "hide", "list": made})
check("… and the list hidden, which its owner is told", code == 200 and answer["lists"] == [] and value("SELECT visibility FROM user_lists WHERE id = ?", made) == "private" and len(told(ala, "account")) == 2, (code, answer))
code, answer = owner.post("admin/user_lists", {"op": "clear", "list": secret})
check("a private list is nobody's to touch", code == 404 and value("SELECT name FROM user_lists WHERE id = ?", secret) == "A secret list", (code, answer))
lines = [r["summary"] for r in rows("SELECT summary FROM audit_log WHERE action = 'user.list' ORDER BY id")]
check("the log says what was done to which list", lines[:2] == ["Removed the description of the public list “A rude name” of rq_ala.", "Hid the public list “A rude name” of rq_ala."], lines)
write = lambda who, to, body: sees[who].post("user_messages", {"op": "send", "to": to, "body": body, "format": "bbcode"})[1]
first = write("rq_ala", "rq_dan", "The first line")
write("rq_dan", "rq_ala", "The second line")
one, two = [r["id"] for r in rows("SELECT id FROM user_messages ORDER BY id DESC LIMIT 2")][::-1]
said = [sees[who].post("user_messages", {"op": "report", "id": value("SELECT thread_id FROM user_messages WHERE id = ?", m), "message": m, "reason": "Rude"}) for who, m in (("rq_dan", one), ("rq_ala", two))]
cards = lambda: {r["reporter"]: r for r in owner.call("admin/fetch_message_reports&status=open")[1]["reports"]}
seen = cards()
check("the first message of a conversation has no line before it, the second has", seen["rq_dan"]["context"] is None and seen["rq_dan"]["context_gone"] is False and "The first line" in seen["rq_ala"]["context"]["html"], (first, said, seen))
change("DELETE FROM user_messages WHERE id = ?", one)
seen = cards()
check("a line that has been deleted since is not taken for one that never was", seen["rq_ala"]["context"] is None and seen["rq_ala"]["context_gone"] is True, seen["rq_ala"])
words("Ala is rude once more", ala)
code, answer = report("rq_cel", kind="description", hash=H)
check("the words of the same person are reported too", code == 200, (code, answer))
counted = [cards()["rq_dan"]["state"]["reports"]] + [g["author_state"]["reports"] for g in queue("description")["groups"][:1]]
about = [value("SELECT COUNT(*) FROM %s = ?" % t, ala) for t in ("message_reports WHERE reported_user_id", "content_reports WHERE author_id")]
check("both queues say the same number of reports about a person: all of them", min(about) > 0 and counted == [sum(about)] * 2, (counted, about))

helper = _lib.account("rq_helper", ["panel.access", "panel.users.view"])
code, answer = _lib.Browser(BASE).member("rq_helper", session="1h").post("admin/user_lists", {"op": "hide", "list": made})
check("nor is a public one, without the right to edit accounts", code == 403, (code, answer))

change("RENAME TABLE user_warnings TO user_warnings_away")
try:
    code, answer = owner.call("admin/fetch_message_reports&status=open")
finally:
    change("RENAME TABLE user_warnings_away TO user_warnings")
check("when the warnings cannot be read, the queue says that something failed and not that there are none", code == 500 and "reports" not in answer and " " in answer.get("error", ""), (code, answer))
_lib.finish()
