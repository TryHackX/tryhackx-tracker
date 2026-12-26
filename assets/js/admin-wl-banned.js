(function () {
    'use strict';
    const { apiCall, el, badge, iconBtn, stateRow, debounce, DEBOUNCE, showToast, makeSortStack, renderPagination, fmtDate, copyToClipboard, bindSearchClear, snapIcons } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const WL = window.WL;
    const { state, turn, banSrc, unbanHash, countEntries, sendPacks, sayBlock, partSent } = WL;

    let bnSort = null;
    async function loadBanned() {
        const body = $('bn-body');
        body.textContent = '';
        body.appendChild(stateRow(6));
        const p = new URLSearchParams({ page: String(state.bn.page), sort: bnSort.serialize() });
        if (state.bn.search) p.set('search', state.bn.search);
        const mine = turn('banned');
        const r = await apiCall('admin/fetch_banned&' + p.toString());
        if (!mine()) return;
        body.textContent = '';
        if (r.error) { body.appendChild(stateRow(6, r.error, true)); return; }
        $('bn-total').textContent = t.key('js.wl.banned_total', { n: r.total });
        if (!r.rows.length) body.appendChild(stateRow(6, t.key('js.wl.no_banned_hashes')));
        r.rows.forEach(row => {
            const tr = el('tr', { 'data-id': row.info_hash });
            const hc = el('td', { className: 'wl-hash-cell', title: t.key('js.wl.hash_click_copy', { hash: row.info_hash }) }, el('code', { text: row.info_hash }));
            hc.addEventListener('click', (e) => copyToClipboard(row.info_hash, e.currentTarget));
            tr.appendChild(hc);
            tr.appendChild(el('td', { className: 'wl-name', text: row.name || '—', title: row.name || '' }));
            tr.appendChild(el('td', { className: 'wl-reason', text: row.reason || '—', title: row.reason || '' }));
            tr.appendChild(el('td', { className: 'wl-source col-badge' }, badge([banSrc(row.source), row.source_id ? ' #' + row.source_id : ''], 'wl-b-muted')));
            tr.appendChild(el('td', { className: 'wl-date', text: fmtDate(row.created_at) }));
            const act = el('td', { className: 'wl-actions' });
            if (row.whitelist_id) act.appendChild(iconBtn('bi-eye', t.key('js.wl.whitelist_entry_details'), 'btn-outline-info', () => WL.openDetails(row.whitelist_id)));
            act.appendChild(iconBtn('bi-unlock', t.key('js.wl.unban'), 'btn-outline-success', () => unbanHash(row.info_hash), 'admin/whitelist_unban'));
            tr.appendChild(act);
            body.appendChild(tr);
        });
        snapIcons(body);
        state.bn.page = r.page;
        renderPagination($('bn-pagination'), { total: r.total, page: r.page, pages: r.pages, onPage: (p2) => { state.bn.page = p2; loadBanned(); } });
    }

    function initBanModal() {
        const modal = bootstrap.Modal.getOrCreateInstance($('bnAddModal'));
        const box = $('bn-add-input'), alert = $('bn-add-alert'), count = countEntries(box, $('bn-add-count'));
        $('btn-bn-add').addEventListener('click', () => { box.value = ''; count(); $('bn-add-reason').value = ''; alert.textContent = ''; modal.show(); });
        $('bn-add-submit').addEventListener('click', async () => {
            if (!box.value.trim()) return;
            const sum = { banned: 0, affected: 0, invalid: 0 };
            let last = {};
            const done = await sendPacks(box, $('bn-add-submit'), alert, 'admin/banned_add', { reason: $('bn-add-reason').value }, (r) => {
                Object.keys(sum).forEach(k => { sum[k] += Number(r[k]) || 0; });
                last = r;
            });
            alert.textContent = '';
            if (done.sent) { showToast(t.key('js.wl.ban_add_summary', sum), 'success'); sayBlock(last); loadBanned(); WL.loadStatus(); }
            if (done.refused) alert.appendChild(el('div', { className: 'alert alert-danger py-2 wl-small' }, [done.refused.error || t.key('js.wl.ban_failed'), ' ', partSent(done)]));
            else modal.hide();
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        const loadBnDebounced = debounce(() => loadBanned(), DEBOUNCE.sort);
        bnSort = makeSortStack({ table: $('bn-table'), defaultSort: [{ col: 'date', dir: 'desc' }], onChange: () => { state.bn.page = 1; loadBnDebounced(); } });
        bnSort.bindHeaders();
        initBanModal();
        const bnSearch = $('bn-search');
        bnSearch.addEventListener('input', debounce(() => { state.bn.search = bnSearch.value.trim(); state.bn.page = 1; loadBanned(); }, window.AdminCommon.DEBOUNCE.search));
        bindSearchClear(bnSearch, $('bn-search-clear'), () => { state.bn.search = ''; state.bn.page = 1; loadBanned(); });
    });

    Object.assign(WL, { loadBanned });
})();
