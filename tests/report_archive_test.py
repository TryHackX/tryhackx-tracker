"""Reports and appeals in and out of the archive: whose block is whose, who is told what, and what the archive forgets.
python tests/report_archive_test.py"""
import json
import os

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, site, value

BASE = site()
settings(tracker_mode="blacklist", blacklist_path=os.path.join(_lib.FILES, "blacklist").replace("\\", "/"), blocks_joined_at=1, transparency_enabled=1, sent_emails_retention_days=0, users_enabled=1)
owner = Browser(BASE).sign_in()


def put(table, **row):
    change("INSERT INTO `%s` (%s) VALUES (%s)" % (table, ", ".join("`%s`" % k for k in row), ", ".join("?" * len(row))), *row.values())
    return row["id"]


def report(number, two, table="reports", **more):
    return put(table, **{"id": number, "name": "Jan Nowak", "representative": "Law Office", "company": "Studio", "email": "jan@example.org", "objectTitle": "Film", "link": "https://example.org/",
                         "infoHash": two * 20, "ip": "192.0.2.7", "add_message": "My words", **more})


def appeal(number, two, kind="unblock", table="appeals", **more):
    return put(table, **{"id": number, "infoHash": two * 20, "name": "Ann %d" % number, "email": "ann%d@example.org" % number, "message": "Please", "appeal_type": kind, "ip": "192.0.2.8", **more})


ban = lambda two: (rows("SELECT reason, source, source_id FROM banned_hashes WHERE info_hash = ?", two * 20) or [None])[0]
where = lambda number: [t for t in ("appeals", "appeal_archives") if value("SELECT COUNT(*) FROM `%s` WHERE id = ?" % t, number)]
archived = lambda number: (rows("SELECT status, admin_response FROM appeal_archives WHERE id = ?", number) or [None])[0]

owner.post("admin/banned_add", {"input": "a1" * 20, "reason": "court decision 12/26"})
report(11, "a1", "archives", blocked=1, checked=1, timestamp="2026-01-02 03:04:05")
code, answer = owner.call("admin/fetch_reports&source=archives&id=11")
check("the window knows that the block belongs to another case", answer["report"]["ban"] == {"reason": "court decision 12/26", "own": False}, answer["report"].get("ban"))
code, answer = owner.post("admin/restore_report", {"id": 11})
check("a report brought back leaves the block alone and says so", code == 200 and answer.get("blocked") is True and ban("a1") == {"reason": "court decision 12/26", "source": "admin", "source_id": None}
      and rows("SELECT checked, blocked FROM reports WHERE id = 11") == [{"checked": 0, "blocked": 1}], (code, answer, ban("a1")))
php("autoArchiveOldReports($db, $cfg);")
check("… and stays open, however old it is", value("SELECT COUNT(*) FROM reports WHERE id = 11") == 1)
code, answer = owner.post("admin/delete_permanently", {"id": 11, "password": _lib.ADMIN_PASS, "source": "reports"})
check("deleted for good, it leaves the block as well", code == 200 and answer.get("unblocked") is False and ban("a1") is not None, (code, answer))

report(12, "a2")
owner.post("admin/block_hash", {"id": 12})
appeal(31, "a2", report_id=12)
appeal(32, "a2", report_id=12)
code, answer = owner.call("admin/fetch_reports&source=archives&id=12")
check("a block of this very report is known as its own, and so are the appeals that wait", answer["report"]["ban"]["own"] is True and answer["report"]["pending_appeals"] == 2, answer["report"])
code, answer = owner.post("admin/delete_permanently", {"id": 12, "password": _lib.ADMIN_PASS, "source": "archives", "unblock": True})
check("nothing about the sender is left behind, the copy of the last mail included", value("SELECT COUNT(*) FROM sent_emails WHERE report_id IN (11, 12)") == 0)
check("with the box ticked the block goes with the report, and the authors of waiting appeals are told", code == 200 and answer.get("unblocked") is True and answer.get("appeals_closed") == 2
      and ban("a2") is None and where(31) == [], (code, answer))

report(13, "b1")
owner.post("admin/block_hash", {"id": 13})
for number in (41, 42, 43):
    appeal(number, "b1", report_id=13)
appeal(44, "b1", "block")
code, answer = owner.call("admin/fetch_appeals&id=41")
check("the window of an appeal names the others about the same torrent", [o["id"] for o in answer["appeal"]["others"]] == [42, 43, 44], answer["appeal"].get("others"))
owner.post("admin/resolve_appeal", {"id": 41, "status": "rejected"})
check("a refusal answers one person only", archived(41)["status"] == "rejected" and where(42) == ["appeals"] and where(43) == ["appeals"])
code, answer = owner.post("admin/resolve_appeal", {"id": 42, "status": "accepted", "unblock": True})
check("what is granted is granted to everybody who asked for it, and to nobody who asked for the opposite", answer.get("auto_closed") == 1 and archived(42)["status"] == "accepted"
      and archived(43)["status"] == "accepted" and "unblocked" in archived(43)["admin_response"] and where(44) == ["appeals"], (answer, archived(43)))
report(14, "b1")
appeal(45, "b1")
code, answer = owner.post("admin/block_hash", {"id": 14})
check("a block fulfils the request to block, and leaves the appeal against it to be read", answer.get("auto_closed") == 1 and archived(44)["status"] == "accepted" and where(45) == ["appeals"], answer)

