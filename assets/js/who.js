(function () {
    'use strict';
    var BASE = (typeof APP_BASE === 'string') ? APP_BASE : '';
    var el = Dom.el;
    const App = window.App;
    const { starsReadOnly, thumbFor, get } = App;

    function initWho() {
        var box = document.getElementById('who-overlay');
        if (!box) return;
        var PER = 20;
        var secs = Array.prototype.slice.call(box.querySelectorAll('.who-sec[data-sec]')).map(function (root) {
            var name = root.dataset.sec;
            return {
                name: name, root: root, mode: root.dataset.mode === 'stars' ? 'stars' : 'thumbs',
                body: document.getElementById('who-' + name + '-body'), count: document.getElementById('who-' + name + '-count'),
                search: document.getElementById('who-' + name + '-search'), more: document.getElementById('who-' + name + '-more'),
                rows: [], total: 0, page: 0, q: '', seq: 0, state: 'idle', many: false, timer: 0,
            };
        }).filter(function (s) { return s.body && s.count && s.more; });
        var hash = null, returnTo = null;
        var layer = App.escLayer(box, close);

        function close() {
            box.hidden = true;
            layer.off();
            secs.forEach(function (s) { clearTimeout(s.timer); s.seq++; });
            if (returnTo && returnTo.isConnected) { try { returnTo.focus(); } catch (e) { } }
            returnTo = null;
        }
        closeOnBackdrop(box, close);
        var x = document.getElementById('who-close');
        if (x) x.addEventListener('click', close);

        var num = function (n) { return t.num(Number(n)); };
        var face = function (name, address) {
            return window.userAvatarImg({ username: name, avatar: String(address || '') }, 20, 'avatar who-av');
        };

        function personChip(s, r) {
            var a = el('a', { className: 'who-name' + (s.name === 'votes' ? ' who-voter' : ''),
                              href: BASE + '?action=u&name=' + encodeURIComponent(r.username) },
                       [face(r.username, r.avatar), el('span', { className: 'who-name-text', text: r.username })]);
            if (s.name === 'votes') a.appendChild(s.mode === 'stars' ? starsReadOnly(Number(r.vote) / 2) : thumbFor(Number(r.vote)));
            return a;
        }
        function listChip(r) {
            var a = el('a', { className: 'who-list',
                              href: BASE + '?action=u&name=' + encodeURIComponent(r.username) + '#list:' + encodeURIComponent(r.slug || '') });
            a.appendChild(el('span', { className: 'who-list-name', text: r.name }));
            var by = el('span', { className: 'who-list-by text-muted' });
            by.appendChild(window.userAvatarPhrase(t.key('js.lists.who_by', { user: window.userAvatarSlot(0) }), [[face(r.username, r.avatar), r.username]]));
            a.appendChild(by);
            return a;
        }
        function countText(s) {
            if (s.q !== '') return t.key('js.who.found', { n: num(s.total) });
            if (s.name === 'lists') return s.total === 1 ? t.key('js.who.lists_one') : t.key('js.who.lists_n', { n: num(s.total) });
            return s.total === 1 ? t.key('js.who.people_one') : t.key('js.who.people_n', { n: num(s.total) });
        }
        function emptyText(s) {
            if (s.q !== '') return t.key('js.who.no_match');
            if (s.name === 'fav') return t.key('js.who.fav_none');
            if (s.name === 'lists') return t.key('js.who.lists_none');
            return s.mode === 'stars' ? t.key('js.who.votes_none_stars') : t.key('js.who.votes_none_thumbs');
        }

        function draw(s) {
            s.body.textContent = '';
            var failed = s.state === 'error' || s.state === 'limited';
            if (s.rows.length) {
                var wrap = el('div', { className: 'who-names' + (s.name === 'lists' ? ' who-lists' : '') });
                s.rows.forEach(function (r) { wrap.appendChild(s.name === 'lists' ? listChip(r) : personChip(s, r)); });
                s.body.appendChild(wrap);
            } else if (s.state === 'loading') s.body.appendChild(el('div', { className: 'pf-loading who-msg', text: t.key('js.common.loading') }));
            else if (!failed) s.body.appendChild(el('div', { className: 'pf-empty who-msg', text: emptyText(s) }));
            if (failed) s.body.appendChild(el('div', { className: 'pf-empty who-msg', text: t.key(s.state === 'limited' ? 'js.who.rate_limited' : 'js.fav.load_failed') }));
            s.count.textContent = s.state === 'ok' || s.rows.length ? countText(s) : '';
            var left = s.total - s.rows.length;
            s.more.hidden = !(left > 0 || failed);
            s.more.disabled = s.state === 'loading';
            s.more.textContent = s.state === 'loading' ? t.key('js.common.loading') : failed ? t.key('js.common.try_again') : t.key('js.who.more', { n: num(Math.min(left, PER)) });
            if (s.search) s.search.hidden = !(s.many || s.q !== '' || s.search.value !== '');
        }

        async function load(s, append) {
            var mine = ++s.seq;
            var page = append ? s.page + 1 : 1;
            if (!append) { s.rows = []; s.total = 0; s.page = 0; }
            s.state = 'loading';
            draw(s);
            var qs = 'hash_who&section=' + s.name + '&hash=' + encodeURIComponent(hash) + '&page=' + page + '&per_page=' + PER;
            if (s.q !== '') qs += '&search=' + encodeURIComponent(s.q);
            var j = await get(qs);
            if (mine !== s.seq) return;
            if (j.error === 'not_found') { s.state = 'gone'; s.root.hidden = true; return; }
            if (j.error === 'rate_limit') { s.state = 'limited'; draw(s); return; }
            if (!j.success || !Array.isArray(j.rows)) { s.state = 'error'; draw(s); return; }
            if (s.name === 'votes' && (j.mode === 'stars' || j.mode === 'thumbs')) s.mode = j.mode;
            s.rows = append ? s.rows.concat(j.rows) : j.rows.slice();
            s.total = Number(j.total) || 0;
            s.page = Number(j.page) || page;
            if (s.q === '' && s.total > PER) s.many = true;
            s.state = 'ok';
            draw(s);
        }

        secs.forEach(function (s) {
            s.more.addEventListener('click', function () { if (s.state !== 'loading') load(s, s.rows.length > 0); });
            if (!s.search) return;
            s.search.addEventListener('input', function () {
                clearTimeout(s.timer);
                s.timer = setTimeout(function () { s.q = s.search.value.trim(); load(s, false); }, 350);
            });
            s.search.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' || e.isComposing) return;
                e.preventDefault();
                clearTimeout(s.timer);
                s.q = s.search.value.trim();
                load(s, false);
            });
        });
        document.addEventListener('langswap', function () { if (!box.hidden) secs.forEach(draw); });
        document.addEventListener('rating:changed', function (e) {
            var d = e && e.detail;
            if (box.hidden || !d || d.hash !== hash) return;
            secs.forEach(function (s) { if (s.name === 'votes' && s.state !== 'gone') load(s, false); });
        });

        window.openWhoFavourited = function (h) {
            hash = h;
            returnTo = document.activeElement;
            secs.forEach(function (s) {
                clearTimeout(s.timer);
                s.q = ''; s.many = false; s.root.hidden = false;
                if (s.search) s.search.value = '';
            });
            box.hidden = false;
            layer.on();
            secs.forEach(function (s) { load(s, false); });
        };
    }

    document.addEventListener('DOMContentLoaded', function () {
        initWho();
    });
})();
