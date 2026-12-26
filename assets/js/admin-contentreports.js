(function () {
    'use strict';

    var A = window.AdminCommon;
    var view = document.getElementById('crep-view');
    if (!view) return;

    var listEl = document.getElementById('crep-list');
    var pagerEl = document.getElementById('crep-pagination');
    var saidEl = document.getElementById('crep-said');
    var searchEl = document.getElementById('crep-search');
    var statusEl = document.getElementById('crep-status');
    var authorEl = document.getElementById('crep-author');
    var reporterEl = document.getElementById('crep-reporter');
    var fromEl = document.getElementById('crep-from');
    var toEl = document.getElementById('crep-to');
    var clearEl = document.getElementById('crep-clear');
    var TORRENT = ['reports', 'archives', 'appeals', 'appeal_archives'];
    var kind = null, page = 1, timer = 0, mayHandle = false, seq = 0;

    var el = Dom.tag;

    function stateWord(g) {
        if (g.kind === 'image' && !g.exists && g.state === 'deleted') return t.key(g.blocked ? 'js.creport.state_image_blocked' : 'js.creport.state_image_removed');
        if (g.kind === 'torrent' && !g.exists && g.state === 'banned') return t.key('js.creport.state_torrent_banned');
        if (g.state === 'replaced') return t.key('js.creport.state_replaced');
        if (!g.exists) return t.key(g.state === 'none' ? 'js.creport.state_none' : g.state === 'deleted' ? 'js.creport.outcome_removed' : 'js.creport.state_gone');
        if (g.kind === 'comment' && g.state === 'pending') return t.key('js.creport.state_pending');
        if (g.kind === 'description' && g.state !== 'approved') return t.key('js.creport.state_unpublished');
        return '';
    }

    function places(c, list) {
        var line = el('div', 'crep-places text-muted');
        if (!list.length) { line.appendChild(el('span', null, t.key('js.creport.not_used'))); c.appendChild(line); return; }
        line.appendChild(el('span', null, t.key('js.creport.used_in')));
        list.forEach(function (p) {
            line.append(' ');
            var label = t.key('js.creport.place_' + p.kind, { name: p.page || '' });
            if (p.hash) {
                var a = el('a', 'crep-place', label);
                a.href = '?action=search&hash=' + encodeURIComponent(p.hash);
                a.target = '_blank';
                a.rel = 'noopener';
                a.title = p.hash;
                line.appendChild(a);
            } else {
                line.appendChild(el('span', 'crep-place', label));
            }
        });
        c.appendChild(line);
    }

    function card(g) {
        var c = el('div', 'msgrep-card crep-card' + (g.open ? '' : ' msgrep-closed'));
        c.dataset.kind = g.kind;
        c.dataset.target = String(g.target_id);
        c.dataset.hash = g.hash || '';
        c.dataset.id = [g.kind, g.target_id, g.hash || ''].join(':');
        var head = el('div', 'msgrep-head');
        head.appendChild(el('span', 'badge-table crep-kind', t.key('js.creport.kind_' + g.kind)));
        var person = g.author ? { name: g.author, avatar: g.author_avatar } : null;
        var nobody = g.guest_tag ? t.key('js.creport.guest', { tag: g.guest_tag }) : t.key(g.author_state === null && !g.author ? 'js.creport.no_author' : 'js.creport.nobody');
        head.appendChild(A.withFaces('span', 'msgrep-who', g.state === 'replaced' ? 'js.creport.head_replaced' : g.kind === 'image' && g.copy ? 'js.creport.head_image_copy' : (g.kind === 'torrent' && !g.author ? 'js.creport.head_torrent_index' : 'js.creport.head_' + g.kind), { user: person || { name: nobody, avatar: '' } },
                                { name: g.name || (g.hash ? g.hash.slice(0, 12) + '…' : '') }));
        if (g.where) {
            var a = el('a', 'crep-where', t.key('js.creport.open_site'));
            a.href = g.where;
            a.target = '_blank';
            a.rel = 'noopener';
            head.appendChild(a);
        }
        var sw = stateWord(g);
        if (sw) head.appendChild(el('span', 'crep-gone-mark text-muted', sw));
        head.appendChild(el('span', 'badge-table ' + (g.open ? 'badge-pending' : 'badge-reviewed'),
                            g.open ? t.key('js.creport.open_n', { n: g.open }) : t.key('js.msgrep.closed')));
        c.appendChild(head);

        c.append(...A.reportedState(g.author_state));

        var box = el('div', 'msgrep-msg msgrep-reported');
        if (g.exists) {
            box.appendChild(Dom.rich(g.html, 'msgrep-body richtext rt-body crep-body'));
        } else {
            box.appendChild(el('div', 'msgrep-gone text-muted', sw || t.key('js.creport.state_gone')));
        }
        c.appendChild(box);
        if (g.kind === 'image' && g.exists) places(c, g.places || []);
        if (g.reported_html) {
            var was = el('div', 'msgrep-msg msgrep-ctx crep-was');
            was.appendChild(el('div', 'msgrep-label text-muted', t.key(g.exists ? 'js.creport.changed' : 'js.creport.as_reported')));
            was.appendChild(Dom.rich(g.reported_html, 'msgrep-body richtext rt-body crep-body'));
            c.appendChild(was);
        }

        var rs = el('div', 'crep-reports');
        rs.appendChild(el('div', 'msgrep-label text-muted', t.key('js.creport.reports_n', { n: (g.reports || []).length })));
        var ul = el('ul', 'crep-report-list');
        (g.reports || []).forEach(function (r) {
            var li = el('li', 'crep-report' + (r.status === 'open' ? ' crep-report-open' : ''));
            var line = el('div', 'crep-report-head');
            line.appendChild(A.withFaces('span', 'crep-reporter', 'js.creport.report_by', { user: { name: r.reporter || '?', avatar: r.reporter_avatar } }));
            line.appendChild(el('span', 'msgrep-when text-muted', A.fmtDate(r.created_at)));
            if (r.status === 'open') {
                line.appendChild(el('span', 'badge-table badge-pending', t.key('js.creport.status_open')));
            } else {
                line.appendChild(el('span', 'crep-outcome text-muted', t.key('js.creport.handled', {
                    outcome: t.key('js.creport.outcome_' + (r.outcome || 'closed')), user: r.handled_by || '—', at: A.fmtDate(r.handled_at) })));
            }
            if (r.snapshot_differs) line.appendChild(el('span', 'crep-other-words text-muted', t.key('js.creport.report_other_words')));
            li.appendChild(line);
            li.appendChild(el('div', 'msgrep-reason', r.reason));
            li.append(...A.reportAnswer(r));
            ul.appendChild(li);
        });
        rs.appendChild(ul);
        c.appendChild(rs);

        if (mayHandle) actions(c, g);
        return c;
    }

    function over(words) { saidEl.textContent = words; return load(page); }

    function actions(c, g) {
        var st = g.author_state, touchable = !!st && !st.staff && !st.you, blockBox = null;
        var desk = A.reportDesk({ draft: 'report:' + [g.kind, g.target_id, g.hash || '', g.sha || ''].join(':'), endpoint: 'admin/content_report_action', replyLabel: t.key('js.creport.reply_ph'),
            account: touchable && g.open > 0, person: g.author, state: st, liftable: touchable,
            why: st && !touchable ? t.key('js.creport.account_note') : !st ? t.key(g.kind === 'torrent' ? 'js.creport.no_owner_torrent' : 'js.creport.err_no_author') : null,
            body: function (action) {
                return { kind: g.kind, target_id: g.target_id, hash: g.hash || '', reports: g.reports.map(function (r) { return r.id; }), open: g.open,
                    seen: action === 'remove' ? (g.sha || '') : '', block: action === 'remove' && blockBox && blockBox.checked ? 1 : 0 };
            },
            done: function (r, action) {
                var words = [action === 'mute' || action === 'ban' ? t.key('js.moderation.done_' + action, { user: g.author, time: A.untilWords(r.until) }) : t.key('js.creport.done_' + action, { n: r.told || 0 })];
                if (r.warning) words.push(t.key('js.creport.done_loud'));
                if (r.warning_text) words.push(' ' + r.warning_text);
                return over(words.join(''));
            }, over: over });
        var btns = el('div', 'msgrep-acts crep-btns');
        btns.append(desk.act(g.open ? 'close' : 'reopen', t.key(g.open ? 'js.msgrep.close' : 'js.msgrep.reopen'), 'btn-outline-secondary crep-close'));
        var remove = function (question, label) { btns.append(desk.act('remove', t.key(label), 'btn-outline-danger crep-remove', t.key(question))); };
        if (g.exists && g.kind === 'image') {
            remove('js.creport.remove_image_q', 'js.creport.remove_image');
            blockBox = Dom.el('input', { type: 'checkbox' });
            btns.append(Dom.el('label', { className: 'crep-block-opt' }, [blockBox, ' ', t.key('js.creport.block_image')]));
        } else if (g.exists && g.kind === 'torrent') remove('js.creport.remove_torrent_q', 'js.creport.remove_torrent');
        else if (g.exists) remove('js.creport.remove_q', 'js.creport.remove');
        if (desk.modeRow) btns.append(desk.act('warn', t.key('js.creport.warn'), 'btn-outline-warning crep-warn', t.key('js.creport.warn_q', { user: g.author })));
        c.append(desk.replyBox, Dom.el('div', { className: 'msgrep-acts' }, desk.note), ...(desk.modeRow ? [desk.modeRow] : []), btns, desk.penalties());
    }

    function filtersQs() {
        var qs = '&status=' + encodeURIComponent(statusEl ? statusEl.value : 'open');
        [['q', searchEl], ['author', authorEl], ['reporter', reporterEl], ['from', fromEl], ['to', toEl]].forEach(function (p) {
            var v = p[0] === 'from' || p[0] === 'to' ? A.momentOf(p[1].value, p[0] === 'to') : p[1].value.trim();
            if (v) qs += '&' + p[0] + '=' + encodeURIComponent(v);
        });
        return qs;
    }

    async function load(p) {
        if (!kind) return;
        page = p || 1;
        var my = ++seq;
        var j = await A.apiCall('admin/content_reports&kind=' + kind + '&page=' + page + filtersQs());
        if (my !== seq) return;
        listEl.textContent = '';
        pagerEl.textContent = '';
        if (!j.groups) { listEl.appendChild(A.notLoaded(j, function () { load(page); })); return; }
        mayHandle = !!j.may_handle;
        var held = j.held || [];
        badge(kind, j.open + (j.held_total || 0));
        if (held.length) listEl.appendChild(guests(held, j.held_total));
        if (!j.groups.length) { listEl.appendChild(el('div', 'text-muted py-3', t.key('js.msgrep.empty'))); return; }
        j.groups.forEach(function (g) { listEl.appendChild(card(g)); });
        A.renderPagination(pagerEl, { total: j.total, page: j.page, pages: j.pages, onPage: load });
    }

    function guests(rows, total) {
        var box = el('div', 'crep-guests');
        box.appendChild(el('h2', 'crep-guests-head', t.plural(total, 'js.creport.guests')));
        rows.forEach(function (r) {
            var c = el('div', 'msgrep-card');
            c.dataset.id = 'guest:' + r.id;
            var head = el('div', 'msgrep-head');
            head.append('#' + r.tag + ' · ' + A.fmtDate(r.at) + ' · ');
            var a = el('a', '', r.name);
            a.href = r.url;
            a.target = '_blank';
            a.rel = 'noopener';
            head.appendChild(a);
            c.appendChild(head);
            c.appendChild(A.richBlock(r.html));
            if (mayHandle) {
                var acts = el('div', 'msgrep-acts');
                var act = function (op, cls, word) {
                    var b = el('button', 'btn btn-sm ' + cls, t.key(word));
                    b.type = 'button';
                    b.addEventListener('click', async function () {
                        acts.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
                        var done = await A.apiCall('admin/guest_comment', 'POST', { id: r.id, op: op });
                        A.showToast(done.message || done.error, done.success ? 'success' : 'danger');
                        if (done.lost) acts.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
                        else load(page);
                    });
                    acts.appendChild(b);
                };
                act('approve', 'btn-outline-success', 'js.creport.guest_approve');
                act('delete', 'btn-outline-danger', 'js.common.delete');
                c.appendChild(acts);
            }
            box.appendChild(c);
        });
        return box;
    }

    function badge(k, n) {
        A.waiting('admin', k, n);
        var b = document.getElementById('crep-badge-' + k);
        if (!b) return;
        b.textContent = n ? String(n) : '';
        b.classList.toggle('d-hidden', !n);
    }

    async function badges() {
        var j = await A.apiCall('admin/content_reports&counts=1');
        if (!j.kinds) return;
        Object.keys(j.kinds).forEach(function (k) { badge(k, j.kinds[k].open); });
    }

    var soon = function () { clearTimeout(timer); timer = setTimeout(function () { load(1); }, 400); };
    [searchEl, authorEl, reporterEl].forEach(function (n) { if (n) n.addEventListener('input', soon); });
    [statusEl, fromEl, toEl].forEach(function (n) { if (n) n.addEventListener('change', function () { load(1); }); });
    if (clearEl) clearEl.addEventListener('click', function () {
        [searchEl, authorEl, reporterEl, fromEl, toEl].forEach(function (n) { if (n) n.value = ''; });
        if (statusEl) statusEl.value = 'open';
        load(1);
    });

    function show(tab) {
        var k = tab ? tab.dataset.crepKind : '';
        var mine = !!k;
        view.classList.toggle('d-hidden', !mine);
        var torrent = !!tab && TORRENT.indexOf(tab.dataset.source) >= 0;
        document.querySelectorAll('[data-torrent-part]').forEach(function (n) { n.classList.toggle('d-hidden', !torrent); });
        if (!mine) { kind = null; return; }
        if (kind !== k) { listEl.textContent = ''; if (saidEl) saidEl.textContent = ''; }
        kind = k;
        load(1);
    }
    document.addEventListener('click', function (e) {
        var tab = e.target.closest ? e.target.closest('.source-tab') : null;
        if (tab) show(tab);
    });

    badges();
    var active = document.querySelector('.source-tab.active[data-crep-kind]');
    if (active) show(active);
})();
