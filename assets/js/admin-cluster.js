(function () {
    'use strict';

    const card = document.getElementById('cluster-card');
    if (!card) return;
    const { apiCall, el, badge, showToast } = window.AdminCommon;
    const { statusCard, operation, passwordForm, note } = window.AdminCards;

    const $ = (id) => document.getElementById(id);
    const state = { roster: null, propose: null, announce: [], warnings: [] };

    const live = statusCard({
        body: $('cl-body'), notes: $('cl-notes'), every: 20000, ask: () => apiCall('admin/ot_cluster_status'),
        take(j) {
            Object.assign(state, { roster: j.roster || {}, propose: j.propose || {}, announce: j.announce || [], warnings: j.warnings || [], waiting: j.waiting || [],
                lastChange: j.last_change || null, autoLimiter: !!j.auto_limiter_on, perfNote: j.perf_scope_note || '' });
        },
        draw: render,
    });

    function instanceRow(i, isPrimary) {
        const row = el('div', { className: 'sy-row' });

        const left = el('div', { className: 'sy-key' });
        left.appendChild(el('div', { className: 'sy-key-label', text: isPrimary ? t.key('js.cluster.primary') : String(i.name || '?') }));
        left.appendChild(el('code', { className: 'sy-key-name', text: String(i.unit || '') }));
        left.appendChild(el('div', { className: 'sy-key-what', text: isPrimary
            ? t.key('js.cluster.primary_what')
            : t.key('js.cluster.extra_what') }));
        row.appendChild(left);

        const mid = el('div', { className: 'sy-now' });
        const active = String(i.state || '') === 'active';
        mid.appendChild(el('div', {}, [badge(active ? t.key('js.cluster.running') : (i.state || t.key('js.cluster.unknown')), active ? 'wl-b-ok' : 'wl-b-bad')]));
        mid.appendChild(el('div', { className: 'sy-now-raw' },
            [t.key('js.cluster.ports', { udp: i.udp_port || '?', tcp: i.tcp_port || '?' }), i.workers ? t.key('js.cluster.workers', { n: i.workers }) : '']));
        if (!isPrimary && i.running_build && i.conf_mode && i.running_build !== 'unknown'
            && i.conf_mode !== 'unknown' && i.running_build !== i.conf_mode) {
            mid.appendChild(el('div', { className: 'sy-now-base text-warning',
                text: t.key('js.cluster.build_drift', { build: i.running_build, mode: i.conf_mode }) }));
        } else if (!isPrimary && i.conf_mode) {
            mid.appendChild(el('div', { className: 'sy-now-base', text: t.key('js.cluster.mode', { mode: i.conf_mode }) }));
        }
        row.appendChild(mid);

        const act = el('div', { className: 'sy-ctl' });
        if (isPrimary) {
            act.appendChild(el('div', { className: 'wl-small text-muted', text: t.key('js.cluster.managed_by_installer') }));
        } else {
            const restart = el('button', { needs: 'owner', className: 'btn btn-sm btn-outline-warning me-1', type: 'button' },
                [Dom.glyph('bi-bootstrap-reboot'), ' ', t.key('js.cluster.restart')]);
            restart.addEventListener('click', () => op('restart', i.name));
            const remove = el('button', { needs: 'owner', className: 'btn btn-sm btn-outline-danger', type: 'button' },
                [Dom.glyph('bi-trash'), ' ', t.key('js.cluster.remove')]);
            remove.addEventListener('click', () => op('remove', i.name));
            act.appendChild(restart);
            act.appendChild(remove);
        }
        row.appendChild(act);
        return row;
    }

    function render() {
        const b = $('cl-body');
        b.textContent = '';
        const r = state.roster || {};
        const list = (r.instances || []);
        const n = list.length, few = n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 10 || n % 100 >= 20);
        $('cl-updated').textContent = n
            ? t.key(n === 1 ? 'js.cluster.extra_one' : (few ? 'js.cluster.extra_few' : 'js.cluster.extra_many'), { n: n })
            : t.key('js.cluster.no_extras');

        const rows = el('div', { className: 'sy-rows' });
        if (r.primary && r.primary.unit) rows.appendChild(instanceRow(r.primary, true));
        list.forEach(i => rows.appendChild(instanceRow(i, false)));
        b.appendChild(rows);

        if (!list.length) {
            b.appendChild(note('info', t.key('js.cluster.no_extras_note')));
        }

        if (state.announce && state.announce.length) {
            const box = note('info');
            box.appendChild(el('div', { text: t.key('js.cluster.announce_urls') }));
            box.appendChild(el('pre', { className: 'nl-preview mt-1', text: state.announce.join('\n') }));
            b.appendChild(box);
        }

        const notes = $('cl-notes');
        notes.textContent = '';
        state.waiting.forEach(w => notes.appendChild(note('info', w.op === 'create' ? t.key('js.cluster.waits_create', { name: w.name }) : t.key('js.cluster.waits_remove', { name: w.name }))));
        if (state.lastChange && !state.lastChange.ok) {
            notes.appendChild(note('bad', state.lastChange.op === 'create'
                ? t.key('js.cluster.create_failed', { name: state.lastChange.name, why: state.lastChange.error })
                : t.key('js.cluster.remove_failed', { name: state.lastChange.name, why: state.lastChange.error })));
        }
        (state.warnings || []).forEach(w => {
            notes.appendChild(note(w.level === 'danger' ? 'bad' : 'warn', w.text));
        });
        if (state.autoLimiter) {
            notes.appendChild(note('bad', t.key('js.cluster.auto_limiter')));
        }
        if (state.perfNote && list.length) {
            notes.appendChild(note('warn', state.perfNote));
        }
    }

    function op(kind, name) {
        const remove = kind === 'remove';
        operation({ card: live, endpoint: 'admin/ot_cluster_apply', body: { op: kind, name }, why: t.key('js.cluster.password_why'),
            title: t.key(remove ? 'js.cluster.remove_title' : 'js.cluster.restart_title', { name }), sure: t.key(remove ? 'js.cluster.remove_what' : 'js.cluster.restart_what'),
            how: { okLabel: t.key(remove ? 'js.cluster.remove' : 'js.cluster.restart'), danger: true } });
    }

    function openAdd() {
        const p = state.propose || {};
        $('cl-name').value = '';
        $('cl-udp').value = p.udp || '';
        $('cl-tcp').value = p.tcp || '';
        $('cl-affinity').value = '';
        $('cl-workers').value = '0';
        $('cl-password').value = '';
        $('cl-add-alert').textContent = '';
        const plan = $('cl-plan');
        plan.textContent = '';
        plan.appendChild(el('div', { className: 'wl-small text-muted',
            text: p.udp ? t.key('js.cluster.suggested_ports', { why: p.why }) : t.key('js.cluster.no_port', { why: p.why || t.key('js.cluster.unknown') }) }));
        bootstrap.Modal.getOrCreateInstance($('clAddModal')).show();
    }

    async function planPorts() {
        const box = $('cl-plan');
        box.textContent = '';
        const r = await apiCall('admin/ot_cluster_apply', 'POST', {
            op: 'plan', name: $('cl-name').value.trim(),
            udp: parseInt($('cl-udp').value, 10) || 0, tcp: parseInt($('cl-tcp').value, 10) || 0,
        });
        const res = r.result || {};
        if (r.success) {
            box.appendChild(note('info', t.key('js.cluster.ports_free')));
        } else {
            box.appendChild(note('bad', res.problems || r.error || t.key('js.cluster.refused')));
        }
        if (res.warnings) box.appendChild(el('div', { className: 'wl-small text-muted', text: res.warnings }));
    }

    passwordForm({
        form: 'cl-add-form', ok: 'cl-add-ok', alert: 'cl-add-alert', window: 'clAddModal', endpoint: 'admin/ot_cluster_apply', working: t.key('js.cluster.creating'), done: live.again,
        body: () => ({ op: 'create', name: $('cl-name').value.trim(), udp: parseInt($('cl-udp').value, 10) || 0, tcp: parseInt($('cl-tcp').value, 10) || 0,
            affinity: $('cl-affinity').value.trim(), workers: parseInt($('cl-workers').value, 10) || 0, password: $('cl-password').value }),
    });

    async function reloadAll() {
        const r = await apiCall('admin/ot_cluster_apply', 'POST', { op: 'reload' });
        showToast(r.success ? (r.message || t.key('js.cluster.reloaded')) : (r.error || t.key('js.common.failed')), r.success ? 'success' : 'danger');
        live.again();
    }

    $('btn-cl-add').addEventListener('click', openAdd);
    $('btn-cl-reload').addEventListener('click', reloadAll);
    $('btn-cl-plan').addEventListener('click', planPorts);
    live.start();
})();
