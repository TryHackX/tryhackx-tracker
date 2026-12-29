(function () {
    'use strict';
    const root = document.getElementById('admin-shout');
    if (!root) return;
    const { apiCall, showToast, confirmAction, promptPassword } = window.AdminCommon;
    const t = window.t;
    const daysIn = document.getElementById('shout-purge-days');
    const btn = document.getElementById('shout-purge-run');
    if (daysIn && btn) daysIn.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); btn.click(); } });
    if (!btn) return;

    btn.addEventListener('click', async () => {
        const raw = (daysIn && daysIn.value || '').trim();
        const days = raw === '' ? null : Math.max(0, Math.min(3650, parseInt(raw, 10) || 0));
        const title = t.key('js.shoutadmin.purge_title');
        const what = days === null ? t.key('js.shoutadmin.purge_all') : t.key('js.shoutadmin.purge_older', { days: days });
        if (!await confirmAction(title, what, { okLabel: t.key('js.shoutadmin.purge_ok'), danger: true })) return;
        const pw = await promptPassword(title, t.key('js.shoutadmin.purge_password'));
        if (!pw) return;
        btn.disabled = true;
        try {
            const r = await apiCall('admin/shout_purge', 'POST', { password: pw, older_than_days: days });
            showToast(r.success ? (r.message || t.key('js.shoutadmin.purge_done', { n: r.deleted || 0 }))
                                : (r.error || t.key('js.shoutadmin.purge_failed')), r.success ? 'success' : 'error');
            if (r.success && daysIn) daysIn.value = '';
        } finally {
            btn.disabled = false;
        }
    });
})();

(function () {
    'use strict';
    const mode = document.getElementById('set-shout_emoji_fa');
    const cell = document.querySelector('#admin-shout-emoji [data-setting="shout_emoji_fa_scope"]');
    if (!mode || !cell) return;
    const sync = () => { cell.hidden = mode.value === 'off'; };
    mode.addEventListener('change', sync);
    sync();
})();

