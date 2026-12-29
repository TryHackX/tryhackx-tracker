"""A report from the form to the archive: what its sender reads, what the panel shows, who else reported the same torrent.  python tests/run.py report_states"""
import html.parser
import json
import os
import re
import shutil
import subprocess
import tempfile

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, site, skip, value

_lib.guard()
settings(tracker_mode="blacklist", blacklist_path=os.path.join(_lib.FILES, "blacklist").replace("\\", "/"), blocks_joined_at=1, transparency_enabled=1, users_enabled=1, rate_limit=1000, rate_limit_appeal=5,
         rate_limit_status=1000, rate_limit_block_check=1000, recaptcha_enabled=0, default_language="en", auto_archive_days=90, api_enabled=1, api_ban_exempt_ips="127.0.0.1", confirm_mail_daily_cap=1000)
open(os.path.join(_lib.FILES, "blacklist"), "a").close()
BASE = site()
owner, guest = Browser(BASE).sign_in(), Browser(BASE)
guest.page("?action=report")
A, B, C, D, E = (t * 20 for t in ("a1", "b2", "c3", "d4", "e5"))
NAMES = {"name": "Jan O'Brien", "company": "Smith & Sons", "representative": '"SuperFilm" Sp. z o.o.', "objectTitle": "Film <b>x</b> & friends"}


def send(one, email="jan@example.org", **more):
    return guest.post("submit_report", {**NAMES, "email": email, "link": "https://example.org/a", "infoHash": one, "add_message": "Mine & only mine\nsecond line", **more})


def status(query, email="jan@example.org"):
    return guest.post("check_status", {"search_query": str(query), "email": email})[1]


listing = lambda **q: owner.call("admin/fetch_reports&" + "&".join("%s=%s" % (k, _lib.urllib.parse.quote(str(v))) for k, v in q.items()))[1]
mail = lambda to: [m["subject"] for m in _lib.mails(to)]
banned = lambda one: value("SELECT COUNT(*) FROM banned_hashes WHERE info_hash = ?", one) == 1

code, answer = send(A)
first = answer.get("id")
stored = rows("SELECT name, company, representative, objectTitle, add_message FROM reports WHERE id = ?", first)[0]
check("a report is stored as it was typed", code == 200 and {k: stored[k] for k in NAMES} == NAMES and stored["add_message"] == "Mine & only mine\nsecond line", (code, stored))
said = status(first)
check("the status page says the same words", {k: said[k] for k in ("company", "representative", "objectTitle")} == {k: NAMES[k] for k in ("company", "representative", "objectTitle")}, said)
check("… the panel too, and finds them", all([r["id"] for r in listing(search=q)["reports"]] == [first] for q in ("Smith & Sons", "O'Brien", '"SuperFilm"', "<b>x</b>")))
check("… a sign of the database's own language is a sign", listing(search="Sm_th")["total"] == 0)
edit = lambda number, words, **more: owner.post("admin/update_field", {"id": number, "field": "company", "value": words, **more})
check("a correction is stored as typed, and saying the same again is no error", edit(first, "Smith & Sons Ltd")[1].get("value") == "Smith & Sons Ltd" and edit(first, "Smith & Sons Ltd")[0] == 200
      and status(first)["company"] == "Smith & Sons Ltd")
check("… a report that is not there is", edit(999999, "x")[0] == 404)

