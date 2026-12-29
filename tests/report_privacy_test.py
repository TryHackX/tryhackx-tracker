"""What a stranger types into a report stays with the people who work on it: not in public, not in a mail to an address nobody has verified.  python tests/run.py report_privacy"""
import http.server
import json
import os
import threading
import urllib.parse

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, skip, value

_lib.guard()
asked = []


class Provider(http.server.BaseHTTPRequestHandler):
    """In the CAPTCHA provider's place: nobody has solved anything."""
    def do_POST(self):
        asked.append(dict(urllib.parse.parse_qsl(self.rfile.read(int(self.headers["Content-Length"])).decode()))["response"])
        body = b'{"success": false, "error-codes": ["invalid-input-response"]}'
        self.send_response(200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *a):
        pass


provider = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Provider)
threading.Thread(target=provider.serve_forever, daemon=True).start()
os.environ["CAPTCHA_VERIFY_URL"] = "http://127.0.0.1:%d/" % provider.server_port
BLACK = os.path.join(_lib.FILES, "blacklist").replace("\\", "/")
open(BLACK, "a").close()
settings(tracker_mode="blacklist", blacklist_path=BLACK, whitelist_path=os.path.join(_lib.FILES, "whitelist").replace("\\", "/"), blocks_joined_at=1, transparency_enabled=1, transparency_names="decided", users_enabled=1,
         rate_limit=1000, rate_limit_appeal=1000, rate_limit_status=1000, rate_limit_block_check=1000, recaptcha_enabled=0, default_language="en", api_enabled=1, api_ban_exempt_ips="127.0.0.1", confirm_mail_daily_cap=1000,
         report_mail_opened=1, site_url="https://tracker.example.org")
BASE = _lib.start_site()
owner, guest = Browser(BASE).sign_in(), Browser(BASE)
guest.page("?action=report")
hashes = iter("%040x" % n for n in range(0xabc000, 0xabc100))
mail = lambda to: _lib.mails(to)


def send(company="ZZTEST", email="jan@example.org", one=None, **more):
    one = one or next(hashes)
    code, answer = guest.post("submit_report", {"name": "Jan", "representative": company + " client", "company": company, "email": email, "objectTitle": "Film", "link": "https://example.org/a", "infoHash": one, "add_message": "", **more})
    return answer["id"], one


public = lambda: Browser(BASE).call("transparency")[1]
names = lambda: {r["company"]: (r["total_requests"], r["accepted"], r["blocked"]) for r in public()["data"]}
block = lambda one: guest.post("check_block", {"hash": one})[1]
choose = lambda number, field, on, table="reports": owner.post("admin/update_field", {"id": number, "field": field, "value": "1" if on else "0", "source": table})

before = public()["aggregates"]
number, one = send()
after = public()
check("a new report is a number on the public page, not a name", "ZZTEST" not in names() and after["aggregates"]["total_pending"] == before["total_pending"] + 1 and after["aggregates"]["total_requests"] == before["total_requests"] + 1
      and after["aggregates"]["total_entities"] == before["total_entities"], after)
owner.post("admin/notify_review", {"id": number})
check("… still so when somebody in the panel has read it", "ZZTEST" not in names(), names())
owner.post("admin/change_status", {"id": number, "checked": 1})
check("decided, it has a name", names().get("ZZTEST") == (1, 1, 0), names())
sums = public()["aggregates"]
code, answer = choose(number, "hide_public", True)
check("a moderator can keep the names of one report off the page, and the totals stay", code == 200 and "ZZTEST" not in names() and {k: v for k, v in public()["aggregates"].items() if "entities" not in k and "groups" not in k}
      == {k: v for k, v in sums.items() if "entities" not in k and "groups" not in k}, (code, answer, names()))
