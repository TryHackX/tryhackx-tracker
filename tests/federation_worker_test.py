"""The importer against pretend peers, good and bad ones, and against this site's own export.  python tests/run.py federation_worker"""
import io
import json
import os
import shutil
import subprocess
import sys
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import _lib
from _lib import change, check, finish, php, rows, settings, skip, value

_lib.guard()
try:
    import pymysql   # noqa: F401
except ImportError:
    skip("the importer", "python3-pymysql is not here")
    finish()
    sys.exit()
sys.path.insert(0, os.path.join(_lib.ROOT, "worker"))
import federation as F   # noqa: E402

row = lambda **more: F.valid_row({"h": "a" * 40, "n": "x", **more})
paths = {"dir/sub/file.bin": "dir/sub/file.bin", "C:/evil/f": "evil/f", "/abs/f": "abs/f", "a\\b\\c": "a/b/c", "a\x00b/c\x1fd": "ab/cd", "a/\udfffb": "a/b",
         "Holiday\u202egpj.exe": "Holidaygpj.exe", "a/../b": None, "..": None, "": None, "///": None, 123: None}
check("a path stays inside the torrent and holds nothing hidden", all(F.sanitize_path(k) == v for k, v in paths.items()), {k: F.sanitize_path(k) for k in paths})
check("a name loses control characters, half of a character and the marks that turn letters round, and keeps the ones letters need",
      row(n=" a\x07b\t\tc\ud800 ")["name"] == "a b c" and row(n="a\u202e\u2066b\u200cc \u05e9\u05dc\u05d5\u05dd")["name"] == "ab\u200cc \u05e9\u05dc\u05d5\u05dd")
good = row(n="Name", s=10, fc=2, pl=16384, seen={"f": "2026-01-01 00:00:00", "l": 1767312000, "c": 5}, mf=1700000000, files=[["x/y", 5], ["bad/../z", 1], ["ok", "notint"]])
check("a good row comes through, its date in words or as a number, and of the files the sane ones",
      (good["name"], good["first"], good["last"], good["files"], good["mf"]) == ("Name", 1767225600, 1767312000, [("x/y", 5)], 1700000000), good)
padded = row(s=30, fc=3, files=[["x/a.mkv", 10], ["x/.pad/7", 7], ["x/_____padding_file_1_", 13]])
check("the padding between the files is left out, of the list, the number and the size", (padded["files"], padded["fc"], padded["size"]) == ([("x/a.mkv", 10)], 1, 10), padded)
check("a list the peer had to cut is no list", row(fc=9000, ft=1, files=[["x/y", 5]])["files"] == [])
check("no row without a hash", row(h="xyz") is None and F.valid_row("nope") is None)
check("no row without a name: it would silence this tracker's own question", not any(row(n=n) for n in (None, "", " \x00\n", "\u202e\u200b", ["x"], 5)) and F.valid_row({"h": "a" * 40}) is None)
check("numbers and dates that cannot be are left out, and the row stays", row(s="big", sl="x", seen=[1], files="no")["size"] is None
      and F.valid_row(json.loads('{"h":"%s","n":"x","s":Infinity,"fc":NaN,"mf":-Infinity}' % ("b" * 40)))["size"] is None
      and all((r["first"], r["last"]) == (None, None) for r in (row(seen={"f": f, "l": l}) for f, l in
              (("DROP TABLE", "2026-13-99 99:99:99"), ("9999-12-31 23:59:59", "1999-01-01 00:00:00"), (2**60, int(time.time()) + 86400), (0, None)))))
check("a row that does not say how far the peer has got says 0", row()["mf"] == 0 and row(mf="tomorrow")["mf"] == 0)
check("the key goes over https, or stays on this machine", all(F.safe_url(u) for u in ("https://t.example.org", "HTTPS://t.example.org/x", "http://127.0.0.1:81"))
      and not any(F.safe_url(u) for u in ("http://t.example.org", "http://127.0.0.1.example.org", "ftp://t.example.org", "")))
check("how far the last pull got can be read back", F.parse_cursor("123:" + "a" * 40) == (123, "a" * 40) and F.parse_cursor("") == (0, "") and F.parse_cursor("junk") == (0, ""))

