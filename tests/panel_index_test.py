"""The panel's Index page: one quiet refresh at a time, what an empty list means, the window of the row that is open, blocking.  python tests/run.py panel_index"""
import json
import os
import shutil
import subprocess
import tempfile

import _lib
from _lib import Browser, account, change, check, finish, php, settings, site, skip, value

_lib.guard()
settings(index_enabled=1, users_enabled=1, tracker_mode="blacklist", blacklist_path=os.path.join(_lib.FILES, "blacklist").replace("\\", "/"), blocks_joined_at=1, whitelist_scrape_url="", announce_url="udp://a.example:6969/announce",
         announce_url_https="https://a.example/announce", opentracker_service_name="")
open(os.path.join(_lib.FILES, "blacklist"), "a").close()
H = [os.urandom(20).hex() for _ in range(3)]
for n, one in enumerate(H):
    change("INSERT INTO index_hashes (info_hash, name, last_seen, grace_until, meta_status, last_seeders) VALUES (?, ?, NOW(), NOW() + INTERVAL 3 DAY, 'none', 5)", one, "Zq & film %d" % n)
owner = Browser(site()).sign_in()

rows = {r["info_hash"]: r for r in owner.call("admin/fetch_index")[1]["rows"]}
one = owner.call("admin/index_item&hash=" + H[0])[1]
change("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket) VALUES (?, 'Listed', 'admin', '', '')", "ab" * 20)
listed = owner.call("admin/fetch_whitelist")[1]["rows"][0]
check("the list hands out the same magnet as the details, with every address of the tracker", rows[H[0]]["magnet"] == one["magnet"] and one["magnet"].count("&tr=") == 2 and listed["magnet"] == owner.call("admin/whitelist_item&id=%d" % listed["id"])[1]["magnet"], rows[H[0]]["magnet"])
for path in ("a.mkv", "b.srt"):
    change("INSERT INTO whitelist_files (whitelist_id, path, size) VALUES (?, ?, 5)", listed["id"], path)
files = [[f["path"] for f in owner.call("admin/whitelist_item&" + ask)[1]["files"]] for ask in ("id=%d" % listed["id"], "hash=" + "ab" * 20)]
check("the window opened by its address has the files of its torrent", files == [["a.mkv", "b.srt"]] * 2, files)
code, answer = owner.call("admin/index_item&hash=" + "0" * 40)
check("a torrent that has left the index is said to have left", code == 404 and "index" in answer["error"], answer)
poll = lambda: php("indexUpsertBatch($db, $data, 3, 10); $served = $db->exec('DELETE i FROM index_hashes i JOIN banned_hashes b ON b.info_hash = i.info_hash');", [[h, 5, 1, 0] for h in H])
owner.post("admin/index_delete", {"hashes": [H[1]]})
code, answer = owner.post("admin/banned_add", {"input": H[2]})
gone = value("SELECT COUNT(*) FROM index_hashes WHERE info_hash IN (?, ?)", H[1], H[2])
poll()
left = {h: value("SELECT COUNT(*) FROM index_hashes WHERE info_hash = ?", h) for h in H}
check("a deleted torrent comes back with the next poll and a blocked one does not", code == 200 and gone == 0 and left == {H[0]: 1, H[1]: 1, H[2]: 0} and value("SELECT COUNT(*) FROM banned_hashes WHERE info_hash = ?", H[2]) == 1, (gone, left))
account("ix_helper", rights=["panel.access", "panel.index.view"])
helper = Browser(site()).member("ix_helper")
check("the button to block is there for who may block", "btn-idx-ban" in owner.page("?action=admin-index")[1] and "btn-idx-ban" not in helper.page("?action=admin-index")[1])

settings(items_per_page=40)
pages = [owner.page("?action=" + p)[1] for p in ("admin-index", "admin-whitelist")]
check("the number of rows chosen in the list is the one from Settings", all('<option value="40" selected>' in html and html.count(' selected>40') < 2 for html in pages))

