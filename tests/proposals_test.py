"""What a moderator is told before a proposal, a registration or a deletion changes somebody's words.  python tests/run.py proposals"""
import _lib
from _lib import check, change, settings, value

_lib.guard()
settings(users_enabled=1, index_enabled=1, tracker_mode="blacklist", wl_allow_description=1, wl_content_review=0, wl_edit_max_pending=9, antispam_enabled=0, rate_limit_user_login=1000)
BASE = _lib.site()
RIGHTS = ["index.browse", "content.submit", "content.propose", "content.view", "whitelist.view"]
for name in ("pr_ann", "pr_bea", "pr_cel"):
    _lib.account(name, RIGHTS)
ann, bea, cel = (_lib.Browser(BASE).member("pr_" + n) for n in ("ann", "bea", "cel"))
owner = _lib.Browser(BASE).sign_in()
queue = lambda: owner.post("admin/wl_content", {"op": "edits"})[1]["rows"]


def torrent(n, name):
    found = "e7" * 19 + "%02x" % n
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at) VALUES (?, ?, 'done', NOW())", found, name)
    return found


words = lambda h: value("SELECT COALESCE((SELECT description FROM whitelist WHERE info_hash = ?), (SELECT description FROM hash_content WHERE info_hash = ?))", h, h)

H = torrent(1, "Two corrections")
code, answer = ann.post("content_submit", {"hash": H, "description": "Directed by Jan Kowalsky, 1998"})
check("a first description is in", code == 200 and answer.get("saved") is True, (code, answer))
opened = {b: b.call("index_info&hash=" + H)[1]["content_edit"] for b in (bea, cel)}
for who, text in ((bea, "Directed by Jan Kowalski, 1998"), (cel, "Directed by Jan Kowalsky, 1999")):
    code, answer = who.post("content_submit", {"hash": H, "description": text, "kind": "edit", "base": opened[who]["base"]})
    check("a correction waits", code == 200 and answer.get("proposed") is True, (code, answer))
first, second = queue()
check("neither is on an older version yet", first["stale"] is False and second["stale"] is False and "base_sha" not in first, (first, second))
code, answer = owner.post("admin/wl_content", {"op": "edit_apply", "id": first["id"], "sha": first["sha"]})
check("the first goes in", code == 200 and words(H) == "Directed by Jan Kowalski, 1998", (code, answer))
second = queue()[0]
check("the queue says that the other one was written before it", second["stale"] is True, second)
code, answer = owner.post("admin/wl_content", {"op": "edit_apply", "id": second["id"], "sha": second["sha"]})
check("… and does not put it in by the way", code == 409 and answer.get("stale") is True and words(H) == "Directed by Jan Kowalski, 1998", (code, answer))
code, answer = owner.post("admin/wl_content", {"op": "edit_apply", "id": second["id"], "sha": second["sha"], "force": 1})
check("… only when the moderator says so", code == 200 and words(H) == "Directed by Jan Kowalsky, 1999", (code, answer))
code, answer = owner.post("admin/wl_content", {"op": "edit_reject", "id": second["id"]})
check("a proposal is decided once", code == 404 and value("SELECT status FROM wl_content_edits WHERE id = ?", second["id"]) == "applied", (code, answer))

H = torrent(2, "Held for a person")
ann.post("content_submit", {"hash": H, "description": "written in the index"})
row = change("INSERT INTO whitelist (info_hash, name, source, review_status) VALUES (?, 'Held for a person', 'api', 'pending')", H)
code, answer = ann.call("index_info&hash=" + H)
check("a torrent whose registration waits still shows its description", "written in the index" in answer.get("description_html", "") and answer["can_content_delete"] in ("own", None), (code, answer.get("description_html")))
code, answer = owner.post("admin/whitelist_review", {"op": "approve", "ids": [row]})
change("DELETE FROM index_hashes WHERE info_hash = ?", H)
code, answer = ann.call("index_info&hash=" + H)
check("… and after it is accepted", code == 200 and "written in the index" in answer.get("description_html", "") and value("SELECT COUNT(*) FROM hash_content WHERE info_hash = ?", H) == 0, (code, answer))

bare = change("INSERT INTO whitelist (info_hash, name, source) VALUES (?, 'Without words', 'web')", "e7" * 19 + "03")
code, answer = owner.post("admin/whitelist_delete", {"ids": [row, bare], "look": 1})
check("before a deletion the panel knows how many descriptions are among the chosen", code == 200 and answer.get("texts") == 1 and value("SELECT COUNT(*) FROM whitelist WHERE id IN (?, ?)", row, bare) == 2, (code, answer))
code, answer = owner.post("admin/whitelist_delete", {"ids": [row, bare]})
check("… and deletes the entries, not the words", code == 200 and answer.get("removed") == 2 and words(H) == "written in the index", (code, answer))

H = torrent(4, "Blocked")
change("INSERT INTO banned_hashes (info_hash, reason, source) VALUES (?, 'x', 'admin')", H)
code, answer = owner.post("admin/index_promote", {"hashes": [H]})
check("a blocked torrent is not reported as promoted", code == 200 and answer["promoted"] == 0 and answer["summary"]["banned"] == 1, (code, answer))
_lib.finish()