(function () {
    'use strict';
    const root = document.getElementById('admin-emotes');
    if (!root) return;
    const { apiCall, el, showToast, confirmAction, promptModal, fmtDate } = window.AdminCommon;
    const t = window.t;
    const list = document.getElementById('admin-emotes-list');
    const waitBox = document.getElementById('admin-emotes-waiting');
    const countEl = document.getElementById('admin-emotes-count');
    const fileIn = document.getElementById('admin-emote-file');
    const codeIn = document.getElementById('admin-emote-code');
    const nameIn = document.getElementById('admin-emote-name');
    const stickIn = document.getElementById('admin-emote-sticker');
    const btn = document.getElementById('admin-emote-upload');
    const drop = document.getElementById('admin-emote-drop');
    const maxKb = Number(root.dataset.maxKb) || 64;
    const addLabel = btn ? btn.textContent.trim() : '';
    const restingFace = btn ? [...btn.childNodes] : [];

    const TYPES = { 'image/svg+xml': 'SVG', 'image/png': 'PNG', 'image/gif': 'GIF', 'image/webp': 'WebP' };
    const NAME_MIN = 2;

    let rows = [];
    let busy = false;

    function slug(name) {
        return String(name).replace(/\.[a-z0-9]+$/i, '').toLowerCase()
            .replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 32);
    }

    function prettyFromCode(code) {
        const s = String(code || '').replace(/[-_]+/g, ' ').trim();
        return s ? s.charAt(0).toUpperCase() + s.slice(1) : '';
    }

    const key = (s) => String(s || '').trim().replace(/\s+/g, ' ').toLowerCase();

    function nameTaken(name, exceptId) {
        const k = key(name);
        if (!k) return false;
        return rows.some((r) => r.id !== exceptId && key(r.name) === k);
    }
    function checkName(name, exceptId) {
        if (name.length < NAME_MIN) { showToast(t.key('js.shoutadmin.emote_name_short'), 'warning'); return false; }
        if (nameTaken(name, exceptId)) { showToast(t.key('js.shoutadmin.emote_name_taken', { name: name }), 'warning'); return false; }
        return true;
    }

    let dropped = null;
    function markFile(file) {
        dropped = file;
        Dom.fileNamed(drop, file, 'js.shoutadmin.emote_drop_choose', 'js.shoutadmin.emote_drop_or');
        if (file && codeIn && !codeIn.value.trim()) codeIn.value = slug(file.name);
    }
    if (drop && fileIn) Dom.fileDrop(drop, fileIn, (f) => { if (!busy) markFile(f); });

    async function op(body, okKey) {
        const j = await apiCall('admin/shout_emotes', 'POST', body);
        if (!j.success) { showToast(j.error || t.key('js.common.failed'), 'danger'); return null; }
        render(j.emotes || []);
        showToast(j.message || t.key(okKey), 'success');
        return j;
    }

    function preview(r) {
        const img = el('img', { src: r.url, alt: ':' + r.code + ':', title: ':' + r.code + ':', className: 'admin-emote-preview' });
        return img;
    }
    function chip(text, kind) {
        return el('span', { className: 'admin-emote-chip admin-emote-chip-' + kind }, text);
    }
    function identity(r) {
        return el('td', {}, [
            el('code', { className: 'admin-emote-code' }, ':' + r.code + ':'),
            el('div', { className: 'admin-emote-name' }, r.name),
        ]);
    }
    function facts(r) {
        const bits = [TYPES[r.mime] || r.mime, Math.max(1, Math.round(r.bytes / 1024)) + ' KB',
                      (r.w && r.h) ? r.w + '×' + r.h : null];
        return el('td', { className: 'text-muted small' }, [el('span', { className: 'text-nowrap' }, bits.filter(Boolean).join(' · ')),
            r.issue ? el('div', { className: 'text-warning' }, t.key('js.shoutadmin.emote_old_svg', { why: r.issue })) : null]);
    }
    function who(r) {
        if (!r.uploader) return el('td', { className: 'text-muted small' }, t.key('js.shoutadmin.emote_site'));
        const base = document.body.dataset.apiBase || '';
        const site = base.replace(/api\.php.*$/, '');
        const pic = typeof window.userAvatarImg === 'function'
            ? window.userAvatarImg({ username: r.uploader, avatar: String(r.uploader_avatar || '') }, 20, 'avatar emote-av-admin') : null;
        return el('td', { className: 'small' }, [
            el('a', { className: 'av-who', href: site + '?action=u&name=' + encodeURIComponent(r.uploader), target: '_blank', rel: 'noopener' }, [pic, '@' + r.uploader]),
        ]);
    }

    function delButton(r) {
        const del = el('button', { type: 'button', className: 'btn btn-sm btn-outline-danger' }, t.key('js.common.delete'));
        del.addEventListener('click', async () => {
            if (!(await confirmAction(t.key('js.shoutadmin.emote_delete_title'), t.key('js.shoutadmin.emote_delete_confirm'),
                                      { code: ':' + r.code + ':', danger: true }))) return;
            op({ op: 'delete', id: r.id }, 'js.shoutadmin.emote_deleted');
        });
        return del;
    }

    function waitingRow(r) {
        const yes = el('button', { type: 'button', className: 'btn btn-sm btn-outline-success me-1' }, t.key('js.shoutadmin.emote_approve'));
        yes.addEventListener('click', () => op({ op: 'enable', id: r.id }, 'js.shoutadmin.emote_approved'));
        return el('tr', { 'data-id': r.id }, [
            el('td', { className: 'admin-emote-shot' }, [preview(r)]),
            identity(r),
            facts(r),
            who(r),
            el('td', { className: 'text-muted small text-nowrap' }, fmtDate(r.created_at)),
            el('td', { className: 'text-end text-nowrap' }, [el('div', { className: 'd-inline-flex gap-1' }, [yes, delButton(r)])]),
        ]);
    }

    function paintWaiting(pending) {
        if (!waitBox) return;
        waitBox.textContent = '';
        waitBox.hidden = pending.length === 0;
        if (!pending.length) return;
        waitBox.appendChild(el('h3', { className: 'h6 admin-emotes-waiting-title' },
            [Dom.glyph('bi-hourglass-split'), t.key('js.shoutadmin.emote_waiting_head', { n: pending.length })]));
        waitBox.appendChild(el('small', { className: 'admin-emotes-waiting-hint' }, t.key('js.shoutadmin.emote_waiting_hint')));
        const table = el('table', { className: 'table table-dark table-sm align-middle mb-0 admin-emotes-table' });
        const body = el('tbody');
        pending.forEach((r) => body.appendChild(waitingRow(r)));
        table.appendChild(body);
        waitBox.appendChild(table);
    }

    function rowFor(r) {
        const onoff = el('button', { type: 'button', className: 'btn btn-sm me-1 ' + (r.enabled ? 'btn-outline-secondary' : 'btn-outline-success') },
                         t.key(r.enabled ? 'js.shoutadmin.emote_disable' : 'js.shoutadmin.emote_enable'));
        onoff.addEventListener('click', () => op({ op: r.enabled ? 'disable' : 'enable', id: r.id }, 'js.common.saved'));

        const stick = el('button', { type: 'button', className: 'btn btn-sm btn-outline-info me-1', title: t.key('js.shoutadmin.emote_sticker_hint') },
                         t.key(r.sticker ? 'js.shoutadmin.emote_make_emote' : 'js.shoutadmin.emote_make_sticker'));
        stick.addEventListener('click', () => op({ op: 'sticker', id: r.id, on: !r.sticker }, 'js.common.saved'));

        const ren = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary me-1' }, t.key('js.shoutadmin.emote_rename'));
        ren.addEventListener('click', () => rename(r));

        const state = el('td', {}, [
            chip(t.key(r.enabled ? 'js.shoutadmin.emote_state_on' : 'js.shoutadmin.emote_state_off'), r.enabled ? 'on' : 'off'),
            chip(t.key(r.sticker ? 'js.shoutadmin.emote_kind_sticker' : 'js.shoutadmin.emote_kind_emote'), 'kind'),
        ]);

        return el('tr', { className: r.enabled ? '' : 'admin-emote-off', 'data-id': r.id }, [
            el('td', { className: 'admin-emote-shot' }, [preview(r)]),
            identity(r),
            state,
            facts(r),
            who(r),
            el('td', { className: 'text-muted small text-nowrap' }, fmtDate(r.created_at)),
            el('td', { className: 'text-end text-nowrap' }, [el('div', { className: 'd-inline-flex gap-1' }, [onoff, stick, ren, delButton(r)])]),
        ]);
    }

    function paintCount(shown) {
        if (!countEl) return;
        countEl.hidden = shown.length === 0;
        countEl.textContent = t.key('js.shoutadmin.count', { n: shown.filter((r) => r.enabled).length, max: shown.length });
    }

    function render(listing) {
        rows = Array.isArray(listing) ? listing : [];
        const pending = rows.filter((r) => r.pending);
        const rest = rows.filter((r) => pending.indexOf(r) < 0);
        paintWaiting(pending);
        list.textContent = '';
        paintCount(rest);
        if (!rest.length) { list.appendChild(el('div', { className: 'text-muted small' }, t.key('js.shoutadmin.emote_none'))); return; }
        const table = el('table', { className: 'table table-dark table-sm align-middle mb-0 admin-emotes-table' }, [
            el('thead', {}, [el('tr', {}, [
                el('th', { scope: 'col' }, [el('span', { className: 'visually-hidden' }, t.key('js.shoutadmin.col_emote'))]),
                el('th', { scope: 'col' }, t.key('js.shoutadmin.col_code')),
                el('th', { scope: 'col' }, t.key('js.shoutadmin.col_state')),
                el('th', { scope: 'col' }, t.key('js.shoutadmin.col_file')),
                el('th', { scope: 'col' }, t.key('js.shoutadmin.col_who')),
                el('th', { scope: 'col' }, t.key('js.shoutadmin.col_added')),
                el('th', { scope: 'col', className: 'text-end' }, [el('span', { className: 'visually-hidden' }, t.key('js.shoutadmin.col_actions'))]),
            ])]),
        ]);
        const body = el('tbody');
        rest.forEach((r) => body.appendChild(rowFor(r)));
        table.appendChild(body);
        list.appendChild(table);
    }

    async function rename(r) {
        const v = await promptModal({ title: t.key('js.shoutadmin.emote_rename_title'), label: t.key('js.shoutadmin.emote_rename_label'),
                                      value: r.name, maxlength: 60, hint: t.key('js.shoutadmin.emote_rename_hint'),
                                      okLabel: t.key('js.shoutadmin.emote_rename') });
        if (v === null) return;
        const name = String(v).trim();
        if (name === r.name) return;
        if (name !== '' && !checkName(name, r.id)) return;
        op({ op: 'rename', id: r.id, name: name }, 'js.shoutadmin.emote_renamed');
    }

    function setBusy(on) {
        busy = on;
        if (!btn) return;
        btn.disabled = on;
        [codeIn, nameIn, fileIn].forEach((n) => { if (n) n.disabled = on; });
        if (on) btn.replaceChildren(Dom.glyph('bi-hourglass-split'), ' ', t.key('js.shoutadmin.emote_adding'));
        else if (restingFace.length) btn.replaceChildren(...restingFace);
        else btn.replaceChildren(Dom.glyph('bi-plus-lg'), ' ', addLabel);
    }
    async function add() {
        if (busy) return;
        const f = dropped;
        if (!f) { showToast(t.key('js.shoutadmin.emote_pick_file'), 'warning'); fileIn.focus(); return; }
        if (f.size > maxKb * 1024) { showToast(t.key('js.shoutadmin.emote_too_large', { kb: maxKb }), 'danger'); return; }
        const code = (codeIn && codeIn.value.trim().toLowerCase()) || slug(f.name);
        if (!/^[a-z0-9_]{2,32}$/.test(code)) { showToast(t.key('js.shoutadmin.emote_bad_code'), 'danger'); if (codeIn) codeIn.focus(); return; }
        const typed = (nameIn && nameIn.value.trim()) || '';
        if (!checkName(typed || prettyFromCode(code), 0)) { if (nameIn) { nameIn.focus(); nameIn.select(); } return; }
        setBusy(true);
        let data, j;
        try { data = await Dom.readFile(f); }
        catch (e) { setBusy(false); showToast(t.key('js.common.failed'), 'danger'); return; }
        j = await op({ op: 'upload', code: code, name: typed, data: data, sticker: !!(stickIn && stickIn.checked) },
                     'js.shoutadmin.emote_added');
        setBusy(false);
        if (!j) return;
        if (codeIn) codeIn.value = '';
        if (nameIn) nameIn.value = '';
        if (stickIn) stickIn.checked = false;
        markFile(null);
        fileIn.focus();
    }

    if (btn) btn.addEventListener('click', add);
    [codeIn, nameIn].forEach((n) => {
        if (n) n.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); add(); } });
    });

    async function load() {
        const j = await apiCall('admin/shout_emotes');
        if (!j.success) { showToast(j.error || t.key('js.common.failed'), 'danger'); return; }
        render(j.emotes || []);
    }

    load();
})();

