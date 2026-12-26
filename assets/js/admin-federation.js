(function () {
    'use strict';
    const A = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const body = $('fed-peers-body');
    if (!A || !body) return;
    const { apiCall, el, confirmAction, promptModal, promptPassword, fmtBytes } = A;

    const note = (box, words, cls, buttons = []) => box.replaceChildren(el('div', { className: 'alert py-2 px-3 d-block ' + (cls || 'alert-info'), role: 'status' }, [el('div', {}, words),
        ...(buttons.length ? [el('div', { className: 'd-flex flex-wrap gap-2 mt-2' }, buttons)] : [])]));
    const say = (words, cls, buttons) => note($('fp-alert'), words, cls, buttons);
    const button = (label, cls, run, title) => {
        const b = el('button', { type: 'button', className: 'btn btn-sm ' + cls, title: title || '' }, label);
        b.addEventListener('click', async () => { b.disabled = true; try { await run(); } finally { b.disabled = false; } });
        return b;
    };

    const RUNS = { ok: 'js.fed.run_ok', more: 'js.fed.run_more', slow: 'js.fed.run_slow', http: 'js.fed.run_http', redirect: 'js.fed.run_redirect', review_full: 'js.fed.run_review_full', error: 'js.fed.run_error' };
    const COUNTS = { filled: 'js.fed.n_filled', inserted: 'js.fed.n_inserted', queued: 'js.fed.n_queued', skipped: 'js.fed.n_skipped', full: 'js.fed.n_full' };
    function lastRun(text) {
        let s = null;
        try { s = JSON.parse(text); } catch (e) { }
        if (!s || !RUNS[s.s]) return [text || '—'];
        return [t.key(RUNS[s.s], { why: s.why || '' }), ...Object.keys(COUNTS).filter(k => s[k]).flatMap(k => [' · ', t.key(COUNTS[k], { n: t.num(s[k]) })])];
    }

    async function save(p, change) {
        const r = await apiCall('admin/fed_peer_save', 'POST', Object.assign({ id: p.id, name: p.name, base_url: p.base_url, pull_enabled: p.pull_enabled, pull_files: p.pull_files }, change));
        if (r.error) { say(r.error, 'alert-danger'); return null; }
        await loadPeers();
        return r;
    }

    async function test(p) {
        const r = await apiCall('admin/fed_peer_test', 'POST', { id: p.id });
        if (r.success) say(t.key('js.settings.peer_test_ok', { peer: p.name, node: r.reply.node || '?', state: t(r.reply.export_enabled ? 'js.settings.on' : 'js.settings.off'), rows: t.num(r.reply.exportable_rows || 0) }), 'alert-success');
        else say(t.key('js.settings.test_failed', { error: r.error || '?' }), 'alert-danger');
    }

    async function address(p) {
        const url = await promptModal({ title: t.key('js.fed.address_of', { peer: p.name }), label: t.key('js.fed.address'), hint: t.key('js.fed.address_hint'), value: p.base_url, maxlength: 255 });
        if (url !== null && url.trim() !== p.base_url && await save(p, { base_url: url.trim() })) say(t.key('js.fed.address_saved'), 'alert-success');
    }

    async function bearer(p) {
        const key = await promptModal({ title: t.key('js.settings.bearer_title'), label: t.key('js.settings.bearer_prompt', { peer: p.name }), password: true });
        if (key !== null && await save(p, { bearer: key.trim() || 'CLEAR' })) say(t.key('js.settings.bearer_updated'), 'alert-success');
    }

    async function grant(p) {
        const r = await save(p, { grant_inbound: 1 });
        if (r && r.inbound) say(t.key('js.settings.inbound_bearer_for', { peer: p.name, bearer: r.inbound.bearer }), 'alert-warning');
    }

    async function fromStart(p) {
        if (await confirmAction(t.key('js.fed.from_start'), t.key('js.fed.from_start_ask', { peer: p.name }), { danger: false, okLabel: t.key('js.fed.from_start') })
            && await save(p, { from_start: 1 })) say(t.key('js.fed.from_start_done', { peer: p.name }), 'alert-success');
    }

    async function undo(p) {
        const password = await promptPassword(t.key('js.settings.undo_import'), t.key('js.fed.undo_ask', { peer: p.name, n: t.num(p.rows_imported || 0) }), { danger: true, okLabel: t.key('js.settings.undo_import') });
        if (!password) return false;
        let after = '', done = 0;
        do {
            const r = await apiCall('admin/fed_purge', 'POST', { id: p.id, after, password });
            if (!r.success) { say(r.error, 'alert-danger'); return false; }
            done += r.done;
            after = r.next;
            say(t.key('js.fed.undo_progress', { peer: p.name, n: t.num(done), pct: r.pct }));
        } while (after !== null);
        await loadPeers();
        loadReview();
        say(t.key('js.fed.undo_done', { peer: p.name, n: t.num(done) }), 'alert-success');
        return true;
    }

    function remove(p) {
        const drop = async () => {
            const r = await apiCall('admin/fed_peer_delete', 'POST', { id: p.id });
            if (r.error) say(r.error, 'alert-danger');
            else { $('fp-alert').replaceChildren(); loadPeers(); loadReview(); }
        };
        const gave = p.rows_imported > 0;
        say([t.key('js.settings.delete_peer_confirm', { peer: p.name }), ...(gave ? [' ', t.key('js.fed.delete_gave', { n: t.num(p.rows_imported) })] : [])], 'alert-warning', [
            ...(gave ? [button(t.key('js.fed.delete_undo'), 'btn-outline-danger', async () => { if (await undo(p)) await drop(); })] : []),
            button(t.key(gave ? 'js.fed.delete_keep' : 'js.common.delete'), 'btn-outline-danger', drop),
            button(t.key('js.common.cancel'), 'btn-outline-secondary', () => $('fp-alert').replaceChildren()),
        ]);
        $('fp-alert').scrollIntoView({ block: 'nearest' });
    }

    async function loadPeers() {
        const r = await apiCall('admin/fetch_fed_peers');
        const wide = (words, cls) => body.replaceChildren(el('tr', {}, el('td', { colSpan: 8, className: cls }, words)));
        if (r.error) { wide(r.error, 'text-danger'); return; }
        const sel = $('fr-peer'), keep = sel.value;
        sel.replaceChildren(el('option', { value: '' }, t.key('js.settings.all_peers')), ...r.peers.map(p => el('option', { value: p.name, text: p.name })));
        sel.value = keep;
        if (!r.peers.length) { wide(t.key('js.settings.no_peers'), 'text-muted'); return; }
        body.replaceChildren(...r.peers.map(p => el('tr', { 'data-id': p.id }, [
            el('td', { text: p.name }),
            el('td', { className: 'text-break', text: p.base_url }),
            el('td', { className: p.pull_enabled && !p.has_bearer ? 'text-warning' : '' }, t.key(!p.pull_enabled ? 'js.settings.no' : p.has_bearer ? 'js.settings.yes' : 'js.settings.yes_no_bearer')),
            el('td', { className: p.client_enabled === 0 ? 'text-warning' : '' }, p.api_client_id ? [p.client_key_id || '?', ...(p.client_enabled === 0 ? [t.key('js.settings.disabled_suffix')] : [])] : '—'),
            el('td', { className: 'text-muted' }, p.last_pull_at || t.key('js.common.never')),
            el('td', {}, t.num(p.rows_imported || 0)),
            el('td', { className: 'text-muted small fed-run' }, lastRun(p.last_status)),
            el('td', {}, el('div', { className: 'fed-acts' }, [
                button(t.key('js.settings.test'), 'btn-outline-info', () => test(p)),
                button(t.key(p.pull_enabled ? 'js.settings.pull_off' : 'js.settings.pull_on'), 'btn-outline-secondary', () => save(p, { pull_enabled: p.pull_enabled ? 0 : 1 })),
                button(t.key('js.fed.address'), 'btn-outline-secondary', () => address(p)),
                button(t.key('js.settings.bearer_btn'), 'btn-outline-secondary', () => bearer(p), t.key('js.settings.bearer_title')),
                ...(p.api_client_id ? [] : [button(t.key('js.settings.grant_inbound'), 'btn-outline-secondary', () => grant(p), t.key('js.settings.grant_inbound_title'))]),
                button(t.key('js.fed.from_start'), 'btn-outline-secondary', () => fromStart(p), t.key('js.fed.from_start_title')),
                button(t.key('js.settings.undo_import'), 'btn-outline-warning', () => undo(p), t.key('js.settings.undo_import_title')),
                button(t.key('js.common.delete'), 'btn-outline-danger', () => remove(p)),
            ])),
        ])));
    }

    $('fed-peer-add').addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('input')) { e.preventDefault(); $('fp-add').click(); } });
    $('fp-add').addEventListener('click', async () => {
        const r = await apiCall('admin/fed_peer_save', 'POST', {
            name: $('fp-name').value.trim(), base_url: $('fp-url').value.trim(), bearer: $('fp-bearer').value.trim(),
            pull_enabled: $('fp-pull').value === '1' ? 1 : 0, pull_files: 1, grant_inbound: $('fp-grant').checked ? 1 : 0,
        });
        if (r.error) { say(r.error, 'alert-danger'); return; }
        ['fp-name', 'fp-url', 'fp-bearer'].forEach(id => { $(id).value = ''; });
        $('fp-grant').checked = false;
        await loadPeers();
        if (r.inbound) say(t.key('js.settings.peer_added_bearer', { bearer: r.inbound.bearer }), 'alert-warning');
        else say(t.key('js.settings.peer_added'), 'alert-success');
    });

    const rows = $('fed-review-body');
    const picked = () => [...rows.querySelectorAll('input')].filter(c => c.checked).map(c => Number(c.value));
    function syncButtons() {
        $('fr-accept-sel').disabled = $('fr-reject-sel').disabled = !picked().length;
        $('fr-accept-peer').disabled = !$('fr-peer').value;
    }
    async function loadReview() {
        const state = $('fr-state').value;
        const r = await apiCall('admin/fed_review', 'POST', { op: 'list', peer: $('fr-peer').value, state, limit: 200 });
        if (r.error) { note($('fr-alert'), r.error, 'alert-danger'); return; }
        $('fr-count').textContent = t.num(r.counts.pending);
        $('fr-size').textContent = t.key('js.fed.queue_size', { size: fmtBytes(r.counts.bytes) });
        $('fed-review-card').classList.toggle('d-hidden', !(r.counts.pending || r.counts.rejected || document.querySelector('[name="fed_import_mode"]').value === 'review'));
        rows.replaceChildren(...(r.rows.length ? r.rows.map(row => {
            const pick = el('input', { type: 'checkbox', className: 'form-check-input', value: String(row.id), 'aria-label': t.key('js.settings.fr_select_row', { name: row.name || row.info_hash }) });
            pick.addEventListener('change', syncButtons);
            return el('tr', { 'data-id': row.id }, [
                el('td', {}, pick),
                el('td', { className: 'text-break', title: row.info_hash }, row.name || t.key('js.settings.no_name')),
                el('td', { className: 'text-nowrap', text: row.total_size === null ? '—' : fmtBytes(row.total_size) }),
                el('td', { className: 'text-nowrap' }, [t.num(row.files_count || 0), ...(row.files_truncated ? [t.key(row.files_truncated === 2 ? 'js.fed.list_gone' : 'js.settings.list_capped')] : [])]),
                el('td', { className: 'text-muted', text: row.peer_name }),
                el('td', { className: 'text-muted small text-nowrap', text: row.origin_at || '—' }),
                el('td', {}, el('div', { className: 'fed-acts' }, state === 'pending'
                    ? [button(t.key('js.settings.accept'), 'btn-outline-success', () => decide('accept', [row.id])), button(t.key('js.settings.reject'), 'btn-outline-danger', () => decide('reject', [row.id]))]
                    : [button(t.key('js.settings.allow_again'), 'btn-outline-secondary', () => decide('unreject', [row.id]))])),
            ]);
        }) : [el('tr', {}, el('td', { colSpan: 7 }, A.emptyState(t.key(state === 'rejected' ? 'js.common.nothing_rejected' : 'js.common.nothing_waiting'), state === 'rejected' ? 'bi-x-circle' : 'bi-inbox')))]));
        $('fr-all').checked = false;
        syncButtons();
    }

    const OUTCOMES = { accepted: 'js.fed.got', added: 'js.fed.got_new', files: 'js.fed.got_files', known: 'js.fed.got_known', gone: 'js.fed.got_gone', full: 'js.fed.got_full', remaining: 'js.fed.got_left' };
    async function decide(op, ids, peer, password) {
        const sum = {};
        for (;;) {
            const r = await apiCall('admin/fed_review', 'POST', { op, ids, peer: peer || '', password: password || '' });
            if (!r.success) { note($('fr-alert'), r.error, 'alert-danger'); break; }
            if (op !== 'accept') { note($('fr-alert'), r.message, 'alert-success'); break; }
            Object.keys(OUTCOMES).forEach(k => { sum[k] = (k === 'full' || k === 'remaining' ? 0 : sum[k] || 0) + r.tally[k]; });
            sum.remaining -= sum.full;
            note($('fr-alert'), Object.keys(OUTCOMES).filter(k => sum[k] || k === 'accepted').flatMap((k, i) => [...(i ? [' · '] : []), t.key(OUTCOMES[k], { n: t.num(sum[k]) })]), sum.full ? 'alert-warning' : 'alert-success');
            if (!sum.remaining || sum.full) break;
        }
        loadReview();
    }
    $('fr-refresh').addEventListener('click', loadReview);
    $('fr-peer').addEventListener('change', loadReview);
    $('fr-state').addEventListener('change', loadReview);
    $('fr-all').addEventListener('change', (e) => { rows.querySelectorAll('input').forEach(c => { c.checked = e.target.checked; }); syncButtons(); });
    $('fr-accept-sel').addEventListener('click', () => decide('accept', picked()));
    $('fr-reject-sel').addEventListener('click', () => decide('reject', picked()));
    $('fr-accept-peer').addEventListener('click', async () => {
        const peer = $('fr-peer').value;
        const password = await promptPassword(t.key('js.fed.accept_all'), t.key('js.settings.accept_all_confirm', { peer }), { danger: true, okLabel: t.key('js.fed.accept_all') });
        if (password) decide('accept', [], peer, password);
    });
    document.querySelector('[name="fed_import_mode"]').addEventListener('change', loadReview);
    loadPeers().then(loadReview);
})();
