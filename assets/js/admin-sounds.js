(function () {
    'use strict';
    const root = document.getElementById('admin-sounds');
    if (!root) return;
    const { apiCall, el, showToast, confirmAction, promptModal, fmtDate } = window.AdminCommon;
    const t = window.t;
    const list = document.getElementById('admin-sounds-list');
    const countEl = document.getElementById('admin-sounds-count');
    const fileIn = document.getElementById('admin-sound-file');
    const nameIn = document.getElementById('admin-sound-name');
    const btn = document.getElementById('admin-sound-upload');
    const drop = document.getElementById('admin-sound-drop');
    const maxBytes = Number(root.dataset.maxBytes) || 524288;
    const addLabel = btn.textContent.trim();
    const restingFace = [...btn.childNodes];
    let maxCount = Number(root.dataset.maxCount) || 40;

    const TYPES = { 'audio/mpeg': 'MP3', 'audio/ogg': 'Ogg', 'audio/wav': 'WAV' };
    const NAME_MIN = 2;
    const selects = () => Array.from(document.querySelectorAll('select.js-sound-select'));

    let rows = [];
    let builtins = [];
    const urls = {};
    let busy = false;

    let dropped = null;
    function markFile(file) {
        dropped = file;
        Dom.fileNamed(drop, file, 'js.sounds.drop_choose', 'js.sounds.drop_or');
        if (file && !nameIn.value.trim()) nameIn.value = prettyFromFile(file.name);
    }

    function prettyFromFile(fileName) {
        let s = String(fileName || '').replace(/\.[a-z0-9]+$/i, '');
        s = s.replace(/[-_]\d{3,}$/, '');
        s = s.replace(/[-_]+/g, ' ').replace(/\s+/g, ' ').trim();
        return s ? s.charAt(0).toUpperCase() + s.slice(1) : '';
    }

    if (drop) Dom.fileDrop(drop, fileIn, (f) => { if (!busy) markFile(f); });

    let player = null;
    function preview(url) {
        if (!url) { showToast(t.key('js.sounds.nothing_to_play'), 'info'); return; }
        try { if (player) player.pause(); } catch (e) { }
        player = new Audio(url);
        player.play().catch(() => showToast(t.key('js.sounds.preview_failed'), 'danger'));
    }

    const key = (s) => String(s || '').trim().replace(/\s+/g, ' ').toLowerCase();

    function nameTaken(name, exceptId) {
        const k = key(name);
        if (!k) return false;
        return builtins.some((b) => key(b.name) === k) || rows.some((r) => r.id !== exceptId && key(r.name) === k);
    }
    function checkName(name, exceptId) {
        if (name.length < NAME_MIN) { showToast(t.key('js.shoutadmin.emote_name_short'), 'warning'); return false; }
        if (nameTaken(name, exceptId)) { showToast(t.key('js.sndadmin.name_taken', { name: name }), 'warning'); return false; }
        return true;
    }

    function ownGroup(sel) {
        let g = sel.querySelector('optgroup[data-sound-own]');
        if (!g) { g = el('optgroup', { label: t.key('js.sndadmin.group_own'), 'data-sound-own': true }); sel.appendChild(g); }
        return g;
    }
    function placeOption(sel, opt) {
        const g = ownGroup(sel);
        const before = Array.from(g.children).find((o) => o !== opt && o.textContent.localeCompare(opt.textContent, undefined, { sensitivity: 'base' }) > 0);
        g.insertBefore(opt, before || null);
    }
    const optionFor = (sel, sid) => sel.querySelector('optgroup[data-sound-own] > option[value="' + sid + '"]');

    function addOption(sid, name) {
        selects().forEach((s) => placeOption(s, el('option', { value: sid }, name)));
    }
    function retitleOption(sid, name) {
        selects().forEach((s) => {
            const o = optionFor(s, sid);
            if (!o) return;
            o.textContent = name;
            placeOption(s, o);
        });
    }
    function dropOption(sid) {
        selects().forEach((s) => {
            const o = optionFor(s, sid);
            if (!o) return;
            const g = o.parentElement;
            if (s.value === sid) s.value = '';
            o.remove();
            if (g && g.tagName === 'OPTGROUP' && !g.children.length) g.remove();
        });
        paintUsed();
    }

    function usedBy(sid) {
        return selects().filter((s) => s.value === sid).map((s) => s.dataset.sndLabel || s.name);
    }
    function paintUsed() {
        Array.from(list.querySelectorAll('[data-used-for]')).forEach((cell) => {
            const names = usedBy(cell.dataset.usedFor);
            cell.textContent = '';
            if (!names.length) { cell.appendChild(el('span', { className: 'text-muted' }, '—')); return; }
            names.forEach((nm) => cell.appendChild(el('span', { className: 'admin-sound-used' }, nm)));
        });
    }
    function paintCount() {
        if (!countEl) return;
        countEl.hidden = false;
        countEl.textContent = t.key('js.sndadmin.count', { n: rows.length, max: maxCount });
        countEl.classList.toggle('is-full', rows.length >= maxCount);
    }

    function rowFor(r) {
        const play = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary', title: t.key('js.sounds.play'), 'aria-label': t.key('js.sounds.play') },
                        [Dom.glyph('bi-play-fill')]);
        play.addEventListener('click', () => preview(r.url));
        const ren = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary', title: t.key('js.sndadmin.rename'), 'aria-label': t.key('js.sndadmin.rename') },
                       [Dom.glyph('bi-pencil')]);
        ren.addEventListener('click', () => rename(r));
        const del = el('button', { type: 'button', className: 'btn btn-sm btn-outline-danger', title: t.key('js.common.delete'), 'aria-label': t.key('js.common.delete') },
                       [Dom.glyph('bi-trash')]);
        del.addEventListener('click', () => remove(r));
        const facts = [TYPES[r.mime] || r.mime, Math.round(r.bytes / 1024) + ' KB', r.ms ? t.dec(r.ms / 1000, 1) + ' s' : null];
        return el('tr', { 'data-id': r.id }, [
            el('td', { className: 'admin-sound-cell-name' }, r.name),
            el('td', { className: 'text-muted small text-nowrap' }, facts.filter(Boolean).join(' · ')),
            el('td', { className: 'text-muted small text-nowrap' }, fmtDate(r.created_at)),
            el('td', { className: 'small admin-sound-cell-used', dataset: { usedFor: r.sid } }),
            el('td', { className: 'text-end text-nowrap' }, [el('div', { className: 'd-inline-flex gap-1' }, [play, ren, del])]),
        ]);
    }

    function render(listing) {
        rows = Array.isArray(listing) ? listing : [];
        list.textContent = '';
        paintCount();
        if (!rows.length) { list.appendChild(el('div', { className: 'text-muted small' }, t.key('js.sounds.no_uploads'))); return; }
        const table = el('table', { className: 'table table-dark table-sm align-middle mb-0 admin-sounds-table' }, [
            el('thead', {}, [el('tr', {}, [
                el('th', { scope: 'col' }, t.key('js.sndadmin.col_name')),
                el('th', { scope: 'col' }, t.key('js.sndadmin.col_file')),
                el('th', { scope: 'col' }, t.key('js.sndadmin.col_added')),
                el('th', { scope: 'col' }, t.key('js.sndadmin.col_used')),
                el('th', { scope: 'col', className: 'text-end' }, [el('span', { className: 'visually-hidden' }, t.key('js.sndadmin.col_actions'))]),
            ])]),
        ]);
        const body = el('tbody');
        rows.forEach((r) => { urls[r.sid] = r.url; body.appendChild(rowFor(r)); });
        table.appendChild(body);
        list.appendChild(table);
        paintUsed();
    }

    async function rename(r) {
        const v = await promptModal({ title: t.key('js.sndadmin.rename_title'), label: t.key('js.sndadmin.col_name'), value: r.name,
                                      maxlength: 60, hint: t.key('js.sndadmin.rename_hint'), okLabel: t.key('js.sndadmin.rename') });
        if (v === null) return;
        const name = String(v).trim();
        if (name === r.name) return;
        if (!checkName(name, r.id)) return;
        const j = await apiCall('admin/sounds', 'POST', { op: 'rename', id: r.id, name: name });
        if (!j.success) { showToast(j.error || t.key('js.sounds.failed'), 'danger'); return; }
        retitleOption(j.renamed.sid, j.renamed.name);
        render(j.sounds);
        showToast(j.message || 'OK', 'success');
    }

    async function remove(r) {
        const used = usedBy(r.sid);
        const opts = used.length ? { after: t.key('js.sndadmin.delete_clears', { what: used.join(', ') }) } : {};
        if (!(await confirmAction(t.key('js.common.delete'), t.key('js.sounds.delete_confirm', { name: r.name }), opts))) return;
        const j = await apiCall('admin/sounds', 'POST', { op: 'delete', id: r.id });
        if (!j.success) { showToast(j.error || t.key('js.sounds.failed'), 'danger'); return; }
        dropOption(r.sid);
        delete urls[r.sid];
        render(j.sounds);
        showToast(j.message || 'OK', 'success');
    }

    function setBusy(on) {
        busy = on;
        btn.disabled = on;
        nameIn.disabled = on;
        if (fileIn) fileIn.disabled = on;
        if (on) btn.replaceChildren(Dom.glyph('bi-hourglass-split'), ' ', t.key('js.sndadmin.adding'));
        else if (restingFace.length) btn.replaceChildren(...restingFace);
        else btn.replaceChildren(Dom.glyph('bi-plus-lg'), ' ', addLabel);
    }
    async function add() {
        if (busy) return;
        const f = dropped;
        if (!f) { showToast(t.key('js.sounds.pick_file'), 'warning'); fileIn.focus(); return; }
        if (f.size > maxBytes) { showToast(t.key('js.sounds.too_large', { kb: Math.round(maxBytes / 1024) }), 'danger'); return; }
        const name = nameIn.value.trim() || prettyFromFile(f.name);
        if (!checkName(name, 0)) { nameIn.value = name; nameIn.focus(); nameIn.select(); return; }
        setBusy(true);
        let data, j;
        try { data = await Dom.readFile(f); }
        catch (e) { setBusy(false); showToast(t.key('js.sounds.failed'), 'danger'); return; }
        j = await apiCall('admin/sounds', 'POST', { op: 'upload', name: name, data: data });
        setBusy(false);
        if (!j.success) { showToast(j.error || t.key('js.sounds.failed'), 'danger'); nameIn.focus(); return; }
        addOption(j.added.sid, j.added.name);
        nameIn.value = '';
        markFile(null);
        render(j.sounds || []);
        showToast(j.message || 'OK', 'success');
        fileIn.focus();
    }

    btn.addEventListener('click', add);
    nameIn.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); add(); } });

    document.querySelectorAll('.js-sound-preview').forEach((b) => b.addEventListener('click', () => {
        const sel = document.getElementById(b.dataset.target);
        preview(sel && sel.value ? urls[sel.value] : '');
    }));
    selects().forEach((s) => s.addEventListener('change', paintUsed));

    async function load() {
        const j = await apiCall('admin/sounds');
        if (!j.success) { showToast(j.error || t.key('js.sounds.failed'), 'danger'); return; }
        builtins = j.builtins || [];
        builtins.forEach((b) => { urls[b.id] = b.url; });
        if (j.max_count) maxCount = Number(j.max_count);
        render(j.sounds || []);
    }

    load();
})();
