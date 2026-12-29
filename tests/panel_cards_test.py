"""The skeleton every card of the Traffic page stands on: whose answer counts, what a silence looks like, who may paint, and what a change of the server asks for. A made-up page, no server.  python tests/run.py panel_cards"""
import json
import os
import shutil
import subprocess
import tempfile

import _lib
from _lib import check, finish, skip

SCRIPT = "const P = require(" + json.dumps(os.path.join(_lib.ROOT, "tests", "_page.js")) + ");\n" + """
const wait = P.timers(), out = {}, box = P.page('body'), notes = P.page('notes');
let waiting = [], drawn = [], editing = false, passwords = [], sent = [], reply = { success: true };
Object.assign(AdminCommon, {
    quietly: (ask) => ask(),
    busyWith: async (btn, words, run) => { btn.busy = words; try { return await run(); } finally { btn.busy = null; } },
    withPassword: async (title, why, send) => { for (;;) { const word = passwords.shift(); if (word === undefined) return null; const r = await send(word); if (r.__status !== 403) return r; } },
    confirmAction: async (title, text) => { sent.push(['asked', text]); return text !== 'no'; },
});
P.server(async (endpoint, body) => { sent.push([endpoint, body]); return reply; });
require(process.argv[2]);
const { statusCard, operation, note } = AdminCards;
const card = statusCard({ body: box, notes, every: 15000, second: 4000, ask: (fresh) => new Promise((go) => { waiting.push([go, fresh]); }), take(r) { this.last = r.n; }, draw() { drawn.push(this.last); }, editing: () => editing });
const answer = async (i, r) => { waiting[i][0](Object.assign({ ok: true }, r)); await wait(0); }, words = () => box.textContent, asks = () => waiting.length;
(async () => {
    card.start(); await wait(0); out.first = asks();
    await wait(15100); out.silent = [words().includes('status_timeout'), box.querySelectorAll('button').length];
    await answer(0, { n: 1 }); out.late = drawn.slice();
    // one question at a time, and not sooner than the gap
    P.polls[0].ask(); await wait(0); const one = asks(); P.polls[0].ask(); await wait(0); out.single = [one, asks()];
    await answer(asks() - 1, { n: 2 }); P.polls[0].ask(); await wait(0); const soon = asks(); await wait(2600); P.polls[0].ask(); await wait(0); out.gap = [soon, asks()];
    // asked before the change, answered after it
    const old = asks() - 1; card.again(); await wait(0); await answer(old, { n: 'before' }); const stale = drawn.slice(-1)[0]; await answer(old + 1, { n: 'after' }); out.change = [stale, drawn.slice(-1)[0]];
    // a fault, the way out of it, and the notes that went with it
    notes.textContent = 'advice'; await wait(3000); P.polls[0].ask(); await wait(0); await answer(asks() - 1, { ok: false, error: 'the helper is gone' }); out.fault = [words(), notes.textContent, box.querySelectorAll('button').length];
    editing = true; const before = asks(); box.querySelectorAll('button')[0].onclick(); await wait(0); out.retry = asks() - before; await answer(asks() - 1, { n: 'back' }); out.back = drawn.slice(-1)[0];
    await wait(3000); P.polls[0].ask(); await wait(0); await answer(asks() - 1, { n: 'typed over' }); out.editing = drawn.slice(-1)[0]; editing = false;
    out.off = await (async () => { await wait(3000); P.polls[0].ask(); await wait(0); await answer(asks() - 1, { ok: false, enabled: false }); return words().includes('helper_off'); })();
    const looks = []; statusCard({ body: P.page('two'), second: 4000, ask: async (fresh) => { looks.push(fresh); return { ok: true }; }, take() {}, draw() {} }).start(); await wait(4100); out.second = looks;
    // a change of the server
    let again = 0; const button = P.button('x', {}), o = (more) => operation(Object.assign({ endpoint: 'admin/x', body: { op: 'go' }, title: 'T', card: { again() { again++; } }, btn: button, working: 'Restarting' }, more));
    sent = []; passwords = ['right']; await o({ sure: 'really?' }); out.done = [sent, again, P.toasts.slice(-1)[0][1]];
    sent = []; passwords = ['right']; await o({ sure: 'no' }); out.refused = [sent.length, again]; sent = []; passwords = []; await o({}); out.nopass = [sent.length, again];
    reply = { success: false, error: 'the disk is full' }; passwords = ['right']; await o({}); out.failed = [P.toasts.slice(-1)[0], again];
    reply = { success: true, message: 'x' }; passwords = ['right']; await o({ said: () => ['three keys', 'warning'] }); out.said = P.toasts.slice(-1)[0];
    out.levels = ['bad', 'warn', 'info', 'ok', undefined].map((l) => note(l, 'w').className);
    process.stdout.write(JSON.stringify(out));
})().catch((e) => process.stdout.write(JSON.stringify(Object.assign(out, { broke: e.stack }))));
"""
if shutil.which("node") is None:
    skip("the skeleton of the cards", "no node here")
    finish()


