"""The site's mail: what an address chose is kept to, a letter to many goes once and only to who wants it, and what the mail server refused is told and tried again.  python tests/site_mail_test.py"""
import json
import re
import secrets
from urllib.parse import quote

import _lib
from _lib import change, check, mails, php, refuse_mail, rows, settings, value

BASE = _lib.site()
settings(users_enabled=1, users_require_email_verify=1, bulk_mail_enabled=1, account_mail_per_hour=0, rate_limit_user_login=0, rate_limit_user_reset=0, site_url=BASE.rstrip("/"), site_name="TryHackX, tracker")
BULK = "require_once 'includes/richtext.php'; require_once 'includes/bulkmail.php'; "
solved = _lib.solve_captcha()
choices = lambda address: json.loads(php("echo json_encode(mailChoices($db, $data));", address))
tick = lambda: json.loads(php(BULK + "echo json_encode(bulkTick($db, $cfg));"))
again = lambda: int(php("echo mailRetryTick($db, $cfg);"))
owner = _lib.Browser(BASE).sign_in()

ann = _lib.account("sm_ann")
A = "sm_ann@example.org"
token = php("echo generateUnsubscribeToken($data, $cfg['hmac_secret']);", A)
stranger = _lib.Browser(BASE)
link = "?action=unsubscribe&email=" + quote(A) + "&token=" + token
save = lambda **kinds: stranger.call("save_email_preferences", "POST", {"email": A, "token": token, "preferences": kinds})
_, page = stranger.page(link)
on = lambda page: re.findall(r'data-pref="(\w+)"[^>]*? checked', page)
check("the page of choices has every kind of mail, all on", len(on(page)) == 7 == page.count('data-pref="'), on(page))
_, page = stranger.page("api.php?endpoint=unsubscribe&email=" + quote(A) + "&token=" + token)
check("… and the address of the way out in old mails leads to it, switching nothing off by itself", len(on(page)) == 7, on(page))
php("unsubscribeAll($db, $data);", A)
_, page = stranger.page(link)
check("after “unsubscribe” in a mail program every switch is off", on(page) == [] and page.count('data-pref="') == 7, on(page))
save(submission=False, review=False, status=True, custom=False, appeal=False, account=False, bulk=False)
check("switching one on does not bring the others back", [k for k, on in choices(A).items() if on] == ["status"], choices(A))
save(bulk=False, account=True)
check("a kind the page did not send stays as it is", [k for k, on in choices(A).items() if on] == ["status", "account"], choices(A))
save(**{k: True for k in choices(A)})
save(bulk=False)
check("announcements off, everything else on", [k for k, on in choices(A).items() if not on] == ["bulk"] and value("SELECT bulk_optout FROM users WHERE id = ?", ann) == 1, choices(A))
as_ann = _lib.Browser(BASE).member("sm_ann")
prefs = lambda: {k: v for k, v in as_ann.call("user_email_prefs")[1].items() if k in ("enabled", "bulk_enabled")}
php("unsubscribeAll($db, $data);", A)
_, answer = as_ann.post("user_email_prefs", {"enabled": 1, "type": "account"})
check("account mail switched on in the account leaves the announcements off", answer.get("enabled") is True and prefs() == {"enabled": True, "bulk_enabled": False}, (answer, prefs()))
php("unsubscribeAll($db, $data);", A)
_, answer = as_ann.post("user_email_prefs", {"enabled": 1, "type": "bulk"})
check("… and the announcements can be switched on alone", answer.get("enabled") is True and prefs() == {"enabled": False, "bulk_enabled": True}, (answer, prefs()))
change("UPDATE users SET pending_email = 'sm_ann2@example.org' WHERE id = ?", ann)
php("userEmailChangeConsume($db, $cfg, userEmailChangeToken($db, $data, 'echange_new'));", ann)
moved = choices("sm_ann2@example.org")
check("what was off stays off at the new address", value("SELECT email FROM users WHERE id = ?", ann) == "sm_ann2@example.org" and moved["bulk"] and not moved["account"], moved)

