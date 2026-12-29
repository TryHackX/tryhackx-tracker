(function () {
    'use strict';

    const form = document.getElementById('settings-form');
    const A = window.AdminCommon;
    if (!form || !A) return;
    const { apiCall, el, showToast, confirmAction } = A;
    const $ = (id) => document.getElementById(id);
    const marks = JSON.parse($('settings-marks').textContent);
    const KEPT = 'settings-unsaved';

    function values() {
        const out = {};
        new FormData(form).forEach((v, k) => { out[k] = String(v).replace(/\r\n?/g, '\n'); });
        if ($('health-token-clear').checked) out.health_token = '';
        else if (!out.health_token) delete out.health_token;
        out.donation_fields = window.SettingsParts.donations();
        const plan = window.SettingsParts.plan();
        if (plan) out.tracker_schedule = plan;
        const ranges = [...document.querySelectorAll('.tl-range-check')];
        if (ranges.length) out.stats_timeline_ranges = ranges.filter((c) => c.checked).map((c) => c.value).join(',');
        return out;
    }
    const NOT_KEPT = 'button, [type="password"], [type="search"], [data-secret], .donation-field-row *';
    function eachControl(use) {
        let nameless = 0;
        for (const c of form.elements) if (!c.matches(NOT_KEPT)) use(c, c.id || c.name || '#' + nameless++);
    }
    function controls() {
        const out = new Map();
        eachControl((c, key) => out.set(key, c.type === 'checkbox' ? c.checked : c.value));
        return out;
    }
    function putBack(saved, donations) {
        const all = new Map();
        eachControl((c, key) => all.set(key, c));
        const order = ([key]) => (all.get(key).type === 'hidden' ? 1 : 0);
        saved.filter(([key]) => all.has(key)).sort((x, y) => order(x) - order(y)).forEach(([key, value]) => {
            const c = all.get(key);
            if (c.type === 'checkbox') c.checked = value; else c.value = value;
            c.dispatchEvent(new Event('input', { bubbles: true }));
            c.dispatchEvent(new Event('change', { bubbles: true }));
        });
        if (donations === undefined) return;
        window.SettingsParts.setDonations(donations);
    }

    form.noValidate = true;
    let start = values(), startControls = controls();
    const pick = (from, keys) => Object.fromEntries(keys.filter((k) => from[k] !== undefined).map((k) => [k, from[k]]));
    const changed = (now = values()) => Object.keys(now).filter((k) => now[k] !== start[k]);
    const changedControls = () => [...controls()].filter(([key, value]) => startControls.get(key) !== value);

    const cellOf = (key) => form.querySelector('[data-setting="' + key + '"]');
    function controlOf(key) {
        const own = form.elements[key];
        if (own && own.type !== 'hidden' && own.offsetParent !== undefined && own.matches) return own;
        const cell = cellOf(key) || (own && own.closest && own.closest('.row > div, .settings-section'));
        return cell ? cell.querySelector('input:not([type="hidden"]), select, textarea') : null;
    }
    function nameOf(key) {
        const own = form.elements[key], at = cellOf(key) || (own && own.closest ? own : null);
        const label = form.querySelector('label[for="set-' + key + '"]') || (cellOf(key) && cellOf(key).querySelector('label, .form-label'))
            || (at && at.closest('.row > div') && at.closest('.row > div').querySelector('label, .form-label'));
        if (!label) return (at && at.closest('.settings-section') && at.closest('.settings-section').dataset.title) || key;
        const words = label.cloneNode(true);
        words.querySelectorAll('small, .badge, i').forEach((x) => x.remove());
        return words.textContent.replace(/\s+/g, ' ').trim() || key;
    }
    const names = (keys) => [...new Set(keys.map(nameOf))];
    function show(key) {
        const c = controlOf(key);
        if (!c) return null;
        window.SettingsPage.reveal(c);
        c.scrollIntoView({ block: 'center' });
        c.focus({ preventScroll: true });
        return c;
    }

    const secret = (key) => { const c = form.elements[key]; return !!(c && c.matches && c.matches('[data-secret], [type="password"]')); };
    function plain(key) {
        const c = form.elements[key];
        return c && c.matches && c.matches('input:not([type="hidden"]):not([type="radio"]), select, textarea') && !secret(key) ? c : null;
    }
    function said(key, value) {
        if (secret(key)) return t.key('js.settings.hidden_value');
        const c = plain(key), option = c && c.matches('select') ? [...c.options].find((o) => o.value === value) : null;
        if (option) return option.textContent.trim();
        if (c && c.type === 'checkbox') return t.key(value === '1' || value === 'on' ? 'js.settings.is_on' : 'js.settings.is_off');
        return short(value);
    }
    const fromTo = (key, from, to) => el('span', { className: 'settings-from-to' }, [el('span', {}, said(key, from)), ' → ', el('strong', {}, said(key, to))]);
    function setValue(key, value) {
        const c = plain(key);
        if (!c) return false;
        if (c.type === 'checkbox') c.checked = value === '1' || value === 'on'; else c.value = value;
        c.dispatchEvent(new Event('input', { bubbles: true }));
        c.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
    }

    const note = $('settings-alert');
    function say(kind, ...parts) {
        note.replaceChildren();
        if (!kind) return;
        note.append(el('div', { className: 'alert alert-' + kind + ' settings-note', role: kind === 'danger' ? 'alert' : 'status' }, [
            el('div', { className: 'settings-note-text' }, parts),
            el('button', { type: 'button', className: 'btn-close btn-close-white', 'aria-label': t.key('js.common.close'), onclick: () => say(null) }),
        ]));
    }

    const count = el('button', { type: 'button', className: 'settings-bar-count', 'aria-expanded': 'false' });
    const list = el('div', { className: 'settings-bar-list d-hidden' });
    const discard = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary' }, t.key('js.settings.discard'));
    const saveNow = el('button', { type: 'button', className: 'btn btn-sm btn-primary' }, t.key('js.common.save'));
    const bar = el('div', { className: 'settings-bar d-hidden', role: 'region', 'aria-label': t.key('js.settings.unsaved_region') }, [
        list, el('div', { className: 'settings-bar-row' }, [count, el('div', { className: 'settings-bar-acts' }, [discard, saveNow])]),
    ]);
    note.after(bar);

    function paint() {
        const keys = changed();
        markDefaults();
        bar.classList.toggle('d-hidden', keys.length === 0);
        count.replaceChildren(Dom.glyph('bi-pencil-square'), el('span', {}, t.key('js.settings.unsaved', { n: keys.length })));
        if (list.classList.contains('d-hidden')) return;
        const now = values();
        list.replaceChildren(...keys.map((k) => el('div', { className: 'settings-bar-item' }, [
            el('button', { type: 'button', className: 'settings-bar-name', onclick: () => show(k) }, nameOf(k)),
            fromTo(k, start[k] ?? '', now[k]),
            plain(k) ? el('button', { type: 'button', className: 'btn btn-sm settings-bar-back', 'aria-label': t.key('js.settings.put_back_one', { name: nameOf(k) }), title: t.key('js.settings.put_back'),
                onclick: () => { setValue(k, start[k] ?? ''); paint(); } }, Dom.glyph('bi-arrow-counterclockwise')) : null,
        ])));
    }
    let wait = 0;
    const later = () => { clearTimeout(wait); wait = setTimeout(paint, 120); };
    count.addEventListener('click', () => {
        const open = list.classList.toggle('d-hidden') === false;
        count.setAttribute('aria-expanded', String(open));
        paint();
    });
    form.addEventListener('input', later);
    form.addEventListener('change', later);
    form.addEventListener('click', later);
    discard.addEventListener('click', async () => {
        if (!await confirmAction(t.key('js.settings.discard_title'), names(changed()).slice(0, 12).join(', '), { okLabel: t.key('js.settings.discard') })) return;
        const was = startControls;
        putBack(changedControls().map(([key]) => [key, was.get(key)]).filter(([, value]) => value !== undefined), start.donation_fields);
        form.querySelectorAll('input[data-secret]').forEach((c) => { c.value = ''; c.dispatchEvent(new Event('input', { bubbles: true })); });
        $('health-token-clear').checked = false;
        clearRefusal();
        paint();
    });

    let defaults = null;
    const only = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary settings-only', 'aria-pressed': 'false', hidden: '' });
    $('settings-search-count').before(only);
    only.addEventListener('click', () => {
        const on = form.classList.toggle('settings-only-changed');
        only.setAttribute('aria-pressed', String(on));
        only.classList.toggle('active', on);
    });
    function markDefaults() {
        if (!defaults) return;
        let n = 0;
        Object.entries(defaults).forEach(([key, value]) => {
            const c = plain(key);
            if (!c) return;
            const cell = c.closest('.row > div, [data-setting]'), is = c.type === 'checkbox' ? (c.checked ? '1' : '0') : c.value.replace(/\r\n?/g, '\n');
            if (!cell) return;
            let mark = cell.querySelector('.settings-default[data-for="' + key + '"]');
            const other = is !== String(value).replace(/\r\n?/g, '\n');
            if (other) n++;
            if (other && !mark) {
                const words = t.key('js.settings.not_default', { value: said(key, String(value)) || '—' });
                mark = el('button', { type: 'button', className: 'settings-default', 'data-for': key, title: words, 'aria-label': words, onclick: () => { setValue(key, String(value)); c.focus(); paint(); } },
                    Dom.glyph('bi-arrow-counterclockwise'));
                const label = cell.querySelector('label[for="' + CSS.escape(c.id) + '"]') || cell.querySelector('label, .form-label');
                if (label) label.after(mark); else cell.prepend(mark);
            } else if (!other && mark) mark.remove();
            cell.classList.toggle('is-other', !!cell.querySelector('.settings-default'));
        });
        only.hidden = false;
        only.replaceChildren(t.child(t.key('js.settings.only_changed', { n })));
    }
    document.addEventListener('settings:defaults', (e) => { defaults = e.detail; paint(); });

    const historyBox = $('settingsHistoryModal');
    function bringBefore(entry) {
        const lost = [];
        Object.entries(entry.changes).forEach(([key, pair]) => {
            if (!pair) { lost.push(key); return; }
            if (key === 'donation_fields') { putBack([], pair[0] || '[]'); return; }
            if (!setValue(key, pair[0])) lost.push(key);
        });
        bootstrap.Modal.getOrCreateInstance(historyBox).hide();
        list.classList.remove('d-hidden');
        count.setAttribute('aria-expanded', 'true');
        paint();
        if (!changed().length) { showToast(t.key('js.settings.before_same'), 'info'); return; }
        say('warning', t.key('js.settings.before_ready'), lost.length ? el('div', { className: 'mt-1' }, [t.key('js.settings.before_by_hand'), ' ', names(lost).join(', ')]) : '');
    }
    async function openHistory() {
        const into = $('settings-history-list');
        into.replaceChildren(t.child(t.key('js.settings.history_loading')));
        bootstrap.Modal.getOrCreateInstance(historyBox).show();
        const r = await apiCall('admin/settings_history');
        if (!r.success) { into.replaceChildren(t.child(r.error || t.key('js.settings.save_error'))); return; }
        if (!r.entries.length) { into.replaceChildren(t.child(t.key('js.settings.history_none'))); return; }
        into.replaceChildren(...r.entries.map((entry, i) => {
            const keys = Object.keys(entry.changes), all = names(keys);
            return el('details', { className: 'settings-save-entry', open: i === 0 }, [
                el('summary', {}, [el('time', { text: A.fmtDateFull(entry.at) }), ' ', entry.who, el('span', { className: 'settings-save-what' }, all.slice(0, 3).join(', ') + (all.length > 3 ? ' +' + (all.length - 3) : ''))]),
                el('ul', {}, keys.map((k) => el('li', {}, [nameOf(k), ': ', entry.changes[k] ? fromTo(k, entry.changes[k][0], entry.changes[k][1]) : t.key('js.settings.secret_changed')]))),
                el('button', { type: 'button', className: 'btn btn-sm btn-outline-info', onclick: () => bringBefore(entry) }, t.key('js.settings.bring_before')),
            ]);
        }));
    }
    $('settings-history-open').addEventListener('click', openHistory);

    let leaving = false;
    function keep(except = []) {
        const left = new Set();
        eachControl((c, key) => {
            const cell = c.closest('[data-setting]');
            if (except.includes(c.name) || (cell && except.includes(cell.dataset.setting))) left.add(key);
        });
        const mine = changedControls().filter(([key]) => !left.has(key));
        const now = values();
        const donations = now.donation_fields !== start.donation_fields ? now.donation_fields : undefined;
        try {
            if (mine.length || donations !== undefined) sessionStorage.setItem(KEPT, JSON.stringify({ at: Date.now(), controls: mine, donations }));
            else sessionStorage.removeItem(KEPT);
        } catch (e) { }
    }
    function reload(ms = 0, except = []) {
        setTimeout(() => { keep(except); leaving = true; location.reload(); }, ms);
    }
    document.addEventListener('panel:signedout', () => { keep(); leaving = true; });
    window.addEventListener('beforeunload', (e) => {
        if (leaving || !changed().length) return;
        e.preventDefault();
        e.returnValue = '';
    });
    (function bringBack() {
        let kept = null;
        try { kept = JSON.parse(sessionStorage.getItem(KEPT) || 'null'); sessionStorage.removeItem(KEPT); } catch (e) { }
        if (!kept || Date.now() - kept.at > 12 * 3600 * 1000) return;
        putBack(kept.controls, kept.donations);
        paint();
        if (changed().length) showToast(t.key('js.settings.brought_back', { n: changed().length }), 'info');
    })();

    let refused = null;
    function clearRefusal() {
        if (!refused) return;
        refused.control.classList.remove('is-invalid');
        if (refused.hint) refused.control.setAttribute('aria-describedby', refused.hint); else refused.control.removeAttribute('aria-describedby');
        refused.text.remove();
        refused = null;
    }
    function refuse(key, error) {
        const c = show(key);
        if (!c) { say('danger', nameOf(key), ': ', error); return; }
        const text = el('div', { className: 'invalid-feedback d-block', id: 'settings-refused' }, error);
        c.classList.add('is-invalid');
        const hint = c.getAttribute('aria-describedby');
        c.setAttribute('aria-describedby', [text.id, hint].filter(Boolean).join(' '));
        c.after(text);
        refused = { control: c, text, hint };
        c.addEventListener('input', clearRefusal, { once: true });
        say('danger', nameOf(key), ': ', error);
    }

    const box = $('settingsConfirmModal');
    const boxNote = $('settings-confirm-alert');
    let more = {};
    let busy = false;

    async function save(extra = {}) {
        if (busy) return;
        const mine = new Set(changedControls().map(([key]) => key));
        let bad = null;
        eachControl((c, key) => { if (!bad && mine.has(key) && c.willValidate && !c.validity.valid) bad = c; });
        if (bad) { window.SettingsPage.reveal(bad); bad.scrollIntoView({ block: 'center' }); bad.reportValidity(); return; }
        const now = values(), nowControls = controls(), keys = changed(now);
        clearRefusal();
        say(null);
        if (!keys.length) { showToast(t.key('js.settings.nothing_to_save'), 'info'); return; }
        more = extra;
        busy = true;
        [saveNow, form.querySelector('#settings-save-row button')].forEach((b) => { if (b) b.disabled = true; });
        let r;
        try {
            r = await apiCall('admin/save_settings', 'POST', Object.assign(pick(now, keys), { seen: pick(marks, keys) }, extra));
        } finally {
            busy = false;
            [saveNow, form.querySelector('#settings-save-row button')].forEach((b) => { if (b) b.disabled = false; });
        }
        if (r.success) { saved(r, now, nowControls); return; }
        if (r.reauth_required && !extra.confirm_password) { askPassword(r.reauth_keys || []); return; }
        if (box.classList.contains('show') && !r.signed_out && !r.field && r.code !== 'changed') {
            boxNote.replaceChildren(el('div', { className: 'alert alert-danger py-1 px-2 modal-alert-sm' }, r.error || t.key('js.settings.save_error')));
            return;
        }
        closeBox();
        if (r.code === 'changed') { moved(r.changed || {}); return; }
        if (r.__expired || r.signed_out) {
            say('warning', t.key('js.settings.session_over'), ' ', el('a', { href: A.adminLoginUrl(true), className: 'alert-link' }, t.key('js.common.sign_in_again')));
            return;
        }
        if (r.field) { refuse(r.field, r.error); return; }
        say('danger', r.error || t.key('js.settings.save_error'));
    }

    function saved(r, now, nowControls) {
        closeBox();
        leaving = false;
        start = now;
        startControls = nowControls;
        Object.assign(marks, r.seen || {});
        if (r.applied && r.applied.admin_login_path) document.body.dataset.loginPath = r.applied.admin_login_path;
        form.querySelectorAll('input[data-secret]').forEach((c) => {
            const cleared = c.name === 'health_token' && now.health_token === '';
            if (c.value === '' && !cleared) return;
            t.attr(c, 'placeholder', cleared ? 'settings.health_token_ph' : 'settings.secret_set');
            if (c.name === 'health_token') $('health-token-off').hidden = cleared;
            c.value = '';
            c.dataset.stored = cleared ? '' : '1';
            start[c.name] = '';
            c.dispatchEvent(new Event('input', { bubbles: true }));
        });
        delete start.health_token;
        $('health-token-clear').checked = false;

        const words = [];
        Object.entries(r.adjusted || {}).forEach(([key, a]) => {
            const c = form.elements[key];
            if (c && c.type !== 'hidden' && c.matches && values()[key] === now[key]) {
                c.value = a.value;
                c.dispatchEvent(new Event('input', { bubbles: true }));
                start[key] = values()[key];
                startControls.set(c.id || c.name, c.value);
                c.classList.add('settings-adjusted');
                setTimeout(() => c.classList.remove('settings-adjusted'), 6000);
            }
            words.push(el('li', {}, [nameOf(key), ': ', a.left_out ? t.key('js.settings.left_out', { list: a.left_out.join(', ') }) : t.key('js.settings.stored_as', { value: short(a.value) })]));
        });
        paint();
        if (!words.length && !r.warning) { showToast(t.key('js.settings.saved'), 'success'); return; }
        say('warning', r.warning ? [r.warning] : t.key('js.settings.saved_adjusted'), words.length ? el('ul', { className: 'mb-0' }, words) : '');
    }
    const short = (v) => (v === '' ? '—' : v.length > 80 ? v.slice(0, 80) + '…' : v.replace(/\n/g, ', '));

    function closeBox() {
        const open = bootstrap.Modal.getInstance(box);
        if (open && box.classList.contains('show')) { document.activeElement.blur(); open.hide(); }
    }
    function askPassword(keys) {
        $('settings-confirm-body').replaceChildren(t.key('js.settings.password_for'), keys.length ? ' ' + names(keys).join(', ') + '.' : '');
        $('settings-confirm-password').value = '';
        boxNote.replaceChildren();
        bootstrap.Modal.getOrCreateInstance(box).show();
    }
    $('settings-confirm-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const button = e.target.querySelector('button[type="submit"]');
        button.disabled = true;
        boxNote.replaceChildren();
        await save(Object.assign({}, more, { confirm_password: $('settings-confirm-password').value }));
        button.disabled = false;
    });

    function moved(theirs) {
        const keys = Object.keys(theirs), now = values(), m = $('settingsMovedModal');
        $('settings-moved-list').replaceChildren(...keys.map((k) => el('tr', {}, [
            el('td', { text: nameOf(k) }), el('td', { className: 'text-break', text: short(theirs[k]) }), el('td', { className: 'text-break', text: short(now[k] ?? '') }),
        ])));
        const modal = bootstrap.Modal.getOrCreateInstance(m);
        $('settings-moved-mine').onclick = () => { modal.hide(); save(Object.assign({}, more, { overwrite: true })); };
        $('settings-moved-theirs').onclick = () => { modal.hide(); reload(0, keys); };
        modal.show();
    }

    form.addEventListener('submit', (e) => { e.preventDefault(); save(); });
    saveNow.addEventListener('click', () => save());
    document.addEventListener('keydown', (e) => {
        if (!(e.ctrlKey || e.metaKey) || e.altKey || e.shiftKey || e.key.toLowerCase() !== 's') return;
        e.preventDefault();
        if (!document.querySelector('.modal.show')) save();
    });

    window.SettingsSave = { reload, unsaved: () => changed().length };
    paint();
})();
