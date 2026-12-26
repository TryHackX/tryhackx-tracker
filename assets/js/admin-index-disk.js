(function () {
    'use strict';
    const card = document.getElementById('idx-disk-card');
    const A = window.AdminCommon;
    if (!card || !A) return;
    const { apiCall, el, badge, showToast, confirmAction, fmtBytes, fmtDate } = A;
    const $ = (id) => document.getElementById(id);
    const when = (ts) => fmtDate(ts);
    const size = (n) => (n === null || n === undefined ? t.key('js.index.disk_unknown') : fmtBytes(n));
    const PHASES = { files: 'js.index.disk_phase_files', check: 'js.index.disk_phase_check', swap: 'js.index.disk_phase_swap', hashes: 'js.index.disk_phase_hashes' };
    const NAMES = { dropped: 'js.index.disk_names_dropped', rebuilt: 'js.index.disk_names_rebuilt' };
    const ERRORS = { disk: 'js.index.disk_err_disk', mismatch: 'js.index.disk_err_mismatch', lock: 'js.index.disk_err_lock', sql: 'js.index.disk_err_sql' };
    let last = null;

    const note = (parts) => el('div', { className: 'wl-small text-muted' }, parts);
    function tile(label, value) {
        return el('div', { className: 'wl-kv-item' }, [el('div', { className: 'wl-kv-label', text: label }), el('div', { className: 'wl-kv-value' }, value)]);
    }

    function renderRun(s) {
        const box = $('idx-disk-run');
        const r = s.run;
        box.textContent = '';
        box.classList.toggle('d-hidden', !r.active);
        if (!r.active) return;
        const words = [t.key(PHASES[r.phase] || 'js.index.disk_phase_files')];
        if (r.percent !== null) words.push(' · ', r.percent + ' %');
        if (r.phase === 'files' && r.percent > 1) {
            const spent = Math.max(1, s.now - r.started_at);
            words.push(' · ', t.key('js.index.disk_eta', { m: t.num(Math.max(1, Math.round(spent * (100 - r.percent) / r.percent / 60))) }));
        }
        if (r.stopping) words.push(' · ', t.key('js.index.disk_stopping'));
        const bar = el('div', { className: 'progress-bar' + (r.percent === null ? ' progress-bar-striped progress-bar-animated' : '') });
        bar.style.width = (r.percent === null ? 100 : r.percent) + '%';
        box.appendChild(el('div', { className: 'wl-small mb-1' }, words));
        box.appendChild(el('div', { className: 'progress idx-disk-bar' }, bar));
        if (r.error) box.appendChild(el('div', { className: 'wl-small text-warning mt-1', text: t.key(ERRORS[r.error] || 'js.index.disk_err_sql', { detail: r.detail || '' }) }));
    }

    function render(s) {
        last = s;
        const g = $('idx-disk-grid');
        g.textContent = '';
        g.appendChild(tile(t.key('js.index.disk_files'), [
            el('span', { text: size(s.files.bytes) }), ' ',
            badge(t.key(s.files.compressed ? 'js.index.disk_compressed' : 'js.index.disk_plain'), s.files.compressed ? 'wl-b-ok' : 'wl-b-muted'),
            note([t.key('js.index.disk_files_n', { n: t.num(s.files.rows) }), ...(s.files.compressed ? [' · ', t.key('js.index.disk_nominal')] : [])]),
        ]));
        g.appendChild(tile(t.key('js.index.disk_hashes'), [el('span', { text: size(s.hashes.bytes) }), ...(s.names ? [note([t.key(NAMES[s.names])])] : [])]));
        g.appendChild(tile(t.key('js.index.disk_free'), [
            el('span', { text: size(s.free) }),
            ...(s.total ? [' ', el('span', { className: 'text-muted', text: t.key('js.index.disk_of', { total: fmtBytes(s.total) }) })] : []),
        ]));
        const r = s.run;
        if (!r.active && r.finished_at) {
            const words = r.error ? t.key(ERRORS[r.error] || 'js.index.disk_err_sql', { detail: r.detail || '' }) : t.key(r.after ? 'js.index.disk_done' : 'js.index.disk_stopped');
            g.appendChild(tile(t.key('js.index.disk_last'), [el('span', { text: when(r.finished_at) }), el('div', { className: 'wl-small ' + (r.error ? 'text-warning' : 'text-muted'), text: words })]));
        }
        if (!r.active && s.why && s.why !== 'nothing') {
            g.appendChild(tile(t.key('js.index.disk_blocked'), [el('span', { className: 'wl-small text-warning', text: t.key('js.index.disk_why_' + s.why, { need: size(s.need), free: size(s.free) }) })]));
        }
        renderRun(s);
        $('btn-idx-disk-start').classList.toggle('d-hidden', !s.can_start);
        $('btn-idx-disk-stop').classList.toggle('d-hidden', !r.active || r.phase === 'hashes');
        $('btn-idx-disk-stop').disabled = r.stopping;
    }

    async function load() {
        const r = await apiCall('admin/index_disk');
        if (r && r.status) render(r.status);
        else if (!last) { const g = $('idx-disk-grid'); g.textContent = ''; g.appendChild(el('div', { className: 'wl-small text-muted', text: t.key('js.index.disk_failed') })); }
    }

    async function act(name, btn) {
        btn.disabled = true;
        const r = await apiCall('admin/index_disk', 'POST', { act: name });
        if (r && r.success) { showToast(t.key(name === 'start' ? 'js.index.disk_started' : 'js.index.disk_stopping'), 'success'); render(r.status); }
        else showToast((r && r.error) || t.key('js.index.disk_failed'), 'error');
        btn.disabled = false;
        await load();
        pollAgain();
    }

    $('btn-idx-disk-start').addEventListener('click', async (ev) => {
        const btn = ev.currentTarget;
        const s = last;
        if (!s) return;
        if (await confirmAction(t.key('js.index.disk_ask'), t.key('js.index.disk_ask_body', { need: size(s.need), free: size(s.free) }), { okLabel: t.key('js.index.disk_go') })) act('start', btn);
    });
    $('btn-idx-disk-stop').addEventListener('click', async (ev) => {
        const btn = ev.currentTarget;
        if (await confirmAction(t.key('js.index.disk_ask_stop'), t.key('js.index.disk_ask_stop_body'), { okLabel: t.key('js.index.disk_go_stop'), danger: true })) act('stop', btn);
    });
    const pollAgain = A.poll(load, () => (last && last.run.active ? 10000 : 120000));
    load().then(pollAgain);
})();
