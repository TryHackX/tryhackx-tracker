"""Living torrents stay in the index, names are asked for again, the counts are fresh and big changes of the queue go in steps.  python tests/run.py index_life"""
import json
import os

import _lib
from _lib import Browser, change, check, finish, php, rows, settings, site, value

_lib.guard()
os.environ["TEST_FILES"] = _lib.FILES
TRACKER = _lib.start_script("_tracker.php")
settings(index_enabled=1, index_search_enabled=1, index_search_include_whitelist=0, users_enabled=1, whitelist_scrape_url=TRACKER + "/scrape", tracker_mode="whitelist", index_grace_days=7, index_protect_days=30,
         index_max_rows=100000, index_min_seeders=1, index_poll_minutes=30, index_meta_daily_budget=0, index_meta_auto_queue=0, index_meta_retry_daily=3, index_block_on=0, wl_meta_retry_days=14,
         search_allow_sl_refresh=1, rate_limit_sl_refresh=0, wl_probe_required=1, wl_probe_on_fail="delete", wl_probe_timeout_minutes=10)
BASE = site()
owner = Browser(BASE).sign_in()
MORE = "foreach (['netlimit', 'stats_timeline', 'schedule', 'wlmaint', 'wlprobe', 'richtext', 'content', 'lang', 'facts', 'tags', 'thumbs'] as $f) require_once 'includes/' . $f . '.php'; langInit([], 'en'); $GLOBALS['cfg'] = $cfg;"
run = lambda code, data=None: json.loads(php(MORE + "echo json_encode((function () use ($db, $cfg, $data) { " + code + " })());", data) or "null")
H = [os.urandom(20).hex() for _ in range(60)]


def tracker(silent=False, **swarms):
    with open(os.path.join(_lib.FILES, "tracker.json"), "w") as f:
        json.dump({"uptime": 90000, "silent": bool(silent), "swarms": swarms}, f)


def seen(one, **more):
    """A row of the index; the moments are given as SQL."""
    columns = {"last_seen": "NOW()", "first_seen": "NOW()", "grace_until": "NOW() + INTERVAL 3 DAY", "meta_status": "'none'", **more}
    change("REPLACE INTO index_hashes (info_hash, %s) VALUES ('%s', %s)" % (", ".join(columns), one, ", ".join(str(v) for v in columns.values())))


def row(one, table="index_hashes"):
    found = rows("SELECT * FROM %s WHERE info_hash = ?" % table, one)
    return found[0] if found else None


prune = lambda: run("return indexPrune($db, $cfg, null, true);")

past = "NOW() - INTERVAL 1 HOUR"
seen(H[0], first_seen="'2026-10-26 12:00:00'", seen_count=240, last_seeders=35, peak_seeders=90, grace_until=past)
seen(H[1], last_seen="NOW() - INTERVAL 2 DAY", grace_until=past)
seen(H[2], meta_status="'failed'", meta_error="'no peers within 60 s'", grace_until=past)
seen(H[3], meta_status="'pending'", meta_requested_at="'2026-12-01 00:00:00'", grace_until=past)
seen(H[4], meta_status="'done'", name="'Resolved'", total_size=5, protected_until="NOW() - INTERVAL 1 HOUR", grace_until=past)
soon = owner.call("admin/index_status")[1]
done = prune()
kept = row(H[0])
check("a torrent without a name that is still seen stays, with its first day, its count and its peak", kept and (kept["first_seen"], kept["seen_count"], kept["peak_seeders"]) == ("2026-10-26 12:00:00", 240, 90)
      and value("SELECT grace_until > NOW() + INTERVAL 6 DAY FROM index_hashes WHERE info_hash = ?", H[0]) == 1, kept)
check("… one nobody has seen for two days goes, and so does a resolved one past its protection", row(H[1]) is None and row(H[4]) is None and done["expired"] == 2 and done["alive"] == 3, done)
check("… a failed name gets another try, and one that waits keeps its place", (row(H[2])["meta_status"], row(H[2])["meta_error"]) == ("none", None) and (row(H[3])["meta_status"], row(H[3])["meta_requested_at"]) == ("pending", "2026-12-01 00:00:00"))
check("the card counts what will go by the same rule", soon["flow"]["expiring_24h"] == 1, soon["flow"])