waiting = lambda: listing()["pending_reports"]
before = waiting()
check("nobody has read it: it waits", said["status"] == "pending", said)
answer = owner.post("admin/notify_review", {"id": first})[1]
check("somebody opens it: the sender is told, and it still waits for a decision", answer["opened"] and status(first)["status"] == "opened" and waiting() == before and any("Under Review" in m for m in mail("jan@example.org")), answer)
letters = len(mail("jan@example.org"))
check("… the second opening tells nobody anything", owner.post("admin/notify_review", {"id": first})[1]["opened"] is False and len(mail("jan@example.org")) == letters)
change("UPDATE reports SET timestamp = NOW() - INTERVAL 100 DAY WHERE id = ?", first)
sweep = lambda: php("autoArchiveOldReports($db, $cfg);")
sweep()
check("however old, a report that was only read stays in the queue", value("SELECT COUNT(*) FROM reports WHERE id = ?", first) == 1)
answer = owner.post("admin/change_status", {"id": first, "checked": 1})[1]
check("the decision has a button of its own", answer["checked"] == 1 and status(first)["status"] == "checked" and waiting() == before - 1 and any("Reviewed" in m for m in mail("jan@example.org")), answer)
letters = len(mail("jan@example.org"))
check("… pressed twice it says the same, once", owner.post("admin/change_status", {"id": first, "checked": 1})[1]["checked"] == 1 and len(mail("jan@example.org")) == letters)
sweep()
check("… its ninety days begin with the decision", value("SELECT COUNT(*) FROM reports WHERE id = ?", first) == 1)
owner.post("admin/change_status", {"id": first, "checked": 0})
check("… and it can be taken back", status(first)["status"] == "opened" and waiting() == before and rows("SELECT checked_at FROM reports WHERE id = ?", first)[0]["checked_at"] is None)
owner.post("admin/send_email", {"id": first, "message": "Please send the [b]licence[/b].", "format": "plain"})
letter = status(first)["team_message"]
check("what the team wrote is on the status page", letter and "Please send the [b]licence[/b]." in letter["html"], letter)
check("… and only what the team wrote", status(send(E, "eve@example.org")[1]["id"], "eve@example.org")["team_message"] is None)
owner.post("admin/change_status", {"id": first, "checked": 1})
change("UPDATE reports SET checked_at = NOW() - INTERVAL 91 DAY WHERE id = ?", first)
sweep()
check("ninety days after the decision it goes to the archive", value("SELECT COUNT(*) FROM archives WHERE id = ? AND checked = 1", first) == 1 and status(first)["status"] == "archived")

one, two = send(B)[1]["id"], send(B, "ann@example.org", company="Another Company")[1].get("id")
check("a second person reports the same torrent and gets a number", bool(one and two), (one, two))
code, answer = send(B)
check("the same person hears that the first one waits, with its number", code == 409 and answer == {"error": "duplicate", "id": one}, (code, answer))
check("the panel shows how many there are", {r["id"]: r["same_open"] for r in listing()["reports"] if r["infoHash"] == B} == {one: 2, two: 2}
      and owner.call("admin/fetch_reports&id=%d" % one)[1]["report"]["same_hash"] == {"open": 2, "archived": 0})
code, answer = owner.post("admin/block_hash", {"id": two})
check("a block answers both", code == 200 and answer["closed"] == 2 and value("SELECT COUNT(*) FROM archives WHERE infoHash = ? AND blocked = 1 AND checked = 1", B) == 2 and banned(B), (code, answer))
check("… and both are told", any("Action Taken" in m for m in mail("ann@example.org")) and any("#%d" % one in m and "Action Taken" in m for m in mail("jan@example.org")))
check("… and read it on the status page", all(status(n, who)["blocked"] is True for n, who in ((one, "jan@example.org"), (two, "ann@example.org"))))

letters = len(mail("ann@example.org")), len(mail("jan@example.org"))
code, answer = owner.post("admin/unblock_hash", {"id": two, "source": "archives"})
check("it is taken back from the archive, where the report stays", code == 200 and not banned(B) and value("SELECT COUNT(*) FROM archives WHERE infoHash = ? AND blocked = 0", B) == 2, (code, answer))
check("… with one letter", (len(mail("ann@example.org")), len(mail("jan@example.org"))) == (letters[0] + 1, letters[1]) and "lifted" in mail("ann@example.org")[-1], mail("ann@example.org")[-1:])
check("once free, it cannot be freed again", owner.post("admin/unblock_hash", {"id": two, "source": "archives"})[0] == 400)
code, answer = owner.post("admin/restore_report", {"id": two})
kept = rows("SELECT opened_at, checked, checked_at, company FROM reports WHERE id = ?", two)
check("a report brought back is open for a new decision", code == 200 and kept and kept[0]["checked"] == 0 and kept[0]["checked_at"] is None and kept[0]["company"] == "Another Company", (code, kept))
check("one that nobody had decided is decided by going to the archive", owner.post("admin/delete_report", {"id": two})[1].get("success") and value("SELECT checked FROM archives WHERE id = ?", two) == 1)

