"""Many torrents in one report: one form, one row in the panel, one letter, and a decision about all of them or some.  python tests/run.py report_many
The pages need Playwright (pip install playwright, playwright install chromium); without it that part is skipped."""
import os
import re

import _lib
from _lib import change, check, finish, rows, settings, skip, value

_lib.guard()
_lib.keep_settings()
settings(tracker_mode="blacklist", blacklist_path=os.path.join(_lib.FILES, "blacklist").replace("\\", "/"), blocks_joined_at=1, transparency_enabled=1, rate_limit=1000, report_batch_max=5, rate_limit_report_torrents=1000,
         rate_limit_status=1000, recaptcha_enabled=0, default_language="en", confirm_mail_daily_cap=1000, report_mail_opened=1, max_magnet_link_length=300, index_enabled=1)
open(os.path.join(_lib.FILES, "blacklist"), "a").close()
BASE = _lib.site()
owner, guest = _lib.Browser(BASE).sign_in(), _lib.Browser(BASE)
guest.page("?action=report")
H = lambda n: "%040x" % (0xabcd0000 + n)
FORM = {"name": "Jan", "company": "Films Ltd", "representative": "Big Studio", "objectTitle": "Season one", "link": "https://example.org/list", "add_message": "All of them are ours"}
send = lambda text, email="jan@example.org", **more: guest.post("submit_report", {**FORM, "email": email, "torrents": text, **more})
letters = lambda to="jan@example.org": _lib.mails(to)
panel = lambda endpoint, **body: owner.post("admin/" + endpoint, body)
listing = lambda **q: owner.call("admin/fetch_reports&" + "&".join("%s=%s" % (k, _lib.urllib.parse.quote(str(v))) for k, v in q.items()))[1]
opened = lambda number, source="reports": owner.call("admin/fetch_reports&id=%d&source=%s" % (number, source))[1]["report"]
banned = lambda *n: [value("SELECT COUNT(*) FROM banned_hashes WHERE info_hash = ?", H(k)) for k in n]
change("INSERT INTO index_hashes (info_hash, name, meta_status, last_seen) VALUES (?, 'Season one, part 2', 'done', NOW())", H(2))

long = "magnet:?xt=urn:btih:%s&dn=Part+three" % H(3) + "".join("&tr=udp%%3A%%2F%%2Ftracker%d.example%%3A80" % n for n in range(20))
code, answer = send("\n".join([H(1), H(2).upper(), H(1), long]))
first = answer["ids"][0]
kept = rows("SELECT id, group_id, infoHash, magnet_link, company FROM reports ORDER BY id")
check("three torrents pasted together are three numbers of one report", code == 200 and answer["id"] == first and [k["infoHash"] for k in kept] == [H(1), H(2), H(3)] and [k["id"] for k in kept] == answer["ids"]
      and {k["group_id"] for k in kept} == {first} and {k["company"] for k in kept} == {"Films Ltd"}, (code, answer, kept))
check("… a magnet link too long for the site is kept without its trackers", kept[2]["magnet_link"] == "magnet:?xt=urn:btih:%s&dn=Part%%20three" % H(3), kept[2])
sent = letters()
check("… and one letter lists them", len(sent) == 1 and "#%d" % first in sent[0]["subject"] and all(H(n) in sent[0]["text"] for n in (1, 2, 3)) and all("#%d " % i in sent[0]["text"] for i in answer["ids"]), sent)
single = send(H(9), "one@example.org")[1]
check("one torrent is a report like any other", len(single["ids"]) == 1 and value("SELECT group_id FROM reports WHERE id = ?", single["id"]) is None)
before = value("SELECT COUNT(*) FROM reports")
answers = [send(t) for t in ("", H(20) + "\nnot a hash", "\n".join(H(n) for n in range(20, 26)))]
check("a line that is no hash, or more than the site takes, sends nothing and points at the box", [(a[0], a[1]["fields"]) for a in answers] == [(400, ["torrents"])] * 3 and "5" in answers[2][1]["error"] and value("SELECT COUNT(*) FROM reports") == before, answers)
change("INSERT INTO banned_hashes (info_hash, reason, source) VALUES (?, 'test', 'admin')", H(30))
code, answer = send("\n".join([H(1), H(30), H(31), H(32)]))
check("what is blocked already, or waits in a report of theirs, is left out and named; the rest is taken", code == 200 and len(answer["ids"]) == 2 and answer["skipped"] == [{"hash": H(1), "why": "duplicate", "id": first}, {"hash": H(30), "why": "blocked"}], (code, answer))
code, answer = send(H(1) + "\n" + H(30))
code2, answer2 = send(H(1) + "\n" + H(2))
check("nothing new at all is refused with the reason", (code, code2, answer2["error"], answer2["id"]) == (409, 409, "duplicate", first) and len(answer["skipped"]) == 2 and "blocked already" in answer["error"], (code, answer, code2, answer2))