HEAD, END = '{"ok":true,"node":"p","format":"ndjson"}', '{"end":true,"rows":2,"has_more":false,"next":null}'
LINE = '{"h":"%s","n":"one","mf":100}'


def page(*lines, deadline=None):
    """The kinds of what comes out, or the reason there is nothing."""
    try:
        return [kind for kind, _ in F.parse_ndjson(io.BytesIO("".join(l + "\n" for l in lines).encode()), deadline)]
    except (RuntimeError, F.TimeUp) as e:
        return str(e) or type(e).__name__


one_line, big = LINE % ("a" * 40), LINE % ("c" * 40 + "x" * (3 * F.MAX_LINE_BYTES))
check("the head, the rows and the end come in order", page(HEAD, one_line, LINE % ("b" * 40), END) == ["head", "row", "row", "end"])
check("an empty line, or one that is no row, is passed over", page(HEAD, "", one_line, "[1,2,3]", "", END) == ["head", "row", "end"])
check("a page without its end is broken off, not finished", "truncated" in page(HEAD, one_line))
check("a peer that refuses is heard", "export_disabled" in page('{"ok":false,"error":"export_disabled"}'))
check("a line that is not JSON, and no line at all, are errors", "not JSON" in page(HEAD, "this is not json", END) and "empty" in page())
check("an enormous line is passed over and the page goes on", page(HEAD, one_line, big, one_line, END) == ["head", "row", "long", "row", "end"]
      and page(HEAD, "x" * (F.MAX_LINE_BYTES + 1), one_line, END) == ["head", "long", "row", "end"])
check("a page that drips in ends with the time", page(HEAD, one_line, END, deadline=time.monotonic() - 1) == "TimeUp")
check("no limit on the memory when none is asked for", F.cap_memory(0) is None)
with tempfile.TemporaryDirectory() as folder:
    shutil.copy(F.__file__, folder)
    said = subprocess.run([sys.executable, os.path.join(folder, "federation.py"), "none.conf"], capture_output=True, text=True, cwd=folder)
    check("a program copied without its parts says what is missing", said.returncode == 1 and "every .py file of worker/ has to lie in the same folder" in said.stderr, said.stderr[-300:])

ZONE = "+05:00"
settings(fed_enabled=1, fed_import_new=0, fed_import_mode="fill", index_keep_files=1, index_grace_days=3, index_max_rows=50000, fed_new_keep_days=180, fed_review_max=50000, db_time_zone=ZONE)
db = F.Db(_lib.connection())
NOW = int(time.time())
hs = lambda i: ("%040x" % (i * 0x9E3779B1 + 7))[-40:]
one = lambda i: (rows("SELECT * FROM index_hashes WHERE info_hash = ?", hs(i)) or [{}])[0]
files_of = lambda i: value("SELECT COUNT(*) FROM index_files WHERE info_hash = ?", hs(i))


def sent(i, **more):
    """A line of an export."""
    return dict({"h": hs(i), "n": "package %d" % i, "s": 1000 + i, "fc": 2, "pl": 16384, "sl": [3, 1], "seen": {"f": NOW - 86400, "l": NOW - 60, "c": 5}, "mf": NOW - 5000 + i, "mo": NOW - 7 * 86400,
                 "files": [["dir/a%d.bin" % i, 600], ["dir/b%d.bin" % i, 400 + i]]}, **more)


def clean():
    for table in ("fed_review", "fed_peers", "index_files", "index_hashes", "index_catalog", "whitelist", "banned_hashes"):
        change("DELETE FROM " + table)


def seen(*many):
    """These hashes are in the index, without a name: the ordinary case."""
    for i in many:
        change("INSERT INTO index_hashes (info_hash, first_seen, last_seen, seen_count, meta_status, grace_until) VALUES (?, NOW(), NOW(), 4, 'none', NOW() + INTERVAL 3 DAY)", hs(i))


