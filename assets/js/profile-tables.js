(function () {
    'use strict';
    var el = Dom.el;
    const App = window.App;
    const { trackersFrom, noName, addMagnetInfo, renderPagerInto, searchKey, get, fmtBytes, starsReadOnly, thumbFor } = App;

    document.addEventListener('langswap', function relabelCells() {
        document.querySelectorAll('table.pv-table').forEach(function (table) {
            var heads = table.tHead ? table.tHead.rows[0] : null;
            if (!heads) return;
            Array.prototype.forEach.call(table.querySelectorAll('tbody td[data-label]'), function (td) {
                var th = heads.cells[td.cellIndex];
                if (!th || !th.hasAttribute('data-col')) return;
                var b = th.querySelector('.pv-sort');
                td.setAttribute('data-label', String((b || th).textContent || '').replace(/\s+/g, ' ').trim());
            });
        });
    });

    function profileTable(cfg) {
        var root = document.getElementById(cfg.root);
        if (!root) return;
        var at = function (id) { return document.getElementById(cfg.prefix + '-' + id); };
        var table = at('table'), body = at('body');
        if (!table || !body) return;
        var search = at('search'), files = at('files'), totalEl = at('total'), msg = at('msg'), wrap = at('wrap'), pager = at('pager');
        var kind = cfg.kind(root), idle = kind.idle || {}, ctl = {};
        Object.keys(idle).forEach(function (k) { ctl[k] = at(k.replace('_', '-')); });
        var mine = root.dataset.self === '1', user = root.dataset.user || '', trackers = trackersFrom(root);
        var heads = Array.prototype.slice.call(table.querySelectorAll('.pv-sort'));
        var sort = 'date', dir = 'desc', page = 1, seq = 0, timer = 0, last = null, asked = null;

        function query(p) {
            var q = cfg.endpoint + '&page=' + p + '&per_page=25&sort=' + sort + '&dir=' + dir;
            if (user) q += '&user=' + encodeURIComponent(user);
            var s = search ? search.value.trim() : '';
            if (s) q += '&search=' + encodeURIComponent(s);
            if (files) q += '&files=' + (files.checked ? '1' : '0');
            Object.keys(ctl).forEach(function (k) { if (ctl[k]) q += '&' + k + '=' + encodeURIComponent(String(ctl[k].value).trim() || idle[k]); });
            return q;
        }

        function sync(pr) {
            Object.keys(ctl).forEach(function (k) {
                var c = ctl[k];
                if (!c || !pr || pr[k] === undefined || c === document.activeElement) return;
                if (String(c.value) !== String(pr[k])) c.value = String(pr[k]);
            });
        }

        function paintSort() {
            heads.forEach(function (b) {
                var on = b.dataset.sort === sort;
                var icon = b.querySelector('.search-sort-icon');
                if (icon) icon.className = on ? (dir === 'asc' ? 'bi bi-arrow-up search-sort-icon active' : 'bi bi-arrow-down search-sort-icon active')
                                              : 'bi bi-arrow-down-up search-sort-icon';
                b.classList.toggle('active', on);
                var th = b.closest('th');
                if (th) th.setAttribute('aria-sort', on ? (dir === 'asc' ? 'ascending' : 'descending') : 'none');
            });
        }

        function labels() {
            var out = {};
            table.querySelectorAll('thead th[data-col]').forEach(function (th) {
                out[th.dataset.col] = String((th.querySelector('.pv-sort') || th).textContent || '').replace(/\s+/g, ' ').trim();
            });
            return out;
        }

        function say(text) {
            wrap.hidden = true;
            msg.textContent = text;
            msg.hidden = false;
        }

        function rowFor(r, lab) {
            var cell = function (col, value, cls) {
                var v = (typeof value === 'string' || t.isKey(value)) ? el('span', { className: 'pv-v', text: value }) : value;
                return el('td', { className: 'pv-cell ' + (cls || 'pv-' + col), 'data-label': lab[col] || null }, v);
            };
            var title = [r.name ? el('span', { className: 'pv-title', title: r.name, text: r.name }) : noName(r, 'pf-gone'),
                         r.banned ? el('span', { className: 'pf-badge pf-badge-bad', text: t.key('js.fav.blocked') }) : null];
            var acts = el('div', { className: 'pf-acts pv-acts-in' });
            addMagnetInfo(acts, r, trackers, r.fav);
            return el('tr', null, kind.cells(r, cell, title, last).concat(el('td', { className: 'pv-cell pv-acts' }, acts)));
        }

        function render() {
            paintSort();
            totalEl.textContent = last.total ? t.key(cfg.total, { n: t.num(Number(last.total)) }) : '';
            body.textContent = '';
            pager.textContent = '';
            if (!last.rows.length) { say(kind.none(last.params || {}, mine)); return; }
            var lab = labels();
            last.rows.forEach(function (r) { body.appendChild(rowFor(r, lab)); });
            msg.hidden = true;
            wrap.hidden = false;
            renderPagerInto(pager, last.page, last.pages, load);
        }

        async function load(p) {
            var mySeq = ++seq;
            page = p || 1;
            asked = searchKey(search, [files]);
            if (last) table.classList.add('search-loading');
            var j = await get(query(page));
            if (mySeq !== seq) return;
            table.classList.remove('search-loading');
            if (!j.success) {
                last = null;
                totalEl.textContent = '';
                pager.textContent = '';
                say(window.siteErrorText(j, 'js.fav.load_failed'));
                return;
            }
            last = j;
            page = j.page;
            sync(j.params);
            render();
        }
        var soon = function (ms) { return function () { clearTimeout(timer); timer = setTimeout(function () { load(1); }, ms); }; };

        heads.forEach(function (b) {
            b.addEventListener('click', function () {
                var key = b.dataset.sort;
                if (key === sort) dir = dir === 'asc' ? 'desc' : 'asc';
                else { sort = key; dir = key === 'name' ? 'asc' : 'desc'; }
                paintSort();
                load(1);
            });
        });
        if (search) search.addEventListener('input', soon(350));
        if (files) files.addEventListener('change', function () {
            if (searchKey(search, [files]) === asked) return;
            clearTimeout(timer);
            load(1);
        });
        Object.keys(ctl).forEach(function (k) {
            var c = ctl[k];
            if (!c) return;
            if (c.tagName === 'SELECT') c.addEventListener('change', function () { load(1); });
            else c.addEventListener('input', soon(400));
        });
        if (cfg.again) document.addEventListener(cfg.again, function () { App.whenOpened(table, function () { load(page); }); });
        App.whenOpened(table, function () { load(1); });
    }

    function votesKind(root) {
        var stars = root.dataset.mode === 'stars';
        var score = function (r, cell, min) {
            if (!r.score_shown) {
                var none = cell('score', '—');
                none.classList.add('text-muted');
                none.title = t.key(stars ? 'js.votes.too_few_stars' : 'js.votes.too_few_thumbs', { n: r.votes_count, min: min });
                return none;
            }
            var said = stars ? t.dec(r.score_x100 / 100, 1) : Math.round(r.score_x100 / 100);
            var c = stars ? cell('score', [said, ' ', Dom.glyph('bi-star-fill')]) : cell('score', [said + '%']);
            c.classList.add(stars ? 'search-rep-stars' : said >= 50 ? 'search-rep-up' : 'search-rep-down');
            c.title = stars ? t.key('js.votes.avg_title', { stars: said, n: r.votes_count }) : t.key('js.votes.score_title', { pct: said, up: r.votes_up, down: r.votes_down });
            return c;
        };
        return {
            idle: stars ? { own_min: '1', own_max: '10', avg_min: '0', avg_max: '500' } : { vote: 'all', min_votes: '0' },
            none: function (pr, mine) {
                var narrowed = pr.search || (stars ? pr.own_min > 1 || pr.own_max < 10 || pr.avg_min > 0 || pr.avg_max < 500 : pr.vote !== 'all' || pr.min_votes > 0);
                return t.key(narrowed ? 'js.votes.none_match' : !mine ? 'js.fav.nothing' : stars ? 'js.votes.none_own_stars' : 'js.votes.none_own_thumbs');
            },
            cells: function (r, cell, title, j) {
                var when = cell('date', r.voted_at ? String(r.voted_at).slice(0, 10) : '—');
                if (r.voted_full) when.title = r.voted_full;
                return [el('td', { className: 'pv-cell pv-name' }, title), cell('size', fmtBytes(r.total_size)),
                    cell('sl', r.seeders === null || r.seeders === undefined ? '—'
                        : el('span', { className: 'pv-v', title: t.key('js.fav.sl_exact', { s: t.num(r.seeders), l: t.num(r.leechers) }) }, [t.num(r.seeders, 'compact'), ' / ', t.num(r.leechers, 'compact')])),
                    cell('own', stars ? starsReadOnly(r.own_vote / 2) : thumbFor(r.own_vote)), score(r, cell, j.min_votes), cell('votes', t.num(Number(r.votes_count || 0))), when];
            },
        };
    }

    function descsKind() {
        var role = function (r) {
            if (r.role === 'author') return t.key('js.descs.role_author');
            if (r.role === 'coauthor') return t.key('js.descs.role_coauthor', { pct: r.share });
            return t.key(r.role === 'edit' ? 'js.descs.role_edit' : 'js.descs.role_rewrite');
        };
        return {
            none: function (pr, mine) { return t.key(pr.search ? 'js.descs.none_match' : mine ? 'js.descs.none_own' : 'js.fav.nothing'); },
            cells: function (r, cell, title) {
                var ex = r.excerpt ? r.excerpt : (r.source_url ? t.key('js.descs.excerpt_source', { url: r.source_url }) : '');
                var state = r.status && r.status !== 'published' ? el('span', { className: 'pf-badge pd-st pd-st-' + r.status, text: t.key('js.descs.st_' + r.status) }) : null;
                var when = cell('date', r.at ? String(r.at).slice(0, 10) : '—', 'pv-date pd-date');
                if (r.at_full) when.title = r.at_full;
                return [el('td', { className: 'pv-cell pv-name pd-name' }, [el('div', { className: 'pd-head' }, title.concat(state)),
                    ex ? el('div', { className: 'pd-excerpt text-muted', title: ex, text: ex }) : null]), cell('role', role(r), 'pd-role'), when];
            },
        };
    }

    function initVotes() { profileTable({ root: 'votes-section', prefix: 'pv', endpoint: 'user_votes', total: 'js.votes.total', kind: votesKind, again: 'rating:changed' }); }
    function initDescs() { profileTable({ root: 'descs-section', prefix: 'pd', endpoint: 'user_descriptions', total: 'js.descs.total', kind: descsKind }); }

    document.addEventListener('DOMContentLoaded', function () {
        initVotes();
        initDescs();
    });
})();