good, unsure, banned, away = _lib.account("sm_good"), _lib.account("sm_unsure", email_verified=0), _lib.account("sm_banned", status="banned"), _lib.account("sm_away")
php("mailChoose($db, 'sm_away@example.org', ['bulk' => false]);")
everybody = {"mode": "selected", "ids": [good, unsure, banned, away]}
count = lambda: {k: v for k, v in owner.post("admin/bulk_send", {"op": "preview", "audience": everybody})[1].items() if k in ("audience", "recipients", "unverified", "inactive", "opted_out", "unsubscribed", "no_email")}
check("only who has a confirmed address, an account in order and no objection", count() == {"audience": 4, "recipients": 1, "unverified": 1, "inactive": 1, "opted_out": 1, "unsubscribed": 0, "no_email": 0}, count())
settings(users_require_email_verify=0)
check("… where the site confirms no address, nobody is left out for it", count()["recipients"] == 2 and count()["unverified"] == 0, count())
settings(users_require_email_verify=1)
queue = lambda subject: [(r["email"], r["status"]) for r in rows("SELECT email, status FROM mail_queue WHERE subject = ? ORDER BY id", subject)]
letter = lambda subject, ids, **more: owner.post("admin/bulk_send", {"op": "queue", "password": _lib.ADMIN_PASS, "audience": {"mode": "selected", "ids": ids}, "subject": subject,
                                                                     "body": "Something new", "format": "plain", "email": True, "notify": True, "batch_id": secrets.token_hex(8), **more})
code, answer = letter("Hello, there is news", everybody["ids"])
check("the letter waits for that one, the notice for all four", code == 200 and (answer["queued"], answer["skipped"], answer["notified"]) == (1, 3, 4) and queue("Hello, there is news") == [("sm_good@example.org", "queued")], (code, answer))
_, listed = owner.post("admin/bulk_send", {"op": "batches"})
check("the history has the whole subject", [b["subject"] for b in listed["batches"]] == ["Hello, there is news"], listed)

moving = _lib.account("sm_moving")
letter("Later", [good, moving, ann])
php("mailChoose($db, 'sm_good@example.org', ['bulk' => false]);")
change("UPDATE users SET email = 'sm_moved@example.org' WHERE id = ?", moving)
change("UPDATE mail_queue SET status = 'skipped' WHERE subject <> 'Later'")
done = tick()
check("who unsubscribed while it waited does not get it, who moved gets it at the new address", (done["sent"], done["skipped"], done["left"]) == (2, 1, 0) and mails("sm_good@example.org") == []
      and [m["subject"] for m in mails("sm_moved@example.org")] == ["Later"] and mails("sm_moving@example.org") == [], (done, queue("Later")))
php("mailChoose($db, 'sm_good@example.org', ['bulk' => true]);")

same = secrets.token_hex(8)
notices = lambda subject: value("SELECT COUNT(*) FROM user_notifications WHERE title = ?", subject)
change("CREATE TRIGGER sm_break BEFORE INSERT ON mail_queue FOR EACH ROW IF NEW.email = 'sm_moved@example.org' THEN SIGNAL SQLSTATE '45000'; END IF")
_, answer = letter("Once", [good, ann, moving], batch_id=same)
change("DROP TRIGGER sm_break")
check("an error half way leaves nobody with a half of it", not answer.get("success") and queue("Once") == [] and notices("Once") == 0, (answer, queue("Once"), notices("Once")))
code, answer = letter("Once", [good, ann, moving], batch_id=same)
check("… and trying again sends it", code == 200 and answer["queued"] == 3 and notices("Once") == 3, (code, answer))
code, answer = letter("Once", [good, ann, moving], batch_id=same)
check("the same send asked for again is not a second one", code == 409 and len(queue("Once")) == 3 and notices("Once") == 3, (code, answer))
code, answer = owner.post("admin/bulk_send", {"op": "queue", "password": _lib.ADMIN_PASS, "audience": everybody, "subject": "No words", "body": " ", "format": "plain", "email": True, "notify": True})
check("a letter without words is refused before anybody is told", code == 400 and notices("No words") == 0, (code, answer))

change("UPDATE mail_queue SET status = 'sending', next_attempt_at = NOW() - INTERVAL 2 HOUR WHERE subject = 'Once' AND email = 'sm_good@example.org'")
change("UPDATE mail_queue SET status = 'sending', next_attempt_at = NOW() - INTERVAL 5 MINUTE WHERE subject = 'Once' AND email = 'sm_ann2@example.org'")
change("UPDATE mail_queue SET created_at = NOW() - INTERVAL 15 DAY WHERE subject = 'Once' AND email = 'sm_moved@example.org'")
settings(bulk_mail_enabled=0)
before = len(mails())
tick()
check("a mail cut short two hours ago is given up, not sent again; one of five minutes ago is still on its way; an old one is dropped while the mail is off",
      queue("Once") == [("sm_ann2@example.org", "sending"), ("sm_good@example.org", "failed"), ("sm_moved@example.org", "skipped")] and len(mails()) == before, queue("Once"))
settings(bulk_mail_enabled=1)

