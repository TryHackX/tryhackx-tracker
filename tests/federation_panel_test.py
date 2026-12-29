"""The peers and the queue of packages in Settings, and what the export's address counts.  python tests/run.py federation_panel"""
import json
import os
import shutil
import socket
import subprocess
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import urlsplit

import _lib
from _lib import ADMIN_PASS, Browser, change, check, finish, php, rows, settings, skip, value

_lib.guard()
settings(fed_enabled=1, fed_export_enabled=1, api_enabled=1, api_rate_limit_per_min=0, fed_export_max_bytes=0, fed_export_max_files=0, fed_import_mode="review", fed_import_new=1, index_max_rows=50000)
BASE = _lib.site()
owner = Browser(BASE).sign_in()

fields = {"name": "alpha", "base_url": "https://alpha.example.org", "pull_enabled": 1, "pull_files": 1}
before = value("SELECT COUNT(*) FROM api_clients")
code, answer = owner.post("admin/fed_peer_save", dict(fields, id=999, grant_inbound=1))
check("a peer that is not there any more gets no key", code == 404 and value("SELECT COUNT(*) FROM api_clients") == before, (code, answer))
code, answer = owner.post("admin/fed_peer_save", dict(fields, grant_inbound=1))
alpha, key = answer.get("id"), (answer.get("inbound") or {}).get("bearer")
code2, answer2 = owner.post("admin/fed_peer_save", dict(fields, id=alpha, grant_inbound=1))
check("a peer is added with its key, and gets no second one", code == 200 and key and code2 == 400 and value("SELECT COUNT(*) FROM api_clients") == before + 1, (code, code2, answer2))


class Moved(BaseHTTPRequestHandler):
    def do_GET(self):
        self.send_response(301)
        self.send_header("Location", "https://elsewhere.example.org/")
        self.end_headers()

    def log_message(self, *a):
        pass


moved = HTTPServer(("127.0.0.1", 0), Moved)
threading.Thread(target=moved.serve_forever, daemon=True).start()
change("UPDATE fed_peers SET base_url = ?, bearer = ? WHERE id = ?", "http://127.0.0.1:%d" % moved.server_address[1], "ab" * 8 + "." + "cd" * 32, alpha)
code, answer = owner.post("admin/fed_peer_test", {"id": alpha})
check("the test of a peer that redirects says so", answer.get("success") is False and "another address" in answer["error"], answer)

for n in (1, 2, 3):
    change("INSERT INTO fed_review (info_hash, peer_id, peer_name, name, files_count, files_json) VALUES (SHA1(?), ?, 'alpha', ?, 1, '[[\"a\",1]]')", str(n), alpha, "package %d" % n)
code, answer = owner.post("admin/fed_review", {"op": "accept", "peer": "alpha"})
check("accepting all of a peer's asks for the password", code == 403 and value("SELECT COUNT(*) FROM fed_review WHERE state = 'pending'") == 3, (code, answer))
code, answer = owner.post("admin/fed_review", {"op": "accept", "peer": "alpha", "password": ADMIN_PASS})
check("… and then says what became of them", code == 200 and (answer["tally"]["accepted"], answer["tally"]["added"], answer["tally"]["remaining"]) == (3, 3, 0) and answer["counts"]["pending"] == 0, answer)
check("what was accepted is in the public search at once", value("SELECT COUNT(*) FROM index_catalog WHERE name LIKE 'package %'") == 3)
change("UPDATE fed_peers SET rows_imported = 3")
code, _ = owner.post("admin/fed_purge", {"id": alpha, "after": ""})
check("an undo asks for the password too", code == 403 and value("SELECT pull_enabled FROM fed_peers WHERE id = ?", alpha) == 1, code)
code, answer = owner.post("admin/fed_purge", {"id": alpha, "after": "", "password": ADMIN_PASS})
check("it stops the pull and takes back what the peer gave, the files and the place in the search with it", code == 200 and (answer["done"], answer["next"], answer["pct"]) == (3, None, 100)
      and value("SELECT pull_enabled + rows_imported FROM fed_peers WHERE id = ?", alpha) == 0 and value("SELECT COUNT(*) FROM index_files") == 0 and value("SELECT COUNT(*) FROM index_catalog") == 0, (code, answer))
check("it is in the log once", value("SELECT COUNT(*) FROM audit_log WHERE action = 'fed.purge' AND ok = 1") == 1)
check("nonsense is refused", [owner.post("admin/fed_purge", {"password": ADMIN_PASS, **bad})[0] for bad in ({"id": 0, "after": ""}, {"id": alpha, "after": "zz"})] == [400, 400])