change("DELETE FROM reports WHERE id > ?", kept[2]["id"])
settings(rate_limit=2)
check("one form is one report for the hourly limit", send(H(40), "two@example.org")[0] == 200 and send(H(41), "two@example.org")[0] == 429)
settings(rate_limit=1000, rate_limit_report_torrents=6)
answers = [send("\n".join(H(n) for n in span), "two@example.org") for span in ((42, 43, 44), (42, 43), (44,))]
check("… and torrents have a limit of their own, however few forms", [a[0] for a in answers] == [429, 200, 429] and "2" in answers[0][1]["error"] and answers[2][1]["error"] == "rate_limit", answers)
settings(rate_limit_report_torrents=1000)
change("DELETE FROM reports WHERE id > ?", kept[2]["id"])
send(H(2), "other@example.org")

found = listing()
row = [r for r in found["reports"] if r["group_id"] == first]
check("the panel has one row for the form, with how many it holds, and counts it once", found["total"] == 2 and len(row) == 1 and row[0]["torrents_n"] == 3 and found["pending_reports"] == 2, found)
check("… found by any of its hashes", [r["infoHash"] for r in listing(search=H(3))["reports"]] == [H(3)] and listing(search=H(3))["total"] == 1)
menu = re.search(r"data-waits-page=\"admin\" data-waits=\"([^\"]*)\"", owner.page("?action=admin")[1])
check("… and the number in the menu counts it once", menu is not None and "&quot;abuse&quot;:2" in menu.group(1), menu and menu.group(1))
seen = opened(kept[2]["id"])
check("its window has every torrent, under the name the tracker knows or the magnet says", [(x["infoHash"], x["name"], x["state"], x["here"]) for x in seen["torrents"]]
      == [(H(1), None, "pending", True), (H(2), "Season one, part 2", "pending", True), (H(3), "Part three", "pending", True)] and "torrents" not in opened(value("SELECT id FROM reports WHERE email = 'other@example.org'")), seen["torrents"])
count = len(letters())
panel("notify_review", id=kept[1]["id"])
check("read once, they are all read, and one letter says so", value("SELECT COUNT(*) FROM reports WHERE group_id = ? AND opened_at IS NOT NULL", first) == 3 and len(letters()) == count + 1 and H(3) in letters()[-1]["text"])
panel("update_field", id=kept[0]["id"], field="hide_public", value="1")
check("a choice about the sender holds for all of them", value("SELECT COUNT(*) FROM reports WHERE group_id = ? AND hide_public = 1", first) == 3)
other = value("SELECT id FROM reports WHERE email = 'other@example.org'")
answers = [panel("block_hash", ids=[first, other]), panel("block_hash", ids=[first, 999999]), panel("block_hash", ids=[]), panel("block_hash", ids="x")]
check("torrents of two reports are not decided together, nor one that is not there", [a[0] for a in answers] == [400, 404, 400, 400] and banned(1, 2, 3) == [0, 0, 0], answers)

count = len(letters())
code, answer = panel("block_hash", ids=[kept[0]["id"], kept[1]["id"]])
check("some of them blocked: these two, everybody who reported one of them answered, the third still waits", code == 200 and banned(1, 2, 3) == [1, 1, 0] and answer["closed"] == 3
      and [r["infoHash"] for r in rows("SELECT infoHash FROM reports")] == [H(3)] and value("SELECT COUNT(*) FROM archives WHERE blocked = 1 AND group_id = ?", first) == 2, (code, answer))
