"""A torrent is registered, checked, decided about, and found dead or not.  python tests/run.py registration"""
import json
import os
import tempfile
import urllib.parse
import urllib.request

import _lib
from _lib import Browser, account, change, check, finish, php, rows, settings, site, value

_lib.guard()
os.environ["TEST_FILES"] = _lib.FILES
LIST = os.path.join(_lib.FILES, "whitelist").replace("\\", "/")
TRACKER = _lib.start_script("_tracker.php")
settings(users_enabled=1, rate_limit_user_login=1000, rate_limit_whitelist=0, tracker_mode="whitelist", whitelist_public_enabled=1, whitelist_submit_mode="users", whitelist_path=LIST,
         whitelist_ip_daily_max=0, whitelist_daily_cap=0, whitelist_scrape_url=TRACKER + "/scrape", tracker_stats_url=TRACKER + "/stats", opentracker_service_name="", wl_allow_description=1,
         wl_content_review=0, antispam_enabled=0, wl_probe_required=0, wl_probe_on_fail="delete", wl_probe_timeout_minutes=10, wl_probe_max_batch=3, meta_worker_concurrency=3, default_language="pl",
         shout_enabled=1, shout_system_lines=1, api_enabled=1, wl_req_enabled=1)
BASE = site()
ann = account("rg_ann", ["whitelist.add", "content.submit", "whitelist.view", "whitelist.request", "index.view", "index.browse"])
as_ann, owner = Browser(BASE).member("rg_ann"), Browser(BASE).sign_in()
H = ["%040x" % (0xa0000 + n) for n in range(80)]
MORE = "foreach (['netlimit', 'stats_timeline', 'schedule', 'wlmaint', 'wlprobe', 'content', 'lang', 'wlrequests', 'shout'] as $f) require_once 'includes/' . $f . '.php'; langInit([], 'pl');"


def tracker(uptime=90000, silent=False, deaf=False, **swarms):
    with open(os.path.join(_lib.FILES, "tracker.json"), "w") as f:
        json.dump({"uptime": uptime, "silent": silent, "deaf": deaf, "swarms": swarms}, f)
    copy = os.path.join(_lib.ROOT, "config", "stats_cache.json")
    if os.path.isfile(copy):
        os.unlink(copy)


def run(code, data=None):
    return json.loads(php(MORE + "echo json_encode(" + code + ");", data) or "null")


def send(*hashes, **more):
    return as_ann.post("whitelist_submit", {"input": "\n".join(hashes), **more})


def row(one):
    found = rows("SELECT * FROM whitelist WHERE info_hash = ?", one)
    return found[0] if found else {}


def served():
    if not os.path.isfile(LIST):
        return []
    with open(LIST) as f:
        return f.read().split()


def state():
    with open(os.path.join(_lib.ROOT, "config", "whitelist_state.json")) as f:
        return json.load(f)


tracker()
settings(whitelist_ip_daily_max=5)
code, answer = send(*H[:4])
check("four torrents go in under a limit of five a day", code == 200 and answer["summary"]["added"] == 4, (code, answer))
check("… and nobody promises when they start: this tracker is reloaded by hand", answer["active_in_seconds"] is None, answer["active_in_seconds"])
code, answer = send(*H[:5])
check("the same four and one new one: only the new one counts", code == 200 and (answer["summary"]["added"], answer["summary"]["exists"]) == (1, 4), (code, answer))
code, answer = send(*H[:5])
check("nothing new passes however full the day is", code == 200 and answer["summary"]["exists"] == 5, (code, answer))
code, answer = send(H[5])
check("the sixth new one is over the limit", code == 429 and answer["error"] == "daily_cap", (code, answer))
settings(whitelist_ip_daily_max=0)

settings(whitelist_require_tracker=1, whitelist_tracker_hosts="other.example.org:6969", announce_url="udp://tracker.example.org:6969/announce")
magnet = lambda one, *trackers: "magnet:?xt=urn:btih:%s" % one + "".join("&tr=" + urllib.parse.quote(t, safe="") for t in trackers)
code, answer = send(H[60], magnet(H[61]), magnet(H[62], "udp://elsewhere.example:80/announce"), magnet(H[63], "udp://elsewhere.example:80/announce", "udp://TRACKER.example.org:6969/announce"),
                    magnet(H[64], "http://other.example.org/announce"))