change("DELETE FROM index_hashes")
change("INSERT INTO index_hashes (info_hash, name, first_seen, last_seen, meta_status, meta_fetched_at, files_count) SELECT SHA1(seq), CONCAT('t ', seq), NOW(), NOW(), 'done', NOW() - INTERVAL 1 HOUR, 100 FROM seq_1_to_2000")
change("INSERT INTO index_files (info_hash, path, size) SELECT info_hash, CONCAT(seq, REPEAT('x', 200)), 5 FROM index_hashes, seq_1_to_100")
client = value("SELECT api_client_id FROM fed_peers WHERE id = ?", alpha)
at = urlsplit(BASE)
body = json.dumps({"since": 0, "format": "ndjson"})
with socket.create_connection((at.hostname, at.port), timeout=30) as wire:
    wire.sendall(("POST %sapi.php?endpoint=v1/federation/export HTTP/1.0\r\nHost: %s\r\nAuthorization: Bearer %s\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n%s"
                  % (at.path, at.netloc, key, len(body), body)).encode())
    got = 0
    while got < 1000000:
        got += len(wire.recv(65536))
for _ in range(50):
    charged = value("SELECT rl_day_bytes FROM api_clients WHERE id = ?", client)
    if charged:
        break
    time.sleep(0.2)
check("a transfer that is broken off counts for the day's limit", charged >= 900000, (got, charged))
whole = Browser(BASE).call("v1/federation/export", "POST", {"since": 0, "limit": 5}, {"Authorization": "Bearer " + key})
check("one that comes whole counts once", whole[0] == 200 and len(whole[1]["rows"]) == 5 and 100000 < value("SELECT rl_day_bytes FROM api_clients WHERE id = ?", client) - charged < 200000)