change("DELETE FROM index_hashes")
seen(H[5], meta_status="'done'", name="'Zq frozen film'", total_size=5, last_seeders=700, peak_seeders=700, protected_until="NOW() + INTERVAL 5 DAY")
_lib.catalogue()
find = lambda: [(r["seeders"], r["leechers"]) for r in owner.call("index_search&search=Zq+frozen")[1]["rows"]]
check("the search shows what the last poll counted", find() == [(700, 0)], find())
tracker(**{H[5]: [3, 2]})
_, item = owner.call("admin/index_item&hash=" + H[5])
poll = lambda n: run("indexUpsertBatch($db, [['%s', %d, 1, 0]], 7, 30); indexCatalogSync($db, ['%s'], false); return 1;" % (H[5], n, H[5]))
first = find()
check("opening the details in the panel refreshes the one count everybody sees", item["item"]["last_seeders"] == 3 and first == [(3, 2)] and value("SELECT eff_seeders FROM index_catalog WHERE info_hash = ?", H[5]) == 3, first)
poll(812)
listed = owner.call("admin/fetch_index&search=Zq")[1]["rows"][0]
check("… and the next poll changes it again, everywhere", find() == [(812, 1)] and listed["last_seeders"] == 812 and row(H[5])["peak_seeders"] == 812 and value("SELECT eff_seeders FROM index_catalog WHERE info_hash = ?", H[5]) == 812)
tracker(**{H[5]: [7, 1]})
asked = owner.post("admin/index_scrape", {"hash": H[5]})
tracker(silent=1)
silent = owner.post("admin/index_scrape", {"hash": H[5]})
check("the button on a row asks the tracker about that torrent, and says so when it does not answer", asked[0] == 200 and asked[1]["scrape"]["seeders"] == 7 and find() == [(7, 1)] and silent[1]["success"] is False and silent[1]["error"]
      and find() == [(7, 1)] and owner.post("admin/index_scrape", {"hash": "x"})[0] == 400, (asked, silent))
tracker()
code, answer = owner.post("index_info&hash=" + H[5], {"op": "refresh", "hash": H[5]})
check("a torrent the tracker does not know any more has nobody: zeros, not \"no answer\"", code == 200 and answer["seeders"] == 0 and find() == [(0, 0)], answer)
check("refreshing in bulk knows no \"stale\" rows, a poll refreshes them all", owner.post("admin/index_scrape_bulk", {"scope": "stale"})[0] == 400)

seen(H[6], meta_status="'done'", name="'Old'", total_size=5, protected_until="NOW() + INTERVAL 5 DAY", grace_until="NOW() - INTERVAL 90 DAY")
seen(H[7], meta_status="'failed'", name="'Only the refresh failed'", total_size=5, meta_fetched_at="NOW() - INTERVAL 30 DAY", protected_until="NOW() - INTERVAL 3 DAY", meta_error="'timeout'")
seen(H[8], meta_status="'failed'", meta_fetched_at="NOW() - INTERVAL 30 DAY")
over = run("return [indexTidy($db, $cfg), indexTidy($db, $cfg), indexStateRead()['tidy_cursor']];")
old, named, nameless = row(H[6]), row(H[7]), row(H[8])
check("a resolved row lives by its protection alone", over == [True, True, "done"] and old["grace_until"] is None, (over, old))
check("… a name whose refresh failed long ago is a name again, protected; a nameless one stays failed", named["meta_status"] == "done" and value("SELECT protected_until > NOW() + INTERVAL 20 DAY FROM index_hashes WHERE info_hash = ?", H[7]) == 1
      and named["meta_error"] == "timeout" and nameless["meta_status"] == "failed", named)

seen(H[9], meta_status="'failed'", name="'Known'", total_size=5, meta_fetched_at="NOW()", meta_error="'no peers within 60 s'", protected_until="NOW() + INTERVAL 1 DAY", grace_until="NOW() + INTERVAL 1 DAY")
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, total_size, meta_status, meta_error, meta_fetched_at) VALUES (?, 'Listed', 'admin', '', '', 5, 'failed', 'timeout', NOW())", H[10])
prune()
run("indexUpsertBatch($db, [['%s', 50, 1, 0]], 7, 30); return whitelistMetaRetry($db, $cfg);" % H[9])
check("a torrent whose refresh failed is resolved still, and a poll protects it again", row(H[9])["meta_status"] == "done" and row(H[9])["meta_error"] == "no peers within 60 s"
      and value("SELECT protected_until > NOW() + INTERVAL 20 DAY FROM index_hashes WHERE info_hash = ?", H[9]) == 1, row(H[9]))