last = letters()[-1]
check("… their sender gets one letter with both and without the third", len(letters()) == count + 1 and H(1) in last["text"] and H(2) in last["text"] and H(3) not in last["text"] and "hashes below have been" in last["text"] and len(letters("other@example.org")) == 2, last)
blocked_by = rows("SELECT info_hash, source_id FROM banned_hashes WHERE source = 'report' ORDER BY info_hash")
check("… each block belongs to the number it came from", [b["source_id"] for b in blocked_by] == [kept[0]["id"], kept[1]["id"]], blocked_by)
seen = opened(kept[2]["id"])["torrents"]
check("… and the window shows where each one is", [(x["state"], x["here"]) for x in seen] == [("blocked", False), ("blocked", False), ("opened", True)], seen)
state = guest.post("check_status", {"search_query": str(first), "email": "jan@example.org"})[1]
check("their sender reads the state of each on the status page", [(x["id"], x["status"], x["blocked"]) for x in state["torrents"]] == [(kept[0]["id"], "archived", True), (kept[1]["id"], "archived", True), (kept[2]["id"], "opened", False)], state)
panel("send_email", id=kept[2]["id"], message="Two are gone, the third is not yours.", format="plain")
body = letters()[-1]["text"]
check("a letter of the team lists them all, each with its state", all(H(n) in body for n in (1, 2, 3)) and body.count("Blocked") >= 2, body[:900])
check("… and stands on the status page under any of the numbers", all("not yours" in guest.post("check_status", {"search_query": str(k["id"]), "email": "jan@example.org"})[1]["team_message"]["html"] for k in kept))

code, answer = panel("change_status", ids=[kept[2]["id"]], checked=1)
code2, answer2 = panel("delete_report", ids=[kept[2]["id"]])
check("the third is reviewed and archived without a block", (code, code2) == (200, 200) and banned(3) == [0] and value("SELECT COUNT(*) FROM archives WHERE group_id = ?", first) == 3)
count = len(letters())
code, answer = panel("unblock_hash", ids=[k["id"] for k in kept], source="archives")
check("the blocks of all of them are lifted at once, with one letter", code == 200 and banned(1, 2, 3) == [0, 0, 0] and len(letters()) == count + 1 and "2" in answer["message"], (code, answer))
code, answer = panel("block_archived", ids=[k["id"] for k in kept])
check("… put on again in the archive", code == 200 and banned(1, 2, 3) == [1, 1, 1], (code, answer))
code, answer = panel("restore_report", ids=[kept[0]["id"], kept[2]["id"]])
check("… and some of them opened again, still blocked", code == 200 and answer["blocked"] and value("SELECT COUNT(*) FROM reports WHERE group_id = ? AND blocked = 1", first) == 2, (code, answer))
code, answer = panel("delete_permanently", ids=[kept[0]["id"], kept[2]["id"]], password=_lib.ADMIN_PASS, reason="", source="reports", unblock=True)
check("two deleted for good, and unblocked when that is asked", code == 200 and rows("SELECT id FROM reports WHERE group_id = ?", first) == [] and banned(1, 2, 3) == [0, 1, 0], (code, answer))
code, answer = send("\n".join([H(50), H(51)]), "gone@example.org")
panel("delete_report", ids=answer["ids"])
panel("forget_person", kind="report", id=answer["ids"][1])
check("a person taken out of one torrent of a report is taken out of all of it", rows("SELECT name, email, ip, add_message FROM archives WHERE group_id = ?", answer["id"]) == [{"name": "", "email": "", "ip": "", "add_message": ""}] * 2
      and value("SELECT COUNT(*) FROM sent_emails WHERE to_email = 'gone@example.org'") == 0)

code, answer = send("\n".join([H(60), H(61)]), "both@example.org")
_lib.php("closeBlockedReports($db, $cfg, $data);", [H(60), H(61)])
check("two torrents of one report closed together are one letter", len(letters("both@example.org")) == 2 and H(60) in letters("both@example.org")[-1]["text"] and H(61) in letters("both@example.org")[-1]["text"], letters("both@example.org"))

try:
    from playwright.sync_api import sync_playwright
except ImportError:
    skip("the pages", "no Playwright here")
    finish()
