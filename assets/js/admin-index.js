(function () {
    'use strict';
    const A = window.AdminCommon;
    if (!A) return;
    const { apiCall, el, badge, kv, iconBtn, contentBlock, rangeOf, wholeList, debounce, DEBOUNCE, showToast, confirmAction, makeSortStack, renderPagination, fmtBytes, fmtDate, copyToClipboard, hashFromUrl, bindHashModal, bindSearchClear, buildFileTree, busyDot, busyWith } = A;
    const $ = (id) => document.getElementById(id);

    const state = { page: 1, pages: 1, search: '', searchFiles: false, meta: '', life: '', desc: '', sort: [{ col: 'last', dir: 'desc' }], selected: new Set(), rows: [] };
    let filters = null;
    const nearRadius = () => Math.max(1, parseInt(document.body.dataset.nearPages || '2', 10) || 2);
    const filesMode = () => (['scroll', 'button', 'all'].includes(document.body.dataset.filesMode) ? document.body.dataset.filesMode : 'button');
    let modal = null;

    async function loadStatus() {
        const s = await apiCall('admin/index_status');
        if (!s || s.error) { markStale(s && s.error); return; }
        stale = false;
        document.querySelector('#idx-status-card .idx-stale')?.remove();
        renderStatus(s);
    }

    let stale = false;
    function markStale(why) {
        if (stale) return;
        stale = true;
        const box = document.getElementById('idx-status-card');
        if (!box) return;
        const n = el('div', { className: 'alert alert-warning py-2 wl-small mt-2 idx-stale',
            text: t.key('js.index.stale_status', { why: why ? ' (' + why + ')' : '' }) });
        if (!box.querySelector('.idx-stale')) box.appendChild(n);
    }
    const num = (n) => t.num(Number(n) || 0);
    function renderStatus(s) {
        const c = s.counts || {}, st = s.state || {};
        $('idx-disabled-note').style.display = s.enabled ? 'none' : '';
        const grid = $('idx-status-grid');
        grid.textContent = '';
        grid.appendChild(kv(t.key('js.index.index'), [
            badge(s.enabled ? t.key('js.index.enabled') : t.key('js.index.disabled'), s.enabled ? 'wl-b-ok' : 'wl-b-warn'), ' ',
            el('span', { className: 'text-muted wl-small', text: t.key('js.index.not_whitelist') }),
        ]));
        const overCap = (c.total || 0) > (s.max_rows || 0);
        grid.appendChild(kv(t.key('js.wl.kv_db_rows'), [
            el('span', { text: t.key('js.index.n_total', { n: num(c.total) }) }), ' · ',
            el('span', { className: 'text-muted', text: t.key('js.index.cap_n', { n: num(s.max_rows) }) }),
            ...(overCap ? [' ', badge(t.key('js.index.over_cap'), 'wl-b-warn')] : []),
        ]));
        grid.appendChild(kv(t.key('js.index.lifecycle'), [
            el('span', { text: t.key('js.index.n_in_grace', { n: num(c.in_grace) }) }), ' · ',
            el('span', { text: t.key('js.index.n_protected', { n: num(c.protected) }) }), ' · ',
            el('span', { text: t.key('js.index.n_promoted', { n: num(c.promoted) }) }),
            el('div', { className: 'wl-small text-muted', text: t.key('js.index.grace_protect', { grace: s.grace_days, protect: s.protect_days }) }),
        ]));
        grid.appendChild(kv(t.key('js.wl.lbl_metadata'), [
            el('span', { text: t.key('js.index.n_done', { n: num(c.meta_done) }) }), ' · ',
            el('span', { text: t.key('js.index.n_queued', { n: num((c.meta_pending || 0) + (c.meta_fetching || 0)) }) }), ' · ',
            el('span', { text: t.key('js.index.n_failed', { n: num(c.meta_failed) }) }),
            el('div', { className: 'wl-small text-muted' }, [s.meta_auto_queue ? t.key('js.index.auto_queue_on') : t.key('js.index.budget_today', { used: num(st.meta_budget_used), total: num(s.meta_daily_budget) }), ' · ', t.key('js.index.n_file_entries', { n: (c.files_approx ? '≈ ' : '') + num(c.files) })]),
        ]));
        const fl = s.flow || {};
        if (fl.expiring_24h !== undefined) {
            const win = Number(s.grace_days) || 0;
            const cover = fl.days_to_cover;
            const mismatch = cover && win && cover > win;
            grid.appendChild(kv(t.key('js.index.lifecycle_rates'), [
                el('span', { text: t.key('js.index.n_resolved_24h', { n: num(fl.resolved_24h) }) }), ' · ',
                el('span', { className: mismatch ? 'text-warning' : '', text: t.key('js.index.n_expiring_24h', { n: num(fl.expiring_24h) }) }),
                el('div', { className: 'wl-small text-muted' }, cover
                    ? [t.key('js.index.pass_rate', { cover, win }), mismatch ? t.key('js.index.pass_rate_mismatch') : '']
                    : [t.key('js.index.pass_rate_none')]),
            ]));
        }
        const wk = s.worker || {};
        if (wk.max_files || wk.max_files_asked) {
            const parts = [el('span', {
                text: wk.max_files ? t.key('js.index.worker_files_running', { n: num(wk.max_files) })
                                   : t.key('js.index.worker_files_unknown'),
            })];
            const ws = wk.max_files_state || 'ok';
            if (ws === 'unsupported') {
                parts.push(el('div', { className: 'wl-small text-warning',
                    text: t.key('js.index.worker_files_unsupported', { asked: num(wk.max_files_asked) }) }));
            } else if (ws === 'over_max') {
                parts.push(el('div', { className: 'wl-small text-warning',
                    text: t.key('js.index.worker_files_over_max', { running: num(wk.max_files), asked: num(wk.max_files_asked), max: num(wk.max_files_max) }) }));
            } else if (ws === 'mismatch') {
                parts.push(el('div', { className: 'wl-small text-warning',
                    text: t.key('js.index.worker_files_mismatch', { running: num(wk.max_files), asked: num(wk.max_files_asked) }) }));
            } else if (!wk.max_files_asked) {
                parts.push(el('div', { className: 'wl-small text-muted',
                    text: t.key('js.index.worker_files_config', { n: num(wk.max_files_config || wk.max_files) }) }));
            }
            grid.appendChild(kv(t.key('js.index.worker_files'), parts));
        }
        const lp = st.last_poll;
        const lpShort = !!(lp && lp.truncated && st.last_partial && st.last_partial.at === lp.at);
        grid.appendChild(kv(t.key('js.index.poll'), [
            st.last_poll_at ? el('span', { text: fmtDate(st.last_poll_at) }) : badge(t.key('js.common.never'), 'wl-b-muted'),
            ...(lp && lp.truncated ? [' ', badge(lpShort ? t.key('js.index.ended_early_badge') : t.key('js.index.truncated_resumes'), 'wl-b-pending wl-badge-wrap')] : []),
            el('div', { className: 'wl-small text-muted' }, [lp ? t.key('js.index.poll_stats', { seen: num(lp.entries), kept: num(lp.kept), s: t.dec(lp.ms / 1000, 1) }) : '', t.key('js.index.every_n_min', { n: s.poll_minutes })]),
        ]));
        grid.appendChild(kv(t.key('js.index.last_error'), st.last_error
            ? [badge(t.key('js.wl.error'), 'wl-b-bad'), ' ', el('span', { className: 'wl-small', text: t.find(st.last_error, 'api.') })]
            : [badge(t.key('js.index.none'), 'wl-b-ok')]));
        const par = st.last_partial;
        if (par) {
            grid.appendChild(kv(t.key('js.index.partial_fetch'), [
                badge(t.key('js.index.kept_what_arrived'), 'wl-b-pending'), ' ',
                el('span', { className: 'wl-small', text: t.key('js.index.partial_detail', { n: num(par.entries), mib: t.dec(par.bytes / 1048576, 1), reason: par.reason }) }),
            ]));
        }
        $('idx-status-updated').replaceChildren(t.key('js.index.source_url', { url: (s.source_url || '').replace(/^https?:\/\//, '') }), ' · ',
            t.key(s.counts_stale ? 'js.index.counted_old' : 'js.index.counted', { at: fmtDate(s.counts_at) }));
    }

    function sortParam() { return state.sort.map(s => s.col + ':' + s.dir).join(','); }
    function listQuery(page) {
        const qs = new URLSearchParams({ page: String(page), sort: sortParam() });
        qs.set('per_page', $('idx-perpage').value);
        if (state.search) qs.set('search', state.search);
        if (state.searchFiles) qs.set('search_files', '1');
        if (state.meta) qs.set('meta', state.meta);
        if (state.life) qs.set('life', state.life);
        if (state.desc) qs.set('desc', state.desc);
        if (filters) Object.entries(filters.params()).forEach(([k, v]) => qs.set(k, v));
        return qs;
    }
    const narrowed = () => !!(state.search || state.meta || state.life || state.desc || (filters && Object.keys(filters.params()).length));
    function clearSearch() {
        state.search = state.meta = state.life = state.desc = ''; state.page = 1;
        ['idx-search', 'idx-filter-meta', 'idx-filter-life', 'idx-filter-desc'].forEach(id => { $(id).value = ''; });
        if (filters) filters.fromParams(new URLSearchParams());
        $('idx-search').dispatchEvent(new Event('input'));
    }
    let loadSeq = 0, onWay = 0, pace = 5000;
    async function load(silent = false) {
        if (silent && onWay) return;
        const qs = listQuery(state.page);
        const my = ++loadSeq;
        busyDot($('idx-total'), true);
        if (!silent) $('idx-table').classList.add('tbl-loading');
        const settle = () => { if (my === loadSeq) { busyDot($('idx-total'), false); $('idx-table').classList.remove('tbl-loading'); } };
        let data;
        const from = Date.now();
        onWay++;
        try { data = await apiCall('admin/fetch_index&' + qs.toString()); }
        finally { onWay--; pace = Date.now() - from > 2000 ? (Date.now() - from) * 10 : 5000; }
        if (my !== loadSeq) return;
        settle();
        if (data.error) { if (!silent) showToast(t.key('js.index.load_failed', { error: data.error }), 'error'); return; }
        if (state.page > data.pages) { state.page = data.pages; load(silent); return; }
        state.rows = data.rows || [];
        state.pages = data.pages || 1;
        renderRows(data);
        const total = data.total_capped ? t.num(data.total || 0) + '+' : t.num(data.total || 0);
        $('idx-total').textContent = data.total_at && Date.now() / 1000 - data.total_at > 600
            ? t.key('js.index.n_rows_at', { n: total, at: fmtDate(data.total_at) }) : t.key('js.index.n_rows', { n: total });
        const inFiles = { capped: 'js.app.files_capped', failed: 'js.app.files_failed', busy: 'js.app.files_busy', skipped: 'js.app.files_skipped' }[data.files];
        const notes = [data.building ? t.key('js.app.index_building') : '', inFiles ? t.key(inFiles, { n: t.num(5000) }) : ''].filter(Boolean);
        $('idx-files-note').replaceChildren(...notes.flatMap((line, i) => (i ? [' ', line] : [line])));
        $('idx-files-note').classList.toggle('d-hidden', !notes.length);
        renderPagination($('idx-pagination'), { total: data.total, page: data.page, pages: data.pages, onPage: (p) => { state.page = p; load(); } });
        syncBulkbar();
    }
    function metaBadge(status, err) {
        const map = { none: ['—', 'wl-b-muted'], pending: [t.key('js.wl.meta_pending'), 'wl-b-pending'], fetching: [t.key('js.wl.meta_fetching'), 'wl-b-pending'], done: [t.key('js.wl.meta_done'), 'wl-b-ok'], failed: [t.key('js.wl.meta_failed'), 'wl-b-bad'] };
        const m = map[status] || map.none;
        return el('span', { className: 'wl-badge ' + m[1], title: err ? (status === 'done' ? t.key('js.index.refresh_failed', { why: err }) : err) : '' }, m[0]);
    }
    function renderRows(data) {
        const tb = $('idx-body');
        tb.textContent = '';
        if (!state.rows.length) {
            const cell = el('td', { colSpan: 10, className: 'text-center text-muted py-4' }, t.key(narrowed() ? 'js.index.empty_search' : (data.enabled ? 'js.index.empty_enabled' : 'js.index.empty_disabled')));
            if (narrowed()) {
                const clear = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary ms-2' }, t.key('js.index.clear_search'));
                clear.addEventListener('click', clearSearch);
                cell.appendChild(clear);
            }
            tb.appendChild(el('tr', {}, cell));
            return;
        }
        state.rows.forEach(r => {
            const tr = el('tr', { className: state.selected.has(r.info_hash) ? 'table-active' : null, 'data-id': r.info_hash });
            const cb = el('input', { type: 'checkbox', className: 'idx-row-check', 'aria-label': t.key('js.wl.select_row', { name: r.name || r.info_hash }) });
            cb.checked = state.selected.has(r.info_hash);
            cb.addEventListener('change', () => { if (cb.checked) state.selected.add(r.info_hash); else state.selected.delete(r.info_hash); tr.classList.toggle('table-active', cb.checked); syncBulkbar(); });
            tr.appendChild(el('td', {}, cb));
            const hashShort = r.info_hash.slice(0, 12) + '…';
            const hashCell = el('td', { className: 'wl-hash-cell font-mono', title: r.info_hash }, [
                el('span', { text: hashShort }),
                el('button', { type: 'button', className: 'btn btn-sm wl-copy', title: t.key('js.wl.copy_hash') }, Dom.glyph('bi-clipboard')),
            ]);
            hashCell.querySelector('button').addEventListener('click', (e) => { e.stopPropagation(); copyToClipboard(r.info_hash, e.currentTarget); });
            tr.appendChild(hashCell);
            const marks = [];
            if (r.protected) marks.push(el('i', { className: 'bi bi-shield-fill idx-mark', role: 'img', title: t.key('js.index.protected_title'), 'aria-label': t.key('js.index.protected_title') }));
            if (r.promoted) marks.push(el('i', { className: 'bi bi-star-fill idx-mark', role: 'img', title: t.key('js.index.promoted'), 'aria-label': t.key('js.index.promoted') }));
            [[1, 'bi-file-earmark-text', 'js.index.desc_text'], [2, 'bi-image', 'js.index.desc_pics'], [4, 'bi-play-circle', 'js.index.desc_video']].forEach(([bit, glyph, key]) => {
                if (r.desc & bit) marks.push(el('i', { className: 'bi ' + glyph + ' idx-mark idx-desc-mark', role: 'img', title: t.key(key), 'aria-label': t.key(key) }));
            });
            const nameCell = el('td', { className: 'wl-name-cell' }, el('div', { className: 'idx-name-row' },
                [el('span', { className: 'idx-name', text: r.name || '—', title: r.name || '' }), ...marks]));
            if (r.facts && window.FactChips) {
                const chips = window.FactChips.render(r.facts, filters ? (id) => filters.addTag(id) : null);
                if (chips) nameCell.appendChild(chips);
            }
            if (r.thumb && window.ThumbSlider) {
                const thumbBox = el('div', { className: 'search-thumb' });
                if (window.ThumbSlider.mount(thumbBox, r.thumb)) {
                    const nameBody = el('div', { className: 'search-name-body' }, [...nameCell.childNodes]);
                    nameCell.appendChild(el('div', { className: 'search-name-wrap' }, [thumbBox, nameBody]));
                }
            }
            tr.appendChild(nameCell);
            tr.appendChild(el('td', { className: 'font-mono', text: r.total_size ? fmtBytes(r.total_size) : '—' }));
            tr.appendChild(el('td', { className: 'font-mono', text: r.files_count != null ? String(r.files_count) : '—' }));
            const sl = r.last_seeders + ' / ' + r.last_leechers;
            tr.appendChild(el('td', { className: 'font-mono', title: t.key('js.index.peak_seeders_n', { n: r.peak_seeders || 0 }) }, sl));
            tr.appendChild(el('td', { className: 'font-mono', text: String(r.seen_count || 0) }));
            tr.appendChild(el('td', { className: 'idx-dates' }, [el('span', { className: 'text-muted', text: fmtDate(r.first_seen) }), el('br'), el('span', { text: fmtDate(r.last_seen) })]));
            tr.appendChild(el('td', { className: 'col-badge' }, metaBadge(r.meta_status, r.meta_error)));
            const act = el('td', { className: 'th-actions' });
            const view = iconBtn('bi-eye', t.key('js.wl.details'), 'btn-outline-info', () => openModal(r.info_hash));
            const mag = el('a', { className: 'btn btn-sm btn-outline-secondary wl-act', title: t.key('js.wl.open_magnet_in_client'), href: r.magnet }, Dom.glyph('bi-magnet'));
            const promote = iconBtn('bi-arrow-up-circle', t.key('js.index.promote_whitelist'), 'btn-outline-success', () => promoteHashes([r.info_hash]), 'admin/index_promote');
            act.appendChild(view); act.appendChild(mag); act.appendChild(promote);
            tr.appendChild(act);
            tr.addEventListener('click', (e) => { if (e.target.closest('button') || e.target.closest('input') || e.target.closest('a')) return; openModal(r.info_hash); });
            tb.appendChild(tr);
        });
        A.snapIcons(tb);
        const all = $('idx-check-all');
        all.checked = state.rows.length > 0 && state.rows.every(r => state.selected.has(r.info_hash));
    }

    function syncBulkbar() {
        const n = state.selected.size;
        $('idx-bulkbar').classList.toggle('d-hidden', n === 0);
        $('idx-sel-count').textContent = t.key('js.index.n_selected', { n });
    }

    let hashView = null, openSeq = 0;
    async function openModal(hash) {
        const my = ++openSeq;
        window.AdminCommon.resizableDialog($('idxModal'), 'thx-idx-detail-size');
        modal = modal || bootstrap.Modal.getOrCreateInstance($('idxModal'));
        if (!hashView) $('idxModal').addEventListener('hidden.bs.modal', () => { openSeq++; });
        hashView = hashView || bindHashModal($('idxModal'), 'admin-index');
        hashView.show(hash);
        const body = $('idx-modal-body');
        body.textContent = ''; body.appendChild(el('div', { className: 'text-center text-muted py-4' }, [el('span', { className: 'spinner-border spinner-border-sm' }), ' ', t.key('js.common.loading')]));
        modal.show();
        const d = await apiCall('admin/index_item' + (filesMode() === 'all' ? '&files_all=1' : '') + '&hash=' + encodeURIComponent(hash));
        if (my !== openSeq) return;
        const it = d.item;
        if (d.error || !it) { body.replaceChildren(el('div', { className: 'text-danger', text: d.error || t.key('js.index.load_failed', { error: '' }) })); return; }
        body.textContent = '';
        if (Array.isArray(d.gallery) && d.gallery.length && window.InfoGallery) body.appendChild(window.InfoGallery(d.gallery));
        if (d.facts && window.FactChips) {
            const chips = window.FactChips.render(d.facts, null, { all: true });
            if (chips) body.appendChild(el('div', { className: 'wl-detail-tags' }, chips));
        }
        const kv = (k, v) => el('div', { className: 'idx-mkv' }, [el('span', { className: 'idx-mkv-k', text: k }), el('span', { className: 'idx-mkv-v' }, v)]);
        const META_WORD = { pending: 'js.wl.meta_pending', fetching: 'js.wl.meta_fetching', done: 'js.wl.meta_done', failed: 'js.wl.meta_failed' };
        const grid = el('div', { className: 'idx-mgrid' }, [
            kv(t.key('js.wl.lbl_info_hash'), it.info_hash),
            kv(t.key('js.wl.lbl_name'), it.name || '—'),
            kv(t.key('js.wl.lbl_size'), it.total_size ? t.key('js.index.size_files', { size: fmtBytes(it.total_size), n: it.files_count || 0 }) : '—'),
            kv(t.key('js.index.seeders_leechers'), it.last_seeders + ' / ' + it.last_leechers),
            kv(t.key('js.index.peak_seeders'), String(it.peak_seeders || 0)),
            kv(t.key('js.index.seen_count'), String(it.seen_count || 0)),
            kv(t.key('js.index.first_seen'), fmtDate(it.first_seen)),
            kv(t.key('js.index.last_seen'), fmtDate(it.last_seen)),
            kv(t.key('js.index.grace_until'), it.grace_until ? fmtDate(it.grace_until) : '—'),
            kv(t.key('js.index.protected_until'), it.protected_until ? fmtDate(it.protected_until) : '—'),
            kv(t.key('js.wl.lbl_metadata'), [META_WORD[it.meta_status] ? t.key(META_WORD[it.meta_status]) : (it.meta_status || '—'), it.meta_error ? ' — ' : '', it.meta_error ? (it.meta_status === 'done' ? t.key('js.index.refresh_failed', { why: it.meta_error }) : it.meta_error) : '']),
            kv(t.key('js.index.promoted'), it.promoted_at ? fmtDate(it.promoted_at) : t.key('js.index.no')),
        ]);
        body.appendChild(grid);
        if (d.whitelisted) body.appendChild(el('div', { className: 'alert alert-info py-1 px-2 my-2', text: t.key('js.index.already_whitelisted') }));
        if (d.banned) body.appendChild(el('div', { className: 'alert alert-warning py-1 px-2 my-2', text: t.key('js.index.hash_banned') }));
        const magWrap = el('div', { className: 'idx-magnet my-2' }, [
            el('input', { className: 'form-control form-control-sm bg-dark text-light border-secondary font-mono', readonly: true, value: d.magnet }),
            el('button', { type: 'button', className: 'btn btn-sm btn-outline-info', title: t.key('js.index.copy_magnet') }, Dom.glyph('bi-clipboard')),
            el('a', { className: 'btn btn-sm btn-outline-secondary', href: d.magnet,
                      title: t.key('js.wl.open_in_client'), 'aria-label': t.key('js.wl.open_magnet_in_client') },
               Dom.glyph('bi-magnet')),
        ]);
        magWrap.querySelector('button').addEventListener('click', (e) => copyToClipboard(d.magnet, e.currentTarget));
        body.appendChild(magWrap);
        const cb = contentBlock(d.content);
        if (cb) body.appendChild(cb);
        const actions = el('div', { className: 'd-flex flex-wrap gap-2 my-2' }, [
            el('button', { needs: 'admin/index_promote', type: 'button', className: 'btn btn-sm btn-outline-success', id: 'm-promote' }, [Dom.glyph('bi-arrow-up-circle'), ' ', t.key('js.index.promote_whitelist')]),
            el('button', { needs: 'admin/index_fetch_meta', type: 'button', className: 'btn btn-sm btn-outline-info', id: 'm-meta' }, [Dom.glyph('bi-cloud-download'), ' ', t.key('js.wl.fetch_metadata')]),
            el('button', { needs: 'admin/index_scrape', type: 'button', className: 'btn btn-sm btn-outline-info', id: 'm-scrape' }, [Dom.glyph('bi-arrow-repeat'), ' ', t.key('js.index.btn_refresh_sl')]),
            el('button', { needs: 'admin/index_delete', type: 'button', className: 'btn btn-sm btn-outline-danger', id: 'm-delete' }, [Dom.glyph('bi-trash'), ' ', t.key('js.common.delete')]),
        ]);
        if (canBan && !d.banned) {
            const ban = el('button', { type: 'button', className: 'btn btn-sm btn-outline-danger', id: 'm-ban' }, [Dom.glyph('bi-slash-circle'), ' ', t.key('js.index.ban')]);
            ban.addEventListener('click', () => banHashes([hash], true));
            actions.appendChild(ban);
        }
        body.appendChild(actions);
        actions.querySelector('#m-promote').addEventListener('click', () => promoteHashes([hash], true));
        actions.querySelector('#m-meta').addEventListener('click', async () => { const r = await apiCall('admin/index_fetch_meta', 'POST', { hashes: [hash] }); if (!r.success || r.error) { showToast(r.error || t.key('js.index.queue_failed'), 'error'); return; } showToast(t.key('js.index.queued_n_meta', { n: r.queued })); });
        actions.querySelector('#m-scrape').addEventListener('click', async () => { const r = await apiCall('admin/index_scrape', 'POST', { hash }); if (r.success) { showToast(t.key('js.index.scraped_sl', { s: r.scrape.seeders, l: r.scrape.leechers })); openModal(hash); } else showToast(r.error || t.key('js.wl.scrape_failed'), 'warning'); });
        actions.querySelector('#m-delete').addEventListener('click', async () => { if (await confirmAction(t.key('js.index.delete_entry_title'), t.key('js.index.delete_entry_body'), { danger: true, okLabel: t.key('js.common.delete') })) { const r = await apiCall('admin/index_delete', 'POST', { hashes: [hash] }); if (!r.success || r.error) { showToast(r.error || t.key('js.wl.delete_failed'), 'error'); return; } showToast(t.key('js.index.deleted')); modal.hide(); state.selected.delete(hash); load(); loadStatus(); } });
        if (d.files && d.files.length) {
            const list = el('div', { className: 'idx-files mt-2' });
            const fill = (files, truncated, short, capped) => {
                const nodes = [el('h3', { className: 'h6 text-muted', text: short && it.files_count
                    ? t.key('js.app.files_count_of', { n: t.num(files.length), total: t.num(Number(it.files_count)) })
                    : t.key('js.index.files_n', { n: files.length + (truncated || capped ? '+' : '') }) })];
                nodes.push(buildFileTree(files));
                if (short) nodes.push(el('div', { className: 'text-muted small mt-1', text: t.key('js.app.files_stored_cap', { n: t.num(files.length) }) }));
                if (capped) nodes.push(el('div', { className: 'text-muted small mt-1', text: t.key('js.wl.files_capped', { n: t.num(files.length) }) }));
                list.replaceChildren(...nodes);
            };
            fill(d.files, d.files_truncated, d.files_short, d.files_capped);
            if (d.files_truncated) wholeList(list, filesMode(), 'admin/index_item&files_all=1&hash=' + encodeURIComponent(hash), (...a) => { if (my === openSeq) fill(...a); });
            body.appendChild(list);
        }
    }

    async function promoteHashes(hashes, fromModal) {
        if (!hashes.length) return;
        if (!(await confirmAction(t.key('js.index.promote_whitelist'), t.key('js.index.promote_body', { n: hashes.length }), { okLabel: t.key('js.index.promote') }))) return;
        const r = await apiCall('admin/index_promote', 'POST', { hashes });
        if (!r.success || r.error) { showToast(r.error || t.key('js.index.promote_failed'), 'error'); return; }
        showToast([t.key('js.index.promoted_n', { n: r.promoted }), r.summary ? t.key('js.index.promoted_summary', { added: r.summary.added || 0, existed: r.summary.exists || 0 }) : '',
            r.summary && r.summary.banned ? t.key('js.index.promoted_banned', { n: r.summary.banned }) : ''], r.promoted ? 'success' : 'warning');
        if (fromModal && modal) modal.hide();
        hashes.forEach(h => state.selected.delete(h));
        load(); loadStatus();
    }
    const canBan = document.body.dataset.canBan === '1';
    async function banHashes(hashes, fromModal) {
        if (!hashes.length) return;
        const label = t.key(hashes.length === 1 ? 'js.wl.ban_n_one' : 'js.wl.ban_n_many', { n: hashes.length });
        const reason = await A.promptModal({ title: label, label: t.key('js.wl.reason_optional'), placeholder: t.key('js.wl.ban_reason_placeholder'), hint: t.key('js.index.ban_hint'),
            okLabel: label, danger: true, multiline: true, maxlength: 255 });
        if (reason === null) return;
        let n = 0;
        for (let i = 0; i < hashes.length; i += 500) {
            const pack = hashes.slice(i, i + 500);
            const r = await apiCall('admin/banned_add', 'POST', { input: pack.join('\n'), reason: reason.trim() });
            if (!r.success) { showToast(r.error || t.key('js.wl.ban_failed'), 'error'); break; }
            n += r.banned;
            pack.forEach(h => state.selected.delete(h));
            if (r.problem || r.warning) showToast(r.problem || r.warning, 'warning');
        }
        if (n) showToast(t.key('js.index.banned_n', { n: t.num(n) }));
        if (n && fromModal && modal) modal.hide();
        load(); loadStatus();
    }
    async function deleteSelected() {
        const hashes = [...state.selected];
        if (!hashes.length) return;
        if (!(await confirmAction(t.key('js.index.delete_from_index'), t.key('js.index.delete_n_body', { n: hashes.length }), { danger: true, okLabel: t.key('js.common.delete') }))) return;
        const r = await apiCall('admin/index_delete', 'POST', { hashes }); if (!r.success || r.error) { showToast(r.error || t.key('js.wl.delete_failed'), 'error'); return; } showToast(t.key('js.index.deleted_n', { n: r.removed })); state.selected.clear(); load(); loadStatus();
    }
    async function metaSelected() {
        const hashes = [...state.selected];
        if (!hashes.length) return;
        const r = await apiCall('admin/index_fetch_meta', 'POST', { hashes }); if (!r.success || r.error) { showToast(r.error || t.key('js.index.queue_failed'), 'error'); return; } showToast(t.key('js.index.queued_n_meta', { n: r.queued }));
    }
    const PAGE = Math.random().toString(36).slice(2);
    let metaRunning = false, metaStop = false;
    async function metaRun(body, say) {
        if (metaRunning) { showToast(t.key('js.index.bulk_running'), 'info'); return; }
        metaRunning = true; metaStop = false;
        const box = $('idx-meta-run'), text = $('idx-meta-run-text'), sum = { n: 0, restored: 0 };
        text.replaceChildren(t.key('js.index.bulk_progress', { pct: 0, n: 0 }));
        box.classList.remove('d-hidden');
        try {
            let after = '';
            do {
                const r = await apiCall('admin/index_fetch_meta', 'POST', Object.assign({ page: PAGE, after }, body));
                if (!r.success || r.error) { showToast(r.error || t.key('js.index.queue_failed'), 'error'); return; }
                sum.n += r.n; sum.restored += r.restored; sum.from = r.from; sum.to = r.to;
                after = r.next;
                text.replaceChildren(t.key('js.index.bulk_progress', { pct: r.pct, n: t.num(sum.n) }));
            } while (after && !metaStop);
            if (after) showToast(t.key('js.index.bulk_stopped', { n: t.num(sum.n) }), 'info');
            else showToast(sum.n ? say(sum) : t.key('js.index.bulk_nothing'), sum.n ? 'success' : 'info');
        }
        finally { metaRunning = false; box.classList.add('d-hidden'); load(); loadStatus(); }
    }
    async function metaScope(scope) {
        if (scope === 'all' && !(await confirmAction(t.key('js.wl.refetch_all_title'),
            t.key('js.index.refetch_all_body'),
            { okLabel: t.key('js.wl.queue_all') }))) return;
        metaRun({ scope }, (r) => t.key('js.index.queued_n_meta', { n: t.num(r.n) }));
    }
    let collectingNear = false;
    const collectNearRows = () => A.nearRows({ endpoint: 'admin/fetch_index', query: listQuery(state.page), page: state.page, pages: state.pages, near: nearRadius(), rows: state.rows, id: 'info_hash' });
    async function metaRows(rows, what) {
        const targets = rows.filter(r => r.meta_status === 'none' || r.meta_status === 'failed').map(r => r.info_hash);
        if (!targets.length) { showToast(t.key('js.wl.nothing_to_queue_in', { what }), 'info'); return; }
        let queued = 0;
        for (let i = 0; i < targets.length; i += 500) {
            const r = await apiCall('admin/index_fetch_meta', 'POST', { hashes: targets.slice(i, i + 500) });
            if (!r.success || r.error) { showToast(r.error || t.key('js.index.queue_failed'), 'error'); return; }
            queued += Number(r.queued) || 0;
        }
        showToast(t.key('js.wl.queued_of_missing', { n: queued, total: targets.length, what }));
        load(); loadStatus();
    }
    async function metaNearPages() {
        if (collectingNear) return;
        collectingNear = true;
        try { await metaRows(await collectNearRows(), t.key('js.wl.near_pages_what', { n: nearRadius() })); }
        catch (e) { showToast(t.key('js.wl.near_pages_failed_2', { error: e.message }), 'error'); }
        finally { collectingNear = false; }
    }
    async function metaDate(hours) {
        const range = await rangeOf(hours);
        if (!range) return;
        const body = Object.assign({ scope: 'date' }, range);
        metaRun(body, (r) => t.key('js.index.queued_n_range', { n: t.num(r.n), from: fmtDate(r.from), to: fmtDate(r.to) }));
    }
    function restoreMeta() {
        metaRun({ scope: 'restore' }, (r) => t.key('js.wl.restored_rows', { n: t.num(r.n) }));
    }
    async function cancelMetaQueue() {
        if (!(await confirmAction(t.key('js.wl.cancel_queue_title'), t.key('js.index.cancel_queue_body'), { danger: true, okLabel: t.key('js.wl.cancel_queue') }))) return;
        metaRun({ scope: 'cancel' }, (r) => r.restored ? t.key('js.index.cancelled_both', { n: t.num(r.n), back: t.num(r.restored) }) : t.key('js.index.cancelled_n', { n: t.num(r.n) }));
    }
    let scrapeRunning = false, scrapeStop = false;
    let scrapeRest = null;
    async function scrapeBulk(scope, dateBody, hashList) {
        const label = $('idx-scrape-label');
        const btn = $('btn-idx-scrape-bulk'), caret = $('btn-idx-scrape-caret');
        if (scrapeRunning) { scrapeStop = true; label.textContent = t.key('js.wl.stopping'); return; }
        if (collectingNear && !hashList) { showToast(t.key('js.wl.near_pages_running'), 'info'); return; }
        scrapeRunning = true; scrapeStop = false;
        const orig = label.textContent;
        const origTitle = btn.title;
        caret.disabled = true;
        btn.title = t.key('js.wl.click_to_stop_batch');
        let total = 0, guard = 0, stopped = false, broke = false, left = null;
        const what = scope + JSON.stringify(dateBody || {});
        const from = scrapeRest && scrapeRest.what === what ? scrapeRest : null;
        scrapeRest = null;
        label.textContent = t.key('js.wl.stop_scraping');
        const chunks = [];
        if (scope === 'page') {
            const src = hashList || state.rows.map(r => r.info_hash);
            for (let i = 0; i < src.length; i += 500) chunks.push(src.slice(i, i + 500));
            if (!chunks.length) chunks.push([]);
        } else chunks.push(null);
        try {
            outer:
            for (const chunk of chunks) {
                let after = from ? from.after : '';
                left = from ? from.left : null;
                do {
                    const body = chunk !== null ? { scope, hashes: chunk, after } : { scope, after };
                    if (dateBody) Object.assign(body, dateBody);
                    const r = await apiCall('admin/index_scrape_bulk', 'POST', body);
                    if (!r.success || r.error) { showToast(r.error || t.key('js.wl.scrape_failed'), 'error'); broke = true; break outer; }
                    total += r.scraped || 0;
                    after = r.after || '';
                    if (r.remaining !== null && r.remaining !== undefined) left = r.remaining;
                    else if (left !== null) left = Math.max(0, left - (r.processed || 0));
                    label.replaceChildren(t.key('js.wl.stop_scraped', { n: total }), left ? t.key('js.index.n_left', { n: left }) : '');
                    if (r.warning) { showToast(r.warning, 'warning'); broke = true; break outer; }
                    if (!r.truncated) { left = 0; break; }
                    if (chunk === null) scrapeRest = { what, after, left };
                    if (scrapeStop) { stopped = true; break outer; }
                } while (++guard < 500);
            }
            if (left === 0) scrapeRest = null;
            if (!broke) showToast(scrapeRest ? t.key('js.index.refreshed_part', { n: t.num(total), left: t.num(left || 0) })
                : t.key(stopped ? 'js.index.stopped_refreshed' : 'js.index.refreshed_sl', { n: t.num(total) }), stopped || scrapeRest ? 'info' : 'success');
            load();
        }
        finally { label.textContent = orig; btn.title = origTitle; caret.disabled = false; scrapeRunning = false; scrapeStop = false; }
    }
    async function scrapeNearPages() {
        if (scrapeRunning) { scrapeBulk('page'); return; }
        if (collectingNear) return;
        collectingNear = true;
        const label = $('idx-scrape-label');
        const orig = label.textContent;
        label.textContent = t.key('js.wl.collecting');
        let rows;
        try { rows = await collectNearRows(); }
        catch (e) { showToast(t.key('js.wl.near_pages_failed_2', { error: e.message }), 'error'); return; }
        finally { collectingNear = false; label.textContent = orig; }
        if (!rows.length) { showToast(t.key('js.wl.no_rows_near_pages'), 'info'); return; }
        scrapeBulk('page', null, rows.map(r => r.info_hash));
    }

    const BLK = { allowed: 0, page: 1, seq: 0 };
    async function loadBlocked() {
        const my = ++BLK.seq;
        const r = await apiCall('admin/index_blocked&allowed=' + BLK.allowed + '&page=' + BLK.page);
        if (my !== BLK.seq) return;
        if (!r || !r.success) {
            $('idx-blk-body').replaceChildren(el('div', { className: 'wl-small text-danger py-2', text: t.key('js.index.blk_load_failed', { error: (r && r.error) || '' }) }));
            return;
        }
        const hidden = !r.on ? 0 : (BLK.allowed ? r.other : r.total);
        const badge = $('idx-blk-n');
        badge.textContent = hidden ? t.num(hidden) : '';
        badge.classList.toggle('d-hidden', !hidden);
        const box = $('idx-blk-body');
        box.textContent = '';
        if (!r.rows.length) {
            box.appendChild(el('div', { className: 'wl-small text-muted py-2', text: t.key(BLK.allowed ? 'js.index.blk_none_allowed' : 'js.index.blk_none') }));
            return;
        }
        const act = async (op, hash) => {
            const j = await apiCall('admin/index_blocked_act', 'POST', { op, hashes: [hash] });
            showToast(j && j.success ? t.key('js.common.done') : ((j && j.error) || t.key('js.common.failed')), j && j.success ? 'success' : 'error');
            if (j && j.warning) showToast(j.warning, 'warning');
            loadBlocked();
        };
        const icon = (name, cls, label, fn) => iconBtn(name, label, cls, fn, 'admin/index_blocked_act');
        const tb = el('tbody', {});
        r.rows.forEach(row => {
            const acts = el('td', { className: 'th-actions' });
            if (BLK.allowed) {
                acts.appendChild(icon('bi-eye-slash', 'btn-outline-warning', t.key('js.index.blk_hide_again'), () => act('unallow', row.info_hash)));
            } else {
                acts.appendChild(icon('bi-check-lg', 'btn-outline-success', t.key('js.index.blk_allow'), () => act('allow', row.info_hash)));
                acts.appendChild(icon('bi-slash-circle', 'btn-outline-danger', t.key('js.index.blk_ban'), async () => {
                    if (await confirmAction(t.key('js.index.blk_ban'), t.key('js.index.blk_ban_confirm', { name: row.name }), { danger: true })) act('ban', row.info_hash);
                }));
            }
            tb.appendChild(el('tr', { 'data-id': row.info_hash }, [
                el('td', {}, [el('div', { className: 'idx-blk-name', text: row.name }), el('div', { className: 'wl-small text-muted font-mono', text: row.info_hash })]),
                el('td', {}, el('span', { className: 'wl-badge wl-b-warn' }, row.word)),
                el('td', { className: 'wl-small', text: fmtDate(row.created_at) }),
                acts,
            ]));
        });
        box.appendChild(el('div', { className: 'table-responsive' }, el('table', { className: 'table table-dark table-hover dash-table wl-table' }, [
            el('thead', {}, el('tr', {}, [el('th', { text: t.key('js.wl.lbl_name') }), el('th', { text: t.key('js.index.blk_col_word') }),
                el('th', { text: t.key('js.index.blk_col_when') }), el('th', { className: 'th-actions', text: t.key('js.index.blk_col_acts') })])),
            tb,
        ])));
        A.snapIcons(tb);
        const pager = el('div', { className: 'admin-pagination' });
        box.appendChild(pager);
        renderPagination(pager, { total: r.total, page: r.page, pages: r.pages, onPage: (p) => { BLK.page = p; loadBlocked(); } });
    }

    function initBlocked() {
        const toggle = $('idx-blk-toggle');
        if (!toggle) return;
        toggle.addEventListener('click', () => {
            const open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggle.replaceChildren(Dom.glyph(open ? 'bi-chevron-up' : 'bi-chevron-down'), ' ', t.key(open ? 'js.index.blk_hide' : 'js.index.blk_show'));
            $('idx-blk-body').classList.toggle('d-hidden', !open);
            if (open) A.snapIcons($('idx-blk-body'));
        });
        document.querySelectorAll('#idx-blk-tabs [data-allowed]').forEach(b => b.addEventListener('click', () => {
            BLK.allowed = Number(b.dataset.allowed);
            BLK.page = 1;
            document.querySelectorAll('#idx-blk-tabs [data-allowed]').forEach(x => x.classList.toggle('active', x === b));
            loadBlocked();
        }));
        loadBlocked();
    }

    function init() {
        initBlocked();
        const loadDebounced = debounce(() => load(), DEBOUNCE.sort);
        makeSortStack({ table: $('idx-table'), defaultSort: [{ col: 'last', dir: 'desc' }], onChange: (stack) => { state.sort = stack; state.page = 1; loadDebounced(); } }).bindHeaders();
        $('idx-search').addEventListener('input', debounce(() => { state.search = $('idx-search').value.trim(); state.page = 1; load(); }, window.AdminCommon.DEBOUNCE.search));
        bindSearchClear($('idx-search'), $('idx-search-clear'), () => { state.search = ''; state.page = 1; load(); });
        $('idx-search-files').addEventListener('change', () => {
            state.searchFiles = $('idx-search-files').checked;
            if (!state.search) return;
            state.page = 1;
            load();
        });
        $('idx-filter-meta').addEventListener('change', () => { state.meta = $('idx-filter-meta').value; state.page = 1; load(); });
        $('idx-filter-life').addEventListener('change', () => { state.life = $('idx-filter-life').value; state.page = 1; load(); });
        $('idx-filter-desc').addEventListener('change', () => { state.desc = $('idx-filter-desc').value; state.page = 1; load(); });
        const fHost = $('idx-filters');
        if (fHost && window.SearchFilters) {
            let catalog = [];
            try { catalog = JSON.parse(fHost.dataset.catalog || '[]'); } catch (e) { catalog = []; }
            filters = window.SearchFilters.mount(fHost, { catalog, facts: fHost.dataset.facts === '1', desc: fHost.dataset.desc === '1', ui: 'panel',
                                                          onChange: () => { state.page = 1; load(); } });
        }
        const idxPp = $('idx-perpage');
        if (idxPp) {
            try { const v = localStorage.getItem('thx_idx_perpage'); if (v && [...idxPp.options].some(o => o.value === v)) idxPp.value = v; } catch (e) {}
            idxPp.addEventListener('change', () => { try { localStorage.setItem('thx_idx_perpage', idxPp.value); } catch (e) {} state.page = 1; load(); });
        }
        $('idx-check-all').addEventListener('change', (e) => { state.rows.forEach(r => { if (e.target.checked) state.selected.add(r.info_hash); else state.selected.delete(r.info_hash); }); renderRows({ enabled: true }); syncBulkbar(); });
        $('btn-idx-promote').addEventListener('click', () => promoteHashes([...state.selected]));
        $('btn-idx-delete').addEventListener('click', deleteSelected);
        if ($('btn-idx-ban')) $('btn-idx-ban').addEventListener('click', () => banHashes([...state.selected]));
        $('btn-idx-meta-sel').addEventListener('click', metaSelected);
        $('btn-idx-clearsel').addEventListener('click', () => { state.selected.clear(); renderRows({ enabled: true }); syncBulkbar(); });
        document.querySelectorAll('#idx-meta-bulk-group [data-meta-scope]').forEach(b => b.addEventListener('click', () => metaScope(b.dataset.metaScope)));
        document.querySelectorAll('#idx-meta-bulk-group [data-meta-page]').forEach(b => b.addEventListener('click', () => metaRows(state.rows, t.key('js.wl.what_this_page'))));
        document.querySelectorAll('#idx-meta-bulk-group [data-meta-near]').forEach(b => b.addEventListener('click', () => metaNearPages()));
        document.querySelectorAll('#idx-meta-bulk-group [data-meta-date]').forEach(b => b.addEventListener('click', () => metaDate(b.dataset.metaDate === 'custom' ? 'custom' : Number(b.dataset.metaDate))));
        document.querySelectorAll('#idx-meta-bulk-group [data-meta-cancel]').forEach(b => b.addEventListener('click', () => cancelMetaQueue()));
        document.querySelectorAll('#idx-meta-bulk-group [data-meta-restore]').forEach(b => b.addEventListener('click', () => restoreMeta()));
        $('idx-meta-run-stop').addEventListener('click', () => { metaStop = true; });
        $('btn-idx-scrape-bulk').addEventListener('click', () => scrapeBulk('page'));
        document.querySelectorAll('#idx-scrape-bulk-group [data-scrape-scope]').forEach(b => b.addEventListener('click', () => scrapeBulk(b.dataset.scrapeScope)));
        document.querySelectorAll('#idx-scrape-bulk-group [data-scrape-near]').forEach(b => b.addEventListener('click', () => scrapeNearPages()));
        document.querySelectorAll('#idx-scrape-bulk-group [data-scrape-date]').forEach(b => b.addEventListener('click', async () => {
            const range = await rangeOf(b.dataset.scrapeDate);
            if (range) scrapeBulk('date', range);
        }));
        $('btn-idx-poll').addEventListener('click', async () => {
            const r = await busyWith($('btn-idx-poll'), t.key('js.index.polling'), () => apiCall('admin/index_poll_now', 'POST', {}));
            if (r.success) showToast([t.key('js.index.poll_result', { seen: t.num(r.entries), kept: t.num(r.kept), ms: r.ms }), r.partial ? t.key('js.index.ended_early_suffix') : (r.truncated ? t.key('js.index.truncated_suffix') : '')]);
            else showToast(r.error || t.key('js.index.poll_failed'), 'warning');
            load(); loadStatus();
        });
        load(); loadStatus();
        const linked = hashFromUrl();
        if (linked) openModal(linked);
        window.AdminCommon.poll(loadStatus, 30000);
        window.AdminCommon.poll(() => {
            const busyFilter = state.meta === 'pending' || state.meta === 'fetching';
            const busyRows = state.rows.some(r => r.meta_status === 'pending' || r.meta_status === 'fetching');
            return busyFilter || busyRows ? load(true) : null;
        }, () => pace);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