check("a torrent has to name this tracker, by its address or by one from the list", code == 200 and [bool(row(one)) for one in H[60:65]] == [False, False, False, True, True], (code, answer))
code, answer = send(H[60])
check("… and a hash alone is refused with the reason", code == 400 and answer["error"] == "no_valid" and answer["results"][0]["error"], (code, answer))
settings(whitelist_require_tracker=0)

fake = os.path.join(_lib.FILES, "bin")
os.makedirs(fake, exist_ok=True)
with open(os.path.join(fake, "systemctl.bat" if os.name == "nt" else "systemctl"), "w", newline="\n") as f:
    f.write("@exit /b 0\n" if os.name == "nt" else "#!/bin/sh\nexit 0\n")
os.chmod(f.name, 0o755)
path, os.environ["PATH"] = os.environ["PATH"], fake + os.pathsep + os.environ["PATH"]
add = ("(function () use ($db, $cfg, $data) { whitelistStateUpdate(function (&$s) use ($data) { $s['last_reload_at'] = $data['last']; $s['fail_count'] = 0; $s['reloads'] = []; });"
       " return whitelistAddHashes($db, ['opentracker_service_name' => 'tracker-of-the-test', 'opentracker_restart_use_sudo' => '0', 'whitelist_reload_min_interval' => '45'] + $data['more'] + $cfg,"
       " [['hash' => $data['hash'], 'input' => $data['hash']]], ['source' => 'admin', 'quiet' => true])['active_in_seconds']; })()")
now = int(php("echo time();"))
check("the tracker has just read the list: they work now", run(add, {"hash": H[6], "last": 0, "more": {}}) == 0)
wait = run(add, {"hash": H[7], "last": now, "more": {}})
check("the next reading of the list is due in a while: it says in how long", isinstance(wait, int) and 0 < wait <= 45, wait)
check("the site does not reload the tracker by itself: it does not say when", run(add, {"hash": H[8], "last": 0, "more": {"opentracker_auto_reload": "0"}}) is None)
check("with an open tracker they work at once", run(add, {"hash": H[9], "last": now, "more": {"tracker_mode": "blacklist"}}) == 0)
os.environ["PATH"] = path

settings(wl_probe_required=1)
code, answer = send(H[10], description="\x01")
check("a description of nothing but a control character is no description, and the check goes on", code == 200 and answer["content_error"] is None and row(H[10])["probe_status"] == "probing", (code, answer))
change("INSERT INTO hash_content (info_hash, description, description_format, content_status) VALUES (?, 'Words', 'bbcode', 'approved')", H[11])
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, description, description_format, content_status) VALUES (?, 'Described', 'web', '', '', 'Words', 'bbcode', 'approved')", H[12])
code, answer = send(H[12], description="Other words")
check("words that may not be changed are named beside the torrent, not in place of it", code == 200 and answer["success"] and answer["results"][0]["status"] == "exists" and answer["content_error"], (code, answer))

