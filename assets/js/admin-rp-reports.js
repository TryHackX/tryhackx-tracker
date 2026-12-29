(function () {
    'use strict';
    const { apiCall, esc } = window.AdminCommon;
    const RP = window.RP;
    const { escAttr, openButton, sorting, tableLoading, listOf, tableFailed, updateBadge, STATE_ROW, renderPagination, linkHtml, renderMessage, showModalAlert, showToast, showForget, confirmAction, stepAside, submitInWindow, handleForget, hasTorrentTabs } = RP;

    let currentReport = null;
    let emailField = null;
    function emailBox() {
        if (!emailField) {
            emailField = window.AdminCommon.adminRichField({ textId: 'modal-email-msg', formatId: 'modal-email-format', rows: 3, compact: true,
                maxLength: 2000, countMax: 2000, placeholder: t.key('js.reports.email_ph') });
            document.getElementById('modal-email-rich').appendChild(emailField.el);
        }
        return emailField;
    }

    function reportRow(r) {
        let statusBadge;
        if (r.blocked) {
            statusBadge = '<span class="badge-table badge-blocked">' + esc(t.key('js.reports.status_blocked')) + '</span>';
        } else if (r.checked) {
            statusBadge = '<span class="badge-table badge-reviewed">' + esc(t.key('js.reports.status_reviewed')) + '</span>';
        } else if (r.opened_at) {
            statusBadge = '<span class="badge-table badge-opened">' + esc(t.key('js.reports.status_opened')) + '</span>';
        } else {
            statusBadge = '<span class="badge-table badge-pending">' + esc(t.key('js.reports.status_pending')) + '</span>';
        }
        const more = r.torrents_n > 1 ? '<span class="cell-sub">' + esc(t.key('js.reports.with_more', {n: r.torrents_n})) + '</span>' : '';
        const same = r.same_open > 1 ? '<span class="cell-sub"' + t.ah('title', 'js.reports.same_open_title', {n: r.same_open}) + '>' + esc(t.key('js.reports.same_open', {n: r.same_open})) + '</span>' : '';
        return `
    <tr data-id="${r.id}">
        <td class="dash-id">${esc(String(r.id))}</td>
        <td title="${escAttr(r.name)}">${esc(r.name)}${r.api_client_label ? '<span class="cell-sub cell-sub-api"' + t.ah('title', 'js.reports.partner_title', {partner: t.key('js.wl.partner', {name: r.api_client_label}), why: t.key('js.reports.via_api_title')}) + '>' + esc(t.key('js.wl.partner', {name: r.api_client_label})) + '</span>' : ''}</td>
        <td title="${escAttr(r.email)}"><small>${esc(r.email)}</small></td>
        <td class="editable-cell"${t.ah('title', 'js.reports.edit_title', {value: r.company || '—'})} data-edit-id="${r.id}" data-edit-field="company">${esc(r.company)}</td>
        <td class="editable-cell"${t.ah('title', 'js.reports.edit_title', {value: r.representative || '—'})} data-edit-id="${r.id}" data-edit-field="representative">${esc(r.representative)}</td>
        <td title="${escAttr(r.objectTitle)}"><span class="cell-two">${esc(r.objectTitle)}</span>${more}${same}</td>
        <td class="hash-cell hash-copy"${t.ah('title', 'js.reports.click_to_copy', {hash: r.infoHash})} data-copy-hash="${escAttr(r.infoHash)}">${esc(r.infoHash)}</td>
        <td title="${escAttr(r.ip)}"><small>${esc(r.ip)}</small></td>
        <td class="col-badge">${statusBadge}</td>
        <td class="dash-date"><small>${esc(window.AdminCommon.fmtDate(r.timestamp))}</small></td>
        <td class="td-actions">${openButton('report', r.id)}</td>
    </tr>`;
    }

    async function loadReports() {
        const sortParam = sorting.serialize() || 'date:desc';
        const params = new URLSearchParams({
            page: RP.currentPage,
            sort: sortParam,
            source: RP.source,
        });
        if (RP.searchTerm) params.set('search', RP.searchTerm);
        if (RP.filterStatus !== 'all') params.set('status', RP.filterStatus);

        const tbody = document.getElementById('reports-body');
        const totalEl = document.getElementById('total-count');
        const seq = ++RP.tableSeq;
        tableLoading(tbody);
        const json = await apiCall('admin/fetch_reports&' + params.toString());
        if (seq !== RP.tableSeq) return;
        const reports = listOf(json, 'reports');
        if (!reports) { tableFailed(json); return; }
        RP.currentPage = json.page;

        updateBadge('reports-badge', json.pending_reports);

        if (reports.length === 0) {
            tbody.innerHTML = '<tr class="' + STATE_ROW + '"><td colspan="11" class="text-center py-4 table-empty-state">' + esc(t.key('js.reports.no_reports_found')) + '</td></tr>';
            totalEl.textContent = t.key('js.reports.total', {n: t.num(json.total)});
            document.getElementById('pagination').innerHTML = '';
            return;
        }

        totalEl.textContent = t.key('js.reports.total', {n: t.num(json.total)});

        tbody.innerHTML = reports.map(reportRow).join('');

        renderPagination(json.total, json.page, json.pages);
    }

    const EDITED = { company: 'js.reports.col_company', representative: 'js.reports.lbl_representative' };
    function editable(r, field) {
        return `<span class="report-name" data-edit-id="${r.id}" data-edit-field="${field}">${esc(r[field])}</span>
        <button type="button" class="btn btn-sm report-pencil"${t.ah({ 'aria-label': 'js.reports.edit_field', title: 'js.reports.edit_field' }, { field: t.key(EDITED[field]) })}><i class="bi bi-pencil" aria-hidden="true"></i></button>`;
    }

    function reportInfoHtml(r, isArchive) {
        const line = (key, html) => `<p><strong>${esc(t.key(key))}:</strong> ${html}</p>`;
        const same = r.same_hash ? r.same_hash.open + r.same_hash.archived : 1;
        return `
        <div class="report-info-grid">
            ${line('js.reports.col_id', esc(String(r.id)) + (isArchive ? ' <span class="badge bg-secondary badge-archived-sm">' + esc(t.key('js.reports.archived')) + '</span>' : ''))}
            ${line('js.reports.col_name', esc(r.name))}
            ${line('js.reports.col_email', esc(r.email))}
            ${line('js.reports.col_company', editable(r, 'company'))}
            ${line('js.reports.lbl_representative', editable(r, 'representative'))}
            ${r.api_client_label ? line('js.reports.via_api', esc(r.api_client_label)) : ''}
            ${r.statement ? line('js.reports.lbl_statement', r.statement === '1' ? esc(t.key('js.reports.statement_yes')) : esc(r.statement)) : ''}
            ${line('js.reports.col_object', esc(r.objectTitle))}
            ${line('js.reports.lbl_link', linkHtml(r.link))}
            ${r.torrents ? '' : line('js.reports.lbl_hash', '<code class="text-info">' + esc(r.infoHash) + '</code>')}
            ${same > 1 && !r.torrents ? line('js.reports.lbl_same_hash', esc(t.key('js.reports.same_hash', {n: same, open: r.same_hash.open}))) : ''}
            ${r.magnet_link && !r.torrents ? '<p><strong>' + esc(t.key('js.reports.lbl_magnet')) + ':</strong></p><div class="magnet-wrapper"><code id="modal-magnet-code" class="text-info magnet-code">' + esc(r.magnet_link) + '</code><button type="button" data-copy-magnet class="btn btn-sm magnet-copy-btn"' + t.ah({ title: 'js.reports.copy_magnet_link', 'aria-label': 'js.reports.copy_magnet_link' }) + '><i class="bi bi-copy" aria-hidden="true"></i></button></div>' : ''}
            <p><strong>${esc(t.key('js.reports.col_ip'))}:</strong> ${esc(r.ip)} &nbsp; <strong>${esc(t.key('js.reports.col_date'))}:</strong> ${esc(window.AdminCommon.fmtDate(r.timestamp))}</p>
        </div>
        ${r.torrents ? '<div id="modal-torrents"></div>' : ''}
        ${r.add_message ? `<div class="report-message-block"><p class="msg-block-header">${esc(t.key('js.reports.message'))}</p><div class="report-message-content">${renderMessage(r.add_message)}</div></div>` : ''}
    `;
    }

    let picked = null;
    const about = () => picked ? currentReport.torrents.filter(x => picked.has(x.id)) : [currentReport];
    const askedIds = () => picked ? { ids: [...picked] } : { id: currentReport.id };
    const forPicked = (one, many) => picked ? t.key(many, { n: picked.size }) : t.key(one);

    function drawTorrents(r, readOnly) {
        const { el, copyToClipboard } = window.AdminCommon;
        const box = document.getElementById('modal-torrents');
        picked = null;
        if (!box) return;
        const states = { pending: ['js.reports.status_pending', 'badge-pending'], opened: ['js.reports.status_opened', 'badge-opened'], checked: ['js.reports.status_reviewed', 'badge-reviewed'], blocked: ['js.reports.status_blocked', 'badge-blocked'] };
        const here = r.torrents.filter(x => x.here), waiting = here.filter(x => x.state === 'pending' || x.state === 'opened');
        const said = el('span', { className: 'text-muted wl-small', 'aria-live': 'polite' });
        const all = el('input', { type: 'checkbox', className: 'form-check-input', id: 'modal-pick-all' });
        const ticks = new Map();
        const paint = () => {
            all.checked = picked.size === here.length;
            all.indeterminate = picked.size > 0 && picked.size < here.length;
            ticks.forEach((tick, id) => { tick.checked = picked.has(id); });
            said.replaceChildren(t.child(t.key('js.reports.picked', { n: picked.size, all: r.torrents.length })));
            showActions();
        };
        if (!readOnly) {
            picked = new Set((waiting.length ? waiting : here).map(x => x.id));
            all.addEventListener('change', () => { picked = new Set(all.checked ? here.map(x => x.id) : []); paint(); });
            box.append(el('div', { className: 'rep-torrents-head' }, [el('label', { className: 'form-check-label' }, [all, ' ', t.key('js.reports.pick_all')]), said]));
        }
        box.append(el('ul', { className: 'rep-torrents' }, r.torrents.map((x) => {
            const tick = !readOnly && x.here ? el('input', { type: 'checkbox', className: 'form-check-input', 'aria-label': t.key('js.reports.pick_one', { id: x.id }) }) : null;
            if (tick) {
                ticks.set(x.id, tick);
                tick.addEventListener('change', () => { if (tick.checked) picked.add(x.id); else picked.delete(x.id); paint(); });
            }
            const hash = el('button', { type: 'button', className: 'rep-t-hash', title: t.key('js.reports.click_to_copy', { hash: x.infoHash }) }, x.infoHash);
            hash.addEventListener('click', () => copyToClipboard(x.infoHash, hash));
            const elsewhere = x.here || readOnly ? null : el('span', { className: 'text-muted wl-small' }, t.key(RP.source === 'archives' ? 'js.reports.elsewhere_active' : 'js.reports.elsewhere_archive'));
            return el('li', { className: tick || readOnly ? '' : 'rep-t-off' }, [
                el('label', { className: 'rep-t-name', title: x.name || '' }, [tick, el('span', { className: 'rep-t-id' }, '#' + x.id), x.name || '—']),
                hash, el('span', { className: 'badge-table ' + states[x.state][1] }, t.key(states[x.state][0])), elsewhere]);
        })));
        if (!readOnly) paint();
    }

    function showActions() {
        const isArchive = RP.source === 'archives', on = about();
        const some = (test) => (on.length ? on : currentReport.torrents.filter(x => x.here)).some(test);
        const show = (id, yes) => {
            const btn = document.getElementById(id);
            btn.style.display = yes ? '' : 'none';
            btn.disabled = !on.length;
        };
        show('modal-block', some(x => !Number(x.blocked) || x.block_missing));
        show('modal-unblock', some(x => Number(x.blocked) && (!isArchive || x.ban)));
        show('modal-review', !isArchive && some(x => !Number(x.blocked)));
        show('modal-archive', !isArchive);
        show('modal-restore', isArchive);
        show('modal-delete-perm', true);
        showReviewButton(on.length > 0 && !on.some(x => !Number(x.blocked) && !Number(x.checked)));
    }

    function closeOrGoOn() {
        const left = picked ? currentReport.torrents.find(x => x.here && !picked.has(x.id)) : null;
        if (left) openModal(left.id, true);
        else bootstrap.Modal.getInstance(document.getElementById('actionModal')).hide();
    }

    function showReviewButton(checked) {
        const btn = document.getElementById('modal-review');
        btn.className = 'btn btn-sm ' + (checked ? 'btn-outline-secondary' : 'btn-outline-info');
        btn.dataset.checked = checked ? '1' : '0';
        btn.replaceChildren(window.AdminCommon.el('i', { className: 'bi ' + (checked ? 'bi-arrow-counterclockwise' : 'bi-check2-circle'), 'aria-hidden': 'true' }), ' ',
            t.child(t.key(checked ? 'js.reports.not_reviewed' : 'js.reports.mark_reviewed')));
    }

    function showChoices(r) {
        document.getElementById('modal-choices').classList.toggle('d-hidden', !r);
        if (r) document.querySelectorAll('[data-report-choice]').forEach(box => { box.checked = !!Number(r[box.dataset.reportChoice]); });
    }

    async function saveChoice(box) {
        const report = currentReport, field = box.dataset.reportChoice;
        const json = await apiCall('admin/update_field', 'POST', { id: report.id, field, value: box.checked ? '1' : '0', source: RP.source === 'archives' ? 'archives' : 'reports' });
        if (json.success) { report[field] = Number(json.value); return; }
        if (report === currentReport) box.checked = !!Number(report[field]);
        showModalAlert('error', json.error || t.key('js.reports.update_failed'));
    }

    function afterDecision(r, blocked) {
        const told = t.key(r.email && !Number(r.no_mail) ? 'js.reports.sender_told' : 'js.reports.sender_not_told');
        const names = [r.company, r.representative].filter(Boolean).join(', ');
        const shown = names && !Number(r.hide_public) && (r.names_shown === 'decided' || (blocked && r.names_shown === 'blocked'));
        return shown ? t.key('js.reports.names_public', { told, names }) : told;
    }

    async function handleReview() {
        if (!currentReport) return;
        const report = currentReport;
        const json = await apiCall('admin/change_status', 'POST', { ...askedIds(), checked: document.getElementById('modal-review').dataset.checked === '1' ? 0 : 1 });
        if (!json.success) { showModalAlert('error', json.error || t.key('js.reports.error')); return; }
        report.checked = json.checked;
        if (report === currentReport) { if (picked) openModal(report.id, true); else showActions(); }
        showToast('success', json.message);
        loadReports();
    }

    async function openModal(id, goOn = false) {
        const endpoint = RP.source === 'archives'
            ? 'admin/fetch_reports&id=' + id + '&source=archives'
            : 'admin/fetch_reports&id=' + id;
        const json = await apiCall(endpoint);
        if (!json.report) {
            if (!json.__expired && json.error) showToast('error', json.error);
            return;
        }

        currentReport = json.report;
        const r = currentReport;
        const isArchive = RP.source === 'archives';

        document.getElementById('modal-report-info').innerHTML = reportInfoHtml(r, isArchive);

        if (!goOn) emailBox().reset();
        window.AdminCommon.dialogAlert('modal-alert');
        showBlockWarning((r.torrents || [r]).some(x => x.block_missing) ? t.key('js.reports.block_missing') : '');
        showChoices(r);
        document.getElementById('modal-actions').style.display = '';
        drawTorrents(r, false);
        showActions();
        showForget('modal-forget', isArchive ? r : null);
        [document.getElementById('modal-email-section'), emailBox().el, document.getElementById('modal-send-email').closest('.text-center')].forEach(part => { part.style.display = isArchive ? 'none' : ''; });
        if (goOn) return;

        const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('actionModal'));
        modal.show();

        if (!isArchive && !r.checked && !r.blocked && !r.opened_at) {
            apiCall('admin/notify_review', 'POST', { id: r.id }).then(res => {
                if (!res.opened) return;
                loadReports();
                if (res.mailed) showToast('success', t.key('js.reports.review_notification_sent'));
            });
        }
    }

    async function handleBlock() {
        if (!currentReport) return;
        const isArchive = RP.source === 'archives';
        const msg = isArchive ? forPicked('js.reports.confirm_block_archive', 'js.reports.many_block_archive') : forPicked('js.reports.confirm_block_and_archive', 'js.reports.many_block');
        if (!await confirmAction(msg, true, afterDecision(currentReport, true))) return;
        const endpoint = isArchive ? 'admin/block_archived' : 'admin/block_hash';
        const mine = about().filter(x => !Number(x.blocked) || x.block_missing).length;
        const json = await apiCall(endpoint, 'POST', askedIds());
        if (json.success) {
            closeOrGoOn();
            let toastMsg = json.message || t.key('js.reports.hash_blocked');
            if (json.closed > mine) toastMsg += t.key('js.reports.closed_too', {n: json.closed - mine});
            if (json.auto_closed > 0) toastMsg += json.auto_closed > 1 ? t.key('js.reports.auto_closed_many', {n: json.auto_closed}) : t.key('js.reports.auto_closed_one');
            showToast('success', toastMsg);
            if (json.blacklist_warning) {
                showToast('error', json.blacklist_warning);
            }
            loadReports();
            RP.refreshTrackerWarnings();
        } else {
            showBlockWarning(json.error || t.key('js.reports.error'));
        }
    }

    async function handleUnblock() {
        if (!currentReport) return;
        const other = about().map(x => x.ban).find(ban => ban && !ban.own);
        if (!await confirmAction(other ? t.key(picked ? 'js.reports.many_unblock_other' : 'js.reports.confirm_unblock_other', { reason: other.reason || '—' }) : forPicked('js.reports.confirm_unblock', 'js.reports.many_unblock'), false)) return;
        const json = await apiCall('admin/unblock_hash', 'POST', { ...askedIds(), source: RP.source });
        if (json.success) {
            let unblockMsg = json.message || t.key('js.reports.hash_unblocked');
            if (json.auto_closed > 0) unblockMsg += json.auto_closed > 1 ? t.key('js.reports.auto_closed_many', {n: json.auto_closed}) : t.key('js.reports.auto_closed_one');
            showToast('success', unblockMsg);
            currentReport.blocked = 0;
            if (picked) await openModal(currentReport.id, true);
            else showActions();
            if (json.blacklist_warning) {
                showModalAlert('warning', json.blacklist_warning);
            }
            loadReports();
            RP.refreshTrackerWarnings();
        } else {
            showBlockWarning(json.error || t.key('js.reports.error'));
        }
    }

    async function handleArchive() {
        if (!currentReport) return;
        if (!await confirmAction(forPicked('js.reports.confirm_archive', 'js.reports.many_archive'), false, afterDecision(currentReport, about().some(x => Number(x.blocked))))) return;
        const json = await apiCall('admin/delete_report', 'POST', askedIds());
        if (json.success) {
            closeOrGoOn();
            showToast('success', t.key('js.reports.report_archived'));
            loadReports();
        } else {
            showModalAlert('error', json.error || t.key('js.reports.error'));
        }
    }

    async function handleRestore() {
        if (!currentReport) return;
        if (!await confirmAction(about().some(x => x.ban) && !picked ? t.key('js.reports.confirm_restore_blocked') : forPicked('js.reports.confirm_restore', 'js.reports.many_restore'), false)) return;
        const json = await apiCall('admin/restore_report', 'POST', askedIds());
        if (json.success) {
            closeOrGoOn();
            showToast('success', json.message || t.key('js.reports.report_restored'));
            loadReports();
            RP.refreshTrackerWarnings();
        } else {
            showModalAlert('error', json.error || t.key('js.reports.error'));
        }
    }

    async function handleSendEmail() {
        if (!currentReport) return;
        const msg = emailBox().getValue().trim();
        if (!msg) {
            showModalAlert('error', t.key('js.reports.enter_message'));
            return;
        }
        const json = await apiCall('admin/send_email', 'POST', {
            id: currentReport.id,
            message: msg,
            format: emailBox().getFormat(),
        });
        if (json.success) {
            showToast('success', t.key('js.reports.email_sent'));
            emailBox().reset();
        } else {
            showModalAlert('error', json.error || t.key('js.reports.email_failed'));
        }
    }

    async function handleArchiveAll() {
        if (!await confirmAction(t.key('js.reports.confirm_archive_all'))) return;
        const json = await apiCall('admin/delete_all', 'POST');
        if (!json.success) { showToast('error', json.error || t.key('js.reports.error')); return; }
        showToast('success', t.key('js.reports.archived_count', {n: json.archived || 0}));
        loadReports();
    }

    function showBlockWarning(msg) {
        const el = document.getElementById('modal-blacklist-warning');
        el.innerHTML = msg ? `<div class="alert alert-warning py-1 px-2 mb-0 wl-small" role="alert">${esc(msg)}</div>` : '';
        el.style.display = msg ? '' : 'none';
    }

    function inlineEdit(cell, pencil) {
        if (cell.querySelector('input')) return;
        const id = Number(cell.dataset.editId), field = cell.dataset.editField, original = cell.textContent.trim();
        const input = window.AdminCommon.el('input', { type: 'text', className: 'inline-edit-input', maxlength: '255', 'aria-label': t.key(EDITED[field]) });
        input.value = original;
        cell.replaceChildren(input);
        input.focus();
        input.select();

        let left = false;
        const leave = (text, back) => { left = true; cell.textContent = text; if (back && pencil) pencil.focus(); };
        async function save(back) {
            if (left) return;
            const value = input.value.trim();
            leave(value, back);
            if (value === original) return;
            const json = await apiCall('admin/update_field', 'POST', { id, field, value, source: RP.source === 'archives' ? 'archives' : 'reports' });
            if (!json.success) {
                cell.textContent = original;
                showToast('error', json.error || t.key('js.reports.update_failed'));
                return;
            }
            if (currentReport && currentReport.id === id) currentReport[field] = json.value;
            document.querySelectorAll(`[data-edit-id="${id}"][data-edit-field="${field}"]`).forEach((c) => { if (!c.querySelector('input')) c.textContent = json.value; });
            showToast('success', t.key('js.reports.field_updated', { field: t.key(EDITED[field]) }));
        }
        input.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') { e.preventDefault(); save(true); }
            if (e.key === 'Escape') { e.stopPropagation(); leave(original, true); }
        });
        input.addEventListener('blur', () => save());
    }

    async function openReportFromAppeal(reportId) {
        const back = stepAside('appealModal', 'actionModal');

        let json = await apiCall('admin/fetch_reports&id=' + reportId);
        let reportSource = 'reports';
        if (!json.report) {
            json = await apiCall('admin/fetch_reports&id=' + reportId + '&source=archives');
            reportSource = 'archives';
        }
        if (!json.report) {
            showToast('error', t.key('js.reports.report_not_found', {id: reportId}));
            back();
            return;
        }

        const prevSource = RP.source;
        RP.source = reportSource;
        currentReport = json.report;
        const r = currentReport;
        const isArchive = reportSource === 'archives';

        document.getElementById('modal-report-info').innerHTML = reportInfoHtml(r, isArchive);
        drawTorrents(r, true);

        emailBox().reset();
        window.AdminCommon.dialogAlert('modal-alert');
        showBlockWarning('');

        document.getElementById('modal-actions').style.display = 'none';
        showChoices(null);
        document.getElementById('modal-email-section').style.display = 'none';
        emailBox().el.style.display = 'none';
        document.getElementById('modal-send-email').closest('.text-center').style.display = 'none';

        const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('actionModal'));
        modal.show();

        document.getElementById('actionModal').addEventListener('hidden.bs.modal', function restoreSource() {
            RP.source = prevSource;
            document.getElementById('actionModal').removeEventListener('hidden.bs.modal', restoreSource);
        });
    }

    function handleDeletePermOpen() {
        if (!currentReport) return;
        
        stepAside('actionModal', 'deletePermModal');

        document.getElementById('del-password').value = '';
        document.getElementById('del-reason').value = '';
        window.AdminCommon.dialogAlert('del-modal-alert');
        const waiting = document.getElementById('del-appeals');
        waiting.textContent = currentReport.pending_appeals ? t.key('js.reports.del_appeals', { n: currentReport.pending_appeals }) : '';
        waiting.classList.toggle('d-hidden', !currentReport.pending_appeals);
        const some = document.getElementById('del-some');
        some.textContent = picked ? t.key('js.reports.many_delete', { n: picked.size }) : '';
        some.classList.toggle('d-hidden', !picked);
        document.getElementById('del-no-mail').checked = !!Number(currentReport.no_mail);
        document.getElementById('del-no-mail-row').classList.toggle('d-hidden', !currentReport.email);
        document.getElementById('del-unblock').checked = false;
        const bans = about().map(x => x.ban).filter(Boolean), other = bans.find(ban => !ban.own);
        document.getElementById('del-unblock-row').classList.toggle('d-hidden', !bans.length);
        document.getElementById('del-unblock-why').textContent = other ? t.key('js.reports.ban_other', { reason: other.reason || '—' }) : '';

        const deletePermModalEl = document.getElementById('deletePermModal');
        const deletePermModal = bootstrap.Modal.getOrCreateInstance(deletePermModalEl);
        deletePermModal.show();
    }

    async function handleDeletePermSubmit(e) {
        e.preventDefault();
        if (!currentReport) return;
        const json = await submitInWindow(e.target, 'deletePermModal', 'del-modal-alert', 'js.reports.deleting', 'js.reports.error', async () => {
            const r = await apiCall('admin/delete_permanently', 'POST', {
                ...askedIds(),
                password: document.getElementById('del-password').value,
                reason: document.getElementById('del-reason').value.trim(),
                source: RP.source,
                unblock: document.getElementById('del-unblock').checked,
                no_mail: document.getElementById('del-no-mail').checked,
            });
            if (r.success) delete document.getElementById('actionModal').dataset.draftReturns;
            return r;
        });
        if (!json) return;
        showToast('success', json.message || t.key('js.reports.report_deleted_permanently'));
        if (json.blacklist_warning) showToast('warning', json.blacklist_warning);
        loadReports();
        RP.refreshTrackerWarnings();
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.getElementById('btn-archive-all')?.addEventListener('click', handleArchiveAll);
        document.getElementById('modal-block').addEventListener('click', handleBlock);
        document.getElementById('modal-unblock').addEventListener('click', handleUnblock);
        document.getElementById('modal-archive').addEventListener('click', handleArchive);
        document.getElementById('modal-review').addEventListener('click', handleReview);
        document.getElementById('modal-restore').addEventListener('click', handleRestore);
        document.getElementById('modal-delete-perm').addEventListener('click', handleDeletePermOpen);
        document.querySelectorAll('[data-report-choice]').forEach(box => box.addEventListener('change', () => saveChoice(box)));
        document.getElementById('modal-forget')?.addEventListener('click', () => handleForget('report', currentReport, 'actionModal', loadReports));
        document.getElementById('delete-perm-form').addEventListener('submit', handleDeletePermSubmit);
        document.getElementById('modal-send-email').addEventListener('click', (e) => window.AdminCommon.withBusy(e.currentTarget, handleSendEmail));
        document.addEventListener('click', (e) => {
            const rep = e.target.closest('[data-report-id]');
            if (rep) { openModal(parseInt(rep.dataset.reportId, 10)); return; }
        });
        document.addEventListener('dblclick', (e) => {
            const cell = e.target.closest('[data-edit-id][data-edit-field]');
            if (cell) inlineEdit(cell);
        });
        document.addEventListener('click', (e) => {
            const pencil = e.target.closest('.report-pencil');
            if (pencil) inlineEdit(pencil.previousElementSibling, pencil);
        });

        if (hasTorrentTabs()) loadReports();
    });

    Object.assign(RP, { loadReports, openReportFromAppeal });
})();
