(function () {
    'use strict';
    const { apiCall, el, showToast, debounce } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const box = $('langTextsModal'), q = $('lang-texts-q'), list = $('lang-texts-list'), count = $('lang-texts-count');
    if (!box) return;
    let asked = 0;

    function lang(item, l) {
        const id = 'lt-' + item.key.replace(/\W/g, '-') + '-' + l.code;
        const field = el('textarea', { id, className: 'form-control form-control-sm bg-dark text-light border-secondary', rows: String(Math.min(8, Math.ceil(l.text.length / 80) + (l.text.match(/\n/g) || []).length)), lang: l.code });
        field.value = l.text;
        const save = el('button', { type: 'button', className: 'btn btn-sm btn-primary', disabled: '' }, t.key('js.common.save'));
        const said = el('p', { className: 'lt-refused', role: 'alert', hidden: '' });
        field.addEventListener('input', () => { save.disabled = field.value === l.text; said.hidden = true; });
        async function send(op) {
            save.disabled = true;
            const r = await apiCall('admin/lang_texts', 'POST', { op, key: item.key, lang: l.code, text: field.value });
            if (!r.success) { save.disabled = false; said.hidden = false; said.replaceChildren(t.child(r.error || t.key('js.settings.save_error'))); return; }
            const now = card(r.item);
            shell.closest('.lt-item').replaceWith(now);
            const same = now.querySelector('#' + CSS.escape(id));
            if (same) same.focus();
            showToast(t.key(op === 'save' ? 'js.langtexts.saved' : 'js.langtexts.restored'), 'success');
        }
        save.addEventListener('click', () => send('save'));
        const shell = el('div', { className: 'lt-lang' }, [
            el('label', { for: id }, l.code.toUpperCase()),
            el('div', {}, [
                field, said,
                l.moved ? el('p', { className: 'lt-moved' }, t.key('js.langtexts.moved')) : null,
                l.own ? el('p', { className: 'lt-original' }, [t.key('js.langtexts.original'), ' ', l.original]) : null,
                el('div', { className: 'lt-acts' }, [save, l.own ? el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary', onclick: () => send('restore') }, t.key('js.langtexts.restore')) : null]),
            ]),
        ]);
        return shell;
    }
    const card = (item) => el('div', { className: 'lt-item' }, [el('code', { className: 'lt-key' }, item.key), ...item.langs.map((l) => lang(item, l))]);

    async function load() {
        const mine = ++asked, words = q.value.trim();
        if (words.length === 1) return;
        const r = await apiCall('admin/lang_texts' + (words ? '&q=' + encodeURIComponent(words) : ''));
        if (mine !== asked) return;
        if (!r.success) { count.replaceChildren(t.child(r.error || t.key('js.settings.save_error'))); return; }
        const n = r.items.length;
        count.replaceChildren(t.child(words ? (r.total === 0 ? t.key('js.langtexts.none') : r.total > n ? t.key('js.langtexts.first', { n, all: r.total }) : t.key('js.langtexts.found', { n }))
            : n ? t.key('js.langtexts.yours', { n }) : t.key('js.langtexts.no_own')));
        list.replaceChildren(...r.items.map(card));
    }
    $('lang-own').addEventListener('click', () => { bootstrap.Modal.getOrCreateInstance(box).show(); load(); });
    box.addEventListener('shown.bs.modal', () => q.focus());
    q.addEventListener('input', debounce(load, 300));
    q.addEventListener('search', load);
})();