G = "sm_good@example.org"
visitor = _lib.Browser(BASE)
visitor.page("?action=login")
ask = lambda: visitor.post("user_reset_request", {"login": "sm_good", **solved})
waiting = lambda: rows("SELECT id, email, attempts, TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) AS wait FROM mail_queue WHERE batch_id = 'account' AND status = 'queued'")
due = lambda: change("UPDATE mail_queue SET next_attempt_at = NOW() - INTERVAL 1 SECOND WHERE batch_id = 'account'")
health = lambda: php("require_once 'includes/health.php'; require_once 'includes/jobs.php'; echo (string)mailProblem();")
check("all is well: nothing to say about the mail", health() == "", health())
refuse_mail()
ask()
kept = waiting()
check("a password reset the server refused waits five minutes", len(kept) == 1 and kept[0]["email"] == G and 200 < int(kept[0]["wait"]) <= 300 and mails(G) == [], kept)
check("the panel says that mail does not go out", ": 1." in health() and "mail" in owner.page("?action=admin")[1] and health().split(":")[0] in owner.page("?action=admin")[1], health())
ask()
check("asked for again, one waits: the link of the first is not good any more", len(waiting()) == 1 and waiting()[0]["id"] != kept[0]["id"], waiting())
due()
check("refused once more, it waits half an hour in all", again() == 0 and [int(w["wait"]) > 1400 for w in waiting()] == [True], waiting())
refuse_mail(False)
due()
check("then it goes out", again() == 1 and waiting() == [] and value("SELECT COUNT(*) FROM mail_queue WHERE batch_id = 'account'") == 0)
sent = mails(G)[-1]
check("… with a link that still works", "action=reset&token=" in sent["link"] and php("echo (int)userResetConsume($db, $data, false);", sent["link"].split("token=")[1]) == str(good), sent)
refuse_mail()
ask()
for _ in range(2):
    due()
    again()
refuse_mail(False)
check("given up after the third time, and no link is left in the database", value("SELECT COUNT(*) FROM mail_queue WHERE batch_id = 'account'") == 0)
check("the history of letters shows none of it", all(b["batch_id"] != "account" for b in owner.post("admin/bulk_send", {"op": "batches"})[1]["batches"]))

notify = lambda who: owner.post("admin/user_notify", {"id": who, "title": "Hello", "body": "Words", "email": 1})[1]
check("a notice with its mail", notify(good).get("mail") == "sent", notify(good))
php("mailChoose($db, 'sm_good@example.org', ['account' => false]);")
check("… its member switched mail off", notify(good) == {"success": True, "mail": "opted_out"}, notify(good))
_, answer = owner.post("admin/user_grant", {"id": good, "group": "verified", "duration": "7d", "email": 1})
check("… the same when a group is given", answer.get("success") and answer.get("mail") == "opted_out", answer)
refuse_mail()
check("… the server refused it", notify(moving).get("mail") == "failed", notify(moving))
refuse_mail(False)

sender = mails()[-1]
check("a comma in the name of the site is no second sender", len(sender["from"]) == 1 and sender["from"][0].display_name == "TryHackX, tracker", sender["head"])
names = ['TryHackX (test)', 'A "quoted" name', 'Strona żółwia, wolnego', 'Zwykła', 'Tracker']
got = []
for name in names:
    php("$cfg['site_name'] = $data; sendEmail('sm_names@example.org', 'x', 'x', 'x', $cfg);", name)
    got.append([a.display_name for a in mails("sm_names@example.org")[-1]["from"]])
check("… nor a bracket or a quotation mark", got == [[n] for n in names], got)
long = "Zażółć gęślą jaźń " * 12
php("foreach ($data as $s) sendEmail('sm_subjects@example.org', $s, 'x', 'x', $cfg);", [long.strip(), "Short"])
first, second = mails("sm_subjects@example.org")
words = [w for line in first["head"] for w in line.split() if w.startswith("=?")]
check("a long subject is cut into words of 75 characters and reads the same", first["subject"] == long.strip() and second["subject"] == "Short" and len(words) > 3 and max(map(len, words)) <= 75, (first["subject"], [len(w) for w in words]))
text = php("echo htmlToText($data);", "<ol><li>one</li><li>two<ul><li>dot</li></ul></li><li>three</li></ol><ul><li>a<ol start=\"4\"><li>four</li></ol></li><li>b</li></ul>")
check("a numbered list keeps its numbers in the text of a mail", [line for line in text.split("\n") if line] == ["1. one", "2. two", "- dot", "3. three", "- a", "4. four", "- b"], text)
_lib.finish()