owner.post("admin/block_hash", {"id": number})
check("… also after it went to the archive with a block, and the check of the block names nobody", "ZZTEST" not in names() and block(one)["blocked"] is True and block(one)["company"] is None and block(one)["representative"] is None, block(one))
choose(number, "hide_public", False, "archives")
check("… until it is allowed again", names().get("ZZTEST") == (1, 0, 1) and block(one)["company"] == "ZZTEST", (names(), block(one)))
number2, two = send("Reviewed only")
owner.post("admin/delete_report", {"id": number2})
unnamed = send()[0]
change("UPDATE reports SET company = '', representative = '', checked = 1 WHERE id = ?", unnamed)
check("a report without any name is no row", "" not in names() and names().get("Reviewed only") == (1, 1, 0), names())
settings(transparency_names="blocked")
check("Settings can leave only the names behind a block", set(names()) == {"ZZTEST"} and block(one)["company"] == "ZZTEST", names())
settings(transparency_names="none")
check("… or none at all: the numbers stay", names() == {} and public()["total"] == 0 and public()["aggregates"]["total_requests"] == sums["total_requests"] + 2 and block(one)["company"] is None, public())
check("… and then the form has nothing to warn of", "report-public-note" not in guest.page("?action=report")[1])
settings(transparency_names="decided")
form = guest.page("?action=report")[1]
check("the form says that the names will be public, with a link to where", "report-public-note" in form and "?action=transparency" in form[form.index("report-public-note"):][:400])
settings(transparency_enabled=0)
check("… without the page, only what the check of a block shows", "report-public-note" in guest.page("?action=report")[1] and "?action=transparency" not in guest.page("?action=report")[1])
settings(transparency_enabled=1)

EVIL = "Go to https://evil.example and type your password"
typed = {"name": EVIL, "representative": EVIL, "company": EVIL, "objectTitle": EVIL, "add_message": EVIL, "link": "https://evil.example/", "magnet_link": ""}
victim = "victim@example.org"
number, one = send(**{**typed, "email": victim})
steps = [("admin/notify_review", {}), ("admin/change_status", {"checked": 1}), ("admin/change_status", {"checked": 0}), ("admin/send_email", {"message": "Our own words", "format": "plain"}), ("admin/delete_report", {}),
         ("admin/restore_report", {}), ("admin/block_hash", {}), ("admin/unblock_hash", {"source": "archives"}), ("admin/block_archived", {}),
         ("admin/delete_permanently", {"password": _lib.ADMIN_PASS, "source": "archives", "reason": "Spam"})]
went = [(step, owner.post(step, {"id": number, **more})[0]) for step, more in steps]
letters = mail(victim)
check("every step of a report writes to its sender", all(code == 200 for _, code in went) and len(letters) == 1 + len(steps), (went, [m["subject"] for m in letters]))
box = os.path.join(_lib.FILES, "mail")
raw = []
for name in sorted(os.listdir(box)):
    if name.endswith(".eml"):
        with open(os.path.join(box, name), "rb") as f:
            one_mail = _lib.email.message_from_binary_file(f, policy=_lib.email.policy.default)
        raw.append((str(one_mail["To"]), str(one_mail["Subject"]) + "".join(p.get_content() for p in one_mail.walk() if p.get_content_maintype() == "text")))
check("… and none of the letters has a word of what was typed into the form", not [s for to, s in raw if to == victim and ("evil" in s or "password" in s)], [s[:200] for to, s in raw if to == victim and "evil" in s][:2])
check("… only the number, the hash and what the team wrote", all("#%d" % number in m["text"] and one in m["text"] for m in letters) and any("Our own words" in m["text"] for m in letters) and any("Spam" in m["text"] for m in letters))

number, one = send(email="quiet@example.org")
code, answer = choose(number, "no_mail", True)
for step, more in steps[:3] + steps[4:-1]:
    owner.post(step, {"id": number, **more})
check("a report can be worked on without a letter", code == 200 and len(mail("quiet@example.org")) == 1, [m["subject"] for m in mail("quiet@example.org")])
owner.post("admin/restore_report", {"id": number})
owner.post("admin/send_email", {"id": number, "message": "By hand", "format": "plain"})
check("… what somebody writes by hand is still sent", len(mail("quiet@example.org")) == 2)
other, one = send(email="also@example.org")
owner.post("admin/delete_permanently", {"id": other, "password": _lib.ADMIN_PASS, "source": "reports", "no_mail": True})
check("… and it can be said while deleting", len(mail("also@example.org")) == 1 and value("SELECT COUNT(*) FROM reports WHERE id = ?", other) == 0)
settings(report_mail_opened=0)
other, one = send(email="open@example.org")
answer = owner.post("admin/notify_review", {"id": other})[1]
check("the letter about the first opening can be switched off", answer == {"success": True, "opened": True, "mailed": False} and len(mail("open@example.org")) == 1, answer)
settings(report_mail_opened=1)