check("… on the whitelist as well", (row(H[10], "whitelist")["meta_status"], row(H[10], "whitelist")["meta_error"]) == ("done", "timeout"))

change("DELETE FROM index_hashes")
for n, (seeders, tried) in enumerate(((50, 8), (4, 8), (30, 8), (20, 8), (10, 8), (99, 2))):
    seen(H[20 + n], meta_status="'failed'", last_seeders=seeders, meta_fetched_at="NOW() - INTERVAL %d DAY" % tried)
asked = run("return [indexRetryFailed($db, $cfg), indexRetryFailed($db, $cfg)];")
again = {r["info_hash"] for r in rows("SELECT info_hash FROM index_hashes WHERE meta_status = 'pending' AND meta_priority = -1")}
check("once a day the most shared failed names wait again, as many as the setting says", asked == [3, 0] and again == {H[20], H[22], H[23]}, (asked, len(again)))
check("… their turns spread over a day", value("SELECT COUNT(*) FROM index_hashes WHERE meta_status = 'pending' AND meta_requested_at BETWEEN NOW() - INTERVAL 1 MINUTE AND NOW() + INTERVAL 1 DAY") == 3)
settings(index_meta_retry_daily=0)
check("… and with 0 none", run("indexStateUpdate(function (array &$s) { $s['meta_retry_day'] = ''; return true; }); return indexRetryFailed($db, $cfg);") == 0)
listed = lambda one, created, tried, **more: change("INSERT INTO whitelist (info_hash, source, ip, ip_bucket, meta_status, meta_error, created_at, meta_fetched_at%s) VALUES (?, 'admin', '', '', 'failed', 'timeout', NOW() - INTERVAL %s, NOW() - INTERVAL %s%s)"
                                                    % ("".join(", " + k for k in more), created, tried, "".join(", " + str(v) for v in more.values())), one)
listed(H[30], "11 MINUTE", "10 MINUTE")
listed(H[31], "4 MINUTE", "3 MINUTE")
listed(H[32], "4 DAY", "20 HOUR")
listed(H[33], "4 DAY", "25 HOUR")
listed(H[34], "15 DAY", "10 DAY")
listed(H[35], "2 DAY", "1 DAY", banned=1)
listed(H[36], "2 DAY", "1 DAY", review_status="'rejected'")
count = run("return whitelistMetaRetry($db, $cfg);")
back = {r["info_hash"]: r["meta_priority"] for r in rows("SELECT info_hash, meta_priority FROM whitelist WHERE meta_status = 'pending'")}
check("a registered torrent is asked for again after five minutes, later after a quarter of its age, for two weeks", back == {H[30]: -1, H[33]: -1} and count == 2, (count, back))
settings(wl_meta_retry_days=0)
change("UPDATE whitelist SET meta_status = 'failed' WHERE info_hash = ?", H[30])
check("… or never, when the setting says so", run("return whitelistMetaRetry($db, $cfg);") == 0)
probing = lambda one, minutes: change("INSERT INTO whitelist (info_hash, source, ip, ip_bucket, meta_status, meta_fetched_at, probe_status, probe_started_at) VALUES (?, 'web', '', '', 'failed', NOW(), 'probing', NOW() - INTERVAL %d MINUTE)" % minutes, one)
probing(H[40], 1)
probing(H[41], 11)
run("return wlProbeTick($db, $cfg);")
check("a submission whose name failed after a minute has the rest of its ten minutes", (row(H[40], "whitelist")["probe_status"], row(H[40], "whitelist")["meta_status"], row(H[40], "whitelist")["meta_priority"]) == ("probing", "pending", 10), row(H[40], "whitelist"))
check("… and is turned down when they are over", (row(H[41], "whitelist")["probe_status"], row(H[41], "whitelist")["probe_error"]) == ("failed", "meta_failed"))
for one in H[42:50]:
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, meta_status, probe_status, probe_started_at) VALUES (?, 'Named', 'web', '', '', 'done', 'probing', NOW() - INTERVAL 1 MINUTE)", one)
tracker(silent=1)
quiet = run("return wlProbeTick($db, $cfg);")
tracker(**{H[42]: [1, 0], H[43]: [0, 0]})
heard = run("return wlProbeTick($db, $cfg);")
check("a tracker that says nothing is asked five times in a minute, not once for each of them, and nobody is turned down for its silence", (quiet["checked"], quiet.get("deferred"), quiet["failed"]) == (9, 3, 0), quiet)
check("… and once it answers, the one with a peer is in", heard["passed"] == 1 and row(H[42], "whitelist")["probe_status"] == "passed" and row(H[43], "whitelist")["probe_status"] == "probing", heard)
change("DELETE FROM whitelist WHERE name = 'Named'")