until = lambda page, test: any(test() or page.wait_for_timeout(50) for _ in range(200))
change("DELETE FROM reports")
with sync_playwright() as play:
    try:
        browser = play.chromium.launch()
    except Exception:
        skip("the pages", "Chromium of Playwright's is not here")
        finish()

    def page(cookies=()):
        seen = browser.new_context(viewport={"width": 1300, "height": 1000}, reduced_motion="reduce")
        seen.add_cookies([{"name": c.name, "value": c.value, "url": BASE} for c in cookies])
        p = seen.new_page()
        p.set_default_timeout(15000)
        p.errors, p.sent = [], []
        p.on("pageerror", lambda e: p.errors.append(str(e)[:300]))
        p.on("request", lambda r: p.sent.append((r.url.split("endpoint=")[-1], r.post_data)) if r.method == "POST" else None)
        return p

    p = page()
    p.goto(BASE + "?action=report")
    for name in ("name", "representative", "company", "objectTitle", "link"):
        p.fill("#report-form [name=%s]" % name, FORM[name])
    p.fill("#email", "web@example.org")
    p.fill("#report-torrents", "\n".join([H(70), H(71), "oops"]))
    said = p.inner_text("#report-torrents-count")
    p.click("#report-submit")
    refused = "has-error" in p.locator(".form-group", has=p.locator("#report-torrents")).get_attribute("class") and value("SELECT COUNT(*) FROM reports") == 0
    p.fill("#report-torrents", "\n".join([H(70), H(71), "magnet:?xt=urn:btih:%s&dn=Three" % H(72), H(2)]))
    p.click("#report-submit")
    p.wait_for_selector("#report-done:not([hidden])")
    text = p.inner_text("#report-done")
    number = value("SELECT MIN(id) FROM reports")
    check("the form counts what is pasted, stops at a line that is no hash, and shows the number and what became of the rest", "2 valid" in said and "1 invalid" in said and refused and "Torrents in it: 3" in text and H(2) in text and "blocked already" in text
          and "#%d" % number in text and p.evaluate("document.activeElement.id") == "report-done" and p.errors == [], (said, refused, text, p.errors))
    p.click("#report-again")
    check("the next report keeps who sends it and nothing of the last one", p.input_value("#company") == FORM["company"] and p.input_value("#email") == "web@example.org" and p.input_value("#report-torrents") == p.input_value("#link") == "" and p.evaluate("document.activeElement.id") == "objectTitle")
    p.goto(BASE + "?action=status")
    p.fill("#search_query", str(number))
    p.fill("#status_email", "web@example.org")
    p.click("#status-form [type=submit]")
    until(p, lambda: p.locator("#res-torrents li").count() == 3)
    check("the status page lists the torrents of the report", p.locator("#res-torrents li").count() == 3 and "Awaiting" in p.inner_text("#res-torrents li:first-child") or "Pending" in p.inner_text("#res-torrents li:first-child"), p.inner_text("#res-torrents"))

    p = page(owner.cookies())
    p.goto(BASE + "?action=admin")
    until(p, lambda: p.locator("#reports-body [data-report-id]").count() == 1)
    row = p.inner_text("#reports-body tr")
    p.click("#reports-body [data-report-id]")
    p.wait_for_selector("#actionModal.show .rep-torrents")
    until(p, lambda: any(s[0] == "admin/notify_review" for s in p.sent))
    p.locator(".rep-torrents li input").nth(1).uncheck()
    counted = p.inner_text(".rep-torrents-head")
    p.fill("#modal-email-msg", "Half written")
    p.click("#modal-block")
    p.wait_for_selector("#commonConfirmModal.show")
    asked = p.inner_text("#commonConfirm-msg")
    p.click("#commonConfirm-ok")
    until(p, lambda: p.locator(".rep-torrents li.rep-t-off").count() == 2)
    check("the panel shows how many the row holds, blocks the ticked ones, and stays on the rest with the letter half written", "Torrents: 3" in row and "2 of 3" in counted and "(2)" in asked and banned(70, 71, 72) == [1, 0, 1]
          and p.locator("#actionModal.show").count() == 1 and p.input_value("#modal-email-msg") == "Half written" and "1 of 3" in p.inner_text(".rep-torrents-head"), (row, counted, asked, banned(70, 71, 72), p.inner_text("#modal-torrents")))
    p.locator(".rep-torrents li input").first.uncheck()
    check("nothing ticked, nothing to press", p.locator("#modal-block").is_disabled() and p.locator("#modal-archive").is_disabled())
    p.locator(".rep-torrents li input").first.check()
    p.click("#modal-archive")
    p.wait_for_selector("#commonConfirmModal.show")
    p.click("#commonConfirm-ok")
    until(p, lambda: p.locator("#actionModal.show").count() == 0)
    check("the last ones decided, the window closes", p.locator("#actionModal.show").count() == 0 and value("SELECT COUNT(*) FROM reports") == 0 and p.errors == [], p.errors)
finish()
