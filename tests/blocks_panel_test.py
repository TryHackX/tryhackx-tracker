"""The panel's block buttons while the tracker's file cannot be written, and once it can.  python tests/blocks_panel_test.py"""
import os

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, site, value

BASE = site()
GOOD = os.path.join(_lib.FILES, "blacklist").replace("\\", "/")
LOST = os.path.join(_lib.FILES, "no-such-folder", "blacklist").replace("\\", "/")
owner = Browser(BASE).sign_in()


def listed():
    return [line.strip() for line in open(GOOD, encoding="utf-8")] if os.path.isfile(GOOD) else []


def report(two, table="reports", **more):
    row = {"id": int(two, 16) + 1000, "name": "Rep", "representative": "R", "company": "C", "email": "rep@example.org", "objectTitle": "Film " + two,
           "link": "https://example.org/", "infoHash": two * 20, "ip": "127.0.0.1", **more}
    change("INSERT INTO %s (%s) VALUES (%s)" % (table, ", ".join("`%s`" % k for k in row), ", ".join("?" * len(row))), *row.values())
    return row["id"], row["infoHash"]


settings(tracker_mode="blacklist", blacklist_path=LOST, blocks_joined_at=1)

rid, h = report("a1")
code, answer = owner.post("admin/block_hash", {"id": rid})
check("a report is not closed while the tracker still serves the hash, and the panel says why",
      code == 409 and "no-such-folder" in answer.get("error", "") and value("SELECT blocked + checked * 10 FROM reports WHERE id = ?", rid) == 0
      and value("SELECT COUNT(*) FROM archives WHERE id = ?", rid) == 0, (code, answer))
settings(blacklist_path=GOOD)
code, answer = owner.post("admin/block_hash", {"id": rid})
check("the same button works once the file can be written", code == 200 and h in listed() and value("SELECT blocked FROM archives WHERE id = ?", rid) == 1, (code, answer))

rid, h = report("a2", "archives", blocked=1, checked=1)
code, answer = owner.call("admin/fetch_reports&source=archives&id=%d" % rid)
check("an old report that says “blocked” of a hash nobody blocks is marked", answer["report"].get("block_missing") is True, answer)
code, answer = owner.post("admin/block_archived", {"id": rid})
check("… and can be blocked again", code == 200 and h in listed(), (code, answer))
code, answer = owner.post("admin/block_archived", {"id": rid})
check("… once", code == 400, (code, answer))
code, answer = owner.call("admin/fetch_reports&source=archives&id=%d" % rid)
check("… after which the mark is gone", "block_missing" not in answer["report"])

folder = os.path.join(_lib.FILES, "folder").replace("\\", "/")
os.makedirs(folder, exist_ok=True)
settings(blacklist_path=folder)
other, h2 = report("a3", blocked=1)
owner.post("admin/banned_add", {"input": h2})
code, answer = owner.post("admin/unblock_hash", {"id": other})
check("a report does not say “unblocked” while the hash cannot leave the file", code == 409 and value("SELECT blocked FROM reports WHERE id = ?", other) == 1, (code, answer))
appeal = change("INSERT INTO appeals (infoHash, name, email, message, appeal_type, ip) VALUES (?, 'A', 'a@example.org', 'please', 'unblock', '127.0.0.1')", h)
code, answer = owner.post("admin/resolve_appeal", {"id": appeal, "status": "accepted", "unblock": True})
check("an appeal stays open for the same reason", code == 409 and value("SELECT status FROM appeals WHERE id = ?", appeal) == "pending" and value("SELECT blocked FROM archives WHERE id = ?", rid) == 1, (code, answer))
settings(blacklist_path=GOOD)
code, answer = owner.post("admin/resolve_appeal", {"id": appeal, "status": "accepted", "unblock": True})
check("… and lifts the block when it can", code == 200 and h not in listed() and value("SELECT blocked FROM archives WHERE id = ?", rid) == 0
      and value("SELECT COUNT(*) FROM banned_hashes WHERE info_hash = ?", h) == 0, (code, answer))

settings(blacklist_path=LOST)
code, answer = owner.post("admin/banned_add", {"input": "b1" * 20 + "\n" + "b2" * 20, "reason": "DMCA #1"})
check("a ban typed in by hand is saved, and the panel says that the tracker does not know", code == 200 and answer.get("banned") == 2 and "no-such-folder" in (answer.get("problem") or ""), (code, answer))
settings(blacklist_path=GOOD)
wid = change("INSERT INTO whitelist (info_hash, name) VALUES (?, 'On the list')", "b3" * 20)
code, answer = owner.post("admin/whitelist_ban", {"ids": [wid], "reason": "DMCA #2"})
check("a ban of a whitelist row reaches the tracker's file in open mode", code == 200 and answer.get("problem") is None and "b3" * 20 in listed(), (code, answer))
code, answer = owner.call("admin/fetch_banned&search=list")
check("the list of bans has its name", [r["name"] for r in answer["rows"]] == ["On the list"], answer)
code, answer = owner.post("admin/whitelist_unban", {"hash": "b3" * 20})
check("… and Unban takes it out again", code == 200 and "b3" * 20 not in listed(), (code, answer))
settings(blacklist_path=folder)
code, answer = owner.post("admin/whitelist_unban", {"hash": "b1" * 20})
check("… not when the file cannot be read", code == 409 and value("SELECT COUNT(*) FROM banned_hashes WHERE info_hash = ?", "b1" * 20) == 1, (code, answer))

settings(api_enabled="1", blacklist_path=LOST)
code, key = owner.post("admin/api_client_create", {"label": "auto", "scope": "abuse", "abuse_auto_block": 1})
partner = Browser(BASE)
batch = {"reporter": {"name": "N", "representative": "R", "company": "C", "email": "c@example.org"}, "items": [{"hash": t * 20, "title": "Film"} for t in ("c1", "c2", "c1", "c3")]}
code, answer = partner.call("v1/blacklist/submit", "POST", batch, {"Authorization": "Bearer " + key["bearer"]})
check("while the file cannot be written the partner is told so and the reports stay open", code == 200 and [r["error"] for r in answer["results"] if r["status"] == "blocked"] == ["blocked_in_database_only"] * 3
      and answer["results"][2]["status"] == "duplicate" and value("SELECT COUNT(*) FROM reports WHERE blocked = 0 AND infoHash IN (?, ?, ?)", "c1" * 20, "c2" * 20, "c3" * 20) == 3, answer)
settings(blacklist_path=GOOD)
batch["items"] = [{"hash": t * 20, "title": "Film"} for t in ("d1", "d2", "d3")]
code, answer = partner.call("v1/blacklist/submit", "POST", batch, {"Authorization": "Bearer " + key["bearer"]})
check("else the whole batch is blocked and archived, each ban with its own report", answer["summary"]["blocked"] == 3 and {t * 20 for t in ("d1", "d2", "d3")} <= set(listed())
      and [r["n"] for r in rows("SELECT COUNT(*) AS n FROM banned_hashes b JOIN archives a ON a.id = b.source_id AND a.infoHash = b.info_hash WHERE b.source = 'report' AND b.reason LIKE 'API report #%'")] == [3], answer)

settings(rep_enabled="1", rep_who_can_vote="users", users_enabled="1", who_enabled="1")
_lib.account("blockspanel")
member = Browser(BASE).member("blockspanel")
check("a banned torrent cannot be rated, and nobody is told who has it", member.post("rate_hash", {"hash": "d1" * 20, "vote": 1})[0] == 403
      and member.call("hash_who&section=votes&hash=" + "d1" * 20)[0] == 404)
finish()