probe = lambda *hashes: as_ann.call("whitelist_probe&hashes=" + ",".join(hashes))[1]["items"]
send(H[13], H[14], H[15])
change("UPDATE whitelist SET meta_status = 'done', probe_started_at = NOW() - INTERVAL 11 MINUTE WHERE info_hash IN (?, ?)", H[13], H[14])
change("UPDATE whitelist SET meta_status = 'failed' WHERE info_hash = ?", H[15])
tracker(**{H[14]: [2, 0]})
run("wlProbeTick($db, array_merge($cfg, ['wl_probe_timeout_minutes' => '60']))")
check("a name that did not come is asked for again while there is time", (row(H[15])["probe_status"], row(H[15])["meta_status"]) == ("probing", "pending"), row(H[15]))
change("UPDATE whitelist SET meta_status = 'failed', probe_started_at = NOW() - INTERVAL 11 MINUTE WHERE info_hash = ?", H[15])
change("UPDATE whitelist SET probe_status = 'probing' WHERE info_hash = ?", H[14])
got = run("wlProbeTick($db, $cfg)")
said = probe(H[13], H[14], H[15])
check("one passes, two do not", (got["passed"], got["failed"]) == (1, 2) and [said[h]["state"] for h in H[13:16]] == ["failed", "passed", "failed"], (got, said))
check("whoever sent them reads why, in their language", said[H[13]]["error"].startswith("Nikt nie udostępnia") and said[H[15]]["error"].startswith("Nie znaleźliśmy nikogo"), said)
check("… the tracker does not serve them", H[14] in served() and H[13] not in served() and H[15] not in served())
check("… the panel's window says the same", owner.call("admin/whitelist_item&hash=" + H[13])[1]["item"]["probe_error"] == said[H[13]]["error"])
check("the next pass leaves the row, the reason is still being read", run("wlProbeTick($db, $cfg)")["deleted"] == 0 and row(H[13]))
code, answer = send(H[13])
check("it can be sent again and is checked again", code == 200 and answer["results"][0]["status"] == "added" and row(H[13])["probe_status"] == "probing" and row(H[13])["probe_error"] is None and H[13] in served(), (code, answer))
change("UPDATE whitelist SET probe_started_at = NOW() - INTERVAL 71 MINUTE WHERE info_hash = ?", H[15])
check("an hour later the row that failed goes", run("wlProbeTick($db, $cfg)")["deleted"] == 1 and not row(H[15]))
check("a torrent that is not there says so", probe(H[15])[H[15]] == {"state": "unknown", "error": "Tego torrenta nie ma na liście."}, probe(H[15]))
tracker(silent=True)
change("UPDATE whitelist SET meta_status = 'done', probe_started_at = NOW() - INTERVAL 11 MINUTE WHERE info_hash = ?", H[13])
run("wlProbeTick($db, $cfg)")
check("a tracker that is silent is our fault, and the reason says so", "po naszej stronie" in probe(H[13])[H[13]]["error"], probe(H[13]))
tracker()
settings(wl_probe_required=0)
run("wlProbeTick($db, $cfg)")
check("with the checks switched off nothing stays half checked", value("SELECT COUNT(*) FROM whitelist WHERE probe_status = 'probing'") == 0 and row(H[10])["probe_status"] == "none")

for one, review in ((H[20], "pending"), (H[21], "rejected"), (H[22], "pending"), (H[23], "pending")):
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, review_status) VALUES (?, 'From a partner', 'api', '', '', ?)", one, review)
code, answer = send(H[20], H[21], H[0])
check("a torrent that waits or was turned down says so, and is counted with what older clients know", [r["status"] for r in answer["results"]] == ["waiting", "rejected", "exists"]
      and answer["summary"] == {"added": 0, "exists": 2, "banned": 0, "invalid": 1}, answer)
php("whitelistStateUpdate(function (&$s) { $s['pending_reload'] = false; });")
review = lambda op, *hashes, **more: owner.post("admin/whitelist_review", {"op": op, "hashes": list(hashes), **more})[1]
got = review("approve", H[20])
check("an approved torrent is on the list and the tracker is told", got["changed"] == 1 and H[20] in served() and state()["pending_reload"] is True, (got, state()))
got = review("reject", H[22], note="No name")
check("a refusal keeps its reason", got["changed"] == 1 and row(H[22])["review_note"] == "No name" and H[22] not in served(), got)
check("a selection does not approve what was turned down", review("approve", H[21], H[22], H[23], force=1)["changed"] == 1 and row(H[22])["review_status"] == "rejected")
check("… nor does one alone, without being told to", review("approve", H[22])["changed"] == 0)
check("one alone, on purpose: approved and served", review("approve", H[22], force=1)["changed"] == 1 and row(H[22])["review_status"] == "approved" and H[22] in served())

code, made = owner.post("admin/api_client_create", {"label": "Forum", "scope": "whitelist", "confirm_password": _lib.ADMIN_PASS})
lines = lambda: [r["body"] for r in rows("SELECT body FROM shouts WHERE is_system = 1 ORDER BY id")]
before = lines()
items = [{"hash": h, "ref": {"post_id": n}} for n, h in enumerate(H[30:42])] + [{"hash": H[21], "ref": {"post_id": 99}}]
request = urllib.request.Request(BASE + "api.php?endpoint=v1/whitelist/submit", data=json.dumps({"items": items}).encode(), method="POST",
                                 headers={"Content-Type": "application/json", "Authorization": "Bearer " + made["bearer"]})
