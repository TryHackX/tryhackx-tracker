(function () {
    'use strict';
    const { apiCall, el, iconBtn, showToast, confirmAction, promptModal, renderPagination, fmtBytes, fmtDate, snapIcons, waiting } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const WL = window.WL;
    const { turn } = WL;

    const WR = { status: 'open', page: 1 };
    async function loadRequests(badgeOnly) {
        const mine = turn(badgeOnly ? 'requests-badge' : 'requests');
        const r = await apiCall('admin/wl_requests&status=' + (badgeOnly ? 'open' : WR.status) + '&page=' + (badgeOnly ? 1 : WR.page));
        if (!mine() || !r.success) return;
        $('tab-badge-requests').textContent = r.open ? String(r.open) : '';
        if (r.on) waiting('admin-whitelist', 'requests', r.open);
        if (badgeOnly) return;
        $('wr-total').textContent = t.key('js.wl.rq_total', { n: t.num(r.total) });
        const box = $('wr-body');
        box.textContent = '';
        if (!r.on) box.appendChild(el('div', { className: 'wl-small text-warning mb-2', text: t.key('js.wl.rq_off') }));
        if (!r.rows.length) {
            box.appendChild(el('div', { className: 'wl-small text-muted py-3', text: t.key('js.wl.rq_none') }));
            renderPagination($('wr-pagination'), { total: 0, page: 1, pages: 1, onPage: () => {} });
            return;
        }
        const act = async (row, op) => {
            const removal = row.kind === 'remove';
            const name = row.name || row.info_hash;
            let reply = '';
            if (op === 'reject') {
                const v = await promptModal(removal
                    ? { title: t.key('js.wl.rq_keep_title', { name }), label: t.key('js.wl.rq_keep_label'), placeholder: t.key('js.wl.rq_keep_ph'), maxlength: 300 }
                    : { title: t.key('js.wl.rq_reject_title', { name }), label: t.key('js.wl.rq_reply_label'), placeholder: t.key('js.wl.rq_reply_ph'), maxlength: 300 });
                if (v === null || v === undefined) return;
                reply = String(v);
            } else if (!await (removal ? confirmAction(t.key('js.wl.rq_remove'), t.key('js.wl.rq_remove_confirm', { name }))
                : confirmAction(t.key('js.wl.rq_approve'), t.key('js.wl.rq_approve_confirm', { name })))) {
                return;
            }
            const j = await apiCall('admin/wl_request_act', 'POST', { id: row.id, op, reply });
            showToast(j && j.success ? t.key('js.common.done') : ((j && j.error) || t.key('js.common.failed')), j && j.success ? 'success' : 'danger');
            loadRequests();
        };
        const tb = el('tbody', {});
        r.rows.forEach(row => {
            const acts = el('td', { className: 'wl-actions' });
            const removal = row.kind === 'remove';
            if (row.status === 'open' && removal && r.manage.remove) {
                acts.appendChild(iconBtn('bi-trash', t.key('js.wl.rq_remove'), 'btn-outline-danger', () => act(row, 'approve'), 'admin/wl_request_act'));
                acts.appendChild(iconBtn('bi-shield-check', t.key('js.wl.rq_keep'), 'btn-outline-success', () => act(row, 'reject'), 'admin/wl_request_act'));
            } else if (row.status === 'open' && !removal && r.manage.add) {
                acts.appendChild(iconBtn('bi-check-lg', t.key('js.wl.rq_approve'), 'btn-outline-success', () => act(row, 'approve'), 'admin/wl_request_act'));
                acts.appendChild(iconBtn('bi-x-lg', t.key('js.wl.reject'), 'btn-outline-warning', () => act(row, 'reject'), 'admin/wl_request_act'));
            }
            acts.appendChild(iconBtn('bi-box-arrow-up-right', t.key('js.wl.rq_open_info'), 'btn-outline-info', () => window.open((document.body.dataset.site || '') + '?action=search&hash=' + encodeURIComponent(row.info_hash), '_blank', 'noopener')));
            const notes = (removal && row.note ? [{ who: row.client || '—', note: row.note }] : row.votes || []).filter(v => v.note)
                .map(v => el('div', { className: 'wl-small' }, [el('strong', {}, [v.who || t.key('js.comments.deleted_account'), ': ']), v.note]));
            const who = (row.votes || []).map(v => v.who || t('js.comments.deleted_account'));
            const stats = [];
            if (row.seeders !== null) stats.push(t.key('js.wl.rq_seeders', { n: t.num(row.seeders) }));
            if (row.total_size) stats.push(fmtBytes(row.total_size));
            if (row.last_seen) stats.push(t.key('js.wl.rq_seen', { date: fmtDate(row.last_seen) }));
            if (!stats.length) stats.push(removal ? '—' : t.key('js.wl.rq_gone_index'));
            const swarm = stats.flatMap((s, i) => (i ? [' · ', s] : [s]));
            tb.appendChild(el('tr', { 'data-id': row.info_hash }, [
                el('td', { className: 'wl-name-cell' }, [el('div', { className: 'wr-name', text: row.name || row.info_hash }),
                    el('div', { className: 'wl-small text-muted font-mono', text: row.info_hash }), ...notes,
                    el('div', { className: 'bk-on-phone wl-small text-muted' }, [...swarm, ' · ', fmtDate(row.created_at)]),
                    removal ? el('div', { className: 'bk-on-phone' }, [el('span', { className: 'wl-badge wl-b-warn' }, t.key('js.wl.rq_remove_badge'))]) : null]),
                removal
                    ? el('td', {}, [el('span', { className: 'wl-badge wl-b-warn' }, t.key('js.wl.rq_remove_badge')), el('div', { className: 'wl-small text-muted', text: row.client || '—' })])
                    : el('td', {}, [el('span', { className: 'wl-badge wl-b-pending', title: who.join(', ') }, t.plural(row.supporters, 'js.wl.rq_people')),
                        el('div', { className: 'wl-small text-muted', text: who.slice(0, 3).join(', ') + (who.length > 3 ? '…' : '') })]),
                el('td', { className: 'wl-small' }, swarm),
                el('td', { className: 'wl-small' }, [el('div', { text: fmtDate(row.created_at) }),
                    row.decided_at ? el('div', { className: 'text-muted', text: t.key('js.wl.rq_decided', { date: fmtDate(row.decided_at), who: row.decided_name || '—' }) }) : null,
                    row.reply ? el('div', { className: 'text-muted', text: row.reply }) : null]),
                acts,
            ]));
        });
        box.appendChild(el('div', { className: 'table-responsive' }, el('table', { className: 'table table-dark table-hover wl-table dash-table wr-table' }, [
            el('thead', {}, el('tr', {}, [el('th', { text: t.key('js.wl.rq_col_torrent') }), el('th', { text: t.key('js.wl.rq_col_people') }),
                el('th', { text: t.key('js.wl.lbl_swarm') }), el('th', { text: t.key('js.wl.rq_col_when') }), el('th', { className: 'th-actions', text: t.key('js.wl.rq_col_actions') })])),
            tb,
        ])));
        snapIcons(tb);
        renderPagination($('wr-pagination'), { total: r.total, page: r.page, pages: r.pages, onPage: (p) => { WR.page = p; loadRequests(); } });
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('#wr-status [data-status]').forEach(b => b.addEventListener('click', () => {
            WR.status = b.dataset.status;
            WR.page = 1;
            document.querySelectorAll('#wr-status [data-status]').forEach(x => x.classList.toggle('active', x === b));
            loadRequests();
        }));
        loadRequests(true);
    });

    Object.assign(WL, { loadRequests });
})();
