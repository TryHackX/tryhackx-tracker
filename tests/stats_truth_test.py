"""The statistics and their chart say what is true while the tracker is silent.  python tests/run.py stats_truth"""
import json
import os
import shutil
import subprocess
import tempfile
import threading
import time
from concurrent.futures import ThreadPoolExecutor
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import _lib
from _lib import Browser, account, change, check, finish, php, settings, skip, value

_lib.guard()
COPY = os.path.join(_lib.ROOT, "config", "stats_cache.json")
says = {"mode": "good", "asked": 0, "uptime": 9000, "wait": 0}


class Tracker(BaseHTTPRequestHandler):
    def do_GET(self):
        says["asked"] += 1
        says["uptime"] += 60
        if says["mode"] == "silent":
            time.sleep(12)
            return
        time.sleep(says["wait"])
        self.send_response(500 if says["mode"] == "broken" else 200)
        self.end_headers()
        if says["mode"] == "good":
            self.wfile.write(("<stats><tracker_id>7</tracker_id><version>1</version><uptime>%d</uptime><torrents><count_mutex>4321</count_mutex></torrents><peers><count>90</count></peers>"
                              "<seeds><count>60</count></seeds><completed><count>5</count></completed></stats>" % says["uptime"]).encode())

    def log_message(self, *a):
        pass


server = ThreadingHTTPServer(("127.0.0.1", 0), Tracker)
server.daemon_threads = True
threading.Thread(target=server.serve_forever, daemon=True).start()
ADDRESS = "127.0.0.1:%d" % server.server_address[1]
settings(users_enabled=1, tracker_stats_enabled=1, tracker_stats_show_home=1, tracker_stats_url="http://%s/stats" % ADDRESS, tracker_stats_timeout=3, tracker_stats_cache_ttl=60, tracker_stats_interval=10,
         tracker_stats_page_interval=15, tracker_stats_livesync_mode="local", stats_timeline_enabled=1, stats_timeline_public=1, stats_timeline_interval=60, default_language="en", opentracker_service_name="")
change("DELETE FROM stats_samples")
sites = [_lib.site(), _lib.start_site()]
guest, owner = Browser(sites[0]), Browser(sites[0]).sign_in()


def copy(**put):
    """What the shared copy holds; with values it is changed: an age in seconds for the two times."""
    now = json.load(open(COPY, encoding="utf-8")) if os.path.isfile(COPY) else {}
    if put:
        now.update({k: int(time.time()) - v if k.endswith("_at") else v for k, v in put.items()})
        with open(COPY, "w", encoding="utf-8") as f:
            json.dump(now, f)
    return now


def ask(who=guest, more="", source="stats"):
    before, t0 = says["asked"], time.time()
    code, answer = who.call("tracker_stats&source=%s%s" % (source, more))
    return code, answer, says["asked"] - before, time.time() - t0


def tick():
    before = says["asked"]
    out = subprocess.run([_lib.PHP, "tools/whitelist_cli.php", "timeline", "--tick"], cwd=_lib.ROOT, capture_output=True, text=True, encoding="utf-8", errors="replace").stdout
    return out, says["asked"] - before


for left in ("stats_cache.json", "stats_timeline_state.json"):
    if os.path.isfile(os.path.join(_lib.ROOT, "config", left)):
        os.unlink(os.path.join(_lib.ROOT, "config", left))

says["mode"] = "silent"
code, answer, asked, took = ask()
check("a silent tracker is asked once and waited for once", code == 502 and asked == 1 and 2.5 < took < 5.5, (code, asked, took))
check("a stranger is not told where it is", ADDRESS not in json.dumps(answer) and "cURL" not in json.dumps(answer) and "last_fetch_error" not in answer, answer)
code, answer, asked, took = ask(owner)
check("right after that nobody asks it again, and the owner reads why", code == 502 and asked == 0 and took < 2 and "cURL" in answer.get("last_fetch_error", ""), (code, answer, asked, took))
html = owner.page("?action=settings")[1]
check("… in the settings as well", "had no answer." in html and "(cURL:" in html)

