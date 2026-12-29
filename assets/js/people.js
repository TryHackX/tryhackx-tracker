(function () {
    'use strict';
    var BASE = (typeof APP_BASE === 'string') ? APP_BASE : '';
    var el = Dom.el;
    const App = window.App;

    function peopleFailed(r) {
        if (r && r.error === 'login_required') return;
        window.siteToast({ text: r && r.error === 'rate_limit' ? 'js.people.rate_limited' : 'js.fav.failed', key: 'people-failed' });
    }

    function face(name, address, size, cls) {
        return window.userAvatarImg({ username: name, avatar: String(address || '') }, size, 'avatar ' + cls);
    }

    function initPeople() {
        var root = document.getElementById('account-people');
        if (!root) return;
        var tabs = document.getElementById('pe-tabs');
        var listEl = document.getElementById('pe-list');
        var searchEl = document.getElementById('pe-search');
        var view = 'friends', timer = 0;

        function counts(c) {
            var head = document.getElementById('pe-incoming');
            if (head) { head.textContent = c.incoming ? String(c.incoming) : ''; head.hidden = !c.incoming; }
            if (!tabs) return;
            tabs.querySelectorAll('.rt-tab').forEach(function (b) {
                var n = c[b.dataset.view];
                var badge = b.querySelector('.pe-count');
                if (!badge) { badge = el('span', { className: 'pe-count' }); b.appendChild(badge); }
                badge.textContent = n ? ' ' + n : '';
            });
        }

        var loadSeq = 0;
        async function load() {
            listEl.textContent = '';
            listEl.appendChild(el('div', { className: 'pf-loading', text: t.key('js.common.loading') }));
            var forView = view, my = ++loadSeq;
            var qs = 'user_people&view=' + forView;
            if (searchEl && searchEl.value.trim()) qs += '&search=' + encodeURIComponent(searchEl.value.trim());
            var j = await getJson(qs);
            if (my !== loadSeq || forView !== view) return;
            listEl.textContent = '';
            if (!j || !j.success) listEl.appendChild(el('div', { className: 'pf-empty', text: t.key('js.fav.load_failed') }));
            else {
                counts(j.counts || {});
                if (!j.rows.length) listEl.appendChild(searchEl && searchEl.value.trim() ? window.nothingFound(searchEl, load) : el('div', { className: 'pf-empty', text: t.key('js.people.empty_' + forView) }));
                j.rows.forEach(function (p) { listEl.appendChild(personRow(p, forView, load, !!j.may_message)); });
            }
        }

        function personRow(p, kind, reload, mayMessage) {
            var row = el('div', { className: 'pf-row pe-row' });
            row.id = 'pe-row-' + p.username;
            var main = el('div', { className: 'pf-main' });
            var pic = face(p.username, p.avatar, 32, 'pe-av');
            if (pic) main.appendChild(pic);
            main.appendChild(el('a', { className: 'pf-name', href: BASE + '?action=u&name=' + encodeURIComponent(p.username), text: p.username }));
            if (p.since) main.appendChild(el('span', { className: 'text-muted pe-since', text: p.since_time }));
            if (kind === 'blocks' && p.hide_profile) main.appendChild(el('span', { className: 'pf-badge', text: t.key('js.people.hidden') }));
            if (p.suspended) main.appendChild(el('span', { className: 'pf-badge', text: t.key('js.pm.suspended') }));
            row.appendChild(main);
            var acts = el('div', { className: 'pf-acts' });
            var act = function (label, op, extra, ask) {
                var b = el('button', { type: 'button', className: 'btn btn-small ' + (ask ? 'btn-danger-soft' : 'btn-secondary'), text: label });
                var go = async function () {
                    b.disabled = true;
                    var body = { op: op, user: p.username };
                    if (extra) Object.keys(extra).forEach(function (k) { body[k] = extra[k]; });
                    var r = await postJson('user_people', body);
                    b.disabled = false;
                    if (r && r.success) { reload(); return; }
                    peopleFailed(r);
                    return false;
                };
                b.addEventListener('click', function () {
                    if (ask) window.askInPlace(b, ask, go, { host: row });
                    else go();
                });
                return b;
            };
            if (mayMessage && kind !== 'blocks') {
                var w = el('a', { className: 'btn btn-secondary btn-small',
                                  href: '#messages:' + encodeURIComponent(p.username),
                                  text: t.key('js.pm.message') });
                w.addEventListener('click', function () {
                    if (location.hash !== w.getAttribute('href')) return;
                    if (window.PM) window.PM.refresh(p.username);
                });
                acts.appendChild(w);
            }
            if (kind === 'incoming') { acts.appendChild(act(t.key('js.people.accept'), 'accept')); acts.appendChild(act(t.key('js.people.decline'), 'decline', null, t.key('js.people.decline_q'))); }
            if (kind === 'pending')  acts.appendChild(act(t.key('js.people.cancel'), 'unfollow'));
            if (kind === 'friends')  acts.appendChild(act(t.key('js.people.unfriend'), 'unfollow', null, t.key('js.people.unfriend_q')));
            if (kind === 'blocks') {
                acts.appendChild(act(p.hide_profile ? t.key('js.people.show_profile') : t.key('js.people.hide_profile'),
                                     'block_hide', { value: p.hide_profile ? 0 : 1 }));
                acts.appendChild(act(t.key('js.people.unblock'), 'unblock'));
            }
            row.appendChild(acts);
            return row;
        }

        if (tabs) {
            var choose = function (b) {
                view = b.dataset.view;
                tabs.querySelectorAll('.rt-tab').forEach(function (x) { x.classList.toggle('active', x === b); });
                paintPeople();
                listEl.setAttribute('aria-labelledby', b.id);
                load();
            };
            var paintPeople = window.tabRow(tabs, '.rt-tab', function (b) { return b.dataset.view === view; }, choose);
            tabs.addEventListener('click', function (e) { var b = e.target.closest('.rt-tab'); if (b) choose(b); });
        }
        if (searchEl) searchEl.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(load, 300); });
        App.whenOpened(root, load);
    }

    function initDirectory() {
        var dirSeq = 0;
        var root = document.getElementById('member-directory');
        if (!root) return;
        var listEl = document.getElementById('dir-list');
        var pager = document.getElementById('dir-pager');
        var totalEl = document.getElementById('dir-total');
        var searchEl = document.getElementById('dir-search');
        var sortEl = document.getElementById('dir-sort');
        var timer = 0;

        async function load(page) {
            listEl.textContent = '';
            listEl.appendChild(el('div', { className: 'pf-loading', text: t.key('js.common.loading') }));
            var qs = 'user_directory&page=' + (page || 1) + '&per_page=30';
            if (searchEl && searchEl.value.trim()) qs += '&search=' + encodeURIComponent(searchEl.value.trim());
            if (sortEl && sortEl.value) qs += '&sort=' + encodeURIComponent(sortEl.value);
            var my = ++dirSeq;
            var j = await getJson(qs);
            if (my !== dirSeq) return;
            listEl.textContent = '';
            if (pager) pager.textContent = '';
            if (totalEl) totalEl.textContent = j && j.total ? t.key('js.people.count', { n: t.num(j.total) }) : '';
            if (!j || !j.success) { listEl.appendChild(el('div', { className: 'pf-empty', text: t.key('js.fav.load_failed') })); return; }
            if (!j.rows.length) {
                listEl.appendChild(searchEl && searchEl.value.trim() ? window.nothingFound(searchEl, function () { load(1); }) : el('div', { className: 'pf-empty', text: t.key('js.people.dir_empty') }));
                return;
            }
            j.rows.forEach(function (p) {
                var row = el('div', { className: 'pf-row pe-row' });
                row.id = 'dir-row-' + p.username;
                var main = el('div', { className: 'pf-main' });
                var pic = face(p.username, p.avatar, 32, 'pe-av');
                if (pic) main.appendChild(pic);
                main.appendChild(el('a', { className: 'pf-name', href: BASE + '?action=u&name=' + encodeURIComponent(p.username), text: p.username }));
                main.appendChild(el('span', { className: 'text-muted pe-since', text: t.key('js.people.since', { date: p.since }) }));
                if (p.state !== 'none') main.appendChild(el('span', { className: 'pf-badge', text: t.key('js.people.state_' + p.state) }));
                if (p.self) main.appendChild(el('span', { className: 'pf-badge pf-badge-you', text: t.key('js.people.you') }));
                row.appendChild(main);
                var acts = el('div', { className: 'pf-acts' });
                if (j.may_message && !p.self) {
                    acts.appendChild(el('a', { className: 'btn btn-secondary btn-small',
                                               href: BASE + '?action=account#messages:' + encodeURIComponent(p.username),
                                               text: t.key('js.pm.message') }));
                }
                if (j.may_friend && p.state === 'none' && !p.self) {
                    var f = el('button', { type: 'button', className: 'btn btn-secondary btn-small', text: t.key('js.people.follow') });
                    f.addEventListener('click', async function () {
                        f.disabled = true;
                        var r = await postJson('user_people', { op: 'follow', user: p.username });
                        if (r && r.success) load(page);
                        else { f.disabled = false; peopleFailed(r); }
                    });
                    acts.appendChild(f);
                }
                row.appendChild(acts);
                listEl.appendChild(row);
            });
            if (pager) window.pagerInto(pager, j.page, j.pages, load);
        }
        if (searchEl) searchEl.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { load(1); }, 300); });
        if (sortEl) sortEl.addEventListener('change', function () { load(1); });
        App.whenOpened(root, function () { load(1); });
    }

    function initProfileActions() {
        var box = document.getElementById('profile-people');
        if (!box) return;
        var name = box.dataset.user;
        var state = box.dataset.state || 'none';
        var blocked = box.dataset.blocked === '1';

        function draw() {
            box.textContent = '';
            if (box.dataset.pm === '1') {
                var msg = el('a', { className: 'btn btn-secondary btn-small',
                                    href: BASE + '?action=account#messages:' + encodeURIComponent(name),
                                    text: t.key('js.pm.message') });
                box.appendChild(msg);
            }
            if (box.dataset.friends === '1' && !blocked) {
                var label = state === 'friends' ? 'unfriend' : state === 'following' ? 'cancel'
                          : state === 'follower' ? 'accept' : 'follow';
                var op = label === 'accept' ? 'accept' : (state === 'none' ? 'follow' : 'unfollow');
                var b = el('button', { type: 'button', className: 'btn btn-small ' + (label === 'unfriend' ? 'btn-danger-soft' : 'btn-secondary'),
                                       text: t.key('js.people.' + label) });
                var go = async function () {
                    b.disabled = true;
                    var r = await postJson('user_people', { op: op, user: name });
                    b.disabled = false;
                    if (r && r.success) { state = r.state || 'none'; draw(); return; }
                    peopleFailed(r);
                    return false;
                };
                b.addEventListener('click', function () {
                    if (label === 'unfriend') window.askInPlace(b, t.key('js.people.unfriend_q'), go, { host: box });
                    else go();
                });
                box.appendChild(b);
                if (state !== 'none') box.appendChild(el('span', { className: 'pf-badge', text: t.key('js.people.state_' + state) }));
            }
            if (box.dataset.block === '1') {
                var bb = el('button', { type: 'button', className: 'btn btn-secondary btn-small pp-block',
                                        text: t.key(blocked ? 'js.people.unblock' : 'js.people.block') });
                bb.addEventListener('click', function () {
                    if (blocked) {
                        postJson('user_people', { op: 'unblock', user: name }).then(function (r) {
                            if (r && r.success) { blocked = false; draw(); }
                            else peopleFailed(r);
                        });
                        return;
                    }
                    openBlockDialog(name, function () {
                        blocked = true; state = 'none'; draw();
                        var again = box.querySelector('.pp-block');
                        if (again) again.focus();
                    });
                });
                box.appendChild(bb);
            }
        }
        draw();
    }

    var blockLayer = null;
    function openBlockDialog(name, onDone) {
        var box = document.getElementById('block-overlay');
        if (!box) {
            postJson('user_people', { op: 'block', user: name }).then(function (r) { if (r && r.success && onDone) onDone(); else if (!(r && r.success)) peopleFailed(r); });
            return;
        }
        var who = document.getElementById('bk-who');
        var hide = document.getElementById('bk-hide');
        var go = document.getElementById('bk-go');
        if (who) who.textContent = name;
        if (hide) hide.checked = false;
        var close = function () { box.hidden = true; blockLayer.off(); };
        if (!blockLayer) {
            blockLayer = App.escLayer(box, close);
            closeOnBackdrop(box, close);
            document.getElementById('bk-close').addEventListener('click', close);
        }
        box.hidden = false;
        blockLayer.on();
        if (go) go.onclick = async function () {
            go.disabled = true;
            var r = await postJson('user_people', { op: 'block', user: name, hide_profile: hide && hide.checked ? 1 : 0 });
            go.disabled = false;
            if (r && r.success) { close(); if (onDone) onDone(); }
            else peopleFailed(r);
        };
    }

    document.addEventListener('DOMContentLoaded', function () {
        initPeople();
        initDirectory();
        initProfileActions();
    });

    Object.assign(App, { face });
})();
