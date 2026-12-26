(function () {
    'use strict';
    const { apiCall, el, badge, iconBtn, stateRow, nearRows, rangeOf, debounce, DEBOUNCE, showToast, confirmAction, promptModal, withBusy, makeSortStack, renderPagination, fmtBytes, fmtDate, fmtAgo, copyToClipboard, bindSearchClear, busyDot, snapIcons, waiting } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const bodyDs = document.body.dataset;
    const WL = window.WL;
    const { state, turn, groupColor, sourceBadge, sourceNote, metaBadge, unbanHash, sayBlock, countEntries, sendPacks, partSent } = WL;

    let wlSort = null;
    function wlQuery() {
        const w = state.wl;
        const p = new URLSearchParams();
        p.set('page', String(w.page));
        p.set('sort', wlSort.serialize());
        if (w.search) p.set('search', w.search);
        if (w.searchFiles) p.set('search_files', '1');
        if (w.source) p.set('source', w.source);
        if (w.meta) p.set('meta', w.meta);
        if (w.review) p.set('review', w.review);
        if (w.content) p.set('content', w.content);
        p.set('banned', w.banned);
        if (w.ip) p.set('ip_of', w.ip.row);
        if (w.group) p.set('group', 'ip');
        if (w.filters) Object.entries(w.filters.params()).forEach(([k, v]) => p.set(k, v));
        p.set('per_page', $('wl-perpage').value);
        return p.toString();
    }

    let onWay = 0, pace = 5000;
    async function loadWhitelist(silent = false) {
        if (silent && onWay) return;
        const body = $('wl-body');
        const mine = turn('whitelist');
        busyDot($('wl-total'), true);
        if (!silent) $('wl-table').classList.add('tbl-loading');
        const from = Date.now();
        onWay++;
        const r = await apiCall('admin/fetch_whitelist&' + wlQuery());
        onWay--;
        pace = Date.now() - from > 2000 ? (Date.now() - from) * 10 : 5000;
        if (!mine()) return;
        busyDot($('wl-total'), false);
        $('wl-table').classList.remove('tbl-loading');
        body.textContent = '';
        if (r.error) {
            body.appendChild(stateRow(12, r.error, true));
            return;
        }
        state.wl.rows = new Map(r.rows.map(x => [x.id, x]));
        state.wl.pages = r.pages || 1;
        state.wl.selected = new Set([...state.wl.selected].filter(id => state.wl.rows.has(id)));
        $('wl-total').textContent = t.key('js.wl.entries_total', {n: t.num(r.total)});
        const waitChip = $('wl-waiting');
        if (waitChip) {
            const nWait = Number(r.review_pending || 0);
            waiting('admin-whitelist', 'partners', nWait);
            waitChip.hidden = nWait === 0;
            waitChip.textContent = t.key('js.wl.n_waiting_review', { n: nWait });
            waitChip.classList.toggle('is-on', state.wl.review === 'pending');
        }
        if (!r.rows.length) {
            body.appendChild(stateRow(12, state.wl.search || state.wl.ip ? t.key('js.wl.no_entries_match') : t.key('js.wl.whitelist_empty')));
        }
        let lastGroup = null;
        r.rows.forEach(row => {
            const tr = el('tr', { dataset: { id: String(row.id) } });
            if (row.banned) tr.classList.add('wl-row-banned');
            if (state.wl.group) {
                tr.style.borderLeft = '4px solid ' + groupColor(row.ip_group);
                if (row.ip_group !== lastGroup) tr.classList.add('wl-group-first');
            }
            const cb = el('input', { type: 'checkbox', className: 'form-check-input wl-row-check', dataset: { id: String(row.id) },
                                     'aria-label': t.key('js.wl.select_row', { name: row.name || row.info_hash }) });
            cb.checked = state.wl.selected.has(row.id);
            tr.appendChild(el('td', null, cb));
            tr.appendChild(el('td', { className: 'wl-id', text: String(row.id) }));
            const hashCell = el('td', { className: 'wl-hash-cell', title: t.key('js.wl.hash_click_copy', {hash: row.info_hash}) }, [el('code', { text: row.info_hash })]);
            hashCell.addEventListener('click', (e) => copyToClipboard(row.info_hash, e.currentTarget));
            tr.appendChild(hashCell);
            const nameTd = el('td', { className: 'wl-name', title: row.name || '' });
            nameTd.appendChild(el('span', { text: row.name || '—' }));
            [[1, 'bi-file-earmark-text', 'js.index.desc_text'], [2, 'bi-image', 'js.index.desc_pics'], [4, 'bi-play-circle', 'js.index.desc_video']].forEach(([bit, glyph, key]) => {
                if (row.desc & bit) nameTd.appendChild(el('i', { className: 'bi ' + glyph + ' wl-desc-mark', role: 'img', title: t.key(key), 'aria-label': t.key(key) }));
            });
            const partner = row.api_client_label || (row.api_client && row.api_client.label) || '';
            if (partner) nameTd.appendChild(el('div', { className: 'wl-small cell-sub', text: t.key('js.wl.partner', { name: partner }), title: t.key('js.wl.partner', { name: partner }) }));
            if (row.facts && window.FactChips) {
                const chips = window.FactChips.render(row.facts, state.wl.filters ? (id) => state.wl.filters.addTag(id) : null);
                if (chips) nameTd.appendChild(chips);
            }
            if (row.thumb && window.ThumbSlider) {
                const thumbBox = el('div', { className: 'search-thumb' });
                if (window.ThumbSlider.mount(thumbBox, row.thumb)) {
                    const nameBody = el('div', { className: 'search-name-body' }, [...nameTd.childNodes]);
                    nameTd.appendChild(el('div', { className: 'search-name-wrap' }, [thumbBox, nameBody]));
                    nameTd.classList.add('wl-name-thumb');
                }
            }
            tr.appendChild(nameTd);
            tr.appendChild(el('td', { className: 'wl-size', text: row.total_size ? fmtBytes(row.total_size) : '—' }));
            tr.appendChild(el('td', { className: 'wl-files-col', text: row.files_count != null ? String(row.files_count) : '—' }));
            const srcBadge = sourceBadge(row.source);
            const srcNote = sourceNote(row);
            if (srcNote) srcBadge.title = srcNote;
            tr.appendChild(el('td', { className: 'wl-source col-badge' }, srcBadge));
            const ipTd = el('td', { className: 'wl-ip', title: row.ip || '' });
            if (row.ip) {
                const a = el('a', { href: '#', title: t.key('js.wl.filter_by_ip', {ip: row.ip}), text: row.ip });
                a.addEventListener('click', (e) => { e.preventDefault(); setIpFilter(row); });
                ipTd.appendChild(a);
                if (state.wl.group && row.ip_group !== lastGroup && row.ip_count > 1) {
                    ipTd.appendChild(document.createTextNode(' '));
                    ipTd.appendChild(el('span', { className: 'wl-ip-count', title: t.key('js.wl.entries_from_ip'), text: '×' + row.ip_count }));
                }
            } else ipTd.textContent = '—';
            tr.appendChild(ipTd);
            const metaTd = el('td', { className: 'wl-meta col-badge' }, metaBadge(row.meta_status));
            if (row.meta_error) metaTd.title = row.meta_status === 'done' ? t.key('js.index.refresh_failed', { why: row.meta_error }) : row.meta_error;
            tr.appendChild(metaTd);
            tr.appendChild(el('td', { className: 'wl-sl', text: row.scraped_at ? `${row.scrape_seeders ?? 0} / ${row.scrape_leechers ?? 0}` : '—', title: row.scraped_at ? t.key('js.wl.scraped_at', {date: fmtDate(row.scraped_at)}) : t.key('js.wl.not_scraped_yet') }));
            tr.appendChild(el('td', { className: 'wl-date', text: fmtDate(row.created_at) }));
            const act = el('td', { className: 'wl-actions' });
            act.appendChild(iconBtn('bi-eye', t.key('js.wl.details'), 'btn-outline-info', () => WL.openDetails(row.id)));
            const magOpen = el('a', { className: 'btn btn-sm btn-outline-secondary wl-act', title: t.key('js.wl.open_magnet_in_client'), href: row.magnet }, Dom.glyph('bi-magnet'));
            act.appendChild(magOpen);
            act.appendChild(iconBtn('bi-clipboard', t.key('js.wl.copy_magnet'), 'btn-outline-secondary', (e) => copyToClipboard(row.magnet, e.currentTarget)));
            if (row.banned) act.appendChild(iconBtn('bi-unlock', t.key('js.wl.unban'), 'btn-outline-success', () => unbanHash(row.info_hash), 'admin/whitelist_unban'));
            else act.appendChild(iconBtn('bi-lock', t.key('js.wl.ban'), 'btn-outline-warning', () => banRows([row.id]), 'admin/whitelist_ban'));
            act.appendChild(iconBtn('bi-trash', t.key('js.common.delete'), 'btn-outline-danger', () => deleteRows([row.id]), 'admin/whitelist_delete'));
            tr.appendChild(act);
            tr.addEventListener('click', (e) => { if (e.target.closest('button') || e.target.closest('input') || e.target.closest('a') || e.target.closest('.wl-hash-cell')) return; WL.openDetails(row.id); });
            body.appendChild(tr);
            lastGroup = row.ip_group;
        });
        snapIcons(body);
        state.wl.page = r.page;
        renderPagination($('wl-pagination'), { total: r.total, page: r.page, pages: r.pages, onPage: (p) => { state.wl.page = p; loadWhitelist(); } });
        updateBulkBar();
        $('wl-select-all').checked = r.rows.length > 0 && r.rows.every(x => state.wl.selected.has(x.id));
        renderChips();
    }

    window.AdminCommon.poll(() => {
        if (state.view !== 'whitelist') return null;
        const busyFilter = state.wl.meta === 'pending' || state.wl.meta === 'fetching';
        const busyRows = [...state.wl.rows.values()].some(x => x.meta_status === 'pending' || x.meta_status === 'fetching');
        return busyFilter || busyRows ? loadWhitelist(true) : null;
    }, () => pace);

    function setIpFilter(row) {
        state.wl.ip = { row: row.id, text: row.ip }; state.wl.page = 1;
        loadWhitelist();
    }

    function renderChips() {
        const c = $('wl-chips');
        c.textContent = '';
        if (state.wl.ip) {
            const chip = el('span', { className: 'wl-chip' }, [t.key('js.wl.ip_prefix'), el('code', { text: state.wl.ip.text }), ' ']);
            const x = el('button', { type: 'button', className: 'wl-chip-x', title: t.key('js.wl.clear_ip_filter') }, Dom.glyph('bi-x'));
            x.addEventListener('click', () => { state.wl.ip = null; state.wl.page = 1; loadWhitelist(); });
            chip.appendChild(x);
            c.appendChild(chip);
        }
        c.classList.toggle('d-hidden', !c.children.length);
    }

    function updateBulkBar() {
        const n = state.wl.selected.size;
        $('wl-bulk').classList.toggle('d-hidden', n === 0);
        $('wl-bulk-count').textContent = t.key('js.wl.selected_count', {n});
    }

    async function deleteRows(ids) {
        if (!ids.length) return false;
        const look = await apiCall('admin/whitelist_delete', 'POST', { ids, look: 1 });
        if (!await confirmAction(t.key('js.wl.delete_from_wl_title'), t.key(ids.length === 1 ? 'js.wl.delete_confirm_one' : 'js.wl.delete_confirm_many', {n: ids.length}),
            { okLabel: t.key('js.common.delete'), after: look.texts > 0 ? t.key('js.wl.delete_texts_stay', { n: look.texts }) : '' })) return false;
        const r = await apiCall('admin/whitelist_delete', 'POST', { ids });
        if (r.success) { showToast(t.key('js.wl.removed_entries', {n: r.removed}), 'success'); ids.forEach(id => state.wl.selected.delete(id)); }
        else showToast(r.error || t.key('js.wl.delete_failed'), 'danger');
        loadWhitelist(); WL.loadStatus();
        return !!r.success;
    }

    async function banRows(ids) {
        if (!ids.length) return;
        const banLabel = t.key(ids.length === 1 ? 'js.wl.ban_n_one' : 'js.wl.ban_n_many', {n: ids.length});
        const reason = await promptModal({
            title: banLabel,
            label: t.key('js.wl.reason_optional'),
            placeholder: t.key('js.wl.ban_reason_placeholder'),
            hint: t.key('js.wl.ban_hint'),
            okLabel: banLabel,
            danger: true,
            multiline: true,
            maxlength: 255,
        });
        if (reason === null) return;
        const r = await apiCall('admin/whitelist_ban', 'POST', { ids, reason: reason.trim() });
        if (r.success) { showToast(t.key('js.wl.banned_result', {n: r.banned, affected: r.affected}), 'success'); sayBlock(r); ids.forEach(id => state.wl.selected.delete(id)); }
        else showToast(r.error || t.key('js.wl.ban_failed'), 'danger');
        loadWhitelist(); WL.loadStatus();
    }

    async function fetchMeta(ids, refresh, said) {
        let queued = 0, hb;
        for (let i = 0; i < ids.length; i += 500) {
            const r = await apiCall('admin/whitelist_fetch_meta', 'POST', { ids: ids.slice(i, i + 500), refresh: !!refresh });
            if (!r.success) { showToast(r.error || t.key('js.wl.request_failed'), 'danger'); return false; }
            queued += Number(r.queued) || 0;
            hb = r.worker_heartbeat_age;
        }
        const msg = [said ? said(queued) : t.key('js.wl.queued_of', {n: queued, total: ids.length})];
        const down = hb === null || hb === undefined;
        if (down) msg.push(t.key('js.wl.worker_down_warn')); else if (hb > 120) msg.push(t.key('js.wl.worker_heartbeat_old', {age: fmtAgo(hb)}));
        showToast(msg, down || hb > 120 ? 'warning' : 'success');
        return true;
    }

    const nearRadius = () => Math.max(1, parseInt(bodyDs.nearPages || '2', 10) || 2);
    const filesMode = () => (['scroll', 'button', 'all'].includes(bodyDs.filesMode) ? bodyDs.filesMode : 'button');
    let collectingNear = false;
    const collectNearRowsWl = () => nearRows({ endpoint: 'admin/fetch_whitelist', query: wlQuery(), page: state.wl.page, pages: state.wl.pages, near: nearRadius(), rows: [...state.wl.rows.values()], id: 'id' });
    async function metaRowsWl(rows, what) {
        const ids = rows.filter(r => r.meta_status === 'none' || r.meta_status === 'failed').map(r => r.id);
        if (!ids.length) { showToast(t.key('js.wl.nothing_to_queue_in', {what}), 'info'); return; }
        if (await fetchMeta(ids, false, (n) => t.key('js.wl.queued_of_missing', {n, total: ids.length, what}))) { WL.loadStatus(); loadWhitelist(); }
    }
    async function metaNearPagesWl() {
        if (collectingNear) return;
        collectingNear = true;
        try { await metaRowsWl(await collectNearRowsWl(), t.key('js.wl.near_pages_what', {n: nearRadius()})); }
        catch (e) { showToast(t.key('js.wl.near_pages_failed_2', {error: e.message || t.key('js.wl.error')}), 'danger'); }
        finally { collectingNear = false; }
    }

    const META_SCOPE_LABEL = { missing: t.key('js.wl.scope_missing'), failed: t.key('js.wl.meta_failed'), missing_failed: t.key('js.wl.scope_missing_failed'), all: t.key('js.wl.scope_all') };

    async function queueMetaScope(scope) {
        if (!META_SCOPE_LABEL[scope]) return;
        if (scope === 'all' && !await confirmAction(t.key('js.wl.refetch_all_title'), t.key('js.wl.refetch_all_body'), { okLabel: t.key('js.wl.queue_all'), danger: false })) return;
        await queueMany({ scope }, 'js.wl.worker_down_warn', (n) => n === 0 ? t.key('js.wl.nothing_to_queue_scope', { scope: META_SCOPE_LABEL[scope] })
            : t.key(n === 1 ? 'js.wl.queued_scope_one' : 'js.wl.queued_scope_many', { n, scope: META_SCOPE_LABEL[scope] }));
    }

    async function queueMany(body, down, words) {
        await withBusy($('btn-wl-meta-bulk'), async () => {
            const r = await apiCall('admin/whitelist_meta_queue', 'POST', body);
            if (!r.success) { showToast(r.error || t.key('js.wl.request_failed'), 'danger'); return; }
            const n = Number(r.queued) || 0, age = r.worker_heartbeat_age, idle = age === null || age === undefined;
            const warn = n > 0 && idle ? t.key(down) : n > 0 && age > 120 ? t.key('js.wl.worker_heartbeat_old', { age: fmtAgo(age) }) : '';
            showToast([words(n, r), warn], warn ? 'warning' : n ? 'success' : 'info');
        });
        WL.loadStatus(); loadWhitelist();
    }

    async function queueMetaDate(hours) {
        const range = await rangeOf(hours);
        if (range) await queueMany(Object.assign({ scope: 'date' }, range), 'js.wl.worker_down_warn_short', (n, r) => n === 0 ? t.key('js.wl.nothing_to_queue_window')
            : t.key(n === 1 ? 'js.wl.queued_added_one' : 'js.wl.queued_added_many', { n, from: fmtDate(r.from), to: fmtDate(r.to) }));
    }

    async function cancelMetaQueue() {
        if (!await confirmAction(t.key('js.wl.cancel_queue_title'), t.key('js.wl.cancel_queue_body'), { okLabel: t.key('js.wl.cancel_queue'), danger: true })) return;
        const r = await apiCall('admin/whitelist_meta_queue', 'POST', { scope: 'cancel' });
        if (r.success) showToast([t.key(r.cancelled === 1 ? 'js.wl.cancelled_one' : 'js.wl.cancelled_many', {n: r.cancelled}), r.restored ? t.key('js.wl.restored_done', {n: r.restored}) : '']);
        else showToast(r.error || t.key('js.wl.request_failed'), 'danger');
        loadWhitelist();
    }

    let scrapeRunning = false;
    let scrapeStop = false;
    async function scrapeBulk(scope, dateBody, idList) {
        const btn = $('btn-wl-scrape-bulk'), caret = $('btn-wl-scrape-caret'), label = $('wl-scrape-label');
        if (scrapeRunning) { scrapeStop = true; label.textContent = t.key('js.wl.stopping'); return; }
        if (collectingNear && !idList) { showToast(t.key('js.wl.near_pages_running'), 'info'); return; }
        const ids = scope === 'page' ? (idList || [...state.wl.rows.keys()]) : null;
        if (scope === 'page' && !ids.length) { showToast(t.key('js.wl.no_rows_to_scrape'), 'info'); return; }
        const chunks = ids ? Array.from({ length: Math.ceil(ids.length / 500) }, (_, i) => ids.slice(i * 500, i * 500 + 500)) : [null];
        scrapeRunning = true; scrapeStop = false;
        const origLabel = label.textContent;
        const origTitle = btn.title;
        caret.disabled = true;
        btn.classList.add('wl-busy');
        btn.title = t.key('js.wl.click_to_stop_batch');
        const progress = (...pieces) => { label.replaceChildren(...pieces); };
        let scraped = 0, requests = 0, failed = 0, rounds = 0, warning = null, aborted = false, stopped = false;
        progress(t.key('js.wl.stop_scraping'));
        outer:
        for (const chunk of chunks) {
            let afterId = 0;
            for (;;) {
                rounds++;
                const body = { scope, after_id: afterId };
                if (chunk) body.ids = chunk;
                if (dateBody) Object.assign(body, dateBody);
                const r = await apiCall('admin/whitelist_scrape_bulk', 'POST', body);
                if (!r.success) { showToast(r.error || t.key('js.wl.scrape_failed'), 'danger'); aborted = true; break outer; }
                scraped += Number(r.scraped) || 0;
                requests += Number(r.requests) || 0;
                failed += Number(r.failed) || 0;
                if (r.after_id) afterId = r.after_id;
                if (r.warning) warning = r.warning;
                progress(t.key('js.wl.stop_scraped', {n: scraped}), r.remaining ? t.key('js.wl.remaining_left', {n: r.remaining}) : '');
                if (scrapeStop) { stopped = true; break outer; }
                if (!r.truncated || rounds >= 200) break;
            }
            if (rounds >= 200) break;
        }
        if (stopped) showToast(t.key('js.wl.stopped_scraped', {n: scraped}), 'info');
        if (!aborted && !stopped) {
            const what = scope === 'page' ? t.key('js.wl.what_this_page') : scope === 'stale' ? t.key('js.wl.what_stale_rows') : scope === 'date' ? t.key('js.wl.what_selected_window') : t.key('js.wl.what_all_active');
            if (scraped === 0 && warning) showToast(t.key('js.wl.scrape_warning', {what, warning}), 'warning');
            else showToast([t.key(scraped === 1 ? 'js.wl.scraped_one' : 'js.wl.scraped_many', {n: scraped, what}), t.key(requests === 1 ? 'js.wl.in_requests_one' : 'js.wl.in_requests_many', {n: requests}),
                            failed ? ' — ' : '', failed ? t.key(failed === 1 ? 'js.wl.no_answer_one' : 'js.wl.no_answer_many', {n: failed}) : '', warning ? ' — ' + warning : ''],
                           failed || warning ? 'warning' : 'success');
        }
        label.textContent = origLabel;
        btn.classList.remove('wl-busy');
        btn.title = origTitle;
        caret.disabled = false;
        scrapeRunning = false; scrapeStop = false;
        loadWhitelist();
    }

    function initAddModal() {
        const modal = bootstrap.Modal.getOrCreateInstance($('wlAddModal'));
        const box = $('wl-add-input'), count = countEntries(box, $('wl-add-count'));
        $('btn-wl-add').addEventListener('click', () => { box.value = ''; count(); $('wl-add-results').textContent = ''; modal.show(); setTimeout(() => box.focus(), 300); });
        $('wl-add-submit').addEventListener('click', async () => {
            if (!box.value.trim()) return;
            const sum = { added: 0, exists: 0, banned: 0, invalid: 0 }, results = [];
            let failed = null;
            const done = await sendPacks(box, $('wl-add-submit'), $('wl-add-results'), 'admin/whitelist_add', {}, (r) => {
                Object.keys(sum).forEach(k => { sum[k] += Number(r.summary[k]) || 0; });
                results.push(...r.results);
                if (r.file && r.file.ok === false) failed = r.file.error || '';
            });
            renderAddResults($('wl-add-results'), results.concat((done.refused && done.refused.results) || []));
            if (done.sent) {
                showToast([t.key('js.wl.add_summary', sum), failed !== null ? ' — ' : '', failed !== null ? t.key('js.wl.add_file_failed', { error: failed }) : ''], failed !== null ? 'danger' : 'success');
                loadWhitelist(); WL.loadStatus();
            }
            if (done.refused) showToast([done.refused.error || t.key('js.wl.add_failed'), ' ', partSent(done)], 'danger');
        });
    }

    function renderAddResults(container, results) {
        container.textContent = '';
        const cls = { added: 'wl-b-ok', exists: 'wl-b-api', waiting: 'wl-b-pending', rejected: 'wl-b-bad', banned: 'wl-b-bad', invalid: 'wl-b-warn' };
        results.forEach(x => {
            container.appendChild(el('div', { className: 'wl-add-row' }, [badge(cls[x.status] ? t.key('js.wl.add_st_' + x.status) : x.status, cls[x.status] || ''), ' ', el('code', { text: x.hash || (x.input || '').slice(0, 60) }), x.error ? el('span', { className: 'text-muted wl-small', text: ' — ' + x.error }) : null]));
        });
    }

    async function partnerReview(op, ids, again) {
        const note = op === 'approve' ? '' : await promptModal({ title: t.key('js.wl.reject_title', { n: ids.length }), label: t.key('js.wl.reject_why'), hint: t.key('js.wl.reject_why_hint'),
                                                                 maxlength: 255, okLabel: t.key('js.wl.review_reject'), danger: true });
        if (note === null) return false;
        const r = await apiCall('admin/whitelist_review', 'POST', { op, ids, note, force: again ? 1 : 0 });
        if (r.error) { showToast(r.error, 'error'); return false; }
        if (r.changed) showToast(t.key(op === 'approve' ? 'js.wl.approved_n' : 'js.wl.rejected_n', { n: r.changed }));
        else showToast(t.key('js.wl.review_nothing'), 'warning');
        return true;
    }

    document.addEventListener('DOMContentLoaded', () => {
        const loadWlDebounced = debounce(() => loadWhitelist(), DEBOUNCE.sort);
        wlSort = makeSortStack({ table: $('wl-table'), defaultSort: [{ col: 'date', dir: 'desc' }], onChange: () => { state.wl.page = 1; loadWlDebounced(); } });
        wlSort.bindHeaders();
        initAddModal();

        const searchInput = $('wl-search');
        const doSearch = debounce(() => { state.wl.search = searchInput.value.trim(); state.wl.page = 1; loadWhitelist(); }, window.AdminCommon.DEBOUNCE.search);
        searchInput.addEventListener('input', doSearch);
        bindSearchClear(searchInput, $('wl-search-clear'), () => { state.wl.search = ''; state.wl.page = 1; loadWhitelist(); });
        $('wl-search-files').addEventListener('change', (e) => { state.wl.searchFiles = e.target.checked; state.wl.page = 1; if (state.wl.search) loadWhitelist(); });
        $('wl-filter-source').addEventListener('change', (e) => { state.wl.source = e.target.value; state.wl.page = 1; loadWhitelist(); });
        const fHost = $('wl-filters');
        if (fHost && window.SearchFilters) {
            let catalog = [];
            try { catalog = JSON.parse(fHost.dataset.catalog || '[]'); } catch (e) { catalog = []; }
            state.wl.filters = window.SearchFilters.mount(fHost, { catalog, facts: fHost.dataset.facts === '1', desc: fHost.dataset.desc === '1', ui: 'panel',
                                                                   onChange: () => { state.wl.page = 1; loadWhitelist(); } });
        }
        $('wl-filter-meta').addEventListener('change', (e) => { state.wl.meta = e.target.value; state.wl.page = 1; loadWhitelist(); });
        const wlPp = $('wl-perpage');
        if (wlPp) {
            try { const v = localStorage.getItem('thx_wl_perpage'); if (v && [...wlPp.options].some(o => o.value === v)) wlPp.value = v; } catch (e) {}
            wlPp.addEventListener('change', () => { try { localStorage.setItem('thx_wl_perpage', wlPp.value); } catch (e) {} state.wl.page = 1; loadWhitelist(); });
        }
        $('wl-filter-banned').addEventListener('change', (e) => { state.wl.banned = e.target.value; state.wl.page = 1; loadWhitelist(); });
        const revSel = $('wl-filter-review');
        if (revSel) revSel.addEventListener('change', (e) => { state.wl.review = e.target.value; state.wl.page = 1; loadWhitelist(); });
        const contentSel = $('wl-filter-content');
        if (contentSel) contentSel.addEventListener('change', (e) => { state.wl.content = e.target.value; state.wl.page = 1; loadWhitelist(); });
        const waitBtn = $('wl-waiting');
        if (waitBtn) waitBtn.addEventListener('click', () => {
            const on = state.wl.review === 'pending';
            state.wl.review = on ? '' : 'pending';
            if (revSel) revSel.value = state.wl.review;
            state.wl.page = 1;
            loadWhitelist();
        });
        const partnerReviewAct = async (op) => {
            if (!state.wl.selected.size || !await partnerReview(op, [...state.wl.selected])) return;
            state.wl.selected.clear();
            loadWhitelist();
            WL.loadStatus();
        };
        const apBtn = $('wl-approve');
        if (apBtn) apBtn.addEventListener('click', () => partnerReviewAct('approve'));
        const rjBtn = $('wl-reject');
        if (rjBtn) rjBtn.addEventListener('click', () => partnerReviewAct('reject'));
        $('wl-group-ip').addEventListener('change', (e) => {
            state.wl.group = e.target.checked; state.wl.page = 1;
            if (state.wl.group) wlSort.set([{ col: 'ip', dir: 'asc' }, { col: 'date', dir: 'desc' }]); else wlSort.reset();
            loadWhitelist();
        });
        $('wl-select-all').addEventListener('change', (e) => {
            state.wl.rows.forEach((row, id) => { if (e.target.checked) state.wl.selected.add(id); else state.wl.selected.delete(id); });
            document.querySelectorAll('.wl-row-check').forEach(cb => { cb.checked = e.target.checked; });
            updateBulkBar();
        });
        $('wl-body').addEventListener('change', (e) => {
            if (!e.target.classList.contains('wl-row-check')) return;
            const id = parseInt(e.target.dataset.id, 10);
            if (e.target.checked) state.wl.selected.add(id); else state.wl.selected.delete(id);
            updateBulkBar();
        });
        $('btn-bulk-clear').addEventListener('click', () => { state.wl.selected.clear(); document.querySelectorAll('.wl-row-check').forEach(cb => { cb.checked = false; }); $('wl-select-all').checked = false; updateBulkBar(); });
        $('btn-bulk-delete').addEventListener('click', () => deleteRows([...state.wl.selected]));
        $('btn-bulk-ban').addEventListener('click', () => banRows([...state.wl.selected]));
        $('btn-bulk-meta').addEventListener('click', async () => {
            if (!state.wl.selected.size || !await fetchMeta([...state.wl.selected], false)) return;
            state.wl.selected.clear();
            WL.loadStatus(); loadWhitelist();
        });
        // Bootstrap does not close the menu of a button that is switched off meanwhile.
        const closeMenu = (toggleId) => { const t = $(toggleId); if (t && bootstrap.Dropdown) bootstrap.Dropdown.getOrCreateInstance(t).hide(); };
        document.querySelectorAll('#wl-meta-bulk-group [data-meta-scope]').forEach(b => b.addEventListener('click', () => { closeMenu('btn-wl-meta-bulk'); queueMetaScope(b.dataset.metaScope); }));
        document.querySelectorAll('#wl-meta-bulk-group [data-meta-date]').forEach(b => b.addEventListener('click', () => { closeMenu('btn-wl-meta-bulk'); queueMetaDate(b.dataset.metaDate === 'custom' ? 'custom' : Number(b.dataset.metaDate)); }));
        document.querySelectorAll('#wl-meta-bulk-group [data-meta-cancel]').forEach(b => b.addEventListener('click', () => { closeMenu('btn-wl-meta-bulk'); cancelMetaQueue(); }));
        document.querySelectorAll('#wl-meta-bulk-group [data-meta-restore]').forEach(b => b.addEventListener('click', async () => {
            closeMenu('btn-wl-meta-bulk');
            const r = await apiCall('admin/whitelist_meta_queue', 'POST', { scope: 'restore' });
            if (r.success) { showToast(r.restored ? t.key('js.wl.restored_rows', { n: r.restored }) : t.key('js.wl.nothing_to_restore'), r.restored ? 'success' : 'info'); loadWhitelist(); WL.loadStatus(); }
            else showToast(r.error || t.key('js.wl.rebuild_failed'), 'danger');
        }));
        document.querySelectorAll('#wl-meta-bulk-group [data-meta-page]').forEach(b => b.addEventListener('click', () => { closeMenu('btn-wl-meta-bulk'); metaRowsWl([...state.wl.rows.values()], t.key('js.wl.what_this_page')); }));
        document.querySelectorAll('#wl-meta-bulk-group [data-meta-near]').forEach(b => b.addEventListener('click', () => { closeMenu('btn-wl-meta-bulk'); metaNearPagesWl(); }));
        document.querySelectorAll('#wl-scrape-bulk-group [data-scrape-scope]').forEach(b => b.addEventListener('click', () => { closeMenu('btn-wl-scrape-caret'); scrapeBulk(b.dataset.scrapeScope); }));
        document.querySelectorAll('#wl-scrape-bulk-group [data-scrape-near]').forEach(b => b.addEventListener('click', async () => {
            closeMenu('btn-wl-scrape-caret');
            if (scrapeRunning) { scrapeBulk('page'); return; }
            if (collectingNear) return;
            collectingNear = true;
            const label = $('wl-scrape-label');
            const orig = label.textContent;
            label.textContent = t.key('js.wl.collecting');
            let rows;
            try { rows = await collectNearRowsWl(); }
            catch (e) { showToast(t.key('js.wl.near_pages_failed_2', { error: e.message || t.key('js.wl.error') }), 'danger'); return; }
            finally { collectingNear = false; label.textContent = orig; }
            if (!rows.length) { showToast(t.key('js.wl.no_rows_near_pages'), 'info'); return; }
            scrapeBulk('page', null, rows.map(r => r.id));
        }));
        document.querySelectorAll('#wl-scrape-bulk-group [data-scrape-date]').forEach(b => b.addEventListener('click', async () => {
            closeMenu('btn-wl-scrape-caret');
            const range = await rangeOf(b.dataset.scrapeDate);
            if (range) scrapeBulk('date', range);
        }));
        $('btn-wl-scrape-bulk').addEventListener('click', () => scrapeBulk('page'));
        if (new URLSearchParams(window.location.search).get('show') === 'dead') state.wl.banned = $('wl-filter-banned').value = 'dead';
        loadWhitelist();
    });

    Object.assign(WL, { loadWhitelist, filesMode, fetchMeta, setIpFilter, partnerReview, banRows, deleteRows });
})();