owner.post("admin/resolve_appeal", {"id": 45, "status": "accepted", "unblock": True, "admin_response": "You are right"})
code, answer = owner.call("admin/fetch_appeals&source=archives&id=45")
check("the archive knows that the torrent is free since", answer["appeal"]["hash_blocked"] is False and ban("b1") is None)
code, answer = owner.post("admin/restore_appeal", {"id": 45})
check("reopened without the box, the answer says that the torrent stays unblocked, and the old answer is kept", code == 200 and "stays unblocked" in answer["message"] and ban("b1") is None
      and value("SELECT admin_response FROM appeals WHERE id = 45") == "You are right", (code, answer))
owner.post("admin/resolve_appeal", {"id": 45, "status": "accepted", "unblock": True})
change("UPDATE appeal_archives SET report_id = 14 WHERE id = 45")
code, answer = owner.post("admin/restore_appeal", {"id": 45, "put_back": True})
check("… with it the torrent is blocked again, for the reason of its report", code == 200 and ban("b1") == {"reason": "Report #14 blocked", "source": "report", "source_id": 14}
      and value("SELECT blocked FROM archives WHERE id = 14") == 1, (code, answer, ban("b1")))

partner = change("INSERT INTO api_clients (label, key_id, secret_hash) VALUES ('Partner', ?, ?)", "k" * 16, "0" * 64)
report(15, "c1", api_client_id=partner)
code, answer = owner.post("admin/delete_report", {"id": 15})
check("Archive keeps who filed the report", code == 200 and value("SELECT api_client_id FROM archives WHERE id = 15") == partner, (code, answer))

appeal(51, "d1", status="rejected", admin_response="No")
appeal(51, "d1", "unblock", "appeal_archives", status="pending")
done = php("$a = $db->query('SELECT * FROM appeals WHERE id = 51')->fetch(); echo json_encode(archiveAppeal($db, $a));")
check("an appeal that is in both places ends in the archive, with its last answer", done == "true" and where(51) == ["appeal_archives"] and archived(51)["admin_response"] == "No", (done, where(51)))

count = lambda: {k: v for k, v in Browser(BASE).call("transparency")[1].items() if k in ("aggregates", "data")}
report(16, "e1", "archives", blocked=1, checked=1, timestamp="2022-01-02 03:04:05")
report(17, "e2", "archives", checked=1)
appeal(61, "e1", table="appeal_archives", status="rejected", timestamp="2022-01-02 03:04:05")
change("INSERT INTO sent_emails (report_id, to_email, subject, message, timestamp) VALUES (16, 'jan@example.org', 'S', 'M', '2022-01-02 03:04:05'), (17, 'jan@example.org', 'S', 'M', NOW())")
before = count()
tick = json.loads(php("require_once 'includes/retention.php'; echo json_encode(retentionTick($db, $cfg));"))
person = "SELECT CONCAT_WS('|', name, email, ip, add_message) AS p, company, infoHash, blocked FROM archives WHERE id = ?"
check("after two years a case forgets its sender and keeps the rest", tick["archived_people"] == 2 and rows(person, 16) == [{"p": "|||", "company": "Studio", "infoHash": "e1" * 20, "blocked": 1}]
      and rows("SELECT CONCAT_WS('|', name, email, ip, message) AS p, status FROM appeal_archives WHERE id = 61") == [{"p": "|||", "status": "rejected"}], (tick, rows(person, 16)))
check("… a younger one keeps everything, and the mails about both go the same way", value(person, 17) == "Jan Nowak|jan@example.org|192.0.2.7|My words" and [r["report_id"] for r in rows("SELECT report_id FROM sent_emails WHERE report_id IN (16, 17)")] == [17],
      (value(person, 17), rows("SELECT report_id, subject, timestamp FROM sent_emails")))
check("the Transparency page counts as before", count() == before and before["aggregates"]["total_requests"] >= 2, before)
_lib.account("plain", ["panel.access", "panel.reports.view", "panel.reports.archive", "panel.appeals.resolve"])
code, answer = Browser(BASE).member("plain").post("admin/forget_person", {"kind": "report", "id": 17})
check("only the owner deletes a person's data by hand", code == 403 and "Jan Nowak" in value(person, 17), (code, answer))
code, answer = owner.post("admin/forget_person", {"kind": "report", "id": 17})
appeal(62, "e2", table="appeal_archives", status="rejected")
code2, answer = owner.post("admin/forget_person", {"kind": "appeal", "id": 62})
check("… of a report, with its mails, and of an appeal", code == code2 == 200 and value(person, 17) == "|||" and value("SELECT COUNT(*) FROM sent_emails WHERE report_id = 17") == 0
      and value("SELECT CONCAT_WS('|', name, email, ip, message) FROM appeal_archives WHERE id = 62") == "|||", (code, code2, answer))
settings(archives_retention_days=0)
report(18, "e3", "archives", timestamp="2020-01-02 03:04:05")
php("require_once 'includes/retention.php'; retentionTick($db, $cfg);")
check("with 0 in Settings nothing is forgotten", "Jan Nowak" in value(person, 18))
finish()
