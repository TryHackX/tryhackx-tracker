(function () {
    'use strict';
    var BASE = (typeof APP_BASE === 'string') ? APP_BASE : '';
    var el = Dom.el;
    const App = window.App;
    const { face } = App;

    var PM_WHY = { pm_disabled: 'disabled', own_message: 'failed', unknown_op: 'failed' };
    function pmWhy(code, args) {
        code = String(code || 'failed');
        var k = 'js.pm.why_' + (PM_WHY[code] || code);
        if (/^[a-z_]+$/.test(code) && t.has(k)) return t.key(k, args);
        if (/\s/.test(code)) return code;
        return t.key('js.pm.why_failed');
    }
    function tr(node, spec) {
        var args = spec.args;
        if (spec.text && spec.keep && args && args[spec.keep] != null) {
            var kept = String(args[spec.keep]), place = {};
            place[spec.keep] = '\u00010\u0001';
            var w = t.key(spec.text, Object.assign({}, args, place));
            node.textContent = '';
            String(w).split(/\u0001(\d+)\u0001/).forEach(function (part, i) {
                if (i % 2 === 0) { if (part) node.appendChild(document.createTextNode(part)); return; }
                node.appendChild(el('span', { className: 'pm-nowrap', text: kept, 'data-slot': '0' }));
            });
            t.phraseMark(node, w);
        } else if (spec.text) t.text(node, spec.text, args);
        if (spec.tip) t.attr(node, 'data-tip', spec.tip, args);
        if (spec.aria) t.attr(node, 'aria-label', spec.aria, args);
        return node;
    }
    function icBtn(cls, icon, nameKey, tipKey, args) { return Dom.iconButton('button', cls, icon, t.key(nameKey, args), t.key(tipKey || nameKey, args)); }

    var typingAllowed = false;
    var typingSentAt = 0;
    function typingPing(name) {
        if (!typingAllowed || !name) return;
        var now = Date.now();
        if (now - typingSentAt < 4000) return;
        typingSentAt = now;
        postJson('user_messages', { op: 'typing', with: name });
    }

    function initInbox() {
        var root = document.getElementById('account-messages');
        if (!root) return;
        var list = document.getElementById('pm-threads');
        var pane = document.getElementById('pm-thread');
        var searchEl = document.getElementById('pm-search');
        var deepEl = document.getElementById('pm-deep');
        var openWith = null, openPlace = '', timer = 0;
        var live = 0, pollTimer = 0, lastId = 0, msgsBox = null, typingLine = null, mayReport = false;
        var polling = false;
        var viewsEl = document.getElementById('pm-views');
        var noteArchive = document.getElementById('pm-note-archive');
        var noteTrash = document.getElementById('pm-note-trash');
        var emptyBtn = document.getElementById('pm-empty-trash');
        var view = 'inbox', trashDays = Number(root.dataset.trashDays || 0), lastList = null, listSeq = 0;
        var openPart = 'live', opened = 0;
        var narrow = window.matchMedia('(max-width: 900px)'), listTop = 0;
        function isOpen(name) { return !!openWith && String(name || '').toLowerCase() === openWith.toLowerCase(); }

        function badge(n, fromFriends) {
            var b = document.getElementById('pm-unread');
            if (b) { b.textContent = n ? String(n) : ''; b.hidden = !n; }
            if (window.NavUnread) window.NavUnread.set('pm', n);
            if (window.Sounds) window.Sounds.observe({ unread_pm: n, unread_pm_friend: fromFriends });
        }

        var inboxTimer = 0, inboxStamp = null, inboxUnread = -1;
        function stopInbox() { if (inboxTimer) { clearInterval(inboxTimer); inboxTimer = 0; } }

        async function inboxPoll() {
            if (openWith || !list || document.hidden || list.offsetParent === null || polling) return;
            polling = true;
            var j = null;
            try { j = await getJson('user_messages&poll=1'); }
            finally { polling = false; }
            if (!j || openWith) return;
            if (!j.success) { if (j.error === 'login_required') stopInbox(); return; }
            if (j.off) { stopInbox(); return; }
            badge(j.unread, j.unread_friend);
            if (inboxStamp !== null && (j.stamp !== inboxStamp || j.unread !== inboxUnread)) loadInbox();
            else { inboxStamp = j.stamp; inboxUnread = j.unread; }
        }

        var asked = null;
        function inboxQuery() {
            var q = (searchEl && searchEl.value.trim()) || '';
            var deep = !!(deepEl && deepEl.checked) && q.length >= 2;
            return { q: q, deep: deep, key: (deep ? 'deep:' : 'name:') + q };
        }

        function paintCounts(c) {
            if (!c || !viewsEl) return;
            var tab = function (v) { return document.getElementById('pm-view-' + v); };
            ['archive', 'trash'].forEach(function (v) {
                var s = tab(v) && tab(v).querySelector('.pm-view-n');
                if (s) s.textContent = '(' + (Number(c[v]) || 0) + ')';
            });
            ['inbox', 'archive'].forEach(function (v) {
                var p = tab(v) && tab(v).querySelector('.pm-view-unread');
                if (!p) return;
                var n = Number(c['unread_' + v]) || 0;
                var num = p.querySelector('.pm-view-unread-n');
                if (num) num.textContent = String(n);
                p.hidden = !n;
            });
            var tt = tab('trash');
            if (tt) {
                tt.hidden = !(trashDays > 0 || Number(c.trash) > 0);
                if (tt.hidden && view === 'trash') setView('inbox');
            }
            if (emptyBtn) emptyBtn.disabled = !Number(c.trash);
        }

        var paintTabs = function () {};
        function setView(v, andLoad) {
            view = v;
            if (viewsEl) viewsEl.querySelectorAll('.rt-tab').forEach(function (b) { b.classList.toggle('active', b.dataset.view === v); });
            paintTabs();
            list.setAttribute('aria-labelledby', 'pm-view-' + v);
            if (noteArchive) noteArchive.hidden = v !== 'archive';
            if (noteTrash) noteTrash.hidden = v !== 'trash';
            if (andLoad !== false) loadInbox();
        }
        if (viewsEl) {
            viewsEl.addEventListener('click', function (e) {
                var b = e.target.closest ? e.target.closest('.rt-tab') : null;
                if (!b || b.hidden || b.dataset.view === view) return;
                setView(b.dataset.view);
            });
            paintTabs = window.tabRow(viewsEl, '.rt-tab', function (b) { return b.dataset.view === view; }, function (b) { setView(b.dataset.view); });
            setView('inbox', false);
        }

        async function loadInbox() {
            var my = ++listSeq, forView = view, before = opened;
            var ask = inboxQuery(), q = ask.q, deep = ask.deep;
            if (!lastList || lastList.view !== forView || asked !== ask.key) {
                list.textContent = '';
                list.appendChild(el('div', { className: 'pf-loading', text: t.key('js.common.loading') }));
            }
            asked = ask.key;
            var j = await getJson('user_messages&view=' + forView + (deep ? '&deep=1&search=' + encodeURIComponent(q) : ''));
            if (my !== listSeq) return;
            if (!j || !j.success) {
                list.textContent = '';
                list.appendChild(el('div', { className: 'pf-empty',
                    text: t.key(j && j.error === 'rate_limit' ? 'js.pm.search_slow' : 'js.fav.load_failed') }));
                return;
            }
            if (typeof j.trash_days === 'number') trashDays = j.trash_days;
            if (before === opened) {
                badge(j.unread, j.unread_friend);
                paintCounts(j.counts);
            }
            inboxStamp = String(j.stamp || '');
            inboxUnread = Number(j.unread || 0);
            live = Number(j.live || live || 0);
            if (live > 0 && !inboxTimer) inboxTimer = setInterval(inboxPoll, Math.max(4, live) * 1000);
            lastList = { threads: j.threads || [], q: q, deep: deep, view: forView };
            renderList();
        }

        function renderList() {
            if (!lastList) return;
            var held = list.contains(document.activeElement) ? document.activeElement.id : '';
            list.textContent = '';
            var ql = lastList.q.toLowerCase(), deep = lastList.deep, v = lastList.view;
            var rows = lastList.threads.filter(function (x) { return deep || !ql || x.with.toLowerCase().indexOf(ql) !== -1; });
            if (!rows.length) {
                list.appendChild(el('div', { className: 'pf-empty', text: t.key(lastList.q ? 'js.pm.no_match'
                    : v === 'archive' ? 'js.pm.no_archive' : v === 'trash' ? 'js.pm.no_trash' : 'js.pm.no_threads') }));
                return;
            }
            rows.forEach(function (x) { list.appendChild(rowFor(x, v)); });
            var again = held && document.getElementById(held);
            if (again) again.focus({ preventScroll: true });
        }

        function markOpen(read) {
            list.querySelectorAll('.pm-row-open').forEach(function (r) { r.classList.remove('pm-row-open'); });
            var row = openWith && document.getElementById('pm-th-' + openWith);
            if (!row) return;
            row.classList.add('pm-row-open');
            if (!read) return;
            row.classList.remove('pm-row-unread');
            var c = row.querySelector('.pm-count');
            if (c) c.remove();
            lastList.threads.forEach(function (x) { if (isOpen(x.with)) x.unread = 0; });
        }

        function rowFor(x, v) {
            var unread = isOpen(x.with) && openPart === 'live' ? 0 : x.unread;
            var row = el('button', { type: 'button', className: 'pm-row' + (unread ? ' pm-row-unread' : '') + (isOpen(x.with) ? ' pm-row-open' : '') });
            row.id = 'pm-th-' + x.with;
            var pic = face(x.with, x.avatar, 32, 'pm-av');
            if (pic) { row.classList.add('pm-row-av'); row.appendChild(pic); }
            row.appendChild(el('span', { className: 'pm-who', text: x.with, title: x.with }));
            var meta = el('span', { className: 'pm-meta' });
            if (unread) meta.appendChild(el('span', { className: 'pm-count', text: String(unread) }));
            meta.appendChild(el('span', { className: 'pm-when text-muted', text: x.last_time }));
            row.appendChild(meta);
            row.appendChild(el('span', { className: 'pm-preview text-muted' }, [x.suspended ? el('span', { className: 'pf-badge', text: t.key('js.pm.suspended') }) : null,
                x.mine ? t.key('js.pm.you_prefix') : '', x.preview || t.key('js.pm.preview_picture')]));
            row.addEventListener('click', function () { openThread(x.with, { part: v === 'trash' ? 'trash' : '' }); });
            var wrap = el('div', { className: 'pm-row-wrap' });
            wrap.appendChild(row);
            var acts = el('span', { className: 'pm-row-acts' });
            var args = { user: x.with };
            if (v === 'trash') {
                var rs = icBtn('pm-act pm-restore', 'bi-arrow-counterclockwise', 'js.pm.act_restore', 'js.pm.act_restore_tip', args);
                rs.addEventListener('click', function () { userOp('restore', x.with, {}, rs); });
                var pg = icBtn('pm-act pm-purge', 'bi-trash-fill', 'js.pm.act_purge', 'js.pm.act_purge_tip', args);
                pg.addEventListener('click', function () {
                    confirmThen(pg, 'js.pm.q_purge', wrap, function () { return userOp('purge', x.with, {}); });
                });
                acts.appendChild(rs);
                acts.appendChild(pg);
            } else {
                var ar = v === 'archive'
                    ? icBtn('pm-act pm-unarch', 'bi-inbox', 'js.pm.act_unarchive', 'js.pm.act_unarchive_tip', args)
                    : icBtn('pm-act pm-arch', 'bi-archive', 'js.pm.act_archive', 'js.pm.act_archive_tip', args);
                ar.addEventListener('click', function () { userOp(v === 'archive' ? 'unarchive' : 'archive', x.with, {}, ar); });
                var del = icBtn('pm-act pm-del', 'bi-trash', 'js.common.delete', trashDays > 0 ? 'js.pm.act_trash_tip' : 'js.pm.act_trash_final_tip', args);
                del.addEventListener('click', function () {
                    confirmThen(del, trashDays > 0 ? 'js.pm.q_trash' : 'js.pm.q_trash_final', wrap,
                                function () { return userOp('trash', x.with, { upto: x.last_id }); });
                });
                acts.appendChild(ar);
                acts.appendChild(del);
            }
            wrap.appendChild(acts);
            return wrap;
        }

        function confirmThen(btn, qKey, host, fn) {
            window.askInPlace(btn, t.key(qKey), async function () { return (await fn()) ? true : false; }, { host: host });
        }

        async function runOp(op, name, extra) {
            var r = await postJson('user_messages', Object.assign({ op: op, with: name }, extra || {}));
            if (!r || !r.success) { window.siteToast({ text: window.siteErrorText(r, 'js.fav.failed') }); return null; }
            if (typeof r.trash_days === 'number') trashDays = r.trash_days;
            paintCounts(r.counts);
            badge(Number(r.unread) || 0);
            if (openWith === name) {
                if (op === 'archive' || op === 'trash' || op === 'purge') closePane();
                else openThread(name);
            }
            await loadInbox();
            return r;
        }
        function homeFor(name) {
            return function () { return document.getElementById('pm-th-' + name) || document.getElementById('pm-view-' + view); };
        }

        async function userOp(op, name, extra, srcBtn) {
            if (srcBtn) srcBtn.disabled = true;
            var r = await runOp(op, name, extra);
            if (srcBtn && srcBtn.isConnected) srcBtn.disabled = false;
            if (!r) return false;
            var text = 'js.pm.t_archived', undo = null;
            if (op === 'archive') {
                if (r.changed) undo = function () { return undoOp('unarchive', name, {}); };
            } else if (op === 'unarchive') {
                text = 'js.pm.t_restored_inbox';
                if (r.changed) undo = function () { return undoOp('archive', name, {}); };
            } else if (op === 'trash') {
                text = r.final ? 'js.pm.t_deleted' : 'js.pm.t_trashed';
                if (r.changed && !r.final) undo = function () { return undoOp('restore', name, { to: r.was, from: r.upto }); };
            } else if (op === 'restore') {
                text = r.place === 'archive' ? 'js.pm.t_restored_archive' : 'js.pm.t_restored_inbox';
                if (r.changed) undo = function () { return undoOp('trash', name, { upto: r.was }); };
            } else {
                text = 'js.pm.t_deleted';
            }
            window.siteToast({ text: text, args: { user: name }, key: 'pm:' + name, undo: undo, home: homeFor(name) });
            return true;
        }
        async function undoOp(op, name, extra) {
            var r = await runOp(op, name, extra);
            if (!r) return;
            window.siteToast({ text: r.changed ? 'js.pm.t_undone' : 'js.pm.t_stale', key: 'pm:' + name, home: homeFor(name) });
            var a = document.activeElement;
            if (!a || a === document.body || !a.isConnected || (a.closest && a.closest('.site-toast'))) {
                var h = homeFor(name)();
                if (h) h.focus({ preventScroll: true });
            }
        }

        async function emptyTrash() {
            var r = await postJson('user_messages', { op: 'empty_trash' });
            if (!r || !r.success) { window.siteToast({ text: window.siteErrorText(r, 'js.fav.failed') }); return false; }
            paintCounts(r.counts);
            badge(Number(r.unread) || 0);
            if (openWith) { if (openPart === 'trash') closePane(); else openThread(openWith); }
            window.siteToast({ text: 'js.pm.t_emptied', args: { n: Number(r.purged) || 0 }, key: 'pm:empty' });
            loadInbox();
            return true;
        }
        if (emptyBtn) emptyBtn.addEventListener('click', function () {
            if (emptyBtn.disabled) return;
            confirmThen(emptyBtn, 'js.pm.q_empty', noteTrash, async function () { await emptyTrash(); return false; });
        });

        function closePane() {
            stopPoll();
            openWith = null; openPart = 'live';
            msgsBox = null; typingLine = null;
            pane.textContent = '';
            pane.hidden = true;
            markOpen();
            if (!root.classList.contains('pm-open')) return;
            root.classList.remove('pm-open');
            if (narrow.matches) window.scrollTo(0, listTop);
        }

        function stopPoll() { if (pollTimer) { clearInterval(pollTimer); pollTimer = 0; } }

        function reportFace(btn, reported) {
            btn.replaceChildren(Dom.glyph(reported ? 'bi-flag-fill' : 'bi-flag'),
                                ' ', reported ? t.key('js.pm.reported') : t.key('js.pm.report'));
        }

        function renderMsg(m) {
            var wrap = el('div', { className: 'pm-msg' + (m.mine ? ' pm-msg-mine' : '') });
            wrap.id = 'pm-msg-' + (Number(m.id) || 0);
            wrap.dataset.id = String(m.id || 0);
            if (m.mine) wrap.dataset.mine = '1';
            wrap.appendChild(Dom.rich(m.html, 'pm-body richtext rt-body'));
            var foot = el('div', { className: 'pm-msg-foot text-muted' });
            foot.appendChild(el('span', { className: 'pm-time', text: m.time }));
            if (m.mine && m.read) foot.appendChild(el('span', { className: 'pm-read', text: t.key('js.pm.read') }));
            if (!m.mine && mayReport) {
                var rep = el('button', { type: 'button', className: 'pm-report', title: t.key('js.pm.report_title') });
                reportFace(rep, !!m.reported);
                rep.disabled = !!m.reported;
                rep.addEventListener('click', function () { reportMessage(m.id, rep); });
                foot.appendChild(rep);
            }
            wrap.appendChild(foot);
            return wrap;
        }

        function addRows(rows) {
            rows.forEach(function (m) {
                if (m.id <= lastId || msgsBox.querySelector('.pm-msg[data-id="' + m.id + '"]')) return;
                lastId = m.id;
                msgsBox.appendChild(renderMsg(m));
            });
        }

        async function pollOnce() {
            if (!openWith || !msgsBox || document.hidden || msgsBox.offsetParent === null || polling) return;
            var name = openWith;
            polling = true;
            var j = null;
            try { j = await getJson('user_messages&poll=1&with=' + encodeURIComponent(name) + '&after=' + lastId); }
            finally { polling = false; }
            if (!j || openWith !== name || !msgsBox) return;
            if (!j.success) { if (j.error === 'login_required') stopPoll(); return; }
            if (j.off) { stopPoll(); return; }
            var atBottom = msgsBox.scrollHeight - msgsBox.scrollTop - msgsBox.clientHeight < 40;
            addRows(j.rows || []);
            if ((j.rows || []).length) {
                badge(j.unread, j.unread_friend);
                if (j.counts) paintCounts(j.counts);
                if (atBottom) msgsBox.scrollTop = msgsBox.scrollHeight;
            }
            if (j.read_upto) {
                msgsBox.querySelectorAll('.pm-msg[data-mine="1"]').forEach(function (w) {
                    if (Number(w.dataset.id) > j.read_upto) return;
                    var foot = w.querySelector('.pm-msg-foot');
                    if (foot && !foot.querySelector('.pm-read')) {
                        foot.appendChild(el('span', { className: 'pm-read', text: t.key('js.pm.read') }));
                    }
                });
            }
            if (typingLine) typingLine.hidden = !j.typing;
        }

        async function catchUp(name, toEnd) {
            var box = msgsBox;
            loadInbox();
            if (!isOpen(name)) return;
            if (openPart === 'trash' || !box) { openThread(name); return; }
            var j = await getJson('user_messages&with=' + encodeURIComponent(name));
            if (msgsBox !== box || !j || !j.success) return;
            if (String((j.state || {}).place || '') !== openPlace) { openThread(name); return; }
            addRows(j.rows || []);
            if (toEnd) box.scrollTop = box.scrollHeight;
        }

        function headFor(name, avatar, link) {
            var who = [face(name, avatar, 32, 'pm-head-av'), name];
            var head = el('div', { className: 'pm-head', tabindex: '-1' });
            head.appendChild(link ? el('a', { className: 'pm-head-name', href: BASE + '?action=u&name=' + encodeURIComponent(name) }, who)
                                  : el('span', { className: 'pm-head-name' }, who));
            var back = icBtn('btn btn-secondary btn-small pm-back', 'bi-arrow-left', 'js.pm.back', 'js.pm.back_title');
            back.addEventListener('click', function () {
                closePane();
                var row = homeFor(name)();
                if (row) row.focus({ preventScroll: true });
                loadInbox();
            });
            head.appendChild(back);
            return head;
        }

        async function openThread(name, opts) {
            opts = opts || {};
            var moved = !isOpen(name), held = pane.contains(document.activeElement) ? document.activeElement.id : null;
            if (!root.classList.contains('pm-open')) listTop = window.scrollY;
            openWith = name;
            openPart = 'live';
            stopPoll();
            msgsBox = null; typingLine = null; lastId = 0;
            pane.textContent = '';
            pane.hidden = false;
            root.classList.add('pm-open');
            markOpen();
            pane.appendChild(headFor(name, '', false));
            pane.appendChild(el('div', { className: 'pf-loading', text: t.key('js.common.loading') }));
            if (moved && narrow.matches) {
                root.scrollIntoView({ block: 'start' });
                pane.firstChild.focus({ preventScroll: true });
            }
            var j = await getJson('user_messages&with=' + encodeURIComponent(name) + (opts.part === 'trash' ? '&part=trash' : ''));
            if (openWith !== name) return;
            if (held === null && pane.contains(document.activeElement)) held = '';
            if (!j || !j.success) {
                var gone = j && j.error === 'not_found';
                var said = el('div', { className: 'pf-empty', text: t.key(gone ? 'js.pm.why_not_found' : 'js.pm.load_failed') });
                if (!gone) {
                    var retry = el('button', { type: 'button', className: 'btn btn-secondary btn-small pm-retry', text: t.key('js.common.try_again') });
                    retry.addEventListener('click', function () { openThread(name, opts); });
                    said.append(' ', retry);
                }
                pane.replaceChild(said, pane.lastChild);
                return;
            }
            pane.textContent = '';
            opened++;
            name = openWith = String(j.with || name);
            badge(j.unread, j.unread_friend);
            if (typeof j.trash_days === 'number') trashDays = j.trash_days;
            if (j.counts) paintCounts(j.counts);
            var part = j.part === 'trash' ? 'trash' : 'live';
            var st = j.state || {};
            openPart = part;
            openPlace = String(st.place || '');
            var args = { user: name };
            markOpen(part === 'live');

            var head = headFor(name, j.with_avatar, j.profile);
            if (j.suspended) head.querySelector('.pm-head-name').appendChild(el('span', { className: 'pf-badge', text: t.key('js.pm.suspended') }));
            if (part === 'live' && st.place === 'inbox') {
                var arch = icBtn('btn btn-secondary btn-small pm-arch', 'bi-archive', 'js.pm.act_archive', 'js.pm.act_archive_tip', args);
                arch.addEventListener('click', function () { userOp('archive', name, {}, arch); });
                head.appendChild(arch);
            }
            if (part === 'live' && (st.place === 'inbox' || st.place === 'archive')) {
                var del = icBtn('btn btn-secondary btn-small pm-trash', 'bi-trash', 'js.common.delete',
                                trashDays > 0 ? 'js.pm.act_trash_tip' : 'js.pm.act_trash_final_tip', args);
                del.addEventListener('click', function () {
                    confirmThen(del, trashDays > 0 ? 'js.pm.q_trash' : 'js.pm.q_trash_final', head,
                                function () { return userOp('trash', name, lastId ? { upto: lastId } : {}); });
                });
                head.appendChild(del);
            }
            pane.appendChild(head);
            var bar = barFor(name, part, st);
            if (bar) pane.appendChild(bar);

            mayReport = !!j.may_report;
            var body = el('div', { className: 'pm-msgs' + (part === 'trash' ? ' pm-msgs-trash' : '') });
            var firstId = 0;
            (j.rows || []).forEach(function (m) {
                if (m.id > lastId) lastId = m.id;
                if (!firstId || m.id < firstId) firstId = m.id;
                body.appendChild(renderMsg(m));
            });
            if (j.more && firstId) {
                var earlier = el('button', { type: 'button', className: 'btn btn-secondary btn-small pm-earlier', text: t.key('js.pm.earlier') });
                earlier.addEventListener('click', async function () {
                    earlier.disabled = true;
                    var k = await getJson('user_messages&with=' + encodeURIComponent(name) + (part === 'trash' ? '&part=trash' : '') + '&before=' + firstId);
                    if (openWith !== name || msgsBox !== body) return;
                    if (!k || !k.success) { earlier.disabled = false; return; }
                    var from = body.scrollHeight;
                    var top = earlier.nextSibling;
                    (k.rows || []).forEach(function (m) {
                        if (body.querySelector('.pm-msg[data-id="' + m.id + '"]')) return;
                        if (!firstId || m.id < firstId) firstId = m.id;
                        body.insertBefore(renderMsg(m), top);
                    });
                    body.scrollTop += body.scrollHeight - from;
                    if (k.more) earlier.disabled = false; else earlier.remove();
                });
                body.insertBefore(earlier, body.firstChild);
            }
            pane.appendChild(body);
            msgsBox = body;
            typingLine = el('div', { className: 'pm-typing text-muted', text: t.key('js.pm.typing', { user: name }) });
            typingLine.hidden = true;
            pane.appendChild(typingLine);
            typingAllowed = !!j.typing_on;
            live = Number(j.live || 0);

            if (j.can_write) {
                mountComposer(pane, name, function () { catchUp(name, true); });
            } else {
                pane.appendChild(el('div', { className: 'pm-closed', text: pmWhy(j.reason || 'nobody', { date: j.hidden_until || '' }) }));
            }
            body.scrollTop = body.scrollHeight;
            if (moved && narrow.matches) root.scrollIntoView({ block: 'start' });
            if (held !== null) ((held && document.getElementById(held)) || head).focus({ preventScroll: true });
            if (live > 0 && part === 'live') pollTimer = setInterval(pollOnce, live * 1000);
        }

        function barFor(name, part, st) {
            var lines = [];
            var line = function (textNode, buttons) {
                var l = el('div', { className: 'pm-bar-line' }, [textNode]);
                var acts = el('span', { className: 'pm-bar-acts' });
                buttons.forEach(function (b) { acts.appendChild(b); });
                l.appendChild(acts);
                lines.push(l);
                return l;
            };
            var words = function (key, args) { return tr(el('span', { className: 'pm-bar-text' }), { text: key, args: args, keep: args && args.date ? 'date' : '' }); };
            if (part === 'trash') {
                var rs = barBtn('pm-bar-restore', 'bi bi-arrow-counterclockwise', 'js.pm.act_restore');
                rs.addEventListener('click', function () { userOp('restore', name, {}, rs); });
                var pg = barBtn('pm-bar-purge', 'bi bi-trash-fill', 'js.pm.act_purge');
                pg.classList.replace('btn-secondary', 'btn-danger-soft');
                var l1 = line(st.until ? words('js.pm.bar_trash', { date: st.until_time }) : words('js.pm.bar_trash_plain'), [rs, pg]);
                pg.addEventListener('click', function () {
                    confirmThen(pg, 'js.pm.q_purge', l1, function () { return userOp('purge', name, {}); });
                });
            } else {
                if (st.place === 'archive') {
                    var ua = barBtn('pm-bar-unarch', 'bi bi-inbox', 'js.pm.act_unarchive');
                    ua.addEventListener('click', function () { userOp('unarchive', name, {}, ua); });
                    line(words('js.pm.bar_archive'), [ua]);
                }
                if (Number(st.trash) > 0) {
                    var ro = barBtn('pm-bar-restore', 'bi bi-arrow-counterclockwise', 'js.pm.bar_restore_older');
                    ro.addEventListener('click', function () { userOp('restore', name, {}, ro); });
                    line(words('js.pm.bar_older', { n: Number(st.trash) }), [ro]);
                }
            }
            if (!lines.length) return null;
            var bar = el('div', { className: 'pm-bar pm-bar-' + (part === 'trash' ? 'trash' : st.place === 'archive' ? 'archive' : 'older') });
            lines.forEach(function (l) { bar.appendChild(l); });
            return bar;
        }
        function barBtn(cls, icon, textKey) {
            return el('button', { type: 'button', className: 'btn btn-secondary btn-small ' + cls },
                      [el('i', { className: icon, 'aria-hidden': 'true' }), ' ', tr(el('span'), { text: textKey })]);
        }

        var reportLayer = null;
        function reportMessage(id, btn) {
            var box = document.getElementById('pmreport-overlay');
            var why = document.getElementById('pmreport-why');
            var go = document.getElementById('pmreport-go');
            var msg = document.getElementById('pmreport-msg');
            if (!box || !why || !go) {
                return;
            }
            why.value = '';
            msg.textContent = '';
            box.hidden = false;
            var close = function () { box.hidden = true; reportLayer.off(); };
            if (!reportLayer) {
                var leave = function () { window.Drafts.ask(box, close); };
                reportLayer = App.escLayer(box, leave);
                closeOnBackdrop(box, leave);
                document.getElementById('pmreport-close').addEventListener('click', leave);
            }
            reportLayer.on();
            why.focus();
            window.Drafts.begin(why);
            go.onclick = async function () {
                if (go.disabled) return;
                if (!await window.Antispam.write('user_messages', { op: 'report', message: id, reason: why.value.trim() }, { button: go, msg: msg, error: 'js.pm.report_failed' })) return;
                reportFace(btn, true);
                btn.disabled = true;
                close();
            };
        }

        var newBtn = document.getElementById('pm-new');
        var newRow = document.getElementById('pm-new-row');
        var newWho = document.getElementById('pm-new-who');
        var newGo = document.getElementById('pm-new-go');
        if (newBtn && newRow && newWho && newGo) {
            var filled = false;
            newBtn.addEventListener('click', async function () {
                newRow.hidden = !newRow.hidden;
                if (newRow.hidden) return;
                newWho.focus();
                if (filled) return;
                filled = true;
                var j = await getJson('user_people&view=friends');
                var dl = document.getElementById('pm-friends');
                if (!dl || !j || !j.success) return;
                (j.rows || []).forEach(function (p) { dl.appendChild(el('option', { value: p.username })); });
            });
            var open = function () {
                var who = newWho.value.trim();
                if (!who) { newWho.focus(); return; }
                newWho.value = '';
                newRow.hidden = true;
                openThread(who);
            };
            newGo.addEventListener('click', open);
            newWho.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); open(); } });
        }

        if (searchEl) searchEl.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(loadInbox, deepEl && deepEl.checked ? 600 : 300);
        });
        if (deepEl) deepEl.addEventListener('change', function () {
            if (inboxQuery().key === asked) return;
            clearTimeout(timer);
            loadInbox();
        });
        window.PM = {
            refresh: function (name) {
                if (asked === null || (!name && !openWith)) loadInbox();
                if (name && !isOpen(name)) openThread(name);
                else if (openWith && openPart === 'live' && msgsBox) catchUp(openWith);
            },
        };
        if (!root.closest('.acc-pane').hidden) window.PM.refresh(decodeURIComponent(location.hash.split(':')[1] || ''));
    }

    function mountComposer(parent, name, onSent) {
        var wrap = el('div', { className: 'pm-composer' });
        var tpl = document.getElementById('pm-editor-tpl');
        var rich = !!(tpl && tpl.content);
        var ta;
        if (rich) {
            var copy = tpl.content.cloneNode(true), copied = Array.prototype.slice.call(copy.childNodes);
            wrap.appendChild(copy);
            window.LangSwap.adopt(copied, 'pm-editor-tpl');
            ta = wrap.querySelector('#pm-body');
        }
        if (!ta) {
            rich = false;
            ta = el('textarea', { className: 'pm-input', rows: 3, maxlength: 20000, placeholder: t.key('js.pm.write_ph') });
            wrap.appendChild(ta);
        }
        var send = el('button', { type: 'button', className: 'btn btn-small', text: t.key('js.pm.send') });
        var msg = el('span', { className: 'text-muted pm-msg-note', role: 'status' });
        var row = el('div', { className: 'pm-composer-row' });
        row.appendChild(send); row.appendChild(msg);
        wrap.appendChild(row);
        parent.appendChild(wrap);
        ta.addEventListener('input', function () { typingPing(name); });
        if (rich) window.RichText.mount('pm-body', { previewFor: 'message', images: 'pm' });
        window.Drafts.bind(ta, 'pm:' + name.toLowerCase(), { format: rich ? document.getElementById('pm-body-format') : null });

        send.addEventListener('click', async function () {
            if (send.disabled) return;
            var body = ta.value.trim();
            if (!body) { ta.focus(); return; }
            if (window.ImagesEditor && window.ImagesEditor.busy(ta)) { msg.textContent = t.key('js.images.wait_uploads'); return; }
            var fmtEl = rich ? document.getElementById('pm-body-format') : null;
            var r = await window.Antispam.write('user_messages', { op: 'send', to: name, body: body, format: fmtEl && fmtEl.value ? fmtEl.value : 'bbcode' },
                { button: send, msg: msg, failed: function (no) { return no.message || no.detail || pmWhy(no.error); } });
            if (!r) return;
            window.Drafts.sent(ta, body);
            msg.textContent = r.note || '';
            if (typeof onSent === 'function') onSent();
        });
        return wrap;
    }

    document.addEventListener('DOMContentLoaded', function () {
        initInbox();
    });
})();