copy(last_fetch_error_at=30)
says["mode"] = "good"
code, answer, asked, _ = ask()
check("after the pause it is asked again and the numbers come", code == 200 and asked == 1 and answer["torrents"] == 4321 and answer["leechers"] == 30 and answer["fetch_error"] is False and answer["late"] is False, (code, answer))
check("… and they are a sample of the chart", value("SELECT COUNT(*) FROM stats_samples WHERE torrents = 4321") == 1)
check("the next visitor gets the same without a question", ask()[2] == 0 and ask(source="home")[2] == 0)
kept, away = copy(), lambda html: ["<tr hidden>" in html[max(0, html.index(i) - 300):html.index(i)] for i in ('id="val-tracker-id"', 'id="val-version"')]
shown = away(guest.page("?action=stats")[1])
copy(tracker_id="", version="")
check("a tracker that says no version and no number of its own has no empty rows for them", shown == [False, False] and away(guest.page("?action=stats")[1]) == [True, True], (shown, away(guest.page("?action=stats")[1])))
copy(tracker_id=kept["tracker_id"], version=kept["version"])
says["mode"] = "silent"
copy(fetched_at=4000)
code, old, asked, _ = ask()
check("when it stops answering the numbers stay, and are said to be old", code == 200 and asked == 1 and old["torrents"] == 4321 and old["fetch_error"] is True and old["late"] is True
      and old["remaining_seconds"] == 15 and time.time() - old["fetched_at"] > 3990, (code, old))
quick = [ask(), ask(more="&stale_ok=1"), ask(source="home", more="&stale_ok=1")]
check("… in every answer of the pause, and nobody is sent to ask", all(q[0] == 200 and q[1]["fetch_error"] is True and q[1]["sync_required"] is False and q[2] == 0 for q in quick), quick)
page, front = guest.page("?action=stats")[1], guest.page("")[1]
check("the page is drawn with the warning at once", 'stats-live-badge warn"' in page and "The tracker does not answer" in page and 'data-late="1"' in page and 'home-stat-beacon warn"' in front)
check("the owner's answer has the reason, a stranger's has none", "cURL" in ask(owner)[1].get("last_fetch_error", "") and not [k for k in old if k.startswith("last_fetch")], sorted(old))
copy(last_fetch_error_at=30)
check("after the pause a page is sent to ask again", ask(more="&stale_ok=1")[1]["sync_required"] is True)
for mode in ("broken", "nonsense"):
    says["mode"] = mode
    copy(last_fetch_error_at=30)
    code, answer, asked, _ = ask()
    check("an answer with an error is no answer, and it is asked once (%s)" % mode, code == 200 and answer["fetch_error"] is True and asked == 1, (code, answer, asked))

says.update(mode="good", wait=2)
copy(last_fetch_error_at=30)
before = says["asked"]
with ThreadPoolExecutor(2) as pool:
    first = pool.submit(lambda: Browser(sites[0]).call("tracker_stats&source=stats"))
    time.sleep(0.8)
    second = pool.submit(lambda: Browser(sites[1]).call("tracker_stats&source=stats")).result()
    waiting = Browser(sites[1]).call("tracker_stats&source=stats&stale_ok=1")
    first = first.result()
says["wait"] = 0
check("two visitors at once are one question", says["asked"] - before == 1 and first[1]["fetch_error"] is False and second[1]["syncing_in_background"] is True and second[1]["fetched_at"] < first[1]["fetched_at"]
      and waiting[1]["syncing_in_background"] is True and waiting[1]["sync_required"] is False, (says["asked"] - before, first, second))