appeal = lambda one, email="pat@example.org", **more: guest.post("submit_appeal", {"infoHash": one, "name": "Pat O'Hara", "email": email, "message": "It is mine & free", **more})
code, answer = appeal(C)
check("without a block there is nothing to appeal against, and the answer says so", code == 404 and "not blocked" in answer["error"], (code, answer))
owner.post("admin/banned_add", {"input": C, "reason": "by hand"})
check("a name longer than the column is a field to correct", appeal(C, name="x" * 300) == (400, {"error": appeal(C, name="x" * 300)[1]["error"], "fields": ["name"]}))
code, answer = appeal(C)
mine = rows("SELECT id, report_id, name, message FROM appeals WHERE infoHash = ?", C)
check("a block put on by hand can be appealed against", code == 200 and mine and mine[0]["report_id"] is None and mine[0]["name"] == "Pat O'Hara" and mine[0]["message"] == "It is mine & free", (code, answer, mine))
code, answer = owner.post("admin/resolve_appeal", {"id": mine[0]["id"], "status": "accepted", "unblock": True})
check("… and granted", code == 200 and not banned(C) and any("Accepted" in m["text"] for m in _lib.mails("pat@example.org")), (code, answer))
for n in range(12):
    appeal("nonsense")
owner.post("admin/banned_add", {"input": D, "reason": "by hand"})
got = [appeal(D, "p%d@example.org" % n)[0] for n in range(5)]
check("only appeals that were sent count towards the limit, not the attempts", got == [200, 200, 200, 200, 429], got)

_, key = owner.post("admin/api_client_create", {"label": "Office", "scope": "abuse", "abuse_auto_block": 1})
_, slow = owner.post("admin/api_client_create", {"label": "Slow office", "scope": "abuse"})
batch = lambda who, *hashes, **more: Browser(BASE).call("v1/blacklist/submit", "POST", {"items": [{"hash": h, "title": "Film & co"} for h in hashes], **more}, {"Authorization": "Bearer " + who["bearer"]})[1]
F, G = "f6" * 20, "97" * 20
early = send(F, "mal@example.org")[1]["id"]
answer = batch(slow, F, statement="We declare it in good faith & fully.")
check("a report somebody sent before does not shut a partner out", answer["results"][0]["status"] == "received", answer)
again = batch(slow, F)
check("… their own does, with its number", again["results"][0]["status"] == "duplicate" and again["results"][0]["report_id"] == answer["results"][0]["report_id"], again)
answer = batch(key, F, statement=True)
check("one trusted to block blocks, whoever was first", answer["results"][0]["status"] == "blocked" and banned(F) and value("SELECT COUNT(*) FROM reports WHERE infoHash = ?", F) == 0
      and value("SELECT COUNT(*) FROM archives WHERE infoHash = ? AND blocked = 1", F) == 3, answer)
check("… and the one who was first is told", any("#%d" % early in m and "Action Taken" in m for m in mail("mal@example.org")), mail("mal@example.org"))
kept = [r["statement"] for r in rows("SELECT statement FROM archives WHERE infoHash = ? ORDER BY id", F)]
check("a declaration of good faith is kept with the report, word for word", kept == [None, "We declare it in good faith & fully.", "1"], kept)

