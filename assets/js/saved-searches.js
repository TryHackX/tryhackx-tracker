(function () {
    'use strict';
    const btn = document.getElementById('search-save'), box = document.getElementById('search-saved');
    if (!btn || !box) return;
    const list = document.getElementById('search-saved-list'), heading = box.querySelector('summary span');
    const make = (tag, cls, ...parts) => Dom.el(tag, { className: cls || null }, parts);
    const glyph = Dom.glyph;
    const here = (more) => { const u = new URL(location.pathname, location.href); u.search = '?action=search&' + more; return u.pathname + u.search; };
    let keep = null;

    function drawButton() {
        btn.hidden = !keep;
        if (!keep) return;
        const on = keep.id > 0;
        btn.setAttribute('aria-pressed', String(on));
        btn.replaceChildren(glyph(on ? 'bi-bell-fill' : 'bi-bell'), ' ', make('span', '', t.key(on ? 'js.saved.on' : 'js.saved.add')));
        btn.title = t.key(on ? 'js.saved.on_title' : 'js.saved.add_title');
    }

    function drawList(json) {
        const rows = json.rows || [];
        box.hidden = !rows.length;
        heading.textContent = t.key('js.saved.heading', { n: rows.length });
        if (keep) { const mine = rows.find((r) => r.query === keep.query); keep.id = mine ? mine.id : 0; drawButton(); }
        list.replaceChildren(...rows.map((r) => {
            const name = make('a', 'saved-name', r.label);
            name.href = here(r.query);
            const found = make(r.found ? 'a' : 'span', 'saved-found' + (r.fresh ? ' is-fresh' : ''), r.found ? t.plural(r.found, 'js.saved.found') : t.key('js.saved.found_none'));
            if (r.found) found.href = here('saved=' + r.id);
            const row = make('div', 'saved-row', name, found);
            if (json.mail) {
                const tick = make('input'), label = make('label', 'search-check', tick);
                tick.type = 'checkbox';
                tick.checked = r.mail;
                label.append(make('span', 'search-check-box'), ' ', t.key('js.saved.mail'));
                tick.addEventListener('change', () => send({ op: 'mail', id: r.id, on: tick.checked }, tick));
                row.append(label);
            }
            const gone = make('button', 'btn btn-secondary btn-small ic-btn saved-remove', glyph('bi-trash'));
            gone.type = 'button';
            gone.setAttribute('aria-label', t.key('js.saved.remove'));
            gone.dataset.tip = t.key('js.saved.remove');
            gone.addEventListener('click', () => send({ op: 'remove', id: r.id }, gone));
            row.append(gone);
            return row;
        }));
    }

    async function send(body, from) {
        from.disabled = true;
        const json = await postJson('saved_searches', Object.assign({ csrf_token: csrfToken(from) }, body));
        from.disabled = false;
        if (json.success) drawList(json); else window.pubTip(from, json.error, { ms: 6000 });
    }

    btn.addEventListener('click', () => send(keep.id > 0 ? { op: 'remove', id: keep.id } : { op: 'add', query: keep.query }, btn));
    box.addEventListener('toggle', async () => {
        if (!box.open) return;
        const json = await getJson('saved_searches');
        if (json.success) drawList(json);
    });
    window.SavedSearches = { said: (state) => { keep = state || null; drawButton(); } };
})();
