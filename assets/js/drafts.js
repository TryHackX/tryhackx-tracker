(function () {
    'use strict';
    const STORE = 'thx-drafts', LONG = 'thx-drafts-long', KEEP = 20, KEEP_PANEL = 60;
    const account = document.querySelector('meta[name="account"]');
    const who = account ? account.content : null;
    const kept = new Map(), keyOf = new WeakMap(), from = new WeakMap();
    let typed = new WeakSet();

    if (who !== null) {
        try {
            const was = JSON.parse(sessionStorage.getItem(STORE) || '{}');
            if (was.who === who) Object.entries(was.kept || {}).forEach(([k, v]) => kept.set(k, v));
            else sessionStorage.removeItem(STORE);
        } catch (e) { }
    }
    try { Object.entries(JSON.parse(localStorage.getItem(LONG) || '{}')).forEach(([k, v]) => kept.set(k, v)); } catch (e) { }

    function store() {
        const newest = [...kept].sort((a, b) => b[1].at - a[1].at), most = who === null ? KEEP_PANEL : KEEP;
        newest.splice(most).forEach(([k]) => kept.delete(k));
        try {
            if (who !== null) sessionStorage.setItem(STORE, JSON.stringify({ who, kept: Object.fromEntries(newest.filter(([, v]) => !v.long)) }));
            const long = newest.filter(([, v]) => v.long);
            if (long.length) localStorage.setItem(LONG, JSON.stringify(Object.fromEntries(long))); else localStorage.removeItem(LONG);
        } catch (e) { }
    }
    document.addEventListener('click', (e) => {
        if (!e.target.closest || !e.target.closest('#btn-logout, #account-logout')) return;
        kept.clear();
        store();
    }, true);
    function drop(key) { if (kept.delete(key)) store(); }

    const begin = (field) => { from.set(field, field.value); typed.delete(field); };

    function bind(field, key, opts) {
        const o = opts || {}, first = o.from || '', was = kept.get(key) || null;
        keyOf.set(field, key);
        if (was) {
            field.value = was.text;
            if (o.format && was.format && [...(o.format.options || [])].some((x) => x.value === was.format)) {
                o.format.value = was.format;
                o.format.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }
        begin(field);
        const more = was ? was.more : o.more;
        const save = () => {
            if (field.value.trim() === '' || field.value === first) { drop(key); return; }
            kept.set(key, { text: field.value, format: o.format ? o.format.value : '', more, long: o.long ? 1 : 0, at: Date.now() });
            store();
        };
        field.addEventListener('input', save);
        if (o.format) o.format.addEventListener('change', () => { if (kept.has(key)) save(); });
        if (was) { field.dispatchEvent(new Event('input', { bubbles: true })); begin(field); }
        return was;
    }

    function sent(field, text) {
        const now = field.value.trimStart(), part = String(text).trim();
        const rest = now.trim() === part ? '' : (part !== '' && now.startsWith(part) ? now.slice(part.length).trimStart() : field.value);
        if (rest !== field.value) field.value = rest;
        from.set(field, '');
        field.dispatchEvent(new Event('input', { bubbles: true }));
        return rest === '';
    }

    document.addEventListener('beforeinput', (e) => {
        const f = e.target;
        if (!f || !('value' in f) || typed.has(f)) return;
        if (!from.has(f)) from.set(f, f.value);
        typed.add(f);
    }, true);
    document.addEventListener('input', (e) => {
        const f = e.target;
        if (!f || !('value' in f) || typed.has(f)) return;
        if (from.has(f)) typed.add(f); else from.set(f, f.value);
    }, true);
    const switched = new WeakSet();
    document.addEventListener('change', (e) => {
        const box = e.isTrusted && e.target.closest ? e.target.closest('[data-draft="all"]') : null;
        if (box && e.target.matches('select, input[type="checkbox"], input[type="radio"]')) switched.add(box);
    }, true);

    const unsent = (box) => [...box.querySelectorAll('textarea, input[type="text"], input[type="url"], input:not([type])')].filter((f) =>
        typed.has(f) && !f.readOnly && !f.disabled && f.getClientRects().length > 0 && !f.closest('[data-draft="off"]')
        && f.value.trim() !== String(from.get(f) || '').trim());

    function ask(box, close) {
        const open = box.querySelector('.draft-ask');
        if (open) { open.querySelector('.draft-keep').click(); return; }
        const fields = unsent(box);
        if (!fields.length && !switched.has(box)) { close(); return; }
        const back = document.activeElement && box.contains(document.activeElement) ? document.activeElement : fields[0];
        const button = (cls, word) => Dom.el('button', { type: 'button', className: 'btn btn-small btn-sm btn-secondary ' + cls, text: t.key(word) });
        const keep = button('draft-keep', fields.length ? 'js.drafts.keep' : 'js.drafts.keep_changes'), lose = button('draft-lose', 'js.drafts.lose');
        const bar = Dom.el('div', { className: 'draft-ask', role: 'group', 'aria-labelledby': 'draft-ask-q' },
            [Dom.el('span', { className: 'draft-ask-q', id: 'draft-ask-q', text: t.key(fields.length ? 'js.drafts.ask' : 'js.drafts.ask_changes') }), lose, keep]);
        keep.addEventListener('click', () => { bar.remove(); if (back && back.isConnected) back.focus(); });
        lose.addEventListener('click', () => {
            bar.remove();
            fields.forEach((f) => { if (keyOf.has(f)) drop(keyOf.get(f)); typed.delete(f); from.delete(f); });
            switched.delete(box);
            close();
        });
        (box.querySelector('.modal-content, .files-box') || box).appendChild(bar);
        keep.focus();
    }

    function leaving(test) {
        window.addEventListener('beforeunload', (e) => { if (test()) { e.preventDefault(); e.returnValue = ''; } });
    }

    // Bootstrap says that a window is closing, not who closes it: a send that went through closes it from a script.
    let byHand = false;
    const hand = () => { byHand = true; setTimeout(() => { byHand = false; }, 0); };
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') hand(); }, true);
    document.addEventListener('click', (e) => { if (e.target.closest && (e.target.closest('[data-bs-dismiss="modal"]') || e.target.matches('.modal'))) hand(); }, true);
    document.addEventListener('hide.bs.modal', (e) => {
        const box = e.target;
        if (!byHand || box.dataset.draft === 'off' || (!unsent(box).length && !switched.has(box) && !box.querySelector('.draft-ask'))) return;
        e.preventDefault();
        ask(box, () => window.bootstrap.Modal.getOrCreateInstance(box).hide());
    });
    document.addEventListener('hidden.bs.modal', (e) => {
        if (e.target.dataset.draftReturns) return;
        const bar = e.target.querySelector('.draft-ask');
        if (bar) bar.remove();
        switched.delete(e.target);
        e.target.querySelectorAll('textarea, input').forEach((f) => { typed.delete(f); from.delete(f); });
    });

    window.Drafts = { bind, drop, sent, begin, unsent, ask, leaving };
})();