answer = json.loads(urllib.request.urlopen(request, timeout=60).read())
check("twelve torrents of twelve posts are registered in one go", answer["summary"]["added"] == 12 and answer["active_in_seconds"] == -1, answer)
check("… the thirteenth had been turned down here, and the partner is told", answer["results"][12]["status"] == "rejected" and answer["summary"]["invalid"] == 1, answer["results"][12])
check("… and the shoutbox says it once", len(lines()) == len(before) + 1 and "12" in lines()[-1], lines())

for one, name in ((H[50], "Wanted"), (H[51], "Bad"), (H[52], "Held")):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, last_seeders) VALUES (?, ?, 'done', 1)", one, name)
    run("wlReqSubmit($db, $cfg, $data[0], $data[1], '')", [one, ann])
send(H[50])
change("INSERT INTO banned_hashes (info_hash, source) VALUES (?, 'admin')", H[51])
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, review_status) VALUES (?, 'Held', 'api', '', '', 'pending')", H[52])
news = lambda: [r["title"] for r in rows("SELECT title FROM user_notifications WHERE user_id = ? AND type = 'wl_request' ORDER BY id", ann)]
php(MORE + "wlReqTick($db, $cfg);")
check("whoever asked learns that the torrent got on the list, and that the other one was blocked", len(news()) == 2 and "Wanted" in news()[0] and "Bad" in news()[1], news())
check("… a torrent that only waits for a decision answers nobody", value("SELECT status FROM wl_requests WHERE info_hash = ?", H[52]) == "open")
php(MORE + "wlReqTick($db, $cfg);")
check("… and nobody is told twice", len(news()) == 2, news())

settings(index_enabled=1, index_search_enabled=1, index_search_include_whitelist=1, search_allow_sl_refresh=1, rate_limit_sl_refresh=0)
account("rg_bob", ["index.view", "index.browse"])
as_bob = Browser(BASE).member("rg_bob")
BOTH, BLOCKED = H[70], H[71]
for one in (BOTH, BLOCKED):
    change("INSERT INTO index_hashes (info_hash, name, meta_status, last_seeders) VALUES (?, 'In both places', 'done', 1)", one)
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, banned) VALUES (?, 'In both places', 'web', '', '', ?)", one, 1 if one == BLOCKED else 0)
tracker(**{BOTH: [7, 1]})
stamps = [os.path.join(tempfile.gettempdir(), "idx_sl_%s.stamp" % one) for one in (BOTH, BLOCKED)]
clear = lambda: [os.path.isfile(f) and os.unlink(f) for f in stamps]
clear()
code, answer = as_bob.post("index_info&hash=" + BOTH, {"op": "refresh"})
check("somebody who may not see the whitelist gets the numbers, and its row is not touched", code == 200 and answer["seeders"] == 7 and row(BOTH)["scraped_at"] is None, (code, answer))
clear()
code, answer = as_ann.post("index_info&hash=" + BOTH, {"op": "refresh"})
check("… somebody who may see it has them written on the row too", code == 200 and row(BOTH)["scrape_seeders"] == 7, (code, answer))
clear()
check("a blocked row is nobody's", as_ann.post("index_info&hash=" + BLOCKED, {"op": "refresh"})[0] == 200 and row(BLOCKED)["scraped_at"] is None)
clear()

settings(wl_dead_after_days=30, wl_dead_action="mark", wl_dead_every_days=1, wl_scrape_every_hours=0)
change("DELETE FROM whitelist")
DEAD, ALIVE, ONCE, NEVER, BANNED, WEEK = H[60:66]
names = {DEAD: "dead", ALIVE: "alive", ONCE: "empty once", NEVER: "never measured", BANNED: "banned", WEEK: "empty for a week"}
for one, name in names.items():
    change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, banned) VALUES (?, ?, 'admin', '', '', ?)", one, name, 1 if one == BANNED else 0)
