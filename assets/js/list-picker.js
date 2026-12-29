(function () {
    'use strict';
    var el = Dom.el;
    const App = window.App;
    const { post, why, renderPagerInto, get, loadFailed, viaLayer, layerWaiting } = App;

    function initListPicker() {
        var box = document.getElementById('lp-overlay');
        if (!box) return;
        var body = document.getElementById('lp-body');
        var msg = document.getElementById('lp-msg');
        var pager = document.getElementById('lp-pager');
        var go = document.getElementById('lp-new-go');
        var nameIn = document.getElementById('lp-new-name');
        var hash = null;
        var all = [], page = 1, PER = 8, seq = 0;

        var layer = App.escLayer(box, close);
        function close() { box.hidden = true; layer.off(); seq++; }
        closeOnBackdrop(box, close);
        var x = document.getElementById('lp-close');
        if (x) x.addEventListener('click', close);

        function query() { return nameIn ? nameIn.value.trim() : ''; }

        function rowFor(l) {
            var label = el('label', { className: 'search-check lp-row' });
            var cb = el('input', { type: 'checkbox' });
            cb.checked = !!l.has;
            label.appendChild(cb);
            label.appendChild(el('span', { className: 'search-check-box' }));
            label.appendChild(el('span', { className: 'lp-name', text: l.name }));
            label.appendChild(el('span', { className: 'text-muted lp-count',
                text: t.key(l.items === 1 ? 'js.lists.count_one' : 'js.lists.count_many', { n: l.items }) }));
            cb.addEventListener('change', async function () {
                cb.disabled = true;
                var r = await post('user_list_items', { op: cb.checked ? 'add' : 'remove', list: l.id, magnet: hash });
                cb.disabled = false;
                if (!r.success) {
                    cb.checked = !cb.checked;
                    msg.textContent = why(r);
                    return;
                }
                l.has = cb.checked;
                msg.textContent = cb.checked ? t.key('js.lists.added') : t.key('js.lists.removed');
                if (typeof r.items === 'number') {
                    l.items = r.items;
                    var c = label.querySelector('.lp-count');
                    if (c) c.textContent = t.key(r.items === 1 ? 'js.lists.count_one' : 'js.lists.count_many', { n: r.items });
                }
            });
            return label;
        }

        function render() {
            var q = query().toLowerCase();
            var rows = !q ? all : all.filter(function (l) { return l.name.toLowerCase().indexOf(q) !== -1; });
            var pages = Math.max(1, Math.ceil(rows.length / PER));
            if (page > pages) page = pages;

            if (go) {
                go.hidden = !q || all.some(function (l) { return l.name.toLowerCase() === q; });
                go.textContent = t.key('js.lists.new_named', { name: query().length > 24 ? query().slice(0, 24) + '…' : query() });
            }

            body.textContent = '';
            if (!all.length) {
                body.appendChild(el('div', { className: 'pf-empty', text: t.key('js.lists.none_yet') }));
            } else if (!rows.length) {
                body.appendChild(el('div', { className: 'pf-empty', text: t.key('js.lists.no_match') }));
            } else {
                rows.slice((page - 1) * PER, page * PER).forEach(function (l) { body.appendChild(rowFor(l)); });
            }
            renderPagerInto(pager, page, pages, function (p) { page = p; render(); });
        }

        async function load() {
            body.textContent = '';
            if (pager) pager.textContent = '';
            body.appendChild(el('div', { className: 'pf-loading', text: t.key('js.common.loading') }));
            var mine = ++seq;
            var j = await get('user_lists&hash=' + encodeURIComponent(hash));
            if (mine !== seq) return;
            if (!j.success) { body.replaceChildren(loadFailed(j)); return; }
            all = j.lists || [];
            page = 1;
            render();
        }

        if (go && nameIn) {
            var mk = async function () {
                if (go.disabled) return;
                var v = query();
                if (!v) { nameIn.focus(); return; }
                go.disabled = true;
                var r = await viaLayer(function (extra) { return post('user_lists', Object.assign({ op: 'create', name: v }, extra || {})); },
                                       go, function (m) { msg.textContent = m || ''; });
                if (layerWaiting(go)) return;
                if (r.success) {
                    var added = await post('user_list_items', { op: 'add', list: r.id, magnet: hash });
                    msg.textContent = added.success ? t.key('js.lists.added') : t.key('js.lists.made_not_added', { why: why(added) });
                    nameIn.value = '';
                    go.disabled = false;
                    await load();
                    return;
                }
                msg.textContent = why(r);
                go.disabled = false;
            };
            go.addEventListener('click', mk);
            nameIn.addEventListener('input', function () { page = 1; render(); });
            nameIn.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter') return;
                e.preventDefault();
                if (!go.hidden && !body.querySelector('.lp-row')) mk();
            });
        }

        window.openListPicker = function (h) {
            hash = h;
            msg.textContent = '';
            if (nameIn) nameIn.value = '';
            box.hidden = false;
            layer.on();
            load();
            if (nameIn) nameIn.focus();
        };
    }

    function makeListButton(hash) {
        var o = document.getElementById('info-overlay');
        if (!o || o.dataset.lists !== '1') return null;
        var b = el('button', { type: 'button', className: 'search-share lp-open ic-btn', 'aria-label': t.key('js.lists.pick_title'), dataset: { tip: t.key('js.lists.pick_title') } },
                   Dom.glyph('bi-plus-lg'));
        b.addEventListener('click', function () { window.openListPicker(hash); });
        return b;
    }

    document.addEventListener('DOMContentLoaded', function () {
        initListPicker();
    });

    window.Lists = { makeAddButton: makeListButton };
})();
