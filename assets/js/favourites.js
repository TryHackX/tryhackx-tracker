(function () {
    'use strict';
    var BASE = (typeof APP_BASE === 'string') ? APP_BASE : '';
    var el = Dom.el;
    const App = window.App;

    function get(qs) {
        var root = document.getElementById('profile-body');
        return getJson(qs + (root && root.dataset.preview === '1' ? '&public=1' : ''));
    }

    async function post(endpoint, body) {
        var write = !!LIST_WRITES[endpoint] && !!body && body.op !== 'check';
        if (write) listWriteStarted();
        try {
            return await postJson(endpoint, body);
        } finally {
            if (write) listWriteDone();
        }
    }

    function viaLayer(doPost, button, note) {
        return window.Antispam.send(doPost, { button: button, note: note, action: 'user_lists' });
    }
    function layerWaiting(button) { return window.Antispam.waiting(button); }

    var LIST_WRITES = { user_lists: 1, user_list_items: 1 };
    App.listDirty = false;
    App.listWrites = 0;
    App.listReload = null;
    App.listReloadWhenIdle = null;
    function listWriteStarted() { App.listDirty = true; App.listWrites++; }
    function listWriteDone() {
        App.listWrites = Math.max(0, App.listWrites - 1);
        if (App.listWrites === 0 && App.listReloadWhenIdle) {
            var go = App.listReloadWhenIdle;
            App.listReloadWhenIdle = null;
            go();
        }
    }

    function fmtBytes(n) {
        return t.bytes(n);
    }

    function listFailed(r) {
        if (r.error === 'login_required') return;
        window.siteToast({ text: why(r), key: 'lists-failed', life: 8000 });
    }
    function why(r) { return window.siteErrorText(r, 'js.fav.failed'); }
    function loadFailed(j) { return el('div', { className: 'pf-empty', text: window.siteErrorText(j, 'js.fav.load_failed') }); }

    function magnetFor(hash, name, trackers) {
        var m = 'magnet:?xt=urn:btih:' + hash;
        if (name) m += '&dn=' + encodeURIComponent(name);
        (trackers || []).forEach(function (u) { if (u) m += '&tr=' + encodeURIComponent(u); });
        return m;
    }

    function paintStar(btn, on) {
        btn.dataset.on = on ? '1' : '0';
        btn.classList.toggle('fav-on', !!on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        var tip = on ? t.key('js.fav.remove') : t.key('js.fav.add');
        btn.setAttribute('data-tip', tip);
        btn.setAttribute('aria-label', tip);
        btn.removeAttribute('title');
        btn.replaceChildren(Dom.glyph(on ? 'bi-star-fill' : 'bi-star'));
    }

    function makeStar(hash, on) {
        var b = el('button', { type: 'button', className: 'fav-star ic-btn', dataset: { favHash: hash } });
        paintStar(b, on);
        return b;
    }

    function paintBell(b, on) {
        b.dataset.on = on ? '1' : '';
        b.setAttribute('aria-pressed', String(!!on));
        var tip = on ? t.key('js.fav.bell_off') : t.key('js.fav.bell_on');
        b.setAttribute('data-tip', tip);
        b.setAttribute('aria-label', tip);
        b.replaceChildren(Dom.glyph(on ? 'bi-bell-fill' : 'bi-bell'));
    }

    function makeBell(hash, on) {
        var b = el('button', { type: 'button', className: 'btn btn-secondary btn-small ic-btn fav-bell', dataset: { favHash: hash } });
        paintBell(b, on);
        return b;
    }

    function allOf(cls, hash) { return Array.prototype.slice.call(document.querySelectorAll('.' + cls + '[data-fav-hash="' + hash + '"]')); }

    document.addEventListener('click', async function (e) {
        var btn = e.target.closest ? e.target.closest('.fav-bell') : null;
        if (!btn || btn.disabled) return;
        var hash = btn.dataset.favHash, want = btn.dataset.on !== '1';
        btn.disabled = true;
        var r = await post('user_favourites', { op: 'bell', hash: hash, on: want });
        btn.disabled = false;
        if (!r || !r.success) {
            var say = { alive: 'js.fav.bell_alive', bell_limit: 'js.fav.bell_limit', fav_limit: 'js.fav.limit' }[r.error];
            if (say) window.siteToast({ text: say, args: r.limit ? { n: r.limit } : null, key: 'fav-star' });
            else listFailed(r);
            return;
        }
        allOf('fav-bell', hash).forEach(function (b) { paintBell(b, r.bell); });
        allOf('fav-star', hash).forEach(function (s) { paintStar(s, r.on); });
    });

    document.addEventListener('favourites:changed', function (e) {
        if (!e.detail.on) allOf('fav-bell', e.detail.hash).forEach(function (b) { paintBell(b, false); });
    });

    document.addEventListener('click', async function (e) {
        var btn = e.target.closest ? e.target.closest('.fav-star') : null;
        if (!btn || btn.disabled) return;
        e.preventDefault();
        var hash = btn.dataset.favHash;
        if (!hash) return;
        var want = btn.dataset.on !== '1';
        btn.disabled = true;
        paintStar(btn, want);
        var r = await post('user_favourites', { op: want ? 'add' : 'remove', hash: hash });
        btn.disabled = false;
        if (!r || !r.success) {
            paintStar(btn, !want);
            if (r.error !== 'fav_limit') listFailed(r);
            else window.siteToast({ text: 'js.fav.limit', args: { n: r.limit }, key: 'fav-star' });
            return;
        }
        paintStar(btn, r.on);
        document.querySelectorAll('.fav-star[data-fav-hash="' + hash + '"]').forEach(function (o) {
            if (o !== btn) paintStar(o, r.on);
        });
        document.dispatchEvent(new CustomEvent('favourites:changed', { detail: { hash: hash, on: r.on } }));
    });

    function noName(r, cls) {
        var why = r.hidden ? 'js.fav.hidden' : (r.gone === false ? 'js.fav.unnamed' : 'js.fav.gone');
        return el('span', { className: cls, title: t.key(why + '_title'), text: t.key(why) });
    }

    function addMagnetInfo(acts, r, trackers, starOn) {
        if (r.info_hash && !r.banned && !r.hidden && trackers) {
            acts.appendChild(el('a', { className: 'btn btn-small ic-btn pf-magnet', href: magnetFor(r.info_hash, r.name, trackers),
                                       'aria-label': t.key('js.app.magnet'), dataset: { tip: t.key('js.app.magnet_title') } },
                                Dom.glyph('bi-magnet')));
        }
        if (r.info_hash && !r.hidden && window.TorrentInfo && document.getElementById('info-overlay')) {
            var inf = el('button', { type: 'button', className: 'btn btn-secondary btn-small ic-btn pf-info',
                                     'aria-label': t.key('js.app.info'), dataset: { tip: t.key('js.app.info_title'), infoHash: r.info_hash, infoName: r.name || '' } },
                         Dom.glyph('bi-info-circle'));
            inf.addEventListener('click', function () { window.TorrentInfo.open(r.info_hash, r.name || null, { from: inf }); });
            acts.appendChild(inf);
        }
        if (r.info_hash && typeof r.bell === 'boolean') acts.appendChild(makeBell(r.info_hash, r.bell));
        if (r.info_hash && typeof starOn === 'boolean') acts.appendChild(makeStar(r.info_hash, starOn));
    }

    function torrentRow(r, opts) {
        var row = el('div', { className: 'pf-row' });
        var main = el('div', { className: 'pf-main' });
        if (r.name) {
            main.appendChild(el('span', { className: 'pf-name', title: r.name, text: r.name }));
        } else {
            main.appendChild(noName(r, 'pf-name pf-gone'));
        }
        if (r.banned && !opts.statusBadges) main.appendChild(el('span', { className: 'pf-badge pf-badge-bad', text: t.key('js.fav.blocked') }));
        if (r.rep && window.RepChip) {
            var rc = window.RepChip(r.rep);
            if (rc) main.appendChild(rc);
        }
        if (r.thumb && window.ThumbSlider) {
            var thumbBox = el('div', { className: 'pf-thumb' });
            if (window.ThumbSlider.mount(thumbBox, r.thumb)) row.insertBefore(thumbBox, row.firstChild);
        }
        if (opts.statusBadges && r.status) {
            main.appendChild(el('span', { className: 'pf-badge pf-st-' + r.status, text: t.key('js.fav.status_' + r.status) }));
            if (r.banned && r.info_hash) main.appendChild(el('a', { className: 'pf-why', href: BASE + '?action=status&hash=' + r.info_hash + '#block-check-form', text: t.key('js.fav.blocked_why') }));
        }
        if (opts.statusBadges && r.content_status && r.content_status !== 'none') {
            main.appendChild(el('span', { className: 'pf-badge pf-badge-muted', text: t.key('js.fav.content_' + r.content_status) }));
        }
        if (r.facts && window.FactChips) {
            var chips = window.FactChips.render(r.facts, null, null);
            if (chips) main.appendChild(chips);
        }
        row.appendChild(main);

        var meta = el('div', { className: 'pf-meta' });
        meta.appendChild(el('span', { text: fmtBytes(r.total_size) }));
        var known = function (n) { return n !== null && n !== undefined && n !== ''; };
        var sl = el('span', { className: 'pf-sl' });
        if (!known(r.seeders)) {
            sl.textContent = '—';
        } else {
            var big = Number(r.seeders) >= 1e6 || (known(r.leechers) && Number(r.leechers) >= 1e6);
            sl.append(el('span', { className: 'pf-n', text: t.num(r.seeders, 'compact') }), '\u00a0/ ',
                      el('span', { className: 'pf-n', text: known(r.leechers) ? t.num(r.leechers, 'compact') : '—' }));
            if (big) sl.title = t.key('js.fav.sl_exact', { s: t.num(r.seeders), l: known(r.leechers) ? t.num(r.leechers) : '—' });
        }
        meta.appendChild(sl);
        if (r.info_hash) {
            var full = String(r.info_hash);
            var hs = el('span', { className: 'pf-hash pf-hash-copy', title: t.key('js.fav.hash_copy_title'), role: 'button', tabindex: '0' },
                        el('span', { className: 'pf-hash-text' }, [full.slice(0, 12), el('span', { className: 'pf-hash-more', text: full.slice(12, 16) }), '…']));
            var copyHash = function (e) {
                e.preventDefault(); e.stopPropagation();
                window.ShareLink(hs, full, t.key('js.fav.hash_copy_title'), function () {
                    hs.classList.add('is-copied');
                    setTimeout(function () { hs.classList.remove('is-copied'); }, 1500);
                    window.pubTip(hs, t.key('js.common.copied'));
                });
            };
            hs.addEventListener('click', copyHash);
            hs.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') copyHash(e); });
            meta.appendChild(hs);
        }
        row.appendChild(meta);

        var acts = el('div', { className: 'pf-acts' });
        addMagnetInfo(acts, r, opts.trackers, opts.star ? true : r.fav);
        if (opts.visibility && !r.banned) {
            var v = el('button', { type: 'button', className: 'pf-vis pf-vis-row' + (r.public ? ' pf-vis-on' : ''),
                                   dataset: { visHash: r.info_hash } },
                       [el('span', { className: 'pf-vis-t pf-vis-t-on', text: t.key('js.fav.public_on') }),
                        el('span', { className: 'pf-vis-t pf-vis-t-off', text: t.key('js.fav.public_off') })]);
            v.setAttribute('aria-pressed', r.public ? 'true' : 'false');
            acts.appendChild(v);
        }
        row.appendChild(acts);
        return row;
    }

    function canSearchFiles() {
        var o = document.getElementById('info-overlay');
        return !!o && o.dataset.canFiles === '1';
    }

    function fileCheck() {
        if (!canSearchFiles()) return null;
        var lab = el('label', { className: 'search-check', title: t.key('js.fav.files_title') });
        var cb = el('input', { type: 'checkbox' });
        cb.checked = true;
        lab.appendChild(cb);
        lab.appendChild(el('span', { className: 'search-check-box' }));
        lab.appendChild(el('span', { text: t.key('js.fav.files') }));
        return { label: lab, box: cb };
    }

    function searchKey(input, options) {
        var s = input ? String(input.value || '').trim() : '';
        if (s === '') return '';
        return JSON.stringify([s].concat((options || []).map(function (o) { return !!(o && o.checked); })));
    }

    function renderPagerInto(box, page, pages, go) {
        box.textContent = '';
        if (pages <= 1) return;
        var mk = function (label, target, disabled) {
            var b = el('button', { type: 'button', text: label });
            b.disabled = !!disabled;
            b.addEventListener('click', function () { go(target); });
            return b;
        };
        box.appendChild(mk(t.key('js.common.pg_prev'), page - 1, page <= 1));
        box.appendChild(el('span', { className: 'pg-total', text: t.key('js.app.page_of', { page: page, pages: pages }) }));
        box.appendChild(mk(t.key('js.common.pg_next'), page + 1, page >= pages));
    }

    function listSection(cfg) {
        var listEl = document.getElementById(cfg.list);
        if (!listEl) return null;
        var pagerEl = document.getElementById(cfg.pager);
        var totalEl = document.getElementById(cfg.total);
        var searchEl = document.getElementById(cfg.search);
        var sortEl = document.getElementById(cfg.sort);
        var statusEl = cfg.status ? document.getElementById(cfg.status) : null;
        var filesEl = cfg.files ? document.getElementById(cfg.files) : null;
        var page = 1, timer = 0, asked = null, seq = 0;

        async function load(p) {
            var mine = ++seq;
            page = p || 1;
            asked = searchKey(searchEl, [filesEl]);
            listEl.textContent = '';
            listEl.appendChild(el('div', { className: 'pf-loading', text: t.key('js.common.loading') }));
            var qs = cfg.endpoint + '&page=' + page + '&per_page=25';
            if (cfg.user) qs += '&user=' + encodeURIComponent(cfg.user);
            if (searchEl && searchEl.value.trim()) qs += '&search=' + encodeURIComponent(searchEl.value.trim());
            if (sortEl && sortEl.value) qs += '&sort=' + encodeURIComponent(sortEl.value);
            if (statusEl && statusEl.value) qs += '&status=' + encodeURIComponent(statusEl.value);
            if (filesEl) qs += '&files=' + (filesEl.checked ? '1' : '0');
            var j = await get(qs);
            if (mine !== seq) return;
            listEl.textContent = '';
            if (!j.success) {
                listEl.appendChild(loadFailed(j));
                if (totalEl) totalEl.textContent = '';
                if (pagerEl) pagerEl.textContent = '';
                return;
            }
            page = j.page;
            if (!j.rows.length) {
                var narrowed = (searchEl && searchEl.value.trim()) || (statusEl && statusEl.value);
                listEl.appendChild(narrowed ? window.nothingFound(searchEl, function () { if (statusEl) statusEl.value = ''; load(1); })
                                            : el('div', { className: 'pf-empty', text: cfg.emptyText || t.key('js.fav.nothing') }));
            }
            j.rows.forEach(function (r) { listEl.appendChild(torrentRow(r, cfg)); });
            if (totalEl) totalEl.textContent = j.total ? t.key('js.app.results_many', { n: t.num(j.total) }) : '';
            if (pagerEl) renderPagerInto(pagerEl, j.page, j.pages, load);
            if (typeof cfg.onLoad === 'function') cfg.onLoad(j);
        }

        var reload = function () { clearTimeout(timer); timer = setTimeout(function () { load(1); }, 350); };
        if (searchEl) searchEl.addEventListener('input', reload);
        if (sortEl) sortEl.addEventListener('change', function () { load(1); });
        if (statusEl) statusEl.addEventListener('change', function () { load(1); });
        if (filesEl) filesEl.addEventListener('change', function () {
            if (searchKey(searchEl, [filesEl]) === asked) return;
            clearTimeout(timer);
            load(1);
        });
        if (cfg.reloadOnChange) document.addEventListener('favourites:changed', function () { App.whenOpened(listEl, function () { load(page); }); });
        App.whenOpened(listEl, function () { load(1); });
        return { reload: function () { load(page); } };
    }

    function sayNear(node, text) {
        if (!node || !node.parentNode) return;
        var old = node.parentNode.querySelector('.pf-vis-msg');
        if (old) old.remove();
        var m = el('span', { className: 'pf-vis-msg text-muted', text: text });
        node.parentNode.insertBefore(m, node.nextSibling);
        setTimeout(function () { if (m.parentNode) m.remove(); }, 4000);
    }

    document.addEventListener('click', async function (e) {
        var b = e.target.closest ? e.target.closest('.pf-vis') : null;
        if (!b || b.disabled) return;
        var want = b.getAttribute('aria-pressed') !== 'true';
        b.disabled = true;
        var r = await post('user_uploads', { op: 'visibility', hash: b.dataset.visHash, value: want ? 1 : 0 });
        b.disabled = false;
        if (!r || !r.success) {
            sayNear(b, t.key('js.fav.failed'));
            return;
        }
        b.setAttribute('aria-pressed', want ? 'true' : 'false');
        b.classList.toggle('pf-vis-on', want);
        if (!b.classList.contains('pf-vis-row')) b.textContent = want ? t.key('js.fav.public_on') : t.key('js.fav.public_off');
    });

    function announceFrom(elm) {
        if (!elm) return [];
        return [elm.dataset.announce, elm.dataset.announceHttps]
            .concat(String(elm.dataset.announceExtra || '').split(/\s+/))
            .filter(Boolean);
    }

    function trackersFrom(elm) {
        if (!elm) return null;
        return elm.dataset.magnet === '1' ? announceFrom(elm) : null;
    }

    function initProfile() {
        var root = document.getElementById('profile-body');
        if (!root) return;
        var trackers = announceFrom(root);
        var user = root.dataset.user;
        var mine = root.dataset.self === '1';
        if (root.dataset.fav === '1') {
            listSection({
                endpoint: 'user_favourites', user: user, list: 'pf-fav-list', pager: 'pf-fav-pager',
                total: 'pf-fav-total', search: 'pf-fav-search', sort: 'pf-fav-sort', files: 'pf-fav-files',
                trackers: root.dataset.magnet === '1' ? trackers : null,
                star: mine, reloadOnChange: mine,
            });
        }
        if (root.dataset.uploads === '1') {
            listSection({
                endpoint: 'user_uploads', user: user, list: 'pf-up-list', pager: 'pf-up-pager',
                total: 'pf-up-total', search: 'pf-up-search', sort: 'pf-up-sort', status: 'pf-up-status',
                trackers: root.dataset.magnet === '1' ? trackers : null,
                statusBadges: true, visibility: mine && root.dataset.mayPublish === '1',
            });
        }
    }

    function initAccountTabs() {
        var host = document.getElementById('account-fav');
        if (host) listSection({
            endpoint: 'user_favourites', list: 'af-list', pager: 'af-pager', total: 'af-total',
            search: 'af-search', sort: 'af-sort', files: 'af-files',
            trackers: trackersFrom(host),
            star: true, reloadOnChange: true,
            emptyText: host.dataset.emptyText || '',
        });
        var up = document.getElementById('account-uploads');
        if (up) {
            listSection({
                endpoint: 'user_uploads', list: 'au-list', pager: 'au-pager', total: 'au-total',
                search: 'au-search', sort: 'au-sort', status: 'au-status',
                trackers: trackersFrom(up),
                statusBadges: true, visibility: up.dataset.mayPublish === '1',
                emptyText: up.dataset.emptyText || '',
            });
        }
    }

    function starsReadOnly(value) {
        var n = Math.max(0, Math.min(5, Math.round(Number(value) * 2) / 2));
        var wrap = el('span', { className: 'stars pv-stars', role: 'img',
                                'aria-label': t.key('js.votes.stars_aria', { n: t.dec(n, 1, true) }) });
        for (var i = 0; i < 5; i++) {
            var full = n >= i + 1, half = !full && n >= i + 0.5;
            wrap.appendChild(el('span', { className: 'star' + (full ? ' star-full' : half ? ' star-half' : ''), 'aria-hidden': 'true' }, [
                el('span', { className: 'star-layer star-back' }, Dom.glyph('bi-star-fill')),
                el('span', { className: 'star-layer star-front' }, Dom.glyph('bi-star-fill')),
            ]));
        }
        return wrap;
    }

    function thumbFor(vote) {
        var up = vote > 0, word = t.key(up ? 'js.votes.up' : 'js.votes.down');
        return el('span', { className: 'pv-thumb ' + (up ? 'pv-thumb-up' : 'pv-thumb-down'), role: 'img', 'aria-label': word, title: word },
                  Dom.glyph(up ? 'bi-hand-thumbs-up-fill' : 'bi-hand-thumbs-down-fill'));
    }

    document.addEventListener('DOMContentLoaded', function () {
        initProfile();
        initAccountTabs();
    });

    window.Favourites = { makeStar: makeStar, makeBell: makeBell };

    window.pagerInto = renderPagerInto;

    Object.assign(App, { fileCheck, post, why, get, listFailed, magnetFor, searchKey, loadFailed, torrentRow, renderPagerInto, viaLayer, layerWaiting, trackersFrom, noName, addMagnetInfo, fmtBytes, starsReadOnly, thumbFor });
})();
