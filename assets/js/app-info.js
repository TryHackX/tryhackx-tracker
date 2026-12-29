(function () {
    'use strict';
    const $id = (x) => document.getElementById(x);
    const iconButton = Dom.iconButton;
    const App = window.App;
    const { csrfToken, share, escLayerTop, tellTorrent, ratingBlock, pagedFiles, escLayer } = App;

    function wlRequestControl(st, hash, chips) {
        const box = document.createElement('span');
        box.className = 'info-wlreq';
        chips.appendChild(box);
        let form = null;
        const paint = (s, sent) => {
            box.textContent = '';
            if (form) { form.remove(); form = null; }
            if (sent) { box.tabIndex = -1; box.focus({ preventScroll: true }); }
            if (s.state === 'rejected' || (s.state === 'open' && s.mine)) {
                const chip = document.createElement('span');
                chip.className = 'info-chip' + (s.state === 'open' ? ' info-chip-wait' : '');
                chip.textContent = s.state === 'open' ? t.plural(s.n, 'js.app.wlreq_waiting') : t.key('js.app.wlreq_again', { date: s.again_time || s.again || '' });
                chip.title = t.key(s.state === 'open' ? 'js.app.wlreq_waiting_title' : 'js.app.wlreq_again_title');
                box.appendChild(chip);
                return;
            }
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-secondary btn-small info-wlreq-btn';
            btn.textContent = s.state === 'open' ? t.key('js.app.wlreq_support', { n: t.num(s.n) }) : t.key('js.app.wlreq_ask');
            btn.title = t.key('js.app.wlreq_title');
            btn.setAttribute('aria-expanded', 'false');
            btn.addEventListener('click', () => {
                if (form) { form.remove(); form = null; btn.setAttribute('aria-expanded', 'false'); return; }
                form = document.createElement('div');
                form.className = 'info-wlreq-form';
                let note = null;
                if (s.note) {
                    note = document.createElement('input');
                    note.type = 'text';
                    note.className = 'profile-search info-wlreq-note';
                    note.maxLength = 300;
                    note.placeholder = t.key('js.app.wlreq_note_ph');
                    note.setAttribute('aria-label', t.key('js.app.wlreq_note_ph'));
                    note.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); send.click(); } });
                    form.appendChild(note);
                }
                const send = document.createElement('button');
                send.type = 'button';
                send.className = 'btn btn-small';
                send.textContent = t.key(s.state === 'open' ? 'js.app.wlreq_send_support' : 'js.app.wlreq_send');
                const cancel = document.createElement('button');
                cancel.type = 'button';
                cancel.className = 'btn btn-secondary btn-small';
                cancel.textContent = t.key('js.common.cancel');
                const say = document.createElement('span');
                say.className = 'info-wlreq-say';
                say.setAttribute('role', 'status');
                cancel.addEventListener('click', () => { form.remove(); form = null; btn.setAttribute('aria-expanded', 'false'); btn.focus(); });
                send.addEventListener('click', async () => {
                    send.disabled = true;
                    const r = await postJson('wl_request', { hash: hash, note: note ? note.value : '', csrf_token: csrfToken(send) });
                    send.disabled = false;
                    if (r && r.success && r.state) { paint(r.state, true); return; }
                    say.textContent = siteErrorText(r, 'js.app.no_answer');
                });
                form.append(send, cancel, say);
                chips.after(form);
                btn.setAttribute('aria-expanded', 'true');
                (note || send).focus();
            });
            box.appendChild(btn);
        };
        paint(st);
    }

    function copyButton(text, label) {
        const b = iconButton('button', 'btn btn-secondary btn-small info-copy', 'bi-copy', label);
        b.addEventListener('click', () => share(b, text, label));
        return b;
    }

    let infoOverlay = null, infoHash = null, infoSeq = 0;
    let infoFilesMode = 'scroll', infoCanFav = false, infoCanFavWho = false;
    let infoOnMove = null;
    let infoList = null, infoStepped = false, infoMore = null, infoTurning = false;
    let infoLayer = null;
    let infoDescFold = 0;

    function foldDescription(d) {
        const wrap = window.DescFold(d, infoDescFold);
        d.classList.remove('info-section');
        wrap.classList.add('info-section');
        return wrap;
    }

    function initInfoResize(box, store) {
        const head = box.querySelector('.files-head');
        const reset = iconButton('button', 'info-size-reset', 'bi-arrows-angle-contract', t.key('js.app.info_size_reset'), t.key('js.app.info_size_reset_tip'));
        head.insertBefore(reset, head.querySelector('#info-share') || head.querySelector('.files-close'));
        Dom.resizable(box, { name: 'info', key: store || 'thx-info-size', reset, min: [420, 280], gap: 96 });
    }

    function initRowOpen() {
        const rowSel = '#search-body > tr, .pf-row, .pv-table tbody > tr';
        const skip = 'a, button, input, select, textarea, label, summary, details, img, video, .fchip, .ts, .rep-chip, .search-files-chip, .pf-hash-copy, [role="button"], [contenteditable="true"]';
        const onText = (node, x, y) => {
            for (const n of node.childNodes) {
                if (n.nodeType !== 3 || !n.textContent.trim()) continue;
                const range = document.createRange();
                range.selectNodeContents(n);
                for (const b of range.getClientRects()) {
                    if (x >= b.left - 2 && x <= b.right + 2 && y >= b.top - 2 && y <= b.bottom + 2) return true;
                }
            }
            return false;
        };
        const spot = (e) => {
            const node = e.target instanceof Element ? e.target : null;
            const row = node && node.closest(rowSel);
            if (!row || node.closest(skip) || onText(node, e.clientX, e.clientY)) return null;
            const btn = row.querySelector('.search-act-info, .pf-info');
            return btn && !btn.disabled ? { row, btn } : null;
        };
        let lit = null;
        document.addEventListener('mousemove', (e) => {
            const hit = spot(e);
            const row = hit ? hit.row : null;
            if (row === lit) return;
            if (lit) lit.classList.remove('row-open-spot');
            lit = row;
            if (lit) lit.classList.add('row-open-spot');
        }, { passive: true });
        document.addEventListener('click', (e) => {
            if (e.button !== 0 || e.defaultPrevented || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            if (window.getSelection && String(window.getSelection()).trim()) return;
            const hit = spot(e);
            if (hit) hit.btn.click();
        });
    }

    const openHash = () => infoHash;
    const infoRows = () => infoList && infoList.isConnected ? [...infoList.querySelectorAll('[data-info-hash]')] : [];
    const infoAt = (rows) => rows.findIndex((b) => b.dataset.infoHash === infoHash);

    function drawSteps(from) {
        const box = $id('info-steps');
        if (!box || !infoHash || infoTurning) return;
        const mine = '[data-info-hash="' + infoHash + '"]', rowOf = (b) => b ? b.closest('tr, .pf-row').parentElement : null;
        if (from) infoList = rowOf(from);
        else if (infoAt(infoRows()) < 0) infoList = rowOf(document.querySelector(mine));
        const rows = infoRows(), at = infoAt(rows), leads = (dir) => !!rows[at + dir] || !!(infoMore && infoMore.has(dir));
        box.hidden = at < 0 || !(leads(-1) || leads(1));
        box.querySelectorAll('[data-step]').forEach((b) => b.setAttribute('aria-disabled', String(!leads(Number(b.dataset.step)))));
    }

    function stepInfo(dir) {
        const rows = infoRows(), at = infoAt(rows);
        if (at < 0 || infoTurning) return;
        const open = (b) => { if (b) openInfo(b.dataset.infoHash, b.dataset.infoName, { step: true }); };
        if (rows[at + dir]) { leaveInfo(() => open(rows[at + dir])); return; }
        if (!infoMore || !infoMore.has(dir)) return;
        leaveInfo(async () => {
            infoTurning = true;
            const turned = await infoMore.go(dir);
            infoTurning = false;
            if (turned && !infoOverlay.hidden) open(infoRows().at(dir > 0 ? 0 : -1));
        });
    }

    function initSteps() {
        const box = $id('info-steps');
        if (!box) return;
        box.addEventListener('click', (e) => { const b = e.target.closest('[data-step]'); if (b) stepInfo(Number(b.dataset.step)); });
        window.addEventListener('keydown', (e) => {
            if ((e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || infoOverlay.hidden || !escLayerTop(infoOverlay)) return;
            if (e.target instanceof Element && e.target.closest('input, textarea, select, video, audio, [contenteditable="true"], [role="tablist"], [role="slider"], .stars-live')) return;
            e.preventDefault();
            stepInfo(e.key === 'ArrowRight' ? 1 : -1);
        }, true);
        const taken = (n) => {
            for (; n && n !== infoOverlay; n = n.parentElement) {
                if (n.matches('input, textarea, select, video, audio, .info-grip') || (n.scrollWidth > n.clientWidth + 2 && /auto|scroll/.test(getComputedStyle(n).overflowX))) return true;
            }
            return false;
        };
        let start = null;
        infoOverlay.addEventListener('touchstart', (e) => {
            const p = e.touches[0];
            start = e.touches.length === 1 && !taken(e.target) ? { x: p.clientX, y: p.clientY, at: e.timeStamp } : null;
        }, { passive: true });
        infoOverlay.addEventListener('touchend', (e) => {
            if (!start) return;
            const dx = e.changedTouches[0].clientX - start.x, dy = e.changedTouches[0].clientY - start.y, quick = e.timeStamp - start.at < 700;
            start = null;
            if (quick && Math.abs(dx) > 70 && Math.abs(dx) > 2 * Math.abs(dy)) stepInfo(dx < 0 ? 1 : -1);
        }, { passive: true });
    }

    function closeInfo() {
        if (!infoOverlay) return;
        const row = infoStepped ? infoRows()[infoAt(infoRows())] : null;
        infoStepped = false;
        infoOverlay.hidden = true;
        infoHash = null;
        infoSeq++;
        if (infoLayer) infoLayer.off();
        if (infoOnMove) infoOnMove();
        if (row) row.focus();
    }

    const leaveInfo = (then) => window.Drafts.ask(infoOverlay, then || closeInfo);

    const redrawInfo = (hash, name, wait) => { const my = infoSeq; setTimeout(() => { if (my === infoSeq) openInfo(hash, name); }, wait); };

    function infoRow(label, value, cls, action) {
        const d = document.createElement('div');
        d.className = 'info-kv' + (cls ? ' ' + cls : '');
        const l = document.createElement('span');
        l.className = 'info-kv-label';
        l.textContent = label;
        const v = document.createElement('span');
        v.className = 'info-kv-value';
        if (value instanceof Node) v.appendChild(value); else v.textContent = value == null ? '—' : (t.isKey(value) ? value : String(value));
        if (action) {
            const head = document.createElement('span');
            head.className = 'info-kv-head';
            head.appendChild(l); head.appendChild(action);
            d.appendChild(head);
        } else {
            d.appendChild(l);
        }
        d.appendChild(v);
        return d;
    }

    function infoButtons(json, hash) {
        const out = [];
        if (infoCanFav && window.Favourites) {
            out.push(window.Favourites.makeStar(hash, !!json.fav));
            if (typeof json.bell === 'boolean') out.push(window.Favourites.makeBell(hash, json.bell));
        }
        if (window.Lists) out.push(window.Lists.makeAddButton(hash));
        if (infoCanFavWho) {
            const w = iconButton('button', 'search-share fav-who-open', 'bi-people', t.key('js.fav.who'), t.key('js.fav.who_title'));
            w.addEventListener('click', () => window.openWhoFavourited(hash));
            out.push(w);
        }
        return out.filter(Boolean);
    }

    function statStrip(st) {
        const strip = Dom.tag('div', 'info-strip');
        const cell = (value, label, cls, id) => {
            const c = Dom.tag('div', 'info-stat' + (cls ? ' ' + cls : '')), v = Dom.tag('span', 'info-stat-v'), n = id ? v.appendChild(Dom.tag('span')) : v;
            if (id) n.id = id;
            n.textContent = value == null ? '—' : value;
            c.append(v, Dom.tag('span', 'info-stat-l', label));
            strip.appendChild(c);
            return n;
        };
        const seeds = cell(st.seeders == null ? null : t.num(st.seeders), t.key('js.app.stat_seeders'), 'info-stat-seed', 'info-sl-seed');
        const leeches = cell(st.leechers == null ? null : t.num(st.leechers), t.key('js.app.stat_leechers'), 'info-stat-leech', 'info-sl-leech');
        if (st.completed != null) cell(t.num(st.completed), t.key('js.app.stat_completed'));
        if (st.total_size != null) cell(t.bytes(st.total_size), t.key('js.app.stat_size'));
        if (st.files_count != null) cell(t.num(st.files_count), t.plural(st.files_count, 'js.app.stat_files'));
        return { strip, seeds, leeches };
    }

    function refreshButton(hash, live) {
        const btn = Dom.el('button', { type: 'button', className: 'btn btn-secondary btn-small info-refresh', title: t.key('js.app.refresh_title') }, t.key('js.app.refresh'));
        btn.addEventListener('click', async () => {
            btn.disabled = true;
            btn.textContent = t.key('js.app.asking');
            const r = await postJson('index_info&hash=' + encodeURIComponent(hash), { op: 'refresh', csrf_token: csrfToken(btn) });
            if (r && r.success) {
                live.seeds.textContent = t.num(Number(r.seeders));
                live.leeches.textContent = t.num(Number(r.leechers));
                tellTorrent(hash, { seeders: Number(r.seeders), leechers: Number(r.leechers) });
                btn.textContent = r.cached && r.message ? String(r.message) : t.key('js.app.refreshed');
            } else btn.textContent = siteErrorText(r, 'js.app.no_answer');
            setTimeout(() => { btn.textContent = t.key('js.app.refresh'); btn.disabled = false; }, 4000);
        });
        return btn;
    }

    function infoChips(json, hash, live, body) {
        const st = json.stats || {}, chips = Dom.tag('div', 'info-chips');
        if (json.whitelisted) chips.appendChild(Dom.el('span', { className: 'info-chip info-chip-ok', title: t.key('js.app.chip_registered_title') }, t.key('js.app.wl_label_added')));
        if (st.last_seen) chips.appendChild(Dom.tag('span', 'info-chip', t.key('js.app.last_seen', { date: st.last_seen_time })));
        if (json.can_refresh) chips.appendChild(refreshButton(hash, live));
        if (chips.children.length || json.wl_request || json.torrent_report) body.appendChild(chips);
        if (json.wl_request) wlRequestControl(json.wl_request, hash, chips);
        if (json.torrent_report && window.Reports) chips.appendChild(window.Reports.button({ kind: 'torrent', hash }, !!json.torrent_report.reported, 'info-torrent-report', body, chips));
    }

    function sourceRow(json) {
        const safe = /^https?:\/\//i.test(String(json.source_url)), a = Dom.tag(safe ? 'a' : 'span', 'rt-src-url', json.source_url);
        if (safe) Object.assign(a, { href: json.source_url, rel: 'nofollow noopener noreferrer ugc', target: '_blank' });
        if (safe && !json.source_trusted) a.setAttribute('data-external', '1');
        const row = Dom.tag('div', 'rt-src-row info-section');
        row.append(Dom.tag('strong', '', t.key('js.app.source_label')), a);
        if (json.source_auto) row.appendChild(Dom.el('span', { className: 'info-chip info-chip-auto', title: t.find(json.source_auto_note, 'api.index.source_auto_') || t.key('js.app.source_auto_title') }, t.key('js.app.source_auto')));
        return row;
    }

    function factsBlock(json, body) {
        const pick = typeof window.SearchFiltersPick === 'function' ? window.SearchFiltersPick : null;
        if (json.tag_edit && window.TagEditor) {
            const tagBox = Dom.tag('div', 'info-section info-facts info-tags');
            body.appendChild(tagBox);
            window.TagEditor.mount(tagBox, json, pick);
            return;
        }
        const chips = window.FactChips.render(json.facts, pick);
        if (chips) { chips.classList.add('info-section', 'info-facts'); body.appendChild(chips); }
    }

    function descriptionBlock(json) {
        if (json.description_html) {
            const d = Dom.rich(json.description_html, 'rt-body info-section');
            return infoDescFold > 0 ? foldDescription(d) : d;
        }
        const forum = json.content_forum;
        return json.source_url || json.content_hidden || (forum && forum.state === 'too_long') ? null : Dom.tag('p', 'text-muted info-section', t.key('js.app.no_description'));
    }

    function recordBlock(json) {
        const st = json.stats || {}, grid = Dom.tag('div', 'info-grid'), copyable = (what) => { const w = Dom.tag('span', 'info-copyable'); w.appendChild(what); return w; };
        if (st.peak_seeders != null) grid.appendChild(infoRow(t.key('js.app.row_peak_seeders'), t.num(st.peak_seeders)));
        if (st.first_seen) grid.appendChild(infoRow(t.key('js.app.row_first_seen'), st.first_seen_time));
        if (st.seen_count != null) grid.appendChild(infoRow(t.key('js.app.row_times_seen'), t.num(st.seen_count)));
        grid.appendChild(infoRow(t.key('js.app.row_info_hash'), copyable(Dom.tag('code', 'info-hash', json.info_hash)), 'info-kv-wide', copyButton(json.info_hash, t.key('js.app.copy_hash'))));
        if (json.magnet) {
            const link = Dom.tag('a', 'info-magnet', json.magnet);
            link.href = json.magnet;
            grid.appendChild(infoRow(t.key('js.app.row_magnet'), copyable(link), 'info-kv-wide', copyButton(json.magnet, t.key('js.app.copy_magnet'))));
        }
        const det = Dom.tag('div', 'info-section');
        det.append(Dom.tag('div', 'info-sub', t.key('js.app.record_heading')), grid);
        return det;
    }

    function filesBlock(hash, total, my) {
        const det = Dom.tag('details', 'rt-collapse info-section'), sum = Dom.tag('summary'), holder = Dom.tag('div', 'rt-body', t.key('js.common.loading'));
        const words = Dom.tag('span', '', t.key('js.app.files_count', { n: t.num(total) }));
        det.open = true;
        sum.append(Dom.glyph('bi-chevron-right disc-chev'), words);
        det.append(sum, holder);
        const load = () => pagedFiles(holder, { hash, mode: infoFilesMode, root: holder.closest('.files-body'), total, ours: () => my === infoSeq,
            head: (n, all) => { if (n) words.textContent = all && n < all ? t.key('js.app.files_count_of', { n: t.num(n), total: t.num(all) }) : t.key('js.app.files_count', { n: t.num(all || n) }); } });
        return { det, load };
    }

    async function openInfo(hash, name, how) {
        if (!infoOverlay) return;
        const body = $id('info-body'), title = $id('info-title'), step = !!(how && how.step), infoActs = $id('info-acts');
        const csWas = document.getElementById('info-comments');
        const csKeepOpen = !!(csWas && csWas.open && csWas.dataset.hash === hash && !infoOverlay.hidden);
        infoHash = hash;
        const my = ++infoSeq;
        infoStepped = infoStepped || step;
        title.textContent = name || t.key('js.app.details');
        if (step && !body.style.minHeight) body.style.minHeight = body.offsetHeight + 'px';
        body.textContent = t.key('js.common.loading');
        if (infoActs) infoActs.style.visibility = 'hidden';
        infoOverlay.hidden = false;
        if (infoLayer) infoLayer.on();
        if (infoOnMove) infoOnMove();
        drawSteps(how && how.from);
        if (step) {
            await new Promise((go) => setTimeout(go, 180));
            if (my !== infoSeq) return;
        }
        const json = await getJson('index_info&hash=' + encodeURIComponent(hash));
        if (my !== infoSeq) return;
        body.textContent = '';
        body.style.minHeight = '';
        body.scrollTop = 0;
        if (infoActs) { infoActs.textContent = ''; infoActs.style.visibility = ''; }
        if (!json || !json.success) {
            body.textContent = siteErrorText(json, 'js.app.details_load_failed');
            return;
        }
        const st = json.stats || {};
        title.textContent = json.name || name || t.key('js.app.details');
        tellTorrent(hash, { rating: json.rating, seeders: st.seeders, leechers: st.leechers, row: json.row });
        if (json.whitelisted === true) title.append(' ', Dom.el('span', { className: 'search-wl-badge', title: t.key('js.app.wl_badge_title') }, t.key('js.app.wl_badge')));
        if (infoActs) infoActs.append(...infoButtons(json, hash));

        if (Array.isArray(json.gallery) && json.gallery.length) body.appendChild(window.InfoGallery(json.gallery));
        const live = statStrip(st);
        body.appendChild(live.strip);
        infoChips(json, hash, live, body);
        if (json.source_url) body.appendChild(sourceRow(json));
        if ((json.facts || json.tag_edit) && window.FactChips) factsBlock(json, body);
        if (json.versions) body.appendChild(versionsBlock(json.versions, hash));
        const words = descriptionBlock(json);
        if (words) body.appendChild(words);
        App.renderContentExtras(json, body, hash);
        if (json.rating && (json.rating.total > 0 || json.can_vote)) body.appendChild(ratingBlock(json, hash));

        const files = json.can_files && st.files_count ? filesBlock(hash, Number(st.files_count) || 0, my) : null;
        const cs = json.comments && window.Comments ? window.Comments.section(json, hash, { open: csKeepOpen }) : null;
        const csAt = json.comments && ['after_rating', 'before_files', 'after_files'].includes(json.comments.position) ? json.comments.position : 'after_files';
        const parts = { after_rating: [cs, recordBlock(json), files && files.det], before_files: [recordBlock(json), cs, files && files.det], after_files: [recordBlock(json), files && files.det, cs] }[csAt];
        body.append(...parts.filter(Boolean));
        if (files) await files.load();
    }

    function versionsBlock(kind, hash) {
        const box = document.createElement('details'), head = document.createElement('summary'), words = document.createElement('span'), list = document.createElement('div');
        box.className = 'rt-collapse info-section info-versions';
        words.textContent = t.key(kind === 'similar' ? 'js.app.versions_similar' : 'js.app.versions');
        if (kind === 'similar') words.title = t.key('js.app.versions_similar_title');
        head.append(Dom.glyph('bi-chevron-right disc-chev'), words);
        list.className = 'rt-body';
        list.textContent = t.key('js.common.loading');
        box.append(head, list);
        box.addEventListener('toggle', async () => {
            const json = await getJson('index_versions&hash=' + encodeURIComponent(hash));
            if (!json || !json.success) { list.textContent = (json && json.error) || t.key('js.app.details_load_failed'); return; }
            if (!json.rows.length) { list.textContent = t.key('js.app.versions_none'); return; }
            list.replaceChildren(...json.rows.map(r => {
                const row = document.createElement(r.info_hash ? 'button' : 'div');
                row.className = 'info-version';
                if (r.info_hash) {
                    row.type = 'button';
                    row.addEventListener('click', () => leaveInfo(() => openInfo(r.info_hash, r.name)));
                }
                const cell = (cls, ...parts) => { const c = document.createElement('span'); c.className = cls; c.append(...parts); row.appendChild(c); return c; };
                cell('info-version-name', r.name || t.key('js.app.no_name'));
                const chips = r.facts && window.FactChips ? window.FactChips.render(r.facts, null, { all: true }) : null;
                cell('info-version-chips', ...(chips ? [chips] : []));
                cell('info-version-size', r.size == null ? '' : t.bytes(r.size));
                const swarm = cell('info-version-swarm' + (Number(r.seeders) > 0 ? ' is-alive' : ''), t.num(r.seeders) + ' / ' + t.num(r.leechers));
                swarm.title = t.key('js.app.versions_swarm');
                return row;
            }));
        }, { once: true });
        return box;
    }

    function initInfoPanel() {
        infoOverlay = $id('info-overlay');
        if (!infoOverlay) return;
        const d = infoOverlay.dataset;
        infoFilesMode = ['scroll', 'button', 'all'].includes(d.filesMode) ? d.filesMode : 'scroll';
        infoCanFav = d.fav === '1';
        infoCanFavWho = d.favWho === '1';
        infoDescFold = Math.max(0, parseInt(d.fold || '0', 10) || 0);
        infoLayer = escLayer(infoOverlay, () => leaveInfo(), () => { if (infoOnMove) infoOnMove(); });
        closeOnBackdrop(infoOverlay, () => leaveInfo());
        const infoBox = infoOverlay.querySelector('.info-box');
        if (d.resize === '1' && infoBox) initInfoResize(infoBox);
        const listBox = document.querySelector('#list-overlay .lo-box');
        if (d.resize === '1' && listBox) initInfoResize(listBox, 'thx-list-size');
        if (d.rows === '1') initRowOpen();
        initSteps();
        const ic = $id('info-close');
        if (ic) ic.addEventListener('click', () => leaveInfo());
        const shareOneBtn = $id('info-share');
        if (shareOneBtn) shareOneBtn.addEventListener('click', () => {
            if (!infoHash) return;
            let u;
            try { u = new URL(location.href); } catch (e) { return; }
            u.search = '';
            u.hash = '';
            u.searchParams.set('action', 'search');
            u.searchParams.set('hash', infoHash);
            share(shareOneBtn, u.href, t.key('js.app.share_link_one'));
        });
        window.TorrentInfo = {
            open: openInfo,
            close: closeInfo,
            current: openHash,
            setOnMove: (fn) => { infoOnMove = typeof fn === 'function' ? fn : null; },
            setPages: (more) => { infoMore = more; },
            listDrawn: () => { if (!infoOverlay.hidden) drawSteps(); },
        };
    }

    function initProfileShare() {
        document.querySelectorAll('.js-profile-share').forEach(btn => {
            const name = btn.dataset.user || '';
            if (!name) return;
            btn.addEventListener('click', () => {
                let u;
                try { u = new URL(location.href); } catch (e) { return; }
                u.search = '';
                u.hash = '';
                u.searchParams.set('action', 'u');
                u.searchParams.set('name', name);
                share(btn, u.href, t.key('js.app.share_link_profile'));
            });
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        initInfoPanel();
        initProfileShare();
    });

    Object.assign(App, { openHash, redrawInfo, leaveInfo, closeInfo, openInfo });
})();
