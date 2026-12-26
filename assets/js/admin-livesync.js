(function () {
    'use strict';
    const { apiCall, el, badge, kv, showToast, confirmAction, fmtDate } = window.AdminCommon;
    const { statusCard, operation, note } = window.AdminCards;
    const $ = (id) => document.getElementById(id);
    if (!$('livesync-card')) return;

    let said = {};
    const live = statusCard({
        body: $('ls-body'), notes: $('ls-notes'), ask: () => apiCall('admin/livesync_apply', 'POST', { op: 'status' }),
        fault: (r) => (r.success ? null : r.error || t.key('js.livesync.status_read_failed')), take(r) { said = r; }, draw: render,
    });

    function render() {
        const st = said.status || {}, body = $('ls-body');
        body.textContent = '';
        const grid = el('div', { className: 'wl-status-grid' });

        const armed = !!st.armed;
        grid.appendChild(kv(t.key('js.livesync.state'), [
            badge(armed ? t.key('js.livesync.on') : t.key('js.livesync.off'), armed ? 'wl-b-ok' : 'wl-b-muted'),
            ' ',
            el('span', { className: 'wl-small text-muted',
                text: armed ? t.key('js.livesync.state_armed') : t.key('js.livesync.state_own_cmdline') }),
        ]));
        grid.appendChild(kv(t.key('js.livesync.tunnel'), [
            el('span', { text: armed ? st.bind_ip + ' → ' + st.peer : '—' }),
            ' ',
            st.iface ? badge(st.iface, st.iface_is_tunnel ? 'wl-b-ok' : 'wl-b-bad') : (armed ? badge(t.key('js.livesync.no_interface'), 'wl-b-warn') : ''),
        ]));
        grid.appendChild(kv(t.key('js.livesync.sync_port'), [
            el('span', { text: st.port ? 'UDP ' + st.port + ', ' + st.group : '—' }), ' ',
            st.listening ? badge(t.key('js.livesync.listening_on', {addr: st.listening}), 'wl-b-ok')
                         : badge(armed ? t.key('js.livesync.not_listening') : t.key('js.livesync.not_armed'), armed ? 'wl-b-bad' : 'wl-b-muted'),
        ]));
        grid.appendChild(kv('WireGuard', st.wg_ifaces && st.wg_ifaces.length
            ? [el('span', { text: st.wg_ifaces.join(', ') })]
            : [badge(t.key('js.livesync.none_found'), 'wl-b-warn'), ' ',
               el('span', { className: 'wl-small text-muted', text: t.key('js.livesync.port_only_in_tunnel') })]));
        if (st.at) grid.appendChild(kv(t.key('js.livesync.checked'), [el('span', { className: 'wl-small text-muted', text: fmtDate(st.at) })]));
        body.appendChild(grid);

        const notes = $('ls-notes');
        notes.textContent = '';
        (said.warnings || []).forEach(w => notes.appendChild(note('bad', w)));
        if (armed && st.listening) notes.appendChild(note('info', t.key('js.livesync.watch_counter')));
        if (st.by_hand) notes.appendChild(note('warn', t.key('js.livesync.by_hand', { file: st.by_hand })));
        if (!armed && !(st.wg_ifaces || []).length) {
            notes.appendChild(note('info', t.key('js.livesync.no_tunnel_note')));
        }
        $('btn-ls-arm').disabled = armed && !st.differs;
        $('btn-ls-off').disabled = !armed;
    }

    async function plan() {
        const r = await apiCall('admin/livesync_apply', 'POST', { op: 'plan' });
        if (!r || !r.success) { showToast((r && r.error) || t.key('js.livesync.refused'), 'error'); return; }
        await confirmAction(t.key('js.livesync.plan_title'), t.key('js.livesync.plan_body'),
            { code: (r.files || []).join('\n') + '\n\n' + (r.lines || ''), after: t.key('js.livesync.plan_after'),
              okLabel: t.key('js.livesync.understood'), danger: false });
    }

    const change = (name, op, danger) => operation({ card: live, endpoint: 'admin/livesync_apply', body: { op },
        title: t.key('js.livesync.' + name + '_title'), sure: t.key('js.livesync.' + name + '_body'), how: { okLabel: t.key('js.livesync.' + name + '_ok'), danger } });

    $('btn-ls-plan').addEventListener('click', plan);
    $('btn-ls-arm').addEventListener('click', () => change('arm', 'apply', true));
    $('btn-ls-off').addEventListener('click', () => change('disarm', 'revert', false));
    live.start();
})();
