(function () {
    'use strict';

    var A = window.AdminCommon;
    var view = document.getElementById('msgrep-view');
    if (!view) return;

    var listEl = document.getElementById('msgrep-list');
    var pagerEl = document.getElementById('msgrep-pagination');
    var searchEl = document.getElementById('msgrep-search');
    var statusEl = document.getElementById('msgrep-status');
    var badge = document.getElementById('msgrep-badge');
    var saidEl = document.getElementById('msgrep-said');
    var page = 1, timer = 0, mayHandle = false, seq = 0;

    var el = Dom.tag;

    function over(words) { saidEl.textContent = words; return load(page); }

    function card(rep) {
        var c = el('div', 'msgrep-card' + (rep.status === 'closed' ? ' msgrep-closed' : ''));
        c.dataset.id = rep.id;
        var head = el('div', 'msgrep-head');
        head.appendChild(A.withFaces('span', 'msgrep-who', 'js.msgrep.head', {
            reporter: { name: rep.reporter, avatar: rep.reporter_avatar },
            reported: { name: rep.reported, avatar: rep.reported_avatar },
        }));
        head.appendChild(el('span', 'msgrep-when text-muted', A.fmtDate(rep.created_at)));
        if (rep.status === 'closed') head.appendChild(el('span', 'badge-table badge-reviewed', t.key('js.creport.handled', {
            outcome: t.key('js.creport.outcome_' + (rep.outcome || 'closed')), user: rep.handled_by || '—', at: A.fmtDate(rep.handled_at) })));
        c.appendChild(head);

        c.append(...A.reportedState(rep.state), ...A.reportAnswer(rep));

        if (rep.reason) c.appendChild(el('div', 'msgrep-reason', rep.reason));

        if (rep.context) {
            var ctx = el('div', 'msgrep-msg msgrep-ctx');
            ctx.appendChild(A.withFaces('div', 'msgrep-label text-muted', 'js.msgrep.context',
                                      { user: { name: rep.context.from, avatar: rep.context.from_avatar } }));
            ctx.appendChild(Dom.rich(rep.context.html, 'msgrep-body richtext rt-body'));
            ctx.appendChild(el('div', 'msgrep-when text-muted', A.fmtDate(rep.context.at)));
            c.appendChild(ctx);
        } else {
            c.appendChild(el('div', 'msgrep-label text-muted', t.key(rep.context_gone ? 'js.msgrep.gone_context' : 'js.msgrep.none_context')));
        }

        var box = el('div', 'msgrep-msg msgrep-reported');
        box.appendChild(el('div', 'msgrep-label text-muted', t.key(rep.message && rep.message.copy ? 'js.msgrep.reported_copy' : 'js.msgrep.reported_line')));
        if (rep.message) {
            box.appendChild(Dom.rich(rep.message.html, 'msgrep-body richtext rt-body'));
            box.appendChild(el('div', 'msgrep-when text-muted', A.fmtDate(rep.message.at)));
        } else {
            box.appendChild(el('div', 'msgrep-gone text-muted', t.key('js.msgrep.gone')));
        }
        c.appendChild(box);

        if (mayHandle) {
            var st = rep.state || {}, open = rep.status === 'open';
            var desk = A.reportDesk({ draft: 'report:message:' + rep.id, endpoint: 'admin/message_report_action', replyLabel: t.key('js.msgrep.reply_ph'),
                account: !st.staff && open, person: rep.reported, state: st, liftable: !st.staff, why: st.staff ? t.key('js.msgrep.staff_note') : null, gone: t.key('js.msgrep.gone'),
                body: function () { return { id: rep.id, open: open ? 1 : 0 }; },
                done: function (r, action) {
                    return over(action === 'mute' || action === 'ban' ? t.key('js.moderation.done_' + action, { user: rep.reported, time: A.untilWords(r.until) }) : t.key('js.msgrep.done_' + action));
                }, over: over });
            var acts = el('div', 'msgrep-acts');
            acts.append(desk.note, desk.act(open ? 'close' : 'reopen', t.key(open ? 'js.msgrep.close' : 'js.msgrep.reopen'), 'btn-outline-secondary'));
            if (rep.message && !rep.message.copy) acts.append(desk.act('delete_message', t.key('js.msgrep.delete'), 'btn-outline-danger', t.key('js.msgrep.delete_q')));
            if (desk.modeRow) acts.append(desk.act('warn', t.key('js.creport.warn'), 'btn-outline-warning', t.key('js.creport.warn_q', { user: rep.reported })));
            c.append(desk.replyBox, acts, ...(desk.modeRow ? [desk.modeRow] : []), desk.penalties());
        }
        return c;
    }

    async function load(p) {
        page = p || 1;
        var my = ++seq;
        var qs = 'admin/fetch_message_reports&status=' + (statusEl ? statusEl.value : 'open') + '&page=' + page;
        if (searchEl && searchEl.value.trim()) qs += '&search=' + encodeURIComponent(searchEl.value.trim());
        var j = await A.apiCall(qs);
        if (my !== seq) return;
        listEl.textContent = '';
        pagerEl.textContent = '';
        if (!j.reports) { listEl.appendChild(A.notLoaded(j, function () { load(page); })); return; }
        mayHandle = !!j.may_handle;
        count(j.open);
        A.waiting('admin', 'messages', j.open);
        if (!j.reports.length) { listEl.appendChild(el('div', 'text-muted py-3', t.key('js.msgrep.empty'))); return; }
        j.reports.forEach(function (r) { listEl.appendChild(card(r)); });
        A.renderPagination(pagerEl, { total: j.total, page: j.page, pages: j.pages, onPage: load });
    }

    if (searchEl) searchEl.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { load(1); }, 350); });
    if (statusEl) statusEl.addEventListener('change', function () { load(1); });

    var TORRENT = ['reports', 'archives', 'appeals', 'appeal_archives'];
    document.addEventListener('click', function (e) {
        var tab = e.target.closest ? e.target.closest('.source-tab') : null;
        if (!tab) return;
        var mine = tab.dataset.source === 'messages';
        view.classList.toggle('d-hidden', !mine);
        var torrent = TORRENT.indexOf(tab.dataset.source) >= 0;
        document.querySelectorAll('[data-torrent-part]').forEach(function (n) { n.classList.toggle('d-hidden', !torrent); });
        if (mine) load(1);
    });

    function count(n) {
        if (!badge) return;
        badge.textContent = n ? String(n) : '';
        badge.classList.toggle('d-hidden', !n);
    }
    var waiting = document.querySelector('[data-waits-page="admin"]');
    count(waiting ? JSON.parse(waiting.dataset.waits || '{}').messages : 0);
    var own = document.querySelector('.source-tab[data-source="messages"]');
    var first = !!own && own.classList.contains('active');
    view.classList.toggle('d-hidden', !first);
    if (first) load(1);
})();
