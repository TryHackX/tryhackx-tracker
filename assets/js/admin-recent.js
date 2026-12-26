(function () {
    'use strict';
    const A = window.AdminCommon;
    if (!A || !document.getElementById('mr-list')) return;
    const { apiCall, el, showToast, confirmAction, fmtDate, withBusy, notLoaded } = A;
    const $ = (id) => document.getElementById(id);
    const KINDS = ['comment', 'description', 'shout', 'tag'];
    const ICONS = { comment: 'chat-left-text', description: 'file-earmark-text', shout: 'megaphone', tag: 'tags' };
    const S = { user: null, next: null, seq: 0, days: 7 };

    function button(label, cls, icon, run) {
        const b = el('button', { type: 'button', className: 'btn btn-sm ' + cls }, [Dom.glyph('bi-' + icon), ' ', label]);
        b.addEventListener('click', () => withBusy(b, run));
        return b;
    }
    const kindsText = (counts) => KINDS.filter((k) => counts[k] > 0).flatMap((k, i) => [i ? ', ' : null, t.key('js.recent.kinds_' + k), ' ' + counts[k]]);

    function row(r) {
        const name = r.name ? el('button', { type: 'button', className: 'btn btn-link p-0 mr-name', title: t('js.recent.only') }, el('strong', {}, r.name)) : null;
        if (name) name.addEventListener('click', () => { S.user = { id: r.user_id, name: r.name }; load(false); });
        return el('div', { className: 'msgrep-card mr-row', 'data-id': r.kind + r.key }, [
            el('div', { className: 'msgrep-head' }, [
                el('i', { className: 'bi bi-' + ICONS[r.kind], title: t('js.recent.kind_' + r.kind) }),
                name || el('strong', {}, r.guest ? t.key('js.recent.guest', { tag: r.guest }) : '—'),
                r.staff ? el('span', { className: 'badge-table badge-reviewed' }, t.key('js.moderation.staff')) : null,
                r.state ? el('span', { className: 'badge-table badge-pending' }, t.key('js.recent.state_' + r.state)) : null,
                el('span', { className: 'text-muted wl-small' }, fmtDate(r.at)),
                r.hash ? el('a', { className: 'mr-torrent', href: document.body.dataset.searchUrl + r.hash, target: '_blank', rel: 'noopener' }, r.torrent) : null,
                r.may_clean ? el('span', { className: 'ms-auto' }, button(t.key('js.recent.clean'), 'btn-outline-danger', 'trash', () => clean({ id: r.user_id, name: r.name }))) : null,
            ]),
            el('div', { className: 'mr-text' }, r.text || '—'),
        ]);
    }

    async function load(more) {
        const seq = ++S.seq, list = $('mr-list');
        const chip = $('mr-user');
        chip.classList.toggle('d-hidden', !S.user);
        chip.querySelector('span').textContent = S.user ? S.user.name : '';
        const r = await apiCall('admin/recent&kinds=' + encodeURIComponent($('mr-kind').value) + (S.user ? '&user=' + S.user.id : '') + (more && S.next ? '&before=' + S.next : ''));
        if (seq !== S.seq) return;
        if (!r.success) { if (!more) list.replaceChildren(notLoaded(r, () => load(false))); else showToast(r.error, 'danger'); return; }
        const rows = r.rows.map(row);
        if (more) list.append(...rows);
        else {
            list.replaceChildren(...(rows.length ? rows : [el('div', { className: 'text-muted py-3' }, t.key('js.recent.none'))]));
            $('mr-cleanups').replaceChildren(...r.cleanups.map(cleanup));
        }
        S.next = r.next;
        $('mr-more').classList.toggle('d-hidden', !r.next);
    }

    function cleanup(c) {
        const undone = c.state === 'undone';
        const done = undone || c.state === 'undoing' ? c.back : c.gone;
        const act = c.state === 'done' ? button(t.key('js.common.toast_undo'), 'btn-outline-warning', 'arrow-counterclockwise', async () => {
            if (await confirmAction(t.key('js.recent.undo_title', { name: c.name }), t.key('js.recent.undo_ask', { n: c.gone }), { danger: false, okLabel: t.key('js.common.toast_undo') })) await go('undo', c, c.gone);
        }) : (undone ? null : button(t.key('js.recent.finish'), 'btn-outline-warning', 'play-fill', () => go('step', c, c.state === 'running' ? c.waiting : c.gone)));
        return el('div', { className: 'msgrep-card mr-cleanup', 'data-id': c.id }, [
            el('div', {}, [t.key(undone ? 'js.recent.was_undone' : (c.state === 'done' ? 'js.recent.was_cleaned' : 'js.recent.is_running'), { name: c.name, n: done, days: c.days }), ' ',
                el('span', { className: 'text-muted wl-small' }, [...(done ? ['(', ...kindsText(c.kinds), ') · '] : []), c.by, ' · ', fmtDate(c.at),
                    c.state === 'done' ? [' · ', t.key('js.recent.undo_until', { date: fmtDate(c.until) })] : null].flat())]),
            act,
        ]);
    }

    async function go(op, c, total) {
        const undo = op === 'undo' || c.state === 'undoing';
        let r = await apiCall('admin/cleanup', 'POST', { op, cleanup: c.id });
        while (r.success && r.left > 0) {
            progress(t.key(undo ? 'js.recent.undoing' : 'js.recent.cleaning', { n: Math.max(0, total - r.left), all: total }));
            r = await apiCall('admin/cleanup', 'POST', { op: 'step', cleanup: c.id });
        }
        progress('');
        if (r.success) showToast(t.key(undo ? 'js.recent.undone' : 'js.recent.cleaned', { name: c.name }));
        else showToast(r.error, 'danger');
        await load(false);
        return !!r.success;
    }
    function progress(text) { $('mod-said').replaceChildren(...(text ? [t.child(text)] : [])); }

    let box = null;
    function windowOf() {
        if (box) return box;
        const days = el('input', { type: 'number', className: 'form-control form-control-sm bg-dark text-light border-secondary mr-days', id: 'mr-days', min: '1', max: '3650' });
        const reason = el('input', { type: 'text', className: 'form-control form-control-sm bg-dark text-light border-secondary', id: 'mr-reason', maxlength: '200' });
        const kinds = el('div', { className: 'mr-kinds' });
        const ok = el('button', { type: 'button', className: 'btn btn-danger', disabled: true });
        const said = el('div', { className: 'text-danger small', role: 'alert' });
        const title = el('h2', { className: 'modal-title h5', id: 'mr-title' });
        const modal = el('div', { className: 'modal', tabindex: '-1', 'aria-labelledby': 'mr-title' }, el('div', { className: 'modal-dialog modal-dialog-centered' }, el('div', { className: 'modal-content bg-dark text-light' }, [
            el('div', { className: 'modal-header' }, [title, el('button', { type: 'button', className: 'btn-close btn-close-white', 'data-bs-dismiss': 'modal', 'aria-label': t('js.common.close') })]),
            el('div', { className: 'modal-body' }, [
                el('label', { className: 'form-label', for: 'mr-days' }, t.key('js.recent.from_last')),
                el('div', { className: 'mr-days-row' }, [days, ...[1, 7, 30, 365].map((n) => {
                    const b = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary' }, String(n));
                    b.addEventListener('click', () => { days.value = n; count(); });
                    return b;
                })]),
                kinds,
                el('label', { className: 'form-label', for: 'mr-reason' }, t.key('js.recent.reason')), reason,
                el('p', { className: 'text-muted small mt-3 mb-0 mr-notes' }),
                said,
            ]),
            el('div', { className: 'modal-footer' }, [el('button', { type: 'button', className: 'btn btn-outline-secondary', 'data-bs-dismiss': 'modal' }, t.key('js.common.cancel')), ok]),
        ])));
        document.body.appendChild(modal);
        days.addEventListener('input', A.debounce(() => count(), 400));
        ok.addEventListener('click', () => withBusy(ok, start));
        box = { modal, days, reason, kinds, ok, said, title, user: null, counts: {}, seq: 0 };
        return box;
    }
    const chosen = () => [...box.kinds.querySelectorAll('input:checked')].map((i) => i.value);
    function paintOk() {
        const n = chosen().reduce((sum, k) => sum + (box.counts[k] || 0), 0);
        box.ok.disabled = n === 0;
        box.ok.replaceChildren(t.child(t.key('js.recent.go', { n })));
    }
    async function count() {
        const seq = ++box.seq;
        box.ok.disabled = true;
        const r = await apiCall('admin/cleanup', 'POST', { op: 'count', id: box.user.id, days: Number(box.days.value) });
        if (seq !== box.seq) return;
        box.said.textContent = r.success ? '' : r.error;
        box.counts = r.success ? r.counts : {};
        const off = new Set([...box.kinds.querySelectorAll('input:not(:checked):not(:disabled)')].map((i) => i.value));
        box.kinds.replaceChildren(...KINDS.map((k) => {
            const n = box.counts[k] || 0;
            const tick = el('input', { type: 'checkbox', value: k, disabled: n === 0 });
            tick.checked = n > 0 && !off.has(k);
            tick.addEventListener('change', paintOk);
            return el('label', { className: 'search-check' }, [tick, el('span', { className: 'search-check-box', 'aria-hidden': 'true' }), ' ', t.key('js.recent.kinds_' + k), ' ', el('strong', {}, String(n))]);
        }));
        paintOk();
    }
    async function start() {
        const r = await apiCall('admin/cleanup', 'POST', { op: 'start', id: box.user.id, days: Number(box.days.value), kinds: chosen(), reason: box.reason.value });
        if (!r.success) { box.said.textContent = r.error; return; }
        S.days = Number(box.days.value);
        bootstrap.Modal.getInstance(box.modal).hide();
        await go('step', { id: r.cleanup, name: box.user.name, state: 'running' }, r.total);
    }
    async function clean(user) {
        const b = windowOf();
        b.user = user;
        b.title.replaceChildren(t.child(t.key('js.recent.title', { name: user.name })));
        b.days.value = S.days;
        b.reason.value = b.reason.value || t('js.recent.reason_default');
        b.kinds.replaceChildren();
        b.said.textContent = '';
        b.modal.querySelector('.mr-notes').replaceChildren(t.child(t.key('js.recent.notes', { n: document.body.dataset.undoDays })));
        bootstrap.Modal.getOrCreateInstance(b.modal).show();
        await count();
    }

    $('mr-kind').addEventListener('change', () => load(false));
    $('mr-reload').addEventListener('click', () => withBusy($('mr-reload'), () => load(false)));
    $('mr-user').addEventListener('click', () => { S.user = null; load(false); });
    $('mr-more').addEventListener('click', () => withBusy($('mr-more'), () => load(true)));
    window.ModRecent = { show: () => load(false), clean };
})();