class Peer(BaseHTTPRequestHandler):
    """What a peer does is one function per port."""
    def do_POST(self):
        asked = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        self.server.asked.append((asked, self.headers.get("Authorization")))
        self.server.answer(self, asked)

    do_GET = do_POST

    def begin(self, code=200, **headers):
        self.send_response(code)
        for name, words in ({"Content-Type": "application/x-ndjson"} | headers).items():
            self.send_header(name.replace("_", "-"), words)
        self.end_headers()

    def line(self, what):
        self.wfile.write((what if isinstance(what, str) else json.dumps(what)).encode() + b"\n")
        self.wfile.flush()

    def page(self, lines, **trailer):
        self.begin()
        self.line({"ok": True})
        for one_line in lines:
            self.line(one_line)
        self.line(dict({"end": True, "has_more": False, "next": None}, **trailer))

    def log_message(self, *a):
        pass


def serve(answer):
    server = ThreadingHTTPServer(("127.0.0.1", 0), Peer)
    server.daemon_threads, server.answer, server.asked = True, answer, []
    server.handle_error = lambda *a: None
    threading.Thread(target=server.serve_forever, daemon=True).start()
    server.url = "http://127.0.0.1:%d" % server.server_address[1]
    return server


def peer(name, server, **more):
    more = {"base_url": server if isinstance(server, str) else server.url, "bearer": "ab" * 8 + "." + "cd" * 32, "pull_enabled": 1, "pull_files": 1} | more
    return change("INSERT INTO fed_peers (name, %s) VALUES (?, %s)" % (", ".join(more), ", ".join("?" * len(more))), name, *more.values())


def pull(seconds=20, **cfg):
    if cfg:
        settings(**cfg)
    return F.run_once(db, max_seconds=seconds)


def status(name):
    return json.loads(value("SELECT last_status FROM fed_peers WHERE name = ?", name))


clean()
seen(1, 2)
good = serve(lambda it, asked: it.page([sent(1), sent(2), sent(3)]))
alpha = peer("alpha", good)
pull()
r, tag = one(1), "fed:#%d" % alpha
check("a hash without a name gets the peer's, with its files", r["meta_status"] == "done" and r["name"] == "package 1" and files_of(1) == 2, r)
check("the row says whose it is, when it was first resolved anywhere and that it came now", r["meta_source"] == tag and abs(value("SELECT TIMESTAMPDIFF(SECOND, meta_origin_at, meta_fetched_at) FROM index_hashes WHERE info_hash = ?", hs(1)) - 7 * 86400) < 30, r)
apart = value("SELECT TIMESTAMPDIFF(SECOND, meta_fetched_at, CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', ?)) FROM index_hashes WHERE info_hash = ?", ZONE, hs(1))
check("its times are on the panel's clock", 0 <= apart < 30 and 0 <= value("SELECT TIMESTAMPDIFF(SECOND, last_pull_at, CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', ?)) FROM fed_peers", ZONE) < 30, apart)
check("a hash nobody has seen here stays out, and is counted", one(3) == {} and status("alpha")["s"] == "ok" and (status("alpha")["filled"], status("alpha")["skipped"]) == (2, 1), status("alpha"))
beta = peer("beta", serve(lambda it, asked: it.page([sent(1, n="another name", mo=NOW - 60)])))
pull()
check("a name this tracker has already is not replaced", one(1)["name"] == "package 1" and one(1)["meta_source"] == tag)
change("UPDATE index_hashes SET meta_status = 'none', name = NULL WHERE info_hash = ?", hs(1))
change("UPDATE fed_peers SET last_pull_cursor = '', pull_enabled = (name = 'alpha')")
pull()
check("the same description on its way back round is recognised by its origin", one(1)["name"] is None, one(1))
change("UPDATE fed_peers SET last_pull_cursor = '', pull_enabled = (name = 'beta')")
pull()
check("… and a newer one gets through", one(1)["name"] == "another name" and one(1)["meta_source"] == "fed:#%d" % beta, one(1))