other, one = send(**{**typed, "email": "first@example.org"})
owner.post("admin/block_hash", {"id": other})
guest.post("submit_appeal", {"infoHash": one, "name": EVIL, "email": "second@example.org", "message": EVIL})
appeal = value("SELECT id FROM appeals WHERE email = 'second@example.org'")
owner.post("admin/resolve_appeal", {"id": appeal, "status": "accepted", "unblock": True, "admin_response": "Granted"})
got = mail("second@example.org")
check("the answer to an appeal carries neither its author's words nor the title of the report", len(got) == 2 and "Granted" in got[1]["text"] and not any("evil" in m["text"] + m["subject"] for m in got), got)
check("a mail goes to one address or to none", json.loads(php("echo json_encode([sendEmail('a@x.example, b@y.example', 'S', 'T', 'H', $cfg), sendEmail('', 'S', 'T', 'H', $cfg), sendEmail('one@x.example', 'S', 'T', 'H', $cfg)]);")) == [False, False, True])

_, key = owner.post("admin/api_client_create", {"label": "Office", "scope": "abuse"})
batch = lambda **more: Browser(BASE).call("v1/blacklist/submit", "POST", {"items": [{"hash": next(hashes), "title": "Film"}], **more}, {"Authorization": "Bearer " + key["bearer"]})[1]["results"][0]
held = value("SELECT COUNT(*) FROM reports")
answer = batch(reporter={"email": "a@x.example, b@y.example"})
check("a partner's report with two addresses in one is refused, and says why", answer["status"] == "invalid" and answer["error"] == "invalid_email" and value("SELECT COUNT(*) FROM reports") == held, answer)
letters = len(raw) and len(os.listdir(box))
answer = batch()
owner.post("admin/notify_review", {"id": answer["report_id"]})
check("… one without any address is taken, and nobody is written to", answer["status"] == "received" and len(os.listdir(box)) == letters, answer)

settings(tracker_mode="whitelist", wl_probe_required=1, whitelist_public_enabled=1, whitelist_submit_mode="users", index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1)
strange, mine = next(hashes), next(hashes)
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, review_status, total_size) VALUES (?, 'A film nobody has announced', 'api', '', '', 'pending', 5000)", strange)
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket) VALUES (?, 'Served', 'api', '', '')", one)
_lib.account("rp_ann", ["whitelist.add"])
_lib.account("rp_bob", ["whitelist.view"])
ann, bob = Browser(BASE).member("rp_ann"), Browser(BASE).member("rp_bob")
ann.post("whitelist_submit", {"input": mine})
probe = lambda who, *which: who.call("whitelist_probe&hashes=" + ",".join(which))[1]["items"]
got = probe(ann, strange, mine)
check("the progress of a registration is for whoever sent it", got[mine]["state"] == "probing" and got[strange]["state"] == "unknown" and "name" not in got[strange], got)
check("… for nobody else, a guest or a member", all(v["state"] == "unknown" and "name" not in v for who in (Browser(BASE), bob) for v in probe(who, strange, mine).values()))
look = lambda who, h: who.call("whitelist_check&hash=" + h)[1]
guest_group = value("SELECT permissions FROM user_groups WHERE slug = 'guest'")
change("UPDATE user_groups SET permissions = ? WHERE slug = 'guest'", json.dumps({**json.loads(guest_group), "whitelist.view": False}))
seen = look(Browser(BASE), one)
check("without the right to see the whitelist only a block is told", seen["success"] and seen["banned"] is False and seen["whitelisted"] is None and seen["state"] is None and seen["added_at"] is None and block(one)["whitelisted"] is None, (seen, block(one)))
check("… with it, everything", look(bob, one)["whitelisted"] is True and look(bob, one)["added_at"] and look(bob, strange)["state"] == "review" and bob.post("check_block", {"hash": one})[1]["whitelisted"] is True, look(bob, one))
owner.post("admin/banned_add", {"input": one, "reason": "x"})
check("… a block is told to everybody", look(Browser(BASE), one)["banned"] is True and look(Browser(BASE), one)["state"] == "banned")

