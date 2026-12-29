(function () {
    'use strict';
    const { apiCall, esc } = window.AdminCommon;
    const RP = window.RP;
    const { listOf, updateBadge, escAttr, openButton, sorting, tableLoading, tableFailed, STATE_ROW, renderPagination, showToast, renderMessage, showForget, confirmAction, handleForget, hasTorrentTabs } = RP;

    let appealField = null;
    function appealBox() {
        if (!appealField) {
            appealField = window.AdminCommon.adminRichField({ textId: 'appeal-response-msg', formatId: 'appeal-response-format', rows: 3, compact: true,
                maxLength: 2000, countMax: 2000, placeholder: t.key('js.reports.appeal_response_ph') });
            document.getElementById('appeal-response-rich').appendChild(appealField.el);
        }
        return appealField;
    }

    let currentAppeal = null;

    async function loadAppealsBadge() {
        const json = await apiCall('admin/fetch_appeals&page=1');
        if (listOf(json, 'appeals')) updateBadge('appeals-badge', json.pending_count);
    }

    function appealRow(a) {
        const statusMap = { pending: 'badge-pending', accepted: 'badge-reviewed', rejected: 'badge-blocked' };
        const labelMap = { pending: t.key('js.reports.status_pending'), accepted: t.key('js.reports.status_accepted'), rejected: t.key('js.reports.status_rejected') };
        const badge = `<span class="badge-table ${statusMap[a.status] || 'badge-pending'}">${esc(labelMap[a.status] || a.status)}</span>`;
        const typeBadge = a.appeal_type === 'block'
            ? '<span class="badge-table badge-type-block">' + esc(t.key('js.reports.type_block')) + '</span>'
            : '<span class="badge-table badge-type-unblock">' + esc(t.key('js.reports.type_unblock')) + '</span>';
        const shortMsg = a.message ? (a.message.length > 50 ? esc(a.message.substring(0, 50)) + '…' : esc(a.message)) : '';
        const rid = parseInt(a.report_id, 10) || 0;
        return `
    <tr data-id="${a.id}">
        <td class="dash-id">${esc(String(a.id))}</td>
        <td title="${escAttr(a.name)}">${esc(a.name)}</td>
        <td title="${escAttr(a.email)}"><small>${esc(a.email)}</small></td>
        <td class="col-desc" title="${escAttr(a.message)}"><small>${shortMsg}</small></td>
        <td class="col-badge">${typeBadge}</td>
        <td>${rid ? '<a href="#" class="text-info" data-appeal-report="' + rid + '">#' + rid + '</a>' : '—'}</td>
        <td class="hash-cell hash-copy"${t.ah('title', 'js.reports.click_to_copy', {hash: a.infoHash})} data-copy-hash="${escAttr(a.infoHash)}">${esc(a.infoHash)}</td>
        <td title="${escAttr(a.ip)}"><small>${esc(a.ip)}</small></td>
        <td class="col-badge">${badge}</td>
        <td class="dash-date"><small>${esc(window.AdminCommon.fmtDate(a.timestamp))}</small></td>
        <td class="td-actions">${openButton('appeal', a.id)}</td>
    </tr>`;
    }

    async function loadAppeals() {
        const sortParam = sorting.serialize() || 'date:desc';
        const params = new URLSearchParams({ page: RP.currentPage, sort: sortParam });
        if (RP.source === 'appeal_archives') params.set('source', 'archives');
        if (RP.searchTerm) params.set('search', RP.searchTerm);
        if (RP.filterStatus !== 'all') params.set('status', RP.filterStatus);

        const tbody = document.getElementById('reports-body');
        const totalEl = document.getElementById('total-count');
        const seq = ++RP.tableSeq;
        tableLoading(tbody);
        const json = await apiCall('admin/fetch_appeals&' + params.toString());
        if (seq !== RP.tableSeq) return;
        const appeals = listOf(json, 'appeals');
        if (!appeals) { tableFailed(json); return; }
        RP.currentPage = json.page;

        updateBadge('appeals-badge', json.pending_count);

        if (appeals.length === 0) {
            tbody.innerHTML = '<tr class="' + STATE_ROW + '"><td colspan="11" class="text-center py-4 table-empty-state">' + esc(t.key('js.reports.no_appeals')) + '</td></tr>';
            totalEl.textContent = t.key('js.reports.total', {n: t.num(json.total)});
            document.getElementById('pagination').innerHTML = '';
            return;
        }

        totalEl.textContent = t.key('js.reports.total', {n: t.num(json.total)});

        tbody.innerHTML = appeals.map(appealRow).join('');

        renderPagination(json.total, json.page, json.pages);
    }

    async function openAppealModal(id) {
        const appealSource = RP.source === 'appeal_archives' ? '&source=archives' : '';
        const json = await apiCall('admin/fetch_appeals&id=' + id + appealSource);
        if (!json.appeal) {
            if (!json.__expired && json.error) showToast('error', json.error);
            return;
        }

        currentAppeal = json.appeal;
        const a = currentAppeal;

        const appealType = a.appeal_type || 'unblock';
        const typeBadge = appealType === 'block'
            ? '<span class="badge-table badge-type-block badge-type-lg">' + esc(t.key('js.reports.block_request')) + '</span>'
            : '<span class="badge-table badge-type-unblock badge-type-lg">' + esc(t.key('js.reports.unblock_request')) + '</span>';
        const statusLabels = { pending: t.key('js.reports.status_pending'), accepted: t.key('js.reports.status_accepted'), rejected: t.key('js.reports.status_rejected') };

        document.getElementById('appeal-modal-info').innerHTML = `
        <div class="report-info-grid">
            <p><strong>${esc(t.key('js.reports.lbl_appeal_id'))}:</strong> ${esc(String(a.id))} ${typeBadge}</p>
            <p><strong>${esc(t.key('js.reports.col_name'))}:</strong> ${esc(a.name)}</p>
            <p><strong>${esc(t.key('js.reports.col_email'))}:</strong> ${esc(a.email)}</p>
            <p><strong>${esc(t.key('js.reports.lbl_report_no'))}:</strong> ${a.report_id ? '<a href="#" class="text-info" data-appeal-report="' + (parseInt(a.report_id, 10) || 0) + '">#' + (parseInt(a.report_id, 10) || 0) + '</a>' : '—'}</p>
            <p><strong>${esc(t.key('js.reports.lbl_hash'))}:</strong> <code class="text-info">${esc(a.infoHash)}</code></p>
            <p><strong>${esc(t.key('js.reports.col_ip'))}:</strong> ${esc(a.ip)} &nbsp; <strong>${esc(t.key('js.reports.col_date'))}:</strong> ${esc(window.AdminCommon.fmtDate(a.timestamp))}</p>
            <p><strong>${esc(t.key('js.reports.col_status'))}:</strong> ${esc(statusLabels[a.status] || a.status)}</p>
        </div>
        <div class="report-message-block">
            <p class="msg-block-header">${esc(t.key('js.reports.appeal_message'))}</p>
            <div class="report-message-content">${renderMessage(a.message)}</div>
        </div>
        ${RP.source !== 'appeal_archives' && (a.others || []).length ? '<div class="report-message-block"><p class="msg-block-header">' + esc(t.key('js.reports.others_head')) + '</p><div class="d-flex flex-wrap gap-2">'
                + a.others.map(o => '<button type="button" class="btn btn-sm btn-outline-info" data-appeal-id="' + (parseInt(o.id, 10) || 0) + '">#' + (parseInt(o.id, 10) || 0) + ' ' + esc(o.name) + ' · '
                + esc(t.key(o.appeal_type === 'block' ? 'js.reports.block_request' : 'js.reports.unblock_request')) + '</button>').join('') + '</div></div>' : ''}
        ${a.admin_response ? '<div class="report-message-block admin-response"><p class="msg-block-header admin-response">' + esc(t.key('js.reports.admin_response')) + '</p><div class="report-message-content">' + (a.admin_response_html || renderMessage(a.admin_response)) + '</div></div>' : ''}
    `;

        const isPending = a.status === 'pending';
        const isArchiveView = RP.source === 'appeal_archives';

        const responseHr = document.getElementById('appeal-response-hr');
        const responseHeader = document.getElementById('appeal-response-header');
        const canPutBack = isArchiveView && a.status === 'accepted' && a.hash_blocked === (appealType === 'block');
        document.getElementById('appeal-put-back-row').classList.toggle('d-hidden', !canPutBack);
        document.getElementById('appeal-put-back').checked = false;
        document.querySelectorAll('[data-put-back]').forEach(s => s.classList.toggle('d-hidden', s.dataset.putBack !== appealType));
        showForget('appeal-forget', isArchiveView ? a : null);

        if (isArchiveView) {
            document.getElementById('appeal-modal-actions').style.display = '';
            document.getElementById('appeal-accept').style.display = 'none';
            document.getElementById('appeal-reject').style.display = 'none';
            document.getElementById('appeal-restore').style.display = '';
            appealBox().el.style.display = 'none';
            if (responseHr) responseHr.style.display = 'none';
            if (responseHeader) responseHeader.style.display = 'none';
        } else if (isPending) {
            document.getElementById('appeal-modal-actions').style.display = '';
            document.getElementById('appeal-accept').style.display = '';
            document.getElementById('appeal-reject').style.display = '';
            document.getElementById('appeal-restore').style.display = 'none';
            appealBox().el.style.display = '';
            if (responseHr) responseHr.style.display = '';
            if (responseHeader) responseHeader.style.display = '';
        } else {
            document.getElementById('appeal-modal-actions').style.display = 'none';
            appealBox().el.style.display = 'none';
            if (responseHr) responseHr.style.display = 'none';
            if (responseHeader) responseHeader.style.display = 'none';
        }

        appealBox().reset();
        window.AdminCommon.dialogAlert('appeal-modal-alert');

        const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('appealModal'));
        modal.show();
    }

    async function handleResolveAppeal(status) {
        if (!currentAppeal) return;
        const appealType = currentAppeal.appeal_type || 'unblock';
        const others = (currentAppeal.others || []).filter(o => status === 'rejected' || (o.appeal_type || 'unblock') === appealType).length;
        const ask = status === 'accepted' ? 'js.reports.confirm_accept_appeal' : 'js.reports.confirm_reject_appeal';
        if (!await confirmAction(others ? t.key(ask + '_others', { n: others }) : t.key(ask), !(status === 'accepted' && appealType !== 'block'))) return;

        const body = {
            id: currentAppeal.id,
            status: status,
            admin_response: appealBox().getValue().trim(),
            admin_response_format: appealBox().getFormat(),
        };

        if (status === 'accepted') {
            if (appealType === 'block') {
                body.do_block = true;
            } else {
                body.unblock = true;
            }
        }

        const json = await apiCall('admin/resolve_appeal', 'POST', body);
        if (json.success) {
            bootstrap.Modal.getInstance(document.getElementById('appealModal')).hide();
            let extra = '';
            if (json.unblocked) extra += t.key('js.reports.extra_hash_unblocked');
            if (json.blocked) extra += t.key('js.reports.extra_hash_blocked');
            if (json.auto_closed > 0) extra += t.key('js.reports.extra_auto_closed', {n: json.auto_closed});
            showToast('success', json.message + extra);
            loadAppeals();
            loadAppealsBadge();
            RP.refreshTrackerWarnings();
        } else {
            window.AdminCommon.dialogAlert('appeal-modal-alert', json.error || t.key('js.reports.error'));
        }
    }

    async function handleRestoreAppeal() {
        if (!currentAppeal) return;
        if (!await confirmAction(t.key('js.reports.confirm_restore_appeal'), false)) return;

        const json = await apiCall('admin/restore_appeal', 'POST', { id: currentAppeal.id, put_back: document.getElementById('appeal-put-back').checked });
        if (json.success) {
            bootstrap.Modal.getInstance(document.getElementById('appealModal')).hide();
            showToast('success', json.message || t.key('js.reports.appeal_restored'));
            loadAppeals();
            loadAppealsBadge();
        } else {
            window.AdminCommon.dialogAlert('appeal-modal-alert', json.error || t.key('js.reports.error'));
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.getElementById('appeal-accept').addEventListener('click', () => handleResolveAppeal('accepted'));
        document.getElementById('appeal-reject').addEventListener('click', () => handleResolveAppeal('rejected'));
        document.getElementById('appeal-restore').addEventListener('click', handleRestoreAppeal);
        document.getElementById('appeal-forget')?.addEventListener('click', () => handleForget('appeal', currentAppeal, 'appealModal', loadAppeals));
        document.addEventListener('click', (e) => {
            const app = e.target.closest('[data-appeal-id]');
            if (app) { openAppealModal(parseInt(app.dataset.appealId, 10)); return; }
            const cross = e.target.closest('[data-appeal-report]');
            if (cross) { e.preventDefault(); RP.openReportFromAppeal(parseInt(cross.dataset.appealReport, 10)); return; }
        });
        if (hasTorrentTabs()) loadAppealsBadge();
    });

    Object.assign(RP, { loadAppeals });
})();