change("UPDATE fed_peers SET pull_enabled = (name = 'alpha'), last_pull_cursor = ''")
pull(fed_import_new=1)
r = one(3)
stays = value("SELECT TIMESTAMPDIFF(DAY, NOW(), protected_until) FROM index_hashes WHERE info_hash = ?", hs(3))
check("a new hash comes in without the other tracker's numbers, and is kept for half a year", r.get("name") == "package 3" and (r["seen_count"], r["last_seeders"], r["grace_until"]) == (1, 0, None) and stays in (179, 180), (r, stays))
change("UPDATE index_hashes SET protected_until = protected_until - INTERVAL 11 DAY, last_seen = last_seen - INTERVAL 11 DAY")
prune = lambda: php("indexPrune($db, $cfg, time(), true);")
prune()
check("… also after the ten days a torrent of this tracker's own would have", one(3).get("name") == "package 3")
change("UPDATE fed_peers SET last_pull_cursor = ''")
pull()
again = value("SELECT TIMESTAMPDIFF(DAY, NOW(), protected_until) FROM index_hashes WHERE info_hash = ?", hs(3))
change("UPDATE index_hashes SET protected_until = protected_until - INTERVAL 181 DAY WHERE info_hash = ?", hs(3))
prune()
check("a peer that still has it begins the days anew, and when they are over it goes with its files", again in (179, 180) and one(3) == {} and files_of(3) == 0, again)
room = lambda cap, many: (settings(index_max_rows=cap), change("UPDATE fed_peers SET last_pull_cursor = ''"), pull())
settings(fed_import_new=1)
change("DELETE FROM index_hashes")
seen(*range(100, 988))
room(1000, 3)
check("peers fill the index to nine tenths of its limit and no further, and the status says so", value("SELECT COUNT(*) FROM index_hashes") == 891 and status("alpha")["inserted"] == 3, status("alpha"))
change("DELETE FROM index_hashes WHERE name IS NOT NULL")
seen(*range(2000, 2011))
room(1000, 3)
check("… by the row", (status("alpha")["inserted"], status("alpha")["full"]) == (1, 2), status("alpha"))
settings(index_max_rows=6000000)
check("a limit of six millions is six millions, as in the panel", F.Run(db, F.load_settings(db), 1).room() == 5400000 - value("SELECT COUNT(*) FROM index_hashes")
      and int(php("echo indexMaxRows(['index_max_rows' => '99999999999']);")) == F.INDEX_ROWS_MAX)
settings(index_max_rows=50000)

clean()
seen(1, 2)
outside = serve(lambda it, asked: it.page([]))
moved = serve(lambda it, asked: (it.begin(302, Location=outside.url + "/stats?mode=everything")))
peer("moved", moved)
peer("plain", "http://tracker.example.org")
pull()
check("the key does not follow a redirect", outside.asked == [] and len(moved.asked) == 1 and status("moved")["s"] == "redirect", (outside.asked, status("moved")))
check("… and does not go out over plain http", status("plain")["s"] == "error" and "https" in status("plain")["why"], status("plain"))
clean()
seen(1, 2, 4, 5)
odd = [sent(1), json.dumps(sent(9)) + " " * 1500000, {"h": hs(8), "n": None, "s": 5}, sent(4, n="half a \ud83d character", seen={"f": "9999-12-31 23:59:59", "l": 2**60}, sl=[99999999, 1]),
       '{"h":"%s","n":"endless","s":Infinity,"fc":NaN,"files":[["a",Infinity],["b",1]],"mf":%d}' % (hs(5), NOW - 90), sent(2)]
peer("odd", serve(lambda it, asked: it.page(odd)))
pull()
names = {i: one(i)["name"] for i in (1, 2, 4, 5)}
check("a line of a megabyte and a half, a row without a name and nonsense in the numbers do not stop the rest", names == {1: "package 1", 2: "package 2", 4: "half a character", 5: "endless"} and status("odd")["skipped"] == 2, (names, status("odd")))
seen(8)
peer("nameless", serve(lambda it, asked: it.page([{"h": hs(8), "n": "\u202e\u200b "}])))
pull()
check("a peer that sends no name does not silence this tracker's own question", one(8)["meta_status"] == "none")
clean()
settings(fed_import_new=1)
peer("future", serve(lambda it, asked: it.page([sent(4, seen={"f": "9999-12-31 23:59:59", "l": 2**60}, sl=[99999999, 1])])))
pull()
check("a new torrent is never from the future", value("SELECT ABS(TIMESTAMPDIFF(SECOND, last_seen, CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', ?))) < 30 AND first_seen <= last_seen AND last_seeders = 0 FROM index_hashes", ZONE) == 1, one(4))

clean()


