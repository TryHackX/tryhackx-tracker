(function () {
    'use strict';

    const card = document.getElementById('sysctl-card');
    if (!card) return;
    const { apiCall, el, showToast, confirmAction, copyToClipboard, fmtDate } = window.AdminCommon;
    const { statusCard, operation, passwordWindow, previewWindow, note } = window.AdminCards;
    const { num, humanBytes } = window.SysctlUnits;

    const $ = (id) => document.getElementById(id);

    const state = {
        status: null, keys: null, suggest: null, armed: null,
        wanted: {},
        edited: new Set(),
        unit: {},
    };
    let rows = null;

    function pageSize() { return Math.max(1, Number((state.status || {}).page_size) || 4096); }
    function memTotalBytes() { return (Number((state.status || {}).mem_total_kb) || 0) * 1024; }

    const live = statusCard({
        body: $('sy-grid'), notes: $('sy-notes'), every: 15000, second: 4000, ask: () => apiCall('admin/sysctl_status'),
        take(j) {
            Object.assign(state, { status: j.status, keys: j.keys, suggest: j.suggest || {}, armed: j.armed || null, verdict: j.verdict || {}, advice: j.advice || [], confirmSeconds: j.confirm_seconds || 120,
                request: j.request || null, lastError: j.last_error || null, lastRevert: j.last_revert_at || 0, serverTime: j.server_time });
        },
        draw: render, failed() { rows = null; },
    });

    const kernel = (k) => String(((state.status || {}).values || {})[k] ?? '').trim().replace(/\s+/g, ' ');
    const before = (k) => (((state.status || {}).baseline || {}).values || {})[k];
    const want = (k) => (state.edited.has(k) ? state.wanted[k] : kernel(k));
    function typed(k, value) {
        state.wanted[k] = value;
        if (value === kernel(k)) state.edited.delete(k); else state.edited.add(k);
        paintButtons();
    }

    const makeRow = window.SysctlRows(state, { kernel, before, want, typed, pageSize, memTotalBytes });

    function build() {
        const g = $('sy-grid');
        rows = {};
        const box = el('div', { className: 'sy-rows' });
        ['rmem_max', 'rmem_default', 'udp_rmem_min', 'wmem_max', 'wmem_default', 'udp_wmem_min', 'netdev_max_backlog', 'udp_mem'].forEach(k => {
            const meta = (state.keys || {})[k];
            if (!meta) return;
            rows[k] = makeRow(k, meta);
            box.appendChild(rows[k].row);
        });
        g.replaceChildren(el('div', { id: 'sy-verdict', className: 'mb-2' }), box);
    }

    function paintVerdict() {
        const at = $('sy-verdict');
        at.textContent = '';
        if (!state.verdict || !state.verdict.known) return;
        const said = note(state.verdict.stale ? 'bad' : (state.verdict.asks ? 'info' : 'warn'), el('span', { text: state.verdict.text }));
        if (state.verdict.stale) {
            said.appendChild(el('div', { className: 'sy-verdict-acts' }, [el('button', { needs: 'owner', type: 'button', className: 'btn btn-sm btn-outline-warning',
                title: t.key('js.sysctl.restart_title'), onclick: restartForBuffer }, [Dom.glyph('bi-arrow-clockwise'), ' ', t.key('js.sysctl.restart_now')])]));
        }
        at.appendChild(said);
    }

    function paintButtons() {
        $('btn-sy-discard').disabled = !state.edited.size;
        $('btn-sy-restore').disabled = !keptKeys().length && !state.armed;
        const busy = !!(state.armed || state.request);
        $('btn-sy-arm').disabled = busy;
        $('btn-sy-arm').title = busy ? t.key('js.sysctl.one_at_a_time') : '';
    }

    function render() {
        const fresh = !rows;
        if (fresh) build();
        const st = state.status || {};
        $('sy-updated').textContent = st.mem_total_kb
            ? t.key('js.sysctl.machine_line', {ram: humanBytes(st.mem_total_kb * 1024), cpus: st.cpus, page: num(st.page_size)})
            : '';
        paintVerdict();
        Object.values(rows).forEach(r => r.paint(fresh));
        paintButtons();
        renderArmed();

        const notes = $('sy-notes');
        notes.textContent = '';
        if (state.lastError) {
            notes.appendChild(note('bad', t.key('js.sysctl.last_helper_error', {e: state.lastError})));
        }
        if (state.lastRevert && state.serverTime - state.lastRevert < 86400) {
            notes.appendChild(note('warn', t.key('js.sysctl.auto_reverted', {at: fmtDate(state.lastRevert)})));
        }
        (state.advice || []).filter(a => a.text !== (state.verdict || {}).text).forEach(a => {
            const box2 = note(a.level, el('span', { text: a.text }));
            if (a.command) {
                const row = el('div', { className: 'sy-verdict-acts' });
                row.appendChild(el('code', { className: 'sy-cmd', text: a.command }));
                const cp = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary' },
                    [Dom.glyph('bi-clipboard'), ' ', t.key('js.sysctl.copy')]);
                cp.addEventListener('click', () => {
                    copyToClipboard(a.command);
                    showToast(t.key('js.sysctl.command_copied'), 'success');
                });
                row.appendChild(cp);
                box2.appendChild(row);
            }
            notes.appendChild(box2);
        });
    }

    const restartForBuffer = () => operation({ endpoint: 'admin/restart_tracker', title: t.key('js.sysctl.restart_confirm_title'), sure: t.key('js.sysctl.restart_confirm_body'),
        how: { after: t.key('js.sysctl.restart_confirm_after'), okLabel: t.key('js.sysctl.restart_ok'), danger: true } }).then((r) => { if (r) setTimeout(live.again, 3000); });

    function renderArmed() {
        const wrap = $('sy-armed');
        const req = state.request;
        if (req && !state.armed) {
            wrap.classList.remove('d-hidden');
            $('sy-armed-text').textContent = t.key('js.sysctl.queued_' + ({ arm: 'arm', confirm: 'confirm', cancel: 'cancel', revert: 'revert' }[req.op] || 'arm'));
            $('sy-countdown').textContent = '';
            $('sy-armed-keys').replaceChildren(...(req.op === 'arm' ? req.pairs || [] : []).map(p => {
                const [k, v] = p.split('=');
                return el('div', { className: 'sy-armed-key', text: k + ': ' + shown(k, v.replace(/_/g, ' ')) });
            }));
            $('btn-sy-confirm').disabled = true;
            $('btn-sy-revert').classList.toggle('d-hidden', req.op !== 'arm');
            return;
        }
        if (!state.armed) { wrap.classList.add('d-hidden'); return; }
        wrap.classList.remove('d-hidden');
        $('btn-sy-confirm').disabled = !state.armed.all_landed;
        $('btn-sy-revert').classList.remove('d-hidden');
        $('sy-armed-text').textContent = state.armed.all_landed
            ? t.key('js.sysctl.armed_landed')
            : t.key('js.sysctl.armed_not_landed');
        const keys = $('sy-armed-keys');
        keys.textContent = '';
        Object.keys(state.armed.keys || {}).forEach(k => {
            const r = state.armed.keys[k];
            keys.appendChild(el('div', {
                className: 'sy-armed-key ' + (r.landed ? '' : 'sy-armed-key-bad'),
            }, [Dom.glyph(r.landed ? 'bi-check-lg' : 'bi-x-lg'),
                ' ' + k + ': ' + shown(k, r.got)].concat(r.landed ? [] : [' ', t.key('js.sysctl.asked_for', {v: r.wanted})])));
        });
        const waits = Number((state.status || {}).revert_units) > 0;
        keys.appendChild(el('div', { className: 'sy-armed-key ' + (waits ? '' : 'sy-armed-key-bad') }, [Dom.glyph(waits ? 'bi-check-lg' : 'bi-x-lg'),
            ' ', t.key(waits ? 'js.sysctl.revert_there' : 'js.sysctl.revert_gone')]));
        paintCountdown();
    }

    function paintCountdown() {
        const c = $('sy-countdown');
        if (!c || !state.armed) return;
        const left = Math.max(0, (state.armed.deadline || 0) - Math.floor(Date.now() / 1000));
        const worst = left + ((state.armed.watchdog === 'systemd') ? 5 : 60);
        c.textContent = left > 0
            ? t.key('js.sysctl.undo_in', { m: Math.floor(left / 60), s: (left % 60), w: Math.ceil(worst / 60),
               who: (state.armed.watchdog === 'systemd' ? t.key('js.sysctl.watchdog_systemd') : t.key('js.sysctl.watchdog_janitor')) })
            : t.key('js.sysctl.window_passed');
    }

    const changedPairs = () => Object.fromEntries([...state.edited].map(k => [k, String(state.wanted[k]).trim()]).filter(([, v]) => v !== ''));

    const shown = (k, raw) => window.SysctlUnits.shown(((state.keys || {})[k] || {}).unit, raw, pageSize());

    const askWindow = passwordWindow('sy', {
        endpoint: 'admin/sysctl_apply',
        copy: (op) => (op === 'confirm'
            ? { title: t.key('js.sysctl.keep_title'), text: t.key('js.sysctl.keep_text'), undo: el('div', { className: 'wl-small text-muted', text: t.key('js.sysctl.keep_undo') }), ok: t.key('js.sysctl.keep_it') }
            : { title: t.key('js.sysctl.apply_for_minutes', { n: Math.round((state.confirmSeconds || 120) / 60) }), text: t.key('js.sysctl.arm_text', { n: Object.keys(changedPairs()).length }), ok: t.key('js.sysctl.apply_now'),
                undo: Object.entries(changedPairs()).map(([k, v]) => el('div', { className: 'wl-small', text: state.keys[k].sysctl + ': ' + shown(k, kernel(k)) + '  →  ' + shown(k, v) })) }),
        body: (op) => (op !== 'arm' ? {} : { values: changedPairs(), ack: [...$('sy-modal-acks').querySelectorAll('input:checked')].map((c) => c.dataset.ackKey).filter(Boolean),
            ...($('sy-ack-watchdog') && $('sy-ack-watchdog').checked ? { ack_no_watchdog: true } : {}) }),
        done(op) { if (op === 'arm') state.edited.clear(); live.again(); },
    });
    const tick = (id, words, key) => el('div', { className: 'form-check' }, [el('input', { type: 'checkbox', className: 'form-check-input', id, 'data-ack-key': key }), el('label', { className: 'form-check-label wl-small', htmlFor: id, text: words })]);

    let warned = 0;
    function ask(op) {
        const pairs = changedPairs(), names = Object.keys(pairs), mine = ++warned;
        if (op === 'arm' && !names.length) { showToast(t.key('js.sysctl.nothing_different'), 'info'); return; }
        $('sy-modal-warnings').textContent = '';
        $('sy-modal-acks').replaceChildren(...(op !== 'arm' ? [] : names.filter((k) => state.keys[k].ack).map((k) => tick('sy-ack-' + k, t.key('js.sysctl.ack_text', { key: state.keys[k].sysctl }), k))
            .concat(state.status && !state.status.systemd_run ? [tick('sy-ack-watchdog', t.key('js.sysctl.ack_no_watchdog'))] : [])));
        askWindow(op);
        if (op !== 'arm') return;
        apiCall('admin/sysctl_apply', 'POST', { op: 'preview', values: pairs }).then((r) => {
            if (mine === warned) $('sy-modal-warnings').replaceChildren(...(r.warnings || []).concat(r.error || []).map((w) => note('warn', w, 'mb-2')));
        });
    }

    const keptKeys = () => Object.keys((state.status || {}).managed || {});

    function discard() {
        state.edited.clear();
        render();
        showToast(t.key('js.sysctl.reset_done'), 'success');
    }

    async function send(op) {
        const r = await apiCall('admin/sysctl_apply', 'POST', { op: op });
        showToast(r.success ? (r.message || t.key('js.sysctl.queued')) : (r.error || t.key('js.common.failed')), r.success ? 'success' : 'danger');
        live.again();
    }

    async function restoreAll() {
        const lines = keptKeys().map(k => state.keys[k].sysctl + ': ' + humanOnly(k, kernel(k)) + ' → ' + humanOnly(k, before(k)));
        if (await confirmAction(t.key('js.sysctl.revert_title'), t.key('js.sysctl.revert_body'), { code: lines.join('\n'), okLabel: t.key('js.sysctl.revert_ok'), danger: true })) send('revert');
    }
    const humanOnly = (k, raw) => shown(k, raw).replace(/ \(.*$/, '');

    async function preview() {
        const pairs = changedPairs();
        if (!Object.keys(pairs).length) { showToast(t.key('js.sysctl.nothing_different'), 'info'); return; }
        const r = await apiCall('admin/sysctl_apply', 'POST', { op: 'preview', values: pairs });
        previewWindow('sy', r.file || t.key('js.sysctl.file_preview'), r.content || r.error || t.key('js.sysctl.nothing_paren'));
    }

    function useSuggested() {
        const s = state.suggest || {};
        const names = Object.keys(s);
        if (!names.length) {
            showToast(t.key('js.sysctl.no_suggestions'), 'info');
            return;
        }
        names.forEach(k => { typed(k, String(s[k].value)); });
        rows = null;
        render();
        showToast(t.key('js.sysctl.filled_in', {n: names.length}), 'success');
    }

    $('btn-sy-arm').addEventListener('click', () => ask('arm'));
    $('btn-sy-confirm').addEventListener('click', () => ask('confirm'));
    $('btn-sy-revert').addEventListener('click', () => send('cancel'));
    $('btn-sy-preview').addEventListener('click', preview);
    $('btn-sy-discard').addEventListener('click', discard);
    $('btn-sy-restore').addEventListener('click', restoreAll);
    $('btn-sy-suggest').addEventListener('click', useSuggested);
    live.start();
    setInterval(paintCountdown, 1000);
})();