page = _lib.scripts("admin-rp-") + _lib.scripts("admin-common")
cut = lambda name: page[page.index("\n    function %s(" % name):page.index("\n    }\n", page.index("\n    function %s(" % name)) + 7]
evil = '"><img src=x onerror=alert(1)>\'`${1}'
script = """
const document = { createElement: () => ({ set textContent(v) { this.v = String(v); }, get innerHTML() { return this.v.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); } }) };
const window = { AdminCommon: { fmtDate: (at) => String(at) } };
const t = Object.assign((k) => k, { key: (k) => k, isKey: () => false, html: (k) => k, ah: () => '', num: (n) => n });
""" + re.search(r"^    const EDITED = .*\n", page, re.M).group(0) + "".join(cut(f) for f in ("esc", "escAttr", "linkHtml", "renderMessage", "openButton", "reportRow", "appealRow", "editable", "reportInfoHtml")) + """
const evil = %s, words = (keys) => Object.fromEntries(keys.map(k => [k, evil]));
const r = Object.assign(words(['name', 'email', 'company', 'representative', 'objectTitle', 'link', 'infoHash', 'ip', 'timestamp', 'magnet_link', 'add_message', 'statement', 'api_client_label']), { id: 1, same_open: 2, same_hash: { open: 1, archived: 1 } });
const a = Object.assign(words(['name', 'email', 'message', 'infoHash', 'ip', 'timestamp', 'status']), { id: 1, report_id: 1 });
process.stdout.write([reportRow(r), appealRow(a), reportInfoHtml(r, true)].join('\\n'));
""" % json.dumps(evil)
if shutil.which("node"):
    with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8") as f:
        f.write(script)
    done = subprocess.run(["node", f.name], capture_output=True, text=True, encoding="utf-8")
    os.unlink(f.name)
    tags, handlers = [], []

    class Reader(html.parser.HTMLParser):
        def handle_starttag(self, tag, attrs):
            tags.append(tag)
            handlers.extend(name for name, _ in attrs if name.startswith("on") or name == "src")

    Reader().feed(done.stdout)
    check("somebody else's words stay words in the tables and in the window", done.returncode == 0 and tags.count("tr") == 2 and "img" not in tags and handlers == [], (done.stderr[:400], tags, handlers))
else:
    skip("somebody else's words stay words in the tables and in the window", "node is not here")

change("INSERT INTO archives (id, name, representative, company, email, objectTitle, link, infoHash, ip, add_message, checked, blocked, timestamp) VALUES (9001, 'Jan O&#039;Brien', '&quot;A&quot;', 'Smith &amp;amp; Sons',"
       " 'x@example.org', '5 &lt; 6 &amp;amp; 7', 'https://example.org/', ?, '', 'plain &eacute;', 1, 0, NOW())", G)
change("INSERT INTO archives (id, name, representative, company, email, objectTitle, link, infoHash, ip, add_message, checked, blocked, api_client_id, timestamp) VALUES (9002, 'As &amp; sent', 'r', 'c', '', 't', '', ?, '', '', 1, 0, 1, NOW())", G)
told = json.loads(php("require_once 'includes/schema/steps.php'; echo json_encode(schemaReportTexts($db, false));"))
check("it can be asked first what would change", len([t for t in told if t[1] == 9001]) == 4 and value("SELECT name FROM archives WHERE id = 9001") == "Jan O&#039;Brien", told)
php("require_once 'includes/schema/steps.php'; schemaReportTexts($db, true);")
kept = rows("SELECT name, representative, company, objectTitle, add_message FROM archives WHERE id = 9001")[0]
check("one layer comes off, all of them where the panel's table added more", kept == {"name": "Jan O'Brien", "representative": '"A"', "company": "Smith & Sons", "objectTitle": "5 < 6 &amp; 7", "add_message": "plain &eacute;"}, kept)
check("… a partner's words are left as they were sent", value("SELECT name FROM archives WHERE id = 9002") == "As &amp; sent")
check("… words typed since are not touched", value("SELECT COUNT(*) FROM archives WHERE company = 'Smith & Sons Ltd'") == 1)
finish()