def run(script, *files):
    with tempfile.NamedTemporaryFile("w", suffix=".js", delete=False, encoding="utf-8") as f:
        f.write(script)
    done = subprocess.run(["node", f.name, *(os.path.join(_lib.ROOT, "assets", "js", x) for x in files)], capture_output=True, text=True, encoding="utf-8")
    os.unlink(f.name)
    return json.loads(done.stdout) if done.stdout.startswith("{") else {"broke": (done.stderr or done.stdout)[-900:]}


got = run(SCRIPT, "admin-cards.js")
check("the script ran to the end", "broke" not in got, got.get("broke"))
check("a card asks at once, and after fifteen seconds of silence says so with a button to try again", got.get("first") == 1 and got.get("silent") == [True, 1], (got.get("first"), got.get("silent")))
check("… and still shows the answer that comes late", got.get("late") == [1], got.get("late"))
check("one question at a time, and none sooner than two and a half seconds after the last", got.get("single") == [2, 2] and got.get("gap") == [2, 3], (got.get("single"), got.get("gap")))
check("an answer to what was asked before a change is not shown after it", got.get("change") == [2, "after"], got.get("change"))
check("a fault empties the notes and gives a way out", "the helper is gone" in (got.get("fault") or [""])[0] and got["fault"][1:] == ["", 1], got.get("fault"))
check("… which asks again and paints even over a form, for there is none any more", got.get("retry") == 1 and got.get("back") == "back", (got.get("retry"), got.get("back")))
check("a form somebody is filling in is not painted over", got.get("editing") == "back", got.get("editing"))
check("a helper that is switched off is said to be", got.get("off") is True)
check("a number made of two readings gets its second one soon", got.get("second") == [False, True], got.get("second"))
check("a change asks, takes the password, sends it with what it changes, and reads the card again", got.get("done") == [[["asked", "really?"], ["admin/x", {"op": "go", "password": "right"}]], 1, "success"], got.get("done"))
check("… and sends nothing without a yes or a password", got.get("refused") == [1, 1] and got.get("nopass") == [0, 1], (got.get("refused"), got.get("nopass")))
check("… says why it failed, and reads the card again then too", got.get("failed") == [["the disk is full", "danger"], 2], got.get("failed"))
check("… and may say it in its own words", got.get("said") == ["three keys", "warning"], got.get("said"))
check("a note has one of three looks", got.get("levels") == ["nl-note nl-note-" + x for x in ("bad", "warn", "info", "info", "info")], got.get("levels"))