def drip(it, asked):
    it.begin()
    it.line({"ok": True})
    it.line(sent(1))
    for _ in range(100):
        it.wfile.write(b"\n")
        it.wfile.flush()
        time.sleep(0.2)


seen(*range(1, 200))
slow = peer("drip", serve(drip), last_pull_at="2026-01-01 00:00:00")
endless = serve(lambda it, asked: (time.sleep(0.3), it.page([sent(100 + n) for n in range(5)], has_more=True, next={"since": NOW - len(it.server.asked), "after": hs(len(it.server.asked))})))
peer("endless", endless, last_pull_at="2026-01-02 00:00:00")
peer("small", serve(lambda it, asked: it.page([sent(50), sent(51)])), last_pull_at="2026-01-03 00:00:00")
t0 = time.time()
pull(seconds=6)
took = time.time() - t0
check("a peer that drips and one without an end leave the others their time", took < 12 and one(51)["name"] == "package 51" and status("small")["s"] == "ok", (took, status("small")))
check("… what they had sent is kept, and their status says that there is more", one(1)["name"] == "package 1" and one(100)["name"] == "package 100" and status("drip")["s"] == status("endless")["s"] == "more", (status("drip"), status("endless")))
change("UPDATE fed_peers SET last_pull_at = NOW() - INTERVAL id MINUTE")
change("UPDATE fed_peers SET last_pull_at = NULL WHERE name = 'small'")
order = [r["name"] for r in rows("SELECT name FROM fed_peers ORDER BY last_pull_at, id")]
check("the one asked longest ago goes first, and one never asked before everybody", order == ["small", "endless", "drip"], order)
broken = serve(lambda it, asked: (it.begin(), it.line({"ok": True}), it.line(sent(60)), it.line(sent(61))))
clean()
seen(60, 61)
peer("cut", broken)
pull()
check("a page that breaks off does not move the cursor past what never came", status("cut")["s"] == "error" and value("SELECT last_pull_cursor FROM fed_peers") == "0:" and one(60)["name"] is None, status("cut"))
busy = serve(lambda it, asked: it.begin(429, Retry_After="30"))
change("UPDATE fed_peers SET base_url = ?", busy.url)
pull()
check("a peer that asks to slow down is not a broken one", status("cut")["s"] == "slow", status("cut"))

clean()
seen(2, 3)
settings(fed_import_mode="review", fed_import_new=0)
big = sent(3, files=[["f/%d.bin" % i, i] for i in range(F.FED_REVIEW_FILES_MAX + 50)])
offered = [sent(2), big]
gamma = peer("gamma", serve(lambda it, asked: it.page([r for r in offered if (r["mf"], r["h"]) > (asked["since"], asked["after"])])))
pull()
waiting = {r["info_hash"]: r for r in rows("SELECT * FROM fed_review")}
check("in review mode the index is untouched and the packages wait, complete", one(2)["meta_status"] == "none" and files_of(2) == 0 and len(waiting) == 2 and waiting[hs(2)]["name"] == "package 2"
      and waiting[hs(2)]["peer_id"] == gamma and json.loads(waiting[hs(2)]["files_json"]) == [["dir/a2.bin", 600], ["dir/b2.bin", 402]], waiting.get(hs(2)))
check("a very long list of files is cut, and says so", waiting[hs(3)]["files_truncated"] == 1 and len(json.loads(waiting[hs(3)]["files_json"])) == F.FED_REVIEW_FILES_MAX)
change("UPDATE fed_review SET state = 'rejected' WHERE info_hash = ?", hs(2))
change("UPDATE fed_peers SET last_pull_cursor = ''")
pull()
check("the same offer again changes nothing, and what was rejected stays so", [r["state"] for r in rows("SELECT state FROM fed_review ORDER BY info_hash = ? DESC", hs(2))] == ["rejected", "pending"] and "queued" not in status("gamma"), status("gamma"))
seen(*range(1000, 1300))
offered[:] = [sent(i, files=[]) for i in range(1000, 1300)]
change("DELETE FROM fed_review")
change("UPDATE fed_peers SET last_pull_cursor = ''")
pull(fed_review_max=100, fed_import_batch_rows=50)
stop = value("SELECT last_pull_cursor FROM fed_peers")
check("a full queue stops the pull, and the cursor with it", value("SELECT COUNT(*) FROM fed_review") == 100 and stop.endswith(hs(1099)) and status("gamma")["s"] == "review_full", (stop, status("gamma")))
change("DELETE FROM fed_review LIMIT 60")
pull()
check("… after some decisions it goes on from there", value("SELECT COUNT(*) FROM fed_review") == 140 and value("SELECT last_pull_cursor FROM fed_peers").endswith(hs(1199))
      and value("SELECT COUNT(*) FROM fed_review WHERE info_hash = ?", hs(1100)) == 1, status("gamma"))
