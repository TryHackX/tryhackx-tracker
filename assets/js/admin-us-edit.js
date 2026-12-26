(function () {
    'use strict';
    const A = window.AdminCommon;
    const { apiCall, el, badge, showToast, confirmAction, withPassword, withBusy, isForever, untilWords, moderationError, sendPenalty, fmtDate } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const US = window.US;
    const { state, titleName } = US;

    let editUser = null;
    let editFrom = { status: '', email: '' };
    function ueValidate() {
        const email = $('ue-email'), email2 = $('ue-email2'), p1 = $('ue-password'), p2 = $('ue-password2');
        if (!email) return true;
        const emailChanged = email.value.trim() !== editFrom.email;
        const emailOk = email.value.trim() === '' || Dom.isEmail(email.value.trim());
        const email2Ok = !emailChanged || email.value.trim() === '' || email2.value.trim() === email.value.trim();
        const p1Ok = p1.value === '' || window.Passwords.ok(p1);
        const matchOk = p1.value === '' || p2.value === p1.value;
        email.classList.toggle('is-invalid', !emailOk);
        email2.classList.toggle('is-invalid', !email2Ok);
        p1.classList.toggle('is-invalid', !p1Ok);
        p2.classList.toggle('is-invalid', !matchOk);
        return emailOk && email2Ok && p1Ok && matchOk;
    }
    function ueSyncRepeats() {
        $('ue-password2-wrap').classList.toggle('d-hidden', $('ue-password').value === '');
        const changed = $('ue-email').value.trim() !== editFrom.email && $('ue-email').value.trim() !== '';
        $('ue-email2-wrap').classList.toggle('d-hidden', !changed);
        ueMail(editUser);
    }
    function ueMail(u) {
        const field = $('ue-email');
        $('ue-mail').hidden = !u.email || (field && field.value.trim() !== editFrom.email);
        const box = $('ue-mail-state');
        box.textContent = '';
        if (!field) box.append(u.email || '', ' ');
        box.append(u.email_verified ? badge(t.key('js.users.mail_confirmed'), 'wl-b-ok') : badge(t.key('js.users.mail_unconfirmed'), 'wl-b-warn'));
        const canHelp = !u.email_verified && state.canEdit && !(u.staff && !state.owner);
        $('ue-mail-confirm').hidden = !canHelp;
        $('ue-mail-link').hidden = !canHelp;
    }
    function ueMailSay(text, bad) {
        const box = $('ue-mail-msg');
        box.textContent = '';
        if (text) box.append(text);
        box.className = 'small ' + (bad ? 'text-danger' : 'text-success');
    }
    async function ueMailConfirm() {
        const who = { user: editUser.username, email: editUser.email };
        if (!(await confirmAction(t.key('js.users.mail_confirm_title'), t.key('js.users.mail_confirm_body', who), { okLabel: t.key('js.users.mail_confirm_ok') }))) return;
        const r = await apiCall('admin/user_update', 'POST', { id: editUser.id, email_verified: 1 });
        if (!r.success) { ueMailSay(r.error || t.key('js.users.save_failed'), true); return; }
        ueMailSay(t.key('js.users.mail_confirm_done'));
        await ueRefresh();
        $('usEditModal').focus();
    }
    async function ueMailLink() {
        const btn = $('ue-mail-link');
        btn.disabled = true;
        const r = await apiCall('admin/user_update', 'POST', { id: editUser.id, op: 'verify_send' });
        btn.disabled = false;
        ueMailSay(r.success ? r.message : r.error || t.key('js.users.send_failed'), !r.success);
    }
    function openEdit(u) {
        editUser = u;
        editFrom = { status: u.status, email: u.email || '' };
        titleName('ue-name', u);
        $('ue-status').value = u.status;
        const bannedOpt = $('ue-status').querySelector('option[value="banned"]');
        if (bannedOpt) { bannedOpt.disabled = !!u.root_admin; bannedOpt.title = u.root_admin ? t.key('js.users.owner_no_ban') : ''; }
        if ($('ue-email')) {
            $('ue-email').value = u.email || '';
            $('ue-email2').value = '';
            $('ue-password').value = '';
            $('ue-password2').value = '';
            ['ue-email', 'ue-email2', 'ue-password', 'ue-password2'].forEach(id => $(id).classList.remove('is-invalid'));
            ueSyncRepeats();
            $('ue-twofa').hidden = !u.twofa;
        } else ueMail(u);
        ueMailSay('');
        const notMine = u.staff && !state.owner;
        ['ue-status', 'ue-remove-avatar', 'ue-remove-cover', 'ue-bio-clear', 'ue-save'].forEach(id => { $(id).disabled = notMine; });
        $('ue-alert').textContent = '';
        if (notMine) $('ue-alert').appendChild(el('div', { className: 'alert alert-info py-2 wl-small mt-2', text: t.key('js.users.staff_owner_only') }));
        ueMedia(u);
        ueBio(u);
        ueWarnings(u);
        ueLists(u);
        ueModeration(u);
        bootstrap.Modal.getOrCreateInstance($('usEditModal')).show();
    }
    function ueWarnings(u) {
        const box = $('ue-warnings-text');
        if (!box) return;
        box.textContent = '';
        const n = Number(u.warnings) || 0;
        if (!n) { box.appendChild(el('span', { className: 'text-muted', text: t.key('js.users.warnings_none') })); return; }
        box.appendChild(el('div', { className: 'text-warning', text: t.key('js.users.warnings_count', { n }) }));
        const ul = el('ul', { className: 'ue-warnings-list' });
        (u.latest_warnings || []).forEach(w => {
            const marks = [];
            if (w.auto) marks.push(t.key('js.moderation.mark_auto'));
            else if (w.loud === false) marks.push(t.key('js.moderation.mark_silent'));
            if (w.revoked) marks.push(t.key('js.moderation.mark_revoked'));
            const tail = marks.length ? [' (', ...marks.flatMap((m, i) => (i ? [', ', m] : [m])), ')'] : [];
            const li = el('li', { className: w.revoked ? 'mod-revoked' : null });
            if (w.auto && w.auto_info) {
                li.append(t.key('js.users.warning_head', { at: String(w.at || '').slice(0, 16), action: t.key('js.users.warn_action_' + (w.action || 'warn')), by: t.key('js.moderation.by_auto') }),
                          ' ', t.key('js.moderation.auto_reason', { n: w.auto_info.count, days: w.auto_info.window }), ...tail);
            } else if (w.reason_html) {
                const body = el('div', { className: 'arf-answer rt-body richtext' });
                body.innerHTML = w.reason_html;
                li.append(t.key('js.users.warning_head', { at: String(w.at || '').slice(0, 16), action: t.key('js.users.warn_action_' + (w.action || 'warn')), by: w.by || '—' }), ...tail, body);
            } else {
                li.append(t.key('js.users.warning_line', { at: String(w.at || '').slice(0, 16), action: t.key('js.users.warn_action_' + (w.action || 'warn')),
                                                           reason: w.reason || '', by: w.by || '—' }), ...tail);
            }
            ul.appendChild(li);
        });
        box.appendChild(ul);
    }

    let modField = null;
    function modBox() {
        if (!modField) {
            modField = A.adminRichField({ compact: true, rows: 2, maxLength: 2000, countMax: 2000,
                placeholder: t.key('js.moderation.reason_ph'), ariaLabel: t.key('js.moderation.reason_ph') });
            $('ue-mod-rich').appendChild(modField.el);
            const head = modField.el.querySelector('.arf-head');
            const act = $('ue-mod-action');
            const actRow = act ? act.closest('.ue-mod-row') : null;
            if (head && act) {
                head.prepend(act);
                if (actRow && !actRow.children.length) actRow.remove();
            }
        }
        return modField;
    }
    function modSay(text, bad) {
        const m = $('ue-mod-msg');
        if (!m) return;
        m.textContent = '';
        if (text) m.append(text);
        m.className = 'small ' + (bad ? 'text-danger' : 'text-success');
    }
    function ueModeration(u) {
        const box = $('ue-moderation');
        if (!box) return;
        box.hidden = !state.canModerate || !!u.root_admin;
        if (box.hidden) return;
        modBox().reset();
        modSay('');
        $('ue-mod-action').value = 'warn:0';
        const st = $('ue-mod-state');
        st.textContent = '';
        const bits = [];
        if (u.status === 'banned') {
            bits.push(!u.banned_until ? t.key('js.users.ban_no_end_long') : isForever(u.banned_until) ? t.key('js.users.until_lifted_long')
                : t.key('js.users.ban_until_long', { date: fmtDate(u.banned_until) }));
        }
        if (u.muted_until) {
            bits.push(isForever(u.muted_until) ? t.key('js.users.mute_lifted_long') : t.key('js.users.mute_until_long', { date: fmtDate(u.muted_until) }));
        }
        if (!bits.length) bits.push(t.key('js.users.mod_clean'));
        bits.forEach((b, i) => { if (i) st.append(' · '); st.append(b); });
        $('ue-mod-lift-mute').hidden = !u.muted_until;
        $('ue-mod-lift-ban').hidden = !(u.status === 'banned' && u.banned_until);
        syncModMode();
    }
    function syncModMode() {
        const warn = $('ue-mod-action').value.startsWith('warn:');
        $('ue-mod-silent').disabled = warn;
        if (warn) $('ue-mod-loud').checked = true;
    }
    async function ueRefresh() {
        const r = await apiCall('admin/fetch_users&id=' + editUser.id);
        US.loadUsers();
        const fresh = (r.rows || [])[0];
        if (!fresh) return;
        editUser = fresh;
        const now = { status: fresh.status, email: fresh.email || '' };
        Object.keys(now).forEach(k => {
            const field = $('ue-' + k);
            if (field && field.value.trim() === editFrom[k]) field.value = now[k];
        });
        editFrom = now;
        ueMail(fresh);
        ueModeration(fresh);
        ueWarnings(fresh);
    }
    async function ueModApply() {
        if (!editUser) return;
        const [action, days] = $('ue-mod-action').value.split(':');
        const f = modBox();
        const loud = action === 'warn' || $('ue-mod-loud').checked;
        if (loud && f.isEmpty()) { modSay(t.key('js.moderation.err_reason_required'), true); f.focus(); return; }
        const length = action === 'warn' ? '' : t.key('js.moderation.for_' + (days === '0' ? 'ever' : days));
        if (!(await confirmAction(t.key('js.common.please_confirm'), t.key('js.moderation.sure_' + action, { user: editUser.username, time: length }),
            { okLabel: t.key('js.moderation.confirm_ok'), after: t.key(loud ? 'js.moderation.sure_loud' : 'js.moderation.sure_silent') }))) return;
        const r = await sendPenalty((more) => apiCall('admin/moderation_action', 'POST', Object.assign({ op: 'apply', user_id: editUser.id, action, days: Number(days), loud,
            reason: f.getValue().trim(), reason_format: f.getFormat() }, more)));
        if (!r.success) { modSay(moderationError(r), true); return; }
        showToast(t.key('js.moderation.done_' + action, { user: editUser.username, time: untilWords(r.until) }));
        if (r.auto) showToast(t.key('js.moderation.done_auto'), 'warning');
        await ueRefresh();
    }
    async function ueModLift(what) {
        if (!editUser) return;
        const f = modBox();
        const r = await apiCall('admin/moderation_action', 'POST', { op: 'lift', user_id: editUser.id, what,
            loud: $('ue-mod-loud').checked, note: f.getValue().trim(), note_format: f.getFormat() });
        if (!r.success) { modSay(moderationError(r), true); return; }
        showToast(t.key(what === 'ban' ? 'js.moderation.lifted_ban' : 'js.moderation.lifted_mute', { user: editUser.username }));
        await ueRefresh();
    }
    function ueBio(u) {
        const box = $('ue-bio');
        if (!box) return;
        box.hidden = !u.has_bio;
        // The site's own renderer wrote this HTML, from escaped words.
        $('ue-bio-text').innerHTML = u.has_bio ? String(u.bio_html || '') : '';
        $('ue-bio-hidden').hidden = !u.has_bio || !!u.bio_shown;
    }
    async function ueLists(u) {
        $('ue-lists').hidden = true;
        const r = await apiCall('admin/user_lists&id=' + u.id);
        if (r.lists && editUser && editUser.id === u.id) ueListRows(r.lists);
    }
    function ueListRows(lists) {
        $('ue-lists').hidden = !lists.length;
        $('ue-lists-rows').replaceChildren(...lists.map(l => {
            const act = (op, icon, cls) => {
                const b = el('button', { needs: 'admin/user_lists', type: 'button', className: 'btn btn-sm ' + cls }, [Dom.glyph(icon), ' ', t.key('js.users.list_' + op)]);
                b.addEventListener('click', () => withBusy(b, async () => {
                    if (!(await confirmAction(t.key('js.users.list_' + op), t.key('js.users.list_' + op + '_q', { name: l.name, user: editUser.username }), { danger: true }))) return;
                    const r = await apiCall('admin/user_lists', 'POST', { op, list: l.id });
                    showToast(r.message || r.error, r.success ? 'success' : 'danger');
                    if (r.success) ueListRows(r.lists);
                }));
                return b;
            };
            return el('div', { className: 'ue-list' }, [el('div', {}, [el('strong', { text: l.name }), ' ', el('span', { className: 'text-muted small', text: t.key('js.users.list_items', { n: l.items }) })]),
                l.excerpt ? el('div', { className: 'small', text: l.excerpt }) : null,
                el('div', { className: 'ue-media-row' }, [act('hide', 'bi-lock', 'btn-outline-warning'), l.excerpt ? act('clear', 'bi-eraser', 'btn-outline-danger') : null])]);
        }));
    }
    async function ueClearBio() {
        if (!editUser) return;
        if (!(await confirmAction(t.key('js.users.bio_clear_title'), t.key('js.users.bio_clear_q', { user: editUser.username })))) return;
        const r = await apiCall('admin/user_bio', 'POST', { op: 'clear', id: editUser.id });
        if (!r.success) { showToast(r.error || t.key('js.media.failed'), 'danger'); return; }
        if (r.user) { editUser.has_bio = !!r.user.has_bio; editUser.bio_html = String(r.user.html || ''); editUser.bio_shown = !!r.user.shown; }
        ueBio(editUser);
        showToast(r.message || t.key('js.users.bio_cleared'));
        US.loadUsers();
    }
    function ueMedia(u) {
        const box = $('ue-media');
        if (!box) return;
        const thumb = $('ue-media-avatar');
        box.hidden = !(u.has_avatar || u.has_cover);
        $('ue-remove-avatar').hidden = !u.has_avatar;
        $('ue-remove-cover').hidden = !u.has_cover;
        thumb.hidden = !u.has_avatar;
        if (u.has_avatar && u.avatar) thumb.src = u.avatar; else thumb.removeAttribute('src');
    }
    async function ueRemoveMedia(what) {
        if (!editUser) return;
        const q = t.key(what === 'cover' ? 'js.mediaadmin.user_remove_cover_q' : 'js.mediaadmin.user_remove_avatar_q', { user: editUser.username });
        if (!(await confirmAction(t.key('js.mediaadmin.remove_title'), q))) return;
        const r = await apiCall('admin/user_media', 'POST', { op: what === 'cover' ? 'remove_cover' : 'remove_avatar', id: editUser.id });
        if (!r.success) { showToast(r.error || t.key('js.media.failed'), 'danger'); return; }
        if (r.user) {
            editUser.has_avatar = r.user.has_avatar; editUser.has_cover = r.user.has_cover; editUser.avatar = r.user.avatar;
            if (typeof r.user.name_avatar === 'string') { editUser.name_avatar = r.user.name_avatar; titleName('ue-name', editUser); }
        }
        ueMedia(editUser);
        showToast(r.message || t.key('js.mediaadmin.removed'));
        US.loadUsers();
    }
    async function ueTwofaOff() {
        const r = await withPassword(t.key('js.users.twofa_off_title'), t.key('js.users.twofa_off_body', { user: editUser.username }),
            (pw) => apiCall('admin/user_twofa_off', 'POST', { id: editUser.id, confirm_password: pw }), { danger: true, okLabel: t.key('js.users.twofa_off_ok') });
        if (!r) return;
        if (!r.success) { showToast(r.error || t.key('js.users.save_failed'), 'danger'); return; }
        $('ue-twofa').hidden = true;
        showToast(t.key('js.users.twofa_off_done', { user: editUser.username }));
        US.loadUsers();
    }
    async function saveEdit() {
        if (!ueValidate()) return;
        const body = { id: editUser.id };
        if ($('ue-status').value !== editFrom.status) body.status = $('ue-status').value;
        if ($('ue-email')) {
            if ($('ue-email').value.trim() !== editFrom.email) body.email = $('ue-email').value.trim();
            if ($('ue-password').value !== '') body.password = $('ue-password').value;
        }
        if (Object.keys(body).length === 1) {
            showToast(t.key('js.users.nothing_changed'));
            bootstrap.Modal.getOrCreateInstance($('usEditModal')).hide();
            return;
        }
        const send = (pw) => apiCall('admin/user_update', 'POST', Object.assign({ confirm_password: pw }, body));
        const r = editUser.staff && ('email' in body || 'password' in body)
            ? await withPassword(t.key('js.users.staff_password_title'), t.key('js.users.staff_password_body', { user: editUser.username }), send) : await send('');
        if (!r) return;
        if (r.success) {
            showToast(t.key('js.users.saved'));
            bootstrap.Modal.getOrCreateInstance($('usEditModal')).hide();
            US.loadUsers();
        } else {
            $('ue-alert').textContent = '';
            $('ue-alert').appendChild(el('div', { className: 'alert alert-danger py-2 wl-small mt-2', text: r.error || t.key('js.users.save_failed') }));
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('ue-save').addEventListener('click', () => withBusy($('ue-save'), saveEdit));
        $('ue-mail-confirm').addEventListener('click', ueMailConfirm);
        $('ue-mail-link').addEventListener('click', ueMailLink);
        if ($('ue-remove-avatar')) $('ue-remove-avatar').addEventListener('click', () => ueRemoveMedia('avatar'));
        if ($('ue-remove-cover')) $('ue-remove-cover').addEventListener('click', () => ueRemoveMedia('cover'));
        if ($('ue-bio-clear')) $('ue-bio-clear').addEventListener('click', ueClearBio);
        if ($('ue-mod-apply')) {
            $('ue-mod-apply').addEventListener('click', () => withBusy($('ue-mod-apply'), ueModApply));
            $('ue-mod-lift-mute').addEventListener('click', () => withBusy($('ue-mod-lift-mute'), () => ueModLift('mute')));
            $('ue-mod-lift-ban').addEventListener('click', () => withBusy($('ue-mod-lift-ban'), () => ueModLift('ban')));
            $('ue-mod-action').addEventListener('change', syncModMode);
        }
        if ($('ue-email')) {
            $('ue-email').addEventListener('input', () => { ueSyncRepeats(); ueValidate(); });
            $('ue-email2').addEventListener('input', ueValidate);
            $('ue-password').addEventListener('input', () => { ueSyncRepeats(); ueValidate(); });
            $('ue-password2').addEventListener('input', ueValidate);
            $('ue-twofa-off').addEventListener('click', ueTwofaOff);
        }
    });

    Object.assign(US, { openEdit });
})();