settings(tracker_mode="blacklist", recaptcha_enabled=1, captcha_provider="turnstile", turnstile_site_key="site", turnstile_secret="secret", recaptcha_on_report=1, recaptcha_on_block_check=1, captcha_threshold=0, captcha_grace_minutes=0,
         rate_limit_captcha=5)
false = "f" * 40
one = next(hashes)
answers = [guest.post("submit_report", {"captcha_token": false, "infoHash": one})[0] for n in range(7)]
check("false answers to a CAPTCHA are asked about only so many times", answers == [400] * 5 + [429, 429] and asked == [false] * 5, (answers, len(asked)))
code, answer = guest.post("check_block", {"hash": one, "captcha_token": false})
check("… on every form together, and the answer says how long to wait", code == 429 and answer["error"] == "rate_limit" and answer["retry_after"] > 3000 and len(asked) == 5, (code, answer))
code, answer = guest.post("check_block", {"hash": one})
check("… a page that has no answer yet is asked for one as before", code == 400 and answer.get("captcha_required"), (code, answer))
settings(rate_limit_captcha=0)
php("@unlink(rateLimitFile('captcha_try'));")
short, long = guest.post("check_block", {"hash": one, "captcha_token": "x" * 19})[0], guest.post("check_block", {"hash": one, "captcha_token": "x" * 9000})[0]
check("what cannot be an answer is refused without asking", (short, long) == (400, 400) and len(asked) == 5, (short, long, len(asked)))
settings(recaptcha_enabled=0)

number, one = send("Window & Co", "window@example.org")
page = _lib.window(owner)
if page is None:
    skip("the window of a report", "no Playwright here")
else:
    page.goto(BASE + "?action=admin")
    opened = page.locator('[data-report-id="%d"]' % number).first
    opened.click()
    page.wait_for_selector("#actionModal.show")
    page.wait_for_timeout(400)
    page.click("#modal-archive")
    page.wait_for_selector("#commonConfirmModal.show")
    said = page.inner_text("#commonConfirm-after")
    check("archiving says that the names will be public and that a letter goes out", "Window & Co" in said and "will get an e-mail" in said, said)
    page.click("#commonConfirm-cancel")
    page.wait_for_selector("#commonConfirmModal", state="hidden")
    for one_box in ("#modal-hide-public", "#modal-no-mail"):
        with page.expect_response(lambda r: "update_field" in r.url):
            page.check(one_box)
    kept = rows("SELECT hide_public, no_mail FROM reports WHERE id = ?", number)
    page.click("#modal-archive")
    page.wait_for_selector("#commonConfirmModal.show")
    said = page.inner_text("#commonConfirm-after")
    check("two boxes keep the names in and the letters back, and the question follows them", kept == [{"hide_public": 1, "no_mail": 1}] and "Window" not in said and "not be e-mailed" in said, (kept, said))
    page.click("#commonConfirm-ok")
    page.wait_for_selector("#actionModal", state="hidden")
    check("archived without a name outside and without a letter", value("SELECT hide_public + no_mail FROM archives WHERE id = ?", number) == 2 and "Window & Co" not in names() and len(mail("window@example.org")) == 2, [m["subject"] for m in mail("window@example.org")])
    page.goto(BASE + "?action=transparency")
    page.wait_for_selector("#trans-names:not([hidden]) tbody tr")
    check("the public table has no column of waiting reports", page.locator("#trans-table th").count() == 6 and page.locator("#trans-body tr").first.locator("td").count() == 6 and "Window" not in page.inner_text("#trans-body"))
    settings(transparency_names="none")
    page.reload()
    page.wait_for_selector(".trans-stats")
    check("… and without names there is no table, just the numbers", page.is_hidden("#trans-names") and page.locator(".trans-stats > div").count() == 4)
    settings(transparency_names="decided")
    check("no script of these pages broke", page.errors == [], page.errors)
provider.shutdown()
finish()
