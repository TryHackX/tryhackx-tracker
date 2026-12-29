(function () {
    'use strict';
    const { apiCall, el, badge, contentBlock, wholeList, showToast, fmtBytes, fmtDate, copyToClipboard, hashFromUrl, bindHashModal, buildFileTree } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const WL = window.WL;
    const { turn, metaBadge, sourceBadge, switchView, isHttpUrl, banSrc, unbanHash } = WL;

    let detailPollTimer = null;
    let detailPollStart = 0;

    function stopDetailPoll() { if (detailPollTimer) { clearTimeout(detailPollTimer); detailPollTimer = null; } }

    let wlHashView = null;
    const isHash = (v) => /^[0-9a-f]{40}$/i.test(String(v));
    let detailDrawn = '';

    async function openDetails(id, how = '') {
        const modalEl = $('wlDetailsModal');
        if (how && !modalEl.classList.contains('show')) return;
        window.AdminCommon.resizableDialog(modalEl, 'thx-wl-detail-size');
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        const body = $('wd-body');
        const byHash = isHash(id);
        const mine = turn('details');
        stopDetailPoll();
        if (!how) {
            detailPollStart = Date.now();
            body.textContent = '';
            body.appendChild(el('div', { className: 'text-center text-muted py-4' }, [el('span', { className: 'spinner-border spinner-border-sm' }), ' ', t.key('js.common.loading')]));
            $('wd-title-id').textContent = byHash ? String(id).toLowerCase().slice(0, 10) + '…' : '#' + id;
            wlHashView = wlHashView || bindHashModal(modalEl, 'admin-whitelist');
            if (byHash) wlHashView.show(id);
            modal.show();
            modalEl.addEventListener('hidden.bs.modal', () => { turn('details'); stopDetailPoll(); }, { once: true });
        }
        const key = byHash ? '&hash=' + encodeURIComponent(String(id).toLowerCase()) : '&id=' + encodeURIComponent(id);
        const r = await apiCall('admin/whitelist_item' + (WL.filesMode() === 'all' ? '&files_all=1' : '') + key);
        if (!mine()) return;
        const later = () => { detailPollTimer = setTimeout(() => window.AdminCommon.quietly(() => openDetails(id, 'poll')), 3000); };
        if (r.error && how === 'poll') { later(); return; }
        if (r.error) { body.textContent = ''; body.appendChild(el('div', { className: 'alert alert-danger', text: r.error })); return; }
        const it = r.item;
        const seen = JSON.stringify([it.meta_status, it.meta_error, it.name, it.files_count, it.total_size, it.banned]);
        if (how === 'poll' && seen === detailDrawn) {
            const strip = body.querySelector('.info-strip'), now = detailStrip(r);
            if (strip && now) strip.replaceWith(now);
        } else {
            const at = body.scrollTop;
            renderDetails(r);
            if (how) body.scrollTop = at;
            detailDrawn = seen;
        }
        if (!how && it.info_hash) {
            if (wlHashView) wlHashView.show(it.info_hash);
            if (byHash) $('wd-title-id').textContent = '#' + it.id;
        }
        if ((it.meta_status === 'pending' || it.meta_status === 'fetching') && Date.now() - detailPollStart < 120000) later();
    }

    function statStrip(cells) {
        const strip = el('div', { className: 'info-strip' });
        cells.forEach(([value, label, cls]) => {
            if (value === null || value === undefined) return;
            strip.appendChild(el('div', { className: 'info-stat' + (cls ? ' ' + cls : '') }, [
                el('span', { className: 'info-stat-v', text: String(value) }),
                el('span', { className: 'info-stat-l', text: label }),
            ]));
        });
        return strip.children.length ? strip : null;
    }

    function detailStrip(r) {
        const it = r.item, idx = r.index || null, sc0 = r.scrape;
        return statStrip([
            [sc0 ? sc0.seeders : (it.scrape_seeders != null ? it.scrape_seeders : null), t.key('js.wl.stat_seeders'), 'info-stat-seed'],
            [sc0 ? sc0.leechers : (it.scrape_leechers != null ? it.scrape_leechers : null), t.key('js.wl.stat_leechers'), 'info-stat-leech'],
            [sc0 ? sc0.completed : (it.scrape_completed != null ? it.scrape_completed : null), t.key('js.wl.stat_completed')],
            [it.total_size ? fmtBytes(it.total_size) : null, t.key('js.wl.stat_size')],
            [it.files_count != null ? it.files_count : null, it.files_count != null ? t.plural(it.files_count, 'js.wl.stat_files') : t.key('js.wl.stat_files_many')],
            [idx && idx.peak_seeders != null ? idx.peak_seeders : null, t.key('js.wl.stat_peak_seeders')],
        ]);
    }

    function renderDetails(r) {
        const it = r.item, idx = r.index || null;
        const body = $('wd-body');
        body.textContent = '';
        const magnet = r.magnet;
        const strip = detailStrip(r);
        if (Array.isArray(r.gallery) && r.gallery.length && window.InfoGallery) body.appendChild(window.InfoGallery(r.gallery));
        if (strip) body.appendChild(strip);
        if (r.facts && window.FactChips) {
            const chips = window.FactChips.render(r.facts, null, { all: true });
            if (chips) body.appendChild(el('div', { className: 'wl-detail-tags' }, chips));
        }

        const kvBox = el('div', { className: 'wl-kv' });
        const row = (label, valueNodes) => kvBox.appendChild(el('div', { className: 'wl-kv-item' }, [el('div', { className: 'wl-kv-label', text: label }), el('div', { className: 'wl-kv-value' }, valueNodes)]));
        const copyBox = (text, title) => el('div', { className: 'wl-copybox' }, [
            el('code', { className: 'wl-copybox-code', text }),
            el('button', { type: 'button', className: 'btn btn-sm wl-copybox-btn', title, 'aria-label': title, onclick: (e) => copyToClipboard(text, e.currentTarget) }, Dom.glyph('bi-clipboard')),
        ]);
        const magnetBox = (text) => {
            const box = copyBox(text, t.key('js.wl.copy_magnet'));
            box.appendChild(el('a', {
                className: 'btn btn-sm wl-copybox-btn', href: text,
                title: t.key('js.wl.open_in_client'), 'aria-label': t.key('js.wl.open_magnet_in_client'),
            }, Dom.glyph('bi-magnet')));
            return box;
        };
        row(t.key('js.wl.lbl_info_hash'), [copyBox(it.info_hash, t.key('js.wl.copy_hash'))]);
        row(t.key('js.wl.lbl_magnet'), [magnetBox(magnet)]);
        row(t.key('js.wl.lbl_name'), [el('span', { text: it.name || '—' })]);
        row(t.key('js.wl.lbl_size'), [el('span', {}, it.total_size ? [t.key('js.wl.size_line', { size: fmtBytes(it.total_size), n: it.files_count || 0 })].concat(it.piece_length ? [' · ', t.key('js.wl.piece_size', { size: fmtBytes(it.piece_length) })] : []) : ['—'])]);
        const metaNodes = [metaBadge(it.meta_status)];
        if (it.meta_status === 'failed' && it.meta_error) metaNodes.push(' ', el('span', { className: 'text-danger wl-small', text: it.meta_error }));
        if (it.meta_status === 'done' && it.meta_error) metaNodes.push(' ', el('span', { className: 'text-muted wl-small' }, t.key('js.index.refresh_failed', { why: it.meta_error })));
        if (it.meta_fetched_at) metaNodes.push(' ', el('span', { className: 'text-muted wl-small', text: t.key('js.wl.fetched_at', { date: fmtDate(it.meta_fetched_at) }) }));
        if (it.meta_status === 'pending' || it.meta_status === 'fetching') metaNodes.push(' ', el('span', { className: 'spinner-border spinner-border-sm text-info' }));
        metaNodes.push(' ', el('button', { type: 'button', needs: 'admin/whitelist_fetch_meta', className: 'btn btn-sm btn-outline-info wl-act', onclick: async () => { await WL.fetchMeta([it.id], it.meta_status === 'done' || it.meta_status === 'failed'); openDetails(it.id); } }, [Dom.glyph('bi-cloud-download'), ' ', it.meta_status === 'done' ? t.key('js.wl.refresh_metadata') : t.key('js.wl.fetch_metadata')]));
        row(t.key('js.wl.lbl_metadata'), metaNodes);
        const sc = r.scrape;
        const scrapeNodes = sc
            ? [el('span', { text: t.key('js.wl.swarm_line', { s: sc.seeders, l: sc.leechers, c: sc.completed }) }), ' ', el('span', { className: 'text-muted wl-small' }, (sc.cached ? [t.key('js.wl.cached'), ' '] : []).concat([fmtDate(sc.scraped_at)]))]
            : [el('span', { className: 'text-muted', text: t.key('js.wl.no_scrape_data') })];
        scrapeNodes.push(' ', el('button', { type: 'button', needs: 'admin/whitelist_scrape', className: 'btn btn-sm btn-outline-info wl-act', onclick: async (e) => { e.currentTarget.disabled = true; const s = await apiCall('admin/whitelist_scrape', 'POST', { id: it.id }); if (!s.success) showToast(s.error || t.key('js.wl.scrape_failed'), 'warning'); openDetails(it.id, 'again'); } }, [Dom.glyph('bi-arrow-repeat'), ' ', t.key('js.wl.scrape_now')]));
        row(t.key('js.wl.lbl_swarm'), scrapeNodes);
        const srcNodes = [sourceBadge(it.source)];
        if (it.ip) { const a = el('a', { href: '#', text: it.ip, title: t.key('js.wl.filter_by_ip_2') }); a.addEventListener('click', (e) => { e.preventDefault(); bootstrap.Modal.getOrCreateInstance($('wlDetailsModal')).hide(); switchView('whitelist'); WL.setIpFilter(it); }); srcNodes.push(' ', a); if (it.ip_bucket && it.ip_bucket !== it.ip) srcNodes.push(' ', el('span', { className: 'text-muted wl-small', text: '(' + it.ip_bucket + ')' })); }
        if (r.api_client) srcNodes.push(' · ', el('span', { text: t.key('js.wl.api_client', { name: r.api_client.label }) }));
        if (it.source_ref) {
            const ref = it.source_ref;
            const parts = [];
            if (ref.discussion_id) parts.push(t.key('js.wl.discussion_ref', { id: ref.discussion_id }));
            if (ref.post_id) parts.push(t.key('js.wl.post_ref', { id: ref.post_id }));
            if (parts.length) srcNodes.push(' · ', el('span', { className: 'text-muted wl-small', text: parts.join(', ') }));
            if (isHttpUrl(ref.url)) srcNodes.push(' ', el('a', { href: ref.url, target: '_blank', rel: 'noopener noreferrer', className: 'wl-ref-link' }, [Dom.glyph('bi-box-arrow-up-right'), ' ', t.key('js.wl.open')]));
        }
        row(t.key('js.wl.source'), srcNodes);
        if (it.review_status && it.review_status !== 'none') {
            const cls = { approved: 'wl-b-ok', rejected: 'wl-b-bad', pending: 'wl-b-pending' }[it.review_status] || 'wl-b-muted';
            const rvNodes = [badge(t.key('js.wl.review_' + it.review_status), cls)];
            if (r.api_client) rvNodes.push(' ', el('span', { className: 'text-muted wl-small', text: t.key('js.wl.partner', { name: r.api_client.label }) }));
            if (it.reviewed_at) rvNodes.push(' ', el('span', { className: 'text-muted wl-small', text: '· ' + fmtDate(it.reviewed_at) }));
            if (it.review_note) rvNodes.push(' ', el('span', { className: 'text-warning wl-small', text: '— ' + it.review_note }));
            if (it.review_status === 'rejected' && !it.banned) {
                rvNodes.push(' ', el('button', { type: 'button', needs: 'admin/whitelist_review', className: 'btn btn-sm btn-outline-success wl-act', onclick: async () => {
                    if (await WL.partnerReview('approve', [it.id], true)) { openDetails(it.id); WL.loadWhitelist(); WL.loadStatus(); }
                } }, [Dom.glyph('bi-check-lg'), ' ', t.key('js.wl.approve_anyway')]));
            }
            row(t.key('js.wl.lbl_review'), rvNodes);
        }
        if (it.banned || r.banned_reason) {
            const b = r.banned_reason || {};
            row(t.key('js.wl.lbl_ban'), [badge(t.key('js.wl.badge_banned'), 'wl-b-bad'), ' ', el('span', {}, [b.reason || '', ...(b.source ? [' (', banSrc(b.source), (b.source_id ? ' #' + b.source_id : '') + ')'] : [])]), b.created_at ? el('span', { className: 'text-muted wl-small', text: ' · ' + fmtDate(b.created_at) }) : null]);
        }
        if (it.votes_count) {
            const stars = r.rep_mode === 'stars';
            const score = it.score_x100 || 0;
            const label = stars ? [Dom.glyph('bi-star-fill'), ' ', t.num(Math.round(score / 10) / 10)] : Math.round(score / 100) + '%';
            row(t.key('js.wl.lbl_rating'), [
                badge(label, score >= (stars ? 250 : 5000) ? 'wl-b-ok' : 'wl-b-warn'), ' ',
                el('span', { className: 'text-muted wl-small' },
                    [t.key(it.votes_count === 1 ? 'js.wl.from_rating' : 'js.wl.from_ratings', { n: it.votes_count })]
                        .concat(it.votes_up || it.votes_down ? [' ', t.key('js.wl.up_down', { up: it.votes_up || 0, down: it.votes_down || 0 })] : [])),
            ]);
        }
        if (it.probe_status && it.probe_status !== 'none') {
            const cls = { passed: 'wl-b-ok', failed: 'wl-b-bad', probing: 'wl-b-pending' }[it.probe_status] || 'wl-b-muted';
            const probeNodes = [badge(t.key('js.wl.probe_' + it.probe_status), cls)];
            if (it.probe_error) probeNodes.push(' ', el('span', { className: 'text-danger wl-small', text: it.probe_error }));
            if (it.probe_started_at) probeNodes.push(' ', el('span', { className: 'text-muted wl-small', text: t.key('js.wl.started_at', { date: fmtDate(it.probe_started_at) }) }));
            row(t.key('js.wl.lbl_proof'), probeNodes);
        }
        if (it.empty_since) {
            row(t.key('js.wl.lbl_empty_since'), [el('span', { className: it.dead_since ? 'text-warning' : '', text: fmtDate(it.empty_since) }),
                it.dead_since ? ' ' : null, it.dead_since ? el('span', { className: 'text-muted wl-small', text: t.key('js.wl.marked_dead', { date: fmtDate(it.dead_since) }) }) : null]);
        }
        if (idx) {
            const seenNodes = [el('span', { text: fmtDate(idx.first_seen) + ' → ' + fmtDate(idx.last_seen) })];
            if (idx.seen_count != null) seenNodes.push(' ', el('span', { className: 'text-muted wl-small' }, ['· ', t.key('js.wl.seen_times', { n: idx.seen_count })]));
            row(t.key('js.wl.lbl_seen_by_tracker'), seenNodes);
        } else {
            row(t.key('js.wl.lbl_seen_by_tracker'), [el('span', { className: 'text-muted', text: t.key('js.wl.never_announced') })]);
        }
        row(t.key('js.wl.lbl_created_updated'), [el('span', { text: fmtDate(it.created_at) + ' / ' + fmtDate(it.updated_at) })]);
        body.appendChild(kvBox);

        const cb = contentBlock(r.content);
        if (cb) body.appendChild(cb);

        const filesBox = el('div', { className: 'wl-files' });
        const fillFiles = (files, truncated, short, capped) => {
            const nodes = [el('div', { className: 'wl-label mb-1', text: !files.length ? t.key('js.wl.files')
                : (short && it.files_count
                    ? t.key('js.app.files_count_of', { n: t.num(files.length), total: t.num(Number(it.files_count)) })
                    : t.key('js.wl.files_n', { n: t.num(files.length), more: (truncated || capped) ? t.key('js.wl.files_truncated') : '' })) })];
            if (files.length) nodes.push(buildFileTree(files));
            if (files.length && short) nodes.push(el('div', { className: 'text-muted wl-small', text: t.key('js.app.files_stored_cap', { n: t.num(files.length) }) }));
            if (files.length && capped) nodes.push(el('div', { className: 'text-muted wl-small', text: t.key('js.wl.files_capped', { n: t.num(files.length) }) }));
            if (!files.length) nodes.push(el('div', { className: 'text-muted wl-small', text: it.meta_status === 'done' ? t.key('js.wl.single_file_or_no_list') : t.key('js.wl.no_file_list_yet') }));
            filesBox.replaceChildren(...nodes);
        };
        fillFiles(r.files || [], !!r.files_truncated, !!r.files_short, !!r.files_capped);
        if (r.files_truncated) wholeList(filesBox, WL.filesMode(), 'admin/whitelist_item&files_all=1&id=' + encodeURIComponent(it.id), fillFiles);
        body.appendChild(filesBox);

        const actions = el('div', { className: 'd-flex justify-content-end gap-2 mt-3 flex-wrap' });
        if (it.banned) actions.appendChild(el('button', { needs: 'admin/whitelist_unban', type: 'button', className: 'btn btn-sm btn-outline-success', onclick: async () => { await unbanHash(it.info_hash); openDetails(it.id, 'again'); } }, [Dom.glyph('bi-unlock'), ' ', t.key('js.wl.unban')]));
        else actions.appendChild(el('button', { needs: 'admin/whitelist_ban', type: 'button', className: 'btn btn-sm btn-outline-warning', onclick: async () => { await WL.banRows([it.id]); openDetails(it.id, 'again'); } }, [Dom.glyph('bi-lock'), ' ', t.key('js.wl.ban')]));
        actions.appendChild(el('button', { needs: 'admin/whitelist_delete', type: 'button', className: 'btn btn-sm btn-outline-danger', onclick: async () => { if (await WL.deleteRows([it.id])) bootstrap.Modal.getOrCreateInstance($('wlDetailsModal')).hide(); } }, [Dom.glyph('bi-trash'), ' ', t.key('js.common.delete')]));
        actions.appendChild(el('button', { type: 'button', className: 'btn btn-sm btn-secondary', 'data-bs-dismiss': 'modal', text: t.key('js.common.close') }));
        body.appendChild(actions);
    }

    document.addEventListener('DOMContentLoaded', () => {
        const linked = hashFromUrl();
        if (linked) openDetails(linked);
    });

    Object.assign(WL, { openDetails });
})();
