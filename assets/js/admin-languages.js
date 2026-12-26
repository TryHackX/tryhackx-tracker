(function () {
    'use strict';

    const { apiCall, el, showToast, confirmAction } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const body = $('lang-body');
    if (!body) return;

    let langs = [];
    let known = [];
    let pending = null;
    let picked = null;
    let dupSource = null;

    const fmt = (n) => t.num(Number(n || 0));

    async function load() {
        const d = await apiCall('admin/languages');
        if (d.error) { showToast(d.error, 'danger'); return; }
        langs = d.languages || [];
        known = d.known || [];
        render(d);
    }

    function toggle(l, scope, on, disabled, title) {
        const wrap = el('div', { className: 'form-check form-switch mb-0' });
        const cb = el('input', { className: 'form-check-input' });
        cb.type = 'checkbox';
        cb.checked = !!on;
        cb.disabled = !!disabled;
        cb.id = 'lang-' + scope + '-' + l.code;
        if (title) cb.title = title;
        cb.setAttribute('aria-label', t.key('js.languages.scope_aria', { scope: ({ enabled: t.key('js.languages.scope_enabled'), switcher: t.key('js.languages.scope_switcher'), users: t.key('js.languages.scope_users') })[scope], name: l.name }));
        cb.addEventListener('change', () => flip(l.code, scope, cb.checked, cb));
        wrap.appendChild(cb);
        return wrap;
    }

    async function flip(code, scope, on, cb) {
        cb.disabled = true;
        const d = await apiCall('admin/languages', 'POST', { op: 'toggle', code, scope, enabled: on });
        if (d.error) {
            showToast(d.error, 'danger');
            cb.checked = !on;
        }
        cb.disabled = false;
        load();
    }

    function render(d) {
        body.textContent = '';
        const sel = $('set-default_language'), chosen = sel.value;
        const on = langs.filter(l => l.enabled);
        [...sel.options].forEach(o => { if (o.value !== 'auto' && o.value !== chosen && !on.some(l => l.code === o.value)) o.remove(); });
        on.forEach(l => { if (![...sel.options].some(o => o.value === l.code)) sel.appendChild(el('option', { value: l.code, text: l.name + ' (' + l.code.toUpperCase() + ')' })); });

        $('lang-ref').textContent = t.key('js.languages.ref_strings', { n: fmt(d.reference) });
        $('lang-writable').classList.toggle('d-none', !!d.writable);

        langs.forEach(l => {
            const tr = el('tr', { 'data-id': l.code });

            const name = el('td');
            name.appendChild(el('div', { className: 'lang-name', text: l.name }));
            const badges = el('div', { className: 'lang-badges' });
            badges.appendChild(el('code', { className: 'lang-code', text: l.code }));
            if (l.builtIn) badges.appendChild(el('span', { className: 'wl-badge wl-b-muted', text: t.key('js.languages.ships_badge') }));
            if (l.code === d.default) badges.appendChild(el('span', { className: 'wl-badge wl-b-ok', text: t.key('js.languages.site_default_badge') }));
            if (l.broken) badges.appendChild(el('span', { className: 'wl-badge wl-b-bad', title: t.key('js.languages.broken_title', { code: l.code }), text: t.key('js.languages.broken_badge') }));
            if (l.rtl) badges.appendChild(el('span', { className: 'wl-badge wl-b-muted', title: t.key('js.languages.rtl_note'), text: t.key('js.languages.rtl_badge') }));
            name.appendChild(badges);
            tr.appendChild(name);

            const cov = el('td');
            const bar = el('div', { className: 'lang-cov' });
            const fill = el('i');
            fill.style.width = Math.min(100, l.coverage) + '%';
            if (l.coverage < 60) fill.className = 'low';
            else if (l.coverage < 95) fill.className = 'mid';
            bar.appendChild(fill);
            cov.appendChild(bar);
            cov.appendChild(el('div', { className: 'wl-small text-muted lang-cov-text' },
                [t.key('js.languages.cov_text', { pct: l.coverage, n: fmt(l.strings) }),
                 l.missing ? t.key('js.languages.cov_missing', { n: fmt(l.missing) }) : '']));
            tr.appendChild(cov);

            const on = el('td', { className: 'lang-col-sw' });
            on.appendChild(l.builtIn
                ? el('span', { className: 'lang-lock', title: t.key('js.languages.lock_title') }, [
                      Dom.glyph('bi-lock-fill')])
                : toggle(l, 'enabled', l.enabled, false));
            tr.appendChild(on);

            const sw = el('td', { className: 'lang-col-sw' });
            sw.appendChild(l.enabled ? toggle(l, 'switcher', l.switcher, false)
                                     : el('span', { className: 'text-muted', text: '—' }));
            tr.appendChild(sw);

            const us = el('td', { className: 'lang-col-sw' });
            us.appendChild(l.enabled ? toggle(l, 'users', l.users, false)
                                     : el('span', { className: 'text-muted', text: '—' }));
            tr.appendChild(us);

            const acts = el('td', { className: 'lang-col-acts' });
            const actsBox = el('div', { className: 'lang-acts' });
            const dup = el('button', { className: 'btn btn-sm btn-outline-secondary' });
            dup.type = 'button'; dup.title = t.key('js.languages.copy_title');
            dup.appendChild(Dom.glyph('bi-files'));
            dup.addEventListener('click', () => askDuplicate(l.code));
            if (!l.broken) actsBox.appendChild(dup);

            const exp = el('button', { className: 'btn btn-sm btn-outline-secondary' });
            exp.type = 'button'; exp.title = t.key('js.languages.download_title');
            exp.appendChild(Dom.glyph('bi-download'));
            exp.addEventListener('click', () => exportLang(l.code));
            if (!l.broken) actsBox.appendChild(exp);

            if (l.previous && !l.builtIn) {
                const back = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary', title: t.key('js.languages.restore_title', { n: fmt(l.previous.strings), when: window.AdminCommon.fmtDate(l.previous.at) }) },
                    [Dom.glyph('bi-arrow-counterclockwise')]);
                back.addEventListener('click', () => askRestore(l));
                actsBox.appendChild(back);
            }

            if (!l.builtIn) {
                const del = el('button', { className: 'btn btn-sm btn-outline-danger' });
                del.type = 'button'; del.title = t.key('js.languages.remove');
                del.appendChild(Dom.glyph('bi-trash'));
                del.addEventListener('click', () => askDelete(l));
                actsBox.appendChild(del);
            }
            acts.appendChild(actsBox);
            tr.appendChild(acts);
            body.appendChild(tr);
        });
    }

    async function exportLang(code) {
        const d = await apiCall('admin/languages&export=' + encodeURIComponent(code));
        if (d.error) { showToast(d.error, 'danger'); return; }
        const blob = new Blob([JSON.stringify({ code: d.code, strings: d.strings }, null, 2)],
                              { type: 'application/json' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'tracker-lang-' + code + '.json';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
    }

    function askDuplicate(source) {
        dupSource = source;
        $('ld-source').textContent = source.toUpperCase();
        $('ld-code').value = '';
        setMsg('ld-msg', '');
        bootstrap.Modal.getOrCreateInstance($('langDupModal')).show();
        setTimeout(() => $('ld-code').focus(), 200);
    }

    async function submitDuplicate() {
        const code = ($('ld-code').value || '').trim().toLowerCase();
        if (!/^[a-z]{2,3}$/.test(code)) { setMsg('ld-msg', t.key('js.languages.code_len')); return; }
        const d = await apiCall('admin/languages', 'POST', { op: 'duplicate', source: dupSource, code });
        if (d.error) { setMsg('ld-msg', d.error); return; }
        bootstrap.Modal.getOrCreateInstance($('langDupModal')).hide();
        showToast(d.message || t.key('js.languages.copied'), 'success');
        load();
    }

    async function askRestore(l) {
        const n = fmt(l.previous.strings);
        if (!(await confirmAction(t.key('js.languages.restore_ask', { name: l.name }), t.key('js.languages.restore_body', { now: fmt(l.strings), n }), { okLabel: t.key('js.languages.restore') }))) return;
        const d = await apiCall('admin/languages', 'POST', { op: 'restore', code: l.code });
        showToast(d.error || d.message, d.error ? 'danger' : 'success');
        load();
    }

    function openUpload() {
        $('lu-code').value = '';
        picked = null;
        $('lu-merge').checked = true;
        showMode();
        $('lu-file-info').textContent = '';
        Dom.fileNamed($('lu-drop'), null, 'js.languages.choose_file', 'js.languages.or_drop');
        $('lu-code-name').textContent = '';
        $('lu-pick-label').textContent = t.key('js.languages.choose_language');
        pending = null;
        setMsg('lu-msg', '');
        renderMenu();
        bootstrap.Modal.getOrCreateInstance($('langUploadModal')).show();
    }

    function renderMenu() {
        const menu = $('lu-menu');
        menu.textContent = '';
        const free = known.filter(l => !l.installed);
        const taken = known.filter(l => l.installed);
        const add = (list, header) => {
            if (!list.length) return;
            menu.appendChild(el('li', {}, [el('span', { className: 'h6 dropdown-header', text: header })]));
            list.forEach(l => {
                const a = el('button', { className: 'dropdown-item', type: 'button' }, [
                    el('span', { className: 'lang-dd-code', text: l.code }),
                    l.name,
                ]);
                a.addEventListener('click', () => { $('lu-code').value = l.code; onCode(); });
                menu.appendChild(el('li', {}, [a]));
            });
        };
        add(free, t.key('js.languages.menu_free'));
        add(taken, t.key('js.languages.menu_taken'));
        if (!menu.childNodes.length) {
            menu.appendChild(el('li', {}, [el('div', { className: 'dropdown-item-text wl-dd-note',
                text: t.key('js.languages.menu_all_installed') })]));
        }
    }

    function intlName(code) {
        if (typeof Intl === 'undefined' || typeof Intl.DisplayNames !== 'function') return null;
        for (const loc of [code, 'en']) {
            try {
                const n = new Intl.DisplayNames([loc], { type: 'language', fallback: 'none' }).of(code);
                if (n && n.toLowerCase() !== code.toLowerCase()) return n;
            } catch (_) { }
        }
        return null;
    }

    const present = () => langs.find(l => l.code === ($('lu-code').value || '').trim().toLowerCase() && !l.builtIn && !l.broken);
    function showMode() {
        const now = present();
        $('lu-mode').classList.toggle('d-none', !now);
        if (now) $('lu-mode-now').textContent = pending ? t.key('js.languages.mode_both', { n: fmt(now.strings), file: fmt(Object.keys(pending).length) }) : t.key('js.languages.mode_now', { n: fmt(now.strings) });
    }

    function onCode() {
        showMode();
        const code = ($('lu-code').value || '').trim().toLowerCase();
        const out = $('lu-code-name');
        out.className = 'wl-small mt-1';
        const picked = known.find(l => l.code === code);
        $('lu-pick-label').textContent = code
            ? (picked ? picked.name + ' (' + code.toUpperCase() + ')' : code.toUpperCase())
            : t.key('js.languages.choose_language');
        if (!code) { out.textContent = ''; return; }
        const k = known.find(l => l.code === code);
        if (langs.some(l => l.code === code && l.builtIn)) {
            out.textContent = t.key('js.languages.builtin_no_upload');
            out.className = 'wl-small text-warning';
        } else if (k && k.installed) {
            out.textContent = t.key('js.languages.already_installed', { name: k.name });
            out.className = 'wl-small text-info';
        } else if (k) {
            out.replaceChildren(Dom.glyph('bi-arrow-right'), ' ' + k.name);
            out.className = 'wl-small text-success';
        } else if (/^[a-z]{2,3}$/.test(code)) {
            const native = intlName(code);
            if (native) {
                out.replaceChildren(Dom.glyph('bi-arrow-right'), ' ' + native);
                out.className = 'wl-small text-success';
                $('lu-pick-label').textContent = native + ' (' + code.toUpperCase() + ')';
            } else {
                out.textContent = t.key('js.languages.accepted_no_name', { code: code.toUpperCase() });
                out.className = 'wl-small text-muted';
            }
        } else {
            out.textContent = t.key('js.languages.code_len_example');
            out.className = 'wl-small text-warning';
        }
        if (k && k.rtl) out.appendChild(el('div', { className: 'text-warning', text: t.key('js.languages.rtl_note') }));
    }

    async function onFile(file) {
        const info = $('lu-file-info');
        picked = file;
        pending = null;
        setMsg('lu-msg', '');
        Dom.fileNamed($('lu-drop'), file, 'js.languages.choose_file', 'js.languages.or_drop');
        showMode();
        info.textContent = '';
        if (!file) return;
        try {
            const parsed = JSON.parse(await Dom.readFile(file, 'text'));
            if (picked !== file) return;
            const strings = (parsed && typeof parsed === 'object' && parsed.strings) ? parsed.strings : parsed;
            const keys = Object.keys(strings || {});
            if (!keys.length) throw new Error('empty');
            pending = strings;
            info.textContent = t.key('js.languages.strings_read', { n: fmt(keys.length), file: file.name });
            if (parsed.code && !$('lu-code').value) {
                $('lu-code').value = String(parsed.code).toLowerCase();
                onCode();
            }
            showMode();
        } catch (e) {
            if (picked === file) info.textContent = t.key('js.languages.not_json');
        }
    }

    async function submitUpload() {
        const code = ($('lu-code').value || '').trim().toLowerCase();
        if (!/^[a-z]{2,3}$/.test(code)) { setMsg('lu-msg', t.key('js.languages.code_len')); return; }
        if (!pending) { setMsg('lu-msg', t.key('js.languages.pick_file_first')); return; }
        const now = present(), mode = $('lu-replace').checked ? 'replace' : 'merge', sent = Object.keys(pending).length;
        if (now && mode === 'replace' && sent < now.strings && !(await confirmAction(t.key('js.languages.replace_ask', { name: now.name }),
            t.key('js.languages.replace_body', { now: fmt(now.strings), n: fmt(sent) }), { okLabel: t.key('js.languages.replace_ok'), danger: true }))) return;
        const d = await apiCall('admin/languages', 'POST', { op: 'upload', code, mode, strings: pending });
        if (d.error) { setMsg('lu-msg', d.error); return; }
        bootstrap.Modal.getOrCreateInstance($('langUploadModal')).hide();
        showToast(d.message || t.key('js.languages.installed'), 'success');
        load();
    }

    async function askDelete(l) {
        const ok = await confirmAction(t.key('js.languages.remove_title', { name: l.name }),
            t.key('js.languages.remove_body', { code: l.code }),
            { okLabel: t.key('js.languages.remove'), danger: true });
        if (!ok) return;
        const d = await apiCall('admin/languages', 'POST', { op: 'delete', code: l.code });
        if (d.error) { showToast(d.error, 'danger'); return; }
        showToast(d.message || t.key('js.languages.removed'), 'success');
        load();
    }

    function setMsg(id, text) {
        const box = $(id);
        box.textContent = text || '';
        box.classList.toggle('d-none', !text);
    }

    $('lang-add').addEventListener('click', openUpload);
    $('lu-code').addEventListener('input', onCode);
    Dom.fileDrop($('lu-drop'), $('lu-file'), onFile);
    $('lu-submit').addEventListener('click', submitUpload);
    $('ld-submit').addEventListener('click', submitDuplicate);
    $('ld-code').addEventListener('keydown', (e) => { if (e.key === 'Enter') submitDuplicate(); });
    $('lang-template').addEventListener('click', () => exportLang('en'));

    load();
})();
