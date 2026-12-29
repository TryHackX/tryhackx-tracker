"""Who may read the index and what its buttons really do.  python tests/run.py index_endpoints"""
import os

import _lib
from _lib import check, change, rows, value

_lib.guard()
LIST = os.path.join(_lib.FILES, "whitelist").replace("\\", "/")
_lib.settings(users_enabled=1, index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, index_files_batch=500, index_files_max=1000,
              stats_timeline_enabled=1, stats_timeline_public=0, rate_limit_user_login=1000, rate_limit_index_search=100000, api_enabled=1,
              api_ban_exempt_ips="", api_rate_limit_per_min=4, comments_enabled=1, tracker_mode="whitelist", whitelist_path=LIST)
HAS, ONLY_LISTED, THIRD = "a1" * 20, "b2" * 20, "c3" * 20
for one, name in ((HAS, "In the index"), (THIRD, "Third one")):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, total_size, files_count) VALUES (?, ?, 'done', NOW(), 1200, 1200)", one, name)
change("INSERT INTO index_files (info_hash, path, size) SELECT ?, CONCAT('folder/file-', seq), 1 FROM seq_1_to_1200", HAS)
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket) VALUES (?, 'Only on the list', 'admin', '', '')", ONLY_LISTED)
BASE = _lib.site()


def member(name, *rights):
    _lib.account(name, rights)
    return _lib.Browser(BASE).member(name)


browses = member("ix_browses", "index.browse")
files = member("ix_files", "index.browse", "index.files")
everything = member("ix_all", "index.browse", "index.files", "index.files_all", "whitelist.view", "comment.view")
owner = _lib.Browser(BASE).sign_in()

code, answer = browses.call("index_files&hash=" + HAS)
check("the files of a torrent need the right to them", code == 403 and answer.get("error") == "no_permission", (code, answer))
code, answer = files.call("index_files&hash=" + HAS)
check("… with it the first page comes", code == 200 and len(answer["files"]) == 500 and answer["can_more"] is False, (code, len(answer.get("files", []))))
code, answer = files.call("index_files&hash=%s&offset=500" % HAS)
check("… and no page after it", code == 403 and answer.get("error") == "no_permission", (code, str(answer)[:120]))
code, answer = everything.call("index_files&hash=%s&offset=500" % HAS)
check("the right to all of them opens the next page", code == 200 and len(answer["files"]) == 500, (code, len(answer.get("files", []))))
code, answer = everything.call("index_files&hash=%s&offset=800" % HAS)
check("the last page stops at the site's limit", code == 200 and len(answer["files"]) == 200 and answer["capped"] is True, (code, len(answer.get("files", []))))
code, answer = everything.call("index_files&hash=%s&offset=1000" % HAS)
check("… and past it there is nothing", code == 200 and answer["files"] == [] and answer["capped"] is True, (code, str(answer)[:120]))

code, answer = browses.call("index_info&hash=" + ONLY_LISTED)
check("a torrent of the whitelist needs the right to the whitelist", code == 404 and "Only on the list" not in str(answer), (code, str(answer)[:120]))
code, answer = everything.call("index_info&hash=" + ONLY_LISTED)
check("… with it the window opens", code == 200 and answer.get("name") == "Only on the list", (code, str(answer)[:120]))

code, answer = owner.post("admin/index_promote", {"hashes": [HAS]})
kept = rows("SELECT name, banned FROM whitelist WHERE info_hash = ?", HAS)
check("Promote puts the torrent on the whitelist", code == 200 and answer.get("promoted") == 1 and kept == [{"name": "In the index", "banned": 0}], (code, answer, kept))
with open(LIST, encoding="utf-8") as f:
    check("… and into the tracker's file", HAS in f.read().split())
code, answer = owner.post("admin/index_delete", {"hashes": [HAS]})
left = (value("SELECT COUNT(*) FROM index_hashes WHERE info_hash = ?", HAS), value("SELECT COUNT(*) FROM index_files WHERE info_hash = ?", HAS),
        value("SELECT COUNT(*) FROM index_hashes WHERE info_hash = ?", THIRD))
check("Delete takes the torrent and its files out of the index, and no other", code == 200 and answer.get("removed") == 1 and left == (0, 0, 1), (code, answer, left))

guest = _lib.Browser(BASE)
code, answer = guest.call("stats_timeline&range=24h")
check("a chart that is not public stays closed", code == 403, (code, str(answer)[:120]))
code, answer = owner.call("stats_timeline&range=24h")
check("… except to the panel", code == 200, (code, str(answer)[:120]))

