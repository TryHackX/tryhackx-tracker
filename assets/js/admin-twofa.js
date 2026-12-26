(function () {
    'use strict';

    const panel = document.getElementById('tf-panel');
    if (!panel) return;
    const { apiCall, el, showToast, confirmAction } = window.AdminCommon;

    let state = null;
    let setup = null;

    async function call(op, body) {
        return apiCall('admin/twofa', 'POST', Object.assign({ op: op }, body || {}));
    }

    async function load() {
        state = await call('status');
        if (state.error) {
            panel.textContent = '';
            panel.appendChild(el('div', { className: 'nl-note nl-note-bad', text: t.key('js.twofa.status_failed') }));
            return;
        }
        setup = null;
        render();
    }

    function row(label, node) {
        const d = el('div', { className: 'mb-2' });
        d.appendChild(el('label', { className: 'form-label', style: 'font-size:0.85rem;color:#bbb;', htmlFor: (node.matches('input') ? node : node.querySelector('input')).id, text: label }));
        d.appendChild(node);
        return d;
    }
    function pwInput(id) {
        return el('input', { type: 'password', id: id, className: 'form-control bg-dark text-light border-secondary',
                             autocomplete: 'current-password' });
    }
    function codeInput(id, ph) {
        return el('input', { type: 'text', id: id, className: 'form-control bg-dark text-light border-secondary',
                             maxLength: 32, placeholder: ph || '123456', autocomplete: 'one-time-code', autocapitalize: 'characters', spellcheck: 'false' });
    }

    function recoveryBlock(codes, heading) {
        const box = el('div', { className: 'nl-note nl-note-warn mt-2' });
        box.appendChild(el('div', { text: heading }));
        box.appendChild(el('pre', { className: 'nl-preview mt-1', text: codes.join('\n') }));
        const btn = el('button', { className: 'btn btn-sm btn-outline-secondary mt-1', type: 'button' },
            [Dom.glyph('bi-clipboard'), ' ', t.key('js.twofa.copy_them')]);
        btn.addEventListener('click', () => {
            Dom.toClipboard(codes.join('\n')).then(
                () => showToast(t.key('js.twofa.copied'), 'success'),
                () => showToast(t.key('js.twofa.copy_failed'), 'error'));
        });
        box.appendChild(btn);
        return box;
    }

    function render() {
        panel.textContent = '';
        if (!state || !state.success) {
            panel.appendChild(el('div', { className: 'nl-note nl-note-bad', text: t.key('js.twofa.status_failed') }));
            return;
        }
        if (state.writable === false) {
            panel.appendChild(el('div', { className: 'nl-note nl-note-bad', text: t.key('js.twofa.not_writable') }));
        }
        if (state.staff_without > 0) {
            panel.appendChild(el('div', { className: 'nl-note nl-note-warn mb-2' }, [
                t.key(state.enabled ? 'js.twofa.staff_shut_out' : 'js.twofa.staff_would_be_shut_out', { n: state.staff_without }), ' ',
                t.key(state.accounts_2fa ? 'js.twofa.staff_turn_it_on' : 'js.twofa.staff_allow_first')]));
        }

        if (setup) {
            panel.appendChild(el('div', { className: 'nl-note nl-note-info', text: setup.note }));
            const key = el('div', { className: 'nl-note' });
            // includes/qr.php makes the SVG of numbers and fixed words, nothing in it was typed.
            if (setup.qr) {
                const box = el('div', { className: 'tf-qr' });
                box.innerHTML = setup.qr;
                key.appendChild(box);
            }
            key.appendChild(el('div', { className: 'wl-small text-muted' + (setup.qr ? ' mt-1' : ''), text: setup.qr_note }));
            key.appendChild(el('div', { className: 'wl-small text-muted mt-2', text: t.key('js.twofa.setup_key') }));
            key.appendChild(el('pre', { className: 'nl-preview mt-1', text: setup.secret_grouped }));
            key.appendChild(el('div', { className: 'wl-small text-muted', text: t.key('js.twofa.account_note') }));
            key.appendChild(el('div', { className: 'wl-small text-muted mt-1', text: t.key('js.twofa.uri_note') }));
            key.appendChild(el('pre', { className: 'nl-preview mt-1', text: setup.uri }));
            panel.appendChild(key);
            panel.appendChild(recoveryBlock(setup.recovery, t.key('js.twofa.save_codes_now')));

            const ci = codeInput('tf-confirm-code');
            panel.appendChild(row(t.key('js.twofa.code_from_app'), ci));
            const go = el('button', { className: 'btn btn-sm btn-outline-success', type: 'button' },
                [Dom.glyph('bi-check-lg'), ' ', t.key('js.twofa.turn_on')]);
            const cancel = el('button', { className: 'btn btn-sm btn-outline-secondary ms-2', type: 'button' }, [t.key('js.common.cancel')]);
            go.addEventListener('click', async () => {
                go.disabled = true;
                const r = await call('confirm', { code: ci.value });
                if (r.success) { showToast(r.message, 'success'); await load(); }
                else { showToast(r.error || t.key('js.common.failed'), 'error'); }
                go.disabled = false;
            });
            cancel.addEventListener('click', async () => { await call('cancel'); await load(); });
            const acts = el('div', { className: 'mt-2' });
            acts.appendChild(go); acts.appendChild(cancel);
            panel.appendChild(acts);
            return;
        }

        if (!state.enabled) {
            panel.appendChild(el('div', {}, [
                el('span', { className: 'wl-badge wl-b-muted', text: t.key('js.twofa.badge_off') }),
                '  ', el('span', { className: 'wl-small text-muted', text: t.key('js.twofa.password_only') }),
            ]));
            const pw = pwInput('tf-begin-pw');
            panel.appendChild(row(t.key('js.twofa.admin_password'), window.Passwords.field(pw)));
            const btn = el('button', { className: 'btn btn-sm btn-outline-success mt-1', type: 'button' },
                [Dom.glyph('bi-shield-lock'), ' ', t.key('js.twofa.set_it_up')]);
            btn.addEventListener('click', async () => {
                btn.disabled = true;
                const r = await call('begin', { password: pw.value });
                if (r.success) { setup = r; render(); }
                else showToast(r.error || t.key('js.common.failed'), 'error');
                btn.disabled = false;
            });
            panel.appendChild(btn);
            return;
        }

        const head = el('div', { className: 'mb-2' });
        head.appendChild(el('span', { className: 'wl-badge wl-b-ok', text: t.key('js.twofa.badge_on') }));
        head.appendChild(el('span', { className: 'wl-small text-muted' }, ['  ',
            t.key('js.twofa.since_codes_left', { date: (state.confirmed_at ? window.AdminCommon.fmtDate(state.confirmed_at) : '?'),
                n: state.recovery_left })]));
        panel.appendChild(head);
        if (state.recovery_left <= 2) {
            panel.appendChild(el('div', { className: 'nl-note nl-note-warn', text: t.key('js.twofa.few_codes_left', { n: state.recovery_left }) }));
        }

        const mk = (title, opName, okLabel, cls, hint) => {
            const wrap = el('div', { className: 'nl-note mt-2' });
            wrap.appendChild(el('div', { className: 'wl-kv-label', text: title }));
            if (hint) wrap.appendChild(el('div', { className: 'wl-small text-muted', text: hint }));
            const pw = pwInput('tf-' + opName + '-pw');
            const ci = codeInput('tf-' + opName + '-code', t.key('js.twofa.code_placeholder'));
            wrap.appendChild(row(t.key('js.twofa.admin_password'), window.Passwords.field(pw)));
            wrap.appendChild(row(t.key('js.twofa.current_code'), ci));
            const btn = el('button', { className: 'btn btn-sm ' + cls, type: 'button' }, [okLabel]);
            btn.addEventListener('click', async () => {
                if (opName === 'disable' && !await confirmAction(t.key('js.twofa.disable_title'),
                    t.key('js.twofa.disable_body'),
                    { okLabel: t.key('js.twofa.disable_ok'), danger: true })) return;
                btn.disabled = true;
                const r = await call(opName, { password: pw.value, code: ci.value });
                if (r.success) {
                    showToast(r.message || t.key('js.common.done'), 'success');
                    if (r.recovery) {
                        panel.textContent = '';
                        panel.appendChild(recoveryBlock(r.recovery, t.key('js.twofa.new_codes')));
                        const done = el('button', { className: 'btn btn-sm btn-outline-secondary mt-2', type: 'button' }, [t.key('js.twofa.saved_them')]);
                        done.addEventListener('click', load);
                        panel.appendChild(done);
                        return;
                    }
                    await load();
                } else showToast(r.error || t.key('js.common.failed'), 'error');
                btn.disabled = false;
            });
            wrap.appendChild(btn);
            return wrap;
        };

        panel.appendChild(mk(t.key('js.twofa.regen_title'), 'regen', t.key('js.twofa.regen_ok'), 'btn-outline-warning',
            t.key('js.twofa.regen_hint')));
        panel.appendChild(mk(t.key('js.twofa.disable_ok'), 'disable', t.key('js.twofa.disable_btn'), 'btn-outline-danger',
            t.key('js.twofa.disable_hint')));
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', load); else load();
})();