script = "const P = require(" + json.dumps(os.path.join(_lib.ROOT, "tests", "_page.js")) + ");\nconst all = P.button('#idx-scrape-bulk-group [data-scrape-scope]', { scrapeScope: 'all' });\nconst shown = P.button('#idx-blk-tabs [data-allowed]', { allowed: '1' });" + """
const out = {}, row = (hash, status) => ({ info_hash: hash, name: 'Film ' + hash, magnet: 'magnet:' + hash, last_seeders: 1, last_leechers: 0, meta_status: status || 'pending' });
const list = (rows, more) => Object.assign({ rows, total: rows.length, page: 1, pages: 1, enabled: true, files: null }, more), hold = () => { let go; const wait = new Promise(r => { go = r; }); return [wait, go]; };
const status = { enabled: true, counts: {}, state: {}, counts_at: 1000000, counts_stale: true };
let items = async () => list([row('a')]), one = async (hash) => ({ item: row(hash), magnet: 'magnet:' + hash }), state = async () => status, blocked = async () => ({ success: true, on: true, rows: [], total: 0 }), scrape = null;
P.server(async (endpoint, body) => endpoint.startsWith('admin/fetch_index') ? items(endpoint) : endpoint.startsWith('admin/index_item') ? one(endpoint.split('hash=')[1]) : endpoint === 'admin/index_status' ? state()
    : endpoint.startsWith('admin/index_blocked') ? blocked(endpoint) : endpoint === 'admin/index_scrape_bulk' ? scrape(body) : {});
const lists = () => P.asked.filter(a => a[0].startsWith('admin/fetch_index')).length, body = () => P.page('idx-body').textContent, detail = () => P.page('idx-modal-body').textContent;
(async () => {
    require(process.argv[2]);
    await P.settle();
    const quiet = P.polls[1];
    out.first = [body().includes('Film a'), quiet.every()];
    // a search that takes twelve seconds, with the page's own refresh coming round meanwhile
    let [wait, go] = hold(); items = async () => { await wait; return list([row('slow')]); };
    P.page('idx-search').value = 'x'; await P.page('idx-search').fire('input'); await new Promise(r => setTimeout(r, 5));
    const before = lists();
    for (let i = 0; i < 3; i++) { P.pass(4000); await quiet.ask(); }
    out.during = lists() - before; go(); await P.settle();
    out.slow = [body().includes('Film slow'), quiet.every()];
    items = async () => list([row('quick')]); await quiet.ask(); await P.settle(); out.quick = quiet.every();
    // nothing found, a page that is not there any more, an empty index
    items = async () => list([]); P.page('idx-filter-meta').value = 'done'; await P.page('idx-filter-meta').fire('change'); await P.settle(); out.nothing = body();
    items = async () => list([]); await P.page('idx-body').querySelector('button').fire('click'); await new Promise(r => setTimeout(r, 5)); await P.settle(); out.empty = [body(), P.page('idx-search').value, P.page('idx-filter-meta').value];
    const again = async () => { await P.page('idx-search').fire('input'); await new Promise(r => setTimeout(r, 5)); await P.settle(); }, seen = [];
    items = async (e) => { const p = Number(e.match(/page=(\\d+)/)[1]); seen.push(p); return p > 2 ? list([], { page: p, pages: 2 }) : list([row('p' + p)], { page: p, pages: 2 }); };
    await again(); P.page('idx-pagination').go(3); await P.settle(); out.beyond = [seen, body().includes('Film p2')];
    out.building = []; for (const more of [{ building: true, files: 'busy' }, {}]) { items = async () => list([row('w')], more); await again(); out.building.push(P.page('idx-files-note').textContent); }
    // the window: the row opened last, and nothing after it is closed
    const waits = {}; one = (hash) => { const [w, g] = hold(); waits[hash] = g; return w.then(() => ({ item: row(hash), magnet: 'magnet:' + hash })); };
    items = async () => list([row('aa'), row('bb')]); await again();
    const open = (i) => { P.page('idx-body').children[i].fire('click'); };
    open(0); open(1); await P.settle(); waits.bb(); await P.settle(); waits.aa(); await P.settle(); out.window = detail().includes('Film bb') && !detail().includes('Film aa');
    open(0); await P.settle(); await P.page('idxModal').fire('hidden.bs.modal'); const loading = detail(); waits.aa(); await P.settle(); out.closed = detail() === loading;
    one = async () => ({ error: 'It is not in the index.' }); open(0); await P.settle(); out.gone = [detail(), P.page('idx-modal-body').querySelectorAll('button').length];
    // a refresh of everything that does not get to the end
    let calls = 0; scrape = async (b) => { calls++; return { success: true, scraped: 2000, processed: 2000, truncated: true, after: calls.toString(16).padStart(40, '0'), remaining: b.after === '' ? 5900000 : null }; };
    P.toasts.length = 0; await all.fire('click'); await P.settle(); out.part = [calls, P.toasts[0]];
    const at = P.asked.length; scrape = async (b) => ({ success: true, scraped: 1, processed: 1, truncated: false, after: 'f'.repeat(40), remaining: null }); P.toasts.length = 0; await all.fire('click'); await P.settle();
    out.rest = [P.asked[at][1].after, P.toasts[0]]; const next = P.asked.length; await all.fire('click'); await P.settle(); out.anew = P.asked[next][1].after;
    // the cards when a reading fails, and when the next one works
    const card = P.page('idx-status-card'); state = async () => ({ error: 'HTTP 503' }); await P.polls[0].ask(); const warned = !!card.querySelector('.idx-stale'); state = async () => status; await P.polls[0].ask();
    out.card = [warned, !!card.querySelector('.idx-stale'), P.page('idx-status-updated').textContent.includes('counted_old')];
    blocked = async () => ({ error: 'offline', lost: true, __status: 0 }); await shown.fire('click'); await P.settle(); const failed = P.page('idx-blk-body').textContent; blocked = async () => ({ success: true, on: true, rows: [], total: 0 }); await shown.fire('click'); await P.settle();
    out.names = [failed, P.page('idx-blk-body').textContent];
    process.stdout.write(JSON.stringify(out));
})().catch(e => { process.stdout.write(JSON.stringify(Object.assign(out, { broke: e.stack }))); });
"""
if shutil.which("node"):
    with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8") as f:
        f.write(script)
    done = subprocess.run(["node", f.name, os.path.join(_lib.ROOT, "assets", "js", "admin-index.js")], capture_output=True, text=True, encoding="utf-8")
    os.unlink(f.name)
    try:
        got = json.loads(done.stdout)
    except ValueError:
        got = {"broke": done.stderr[-900:]}
    check("the page's script ran to the end", "broke" not in got, got.get("broke"))
    check("an answer that takes twelve seconds is shown, and nothing else is asked meanwhile", got.get("during") == 0 and got.get("slow", [0])[0] is True, got.get("during"))
    check("… after it the page's own refresh waits ten times as long, and five seconds again after a quick one", got.get("first") == [True, 5000] and got.get("slow", [0, 0])[1] == 120000 and got.get("quick") == 5000, (got.get("slow"), got.get("quick")))
    check("nothing found is not an empty index, and one click clears the search", "empty_search" in got.get("nothing", "") and got.get("empty", [""])[0].startswith("js.index.empty_enabled") and got["empty"][1:] == ["", ""], (got.get("nothing"), got.get("empty")))
    check("a page that is not there any more is left for the last one", got.get("beyond") == [[1, 3, 2], True], got.get("beyond"))
    check("until the index has been gone through the list says so, beside what it says about the files, and then no more",
          "index_building" in got.get("building", [""])[0] and "files_busy" in got["building"][0] and got["building"][1] == "", got.get("building"))
    check("the window shows the row opened last, and nothing once it is closed", got.get("window") is True and got.get("closed") is True)
    check("a torrent that is not there is one sentence, with no buttons", got.get("gone") == ["It is not in the index.", 0], got.get("gone"))
    check("a refresh that stops half way says what is left", got.get("part", [0, [""]])[0] == 500 and "refreshed_part" in got["part"][1][0] and "4902000" in got["part"][1][0] and got["part"][1][1] == "info", got.get("part"))
    check("… and the same choice goes on from there, once it is done from the beginning", got.get("rest", [""])[0] == format(500, "x").rjust(40, "0") and "refreshed_sl" in got["rest"][1][0] and got.get("anew") == "", (got.get("rest"), got.get("anew")))
    check("the warning about old numbers goes when the numbers come, and the card says when they were counted", got.get("card") == [True, False, True], got.get("card"))
    check("the list of hidden names says that it could not be read", "blk_load_failed" in got.get("names", [""])[0] and "blk_none" in got["names"][1], got.get("names"))
else:
    skip("what the Index page does", "node is not here")
finish()