keys = _lib.json.loads(_lib.php("$o = []; foreach (['whitelist', 'federation'] as $s) { $c = apiClientCreate($db, 'ix-' . $s, $s);"
                                " $o[$s] = $c['key_id'] . '.' . $c['secret']; } echo json_encode($o);"))
_lib.settings(fed_enabled=1, fed_export_enabled=1)
ask = lambda key, where="v1/federation/export": guest.call(where, "POST", {"since": 0}, {"Authorization": "Bearer " + key})
code, answer = ask(keys["whitelist"])
check("a key for another purpose does not export the index", code == 403 and "rows" not in answer, (code, str(answer)[:120]))
code, answer = ask(keys["federation"])
check("… the right one does", code == 200 and [r["h"] for r in answer.get("rows", [])] == [THIRD], (code, str(answer)[:160]))
codes = [ask(keys["federation"], "v1/federation/ping")[0] for _ in range(4)]
check("a key that asks too often is told to wait", codes[:3] == [200, 200, 200] and codes[3] == 429, codes)
check("… and only that key", ask(keys["whitelist"], "v1/whitelist/ping")[0] == 200)

HIDDEN, WAITING = "d4" * 20, "e5" * 20
_lib.settings(index_block_on=1, index_block_words="forbiddenword")
change("INSERT INTO index_hashes (info_hash, name, meta_status, total_size, files_count) VALUES (?, 'A forbiddenword title', 'done', 1, 1)", HIDDEN)
change("INSERT INTO index_files (info_hash, path, size) VALUES (?, 'secret file.txt', 1)", HIDDEN)
change("INSERT INTO whitelist (info_hash, name, source, review_status) VALUES (?, 'Partner title waiting', 'api', 'pending')", WAITING)
for one, what in ((HIDDEN, "forbiddenword"), (WAITING, "Partner")):
    seen = [everything.call("%s&hash=%s" % (page, one)) for page in ("index_info", "index_files", "comment_list")]
    check("a link to a torrent the site hides opens nothing: " + what, all(code == 404 and what not in str(answer) and "secret" not in str(answer) for code, answer in seen), str(seen)[:300])
change("INSERT INTO index_blocked (info_hash, name, word, allowed, created_at) VALUES (?, 'x', 'x', 1, NOW())", HIDDEN)
change("UPDATE whitelist SET review_status = 'approved' WHERE info_hash = ?", WAITING)
seen = [everything.call("%s&hash=%s" % (page, one))[0] for page in ("index_info", "comment_list") for one in (HIDDEN, WAITING)]
check("… until it is allowed, or approved", seen == [200] * 4, seen)

_lib.catalogue()
searches = member("ix_searches", "index.view", "index.browse", "index.search", "index.files", "index.magnet")
code, answer = searches.call("index_search&search=secret&search_files=1")
check("the search looks into the files and says so", code == 200 and answer["files"] == "ok" and [r["info_hash"] for r in answer["rows"]] == [HIDDEN], (code, answer))
code, answer = searches.call("index_search&search=mkv&search_files=1")
check("… and says when there was nothing to look for in them", code == 200 and answer["files"] == "skipped", (code, answer))
_lib.php("foreach (['idxsearch', 'idxfiles', 'idxfilter'] as $a) @unlink(rateLimitFile($a));")
_lib.settings(rate_limit_index_search=3)
codes = [searches.call("index_search&search=third")[0] for _ in range(3)]
code, answer = searches.call("index_search&search=third")
check("the hourly limit is counted, and the answer says how long to wait", codes == [200] * 3 and code == 429 and answer["error"] == "rate_limit" and 3500 < answer["retry_after"] <= 3600, (codes, code, answer))
check("… less as the time goes", _lib.php("$f = rateLimitFile('idxsearch'); $d = json_decode(file_get_contents($f), true); foreach ($d['h'] as &$h) $h[0] -= 3000; file_put_contents($f, json_encode($d));") == ""
      and 500 < searches.call("index_search&search=third")[1]["retry_after"] <= 600)
check("a list of files is counted by itself", searches.call("index_files&hash=" + THIRD)[0] == 200)
check("refining a search is not", searches.call("index_search&search=third&refine=1")[0] == 200)
check("… unless it looks into the files", searches.call("index_search&search=third&refine=1&search_files=1")[0] == 429)
_lib.finish()