script = "const P = require(" + json.dumps(os.path.join(_lib.ROOT, "tests", "_page.js")) + ");\n" + """
const out = {}, body = P.page('fed-peers-body'), alerts = () => P.page('fp-alert').textContent, all = (box, tag) => box.querySelectorAll(tag);
const press = async (word, box = body) => { const b = all(box, 'button').find(x => x.textContent.startsWith(word)); await b.fire('click'); await P.settle(); };
const peer = (more) => Object.assign({ id: 7, name: 'alpha', base_url: 'https://a.example.org', pull_enabled: 1, pull_files: 1, has_bearer: true, api_client_id: 3, client_key_id: 'k', client_enabled: 1, last_pull_at: null, rows_imported: 0, last_status: '' }, more);
const mode = Object.assign(new P.El('select'), { value: 'fill' }), real = document.querySelector; document.querySelector = (sel) => sel === '[name="fed_import_mode"]' ? mode : real(sel);
let peers = [], queue = [], sent = [], steps = [], tallies = [], refuse = null;
P.server(async (endpoint, data) => { if (data) sent.push([endpoint, data]); if (refuse && data && data.op !== 'list') return { error: refuse };
    if (endpoint === 'admin/fetch_fed_peers') return { peers }; if (endpoint === 'admin/fed_purge') return Object.assign({ success: true }, steps.shift());
    if (endpoint === 'admin/fed_review') return data.op === 'list' ? { success: true, rows: queue, counts: { pending: queue.length, rejected: 0, bytes: 5000 } } : data.op === 'accept' ? { success: true, tally: tallies.shift() } : { success: true, message: 'done' };
    return { success: true }; });
const status = async (words) => { peers = [peer({ last_status: typeof words === 'string' ? words : JSON.stringify(words) })]; await P.page('fp-add').fire('click'); await P.settle(); return body.querySelector('.fed-run').textContent; };
(async () => {
    peers = [peer({ last_status: '' })]; require(process.argv[2]); await P.settle();
    out.card = P.page('fed-review-card').classList.contains('d-hidden');
    out.runs = [await status({ s: 'ok', why: '', pages: 2, filled: 5, skipped: 3 }), await status({ s: 'http', why: '502' }), await status('ok: +5 filled, +0 new'), await status({ s: 'brand_new' }), await status('')];
    sent = []; await press('js.fed.from_start'); out.start = [sent[0][1].from_start, sent[0][1].name, alerts().includes('from_start_done')];
    // nothing came from this peer: one question
    sent = []; await press('js.common.delete'); out.plain = [alerts().includes('delete_gave'), all(P.page('fp-alert'), 'button').length, sent.length]; await press('js.common.cancel', P.page('fp-alert')); out.kept = [sent.length, alerts()];
    // much came: undone first, in steps, then deleted
    peers = [peer({ rows_imported: 900 })]; await P.page('fp-add').fire('click'); await P.settle();
    steps = [{ done: 500, next: 'a'.repeat(40), pct: 62 }, { done: 400, next: null, pct: 100 }]; sent = []; await press('js.common.delete'); out.asked = alerts().includes('delete_gave');
    await press('js.fed.delete_undo', P.page('fp-alert')); out.undone = sent.filter(s => s[1].op !== 'list').map(([e, d]) => [e, d.after === undefined ? null : d.after.slice(0, 2)]);
    refuse = 'wrong password'; sent = []; await press('js.common.delete'); await press('js.fed.delete_undo', P.page('fp-alert')); out.refused = [sent.length, sent[0][0], alerts()]; refuse = null;
    // the queue
    queue = [{ id: 11, name: '<b>x</b>', info_hash: 'a', total_size: 5, files_count: 2, files_truncated: 2, peer_name: 'alpha', origin_at: null }, { id: 12, name: null, info_hash: 'b', total_size: null, files_count: 0, files_truncated: 1, peer_name: 'alpha', origin_at: null }];
    await P.page('fr-refresh').fire('click'); await P.settle(); const rows = P.page('fed-review-body'); out.queue = [P.page('fed-review-card').classList.contains('d-hidden'), rows.textContent.includes('<b>x</b>'), rows.textContent.includes('list_gone'), rows.textContent.includes('list_capped'), P.page('fr-size').textContent.includes('5000')];
    const box = all(rows, 'input')[1]; box.checked = true; await box.fire('change'); out.pick = P.page('fr-accept-sel').disabled; sent = []; await P.page('fr-reject-sel').fire('click'); await P.settle(); out.rejected = sent[0];
    P.page('fr-peer').value = 'alpha'; const got = (more) => Object.assign({ accepted: 200, added: 1, known: 0, gone: 0, full: 0, files: 10, remaining: 0 }, more);
    tallies = [got({ remaining: 300 }), got({ remaining: 100 }), got({ known: 2 })]; sent = []; await P.page('fr-accept-peer').fire('click'); await P.settle(); await P.settle();
    out.many = [sent.filter(s => s[1].op === 'accept').length, P.page('fr-alert').textContent];
    tallies = [got({ full: 5, remaining: 5 }), got()]; sent = []; await P.page('fr-accept-peer').fire('click'); await P.settle(); await P.settle(); out.full = [sent.filter(s => s[1].op === 'accept').length, P.page('fr-alert').textContent];
    process.stdout.write(JSON.stringify(out));
})().catch(e => { process.stdout.write(JSON.stringify(Object.assign(out, { broke: e.stack }))); });
"""
if shutil.which("node"):
    with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8") as f:
        f.write(script)
    done = subprocess.run(["node", f.name, os.path.join(_lib.ROOT, "assets", "js", "admin-federation.js")], capture_output=True, text=True, encoding="utf-8")
    os.unlink(f.name)
    try:
        got = json.loads(done.stdout)
    except ValueError:
        got = {"broke": (done.stderr + done.stdout)[-900:]}
    check("the script ran to the end", "broke" not in got, got.get("broke"))
    runs = got.get("runs") or [""] * 5
    check("the last run is told in words, with its numbers", runs[0].startswith("js.fed.run_ok") and "n_filled" in runs[0] and "n_skipped" in runs[0] and "n_full" not in runs[0] and "502" in runs[1], runs)
    check("what older or newer programs wrote is shown as it is", runs[2:] == ["ok: +5 filled, +0 new", '{"s":"brand_new"}', "—"], runs[2:])
    check("a peer can be read again from its first torrent", got.get("start") == [1, "alpha", True], got.get("start"))
    check("deleting asks, and does nothing until it is answered", got.get("plain") == [False, 2, 0] and got.get("kept") == [0, ""], (got.get("plain"), got.get("kept")))
    check("deleting a peer that gave much offers to undo it first, in as many steps as it takes", got.get("asked") is True and got.get("undone") == [["admin/fed_purge", ""], ["admin/fed_purge", "aa"], ["admin/fed_peer_delete", None]], got.get("undone"))
    check("a peer is not deleted when the undo was refused", got.get("refused") == [1, "admin/fed_purge", "wrong password"], got.get("refused"))
    check("the queue shows names as text, what became of the lists and the room it takes", got.get("card") is True and got.get("queue") == [False, True, True, True, True], (got.get("card"), got.get("queue")))
    check("picked rows are decided about together", got.get("pick") is False and got.get("rejected") == ["admin/fed_review", {"op": "reject", "ids": [12], "peer": "", "password": ""}], got.get("rejected"))
    many = got.get("many") or [0, ""]
    check("accepting everything goes on until nothing waits, and adds up", many[0] == 3 and '"n":"600"' in many[1] and "got_known" in many[1] and "got_left" not in many[1], many)
    full = got.get("full") or [0, ""]
    check("… and stops when the index is full", full[0] == 1 and "got_full" in full[1] and '"n":"5"' in full[1], full)
else:
    skip("what Settings does with the peers", "node is not here")

code, answer = owner.post("admin/fed_peer_delete", {"id": alpha})
gone = [value("SELECT COUNT(*) FROM fed_peers WHERE id = ?", alpha), owner.post("admin/fed_peer_delete", {"id": alpha})[0]]
check("a peer is deleted once, and the log has its name", code == 200 and gone == [0, 404] and value("SELECT target_id FROM audit_log WHERE action LIKE 'fed%' AND ok = 1 ORDER BY id DESC LIMIT 1") == "alpha", (code, answer, gone))
finish()