(function () {
    'use strict';
    const { apiCall, el } = window.AdminCommon;
    const t = window.t;
    const FOLDS = [
        { wrap: 'shout-matrix-wrap', table: 'shout-matrix',
          ids: ['shout.view', 'shout.post', 'shout.edit_own', 'shout.delete_own', 'shout.edit_any', 'shout.moderate'] },
        { wrap: 'emote-matrix-wrap', table: 'emote-matrix', ids: ['shout.upload_emote', 'shout.emote_auto'] },
        { wrap: 'comment-matrix-wrap', table: 'comment-matrix',
          ids: ['comment.view', 'comment.post', 'comment.reply', 'comment.edit_own', 'comment.delete_own', 'comment.moderate'] },
    ];
    let groupsAsked = null;
    function groupsOnce() {
        if (!groupsAsked) {
            groupsAsked = apiCall('admin/fetch_groups').then((j) => (j && !j.error ? j : null), () => null)
                .then((j) => { if (!j) groupsAsked = null; return j; });
        }
        return groupsAsked;
    }
    FOLDS.forEach((f) => {
        const wrap = document.getElementById(f.wrap);
        const tbl = document.getElementById(f.table);
        if (!wrap || !tbl) return;
        let done = false;
        wrap.addEventListener('toggle', async () => {
            if (!wrap.open || done) return;
            const j = await groupsOnce();
            if (!j || done) return;
            done = true;
            render(tbl, f.ids, j.groups || [], j.permission_list || {});
        });
    });

    function render(tbl, IDS, groups, permList) {
        tbl.textContent = '';
        const keys = IDS.filter((k) => permList[k] !== undefined);
        if (!groups.length || !keys.length) return;
        const hr = el('tr', {}, [el('th', { text: t.key('js.shoutadmin.matrix_permission') })]);
        groups.forEach((g) => {
            const th = el('th', { className: 'gr-matrix-g', title: g.slug }, [g.name]);
            if (g.color && /^#[0-9a-fA-F]{3,8}$/.test(g.color)) th.style.color = g.color;
            hr.appendChild(th);
        });
        tbl.appendChild(el('thead', {}, [hr]));
        const tbody = el('tbody', {});
        keys.forEach((key) => {
            const words = t.has('perm.' + key) ? t.key('perm.' + key) : (permList[key] || '');
            const tr = el('tr', {}, [el('td', { title: words }, [el('code', { text: key })])]);
            groups.forEach((g) => {
                const on = !!(g.permissions && g.permissions[key]);
                tr.appendChild(el('td', { className: 'gr-matrix-c' + (on ? ' on' : '') }, [
                    on ? el('i', { className: 'bi bi-check-lg', title: t.key('js.shoutadmin.matrix_has', { group: g.name, key: key }) })
                       : Dom.glyph('bi-dot gr-matrix-off')]));
            });
            tbody.appendChild(tr);
        });
        tbl.appendChild(tbody);
    }
})();
