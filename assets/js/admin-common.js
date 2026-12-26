(function () {
    'use strict';
    const AdminCommon = window.AdminCommon = {};

    const API_BASE = () => document.body.dataset.apiBase || '';
    const CSRF = () => document.body.dataset.csrf || '';

    async function apiCall(endpoint, method = 'GET', body = null) {
        const opts = { method, headers: { 'Accept': 'application/json' } };
        const csrf = CSRF();
        if (csrf) opts.headers['X-CSRF-Token'] = csrf;
        if (unasked) opts.headers['X-Panel-Idle'] = String(Math.round((Date.now() - lastAct) / 1000));
        if (body !== null && body !== undefined) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        let res;
        try { res = await siteFetch(API_BASE() + endpoint, opts); }
        catch { return { error: t.key('js.common.net_offline'), lost: true, __status: 0 }; }
        sessionLeft(res.headers.get('X-Panel-Left'));
        let json;
        try { json = await res.json(); } catch { json = { error: t.key('js.common.invalid_response', { status: res.status }) }; }
        if (!json || typeof json !== 'object') json = { error: t.key('js.common.invalid_response', { status: res.status }) };
        if (!res.ok && json.error === undefined) json.error = 'HTTP ' + res.status;
        json.__status = res.status;
        if (res.status === 401 && String(endpoint).startsWith('admin/') && !String(endpoint).startsWith('admin/login')) {
            json.__expired = true;
            sessionExpired();
        }
        return json;
    }

    function sessionBar(text, button, onclick) {
        const bar = el('div', { className: 'session-expired-bar', role: 'alert' }, [
            Dom.glyph('bi-exclamation-triangle-fill'),
            el('span', { className: 'session-expired-text' }, text),
            button ? el('button', { type: 'button', className: 'btn btn-sm btn-warning', onclick }, button) : null,
        ]);
        document.body.prepend(bar);
        return bar;
    }

    let expiredBar = null;
    function sessionExpired() {
        if (expiredBar && expiredBar.isConnected) return;
        clearTimeout(endTimer);
        if (endingBar) endingBar.remove();
        expiredBar = sessionBar(t.key('js.common.session_expired'), t.key('js.common.sign_in_again'), () => { location.href = adminLoginUrl(true); });
        document.dispatchEvent(new CustomEvent('panel:signedout'));
    }

    let keptBar = null;
    document.addEventListener('langswap:kept', (e) => {
        e.preventDefault();
        if (e.detail.why === 'signedout') { sessionExpired(); return; }
        if (keptBar) keptBar.remove();
        keptBar = sessionBar(t.key('js.common.lang_kept'), t.key('js.common.try_again'), () => { keptBar.remove(); e.detail.again(); });
    });

    function adminLoginUrl(back) {
        const url = API_BASE().replace('api.php?endpoint=', '') + '?action=' + (document.body.dataset.loginPath || 'admin');
        if (!back) return url;
        return url + '&expired=1&next=' + encodeURIComponent(new URLSearchParams(location.search).get('action') || '') + location.hash;
    }

    const ENDING = 60;
    let endTimer = 0, endingBar = null;
    function sessionLeft(said) {
        if (!said || expiredBar) return;
        const [seconds, limit] = String(said).split(' ');
        const left = Number(seconds), near = left <= ENDING;
        clearTimeout(endTimer);
        endTimer = setTimeout(() => quietly(() => apiCall('admin/session')), (near ? left + 1 : left - ENDING) * 1000);
        if (near === !!endingBar) return;
        if (endingBar) { endingBar.remove(); endingBar = null; return; }
        endingBar = limit === 'fixed' ? sessionBar(t.key('js.common.session_ending_fixed'))
            : sessionBar(t.key('js.common.session_ending'), t.key('js.common.session_stay'), () => apiCall('admin/session'));
    }

    document.addEventListener('click', async (e) => {
        const button = e.target.closest('#btn-logout');
        if (!button) return;
        button.disabled = true;
        const r = await apiCall('admin/logout', 'POST');
        if (r.success || r.__expired) { location.href = adminLoginUrl(); return; }
        button.disabled = false;
        showToast([t.key('js.common.logout_failed'), ' ', r.error], 'danger');
    });

    function dialogAlert(box, said, kind = 'danger') {
        const place = typeof box === 'string' ? document.getElementById(box) : box;
        place.replaceChildren(...(said ? [el('div', { className: 'alert alert-' + kind + ' py-1 px-2 modal-alert-sm', role: 'alert' }, said)] : []));
        const modal = place.closest('.modal');
        if (said && modal) modal.addEventListener('hidden.bs.modal', () => place.replaceChildren(), { once: true });
    }

    let unasked = false, lastAct = Date.now();
    ['pointerdown', 'keydown'].forEach(name => document.addEventListener(name, () => { lastAct = Date.now(); }, { capture: true, passive: true }));

    // It has to be sent before the first await: this one does not keep the session alive.
    function quietly(ask) {
        unasked = true;
        try { return ask(); } finally { unasked = false; }
    }

    function poll(ask, ms) {
        let timer = 0, last = Date.now();
        const again = () => {
            clearTimeout(timer);
            if (document.hidden || expiredBar) return;
            timer = setTimeout(async () => {
                last = Date.now();
                await quietly(ask);
                again();
            }, Math.max(0, last + (typeof ms === 'function' ? ms() : ms) - Date.now()));
        };
        document.addEventListener('visibilitychange', again);
        again();
        return again;
    }

    function esc(str) {
        if (t.isKey(str)) return t.html(str);
        if (str === null || str === undefined || str === '') return '';
        const d = document.createElement('div');
        d.textContent = String(str);
        return d.innerHTML;
    }

    const mine = document.body.dataset.owner ? null : new Set((document.body.dataset.may || '').split(' '));
    const endpoints = JSON.parse(document.body.dataset.map || '{}');
    const may = (what) => !mine || (what.startsWith('admin/') ? what in endpoints : mine.has(what));

    function el(tag, attrs, children) {
        const { needs, ...own } = attrs || {};
        const node = Dom.el(tag, own, children);
        if (needs && !may(needs)) node.setAttribute('data-no-right', '');
        return node;
    }
    const worded = (tag, cls, text) => Array.isArray(text) ? el(tag, { className: cls }, text) : Dom.tag(tag, cls, text);
    const badge = (text, cls) => worded('span', 'wl-badge ' + (cls || 'wl-b-muted'), text);
    const kv = (label, value, cls) => el('div', { className: 'wl-kv-item' }, [worded('div', 'wl-kv-label', label), el('div', { className: 'wl-kv-value' + (cls ? ' ' + cls : '') }, value)]);
    const iconBtn = (icon, title, cls, onclick, needs) => el('button', { needs, type: 'button', className: 'btn btn-sm ' + cls + ' wl-act', title, 'aria-label': title, onclick }, Dom.glyph(icon));
    const stateRow = (span, text, bad) => el('tr', null, el('td', { colspan: span, className: 'text-center py-4 ' + (bad ? 'text-danger' : 'text-muted') },
        text || [el('span', { className: 'spinner-border spinner-border-sm', 'aria-hidden': 'true' }), ' ', t.key('js.common.loading')]));

    function ensureToastContainer() {
        let c = document.getElementById('toast-container');
        if (!c) {
            c = el('div', { id: 'toast-container', className: 'toast-container position-fixed top-0 start-50 translate-middle-x p-3', style: 'z-index:1080;' });
            document.body.appendChild(c);
        }
        return c;
    }

    function showToast(msg, type = 'success') {
        if (['success', 'danger', 'warning', 'info', 'error'].includes(msg) && typeof type === 'string' && !['success', 'danger', 'warning', 'info', 'error'].includes(type)) {
            [msg, type] = [type, msg];
        }
        if (type === 'error') type = 'danger';
        const iconMap = { success: 'bi-check-circle-fill text-success', danger: 'bi-exclamation-circle-fill text-danger', warning: 'bi-exclamation-triangle-fill text-warning', info: 'bi-info-circle-fill text-info' };
        const container = ensureToastContainer();
        const toast = el('div', { className: 'toast align-items-center border-0 show toast-dark', role: 'alert' }, [
            el('div', { className: 'd-flex' }, [
                el('div', { className: 'toast-body text-light' }, [Dom.glyph((iconMap[type] || iconMap.info)), ' ']
                    .concat((Array.isArray(msg) ? msg : [msg]).map(p => (p instanceof Node || t.isKey(p)) ? p : String(p)))),
                el('button', { type: 'button', className: 'btn-close btn-close-white me-2 m-auto', 'aria-label': t.key('js.common.close'), onclick: () => toast.remove() }),
            ]),
        ]);
        container.appendChild(toast);
        let left = type === 'danger' ? 7000 : 4000, since = Date.now(), timer = setTimeout(() => toast.remove(), left);
        let hover = false, focus = false;
        const sync = () => {
            if (hover || focus) { if (timer) { clearTimeout(timer); timer = 0; left = Math.max(1500, left - (Date.now() - since)); } }
            else if (!timer) { since = Date.now(); timer = setTimeout(() => toast.remove(), left); }
        };
        toast.addEventListener('pointerenter', () => { hover = true; sync(); });
        toast.addEventListener('pointerleave', () => { hover = false; sync(); });
        toast.addEventListener('focusin', () => { focus = true; sync(); });
        toast.addEventListener('focusout', (e) => { if (!toast.contains(e.relatedTarget)) { focus = false; sync(); } });
    }

    // Bootstrap does none of this for a window opened from a script.
    function nameWindow(box) {
        const title = box.querySelector('.modal-title, h2, h3');
        if (!title || box.hasAttribute('aria-labelledby')) return;
        title.id = title.id || box.id + '-title';
        box.setAttribute('aria-labelledby', title.id);
    }
    document.querySelectorAll('.modal').forEach(nameWindow);
    const openers = new WeakMap();
    const under = (box) => [...document.querySelectorAll('.modal.show')].filter((m) => m !== box).pop();
    const trapOf = (box) => (box && bootstrap.Modal.getInstance(box) || {})._focustrap;
    document.addEventListener('show.bs.modal', (e) => {
        nameWindow(e.target);
        const trap = trapOf(under(e.target)), from = focusHeld();
        if (trap) trap.deactivate();
        if (!from || !from.getClientRects().length) return;
        const box = (from.closest('[data-id], [data-key]') || from).parentElement;
        openers.set(e.target, placeOf(from, box, [...box.children], []));
    });
    document.addEventListener('hidden.bs.modal', (e) => {
        const next = under(e.target), trap = trapOf(next), back = openers.get(e.target), from = back && back();
        if (next) document.body.classList.add('modal-open');
        if (trap) trap.activate();
        focusBack(next && !next.contains(from) ? null : from, next || e.target);
    });
    document.addEventListener('shown.bs.modal', (e) => {
        if (!e.target.querySelector('[autocomplete="current-password"]')) return;
        const first = [...e.target.querySelectorAll('input:not([type="checkbox"]):not([type="radio"]), textarea')].find((f) => f.tabIndex >= 0 && !f.disabled && f.getClientRects().length);
        if (first) first.focus();
    });

    // Bootstrap gives every window one z-index, so the backdrop of the second one would cover it.
    function stackAbove(dialogEl) {
        const under = [...document.querySelectorAll('.modal.show')].filter(m => m !== dialogEl);
        if (!under.length) return () => {};
        const backdrops = document.querySelectorAll('.modal-backdrop');
        const top = backdrops[backdrops.length - 1] || null;
        dialogEl.style.zIndex = '1075';
        if (top) top.style.zIndex = '1070';
        return () => {
            dialogEl.style.zIndex = '';
            if (top) top.style.zIndex = '';
        };
    }

    let confirmModalEl = null;
    function confirmAction(title, message, opts = {}) {
        if (message === undefined) { message = title; title = t.key('js.common.please_confirm'); }
        return new Promise((resolve) => {
            if (!confirmModalEl) {
                confirmModalEl = el('div', { className: 'modal confirm-modal', id: 'commonConfirmModal', tabindex: '-1', 'aria-describedby': 'commonConfirm-msg commonConfirm-code commonConfirm-after' }, [
                    el('div', { className: 'modal-dialog modal-dialog-centered modal-sm' }, [
                        el('div', { className: 'modal-content bg-dark' }, [
                            el('div', { className: 'modal-body text-center' }, [
                                el('h2', { className: 'h6 text-light mb-2', id: 'commonConfirm-title' }),
                                el('p', { className: 'text-light mb-2 confirm-msg', id: 'commonConfirm-msg' }),
                                el('code', { className: 'confirm-code', id: 'commonConfirm-code', style: 'display:none' }),
                                el('p', { className: 'text-light mb-3 confirm-msg', id: 'commonConfirm-after', style: 'display:none' }),
                                el('div', { className: 'confirm-checks', id: 'commonConfirm-checks' }),
                                el('div', { className: 'd-flex justify-content-center gap-2' }, [
                                    el('button', { className: 'btn btn-sm btn-outline-secondary', id: 'commonConfirm-cancel', type: 'button' }, [Dom.glyph('bi-x-lg'), ' ', t.key('js.common.cancel')]),
                                    el('button', { className: 'btn btn-sm btn-outline-danger', id: 'commonConfirm-ok', type: 'button' }, [Dom.glyph('bi-check-lg'), ' ', t.key('js.common.ok')]),
                                ]),
                            ]),
                        ]),
                    ]),
                ]);
                document.body.appendChild(confirmModalEl);
            }
            confirmModalEl.querySelector('#commonConfirm-title').textContent = title || '';
            confirmModalEl.querySelector('#commonConfirm-msg').textContent = message || '';
            const codeEl = confirmModalEl.querySelector('#commonConfirm-code');
            const afterEl = confirmModalEl.querySelector('#commonConfirm-after');
            codeEl.textContent = opts.code || '';
            codeEl.style.display = opts.code ? '' : 'none';
            afterEl.textContent = opts.after || '';
            afterEl.style.display = opts.after ? '' : 'none';
            const boxes = (opts.checks || []).map((c) => [c.key, el('input', { type: 'checkbox', checked: !!c.checked }), c]);
            confirmModalEl.querySelector('#commonConfirm-checks').replaceChildren(...boxes.map(([, box, c]) => el('label', { className: 'search-check confirm-check' }, [
                box, el('span', { className: 'search-check-box', 'aria-hidden': 'true' }), el('span', {}, [c.label, c.hint ? el('small', { className: 'settings-hint' }, c.hint) : null])])));
            const okBtn = confirmModalEl.querySelector('#commonConfirm-ok');
            const cancelBtn = confirmModalEl.querySelector('#commonConfirm-cancel');
            okBtn.className = 'btn btn-sm ' + (opts.danger === false ? 'btn-outline-info' : 'btn-outline-danger');
            okBtn.textContent = '';
            okBtn.appendChild(Dom.glyph('bi-check-lg'));
            okBtn.append(' ', opts.okLabel || t.key('js.common.ok'));
            const modal = bootstrap.Modal.getOrCreateInstance(confirmModalEl);
            let resolved = false;
            const cleanup = () => {
                okBtn.removeEventListener('click', onOk);
                cancelBtn.removeEventListener('click', onCancel);
                confirmModalEl.removeEventListener('hidden.bs.modal', onHidden);
            };
            const onOk = () => { resolved = true; cleanup(); modal.hide(); resolve(boxes.length ? Object.fromEntries(boxes.map(([k, box]) => [k, box.checked])) : true); };
            const onCancel = () => { resolved = true; cleanup(); modal.hide(); resolve(false); };
            let unstack = () => {};
            const onHidden = () => { if (!resolved) { cleanup(); resolve(false); } };
            const afterHidden = () => { confirmModalEl.removeEventListener('hidden.bs.modal', afterHidden); unstack(); };
            okBtn.addEventListener('click', onOk);
            cancelBtn.addEventListener('click', onCancel);
            confirmModalEl.addEventListener('hidden.bs.modal', onHidden);
            confirmModalEl.addEventListener('hidden.bs.modal', afterHidden);
            modal.show();
            unstack = stackAbove(confirmModalEl);
        });
    }

    let promptModalEl = null;
    function promptModal(opts = {}) {
        if (typeof opts === 'string' || t.isKey(opts)) opts = { title: opts };
        const o = Object.assign({ title: t.key('js.common.input'), label: '', value: '', placeholder: '', okLabel: t.key('js.common.ok'), danger: false, multiline: false, maxlength: null, hint: '', password: false }, opts);
        return new Promise((resolve) => {
            if (!promptModalEl) {
                promptModalEl = el('div', { className: 'modal confirm-modal prompt-modal', id: 'commonPromptModal', tabindex: '-1', 'aria-labelledby': 'commonPrompt-title' }, [
                    el('div', { className: 'modal-dialog modal-dialog-centered prompt-dialog' }, [
                        el('div', { className: 'modal-content bg-dark' }, [
                            el('div', { className: 'modal-body' }, [
                                el('h2', { className: 'h6 text-light mb-3 prompt-title', id: 'commonPrompt-title' }),
                                el('div', { className: 'mb-3 prompt-body', id: 'commonPrompt-body' }),
                                el('label', { className: 'form-label wl-label prompt-label', id: 'commonPrompt-label', for: 'commonPrompt-input' }),
                                el('div', { id: 'commonPrompt-field' }),
                                el('div', { className: 'wl-small text-muted mt-1 prompt-hint', id: 'commonPrompt-hint' }),
                                el('div', { className: 'd-flex justify-content-end gap-2 mt-3' }, [
                                    el('button', { className: 'btn btn-sm btn-outline-secondary', id: 'commonPrompt-cancel', type: 'button' }, [Dom.glyph('bi-x-lg'), ' ', t.key('js.common.cancel')]),
                                    el('button', { className: 'btn btn-sm btn-primary', id: 'commonPrompt-ok', type: 'button' }),
                                ]),
                            ]),
                        ]),
                    ]),
                ]);
                document.body.appendChild(promptModalEl);
            }
            promptModalEl.querySelector('#commonPrompt-title').textContent = o.title || '';
            const bodyEl = promptModalEl.querySelector('#commonPrompt-body');
            bodyEl.replaceChildren(...(o.body || []).map(t.child));
            bodyEl.classList.toggle('d-hidden', !o.body);
            const labelEl = promptModalEl.querySelector('#commonPrompt-label');
            labelEl.textContent = o.label || '';
            labelEl.classList.toggle('d-hidden', !o.label);
            const hintEl = promptModalEl.querySelector('#commonPrompt-hint');
            if (Array.isArray(o.hint)) hintEl.replaceChildren(...o.hint.filter(p => p !== null && p !== undefined && p !== false).map(t.child));
            else hintEl.textContent = o.hint || '';
            hintEl.classList.toggle('d-hidden', !o.hint);
            const field = promptModalEl.querySelector('#commonPrompt-field');
            field.textContent = '';
            const input = o.multiline
                ? el('textarea', { className: 'form-control form-control-sm bg-dark text-light border-secondary', id: 'commonPrompt-input', rows: '3' })
                : el('input', { type: o.password ? 'password' : 'text', className: 'form-control form-control-sm bg-dark text-light border-secondary', id: 'commonPrompt-input', autocomplete: o.password ? 'current-password' : 'off' });
            if (o.placeholder) input.setAttribute('placeholder', o.placeholder);
            if (o.maxlength) input.setAttribute('maxlength', String(o.maxlength));
            input.value = o.value == null ? '' : String(o.value);
            field.appendChild(o.password ? window.Passwords.field(input) : input);
            const okBtn = promptModalEl.querySelector('#commonPrompt-ok');
            const cancelBtn = promptModalEl.querySelector('#commonPrompt-cancel');
            okBtn.className = 'btn btn-sm ' + (o.danger ? 'btn-danger' : 'btn-primary');
            okBtn.textContent = '';
            okBtn.appendChild(Dom.glyph(o.danger ? 'bi-slash-circle' : 'bi-check-lg'));
            okBtn.append(' ', o.okLabel || t.key('js.common.ok'));

            const modal = bootstrap.Modal.getOrCreateInstance(promptModalEl);
            let resolved = false;
            const cleanup = () => {
                okBtn.removeEventListener('click', onOk);
                cancelBtn.removeEventListener('click', onCancel);
                input.removeEventListener('keydown', onKey);
                promptModalEl.removeEventListener('shown.bs.modal', onShown);
                promptModalEl.removeEventListener('hidden.bs.modal', onHidden);
            };
            const finish = (val) => { if (resolved) return; resolved = true; cleanup(); modal.hide(); resolve(val); };
            const onOk = () => finish(input.value);
            const onCancel = () => finish(null);
            const onKey = (e) => {
                if (e.key !== 'Enter' || e.isComposing) return;
                if (o.multiline && !(e.ctrlKey || e.metaKey)) return;
                e.preventDefault();
                finish(input.value);
            };
            const onShown = () => { input.focus(); if (!o.multiline && input.value) input.select(); };
            const onHidden = () => { if (!resolved) { resolved = true; cleanup(); resolve(null); } };
            okBtn.addEventListener('click', onOk);
            cancelBtn.addEventListener('click', onCancel);
            input.addEventListener('keydown', onKey);
            promptModalEl.addEventListener('shown.bs.modal', onShown);
            promptModalEl.addEventListener('hidden.bs.modal', onHidden);
            modal.show();
        });
    }

    function flashTip(target, text, opts = {}) {
        const variant = opts.variant === 'error' ? 'danger' : (opts.variant || 'success');
        const ms = Number(opts.duration) > 0 ? Number(opts.duration) : 1200;
        const bs = typeof bootstrap !== 'undefined' ? bootstrap : null;
        if (!bs || !bs.Tooltip || !target || !(target instanceof Element) || !target.isConnected) {
            showToast(text, variant);
            return;
        }
        try {
            const prev = bs.Tooltip.getInstance(target);
            if (prev) prev.dispose();
            const tip = new bs.Tooltip(target, {
                title: String(text),
                trigger: 'manual',
                placement: opts.placement || 'top',
                container: 'body',
                customClass: 'flash-tip flash-tip-' + variant,
                animation: true,
            });
            tip.show();
            setTimeout(() => { try { tip.dispose(); } catch { } }, ms);
        } catch {
            showToast(text, variant);
        }
    }

    function sortMark(th, dir, first) {
        if (dir && first) th.setAttribute('aria-sort', dir === 'asc' ? 'ascending' : 'descending');
        else th.removeAttribute('aria-sort');
    }
    function makeSortStack({ table, defaultSort = [{ col: 'date', dir: 'desc' }], onChange = null }) {
        let stack = defaultSort.map(s => ({ ...s }));
        const api = {
            get: () => stack.map(s => ({ ...s })),
            serialize: () => stack.map(s => s.col + ':' + s.dir).join(','),
            reset: () => { stack = defaultSort.map(s => ({ ...s })); api.update(); },
            set: (arr) => { stack = arr.map(s => ({ ...s })); api.update(); },
            update: () => {
                if (!table) return;
                table.querySelectorAll('th.sortable').forEach(th => {
                    const icon = th.querySelector('.sort-icon');
                    if (!icon) return;
                    const col = th.dataset.sort;
                    const idx = stack.findIndex(s => s.col === col);
                    const oldBadge = th.querySelector('.sort-priority');
                    if (oldBadge) oldBadge.remove();
                    if (idx !== -1) {
                        const s = stack[idx];
                        icon.className = s.dir === 'asc' ? 'bi bi-arrow-up sort-icon active' : 'bi bi-arrow-down sort-icon active';
                        if (stack.length > 1) {
                            const badge = el('sup', { className: 'sort-priority', text: String(idx + 1), 'aria-hidden': 'true' });
                            icon.after(badge);
                        }
                        sortMark(th, s.dir, idx === 0);
                    } else {
                        icon.className = 'bi bi-arrow-down-up sort-icon';
                        sortMark(th, null, false);
                    }
                });
            },
            bindHeaders: () => {
                if (!table) return;
                table.addEventListener('click', (e) => {
                    const th = e.target.closest('th.sortable');
                    if (!th) return;
                    const at = stack.findIndex(s => s.col === th.dataset.sort);
                    if (at > 0) stack.unshift(stack.splice(at, 1)[0]);
                    else if (at === -1) stack.unshift({ col: th.dataset.sort, dir: 'desc' });
                    else if (stack[0].dir === 'desc') stack[0].dir = 'asc';
                    else stack.shift();
                    api.update();
                    if (onChange) onChange(api.get());
                });
                api.update();
            },
        };
        return api;
    }

    function renderPagination(container, { total = 0, page = 1, pages = 1, onPage }) {
        if (!container) return;
        container.textContent = '';
        page = Math.max(1, Number(page) || 1);
        pages = Math.max(1, Number(pages) || 1);
        if (pages <= 1) return;
        const go = (p) => {
            p = Math.min(pages, Math.max(1, Math.round(p)));
            if (p !== page && onPage) onPage(p);
        };
        const goFromInput = (inp) => {
            const raw = String(inp.value).trim();
            const n = raw === '' ? NaN : Number(raw);
            if (!isFinite(n)) { inp.value = String(page); return; }
            go(n);
        };
        const btn = (label, target, disabled, cls) => {
            const b = el('button', { type: 'button', className: cls || null, disabled: disabled ? true : null }, label);
            b.addEventListener('click', () => go(target));
            return b;
        };
        const first = btn([Dom.glyph('bi-chevron-double-left'), ' ', t.key('js.common.pg_first')], 1, page <= 1, 'pg-edge');
        const prev = btn([Dom.glyph('bi-chevron-left'), ' ', t.key('js.common.pg_prev')], page - 1, page <= 1);
        const next = btn([t.key('js.common.pg_next'), ' ', Dom.glyph('bi-chevron-right')], page + 1, page >= pages);
        const last = btn([t.key('js.common.pg_last'), ' ', Dom.glyph('bi-chevron-double-right')], pages, page >= pages, 'pg-edge');
        const input = el('input', { type: 'number', className: 'pg-input', min: '1', max: String(pages), step: '1', value: String(page), title: t.key('js.common.pg_goto_title'), 'aria-label': t.key('js.common.pg_page_number') });
        input.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); input.blur(); } });
        input.addEventListener('change', () => goFromInput(input));
        input.addEventListener('focus', () => input.select());
        const jump = el('span', { className: 'pg-jump' }, [t.key('js.common.pg_page'), ' ', input, ' ', t.key('js.common.pg_of', { n: t.num(pages) })]);
        container.appendChild(first);
        container.appendChild(prev);
        container.appendChild(jump);
        if (total) container.appendChild(el('span', { className: 'pg-total', text: t.key('js.common.pg_rows', { n: t.num(total) }) }));
        container.appendChild(next);
        container.appendChild(last);
    }

    function settle(box, fresh) {
        const old = [...box.children], now = [...fresh.children];
        now.forEach((n, i) => {
            n.drawnAs = n.outerHTML;
            if (!old[i]) box.append(n); else if (old[i].drawnAs !== n.drawnAs) old[i].replaceWith(n);
        });
        old.slice(now.length).forEach((n) => n.remove());
    }

    function busyDot(anchor, on) {
        if (!anchor) return;
        let dot = anchor.nextElementSibling;
        if (!dot || !dot.classList || !dot.classList.contains('sync-dot')) {
            dot = el('span', { className: 'sync-dot', title: t.key('js.common.refreshing') });
            anchor.after(dot);
        }
        dot.classList.toggle('on', !!on);
    }

    function bindSearchClear(input, btn, onCleared) {
        if (!input || !btn) return;
        const sync = () => btn.classList.toggle('visible', input.value.length > 0);
        input.addEventListener('input', sync);
        btn.addEventListener('click', () => Dom.animatedClear(input, () => { sync(); input.focus(); if (onCleared) onCleared(); }));
        sync();
    }

    function fmtBytes(n) {
        return t.bytes(n);
    }

    const two = (n) => String(n).padStart(2, '0');
    function fmtDate(at) {
        if (!at) return '—';
        const d = new Date(Number(at) * 1000);
        return d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate()) + ' ' + two(d.getHours()) + ':' + two(d.getMinutes());
    }
    function fmtDateFull(at) {
        if (!at) return '';
        const d = new Date(Number(at) * 1000), off = -d.getTimezoneOffset();
        return fmtDate(at) + ':' + two(d.getSeconds()) + ' UTC' + (off < 0 ? '-' : '+') + two(Math.floor(Math.abs(off) / 60)) + ':' + two(Math.abs(off) % 60);
    }
    function momentOf(text, end) {
        const m = /^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}))?$/.exec(String(text || '').trim());
        if (!m) return '';
        const d = m[4] !== undefined ? new Date(m[1], m[2] - 1, m[3], m[4], m[5]) : end ? new Date(m[1], m[2] - 1, m[3], 23, 59, 59) : new Date(m[1], m[2] - 1, m[3]);
        return d.getMonth() === m[2] - 1 && d.getDate() === Number(m[3]) ? Math.floor(d / 1000) : '';
    }
    function fmtAgo(seconds) {
        seconds = Number(seconds);
        if (!isFinite(seconds) || seconds < 0) return '—';
        if (seconds < 60) return seconds + ' s';
        if (seconds < 3600) return Math.floor(seconds / 60) + ' min';
        if (seconds < 86400) return Math.floor(seconds / 3600) + ' h ' + Math.floor((seconds % 3600) / 60) + ' min';
        return Math.floor(seconds / 86400) + ' d ' + Math.floor((seconds % 86400) / 3600) + ' h';
    }

    function copyToClipboard(text, anchor) {
        const target = anchor instanceof Element ? anchor : null;
        return Dom.toClipboard(text).then(() => {
            if (target) {
                const icon = target.matches('button') ? target.querySelector('i.bi') : null;
                if (icon) {
                    clearTimeout(icon.__back);
                    icon.__was = icon.__was || icon.className;
                    icon.className = 'bi bi-check-lg text-success';
                    icon.__back = setTimeout(() => { icon.className = icon.__was; icon.__was = ''; }, 1200);
                }
            }
            flashTip(target, t.key('js.common.copied'), { variant: 'success' });
        }).catch(() => flashTip(target, t.key('js.common.clipboard_unavailable'), { variant: 'warning', duration: 2000 }));
    }

    function hashFromUrl() {
        try {
            const h = String(new URL(location.href).searchParams.get('hash') || '').toLowerCase();
            return /^[0-9a-f]{40}$/.test(h) ? h : null;
        } catch (e) { return null; }
    }

    function bindHashModal(modalEl, action) {
        const noop = { show() {}, clear() {} };
        if (!modalEl) return noop;
        const head = modalEl.querySelector('.modal-header');
        let current = null;

        const linkFor = (h) => location.origin + location.pathname + '?action=' + encodeURIComponent(action) + '&hash=' + h;
        const setUrl = (h) => {
            try {
                const u = new URL(location.href);
                if (h) u.searchParams.set('hash', h); else u.searchParams.delete('hash');
                const qs = u.searchParams.toString();
                history.replaceState(history.state, '', u.pathname + (qs ? '?' + qs : '') + u.hash);
            } catch (e) { }
        };

        let btn = null;
        if (head) {
            btn = el('button', {
                type: 'button', className: 'btn btn-sm btn-outline-secondary ms-auto me-2',
                title: t.key('js.common.copy_link_title'),
            }, [Dom.glyph('bi-link-45deg'), ' ', t.key('js.common.copy_link')]);
            btn.hidden = true;
            btn.addEventListener('click', () => { if (current) copyToClipboard(linkFor(current), btn); });
            const close = head.querySelector('.btn-close');
            if (close) {
                close.classList.add('ms-0');
                head.insertBefore(btn, close);
            } else {
                head.appendChild(btn);
            }
        }
        modalEl.addEventListener('hidden.bs.modal', () => {
            current = null;
            if (btn) btn.hidden = true;
            setUrl(null);
        });
        return {
            show(hash) {
                const h = String(hash || '').toLowerCase();
                current = /^[0-9a-f]{40}$/.test(h) ? h : null;
                if (btn) btn.hidden = !current;
                setUrl(current);
            },
            clear() { current = null; if (btn) btn.hidden = true; setUrl(null); },
        };
    }

    function promptPassword(title, message, opts = {}) {
        return promptModal({
            title: title || t.key('js.common.confirm'),
            label: t.key('js.common.admin_password'),
            hint: message || '',
            password: true,
            okLabel: opts.okLabel || t.key('js.common.confirm'),
            danger: !!opts.danger,
            body: opts.body,
        });
    }

    const isForever = (end) => Number(end) > 4070822400;
    const untilWords = (end) => !end || isForever(end) ? t.key('js.moderation.for_ever') : t.key('js.moderation.until', { date: fmtDate(end) });
    function heldBack(a) {
        const out = [];
        if (a.banned) out.push(!a.banned_until ? t.key('js.users.ban_no_end') : isForever(a.banned_until) ? t.key('js.users.until_lifted') : t.key('js.users.ban_until', { date: fmtDate(a.banned_until) }));
        if (a.muted_until) out.push(isForever(a.muted_until) ? t.key('js.users.mute_lifted') : t.key('js.users.mute_until', { date: fmtDate(a.muted_until) }));
        return out;
    }
    function moderationError(r) {
        const key = 'js.moderation.err_' + ((r && r.error) || 'failed');
        return r && r.message ? r.message : t.key(t.has(key) ? key : 'js.moderation.err_failed');
    }
    const handledWords = (r) => t.key('js.creport.err_handled', { what: t.key('js.creport.outcome_' + (r.outcome || 'closed')), user: r.by || '—', at: fmtDate(r.at) });
    async function sendPenalty(send) {
        const r = await send({});
        if (!r || r.error !== 'would_shorten') return r;
        const sure = await confirmAction(t.key('js.moderation.shorten_title'), t.key('js.moderation.shorten_' + r.what, { now: untilWords(r.until), new: untilWords(r.new) }),
            { danger: true, okLabel: t.key('js.moderation.shorten_ok') });
        return sure ? send({ shorten: true }) : { error: 'kept' };
    }
    function daysField(max, label) {
        const input = el('input', { type: 'number', min: '1', max: String(max), className: 'form-control form-control-sm bg-dark text-light border-secondary mod-days', 'aria-label': label });
        const box = el('input', { type: 'checkbox' });
        const sync = () => { input.disabled = box.checked; };
        box.addEventListener('change', sync);
        return {
            el: el('div', { className: 'mod-days-field' }, [input, el('label', { className: 'search-check' }, [box, el('span', { className: 'search-check-box', 'aria-hidden': 'true' }), ' ', t.key('js.moderation.for_ever')])]),
            input,
            get: () => box.checked ? 0 : (/^\d+$/.test(input.value) && Number(input.value) >= 1 && Number(input.value) <= max ? Number(input.value) : null),
            set: (days) => { box.checked = days === 0; input.value = days ? String(days) : ''; sync(); },
        };
    }

    function notLoaded(r, retry) {
        const why = String((r && r.error) || '');
        return el('div', { className: 'text-danger py-3' }, [t.key('js.reports.load_failed'), /\s/.test(why) ? ' ' : null, /\s/.test(why) ? r.error : null, ' ',
            el('button', { type: 'button', className: 'btn btn-sm btn-outline-info ms-2', onclick: retry }, [Dom.glyph('bi-arrow-clockwise'), ' ', t.key('js.common.try_again')])]);
    }
    async function withBusy(btn, run) {
        if (btn.disabled) return;
        btn.disabled = true;
        try { return await run(); } finally { btn.disabled = false; }
    }

    async function busyWith(btn, words, run) {
        const face = [...btn.childNodes];
        btn.disabled = true;
        btn.replaceChildren(el('span', { className: 'spinner-border spinner-border-sm', 'aria-hidden': 'true' }), ' ', t.child(words));
        try { return await run(); } finally { btn.replaceChildren(...face); btn.disabled = false; }
    }

    const askHere = (btn, question, run) => askInPlace(btn, question, run, { stay: true, yes: 'btn btn-sm btn-danger', no: 'btn btn-sm btn-outline-secondary' });

    async function withPassword(title, message, send, opts) {
        for (let hint = message; ;) {
            const password = await promptPassword(title, hint, opts);
            if (password === null) return null;
            const r = await send(password);
            if (r.__status !== 403 || !(r.attempts_left > 0)) return r;
            hint = r.error;
        }
    }

    function askBeforeLeaving(url) {
        const box = document.createElement('div');
        box.className = 'leave-modal';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        const inner = el('div', { className: 'leave-box' }, [
            el('h2', { text: t.key('js.common.leave_title') }),
            el('p', { text: t.key('js.common.leave_body') }),
            el('code', { className: 'leave-url', text: url }),
        ]);
        const acts = el('div', { className: 'leave-acts' });
        const cancel = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary', text: t.key('js.common.leave_stay') });
        const go = el('a', { className: 'btn btn-sm btn-outline-warning', href: url, target: '_blank',
                             rel: 'nofollow noopener noreferrer ugc', text: t.key('js.common.leave_open') });
        const close = () => { if (box.parentNode) box.parentNode.removeChild(box); document.removeEventListener('keydown', onEsc, true); };
        function onEsc(e) {
            if (e.key !== 'Escape') return;
            e.preventDefault();
            e.stopImmediatePropagation();
            close();
        }
        cancel.addEventListener('click', close);
        go.addEventListener('click', close);
        acts.appendChild(cancel); acts.appendChild(go);
        inner.appendChild(acts);
        box.appendChild(inner);
        closeOnBackdrop(box, close);
        document.body.appendChild(box);
        document.addEventListener('keydown', onEsc, true);
        cancel.focus();
    }

    document.addEventListener('click', function (e) {
        const a = e.target && e.target.closest ? e.target.closest('a[data-external]') : null;
        if (!a) return;
        const href = a.getAttribute('href') || '';
        if (!/^https?:\/\//i.test(href)) return;
        e.preventDefault();
        askBeforeLeaving(href);
    }, true);

    function emptyState(text, icon, hint) {
        return el('div', { className: 'empty-state' }, [Dom.glyph(icon || 'bi-inbox'), Dom.tag('div', 'es-text', text), hint ? Dom.tag('div', 'es-hint', hint) : null]);
    }

    const DEBOUNCE = { sort: 1200, search: 400 };
    const debounce = Dom.debounce;

    function waiting(page, part, n) {
        const b = document.querySelector('[data-waits-page="' + page + '"]');
        if (!b || !part) return;
        const parts = JSON.parse(b.dataset.waits || '{}');
        parts[part] = Math.max(0, Math.floor(Number(n)) || 0);
        b.dataset.waits = JSON.stringify(parts);
        const total = Object.values(parts).reduce((sum, v) => sum + v, 0);
        b.textContent = total ? String(total) : '';
        b.classList.toggle('d-hidden', !total);
        const all = document.getElementById('admin-menu-sum');
        if (!all) return;
        const sum = [...document.querySelectorAll('[data-waits-page]')].reduce((n, x) => n + (Number(x.textContent) || 0), 0);
        all.textContent = sum ? String(sum) : '';
        all.classList.toggle('d-hidden', !sum);
    }

    document.addEventListener('DOMContentLoaded', () => {
        const btn = document.getElementById('admin-menu-btn'), menu = document.getElementById('admin-menu');
        if (btn && menu) btn.addEventListener('click', () => btn.setAttribute('aria-expanded', String(menu.classList.toggle('is-open'))));
        document.querySelectorAll('.source-tabs, .settings-groups').forEach((row) => {
            const show = () => {
                const on = row.querySelector('.active');
                if (on && row.scrollWidth > row.clientWidth) row.scrollLeft = on.offsetLeft - row.offsetLeft - (row.clientWidth - on.offsetWidth) / 2;
            };
            show();
            row.addEventListener('click', () => requestAnimationFrame(show));
        });
    });

    function resizableDialog(modal, key) {
        const dlg = modal ? modal.querySelector('.modal-dialog') : null;
        const content = dlg ? dlg.querySelector('.modal-content') : null;
        if (!content || content.querySelector('.dlg-grip')) return;
        const head = content.querySelector('.modal-header');
        const reset = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary dlg-size-reset', title: t.key('js.app.info_size_reset_tip'),
                                     'aria-label': t.key('js.app.info_size_reset') }, [Dom.glyph('bi-arrows-angle-contract')]);
        if (head) head.insertBefore(reset, head.querySelector('.btn-close'));
        Dom.resizable(content, { host: dlg, name: 'dlg', key, reset, min: [480, 300], gap: 48, from: 768 });
    }

    function fitWideCells(table) {
        const shown = [...table.rows[0].cells].filter((c) => c.getClientRects().length).reduce((n, c) => n + c.colSpan, 0);
        if (shown) table.querySelectorAll(':scope > tbody > tr > td[colspan]:only-child').forEach((c) => { c.colSpan = shown; });
    }

    function markOverflow() {
        if (typeof ResizeObserver !== 'function') return;
        const rows = new MutationObserver((seen) => new Set(seen.map((m) => m.target.closest('table'))).forEach(fitWideCells));
        const ro = new ResizeObserver((entries) => entries.forEach((e) => {
            const w = e.target.closest('.table-responsive') || e.target;
            w.classList.toggle('tbl-overflow', w.scrollWidth > w.clientWidth + 1);
            if (e.target.tHead) fitWideCells(e.target);
        }));
        document.querySelectorAll('.table-responsive').forEach((w) => {
            ro.observe(w);
            const tb = w.querySelector('table');
            if (!tb) return;
            ro.observe(tb);
            if (tb.tHead) rows.observe(tb, { childList: true, subtree: true });
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', markOverflow); else markOverflow();

    let sessionsModal = null;
    async function panelSessions() {
        if (!sessionsModal) {
            sessionsModal = el('div', { className: 'modal', tabindex: '-1', 'aria-labelledby': 'panel-sessions-title' }, [
                el('div', { className: 'modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable' }, [
                    el('div', { className: 'modal-content bg-dark text-light' }, [
                        el('div', { className: 'modal-header' }, [
                            el('h2', { className: 'modal-title h5', id: 'panel-sessions-title' }, [Dom.glyph('bi-display'), ' ', t.key('js.common.ps_title')]),
                            el('button', { type: 'button', className: 'btn-close btn-close-white', 'data-bs-dismiss': 'modal', 'aria-label': t('js.common.close') }),
                        ]),
                        el('div', { className: 'modal-body' }, [el('div', { className: 'ps-list' }), el('p', { className: 'text-muted small mb-0 mt-3 ps-note' })]),
                    ]),
                ]),
            ]);
            document.body.appendChild(sessionsModal);
            sessionsModal.addEventListener('hidden.bs.modal', () => { if (location.hash === '#panel-sessions') history.replaceState(null, '', location.pathname + location.search); });
        }
        bootstrap.Modal.getOrCreateInstance(sessionsModal).show();
        await panelSessionsLoad();
    }

    async function panelSessionsLoad() {
        const list = sessionsModal.querySelector('.ps-list');
        const r = await apiCall('admin/panel_sessions');
        if (!r || !r.success) { list.replaceChildren(notLoaded(r, panelSessionsLoad)); return; }
        list.replaceChildren(...r.sessions.map((s) => {
            const end = el('button', { type: 'button', className: 'btn btn-sm btn-outline-danger' }, t.key('js.common.ps_end'));
            end.addEventListener('click', () => withBusy(end, async () => {
                const done = await apiCall('admin/panel_sessions', 'POST', { op: 'end', id: s.id });
                showToast(done && done.success ? t.key('js.common.ps_ended') : ((done && done.error) || t.key('js.common.net_offline')), done && done.success ? 'success' : 'danger');
                await panelSessionsLoad();
            }));
            return el('div', { className: 'ps-row', 'data-id': s.id }, [
                el('div', { className: 'ps-what' }, [
                    el('strong', {}, s.name), ' ', s.account ? null : el('span', { className: 'badge bg-secondary' }, t.key('js.common.ps_own')),
                    el('div', {}, [s.device || t.key('js.common.ps_unknown'), s.ip ? ' · ' + s.ip : '']),
                    el('div', { className: 'text-muted small' }, [t.key('js.common.ps_since', { date: fmtDate(s.started) }), ' · ', t.key('js.common.ps_last', { date: fmtDate(s.seen) })]),
                ]),
                s.current ? el('span', { className: 'badge bg-info text-dark' }, t.key('js.common.ps_this')) : end,
            ]);
        }));
        sessionsModal.querySelector('.ps-note').replaceChildren(t.child(t.key(r.all ? 'js.common.ps_note_all' : 'js.common.ps_note_mine')));
    }
    document.querySelectorAll('[data-panel-sessions]').forEach((b) => b.addEventListener('click', panelSessions));
    window.addEventListener('hashchange', () => { if (location.hash === '#panel-sessions') panelSessions(); });
    if (location.hash === '#panel-sessions') panelSessions();

    document.querySelectorAll('[role="tablist"].source-tabs, .source-tabs > [role="tablist"]').forEach((bar) => {
        const sync = tabRow(bar, '.source-tab', (b) => b.classList.contains('active'), (b) => b.click());
        new MutationObserver(sync).observe(bar, { subtree: true, attributeFilter: ['class'] });
    });

    const shownLeft = document.querySelector('[data-panel-left]');
    if (shownLeft) sessionLeft(shownLeft.dataset.panelLeft);

    const snapSeen = new WeakSet();
    function snapIcons(root) {
        const dpr = window.devicePixelRatio || 1;
        const icons = [...(root || document).querySelectorAll(':is(.wl-actions, .th-actions) .btn > .bi:only-child')];
        const shifts = icons.map(i => {
            const r = i.parentElement.getBoundingClientRect();
            const l = r.left * dpr, w = r.width * dpr;
            return r.width ? (Math.round(l) + Math.round(l + w) - 2 * l - w) / 2 / dpr : 0;
        });
        icons.forEach((i, k) => i.style.setProperty('--bi-dx', shifts[k].toFixed(3) + 'px'));
        const table = root && root.closest ? root.closest('table') : null;
        if (table && 'ResizeObserver' in window && !snapSeen.has(table)) {
            snapSeen.add(table);
            new ResizeObserver(debounce(() => snapIcons(table), 100)).observe(table);
        }
    }
    window.addEventListener('resize', debounce(() => snapIcons(document), 150));

    Object.assign(AdminCommon, { el, fmtBytes, apiCall, promptModal, momentOf, showToast, badge, heldBack, askHere, sendPenalty, handledWords, moderationError, may, poll, quietly, adminLoginUrl, esc, kv, iconBtn, stateRow, emptyState, DEBOUNCE, debounce, snapIcons, confirmAction, promptPassword, withPassword, withBusy, busyWith, notLoaded, isForever, untilWords, daysField, dialogAlert, makeSortStack, renderPagination, fmtDate, fmtDateFull, fmtAgo, copyToClipboard, hashFromUrl, bindHashModal, bindSearchClear, settle, busyDot, waiting, resizableDialog });
})();
