(function () {
    'use strict';
    const { apiCall, esc } = window.AdminCommon;
    const RP = window.RP = {};

    RP.currentPage = 1;
    const sorting = window.AdminCommon.makeSortStack({
        table: document.getElementById('reports-table'),
        onChange: window.AdminCommon.debounce(() => goPage(1), window.AdminCommon.DEBOUNCE.sort),
    });

    RP.searchTerm = '';
    RP.filterStatus = 'all';
    RP.source = 'reports';

    function confirmAction(message, danger = true, after = '') {
        return window.AdminCommon.confirmAction(t.key('js.common.please_confirm'), message, { danger, after });
    }

    const TORRENT_SOURCES = ['reports', 'archives', 'appeals', 'appeal_archives'];
    const hasTorrentTabs = () => !!document.querySelector('.source-tab[data-source="reports"]');

    RP.tableSeq = 0;
    const STATE_ROW = 'table-state-row';
    function tableLoading(tbody) {
        if (tbody.querySelector('tr:not(.' + STATE_ROW + ')')) return;
        tbody.innerHTML = '<tr class="' + STATE_ROW + ' table-loading-row"><td colspan="11" class="text-center py-4 table-empty-state">'
            + '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>' + esc(t.key('js.common.loading')) + '</td></tr>';
    }
    function tableFailed(json) {
        const tbody = document.getElementById('reports-body');
        let words;
        if (json.__expired) {
            words = esc(t.key('js.common.session_expired'));
        } else {
            const why = json.error;
            const said = why && (t.isKey(why) || !/^[a-z0-9_.]+$/i.test(String(why)));
            words = esc(t.key('js.reports.load_failed')) + (said ? ' ' + esc(why) : '');
        }
        tbody.innerHTML = '<tr class="' + STATE_ROW + '"><td colspan="11" class="text-center py-4 table-error-state">'
            + '<div role="alert"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> ' + words + '</div></td></tr>';
    }
    function listOf(json, field) {
        if (json.error !== undefined || json.__status >= 400 || !Array.isArray(json[field])) return null;
        return json[field];
    }
    function openButton(kind, id) {
        const n = parseInt(id, 10) || 0;
        const key = kind === 'appeal' ? 'js.reports.open_appeal' : 'js.reports.open_report';
        return '<button type="button" class="btn btn-sm btn-outline-info" ' + (kind === 'appeal' ? 'data-appeal-id' : 'data-report-id') + '="' + n + '"'
            + t.ah({ 'aria-label': key, title: key }, { id: n }) + '><i class="bi bi-three-dots" aria-hidden="true"></i></button>';
    }

    function renderPagination(total, page, pages) {
        window.AdminCommon.renderPagination(document.getElementById('pagination'), { total, page, pages, onPage: goPage });
    }

    function goPage(p) {
        RP.currentPage = p;
        if (RP.source === 'appeals' || RP.source === 'appeal_archives') {
            RP.loadAppeals();
        } else {
            RP.loadReports();
        }
    }

    function renderMessage(raw) {
        if (!raw) return '';
        let s = esc(raw);
        s = s.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/(?<!\*)\*(?!\*)(.+?)(?<!\*)\*(?!\*)/g, '<em>$1</em>');
        s = s.replace(/`(.+?)`/g, '<code class="md-inline-code">$1</code>');
        s = s.replace(/\n/g, '<br>');
        return s;
    }

    function linkHtml(url) {
        const u = String(url || '');
        if (!/^https?:\/\//i.test(u)) return esc(u);
        return `<a href="${escAttr(u)}" rel="noopener noreferrer" target="_blank" class="text-info" data-external>${esc(u)}</a>`;
    }

    function showForget(id, row) {
        const btn = document.getElementById(id);
        if (btn) btn.style.display = row && (row.name || row.email || row.ip) ? '' : 'none';
    }

    async function handleForget(kind, row, modalId, reload) {
        if (!row || !await confirmAction(t.key('js.reports.confirm_forget'))) return;
        const json = await apiCall('admin/forget_person', 'POST', { kind, id: row.id });
        if (json.success) {
            bootstrap.Modal.getInstance(document.getElementById(modalId)).hide();
            showToast('success', t.key('js.reports.forgotten'));
            reload();
        } else {
            showToast('error', json.error || t.key('js.reports.error'));
        }
    }

    const showModalAlert = (type, msg) => window.AdminCommon.dialogAlert('modal-alert', msg, type === 'error' ? 'danger' : type);

    function showToast(type, msg) {
        window.AdminCommon.showToast(msg, type);
    }

    function sortTh(col, key, extraClass, first) {
        return `<th class="sortable${extraClass ? ' ' + extraClass : ''}" data-sort="${col}"><button type="button" class="th-sort">${esc(t.key(key))} `
            + `<i class="bi ${first ? 'bi-arrow-down sort-icon active' : 'bi-arrow-down-up sort-icon'}" aria-hidden="true"></i></button></th>`;
    }

    function updateTableHeaders(src) {
        const thead = document.querySelector('#reports-table thead tr');
        if (!thead) return;

        const isAppeal = src === 'appeals' || src === 'appeal_archives';

        const colgroup = document.getElementById('reports-colgroup');
        if (colgroup) {
            colgroup.innerHTML = isAppeal
                ? '<col class="dash-c-id"><col class="dash-c-name"><col class="dash-c-flex"><col class="dash-c-flex"><col class="dash-c-type"><col class="dash-c-report"><col class="dash-c-hash"><col class="dash-c-ip"><col class="dash-c-status"><col class="dash-c-date"><col class="dash-c-actions">'
                : '<col class="dash-c-id"><col class="dash-c-name"><col class="dash-c-flex"><col class="dash-c-flex"><col class="dash-c-flex"><col class="dash-c-flex"><col class="dash-c-hash"><col class="dash-c-ip"><col class="dash-c-status"><col class="dash-c-date"><col class="dash-c-actions">';
        }
        const table = document.getElementById('reports-table');
        if (table) table.classList.toggle('dash-appeals', isAppeal);

        if (isAppeal) {
            thead.innerHTML = sortTh('id', 'js.reports.col_id') + sortTh('name', 'js.reports.col_name') + sortTh('email', 'js.reports.col_email')
                + `<th>${esc(t.key('js.reports.col_description'))}</th>`
                + sortTh('type', 'js.reports.col_type', 'col-badge') + sortTh('report', 'js.reports.col_report')
                + sortTh('hash', 'js.reports.col_hash') + sortTh('ip', 'js.reports.col_ip')
                + sortTh('status', 'js.reports.col_status', 'col-badge') + sortTh('date', 'js.reports.col_date', '', true)
                + `<th class="th-actions">${esc(t.key('js.reports.col_actions'))}</th>`;
        } else {
            thead.innerHTML = sortTh('id', 'js.reports.col_id') + sortTh('name', 'js.reports.col_name') + sortTh('email', 'js.reports.col_email')
                + sortTh('company', 'js.reports.col_company') + sortTh('representative', 'js.reports.col_entity')
                + sortTh('object', 'js.reports.col_object') + sortTh('hash', 'js.reports.col_hash') + sortTh('ip', 'js.reports.col_ip')
                + sortTh('blocked', 'js.reports.col_status', 'col-badge') + sortTh('date', 'js.reports.col_date', '', true)
                + `<th class="th-actions">${esc(t.key('js.reports.col_actions'))}</th>`;
        }

        sorting.reset();
    }

    function updateFilterOptions(src) {
        const filter = document.getElementById('filter-status');
        filter.value = 'all';

        const reportOptions = [
            { value: 'all', text: t.key('js.reports.filter_all_statuses') },
            { value: 'pending', text: t.key('js.reports.filter_awaiting_review') },
            { value: 'reviewed', text: t.key('js.reports.status_reviewed') },
            { value: 'blocked', text: t.key('js.reports.status_blocked') },
        ];
        const appealOptions = [
            { value: 'all', text: t.key('js.reports.filter_all_statuses') },
            { value: 'pending', text: t.key('js.reports.status_pending') },
            { value: 'accepted', text: t.key('js.reports.status_accepted') },
            { value: 'rejected', text: t.key('js.reports.status_rejected') },
        ];
        const appealArchiveOptions = [
            { value: 'all', text: t.key('js.reports.filter_all_statuses') },
            { value: 'accepted', text: t.key('js.reports.status_accepted') },
            { value: 'rejected', text: t.key('js.reports.status_rejected') },
        ];

        let options;
        if (src === 'appeal_archives') {
            options = appealArchiveOptions;
        } else if (src === 'appeals') {
            options = appealOptions;
        } else {
            options = reportOptions;
        }

        filter.innerHTML = options.map(o => `<option value="${o.value}">${esc(o.text)}</option>`).join('');
    }

    function updateBadge(id, count) {
        const part = { 'reports-badge': 'abuse', 'appeals-badge': 'appeals' }[id];
        if (part && typeof count === 'number') window.AdminCommon.waiting('admin', part, count);
        const badge = document.getElementById(id);
        if (!badge) return;
        if (count > 0) {
            badge.textContent = count;
            badge.classList.remove('d-hidden');
        } else {
            badge.classList.add('d-hidden');
        }
    }

    // esc() leaves quotes alone, an attribute does not.
    function escAttr(str) {
        return esc(t.isKey(str) ? String(str) : str).replace(/"/g, '&quot;');
    }

    function stepAside(modalId, forId) {
        const el = document.getElementById(modalId), other = document.getElementById(forId);
        if (!el.classList.contains('show')) return () => {};
        el.dataset.draftReturns = '1';
        bootstrap.Modal.getOrCreateInstance(el).hide();
        const back = () => {
            other.removeEventListener('hidden.bs.modal', back);
            if (!el.dataset.draftReturns) return;
            delete el.dataset.draftReturns;
            bootstrap.Modal.getOrCreateInstance(el).show();
        };
        other.addEventListener('hidden.bs.modal', back);
        return back;
    }

    function submitInWindow(form, modalId, alertId, busy, failed, send) {
        const { dialogAlert, busyWith } = window.AdminCommon;
        dialogAlert(alertId);
        return busyWith(form.querySelector('button[type="submit"]'), t.key(busy), async () => {
            const json = await send();
            if (!json.success) { dialogAlert(alertId, json.error || t.key(failed)); return null; }
            bootstrap.Modal.getOrCreateInstance(document.getElementById(modalId)).hide();
            return json;
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        sorting.bindHeaders();

        // The site's policy refuses onclick in the markup, so the clicks are heard here.
        document.addEventListener('click', (e) => {
            const hash = e.target.closest('[data-copy-hash]');
            if (hash) { window.AdminCommon.copyToClipboard(hash.dataset.copyHash, hash); return; }
            const magnet = e.target.closest('[data-copy-magnet]');
            if (magnet) { window.AdminCommon.copyToClipboard(document.getElementById('modal-magnet-code').textContent.trim(), magnet); return; }
        });

        const searchInput = document.getElementById('search-input');
        const search = () => { RP.searchTerm = searchInput.value.trim(); goPage(1); };
        searchInput.addEventListener('input', window.AdminCommon.debounce(search, window.AdminCommon.DEBOUNCE.search));
        window.AdminCommon.bindSearchClear(searchInput, document.getElementById('search-clear'), search);

        document.getElementById('filter-status').addEventListener('change', (e) => {
            RP.filterStatus = e.target.value;
            goPage(1);
        });

        document.querySelectorAll('.source-tab').forEach(tab => {
            tab.addEventListener('click', () => {
                document.querySelectorAll('.source-tab').forEach(t => t.classList.remove('active'));
                tab.classList.add('active');
                if (!TORRENT_SOURCES.includes(tab.dataset.source)) return;
                RP.source = tab.dataset.source;
                RP.filterStatus = 'all';
                updateFilterOptions(RP.source);
                updateTableHeaders(RP.source);
                goPage(1);
                document.getElementById('btn-archive-all')?.classList.toggle('d-hidden', RP.source !== 'reports');
            });
        });
    });

    Object.assign(RP, { escAttr, openButton, sorting, tableLoading, listOf, tableFailed, updateBadge, STATE_ROW, renderPagination, linkHtml, renderMessage, showModalAlert, showToast, showForget, confirmAction, stepAside, submitInWindow, handleForget, hasTorrentTabs });
})();
