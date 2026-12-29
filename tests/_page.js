// A page small enough for a script of the panel to run in: elements that remember what was put into them, a clock the test moves and a server it plays.
class El {
    constructor(tag) {
        this.tagName = tag; this.children = []; this.handlers = {}; this.dataset = {}; this.style = { setProperty(k, v) { this[k] = v; }, removeProperty(k) { delete this[k]; } }; this.value = ''; this.text = ''; this.id = '';
        const on = new Set();
        this.classList = { add: (...c) => c.forEach(x => on.add(x)), remove: (...c) => c.forEach(x => on.delete(x)), contains: (c) => on.has(c),
            toggle: (c, yes) => ((yes === undefined ? !on.has(c) : yes) ? on.add(c) : on.delete(c)) };
    }
    get textContent() { return this.text + this.children.map(c => (c instanceof El ? c.textContent : String(c))).join(''); }
    set textContent(v) { this.text = String(v); this.children = []; }
    append(...what) { what.flat().filter(x => x != null).forEach(x => { this.children.push(x); if (x instanceof El) x.parent = this; }); }
    appendChild(one) { this.append(one); return one; }
    replaceChildren(...what) { this.text = ''; this.children = []; this.append(...what); }
    remove() { if (this.parent) this.parent.children = this.parent.children.filter(x => x !== this); }
    setAttribute(k, v) { this[k] = v; }
    getAttribute(k) { return this[k] ?? null; }
    scrollIntoView() {}
    closest() { return null; }
    addEventListener(what, run, how) { (this.handlers[what] ??= []).push({ run, once: !!(how && how.once) }); }
    async fire(what) {
        const all = this.handlers[what] || [];
        this.handlers[what] = all.filter(one => !one.once);
        for (const one of all) await one.run({ target: this, currentTarget: this, key: '', preventDefault() {}, stopPropagation() {} });
    }
    dispatchEvent(e) { this.fire(e.type); }
    all() { return this.children.filter(c => c instanceof El).flatMap(c => [c, ...c.all()]); }
    querySelectorAll(sel) { return this.all().filter(c => (sel[0] === '#' ? c.id === sel.slice(1) : sel[0] === '.' ? String(c.className || '').split(' ').includes(sel.slice(1)) : c.tagName === sel)); }
    querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
    get childNodes() { return this.children; }
}
const byId = {}, groups = {}, toasts = [], polls = [], asked = [];
let clock = 1e12, answer = async () => ({ error: 'nobody answers' });
const RealDate = Date;
globalThis.Date = class extends RealDate { constructor(...a) { super(...(a.length ? a : [clock])); } static now() { return clock; } };
globalThis.window = globalThis;
globalThis.location = { search: '', href: '' };
globalThis.localStorage = { getItem: () => null, setItem() {} };
globalThis.bootstrap = { Modal: { getOrCreateInstance: (box) => ({ show() {}, hide() { box.fire('hidden.bs.modal'); } }) } };
globalThis.t = Object.assign((k) => k, { key: (k, v) => k + (v && Object.keys(v).length ? ' ' + JSON.stringify(v) : ''), html: (k) => k, num: (n) => String(n), dec: (n, places) => Number(n).toFixed(places), child: (x) => x, find: (x) => x, has: () => true });
globalThis.document = Object.assign(new El('document'), { readyState: 'complete', hidden: false, body: Object.assign(new El('body'), { dataset: { canBan: '1' } }), activeElement: null, createElement: (tag) => new El(tag),
    getElementById: (id) => (byId[id] ??= Object.assign(new El('div'), { id })),
    querySelector: (sel) => { const [, id, rest] = sel.match(/^#([\w-]+) (.+)$/) || []; return id ? document.getElementById(id).querySelector(rest) : null; },
    querySelectorAll: (sel) => groups[sel] || [] });
/** From here on the page's timers go by the test's clock too: wait(ms) lets that much time pass and does what falls due. */
const timers = () => {
    const due = [], real = { set: globalThis.setImmediate };
    let last = 0;
    const settle = async () => { for (let i = 0; i < 12; i++) await new Promise(r => real.set(r)); };
    globalThis.setTimeout = (run, ms = 0) => { due.push({ id: ++last, at: clock + ms, run }); return last; };
    globalThis.setInterval = (run, ms) => { due.push({ id: ++last, at: clock + ms, run, every: ms }); return last; };
    globalThis.clearTimeout = globalThis.clearInterval = (id) => { const i = due.findIndex(one => one.id === id); if (i >= 0) due.splice(i, 1); };
    globalThis.requestAnimationFrame = (run) => globalThis.setTimeout(() => run(clock), 1000);
    Object.defineProperty(globalThis, 'performance', { value: { now: () => clock }, configurable: true });
    return async (ms) => {
        const end = clock + ms;
        await settle();
        for (;;) {
            const next = due.filter(one => one.at <= end).sort((a, b) => a.at - b.at)[0];
            if (!next) break;
            clock = Math.max(clock, next.at);
            if (next.every) next.at += next.every; else due.splice(due.indexOf(next), 1);
            next.run();
            await settle();
        }
        clock = end;
    };
};
const el = (tag, attrs, kids) => { const n = new El(tag); Object.entries(attrs || {}).forEach(([k, v]) => { if (k === 'text') n.textContent = v; else n[k] = v; }); n.append(kids ?? []); return n; };
const tag = (name, cls, text) => el(name, { className: cls || '', ...(text == null ? {} : { text }) }), glyph = (cls) => tag('i', 'bi ' + cls);
const debounce = (run, ms) => { let timer = 0; return (...a) => { clearTimeout(timer); timer = setTimeout(() => run(...a), ms); }; };
globalThis.Dom = { el, tag, glyph, debounce, rich: (html, cls, name) => tag(name || 'div', cls, html) };
globalThis.Charts = { time: String, tick: String, number: String, axis: (more) => Object.assign({}, more), points: {} };
globalThis.AdminCommon = { DEBOUNCE: { search: 0, sort: 0 }, el, debounce, badge: (text, cls) => el('span', { className: cls || '' }, text), kv: (label, what) => el('div', {}, [el('div', {}, label), el('div', {}, what)]),
    iconBtn: (icon, title, cls, onclick) => el('button', { className: cls, title, onclick }, glyph(icon)), stateRow: (span, words) => el('tr', {}, words), rangeOf: () => ({}), contentBlock: () => el('div'), wholeList() {}, esc: String, fmtBytes: String, fmtDate: String, fmtAgo: String, snapIcons() {}, flashTip() {}, busyDot() {}, copyToClipboard() {}, animatedClear() {}, bindSearchClear() {},
    apiCall: async (endpoint, method, body) => { asked.push([endpoint, body]); return answer(endpoint, body); }, showToast: (text, kind) => toasts.push([[].concat(text).join(''), kind]), confirmAction: async () => true,
    busyWith: async (btn, words, run) => { btn.disabled = true; try { return await run(); } finally { btn.disabled = false; } },
    promptModal: async () => '', promptPassword: async () => 'the password', emptyState: (words) => el('div', {}, words), makeSortStack: () => ({ bindHeaders() {} }), renderPagination: (box, o) => { box.go = o.onPage; }, hashFromUrl: () => null, bindHashModal: () => ({ show() {} }), resizableDialog() {}, buildFileTree: () => new El('div'),
    poll: (ask, every) => { polls.push({ ask, every: () => (typeof every === 'function' ? every() : every) }); return () => {}; } };
module.exports = { El, byId, groups, toasts, polls, asked, timers, page: (id) => document.getElementById(id), button: (sel, dataset) => { const b = Object.assign(new El('button'), { dataset }); (groups[sel] ??= []).push(b); return b; },
    pass: (ms) => { clock += ms; }, server: (run) => { answer = run; }, settle: async () => { for (let i = 0; i < 20; i++) await new Promise(r => setImmediate(r)); } };
