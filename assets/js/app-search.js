(function () {
    'use strict';
    const $id = (x) => document.getElementById(x);
    const debounce = Dom.debounce;
    const iconButton = Dom.iconButton;
    const App = window.App;
    const { sortMarkPub, openHash, leaveInfo, closeInfo, dropAllShareBoxes, openInfo, showAlert, againButton, markInto, share, escLayer, pagedFiles, wlParseToken } = App;

    const queryTokens = (q) => [...new Set(String(q).toLowerCase().split(/[^\p{L}\p{N}]+/u).filter(t => t.length >= 2))];

    function contentStatusIcon(status) {
        const PATHS = {
            pending: 'M8 3.5a.5.5 0 0 0-1 0V9a.5.5 0 0 0 .252.434l3.5 2a.5.5 0 0 0 .496-.868L8 8.71V3.5z',
            approved: 'M10.97 4.97a.75.75 0 0 1 1.07 1.05l-3.99 4.99a.75.75 0 0 1-1.08.02L4.324 8.384a.75.75 0 1 1 1.06-1.06l2.094 2.093 3.473-4.425a.235.235 0 0 1 .02-.022z',
            rejected: 'M4.646 4.646a.5.5 0 0 1 .708 0L8 7.293l2.646-2.647a.5.5 0 0 1 .708.708L8.707 8l2.647 2.646a.5.5 0 0 1-.708.708L8 8.707l-2.646 2.647a.5.5 0 0 1-.708-.708L7.293 8 4.646 5.354a.5.5 0 0 1 0-.708z',
        };
        const TITLES = {
            pending:  t.key('js.app.cs_pending'),
            approved: t.key('js.app.cs_approved'),
            rejected: t.key('js.app.cs_rejected'),
        };
        const NS = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(NS, 'svg');
        svg.setAttribute('viewBox', '0 0 16 16');
        svg.setAttribute('width', '13');
        svg.setAttribute('height', '13');
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label', TITLES[status]);
        const ring = document.createElementNS(NS, 'circle');
        ring.setAttribute('cx', '8'); ring.setAttribute('cy', '8'); ring.setAttribute('r', '7');
        ring.setAttribute('fill', 'none'); ring.setAttribute('stroke', 'currentColor'); ring.setAttribute('stroke-width', '1.2');
        const path = document.createElementNS(NS, 'path');
        path.setAttribute('d', PATHS[status]);
        path.setAttribute('fill', 'currentColor');
        svg.appendChild(ring); svg.appendChild(path);
        const wrap = document.createElement('span');
        wrap.className = 'search-cs-icon search-cs-' + status;
        wrap.title = TITLES[status];
        wrap.appendChild(svg);
        return wrap;
    }

    const OWNED = ['search', 'search_files', 'in_desc', 'desc', 'content', 'sort', 'page', 'per_page', 'hash', 'saved'].concat(window.SearchFilters ? window.SearchFilters.PARAMS : []);
    const FACT_SORT = /^(year|imdb|filmweb|rating|votes|steam|desc):(asc|desc)$/;

    function initSearch() {
        const form = $id('search-form');
        if (!form) return;
        const canMagnet = form.dataset.canMagnet === '1';
        const canFiles = form.dataset.canFiles === '1';
        const filesMode = ['scroll', 'button', 'all'].includes(form.dataset.filesMode) ? form.dataset.filesMode : 'scroll';
        if (window.TorrentInfo) {
            window.TorrentInfo.setOnMove(() => writeUrl(curPage, 'replace'));
            window.TorrentInfo.setPages({ has: (dir) => curPage + dir >= 1 && curPage + dir <= lastPage, go: (dir) => run(curPage + dir, 'replace') });
        }
        const canFav = form.dataset.fav === '1';
        const announces = [form.dataset.announce, form.dataset.announceHttps]
            .concat((form.dataset.announceExtra || '').split(/\s+/))
            .filter(Boolean);
        const input = $id('search-input'), clearBtn = $id('search-clear');
        const bestBox = $id('search-best'), filesBox = $id('search-files');
        const descBox = $id('search-desc'), inDescBox = $id('search-in-desc');
        const hint = $id('search-hint');
        const HASH_PREFIX_RE = /^[a-f0-9]{6,40}$/i;
        const isHashPrefix = (q) => HASH_PREFIX_RE.test(q) && (q.length >= 12 || /\d/.test(q));
        const tooShort = (q) => q !== '' && [...q].length < 3 && !isHashPrefix(q);
        const showHint = (...lines) => {
            if (!hint) return;
            lines = lines.filter(Boolean);
            hint.replaceChildren(...lines.flatMap((line, i) => i ? [' ', line] : [line]));
            hint.hidden = !lines.length;
        };
        const waitLine = (json) => t.plural(Math.max(1, Math.ceil((Number(json.retry_after) || 60) / 60)), 'js.app.search_wait');
        const magnetFor = (hash, name) => {
            let m = 'magnet:?xt=urn:btih:' + hash;
            if (name) m += '&dn=' + encodeURIComponent(name);
            announces.forEach(u => { m += '&tr=' + encodeURIComponent(u); });
            return m;
        };
        const headers = [...document.querySelectorAll('#search-table th.search-sortable')];
        const sortStack = [];
        const sortBy = $id('search-sortby');
        function serializeSort() {
            if (sortBy && FACT_SORT.test(sortBy.value)) return sortBy.value;
            const parts = [];
            if (!bestBox || bestBox.checked) parts.push('relevance:desc');
            sortStack.forEach(x => parts.push(x.col + ':' + x.dir));
            if (!parts.length) parts.push('seeders:desc');
            return parts.join(',');
        }
        function updateSortIcons() {
            headers.forEach(th => {
                const icon = th.querySelector('.search-sort-icon');
                const idx = sortStack.findIndex(x => x.col === th.dataset.sort);
                const old = th.querySelector('.search-sort-priority');
                if (old) old.remove();
                if (idx === -1) { icon.className = 'bi bi-arrow-down-up search-sort-icon'; sortMarkPub(th, null, false); return; }
                icon.className = sortStack[idx].dir === 'asc' ? 'bi bi-arrow-up search-sort-icon active' : 'bi bi-arrow-down search-sort-icon active';
                sortMarkPub(th, sortStack[idx].dir, idx === 0 && !(bestBox && bestBox.checked));
                if (sortStack.length > 1) {
                    const sup = document.createElement('sup');
                    sup.className = 'search-sort-priority';
                    sup.setAttribute('aria-hidden', 'true');
                    sup.textContent = String(idx + 1);
                    icon.after(sup);
                }
            });
        }
        if (sortBy) sortBy.addEventListener('change', () => {
            sortStack.length = 0;
            updateSortIcons();
            run(1, 'push');
        });
        headers.forEach(th => th.addEventListener('click', () => {
            if (sortBy) sortBy.value = '';
            const col = th.dataset.sort;
            const idx = sortStack.findIndex(x => x.col === col);
            if (idx === -1) sortStack.push({ col, dir: 'desc' });
            else if (sortStack[idx].dir === 'desc') sortStack[idx].dir = 'asc';
            else sortStack.splice(idx, 1);
            updateSortIcons();
            runSortDebounced();
        }));
        if (bestBox) bestBox.addEventListener('change', () => searchOptionChanged('push'));
        const perPageSel = $id('search-perpage');
        try { const saved = localStorage.getItem('thx_search_perpage'); if (saved && perPageSel && [...perPageSel.options].some(o => o.value === saved)) perPageSel.value = saved; } catch (e) {}
        if (perPageSel) perPageSel.addEventListener('change', () => { try { localStorage.setItem('thx_search_perpage', perPageSel.value); } catch (e) {} run(1); });
        let curPage = 1, lastPage = 1, seq = 0;
        const contentSel = $id('search-content');
        const contentDefault = contentSel ? contentSel.value : '';
        const filtersHost = $id('search-filters');
        let filters = null;
        let lastFilterQ = null;
        if (filtersHost && window.SearchFilters) {
            let catalog = [];
            try { catalog = JSON.parse(filtersHost.dataset.catalog || '[]'); } catch (e) { catalog = []; }
            let favs = [];
            try { favs = JSON.parse(filtersHost.dataset.favs || '[]'); } catch (e) { favs = []; }
            filters = window.SearchFilters.mount(filtersHost, { catalog, favs, rep: filtersHost.dataset.rep === '1', facts: filtersHost.dataset.facts === '1', desc: filtersHost.dataset.desc === '1', wl: filtersHost.dataset.wl === '1',
                moveRight: [$id('search-total'), $id('search-save'), $id('search-share')], onChange: () => run(1, 'push') });
            window.SearchFiltersPick = (id) => { if (openHash()) leaveInfo(() => { closeInfo(); filters.addTag(id); }); else filters.addTag(id); };
        }
        const SORT_COLS = headers.map(th => th.dataset.sort);
        const DEFAULT_SORT = 'relevance:desc';
        let urlHeld = 0;
        let savedView = 0;

        function viewState(page) {
            const st = {};
            if (savedView) {
                st.saved = String(savedView);
                if (openHash()) st.hash = openHash();
                return st;
            }
            const q = input.value.trim();
            if (q) st.search = q;
            if (filesBox && filesBox.checked) st.search_files = '1';
            if (inDescBox && inDescBox.checked) st.in_desc = '1';
            if (descBox && descBox.checked) st.desc = '1';
            if (contentSel && contentSel.value !== contentDefault) st.content = contentSel.value;
            const sort = (sortBy && FACT_SORT.test(sortBy.value)) ? sortBy.value : ((!sortStack.length && bestBox && !bestBox.checked) ? 'none' : serializeSort());
            if (sort !== DEFAULT_SORT) st.sort = sort;
            if (page > 1) {
                st.page = String(page);
                if (perPageSel) st.per_page = perPageSel.value;
            }
            if (openHash()) st.hash = openHash();
            if (filters) Object.assign(st, filters.params());
            return st;
        }

        function writeUrl(page, mode) {
            if (urlHeld > 0) return;
            let u;
            try { u = new URL(location.href); } catch (e) { return; }
            OWNED.forEach(k => u.searchParams.delete(k));
            const st = viewState(page);
            Object.keys(st).forEach(k => u.searchParams.set(k, st[k]));
            const qs = u.searchParams.toString();
            const next = u.pathname + (qs ? '?' + qs : '') + u.hash;
            window.SiteWindows.settled(() => {
                if (next === location.pathname + location.search + location.hash) return;
                dropAllShareBoxes();
                try {
                    if (mode === 'push' && !window.SiteWindows.any()) history.pushState(null, '', next);
                    else history.replaceState(history.state, '', next);
                } catch (e) { }
            });
        }
        const viewSign = (page) => { const st = viewState(page); delete st.hash; return JSON.stringify(st); };
        let shownSign = '', pagerPressed = '';

        function parseSort(raw) {
            if (!raw) return null;
            if (raw === 'none') return { best: false, stack: [] };
            if (FACT_SORT.test(String(raw))) return { best: false, stack: [], fact: String(raw) };
            const parts = String(raw).split(',').filter(Boolean);
            if (!parts.length || parts.length > SORT_COLS.length + 1) return null;
            const out = { best: false, stack: [] };
            for (let i = 0; i < parts.length; i++) {
                const bits = parts[i].split(':');
                if (bits.length !== 2 || (bits[1] !== 'asc' && bits[1] !== 'desc')) return null;
                if (bits[0] === 'relevance') {
                    if (i !== 0 || bits[1] !== 'desc') return null;
                    out.best = true;
                    continue;
                }
                if (!SORT_COLS.includes(bits[0])) return null;
                if (out.stack.some(x => x.col === bits[0])) return null;
                out.stack.push({ col: bits[0], dir: bits[1] });
            }
            return out;
        }

        function readUrl() {
            let p;
            try { p = new URL(location.href).searchParams; } catch (e) { p = new URLSearchParams(); }
            const per = p.get('per_page');
            const pg = parseInt(p.get('page') || '1', 10);
            const h = String(p.get('hash') || '').toLowerCase();
            const c = p.get('content');
            return {
                search: String(p.get('search') || '').slice(0, 200),
                files: p.get('search_files') === '1',
                inDesc: p.get('in_desc') === '1',
                desc: p.get('desc') === '1',
                content: (contentSel && c && [...contentSel.options].some(o => o.value === c)) ? c : contentDefault,
                sort: parseSort(p.get('sort')),
                perPage: (perPageSel && per && [...perPageSel.options].some(o => o.value === per)) ? per : null,
                page: (isFinite(pg) && pg >= 1) ? Math.min(pg, 1000000) : 1,
                hash: /^[0-9a-f]{40}$/.test(h) ? h : null,
                saved: /^\d{1,9}$/.test(p.get('saved') || '') ? Number(p.get('saved')) : 0,
                params: p,
            };
        }

        function applyUrlState(st) {
            urlHeld++;
            savedView = st.saved;
            try {
                input.value = input.disabled ? '' : st.search;
                if (filesBox) filesBox.checked = st.files;
                if (inDescBox) inDescBox.checked = st.inDesc;
                if (descBox) descBox.checked = st.desc;
                if (contentSel) contentSel.value = st.content;
                if (filters) filters.fromParams(st.params || new URLSearchParams());
                if (perPageSel && st.perPage) perPageSel.value = st.perPage;
                sortStack.length = 0;
                if (sortBy) sortBy.value = st.sort && st.sort.fact && [...sortBy.options].some(o => o.value === st.sort.fact) ? st.sort.fact : '';
                if (st.sort) {
                    if (bestBox) bestBox.checked = st.sort.best || !!st.sort.fact;
                    st.sort.stack.forEach(x => sortStack.push({ col: x.col, dir: x.dir }));
                } else if (bestBox) {
                    bestBox.checked = true;
                }
                updateSortIcons();
            } finally { urlHeld--; }
        }

        window.addEventListener('popstate', () => {
            const st = readUrl();
            dropAllShareBoxes();
            urlHeld++;
            try {
                applyUrlState(st);
                if (st.hash) openInfo(st.hash, null);
            } finally { urlHeld--; }
            if (viewSign(st.page) !== shownSign) run(st.page, 'none');
        });
        let lastTokens = [], lastFilesSearch = false, lastQuery = '';
        function setLoading(on) {
            const table = $id('search-table');
            table.classList.toggle('search-loading', on);
            const tot = $id('search-total');
            if (on) tot.textContent = t.key('js.app.searching');
        }
        let pasted = { hash: '', text: '' };
        const shownRows = new Map();
        const rowSlot = () => { const s = document.createElement('span'); s.className = 'search-slot'; return s; };
        function drawRowParts(r, parts) {
            const marks = (r.content_status === 'approved' && !r.desc) || r.content_status === 'rejected' || r.content_status === 'pending' ? [contentStatusIcon(r.content_status)] : [];
            if (r.desc) {
                const has = document.createElement('span');
                has.className = 'search-desc-marks';
                [[1, 'bi-file-earmark-text', 'js.app.desc_has_text'], [2, 'bi-image', 'js.app.desc_has_pics'], [4, 'bi-play-circle', 'js.app.desc_has_video']].forEach(([bit, glyph, key]) => {
                    if (!(r.desc & bit)) return;
                    const i = document.createElement('i');
                    i.className = 'bi ' + glyph;
                    i.setAttribute('role', 'img');
                    i.title = t.key(key);
                    i.setAttribute('aria-label', t.key(key));
                    has.appendChild(i);
                });
                marks.push(has);
            }
            parts.marks.replaceChildren(...marks);
            const chip = parts.chips && r.rep && window.RepChip ? window.RepChip(r.rep) : null;
            parts.chip.replaceChildren(...(chip ? [chip] : []));
            parts.sl.setAttribute('data-label', t.key('js.app.sl_label'));
            parts.sl.replaceChildren(t.child(t.num(r.seeders)), ' / ', t.child(t.num(r.leechers)));
            const td = parts.rep;
            if (!td) return;
            td.className = 'search-num search-rep';
            if (r.rep && r.rep.mode === 'stars') {
                td.className += ' search-rep-stars';
                td.replaceChildren(t.child(t.dec(r.rep.stars, 1)), ' ', Dom.glyph('bi-star-fill'));
                td.title = t.key(r.rep.total === 1 ? 'js.app.rep_stars_title_one' : 'js.app.rep_stars_title_many', {stars: t.dec(r.rep.stars, 1), n: r.rep.total});
            } else if (r.rep) {
                td.className += r.rep.pct >= 50 ? ' search-rep-up' : ' search-rep-down';
                td.textContent = r.rep.pct + '%';
                td.title = r.rep.total === 1 ? t.key('js.app.ratings_one') : t.key('js.app.ratings_many', {n: r.rep.total});
            } else {
                td.textContent = '—';
                td.title = t.key('js.app.rep_too_few');
            }
        }
        document.addEventListener('torrent:changed', (e) => {
            const d = e.detail, shown = shownRows.get(d.hash);
            if (!shown) return;
            const { r, parts } = shown, now = d.rating;
            if (d.seeders != null) { r.seeders = d.seeders; r.leechers = d.leechers; }
            if (now) r.rep = !now.enough ? null : now.mode === 'stars' ? { mode: 'stars', stars: now.stars, total: now.total } : { mode: 'thumbs', pct: now.percent, total: now.total };
            if (d.row) Object.assign(r, d.row);
            drawRowParts(r, parts);
        });
        async function run(page, urlMode, typed) {
            curPage = page;
            if (urlMode !== 'none') savedView = 0;
            runDebounced.cancel();
            runSortDebounced.cancel();
            const turned = pagerPressed;
            pagerPressed = '';
            if (urlMode !== 'none') writeUrl(page, urlMode || 'replace');
            const sign = viewSign(page);
            shownSign = '';
            const my = ++seq;
            const alert = $id('search-alert'), table = $id('search-table'), body = $id('search-body'), note = $id('search-note');
            const shareBtn = $id('search-share');
            alert.className = 'alert';
            const q = input.value.trim();
            if (tooShort(q) && !savedView) {
                setLoading(false);
                table.hidden = true;
                note.hidden = true;
                if (shareBtn) shareBtn.hidden = true;
                $id('search-total').textContent = '';
                renderPager(1, 1, 0);
                if (window.SavedSearches) window.SavedSearches.said(null);
                showHint(t.key('js.app.search_too_short'));
                return;
            }
            showHint('');
            setLoading(true);
            const qs = new URLSearchParams({ page: String(page), sort: serializeSort() });
            if (perPageSel) qs.set('per_page', perPageSel.value);
            if (q) qs.set('search', q);
            const filesOn = !!(filesBox && filesBox.checked);
            if (filesOn && q) qs.set('search_files', '1');
            if (inDescBox && inDescBox.checked && q) qs.set('in_desc', '1');
            if (descBox && descBox.checked) qs.set('desc', '1');
            if (contentSel && contentSel.value) qs.set('content', contentSel.value);
            if (filters) {
                const fp = filters.params();
                Object.keys(fp).forEach(k => qs.set(k, fp[k]));
                if (lastFilterQ === q) qs.set('refine', '1');
                lastFilterQ = q;
            }
            const json = await getJson('index_search&' + (savedView ? 'saved=' + savedView : qs.toString()), Number(form.dataset.wait) || undefined);
            if (my !== seq) return;
            setLoading(false);
            if (window.SavedSearches) window.SavedSearches.said(json && json.keep);
            if (!json || !json.success) {
                table.hidden = true;
                note.hidden = true;
                if (shareBtn) shareBtn.hidden = true;
                $id('search-total').textContent = '';
                renderPager(1, 1, 0);
                if (json && json.code === 'search_too_short') { showHint(json.error || t.key('js.app.search_too_short')); return; }
                const code = json && json.error;
                if (code === 'rate_limit' || code === 'login_required') showAlert(alert, code === 'rate_limit' ? waitLine(json) : t.key('js.app.search_login_required'), false);
                else showAlert(alert, [t.child(code || t.key('js.app.search_failed')), ' ', againButton(() => run(page, 'none', typed))], false);
                return;
            }
            shownSign = sign;
            lastTokens = q ? queryTokens(q) : [];
            lastFilesSearch = filesOn && !!q;
            lastQuery = lastFilesSearch ? q : '';
            body.textContent = '';
            shownRows.clear();
            json.rows.forEach(r => {
                const tr = document.createElement('tr');
                tr.setAttribute('role', 'row');
                const cell = (cls) => { const td = document.createElement('td'); td.className = cls; td.setAttribute('role', 'cell'); return td; };
                const nameTd = cell('search-name');
                const nameSpan = document.createElement('span');
                nameSpan.title = r.name || '';
                if (!r.name) nameSpan.textContent = t.key('js.app.no_name');
                else if (lastTokens.length) markInto(nameSpan, r.name, lastTokens);
                else nameSpan.textContent = r.name;
                nameTd.appendChild(nameSpan);
                if (r.src === 'whitelist') {
                    const wb = document.createElement('span');
                    wb.className = 'search-wl-badge';
                    wb.title = t.key('js.app.wl_badge_title');
                    wb.textContent = 'WL';
                    nameTd.appendChild(wb);
                }
                const parts = { marks: rowSlot(), chip: rowSlot(), sl: cell('search-num'), rep: json.rep_in_results ? cell('search-num search-rep') : null, chips: !!json.rep_chip };
                nameTd.appendChild(parts.marks);
                if (r.files_count) {
                    const fc = document.createElement(canFiles && r.info_hash ? 'button' : 'span');
                    fc.className = 'search-files-chip' + (lastFilesSearch ? ' chip-hit' : '');
                    fc.textContent = r.files_count === 1 ? t.key('js.app.files_one') : t.key('js.app.files_many', {n: r.files_count});
                    if (canFiles && r.info_hash) {
                        fc.type = 'button';
                        fc.title = lastFilesSearch ? t.key('js.app.show_files_matched') : t.key('js.app.show_files');
                        fc.addEventListener('click', () => openFiles(r.info_hash, r.name));
                    }
                    nameTd.appendChild(fc);
                }
                nameTd.appendChild(parts.chip);
                if (r.facts && window.FactChips) {
                    const chips = window.FactChips.render(r.facts, filters ? (id) => filters.addTag(id) : null);
                    if (chips) nameTd.appendChild(chips);
                }
                if (r.thumb && window.ThumbSlider) {
                    const thumbBox = document.createElement('div');
                    thumbBox.className = 'search-thumb';
                    if (window.ThumbSlider.mount(thumbBox, r.thumb)) {
                        const nameBody = document.createElement('div');
                        nameBody.className = 'search-name-body';
                        nameBody.append(...nameTd.childNodes);
                        const nameWrap = document.createElement('div');
                        nameWrap.className = 'search-name-wrap';
                        nameWrap.append(thumbBox, nameBody);
                        nameTd.appendChild(nameWrap);
                    }
                }
                tr.appendChild(nameTd);
                const sizeTd = cell('search-num');
                sizeTd.textContent = t.bytes(r.size);
                tr.appendChild(sizeTd);
                tr.appendChild(parts.sl);
                if (parts.rep) tr.appendChild(parts.rep);
                drawRowParts(r, parts);
                if (r.info_hash) shownRows.set(r.info_hash, { r, parts });
                const seenTd = cell('search-num search-seen');
                seenTd.textContent = r.last_seen_time || '—';
                tr.appendChild(seenTd);
                if (canMagnet) {
                    const magTd = cell('search-actions search-c-actions-cell');
                    const actWrap = document.createElement('div');
                    actWrap.className = 'search-c-actions-inner';
                    if (r.info_hash) {
                        const a = iconButton('a', 'btn btn-small search-act-btn search-act-magnet', 'bi-magnet', t.key('js.app.magnet'), t.key('js.app.magnet_title'));
                        a.href = magnetFor(r.info_hash, r.name);
                        actWrap.appendChild(a);
                        const copy = iconButton('button', 'btn btn-secondary btn-small search-act-btn search-act-copy', 'bi-copy', t.key('js.app.copy'), t.key('js.app.copy_magnet_title'));
                        copy.addEventListener('click', () => share(copy, magnetFor(r.info_hash, r.name), t.key('js.app.copy_magnet_title')));
                        actWrap.appendChild(copy);
                        const info = iconButton('button', 'btn btn-secondary btn-small search-act-btn search-act-info', 'bi-info-circle', t.key('js.app.info'), t.key('js.app.info_title'));
                        info.dataset.infoHash = r.info_hash;
                        info.dataset.infoName = r.name || '';
                        info.addEventListener('click', () => openInfo(r.info_hash, r.name, { from: info }));
                        actWrap.appendChild(info);
                        nameSpan.addEventListener('click', () => { if (window.matchMedia('(max-width: 768px)').matches) info.click(); });
                        if (canFav && window.Favourites) actWrap.appendChild(window.Favourites.makeStar(r.info_hash, !!r.fav));
                    }
                    magTd.appendChild(actWrap);
                    tr.appendChild(magTd);
                }
                body.appendChild(tr);
            });
            if (json.rows.length === 0 && json.total > 0 && json.page > json.pages) { run(json.pages, 'replace'); return; }
            table.hidden = json.rows.length === 0;
            if (shareBtn) shareBtn.hidden = json.rows.length === 0 || !!json.saved;
            const capped = !!json.total_capped;
            $id('search-total').textContent = json.total === 0 ? ''
                : (capped ? t.key('js.app.results_capped', {n: t.num(json.total)})
                    : (json.total === 1 ? t.key('js.app.results_one') : t.key('js.app.results_many', {n: t.num(json.total)})));
            note.hidden = json.total !== 0;
            const missing = json.named && !json.named.known;
            note.textContent = json.total !== 0 ? '' : missing ? t.key('js.app.search_not_here') : json.saved ? t.key('js.saved.view_none') : t.key('js.app.nothing_found');
            if (json.total === 0 && missing && form.dataset.register) {
                const a = document.createElement('a');
                a.href = form.dataset.register + '#' + encodeURIComponent(pasted.hash === json.named.hash ? pasted.text : json.named.hash);
                a.textContent = t.key('js.app.search_register');
                note.append(' ', a);
            }
            lastPage = json.pages;
            renderPager(json.page, json.pages, json.total, !!json.total_capped);
            if (turned) {
                if (table.getBoundingClientRect().top < 0) table.scrollIntoView({ block: 'start' });
                const at = $id('search-pagination').querySelector('[data-pg="' + turned + '"]:not(:disabled)') || $id('search-pagination').querySelector('.pg-input');
                if (at) at.focus({ preventScroll: true });
            }
            const inFiles = { capped: 'js.app.files_capped', failed: 'js.app.files_failed', busy: 'js.app.files_busy', skipped: 'js.app.files_skipped' }[json.files];
            if (json.saved) {
                const all = document.createElement('a');
                all.href = location.pathname + '?action=search&' + json.saved.query;
                all.textContent = t.key('js.saved.view_all');
                showHint(t.key('js.saved.view', { search: json.saved.label }), all);
            } else showHint(json.building ? t.key('js.app.index_building') : '', inFiles ? t.key(inFiles, { n: t.num(5000) }) : '', json.sort_limited ? t.key('js.app.sort_limited') : '');
            if (window.TorrentInfo) window.TorrentInfo.listDrawn();
            if (typed && json.named && json.named.known && json.named.open) openInfo(json.named.hash, null);
            return true;
        }
        function renderPager(page, pages, total, capped) {
            const box = $id('search-pagination');
            box.textContent = '';
            if (pages <= 1) return;
            const go = (p, by) => { p = Math.min(pages, Math.max(1, Math.round(p))); if (p !== page) { pagerPressed = by; run(p, 'push'); } };
            const mk = (by, parts, target, disabled, cls) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.dataset.pg = by;
                b.append(...parts);
                b.disabled = !!disabled;
                if (cls) b.className = cls;
                b.addEventListener('click', () => go(target, by));
                return b;
            };
            box.appendChild(mk('first', [Dom.glyph('bi-chevron-double-left'), ' ', t.key('js.common.pg_first')], 1, page <= 1, 'pg-edge'));
            box.appendChild(mk('prev', [Dom.glyph('bi-chevron-left'), ' ', t.key('js.common.pg_prev')], page - 1, page <= 1));
            const jump = document.createElement('span');
            jump.className = 'pg-jump';
            jump.append(t.key('js.common.pg_page'), ' ');
            const inp = document.createElement('input');
            inp.type = 'number'; inp.min = '1'; inp.max = String(pages); inp.value = String(page);
            inp.className = 'pg-input'; inp.title = t.key('js.common.pg_goto_title'); inp.dataset.pg = 'page';
            const jumpTo = () => { const n = Number(String(inp.value).trim()); if (isFinite(n) && n >= 1) go(n, 'page'); else inp.value = String(page); };
            inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); inp.blur(); } });
            inp.addEventListener('change', jumpTo);
            inp.addEventListener('focus', () => inp.select());
            jump.appendChild(inp);
            jump.append(' ', t.key('js.app.pg_of', {pages: pages + (capped ? '+' : '')}));
            box.appendChild(jump);
            if (total) {
                const tot = document.createElement('span');
                tot.className = 'pg-total';
                tot.append('· ', capped ? t.key('js.app.pg_rows_capped', {n: t.num(total)}) : t.plural(total, 'js.app.rows'));
                box.appendChild(tot);
            }
            box.appendChild(mk('next', [t.key('js.common.pg_next'), ' ', Dom.glyph('bi-chevron-right')], page + 1, page >= pages));
            box.appendChild(mk('last', [t.key('js.common.pg_last'), ' ', Dom.glyph('bi-chevron-double-right')], pages, page >= pages, 'pg-edge'));
        }
        const overlay = $id('files-overlay');
        let filesSeq = 0;
        const filesLayer = overlay ? escLayer(overlay, () => closeFiles()) : null;
        function closeFiles() {
            if (!overlay || overlay.hidden) return;
            overlay.hidden = true;
            filesSeq++;
            if (filesLayer) filesLayer.off();
        }

        const shareViewBtn = $id('search-share');
        if (shareViewBtn) shareViewBtn.addEventListener('click', () => share(shareViewBtn, location.href, t.key('js.app.share_link')));

        async function openFiles(hash, name) {
            if (!overlay) return;
            const body = $id('files-body'), title = $id('files-title');
            const mine = ++filesSeq;
            const ours = () => mine === filesSeq && !overlay.hidden;
            title.textContent = name || t.key('js.app.files');
            body.textContent = t.key('js.common.loading');
            overlay.hidden = false;
            if (filesLayer) filesLayer.on();
            const term = lastFilesSearch ? lastQuery : '';
            await pagedFiles(body, { hash, mode: filesMode, root: body, term, tokens: term ? lastTokens : [], ours, head: (n, total, more, json) => {
                const said = !n ? [] : [' — ', total && n < total ? t.key('js.app.files_n_of', { n: t.num(n), total: t.num(total) }) : more ? t.key('js.app.files_n_more', { n: t.num(n) }) : t.plural(n, 'js.app.files')];
                title.replaceChildren(json.name || name || t.key('js.app.files'), ...said);
            } });
        }
        if (overlay) {
            closeOnBackdrop(overlay, closeFiles);
            $id('files-close').addEventListener('click', () => closeFiles());
        }
        const runDebounced = debounce(() => run(1, 'replace', true), 400);
        const runSortDebounced = debounce(() => run(1, 'push'), 1200);
        const syncClear = () => { if (clearBtn) clearBtn.hidden = input.value === ''; };
        input.addEventListener('input', () => { syncClear(); runDebounced(); });
        input.addEventListener('paste', (e) => {
            const text = e.clipboardData ? e.clipboardData.getData('text').trim() : '';
            const hash = wlParseToken(text);
            if (!hash) return;
            e.preventDefault();
            pasted = { hash, text };
            input.value = hash;
            syncClear();
            run(1, 'replace', true);
        });
        if (clearBtn) clearBtn.addEventListener('click', () => Dom.animatedClear(input, () => { syncClear(); input.focus(); run(1); }));
        form.addEventListener('submit', (e) => {
            e.preventDefault();
            run(1, 'replace', true);
            if (window.matchMedia('(pointer: coarse)').matches) input.blur();
        });
        function searchOptionChanged(urlMode) {
            if (input.value.trim() === '') { writeUrl(curPage, 'replace'); return; }
            run(1, urlMode);
        }
        if (filesBox) filesBox.addEventListener('change', () => searchOptionChanged());
        if (inDescBox) inDescBox.addEventListener('change', () => searchOptionChanged());
        if (descBox) descBox.addEventListener('change', () => run(1));
        if (contentSel) contentSel.addEventListener('change', () => run(1));
        updateSortIcons();
        const startState = readUrl();
        applyUrlState(startState);
        syncClear();
        run(startState.page, 'none');
        if (startState.hash) openInfo(startState.hash, null);
    }

    document.addEventListener('DOMContentLoaded', () => {
        initSearch();
    });
})();