change("DELETE FROM index_hashes")
change("INSERT INTO index_hashes (info_hash, first_seen, last_seen, grace_until, meta_status, name, total_size) SELECT SHA1(seq), IF(seq % 2 = 0, '2026-12-01 10:00:00', NOW()), NOW(), NOW() + INTERVAL 3 DAY,"
       " ELT(1 + seq % 3, 'none', 'failed', 'pending'), IF(seq % 9 = 2, 'Known', NULL), IF(seq % 9 = 2, 5, NULL) FROM seq_1_to_12000")
state = lambda: {r["meta_status"]: r["n"] for r in rows("SELECT meta_status, COUNT(*) AS n FROM index_hashes GROUP BY meta_status")}
steps = run("$out = []; $at = ''; do { $r = indexMetaStep($db, $cfg, 'missing_failed', $at, [], 0.0); $out[] = [$r['n'], $r['next'] === null]; $at = (string)$r['next']; } while ($at !== ''); return $out;")
check("a change of the whole queue goes in steps, and all of them together leave nothing out", len(steps) == 3 and sum(n for n, _ in steps) == 8000 and [end for _, end in steps] == [False, False, True] and state() == {"pending": 12000}, (steps, state()))


def button(scope, **more):
    total, after, answers = {"n": 0, "restored": 0}, "", []
    while after is not None:
        code, answer = owner.post("admin/index_fetch_meta", {"scope": scope, "page": "a", "after": after, **more})
        if code != 200:
            return code, answer
        answers.append(answer)
        total = {k: total[k] + answer[k] for k in total}
        after = answer["next"]
    return total, answers[-1]


total, last = button("cancel")
check("cancelling puts the named ones back to done and the others to none", total == {"n": 12000, "restored": 1334} and state() == {"done": 1334, "none": 10666} and last["pct"] == 100, (total, state()))
total, last = button("date", **{"from": "2026-12-01", "to": "2026-12-01"})
check("a range of days takes the ones first seen in it", total["n"] == value("SELECT COUNT(*) FROM index_hashes WHERE meta_status = 'pending' AND first_seen < '2026-12-02'") == value("SELECT COUNT(*) FROM index_hashes WHERE meta_status = 'pending'") > 5000, total)
total, _ = button("all")
check("\"all\" asks for resolved ones again and gives them time", total["n"] > 5000 and state() == {"pending": 12000} and value("SELECT COUNT(*) FROM index_hashes WHERE name IS NOT NULL AND grace_until < NOW() + INTERVAL 6 DAY") == 0, total)
owner.post("admin/index_fetch_meta", {"scope": "cancel", "page": "a", "after": "0" * 40})
run("indexStateUpdate(function (array &$s) { $s['meta_bulk'] = ['page' => 'a', 'scope' => 'cancel', 'at' => time()]; return true; }); return 1;")
code, answer = owner.post("admin/index_fetch_meta", {"scope": "all", "page": "b"})
check("two pages do not change the queue at the same time", code == 409 and owner.post("admin/index_fetch_meta", {"scope": "restore", "page": "a"})[0] == 200, answer)
check("a scope or a key that is none is refused", [owner.post("admin/index_fetch_meta", b)[0] for b in ({"scope": "nonsense"}, {"scope": "all", "after": "x' OR 1"}, {"scope": "date"})] == [400] * 3)