got = run("const P = require(" + json.dumps(os.path.join(_lib.ROOT, "tests", "_page.js")) + ");\n" + """
const out = {}, field = P.page('net-pps-input'), rail = P.page('net-pps-range'), other = P.page('net-epps-input');
Object.assign(P.page('net-card').dataset, { min: '1000', max: '1000000', pps: '60000' });
require(process.argv[2]); require(process.argv[3]);
const said = (more) => Object.assign({ configured: { ceiling: 0 }, firewall: { egress: { table: true, pps: 50000 } }, live: { pps: { in_passed: 20000 }, epps: { passed_good: 40000 } } }, more);
const type = async (box, words) => { document.activeElement = box; box.value = words; await box.fire('input'); };
const press = async (key) => { for (const one of rail.handlers.keydown) await one.run({ key, preventDefault() {} }); return NetLimits.inbound(); };
(async () => {
    out.start = [field.value, NetLimits.inbound()];
    NetLimits.show(said()); out.outbound = [other.value, NetLimits.outbound()];
    await type(field, '77'); NetLimits.show(said()); out.typing = [field.value, NetLimits.inbound()];
    await type(field, '77000'); NetLimits.show(said()); out.typed = [field.value, NetLimits.inbound()];
    document.activeElement = null; NetLimits.show(said({ configured: { ceiling: 70000 } })); out.ceiling = [field.value, NetLimits.inbound()];
    NetLimits.show(said()); await type(field, '9000000'); await field.fire('change'); out.most = [field.value, NetLimits.inbound()];
    out.keys = [await press('Home'), await press('ArrowRight'), await press('End'), await press('ArrowLeft'), await press('PageDown')];
    await type(field, '10000'); out.steps = [await press('ArrowLeft'), await press('ArrowRight'), await press('ArrowRight')];
    await type(other, '45000'); out.risk = P.page('net-epps-range').classList.contains('nl-in-caution');
    await type(other, '30000'); out.danger = P.page('net-epps-range').classList.contains('nl-in-danger');
    NetLimits.show(said({ firewall: { egress: { table: false } } })); out.off = [other.disabled, field.disabled];
    // while packets are lost outside the machine, and with a list of what is banned, the advice to raise a limit is wrong
    const words = (id) => P.page(id).textContent, zones = () => String(rail.style['--nl-zones'] || ''), lossy = { outside_loss: { guard: true } }, rec = { samples: 9, suggested: 60000, peak: 30000, parts: [], text: 'x' };
    await type(field, '10000'); NetLimits.show(said({ recommend: rec })); out.low = [words('net-advice').includes('advice_cutting'), zones().includes('255,82,82')];
    NetLimits.show(said({ recommend: rec, ...lossy })); out.lossLow = [words('net-advice').includes('advice_cutting'), zones().includes('255,82,82')];
    await type(field, '25000'); NetLimits.show(said({ recommend: rec, ...lossy })); out.lossHigh = words('net-advice').includes('advice_loss_above');
    const press2 = async () => { await P.page('btn-net-esuggest').fire('click'); return P.toasts.slice(-1)[0][0].split(' ')[0]; };
    await type(other, '30000'); NetLimits.show(said()); out.plain = [words('net-eadvice').includes('egress_too_low'), await press2()]; await type(other, '30000');
    NetLimits.show(said(lossy)); out.loss = [words('net-eadvice').includes('egress_loss'), words('net-eadvice').includes('egress_too_low'), P.page('net-epps-range').classList.contains('nl-in-danger'), await press2()];
    NetLimits.show(said({ configured: { ceiling: 0, tracker_mode: 'blacklist' } })); out.banned = [words('net-eadvice').includes('egress_blacklist'), words('net-eadvice').includes('egress_too_low'), P.page('net-epps-range').classList.contains('nl-in-danger'), await press2()];
    process.stdout.write(JSON.stringify(out));
})().catch((e) => process.stdout.write(JSON.stringify(Object.assign(out, { broke: e.stack }))));
""", "admin-cards.js", "admin-net-limits.js")
check("the limit's script ran to the end", "broke" not in got, got.get("broke"))
check("both sliders begin at the value in force", got.get("start") == [60000, 60000] and got.get("outbound") == [50000, 50000], (got.get("start"), got.get("outbound")))
check("an answer that comes while somebody types leaves the field alone", got.get("typing") == ["77", 1000] and got.get("typed") == ["77000", 77000], (got.get("typing"), got.get("typed")))
check("the slider goes no further than \"Never more than\"", got.get("ceiling") == [70000, 70000], got.get("ceiling"))
check("… nor past the end of its scale", got.get("most") == [1000000, 1000000], got.get("most"))
check("the keys move it by a step that fits the number, and to both ends", got.get("keys") == [1000, 1500, 1000000, 995000, 895000] and got.get("steps") == [9500, 10000, 11000], (got.get("keys"), got.get("steps")))
check("a value under the traffic is red, one close above it amber", got.get("danger") is True and got.get("risk") is True, (got.get("danger"), got.get("risk")))
check("a limit under what gets through is red and said to cut into it", got.get("low") == [True, True], got.get("low"))
check("… but not while packets are lost outside: then a limit above it is what is wrong", got.get("lossLow") == [False, False] and got.get("lossHigh") is True, (got.get("lossLow"), got.get("lossHigh")))
check("a budget under what is sent is said to be too low, and a better one is offered", got.get("plain") == [True, "js.net.toast_egress_suggested"], got.get("plain"))
check("… but not while packets are lost outside, nor in blacklist mode: each says why instead", got.get("loss") == [True, False, False, "js.net.toast_egress_loss"] and got.get("banned") == [True, False, False, "js.net.toast_egress_blacklist"], (got.get("loss"), got.get("banned")))
check("without a rule for what goes out its slider is off, the other stays", got.get("off") == [True, None] or got.get("off") == [True, False], got.get("off"))
finish()