holder = subprocess.Popen([_lib.PHP, "-r", _lib.BOOT + "require_once 'includes/stats_timeline.php'; $l = trackerStatsLock(); echo \"held\\n\"; flush(); sleep(60);"], cwd=_lib.ROOT, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True)
holder.stdin.close()
holder.stdout.readline()
busy = lambda: php("require_once 'includes/stats_timeline.php'; echo trackerStatsBusy() ? 'busy' : 'free';")
held = busy()
holder.kill()
holder.wait()
check("a process that dies while it asks does not keep the others waiting", (held, busy()) == ("busy", "free"), held)

os.unlink(COPY)
change("DELETE FROM stats_samples")
os.unlink(os.path.join(_lib.ROOT, "config", "stats_timeline_state.json"))
out, asked = tick()
now = copy()
check("the job of the minute leaves the copy for everybody", asked == 1 and now.get("torrents") == 4321 and now["connections"]["livesync"] == 1 and value("SELECT COUNT(*) FROM stats_samples") == 1, (out[:300], asked))
code, answer, asked, _ = ask(source="home")
check("… so a visitor does not ask", code == 200 and asked == 0 and "4,321" in guest.page("")[1], (code, asked))
copy(fetched_at=100)
change("UPDATE stats_samples SET ts = ts - 100")
state = os.path.join(_lib.ROOT, "config", "stats_timeline_state.json")
kept = json.load(open(state))
json.dump(dict(kept, last_sample_at=kept["last_sample_at"] - 100), open(state, "w"))
out, asked = tick()
check("one question is one copy made, not two", asked == 1 and copy()["connections"]["livesync"] == 2, (out[:200], copy()["connections"]))

code, answer, _, _ = ask(source="home")
state = {"syncing_in_background", "sync_required", "remaining_seconds", "late", "min_loading_ms", "fetch_error"}
check("the widget gets the figures it shows and no more", set(answer) - state == {"success", "torrents", "seeds", "leechers", "peers", "completed", "uptime_string", "fetched_at"}, sorted(answer))
settings(tracker_stats_show_home=0)
check("a widget that is switched off gives nothing", ask(source="home")[0] == 403 and ask()[0] == 200)
settings(tracker_stats_show_home=1)
rights = json.loads(value("SELECT permissions FROM user_groups WHERE slug = 'guest'"))
rights_of_guest = lambda now: change("UPDATE user_groups SET permissions = ? WHERE slug = 'guest'", json.dumps(now))
with_chart = guest.page("?action=stats")[1]
rights_of_guest({k: v for k, v in rights.items() if k != "stats.timeline"} | {"stats.view": True})
without = guest.page("?action=stats")[1]
check("without the right to the chart there is no empty card, and no data", 'id="stats-timeline"' in with_chart and 'id="stats-timeline"' not in without and "stats-timeline.js" not in without and guest.call("stats_timeline&range=24h")[0] == 403)
rights_of_guest({k: v for k, v in rights.items() if k != "stats.view"} | {"stats.timeline": True, "home.stats": True})
check("whoever may not see the statistics page does not get its chart or its numbers", guest.call("stats_timeline&range=24h")[0] == 403 and ask()[0] == 403 and "connections" not in ask(source="home")[1])
rights_of_guest(rights)
settings(tracker_stats_enabled=0)
check("with the statistics switched off the chart is the panel's alone", guest.call("stats_timeline&range=24h")[0] == 403 and owner.call("stats_timeline&range=24h")[0] == 200)
settings(tracker_stats_enabled=1)

used = set()
for name in ("templates/pages/stats.php", "includes/homeblocks.php"):
    text = open(os.path.join(_lib.ROOT, *name.split("/")), encoding="utf-8").read()
    used |= {c for c in __import__("re").findall(r"\b((?:text|m[tby]?|p[tby]?|w)-(?:success|warning|info|accent|white|muted|center|\d+))\b", text)}
sheet = open(os.path.join(_lib.ROOT, "assets", "css", "style.css"), encoding="utf-8").read()
check("every colour and distance named on the statistics and the front page is in the stylesheet", used and not [c for c in used if ".%s {" % c not in sheet], sorted(c for c in used if ".%s {" % c not in sheet))