story = run("""$t = 1800000000; $s = ['last_poll_at' => 0]; $file = sys_get_temp_dir() . '/life_scrape'; file_put_contents($file, 'd5:filesd20:' . hex2bin('%s') . 'd8:completei9e10:downloadedi0e10:incompletei1eeee');
    indexStateUpdate(function (array &$s) use ($t) { $s['last_poll_at'] = $t - 1800; $s['fail_count'] = 0; $s['last_error'] = null; $s['poll_skip'] = 0; return true; });
    $tries = []; $said = [];
    for ($m = 0; $m <= 60; $m++) { $now = $t + $m * 60; if (!indexPollDue(indexStateRead(), $cfg, $now)) continue; $tries[] = $m;
        indexPoll($db, $cfg, fn() => count($tries) === 2 ? ['error' => 'HTTP 402', 'too_soon' => true] : ['error' => 'refused ' . count($tries)], $now); $said[] = indexStateRead()['last_error']; }
    $rows = $db->query("SELECT entries, error FROM index_polls WHERE ts >= $t ORDER BY ts")->fetchAll(PDO::FETCH_ASSOC);
    $due = indexPollDue(indexStateRead(), $cfg, $t + 5 * 3600);
    $ok = indexPoll($db, $cfg, fn() => ['file' => $file, 'gzip' => false], $t + 5 * 3600);
    return ['tries' => $tries, 'said' => $said, 'rows' => $rows, 'due' => $due, 'ok' => $ok['ok'], 'after' => indexStateRead()['fail_count'], 'error' => indexStateRead()['last_error']];""" % H[50])
check("a failed download is tried again after 5, 10 and 20 minutes, then at the usual pace", story["tries"] == [0, 5, 15, 35], story["tries"])
check("… every one of them is in the history", [(r["entries"], r["error"]) for r in story["rows"]] == [(0, "refused 1"), (0, "HTTP 402"), (0, "refused 3"), (0, "refused 4")], story["rows"])
check("… \"too soon\" right after a failure does not hide what failed", story["said"][:2] == ["refused 1", "refused 1"], story["said"])
check("… and one that works starts the count again", story["due"] and story["ok"] and story["after"] == 0 and story["error"] is None, story)
passes = run("""$p = fn($ts, $e, $skip, $cut, $err = null) => indexPollPoint(['ts' => $ts, 'entries' => $e, 'skip_from' => $skip, 'kept' => 1, 'bytes' => $err ? 0 : 9, 'ms' => 10, 'truncated' => $cut, 'partial' => null, 'rows_total' => 100, 'index_rows' => 1, 'error' => $err]);
    return array_map(fn($x) => [$x['status'], $x['polls'], $x['failed'], $x['walked']], indexPollPasses([$p(1, 60, 0, 1), $p(2, 0, 60, 0, 'refused'), $p(3, 100, 60, 0), $p(4, 0, 0, 0, 'refused'), $p(5, 100, 0, 0)])['passes']);""")
check("a poll that got nothing is a gap in its pass, not the end of it", passes == [["complete", 3, 1, 100], ["error", 1, 1, 0], ["complete", 1, 0, 100]], passes)

change("DELETE FROM index_hashes")
seen(H[51], meta_status="'done'", name="'Zq hybrid'", total_size=30, files_count=4, protected_until="NOW() + INTERVAL 5 DAY")
for path, size in (("Zq hybrid/film.mkv", 10), ("Zq hybrid/.pad/7", 7), ("Zq hybrid/sub.srt", 3), ("Zq hybrid/_____padding_file_0_x____", 10)):
    change("INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, ?)", H[51], path, size)
listing = owner.call("index_files&hash=" + H[51])[1]
panel = owner.call("admin/index_item&hash=" + H[51])[1]
check("nobody is shown the padding between the files, and it is not counted", [f["path"] for f in listing["files"]] == ["Zq hybrid/film.mkv", "Zq hybrid/sub.srt"] and listing["files_count"] == 2 and not listing.get("short"), listing)
check("… in the panel as well", len(panel["files"]) == 2 and panel["item"]["files_count"] == 2 and panel["files_short"] is False, panel["item"]["files_count"])
finish()