measure = "(function () use ($db, $cfg, $data) { foreach ($db->query('SELECT id, info_hash FROM whitelist')->fetchAll() as $r) if (in_array($r['info_hash'], $data, true)) scrapeOpenTracker($db, $cfg, $r, true); return 1; })()"
since = lambda one: row(one)["empty_since"] is not None
tracker(**{ALIVE: [1, 0]})
run(measure, [DEAD, ALIVE, ONCE, BANNED, WEEK])
check("a measurement that finds nobody starts the count, also of a torrent the tracker has never heard of", since(DEAD) and since(ONCE) and not since(ALIVE) and not since(NEVER) and row(DEAD)["scrape_seeders"] == 0)
change("UPDATE whitelist SET empty_since = NOW() - INTERVAL 40 DAY, scraped_at = NOW() - INTERVAL 2 HOUR WHERE info_hash IN (?, ?, ?)", DEAD, ONCE, BANNED)
change("UPDATE whitelist SET empty_since = NOW() - INTERVAL 7 DAY WHERE info_hash = ?", WEEK)
check("the count before anything happens: the two that have been empty for 40 days", run("wlMaintDeadCount($db, $cfg)") == 2)
again = "(function () use ($db, $cfg) { $s = wlMaintState(); unset($s['last_dead_at'], $s['dead_waits_until']); wlMaintStateSet($s); return wlMaintDeadTick($db, $cfg); })()"
marked = lambda: {names[r["info_hash"]] for r in rows("SELECT info_hash FROM whitelist WHERE dead_since IS NOT NULL")}
tracker(uptime=1200, **{ONCE: [3, 0], ALIVE: [1, 0]})
got = run(again)
check("a tracker that has just started proves nothing: the pass waits", not got["ran"] and got["waits"] == "started" and not marked(), got)
check("… and asks again in an hour, not every minute", run("wlMaintDeadTick($db, $cfg)")["waits"] is None and run("wlMaintState()")["dead_waits_until"] > now)
tracker(silent=True)
check("one that does not say how long it has been running, neither", run(again)["waits"] == "uptime" and not marked())
tracker(deaf=True)
got = run(again)
check("one that does not answer about the torrents: nothing is decided on old numbers", got["waits"] == "answer" and got["matched"] == 2 and not marked(), got)
tracker(**{ONCE: [3, 0], ALIVE: [1, 0]})
got = run(again)
check("the one that is empty again is marked; the one somebody has come back to is not", got["ran"] and got["marked"] == 1 and marked() == {"dead"} and not since(ONCE), (got, marked()))
check("… and it runs once in its period", not run("wlMaintDeadTick($db, $cfg)")["ran"])
page = "&".join(("admin/fetch_whitelist", "banned=dead"))
check("the panel lists what the rule is about", [r["name"] for r in owner.call(page)[1]["rows"]] == ["dead"])
html = owner.page("?action=settings")[1]
html = html[html.find('name="wl_dead_every_days"'):][:900]
check("… and Settings links to it with the number and the last pass", "action=admin-whitelist&amp;show=dead" in html and "oznaczone: 1" in html, html)
tracker(**{DEAD: [1, 0], ALIVE: [1, 0]})
run(measure, [DEAD])
check("one person sharing it takes the mark away", not marked() and not since(DEAD))

change("UPDATE whitelist SET empty_since = NOW() - INTERVAL 40 DAY WHERE info_hash = ?", DEAD)
change("UPDATE whitelist SET scraped_at = NOW() - INTERVAL 2 DAY")
tracker(**{ALIVE: [1, 0]})
got = run("wlMaintRefreshTick($db, $cfg)")
check("while the rule is on, empty torrents are asked about every day, and only those", got["scraped"] == 2 and since(DEAD), got)
settings(wl_dead_action="delete")
run("whitelistRegenerate($db, $cfg)")
listed = served()
got = run(again)
check("a dead torrent is removed, and the list goes without it", got["deleted"] == 1 and not row(DEAD) and DEAD in listed and DEAD not in served() and WEEK in served(), got)
check("… everything else stays", {r["name"] for r in rows("SELECT name FROM whitelist")} == {"alive", "empty once", "never measured", "banned", "empty for a week"})
settings(wl_dead_after_days=0)
check("the rule switched off does nothing", not run(again)["ran"])
finish()
