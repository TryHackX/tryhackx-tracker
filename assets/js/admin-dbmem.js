(function () {
    'use strict';

    const card = document.getElementById('dbmem-card');
    if (!card) return;
    const { apiCall, el, showToast, confirmAction, fmtBytes } = window.AdminCommon;
    const { statusCard, operation, note } = window.AdminCards;
    const $ = (id) => document.getElementById(id);
    const MIB = 1024 * 1024, GIB = 1024 * MIB;

    const state = { data: null, wanted: {}, unit: {}, outcome: [] };

    const num = (v) => (v === null || v === undefined || isNaN(v)) ? '—' : t.num(v);
    const isBytes = (k) => !(k === 'max_connections' || k === 'table_open_cache');

    const buttons = (on) => ['btn-dm-apply', 'btn-dm-restart', 'btn-dm-reset'].forEach((id) => { $(id).disabled = !on; });
    const live = statusCard({
        body: $('dm-grid'), notes: $('dm-notes'), every: 20000, ask: () => apiCall('admin/dbmem_status'),
        fault: (j) => (j.enabled === false ? t.key('js.dbmem.helper_off') : j.ok ? null : j.error || t.key('js.common.helper_silent')),
        take(j) { state.data = j; seedWanted(); },
        draw: render, editing: () => formDirty() || gridHasFocus(), failed: () => buttons(false),
    });

    function gridHasFocus() {
        const g = $('dm-grid');
        return !!(g && document.activeElement && g.contains(document.activeElement));
    }

    function seedWanted() {
        const vars = (state.data.status || {}).vars || {};
        (state.data.key_names || []).forEach(k => {
            if (state.wanted[k] === undefined && vars[k] !== undefined) state.wanted[k] = Number(vars[k]);
            if (!state.unit[k]) state.unit[k] = isBytes(k) ? (Number(vars[k]) >= GIB ? 'GiB' : 'MiB') : 'n';
        });
    }
    function formDirty() {
        const vars = (state.data && state.data.status || {}).vars || {};
        return Object.keys(state.wanted).some(k => vars[k] !== undefined && Number(vars[k]) !== Number(state.wanted[k]));
    }
    function toUnit(bytes, u) { return u === 'GiB' ? bytes / GIB : u === 'MiB' ? bytes / MIB : bytes; }
    function fromUnit(v, u) { return Math.round(u === 'GiB' ? v * GIB : u === 'MiB' ? v * MIB : v); }
    function human(k, v) { return isBytes(k) ? fmtBytes(Number(v) || 0) : num(v); }

    function render() {
        const d = state.data, st = d.status || {}, vars = st.vars || {}, s = st.status || {}, keys = st.keys || {}, file = st.file_values || {};
        const g = $('dm-grid');
        g.textContent = '';
        $('dm-updated').textContent = new Date(d.server_time * 1000).toLocaleTimeString();

        const head = el('div', { className: 'dm-facts' });
        const fact = (label, value, cls) => head.appendChild(el('div', { className: 'dm-fact' + (cls ? ' ' + cls : '') }, [
            el('span', { className: 'dm-fact-k', text: label }), el('span', { className: 'dm-fact-v' }, value)]));
        fact(t.key('js.dbmem.engine'), (st.engine === 'mariadb' ? 'MariaDB' : 'MySQL') + ' ' + (st.server_version || '').split('-')[0] + (st.unit ? ' · ' + st.unit : ''));
        fact(t.key('js.dbmem.ram'), [fmtBytes((st.mem_total_kb || 0) * 1024) + ' · ', t.key('js.dbmem.available', { v: fmtBytes((st.mem_available_kb || 0) * 1024) })]);
        const total = Number(s.Innodb_buffer_pool_pages_total) || 0, free = Number(s.Innodb_buffer_pool_pages_free) || 0;
        if (total) fact(t.key('js.dbmem.pool_used'), Math.round(100 * (total - free) / total) + ' %');
        const reads = Number(s.Innodb_buffer_pool_reads) || 0, reqs = Number(s.Innodb_buffer_pool_read_requests) || 0;
        if (reqs) fact(t.key('js.dbmem.disk_reads'), t.dec(100 * reads / reqs, 2) + ' %');
        const tmpAll = Number(s.Created_tmp_tables) || 0, tmpDisk = Number(s.Created_tmp_disk_tables) || 0;
        if (tmpAll) fact(t.key('js.dbmem.tmp_disk'), Math.round(100 * tmpDisk / tmpAll) + ' %');
        fact(t.key('js.dbmem.connections'), t.key('js.dbmem.of_limit', { used: num(s.Threads_connected), peak: num(s.Max_used_connections), limit: num(vars.max_connections) }));
        const sz = d.sizes || {};
        if (sz.db != null) fact(t.key('js.dbmem.db_size'), fmtBytes(sz.db));
        ['index_hashes', 'index_files'].forEach(name => {
            const tsz = (sz.tables || {})[name];
            if (!tsz) return;
            const f = fact(t.key('js.dbmem.table_size', { table: name }), fmtBytes(tsz.total));
            f.title = t.key('js.dbmem.table_size_title', {
                data: fmtBytes(tsz.data), index: fmtBytes(tsz.index),
                rows: tsz.rows == null ? '—' : t.num(Number(tsz.rows)),
            });
        });
        g.appendChild(head);

        const table = el('table', { className: 'table table-dark table-sm dm-table' });
        table.appendChild(el('thead', {}, [el('tr', {}, [
            el('th', { text: t.key('js.dbmem.col_key') }), el('th', { text: t.key('js.dbmem.col_live') }),
            el('th', { text: t.key('js.dbmem.col_file') }), el('th', { text: t.key('js.dbmem.col_new') }), el('th', { text: '' })])]));
        const tb = el('tbody', {});
        (d.key_names || []).forEach(k => {
            const meta = keys[k] || {};
            if (meta.supported === false) return;
            const live = vars[k] !== undefined ? Number(vars[k]) : null;
            const inFile = file[k] !== undefined ? Number(file[k]) : null;
            const tr = el('tr', { className: 'dm-row' + (inFile !== null && live !== null && inFile !== live ? ' dm-row-pending' : '') });
            const pending = inFile !== null && live !== null && inFile !== live;
            tr.appendChild(el('td', {}, [el('div', { className: 'dm-key' }, [t.key('js.dbmem.k_' + k),
                pending ? Dom.glyph('bi-dot dm-pending-mark') : null]),
                el('div', { className: 'dm-hint', text: t.key('js.dbmem.h_' + k) })]));
            tr.appendChild(el('td', { className: 'font-mono', text: live === null ? '—' : human(k, live) }));
            tr.appendChild(el('td', { className: 'font-mono text-muted', text: inFile === null ? '—' : human(k, inFile) }));
            const cell = el('td', { className: 'dm-input-cell' });
            const inp = el('input', { type: 'number', className: 'form-control form-control-sm bg-dark text-light border-secondary dm-input', min: '0', step: isBytes(k) ? '0.25' : '1', 'aria-label': t.key('js.dbmem.k_' + k) });
            inp.dataset.key = k;
            inp.value = state.wanted[k] === undefined ? '' : String(parseFloat(toUnit(state.wanted[k], state.unit[k]).toFixed(2)));
            inp.addEventListener('input', () => {
                const v = parseFloat(inp.value);
                if (isNaN(v)) return;
                state.wanted[k] = fromUnit(v, state.unit[k]);
                tr.classList.toggle('dm-row-dirty', live !== null && state.wanted[k] !== live);
            });
            cell.appendChild(inp);
            if (isBytes(k)) {
                const sel = el('select', { className: 'form-select form-select-sm bg-dark text-light border-secondary dm-unit', 'aria-label': t.key('js.dbmem.k_' + k) });
                ['MiB', 'GiB'].forEach(u => sel.appendChild(el('option', { value: u, text: u })));
                sel.value = state.unit[k];
                sel.addEventListener('change', () => { state.unit[k] = sel.value; inp.value = String(parseFloat(toUnit(state.wanted[k], sel.value).toFixed(2))); });
                cell.appendChild(sel);
            }
            tr.appendChild(cell);
            const badge = meta.dynamic ? el('span', { className: 'dm-badge dm-badge-live', text: t.key('js.dbmem.live_badge'), title: t.key('js.dbmem.live_title') })
                                       : el('span', { className: 'dm-badge dm-badge-restart', text: t.key('js.dbmem.restart_badge'), title: t.key('js.dbmem.restart_title_badge') });
            tr.appendChild(el('td', {}, [badge]));
            tb.appendChild(tr);
        });
        table.appendChild(tb);
        g.appendChild(el('div', { className: 'table-responsive' }, [table]));

        const notes = $('dm-notes');
        notes.textContent = '';
        state.outcome.forEach(words => notes.appendChild(note('info', words)));
        if (d.restart_pending && d.restart_pending.length) {
            notes.appendChild(note('warn', t.key('js.dbmem.restart_pending', { keys: d.restart_pending.join(', ') })));
        }
        if (d.pending) notes.appendChild(note('info', t.key('js.dbmem.deferred')));
        (d.advice || []).forEach(a => notes.appendChild(note(a.level, a.text)));
        if (d.last_error) notes.appendChild(note('bad', t.find(d.last_error, 'api.')));
        if (st.file) notes.appendChild(el('div', { className: 'wl-small text-muted mt-1', text: t.key('js.dbmem.file_line', { file: st.file, present: st.file_present ? t.key('js.dbmem.file_present') : t.key('js.dbmem.file_absent') }) }));
        buttons(true);
    }

    function changedPairs() {
        const vars = (state.data.status || {}).vars || {}, out = {};
        Object.keys(state.wanted).forEach(k => { if (vars[k] === undefined || Number(state.wanted[k]) !== Number(vars[k])) out[k] = Math.round(state.wanted[k]); });
        return out;
    }

    async function apply() {
        if (!state.data) return;
        const pairs = changedPairs();
        if (!Object.keys(pairs).length) { showToast(t.key('js.dbmem.nothing_changed'), 'info'); return; }
        const list = [];
        Object.keys(pairs).forEach((k, i) => { if (i) list.push(' · '); list.push(t.key('js.dbmem.k_' + k), ': ', human(k, pairs[k])); });
        const grow = (pairs.innodb_buffer_pool_size || 0) - (Number(state.data.status.vars.innodb_buffer_pool_size) || 0);
        const free = (Number(state.data.status.mem_available_kb) || 0) * 1024;
        const tooBig = pairs.innodb_buffer_pool_size !== undefined && grow > 0.8 * free;
        if (tooBig && !(await confirmAction(t.key('js.dbmem.too_big_title'), t.key('js.dbmem.too_big_body', { grow: fmtBytes(grow), free: fmtBytes(free) }),
            { danger: true, okLabel: t.key('js.dbmem.too_big_ok') }))) return;
        operation({ card: live, endpoint: 'admin/dbmem_apply', body: { op: 'apply', values: pairs, ack_ram: tooBig }, btn: $('btn-dm-apply'),
            title: t.key('js.dbmem.apply_title'), why: [t.key('js.dbmem.apply_body'), '\n'].concat(list), said: applied });
    }

    function applied(r) {
        const done = r.result || {}, live = Object.values(done.applied || {}), restart = live.filter((a) => a.restart_required).length;
        state.outcome = Object.entries(done.applied || {}).filter(([, a]) => a.why).map(([k, a]) => [t.key('js.dbmem.k_' + k), ': ', t.key('js.dbmem.why_' + a.why, { v: human(k, a.at) })]);
        if ((done.dropped || []).length) state.outcome.push([t.key('js.dbmem.dropped', { list: done.dropped.join(', ') })]);
        state.wanted = {}; state.unit = {};
        return [[t.key('js.dbmem.applied', { n: live.filter((a) => a.live).length, r: restart })].concat(done.deferred ? [' ', t.key('js.dbmem.deferred')] : []), restart ? 'warning' : 'success'];
    }

    function restart() {
        if (!state.data) return;
        operation({ card: live, endpoint: 'admin/dbmem_apply', body: { op: 'restart', ack: true }, btn: $('btn-dm-restart'), working: t.key('js.dbmem.restarting'),
            title: t.key('js.dbmem.restart_title'), sure: t.key('js.dbmem.restart_body'), how: { danger: true, okLabel: t.key('js.dbmem.restart_ok_label') }, why: t.key('js.dbmem.restart_pw_body'),
            said(r) {
                state.wanted = {}; state.unit = {};
                return [t.key('js.dbmem.restart_done', { s: (r.result && r.result.seconds) || 0 }), 'success'];
            } });
    }

    function reset() { state.wanted = {}; state.unit = {}; state.outcome = []; if (state.data) { seedWanted(); render(); } }

    $('btn-dm-apply').addEventListener('click', apply);
    $('btn-dm-restart').addEventListener('click', restart);
    $('btn-dm-reset').addEventListener('click', reset);
    $('btn-dm-reload').addEventListener('click', live.again);
    live.start();
})();
