(function () {
    'use strict';
    const { apiCall, el, showToast, confirmAction, withPassword, busyWith, poll, quietly } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const note = (level, words, cls) => el('div', { className: 'nl-note nl-note-' + ({ warn: 'warn', bad: 'bad' }[level] || 'info') + (cls ? ' ' + cls : '') }, words);
    const SILENT = 15000, LOST = 30000, GAP = 2500;

    const helperFault = (r) => (r.enabled === false ? t.key('js.sysctl.helper_off') : r.ok ? null : r.error || t.key('js.common.helper_silent'));

    function statusCard(o) {
        let asked = 0, newest = 0, waiting = 0, since = 0, slow = 0, seen = false, broken = false;

        function fail(words) {
            broken = true;
            o.body.replaceChildren(note('bad', t.find(words, 'api.') || words), el('div', null,
                el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary mt-1', onclick: () => look(true) }, [Dom.glyph('bi-arrow-clockwise'), ' ', t.key('js.common.try_again')])));
            if (o.notes) o.notes.textContent = '';
            if (o.failed) o.failed();
        }

        async function look(now, fresh) {
            const quiet = Date.now() - since;
            // An answer to what was asked before the change does not count any more.
            if (now) newest = asked;
            else if ((o.folded && o.folded()) || (waiting && quiet < LOST) || (seen && quiet < GAP)) return;
            const mine = waiting = ++asked;
            since = Date.now();
            clearTimeout(slow);
            if (!seen) slow = setTimeout(() => { if (!seen) fail(t.key('js.net.status_timeout')); }, SILENT);
            const r = await o.ask(!!fresh);
            if (waiting === mine) waiting = 0;
            if (mine <= newest) return;
            newest = mine;
            clearTimeout(slow);
            const why = (o.fault || helperFault)(r);
            if (why) { fail(why); return; }
            seen = true;
            o.take(r);
            if (!broken && o.editing && o.editing()) return;
            broken = false;
            o.draw();
        }

        return {
            again: () => look(true),
            start() {
                look();
                if (o.second) setTimeout(() => quietly(() => look(false, true)), o.second);
                if (o.every) poll(() => look(), o.every);
            },
        };
    }

    async function operation(o) {
        if (o.sure && !await confirmAction(o.title, o.sure, o.how)) return null;
        const send = (password) => apiCall(o.endpoint, 'POST', { ...o.body, password });
        const r = await withPassword(o.title, o.why || t.key('js.common.confirm_password'), (password) => (o.btn ? busyWith(o.btn, o.working || t.key('js.common.working'), () => send(password)) : send(password)));
        if (!r) return null;
        if (r.success) showToast(...(o.said ? o.said(r) : [r.message || t.key('js.common.done'), 'success']));
        else showToast(r.error || t.key('js.common.failed'), 'danger');
        if (o.card) o.card.again();
        return r;
    }

    function passwordForm(o) {
        $(o.form).addEventListener('submit', async (e) => {
            e.preventDefault();
            const box = $(o.alert);
            box.textContent = '';
            const r = await busyWith($(o.ok), o.working || t.key('js.common.working'), () => apiCall(o.endpoint, 'POST', o.body()));
            if (r.success) {
                bootstrap.Modal.getOrCreateInstance($(o.window)).hide();
                showToast(r.message || t.key('js.common.done'), 'success');
                o.done(r);
                return;
            }
            box.replaceChildren(note('bad', r.error || t.key('js.common.failed')), ...[(r.result || {}).journal, r.output].filter(Boolean).map((x) => el('pre', { className: 'nl-preview nl-preview-sm mt-1', text: String(x).slice(0, 800) })));
        });
    }

    function passwordWindow(name, o) {
        const at = (part) => $(name + '-' + part);
        let op = null;
        passwordForm({ form: name + '-confirm-form', ok: name + '-confirm-ok', alert: name + '-confirm-alert', window: name + 'ConfirmModal', endpoint: o.endpoint,
            body: () => ({ op, password: at('confirm-password').value, ...o.body(op) }), done: (r) => o.done(op, r) });
        return (what) => {
            const copy = o.copy(what);
            if (!copy) return;
            op = what;
            at('modal-title').textContent = copy.title;
            at('modal-text').textContent = copy.text;
            at('modal-undo').replaceChildren(...(copy.undo ? [].concat(copy.undo) : []));
            if (copy.look) at('confirm-ok').className = 'btn btn-sm ' + copy.look;
            at('confirm-ok').replaceChildren(Dom.glyph('bi-check-lg'), ' ', copy.ok);
            at('confirm-alert').textContent = '';
            at('confirm-password').value = '';
            bootstrap.Modal.getOrCreateInstance($(name + 'ConfirmModal')).show();
        };
    }

    function previewWindow(name, file, text) {
        $(name + '-preview-title').textContent = file;
        $(name + '-preview-body').textContent = text;
        bootstrap.Modal.getOrCreateInstance($(name + 'PreviewModal')).show();
    }

    window.AdminCards = { statusCard, operation, passwordForm, passwordWindow, previewWindow, note };
})();
