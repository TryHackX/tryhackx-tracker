(function () {
    'use strict';
    const { apiCall, el, badge, showToast, confirmAction, withPassword, withBusy } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const US = window.US;
    const { state, loadGroups, permWords } = US;

    function renderGroups() {
        const tb = $('gr-body');
        tb.textContent = '';
        state.groups.forEach(g => {
            const tr = el('tr', { 'data-id': g.id });
            const nameEl = el('strong', { text: g.name });
            if (g.color && /^#[0-9a-fA-F]{3,8}$/.test(g.color)) nameEl.style.color = g.color;
            tr.appendChild(el('td', { title: g.is_system ? t.key('js.users.system_title', { name: g.name, suffix: t.key('js.users.system_suffix') }) : g.name },
                [nameEl, g.is_system ? el('span', { className: 'text-muted wl-small', text: t.key('js.users.system_suffix') }) : null]));
            tr.appendChild(el('td', { className: 'font-mono wl-small', text: g.slug, title: g.slug }));
            tr.appendChild(el('td', { text: String(g.priority) }));
            tr.appendChild(el('td', { className: 'col-badge' }, g.is_default ? badge(t.key('js.users.default_badge'), 'wl-b-ok') : el('span', { className: 'text-muted', text: '—' })));
            tr.appendChild(el('td', { text: String(g.members) }));
            const permKeys = Object.keys(g.permissions || {});
            let permText = permKeys.length ? permKeys.join(', ') : t.key('js.users.none');
            if (g.slug === 'admin') {
                const given = permKeys.filter(k => state.consent.has(k));
                permText = given.length ? t.key('js.users.perms_admin', { list: given.join(', ') }) : t.key('js.users.perms_admin_none');
            }
            tr.appendChild(el('td', { className: 'wl-small text-muted', text: permText, title: permText }));
            const act = el('td', { className: 'th-actions' });
            const edit = el('button', { needs: 'admin/group_save', type: 'button', className: 'btn btn-sm btn-outline-info wl-act', title: t.key('js.common.edit') }, Dom.glyph('bi-pencil'));
            edit.addEventListener('click', async () => {
                await loadGroups();
                const now = state.groups.find(x => x.id === g.id);
                if (now) openGroupEditor(now); else showToast(t.key('js.users.group_gone'), 'danger');
            });
            act.appendChild(edit);
            if (g.recommended) {
                const rec = el('button', { needs: 'admin/group_recommended', type: 'button', className: 'btn btn-sm btn-outline-success wl-act gr-rec-btn',
                                           title: t.key('js.users.rec_btn'), 'aria-label': t.key('js.users.rec_btn'), dataset: { slug: g.slug } },
                               Dom.glyph('bi-magic'));
                rec.addEventListener('click', () => openRecommended(g));
                act.appendChild(rec);
            }
            if (!g.is_system) {
                const del = el('button', { needs: 'admin/group_delete', type: 'button', className: 'btn btn-sm btn-outline-danger wl-act', title: t.key('js.common.delete') }, Dom.glyph('bi-trash'));
                del.addEventListener('click', async () => {
                    if (!(await confirmAction(t.key('js.users.delete_group_title'), t.key('js.users.delete_group_body', { name: g.name, n: g.members }), { danger: true, okLabel: t.key('js.common.delete') }))) return;
                    const r = await apiCall('admin/group_delete', 'POST', { id: g.id });
                    if (r.success) { showToast(t.key('js.users.deleted')); loadGroups(); }
                    else showToast(r.error || t.key('js.users.delete_failed'), 'danger');
                });
                act.appendChild(del);
            }
            tr.appendChild(act);
            tb.appendChild(tr);
        });
        renderMatrix();
    }

    function renderMatrix() {
        const tbl = $('gr-matrix');
        if (!tbl) return;
        tbl.textContent = '';
        const groups = state.groups || [];
        const perms = Object.keys(state.permList || {});
        if (!groups.length || !perms.length) return;
        const thead = el('thead', {});
        const hr = el('tr', {}, [el('th', { text: t.key('js.users.matrix_permission') })]);
        groups.forEach(g => {
            const th = el('th', { className: 'gr-matrix-g', title: g.slug }, [g.name]);
            if (g.color && /^#[0-9a-fA-F]{3,8}$/.test(g.color)) th.style.color = g.color;
            hr.appendChild(th);
        });
        thead.appendChild(hr); tbl.appendChild(thead);
        const tbody = el('tbody', {});
        let section = '';
        perms.forEach(key => {
            const sec = key.startsWith('panel.') ? 'PANEL' : 'SITE';
            if (sec !== section) {
                section = sec;
                tbody.appendChild(el('tr', { className: 'gr-matrix-sec' }, [el('td', { colspan: String(groups.length + 1), text: sec === 'PANEL' ? t.key('js.users.matrix_panel') : t.key('js.users.matrix_site') })]));
            }
            const consent = state.consent.has(key);
            const tr = el('tr', { className: consent ? 'gr-matrix-consent' : null, dataset: { perm: key } }, [el('td', { title: permWords(key) }, [el('code', { text: key }),
                consent ? el('span', { className: 'gr-consent-badge', title: t.key('js.users.consent_title') }, t.key('js.users.consent_badge')) : null])]);
            groups.forEach(g => {
                const on = !!(g.permissions && g.permissions[key]);
                if (g.slug === 'admin' && !consent) {
                    tr.appendChild(el('td', { className: 'gr-matrix-c on blanket', dataset: { slug: g.slug } }, [
                        el('i', { className: 'bi bi-check-lg', title: t.key('js.users.blanket_cell', { group: g.name, key: key }) })]));
                    return;
                }
                tr.appendChild(el('td', { className: 'gr-matrix-c' + (on ? ' on' : ''), dataset: { slug: g.slug } }, [
                    on ? el('i', { className: 'bi bi-check-lg', title: t.key('js.users.matrix_has', { group: g.name, key: key }) }) : Dom.glyph('bi-dot gr-matrix-off')]));
            });
            tbody.appendChild(tr);
        });
        tbl.appendChild(tbody);
    }
    function geCount() {
        const box = $('ge-perms');
        if (!box) return;
        box.querySelectorAll('.ge-sec').forEach(sec => {
            const all = sec.querySelectorAll('input[data-perm]');
            const n = sec.querySelector('.ge-sec-n');
            if (n) n.textContent = [...all].filter(c => c.checked).length + ' / ' + all.length;
        });
        geNotBoth();
        const had = editGroup ? editGroup.permissions : {};
        const choices = [...box.querySelectorAll('input[data-perm]:not(:disabled)')];
        const plus = choices.filter(c => c.checked && !had[c.dataset.perm]).length, minus = choices.filter(c => !c.checked && had[c.dataset.perm]).length;
        const diff = $('ge-diff');
        diff.textContent = plus || minus ? t.key('js.users.perms_diff', { plus, minus }) : '';
        diff.classList.toggle('text-warning', minus > 0);
    }
    function geNotBoth() {
        const all = $('ge-default'), panel = [...$('ge-perms').querySelectorAll('input[data-perm^="panel."]')];
        const admin = !!editGroup && editGroup.slug === 'admin';
        const everybody = all.checked || !!editGroup && editGroup.is_start;
        all.disabled = !all.checked && (admin || panel.some(c => c.checked));
        if (!admin) panel.forEach(c => { c.disabled = everybody && !c.checked; });
        $('ge-default-why').textContent = all.disabled ? t.key('js.users.panel_not_default') : (everybody ? t.key('js.users.default_no_panel') : '');
    }
    let editGroup = null;
    function openGroupEditor(g) {
        editGroup = g;
        $('ge-title').textContent = g ? t.key('js.users.group_edit_title', { name: g.name }) : t.key('js.users.group_new');
        $('ge-name').value = g ? g.own.name : '';
        $('ge-slug').value = g ? g.slug : '';
        $('ge-slug').disabled = !!(g && g.is_system);
        $('ge-color').value = g ? g.color : '';
        const pick = $('ge-color-pick');
        if (pick) {
            pick.value = g && /^#[0-9a-f]{6}$/i.test(g.color || '') ? g.color : '#4a9eff';
            if (!pick.dataset.wired) {
                pick.dataset.wired = '1';
                pick.addEventListener('input', () => { $('ge-color').value = pick.value; });
                $('ge-color').addEventListener('input', () => { const v = $('ge-color').value.trim(); if (/^#[0-9a-f]{6}$/i.test(v)) pick.value = v; });
            }
        }
        $('ge-priority').value = g ? String(g.priority) : '0';
        $('ge-desc').value = g ? g.own.description : '';
        $('ge-default').checked = !!(g && g.is_default);
        $('ge-alert').textContent = '';
        const pre = $('ge-presets');
        if (pre) {
            pre.textContent = '';
            pre.appendChild(el('span', { className: 'wl-small text-muted me-1', text: t.key('js.users.presets_start_from') }));
            Object.entries(state.presets || {}).forEach(([key, p]) => {
                const b = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary ge-preset', title: t.find(p.about || '', 'a.users.rec_about_') },
                             [t.find(p.label || key, 'a.users.rec_name_')]);
                b.addEventListener('click', () => {
                    const set = new Set(p.perms || []);
                    $('ge-filter').value = '';
                    $('ge-filter').oninput();
                    $('ge-perms').querySelectorAll('input[data-perm]:not(:disabled)').forEach(cb => { cb.checked = set.has(cb.dataset.perm); });
                    geCount();
                });
                pre.appendChild(b);
            });
            const none = el('button', { type: 'button', className: 'btn btn-sm btn-outline-secondary ge-preset', title: t.key('js.users.presets_untick') }, [t.key('js.users.presets_none')]);
            none.addEventListener('click', () => { $('ge-perms').querySelectorAll('.form-check:not([hidden]) input[data-perm]:not(:disabled)').forEach(cb => { cb.checked = false; }); geCount(); });
            pre.appendChild(none);
        }
        const box = $('ge-perms');
        box.textContent = '';
        const isAdmin = !!(g && g.slug === 'admin');
        let note = $('ge-admin-note');
        if (!note) {
            note = el('p', { id: 'ge-admin-note', className: 'ge-admin-note wl-small' });
            box.parentNode.insertBefore(note, box);
        }
        note.textContent = isAdmin ? t.key('js.users.consent_admin_line') : '';
        note.hidden = !isAdmin;
        const secs = new Map();
        Object.keys(state.permList).forEach((key) => {
            const id = 'gp-' + key.replace(/\./g, '-');
            const consent = state.consent.has(key);
            const blanket = isAdmin && !consent;
            const wrap = el('div', { className: 'form-check' + (blanket ? ' ge-blanket' : '') + (consent ? ' ge-consent' : ''),
                                     title: blanket ? t.key('js.users.blanket_box') : (consent ? t.key('js.users.consent_title') : null) }, [
                el('input', { className: 'form-check-input', type: 'checkbox', id, dataset: { perm: key }, disabled: blanket }),
                el('label', { className: 'form-check-label', for: id }, [el('code', { text: key }),
                    consent ? el('span', { className: 'gr-consent-badge' }, t.key('js.users.consent_badge')) : null, ' — ', permWords(key)]),
            ]);
            wrap.querySelector('input').checked = blanket || !!(g && g.permissions && g.permissions[key]);
            const parts = key.split('.');
            const sk = parts[0] === 'panel' && parts.length > 2 ? parts[0] + '.' + parts[1] : parts[0];
            if (!secs.has(sk)) {
                const sec = el('div', { className: 'ge-sec', dataset: { sec: sk } }, [
                    el('div', { className: 'ge-sec-h' }, [el('code', { text: sk + '.*' }), el('span', { className: 'ge-sec-n' })]),
                    el('div', { className: 'ge-sec-list' }),
                ]);
                box.appendChild(sec);
                secs.set(sk, sec);
            }
            secs.get(sk).querySelector('.ge-sec-list').appendChild(wrap);
        });
        box.onchange = geCount;
        geCount();
        const filter = $('ge-filter');
        if (filter) {
            filter.value = '';
            filter.oninput = () => {
                const q = filter.value.trim().toLowerCase();
                box.querySelectorAll('.ge-sec').forEach(sec => {
                    let any = false;
                    sec.querySelectorAll('.form-check').forEach(fc => {
                        const hit = !q || fc.textContent.toLowerCase().includes(q);
                        fc.hidden = !hit;
                        if (hit) any = true;
                    });
                    sec.hidden = !any;
                });
            };
        }
        bootstrap.Modal.getOrCreateInstance($('grEditModal')).show();
    }
    const GE_FIELDS = { 'ge-name': 'name', 'ge-slug': 'slug', 'ge-color': 'color', 'ge-priority': 'priority', 'ge-desc': 'description' };
    async function geRebase() {
        const was = editGroup;
        const had = Object.assign({}, was, was.own);
        const typed = Object.keys(GE_FIELDS).filter(id => $(id).value.trim() !== String(had[GE_FIELDS[id]])).map(id => [id, $(id).value]);
        const isDefault = $('ge-default').checked;
        const ticked = [...$('ge-perms').querySelectorAll('input[data-perm]:not(:disabled)')].filter(cb => cb.checked !== !!was.permissions[cb.dataset.perm]).map(cb => [cb.id, cb.checked]);
        await loadGroups();
        const now = state.groups.find(g => g.id === was.id);
        if (!now) return t.key('js.users.group_gone');
        openGroupEditor(now);
        typed.forEach(([id, value]) => { $(id).value = value; });
        if (isDefault !== !!was.is_default) $('ge-default').checked = isDefault;
        ticked.forEach(([id, on]) => { if ($(id)) $(id).checked = on; });
        geCount();
        return t.key('js.users.group_changed');
    }
    async function saveGroup() {
        const permissions = {};
        $('ge-perms').querySelectorAll('input[data-perm]').forEach(cb => { if (cb.checked) permissions[cb.dataset.perm] = true; });
        const body = {
            slug: $('ge-slug').value.trim().toLowerCase(), name: $('ge-name').value.trim(),
            description: $('ge-desc').value.trim(), color: $('ge-color').value.trim(),
            priority: parseInt($('ge-priority').value, 10) || 0,
            is_default: $('ge-default').checked ? 1 : 0, permissions,
        };
        const had = editGroup || { permissions: {} };
        if (editGroup) { body.id = editGroup.id; body.rev = editGroup.rev; }
        const panel = Object.keys(permissions).filter(k => k.startsWith('panel.'));
        const opens = body.slug !== 'admin' && panel.some(k => !had.permissions[k]);
        const send = (pw) => apiCall('admin/group_save', 'POST', Object.assign({ confirm_password: pw }, body));
        const r = opens ? await withPassword(t.key('js.users.panel_group_title'), t.key('js.users.panel_perms_body'), send) : await send('');
        if (!r) return;
        if (r.success) {
            showToast(t.key('js.users.group_saved'));
            bootstrap.Modal.getOrCreateInstance($('grEditModal')).hide();
            loadGroups();
            return;
        }
        const why = r.code === 'changed' ? await geRebase() : r.error || t.key('js.users.save_failed');
        $('ge-alert').textContent = '';
        $('ge-alert').appendChild(el('div', { className: 'alert alert-' + (r.code === 'changed' ? 'warning' : 'danger') + ' py-2 wl-small mt-2', text: why }));
    }

    let recGroup = null, recPreview = null, recSeq = 0;
    function recIds(ids) {
        const wrap = el('div', { className: 'gr-rec-ids' });
        if (!ids.length) { wrap.appendChild(el('span', { className: 'text-muted wl-small', text: t.key('js.users.rec_none') })); return wrap; }
        ids.forEach(k => {
            const consent = state.consent.has(k);
            wrap.appendChild(el('code', { className: 'gr-rec-id' + (consent ? ' is-consent' : ''), dataset: { perm: k },
                                          title: permWords(k) || null },
                                [k, consent ? el('span', { className: 'gr-consent-badge', title: t.key('js.users.consent_title') }, t.key('js.users.consent_badge')) : null]));
        });
        return wrap;
    }
    function setRecButtons(p) {
        $('gr-rec-add').disabled = !p || !p.add.length;
        $('gr-rec-reset').disabled = !p || !p.remove.length;
    }
    function recAlert(text, kind) {
        const box = $('gr-rec-alert');
        box.textContent = '';
        if (text) box.appendChild(el('div', { className: 'alert alert-' + (kind || 'danger') + ' py-2 wl-small mt-2', text }));
    }
    function renderRecPreview(p) {
        recPreview = p;
        const body = $('gr-rec-body');
        body.textContent = '';
        body.appendChild(el('p', { className: 'gr-rec-set mb-1' }, [t.key('js.users.rec_set', { label: t.find(p.recommended.label, 'a.users.rec_name_'), n: p.recommended.ids.length })]));
        if (p.recommended.about) body.appendChild(el('p', { className: 'gr-rec-about wl-small text-muted mb-2', text: t.find(p.recommended.about, 'a.users.rec_about_') }));
        if (p.blanket) body.appendChild(el('p', { className: 'gr-rec-blanket wl-small mb-2' }, [Dom.glyph('bi-shield-check'), ' ', t.key('js.users.rec_blanket')]));
        if (!p.add.length && !p.remove.length && !(p.consent && p.consent.add.length)) {
            body.appendChild(el('p', { className: 'gr-rec-exact mb-2' }, [Dom.glyph('bi-check-circle'), ' ', t.key('js.users.rec_exact')]));
        }
        body.appendChild(el('div', { className: 'gr-rec-sec', id: 'gr-rec-add-sec' }, [
            el('h3', { className: 'h6 gr-rec-head', text: t.key('js.users.rec_add_head', { n: p.add.length }) }), recIds(p.add)]));
        body.appendChild(el('div', { className: 'gr-rec-sec', id: 'gr-rec-remove-sec' }, [
            el('h3', { className: 'h6 gr-rec-head', text: t.key('js.users.rec_remove_head', { n: p.remove.length }) }), recIds(p.remove)]));
        if (p.consent) {
            const pending = p.consent.add || [];
            const given = (p.consent.ids || []).filter(k => (p.held || []).includes(k));
            const box = el('div', { className: 'gr-rec-consent' });
            if (pending.length) {
                const cb = el('input', { className: 'form-check-input', type: 'checkbox', id: 'gr-rec-consent' });
                cb.checked = !!p.consent.applied;
                cb.addEventListener('change', () => loadRecPreview(cb.checked));
                box.appendChild(el('div', { className: 'form-check' }, [cb,
                    el('label', { className: 'form-check-label', for: 'gr-rec-consent', text: t.key('js.users.rec_consent_label', { ids: pending.join(', ') }) })]));
            }
            if (given.length) box.appendChild(el('p', { className: 'wl-small text-muted mb-1', text: t.key('js.users.rec_consent_held', { ids: given.join(', ') }) }));
            box.appendChild(el('p', { className: 'gr-rec-consent-why wl-small text-muted mb-0', text: t.key('js.users.rec_consent_why') }));
            body.appendChild(box);
        }
        setRecButtons(p);
    }
    async function loadRecPreview(consent) {
        if (!recGroup) return;
        const my = ++recSeq;
        setRecButtons(null);
        const r = await apiCall('admin/group_recommended&id=' + encodeURIComponent(recGroup.id) + (consent ? '&consent=1' : ''));
        if (my !== recSeq) return;
        if (r.error) { recAlert(r.error); return; }
        recAlert('');
        renderRecPreview(r);
    }
    function openRecommended(g) {
        recGroup = g; recPreview = null;
        $('gr-rec-title').textContent = t.key('js.users.rec_title', { name: g.name });
        $('gr-rec-body').textContent = t.key('js.common.loading');
        recAlert('');
        setRecButtons(null);
        bootstrap.Modal.getOrCreateInstance($('grRecModal')).show();
        loadRecPreview(false);
    }
    async function applyRecommended(mode) {
        const p = recPreview;
        if (!p) return;
        if (mode === 'reset') {
            const yes = await confirmAction(t.key('js.users.rec_confirm_title'), t.key('js.users.rec_confirm_body', { n: p.remove.length, name: p.group.name }),
                { danger: true, okLabel: t.key('js.users.rec_confirm_ok'), code: p.remove.join(' '),
                  after: t.key('js.users.rec_confirm_after', { m: p.group.members, missing: p.add.length ? p.add.join(', ') : t.key('js.users.rec_none') }) });
            if (!yes) return;
        }
        const consent = !!(p.consent && p.consent.applied);
        setRecButtons(null);
        const send = (pw) => apiCall('admin/group_recommended', 'POST', { id: p.group.id, mode, consent, expect: { add: p.add, remove: p.remove }, confirm_password: pw });
        const r = p.group.slug !== 'admin' && p.add.some(k => k.startsWith('panel.'))
            ? await withPassword(t.key('js.users.panel_group_title'), t.key('js.users.panel_perms_body'), send) : await send('');
        if (!r) { setRecButtons(p); return; }
        if (r.success) {
            const name = p.group.name;
            showToast(!r.changed ? t.key('js.users.rec_nothing', { name })
                : (mode === 'reset' ? t.key('js.users.rec_reset_done', { name, added: r.added.length, removed: r.removed.length })
                                    : t.key('js.users.rec_added', { name, n: r.added.length })));
            bootstrap.Modal.getOrCreateInstance($('grRecModal')).hide();
            loadGroups();
            return;
        }
        if (r.code === 'changed' && r.preview) {
            renderRecPreview(r.preview);
            recAlert(t.key('js.users.rec_changed'), 'warning');
            loadGroups();
            return;
        }
        recAlert(t.key('js.users.rec_failed', { error: r.error || ('HTTP ' + r.__status) }));
        setRecButtons(p);
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('btn-group-new').addEventListener('click', () => openGroupEditor(null));
        $('ge-default').addEventListener('change', geCount);
        $('ge-save').addEventListener('click', () => withBusy($('ge-save'), saveGroup));
        $('gr-rec-add').addEventListener('click', () => applyRecommended('add'));
        $('gr-rec-reset').addEventListener('click', () => applyRecommended('reset'));
    });

    Object.assign(US, { renderGroups });
})();
