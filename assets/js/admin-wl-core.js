(function () {
    'use strict';
    const { apiCall, badge, showToast, confirmAction } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const WL = window.WL = {};

    const state = {
        view: 'whitelist',
        wl: { page: 1, pages: 1, search: '', searchFiles: false, source: '', meta: '', review: '', content: '', banned: 'active', ip: null, group: false, rows: new Map(), selected: new Set(), filters: null },
        bn: { page: 1, search: '' },
        ab: { page: 1, search: '', status: 'active' },
        cl: {},
    };

    const turns = {};
    function turn(kind) {
        const my = turns[kind] = (turns[kind] || 0) + 1;
        return () => turns[kind] === my;
    }
    const BAN_SRC = { report: 'js.wl.ban_src_report', appeal: 'js.wl.ban_src_appeal', admin: 'js.wl.ban_src_admin', import: 'js.wl.ban_src_import' };
    const banSrc = (src) => BAN_SRC[src] ? t.key(BAN_SRC[src]) : src;
    const AB_WHY = { manual: 'js.wl.ab_manual', malformed: 'js.wl.ab_malformed', unknown_key: 'js.wl.ab_unknown_key', bad_secret: 'js.wl.ab_bad_secret' };
    const abWhy = (b) => AB_WHY[b.reason] ? t.key(AB_WHY[b.reason]) : b.reason;
    const abWords = (b) => b.reason === 'manual' && b.detail !== 'Manual ban from admin panel' ? b.detail || '' : '';
    function sourceNote(row) {
        const out = [];
        const who = row.api_client_label || (row.api_client && row.api_client.label) || '';
        if (who) out.push(t.key('js.wl.partner', { name: who }));
        const st = row.review_status || 'none';
        if (st === 'pending' || st === 'rejected') out.push(t.key(st === 'pending' ? 'js.wl.review_pending' : 'js.wl.review_rejected'));
        const ref = row.source_ref || null;
        if (ref) {
            const parts = [];
            if (ref.discussion_id) parts.push(t.key('js.wl.discussion_ref', { id: ref.discussion_id }));
            if (ref.post_id) parts.push(t.key('js.wl.post_ref', { id: ref.post_id }));
            if (parts.length) out.push(parts.join(', '));
        }
        return out.join('\n');
    }

    const sourceWord = (src) => (src === 'web' || src === 'api' || src === 'admin' || src === 'forum') ? t.key('js.wl.src_' + src) : (src || '?');
    function sourceBadge(src) {
        const map = { web: 'wl-b-web', api: 'wl-b-api', admin: 'wl-b-admin', forum: 'wl-b-forum' };
        return badge(sourceWord(src), map[src] || '');
    }
    function metaBadge(status) {
        const map = { none: ['—', 'wl-b-muted'], pending: [t.key('js.wl.meta_pending'), 'wl-b-pending'], fetching: [t.key('js.wl.meta_fetching'), 'wl-b-pending'], done: [t.key('js.wl.meta_done'), 'wl-b-ok'], failed: [t.key('js.wl.meta_failed'), 'wl-b-bad'] };
        const [txt, c] = map[status] || [status || '—', 'wl-b-muted'];
        return badge(txt, c);
    }
    function isHttpUrl(u) { return typeof u === 'string' && /^https?:\/\//i.test(u); }
    function groupColor(n) {
        return `hsl(${(n * 137) % 360} 60% 45%)`;
    }

    function switchView(view) {
        state.view = view;
        document.querySelectorAll('#wl-tabs .source-tab').forEach(b => b.classList.toggle('active', b.dataset.view === view));
        ['whitelist', 'banned', 'clients', 'bans', 'requests'].forEach(v => $('view-' + v).classList.toggle('d-hidden', v !== view));
        if (view === 'whitelist') WL.loadWhitelist();
        else if (view === 'banned') WL.loadBanned();
        else if (view === 'clients') WL.loadClients();
        else if (view === 'bans') WL.loadApiBans();
        else if (view === 'requests') WL.loadRequests();
    }

    function sayBlock(r) {
        if (r.problem) showToast(r.problem, 'danger');
        if (r.warning) showToast(r.warning, 'warning');
    }

    async function unbanHash(hash) {
        if (!await confirmAction(t.key('js.wl.unban_hash_title'), t.key('js.wl.unban_hash_body'),
            { code: hash, after: t.key('js.wl.unban_hash_after'),
              okLabel: t.key('js.wl.unban'), danger: false })) return;
        const r = await apiCall('admin/whitelist_unban', 'POST', { hash });
        if (r.success) { showToast(t.key('js.wl.ban_lifted'), 'success'); sayBlock(r); } else showToast(r.error || t.key('js.wl.unban_failed'), 'danger');
        if (state.view === 'banned') WL.loadBanned(); else WL.loadWhitelist();
        WL.loadStatus();
    }

    const PACK = 500;

    function countEntries(box, label) {
        const say = () => { const n = window.splitHashInput(box.value).length; label.textContent = n ? t.key('js.wl.entries_typed', { n: t.num(n) }) : ''; };
        box.addEventListener('input', say);
        return say;
    }

    async function sendPacks(box, button, status, endpoint, more, each) {
        const all = window.splitHashInput(box.value);
        let sent = 0, refused = null;
        button.disabled = true;
        while (sent < all.length && !refused) {
            if (all.length > PACK) status.textContent = t.key('js.wl.entries_sent', { n: t.num(sent), all: t.num(all.length) });
            const r = await apiCall(endpoint, 'POST', Object.assign({ input: all.slice(sent, sent + PACK).join('\n') }, more));
            if (r.success) { each(r); sent += PACK; } else refused = r;
        }
        button.disabled = false;
        box.value = all.slice(sent).join('\n');
        box.dispatchEvent(new Event('input'));
        return { sent: Math.min(sent, all.length), all: all.length, refused };
    }

    const partSent = (done) => done.refused && done.sent ? t.key('js.wl.entries_left', { n: t.num(done.sent), all: t.num(done.all) }) : '';

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('#wl-tabs .source-tab[data-view]').forEach(b => b.addEventListener('click', () => switchView(b.dataset.view)));
    });

    Object.assign(WL, { state, turn, groupColor, sourceBadge, sourceNote, metaBadge, unbanHash, sayBlock, switchView, isHttpUrl, banSrc, countEntries, sendPacks, partSent, abWords, abWhy });
})();