settings(fed_import_mode="fill", fed_review_max=50000, fed_import_batch_rows=500)

clean()
seen(5, 6, 7)
one_, two_ = (peer("Tracker znajomego nr %d" % n, serve(lambda it, asked, n=n: it.page([sent(i) for i in ((5, 6) if n == 1 else (7,))]))) for n in (1, 2))
pull()
check("a dry run counts and changes nothing", F.purge_peer(db, "Tracker znajomego nr 1", dry_run=True) == 2 and value("SELECT COUNT(*) FROM index_hashes WHERE meta_status = 'done'") == 3)
done = F.purge_peer(db, "Tracker znajomego nr 1", batch=1, step=1)
r = one(5)
check("undone, the peer's names and files are gone and the hash keeps its history here", done == 2 and (r["meta_status"], r["name"], r["meta_source"], r["seen_count"], r["protected_until"]) == ("none", None, None, 4, None) and files_of(5) == 0, (done, r))
check("… and it lives on as one that waits for its name", value("SELECT COUNT(*) FROM index_hashes WHERE info_hash = ? AND grace_until > NOW() + INTERVAL 2 DAY", hs(5)) == 1)
check("a peer whose name begins the same loses nothing", one(7)["name"] == "package 7" and files_of(7) == 2)
check("the next pull would begin from the start", value("SELECT last_pull_cursor FROM fed_peers WHERE id = ?", one_) == "" and value("SELECT last_pull_cursor FROM fed_peers WHERE id = ?", two_) != "")
change("DELETE FROM fed_peers WHERE id = ?", two_)
check("a deleted peer is undone by its number, an unknown one is nobody", F.purge_peer(db, "#%d" % two_) == 1 and F.purge_peer(db, "nobody") == 0)

clean()
seen(1, 2, 3)
change("UPDATE index_hashes SET name = CONCAT('mine ', seen_count), meta_status = 'done', files_count = 9000, total_size = 5, meta_fetched_at = NOW() - INTERVAL 1 HOUR")
change("INSERT INTO index_files (info_hash, path, size) SELECT ?, CONCAT('a/', seq, REPEAT('x', 200)), 1 FROM seq_1_to_9000", hs(1))
change("INSERT INTO index_files (info_hash, path, size) VALUES (?, 'b', 2)", hs(2))
settings(api_enabled=1, fed_export_enabled=1, api_rate_limit_per_min=0, fed_export_max_files=0, fed_export_max_bytes=0)
key = php("$c = apiClientCreate($db, 'test', 'federation'); echo $c['key_id'], '.', $c['secret'];")
got = [o for k, o in F.stream_page({"base_url": _lib.site(), "bearer": key}, 0, "", 100, True) if k == "row"]
long = next(o for o in got if o["h"] == hs(1))
check("a list that would not fit in a line is cut and marked, and the page comes whole", len(got) == 3 and long.get("ft") == 1 and 1000 < len(long["files"]) < 9000 and len(json.dumps(long)) < 950000, (len(got), len(long["files"])))
check("… of it the importer takes the name without the files, and of the others everything", F.valid_row(long)["files"] == [] and F.valid_row(long)["fc"] == 9000
      and F.valid_row(next(o for o in got if o["h"] == hs(2)))["files"] == [("b", 2)] and "ft" not in next(o for o in got if o["h"] == hs(2)))
check("the dates go as numbers", all(abs(o["seen"]["l"] - time.time()) < 6 * 3600 for o in got) and F.valid_row(got[0])["last"] == got[0]["seen"]["l"], got[0]["seen"])
finish()