script = "const P = require(" + json.dumps(os.path.join(_lib.ROOT, "tests", "_page.js")) + ");\nconst fs = require('fs'), wait = P.timers(), out = {};" + """
const app = fs.readFileSync(process.argv[2], 'utf8'), part = app.slice(app.indexOf('let statsCountdownTimer = null;'), app.indexOf("document.addEventListener('DOMContentLoaded'"));
let reply, sent = [];
globalThis.APP_BASE = '/'; globalThis.escHtml = String;
globalThis.siteFetch = async (url) => { sent.push(url); const got = await reply(url); return { status: got.status || 200, json: async () => got }; };
const numbers = (more) => Object.assign({ success: true, torrents: 10, peers: 9, seeds: 6, leechers: 3, completed: 1, uptime_string: '1 day', tracker_id: '1', version: '', renew_intervals: [], http_errors: [], fetched_at: 1e9 - 60,
    connections: { udp: { connect: 1, announce: 1, scrape: 1, mismatch: 0 }, tcp: { accept: 1, announce: 1, scrape: 1 }, livesync: 0 }, remaining_seconds: 10, min_loading_ms: 0, fetch_error: false, late: false, sync_required: false, syncing_in_background: false }, more);
const at = (id) => P.page(id), shown = (id) => !at(id).classList.contains('hidden');
const said = () => at('stats-beacon-text').textContent.split(' ')[0], look = () => ['syncing', 'warn'].filter(c => at('stats-live-badge').classList.contains(c)).join();
const start = (data) => { sent = []; for (const id of ['stats-loader', 'stats-error']) at(id).classList.add('hidden'); at('stats-page-container').dataset = Object.assign({ interval: '10', hasCache: '1', cacheFresh: '1', remainingSeconds: '10', fetchedAt: String(1e9 - 60), failed: '0', late: '0' }, data);
    return new Function(part + '\\nreturn { start: initTrackerStats };')(); };
(async () => {
    for (const id of ['val-tracker-id', 'val-version']) at(id).closest = () => new P.El('tr');
    reply = async () => numbers();
    start().start(); await wait(0);
    out.fresh = [said(), look(), at('stats-hour').textContent.includes('stats_as_of'), sent.length];
    reply = async () => numbers({ fetch_error: true, late: true, remaining_seconds: 15 });
    await wait(10300); out.silent = [said(), look(), shown('stats-dashboard'), at('stats-hour').classList.contains('warn'), sent.length, sent[0].includes('stale_ok')];
    let go; reply = () => new Promise(r => { go = r; });
    await wait(16000); out.trying = [said(), look(), at('countdown-bar').classList.contains('syncing')];
    go(numbers({ fetched_at: 1e9, torrents: 11 })); await wait(1500); out.back = [said(), look(), at('val-torrents').textContent, at('stats-hour').classList.contains('warn')];
    reply = async () => { throw new TypeError('offline'); };
    await wait(10000); out.offline = [said(), look(), shown('stats-dashboard'), shown('stats-error')];
    reply = async () => numbers({ fetched_at: 1e9 + 60 }); await wait(10300); out.online = [said(), look()];
    document.hidden = true; await wait(10000); sent = []; await wait(120000); out.hidden = sent.length;
    document.hidden = false; await document.fire('visibilitychange'); await wait(0); out.seen = sent.length; await wait(9000); out.then = sent.length;
    reply = async () => ({ status: 403, success: false, error: 'switched off' }); await wait(12000); out.denied = [shown('stats-dashboard'), shown('stats-error'), at('stats-error-msg').textContent];
    // no numbers at all: the error has the page to itself, and the question comes back by itself
    const none = start({ hasCache: '0', cacheFresh: '0', fetchedAt: '0' }); at('stats-dashboard').classList.add('hidden'); reply = async () => ({ status: 502, success: false, error: 'no answer', min_loading_ms: 0 });
    none.start(); await wait(100); out.empty = [shown('stats-dashboard'), shown('stats-error'), sent.length]; reply = async () => numbers(); await wait(12000); out.filled = [shown('stats-dashboard'), shown('stats-error'), said()];
    // the front page
    const dot = new P.El('div'), box = at('home-stats-widget'); dot.className = 'home-stat-beacon'; const real = document.querySelector; document.querySelector = (sel) => sel === '.home-stat-beacon' ? dot : real(sel);
    const page = document.getElementById; document.getElementById = (id) => id === 'stats-page-container' ? null : page(id);
    box.dataset = { hasCache: '1', cacheFresh: '1', remainingSeconds: '10', fetchedAt: String(1e9), failed: '0' }; reply = async () => numbers({ fetch_error: true }); sent = [];
    new Function(part + '\\nreturn initTrackerStats;')()(); await wait(0); const quiet = at('home-stats-note').hidden; await wait(10100);
    out.widget = [quiet, at('home-stats-note').hidden, at('home-stats-note').textContent.split(' ')[0], dot.classList.contains('warn')];
    reply = async () => numbers({ fetched_at: 1e9 + 900 }); await wait(10100); out.widgetBack = [at('home-stats-note').hidden, dot.classList.contains('warn')];
    // the chart
    globalThis.matchMedia = () => ({ matches: false });
    let made = []; globalThis.uPlot = class { constructor(o, data, host) { this.o = o; this.data = data; this.root = new P.El('div'); this.over = new P.El('div'); this.ctx = { canvas: new P.El('canvas') }; this.series = o.series; this.scales = { x: { min: 0, max: 0 } };
        const legend = new P.El('table'); legend.className = 'u-legend'; this.root.append(legend); made.push(this); }
        setData(d) { this.data = d; } setScale() {} redraw() {} valToPos() { return 0; } setSize() {} };
    const box2 = Object.assign(new P.El('div'), { isConnected: true, clientWidth: 800, dataset: { api: '/', range: '14d' } }), fold = P.button('[data-tl-collapse]', { tlCollapse: 'chart' }); P.byId.chart = box2; P.groups['[data-timeline]'] = [box2];
    let folded = '1', series, calls = []; globalThis.localStorage = { getItem: (k) => k.includes('collapsed') ? folded : null, setItem() {} };
    const points = (more) => { const now = Math.floor(Date.now() / 1000); return Object.assign({ success: true, t: [now - 900, now - 600], torrents: [5, 6], seeds: [1, 2], step: 300, table: '5m', points: 2, generated_at: now }, more); };
    globalThis.fetch = async (url) => { calls.push(url); return { ok: true, json: async () => series() }; };
    series = () => points();
    require(process.argv[3]); await wait(600000); out.folded = calls.length;
    await fold.fire('click'); await wait(0); out.opened = calls.length; await wait(290000); out.early = calls.length; await wait(20000); out.step = calls.length;
    const state = () => { const s = box2.all().find(x => String(x.className || '').startsWith('tl-status')); return [s.textContent.split(' ')[0], s.classList.contains('tl-stopped')]; };
    out.alive = state(); series = () => { const p = points(); return Object.assign(p, { t: p.t.concat(p.t[1] + 300, p.generated_at), torrents: [5, 6, null, null] }); }; await wait(300000); out.stopped = state();
    await fold.fire('click'); calls = []; await wait(900000); out.again = calls.length;
    document.hidden = true; await fold.fire('click'); await wait(0); calls = []; await wait(900000); out.away = calls.length; document.hidden = false; await document.fire('visibilitychange'); await wait(0); out.here = calls.length;
    const values = made[0].o.axes[0].values, day = 86400, twice = []; out.years = values(null, [new RealDay(2026, 11, 20), new RealDay(2027, 0, 4)].map(d => d / 1000), 0, 70, 15 * day);
    for (const days of [121, 150, 200, 400]) for (const width of [360, 1100]) {
        const step = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 15, 30, 60, 90, 120, 180, 365].find(d => d * width / days >= 70), ticks = [];
        for (let i = 0; i * step < days; i++) ticks.push((step < 30 ? new RealDay(2026, 7, 23 + i * step) : new RealDay(2026, 8 + i * step / 30, 1)) / 1000);
        const words = values(null, ticks, 0, 70, step * day); if (words.some((w, i) => i && w === words[i - 1])) twice.push([days, width, words]);
    }
    out.twice = twice; out.hours = values(null, [new RealDay(2026, 5, 1, 18), new RealDay(2026, 5, 2, 0)].map(d => d / 1000), 0, 70, 21600);
    process.stdout.write(JSON.stringify(out));
})().catch(e => { process.stdout.write(JSON.stringify(Object.assign(out, { broke: e.stack }))); });
"""
if shutil.which("node"):
    with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8") as f:
        f.write("const RealDay = Date;\n" + script)
    done = subprocess.run(["node", f.name] + [os.path.join(_lib.ROOT, "assets", "js", n) for n in ("app-stats.js", "stats-timeline.js")], capture_output=True, text=True, encoding="utf-8")
    os.unlink(f.name)
    try:
        got = json.loads(done.stdout)
    except ValueError:
        got = {"broke": (done.stderr + done.stdout)[-900:]}
    LIVE, SILENT, STUCK = "js.app.live_syncing", "js.app.stats_silent", "js.app.stats_stuck"
    check("the scripts ran to the end", "broke" not in got, got.get("broke"))
    check("fresh numbers are live and have their hour", got.get("fresh") == [LIVE, "", True, 0], got.get("fresh"))
    check("a silent tracker is a warning beside the numbers, not a green light", got.get("silent") == [SILENT, "warn", True, True, 1, False], got.get("silent"))
    check("… which stays while it is asked again, and goes when it answers", got.get("trying") == [SILENT, "warn", True] and got.get("back") == [LIVE, "", "11", False], (got.get("trying"), got.get("back")))
    check("a broken connection leaves the numbers where they are", got.get("offline") == [STUCK, "warn", True, False] and got.get("online") == [LIVE, ""], (got.get("offline"), got.get("online")))
    check("a page nobody looks at asks nothing, and once when it is seen again", (got.get("hidden"), got.get("seen"), got.get("then")) == (0, 1, 1), (got.get("hidden"), got.get("seen"), got.get("then")))
    check("statistics that were switched off go from the screen", got.get("denied") == [False, True, "switched off"], got.get("denied"))
    check("with no numbers the error has the page, and they come without a click", got.get("empty") == [False, True, 1] and got.get("filled") == [True, False, LIVE], (got.get("empty"), got.get("filled")))
    check("the widget says it under its numbers", got.get("widget") == [True, False, SILENT, True] and got.get("widgetBack") == [True, False], (got.get("widget"), got.get("widgetBack")))
    check("a chart that is folded up asks for nothing, one that is opened asks once and then once a step", [got.get(k) for k in ("folded", "opened", "early", "step", "again")] == [0, 1, 1, 2, 0], [got.get(k) for k in ("folded", "opened", "early", "step", "again")])
    check("… and nothing while the page is hidden", (got.get("away"), got.get("here")) == (0, 1), (got.get("away"), got.get("here")))
    check("the chart says since when there are no samples", got.get("alive") == ["js.timeline.status", False] and got.get("stopped") == ["js.timeline.stopped", True], (got.get("alive"), got.get("stopped")))
    check("no two neighbours on the axis of time say the same", got.get("twice") == [] and got.get("years") == ["20.12", "04.01.2027"] and got.get("hours") == ["18:00", "02.06"], (got.get("twice"), got.get("years"), got.get("hours")))
else:
    skip("what the pages do with the statistics", "node is not here")
if os.path.isfile(COPY):
    os.unlink(COPY)
server.shutdown()
finish()
