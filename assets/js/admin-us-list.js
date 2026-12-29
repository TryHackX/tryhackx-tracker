(function () {
    'use strict';
    const A = window.AdminCommon;
    const { apiCall, el, badge, kv, iconBtn, debounce, DEBOUNCE, showToast, confirmAction, withPassword, withBusy, heldBack, makeSortStack, renderPagination, fmtDate, bindSearchClear, busyDot } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const US = window.US;
    const { state, named, syncPickAll, face, STATUS_WORD, grantTerm, titleName, mailNotSent, loadGroups } = US;

    function renderStatus(counts, enabled) {
        const grid = $('us-status-grid');
        grid.textContent = '';
        $('us-disabled-note').style.display = enabled ? 'none' : '';
        grid.appendChild(kv(t.key('js.users.accounts'), [badge(enabled ? t.key('js.users.enabled') : t.key('js.users.disabled'), enabled ? 'wl-b-ok' : 'wl-b-warn')]));
        grid.appendChild(kv(t.key('js.users.users'), [
            el('span', { text: t.key('js.users.n_total', { n: counts.total }) }), ' · ',
            el('span', { text: t.key('js.users.n_active', { n: counts.active }) }), ' · ',
            el('span', { className: counts.banned ? 'text-warning' : '', text: t.key('js.users.n_banned', { n: counts.banned }) }),
        ]));
        grid.appendChild(kv(t.key('js.users.groups'), [el('span', { text: String(state.groups.length) }), ' ',
            el('span', { className: 'text-muted wl-small', text: t.key('js.users.guest_note') })]));
    }

    let usSort = null;
    let usLoadSeq = 0;

    async function loadUsers() {
        const qs = new URLSearchParams({ page: state.us.page, sort: usSort.serialize() });
        if (state.us.search) qs.set('search', state.us.search);
        if (state.us.status) qs.set('status', state.us.status);
        if (state.us.group) qs.set('group_id', state.us.group);
        const my = ++usLoadSeq;
        busyDot($('us-total'), true);
        $('us-table').classList.add('tbl-loading');
        const r = await apiCall('admin/fetch_users&' + qs.toString());
        if (my !== usLoadSeq) return;
        busyDot($('us-total'), false);
        $('us-table').classList.remove('tbl-loading');
        if (r.error) { showToast(t.key('js.users.users_error', { error: r.error }), 'danger'); return; }
        state.us.rows = r.rows || [];
        state.us.rows.forEach(u => (u.groups || []).forEach(named));
        state.canModerate = !!r.can_moderate;
        state.canEdit = !!r.can_edit;
        state.verifyRequired = !!r.verify_required;
        renderStatus(r.counts || { total: 0, active: 0, banned: 0 }, !!r.enabled);
        $('us-total').textContent = t.key('js.users.count_users', { n: t.num(r.total || 0) });
        const tb = $('us-body');
        tb.textContent = '';
        if (!state.us.rows.length) {
            tb.appendChild(el('tr', {}, el('td', { colSpan: 9, className: 'text-center text-muted py-4', text: t.key('js.users.no_users_match') })));
        }
        state.us.rows.forEach(u => {
            const tr = el('tr', { 'data-id': u.id });
            const pick = el('input', { type: 'checkbox', className: 'us-pick', needs: 'admin/bulk_send', 'aria-label': t.key('js.users.pick_row', { name: u.username }) });
            pick.checked = state.picked.has(u.id);
            pick.addEventListener('change', () => {
                if (pick.checked) state.picked.add(u.id); else state.picked.delete(u.id);
                syncPickAll();
            });
            tr.appendChild(el('td', { className: 'us-c-pick' },
                el('label', { className: 'search-check' }, [pick, el('span', { className: 'search-check-box' })])));
            tr.appendChild(el('td', { className: 'wl-id', text: String(u.id) }));
            const nameTd = el('td', {}, [el('div', { className: 'us-name-row' }, [
                el('span', { className: 'av-who' }, [face(u, 24, 'us-row-av'), el('strong', { text: u.username, title: u.username })]),
                u.root_admin ? el('i', { className: 'bi bi-shield-lock-fill text-warning ms-1', title: t.key('js.users.owner_protected') }) : null])]);
            const bridges = (u.identities || []).length ? el('div', { className: 'us-bridges' }) : null;
            if (bridges) nameTd.appendChild(bridges);
            (u.identities || []).forEach(idt => {
                bridges.appendChild(el('span', {
                    className: 'us-bridge' + (idt.signed_out_there ? ' us-bridge-out' : ''),
                    title: t.key('js.users.bridge_title_full', { provider: idt.provider || '?', id: idt.external_id
                         + (idt.external_name ? ' (' + idt.external_name + ')' : '') }),
                    text: t.key('js.users.bridge_via', { name: idt.provider || '?' }),
                }));
            });
            tr.appendChild(nameTd);
            tr.appendChild(el('td', { className: 'wl-small', title: u.email ? (u.email_verified ? t.key('js.users.email_verified') : t.key('js.users.email_not_verified')) : '' },
                el('span', { className: 'us-email' }, [el('span', { className: 'us-email-text', text: u.email || '—', title: u.email || '' }),
                    u.email && u.email_verified ? el('i', { className: 'bi bi-patch-check-fill text-success ms-1', title: t.key('js.users.verified') }) : null])));
            const warned = Number(u.warnings) || 0;
            const untilBits = heldBack({ banned: u.status === 'banned', banned_until: u.banned_until, muted_until: u.muted_until }).map(text => el('span', { className: 'us-until', text }));
            if (u.delete_after) untilBits.push(el('span', { className: 'us-until', title: t.key('js.users.deleting_title') }, t.key('js.users.deleting', { date: fmtDate(u.delete_after) })));
            tr.appendChild(el('td', { className: 'col-badge' }, [badge(STATUS_WORD[u.status] ? t.key(STATUS_WORD[u.status]) : u.status, u.status === 'active' ? 'wl-b-ok' : 'wl-b-bad'),
                warned ? el('span', { className: 'us-warned', title: t.key('js.users.warned_badge', { n: warned }), 'aria-label': t.key('js.users.warned_badge', { n: warned }) },
                            [Dom.glyph('bi-exclamation-triangle'), ' ' + warned]) : null, ...untilBits]));
            const gTd = el('td', { className: 'col-badge col-start' });
            (u.groups || []).forEach(g => {
                const b = el('span', {
                    className: 'us-group-badge' + (g.active ? '' : ' us-inactive'),
                    title: g.active
                        ? grantTerm(g)
                        : t.key('js.users.badge_title_pair', {
                            state: g.granted_at * 1000 > Date.now() ? t.key('js.users.starts_at', { date: fmtDate(g.granted_at) }) : t.key('js.users.expired'),
                            term: grantTerm(g) }),
                }, [g.name, g.expires_at ? ' ' : null,
                    g.expires_at ? Dom.glyph('bi-hourglass-split') : null]);
                if (g.color && /^#[0-9a-fA-F]{3,8}$/.test(g.color)) b.style.borderColor = g.color;
                gTd.appendChild(b);
            });
            if (!(u.groups || []).length) gTd.appendChild(el('span', { className: 'text-muted', text: '—' }));
            tr.appendChild(gTd);
            tr.appendChild(el('td', { className: 'wl-small text-muted', text: fmtDate(u.created_at), title: u.created_ip ? t.key('js.users.ip', { ip: u.created_ip }) : t.key('js.users.made_in_panel') }));
            tr.appendChild(el('td', { className: 'wl-small text-muted', text: u.last_login_at ? fmtDate(u.last_login_at) : t.key('js.common.never'), title: t.key('js.users.ip', { ip: u.last_login_ip || '—' }) }));
            const act = el('td', { className: 'th-actions' });
            act.appendChild(iconBtn('bi-award', t.key('js.users.grant_group'), 'btn-outline-success', () => openGrant(u), 'admin/user_grant'));
            act.appendChild(A.may('admin/user_update') ? iconBtn('bi-pencil', t.key('js.common.edit'), 'btn-outline-info', () => US.openEdit(u))
                : iconBtn('bi-shield-exclamation', t.key('js.users.moderate'), 'btn-outline-info', () => US.openEdit(u), 'admin/moderation_action'));
            act.appendChild(iconBtn('bi-bell', t.key('js.users.send_notification'), 'btn-outline-info', () => openNotify(u), 'admin/user_notify'));
            const delBtn = iconBtn('bi-trash', u.root_admin ? t.key('js.users.owner_no_delete') : t.key('js.common.delete'), 'btn-outline-danger', () => deleteUser(u), 'admin/user_delete');
            if (u.root_admin) delBtn.disabled = true;
            act.appendChild(delBtn);
            tr.appendChild(act);
            tb.appendChild(tr);
        });
        syncPickAll();
        state.us.page = r.page;
        renderPagination($('us-pagination'), { total: r.total, page: r.page, pages: r.pages, onPage: (p) => { state.us.page = p; loadUsers(); } });
    }

    async function deleteUser(u) {
        const c = await apiCall('admin/user_delete', 'POST', { id: u.id, op: 'count' });
        if (!c.success) { showToast(c.error || t.key('js.users.delete_failed'), 'danger'); return; }
        const list = (kind) => Object.keys(c.counts).filter(k => t.has('js.users.' + kind + k)).map(k => t.key('js.users.' + kind + k, { n: t.num(c.counts[k]) }));
        const lines = (head, items) => (items.length ? [el('p', { className: 'mb-1 mt-2' }, head), el('ul', { className: 'mb-0' }, items.map(x => el('li', null, x)))] : []);
        const words = [t.key('js.users.delete_user_body', { name: u.username }), ...lines(t.key('js.users.delete_gone'), list('gone_')),
            ...lines(t.key('js.users.delete_kept'), list('kept_')), el('p', { className: 'mt-2 mb-0' }, t.key('js.users.delete_ban_instead'))];
        const r = await withPassword(t.key('js.users.delete_user_title'), '',
            (pw) => apiCall('admin/user_delete', 'POST', { id: u.id, confirm_password: pw }), { danger: true, okLabel: t.key('js.common.delete'), body: words });
        if (!r) return;
        if (r.success) { state.picked.delete(u.id); showToast(t.key('js.users.deleted_user', { name: u.username })); loadUsers(); }
        else showToast(r.error || t.key('js.users.delete_failed'), 'danger');
    }

    const uaUserOk = (v) => /^[A-Za-z0-9_.-]{3,32}$/.test(v);
    const uaLeft = new Set();

    function uaValidate() {
        const user = $('ua-username').value.trim();
        const mail = $('ua-email').value.trim();
        const needMail = $('ua-verify').value !== 'none';

        const userOk = user === '' ? null : uaUserOk(user);
        const userBad = userOk === false && uaLeft.has('ua-username');
        $('ua-username').classList.toggle('is-invalid', userBad);
        $('ua-username-msg').textContent = userBad ? t.key('js.users.username_rule') : '';

        let mailOk = null;
        if (mail !== '') mailOk = Dom.isEmail(mail);
        else if (needMail) mailOk = false;
        const mailBad = mailOk === false && uaLeft.has('ua-email');
        $('ua-email').classList.toggle('is-invalid', mailBad);
        $('ua-email-msg').textContent = mailBad ? t.key(mail === '' ? 'js.users.email_required' : 'js.users.email_invalid') : '';

        const allOk = userOk === true && mailOk !== false && window.Passwords.ok($('ua-password'));
        $('ua-save').disabled = !allOk;
        return allOk;
    }

    function uaHint() {
        const v = $('ua-verify').value;
        const req = $('ua-email-req');
        req.textContent = v === 'none' ? t.key('js.users.optional') : t.key('js.users.required');
        $('ua-verify-hint').textContent = {
            auto: t.key('js.users.verify_auto'),
            send: t.key('js.users.verify_send'),
            none: t.key('js.users.verify_none'),
        }[v] || '';
    }
    function uaGenerate() {
        const sets = ['abcdefghijkmnopqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789', '!@#$%^&*?-_=+'];
        const rnd = n => { const a = new Uint32Array(1); crypto.getRandomValues(a); return a[0] % n; };
        let out = sets.map(s => s[rnd(s.length)]);
        const all = sets.join('');
        while (out.length < 18) out.push(all[rnd(all.length)]);
        for (let i = out.length - 1; i > 0; i--) { const j = rnd(i + 1); [out[i], out[j]] = [out[j], out[i]]; }
        $('ua-password').value = out.join('');
        window.Passwords.sync($('ua-password'));
        uaValidate();
    }
    function uaShow(done) {
        ['ua-form', 'ua-foot'].forEach(id => { $(id).hidden = done; });
        ['ua-done', 'ua-done-foot'].forEach(id => { $(id).hidden = !done; });
        if (!done) $('ua-done-login').replaceChildren();
    }
    function openAdd() {
        ['ua-username', 'ua-email', 'ua-password'].forEach(id => { $(id).value = ''; });
        uaLeft.clear();
        uaShow(false);
        $('ua-verify').selectedIndex = 0;
        $('ua-status').value = 'active';
        $('ua-error').classList.add('d-none');
        uaGenerate();
        uaHint();
        uaValidate();
        bootstrap.Modal.getOrCreateInstance($('userAddModal')).show();
        setTimeout(() => $('ua-username').focus(), 200);
    }
    async function saveAdd() {
        const err = $('ua-error');
        err.classList.add('d-none');
        if (!uaValidate()) return;
        const body = {
            username: $('ua-username').value.trim(),
            email: $('ua-email').value.trim(),
            password: $('ua-password').value,
            verify: $('ua-verify').value,
            status: $('ua-status').value,
        };
        const btn = $('ua-save');
        btn.disabled = true;
        try {
            const r = await apiCall('admin/user_create', 'POST', body);
            if (r.success) {
                $('ua-done-say').className = 'alert py-2 wl-small alert-' + (body.verify === 'send' && !r.mail_sent ? 'warning' : 'success');
                $('ua-done-say').textContent = r.message;
                $('ua-done-login').replaceChildren(t.key('js.users.login_name'), ': ' + body.username + '\n', t.key('js.users.login_pass'), ': ' + body.password);
                uaShow(true);
                $('ua-copy').focus();
                loadUsers();
            } else {
                err.textContent = r.error || t.key('js.users.create_failed');
                err.classList.remove('d-none');
            }
        } finally {
            btn.disabled = false;
        }
    }

    let grantUser = null;
    function openGrant(u) {
        grantUser = u;
        titleName('ug-name', u);
        const sel = $('ug-group');
        sel.textContent = '';
        sel.appendChild(el('option', { value: '', text: t.key('js.users.pick_group') }));
        const option = (g) => el('option', { value: String(g.id), text: t.key('js.users.group_option', { name: g.name, slug: g.slug }) });
        state.groups.filter(g => g.slug !== 'guest' && !g.opens_panel).forEach(g => sel.appendChild(option(g)));
        const staff = state.owner ? state.groups.filter(g => g.opens_panel) : [];
        if (staff.length) sel.appendChild(el('optgroup', { label: t.key('js.users.panel_groups') }, staff.map(option)));
        $('ug-save').disabled = true;
        $('ug-duration').value = 'permanent';
        $('ug-custom').classList.add('d-hidden');
        $('ug-from').value = ''; $('ug-to').value = ''; $('ug-note').value = '';
        $('ug-email').checked = false;
        $('ug-alert').textContent = '';
        ugNote();
        let list = $('ug-current');
        if (!list) {
            list = el('div', { id: 'ug-current', className: 'mt-2' });
            $('ug-alert').before(list);
        }
        list.textContent = '';
        if ((u.groups || []).length) {
            list.appendChild(el('div', { className: 'wl-label form-label', text: t.key('js.users.current_memberships') }));
            u.groups.forEach(g => {
                const row = el('div', { className: 'd-flex align-items-center gap-2 wl-small mb-1' }, [
                    el('span', { className: 'us-group-badge' + (g.active ? '' : ' us-inactive'), text: g.name }),
                    el('span', { className: 'text-muted', text: grantTerm(g) }),
                ]);
                const rm = el('button', { needs: 'admin/user_revoke', type: 'button', className: 'btn btn-sm btn-outline-danger wl-act', title: t.key('js.users.revoke') }, Dom.glyph('bi-x-lg'));
                const gid = (state.groups.find(x => x.slug === g.slug) || {}).id;
                if (u.root_admin && g.slug === 'admin') { rm.disabled = true; rm.title = t.key('js.users.owner_no_revoke'); }
                rm.addEventListener('click', () => withBusy(rm, async () => {
                    if (!(await confirmAction(t.key('js.users.revoke_group_title'), t.key('js.users.revoke_group_body', { group: g.name, name: u.username }), { danger: true, okLabel: t.key('js.users.revoke') }))) return;
                    const r = await apiCall('admin/user_revoke', 'POST', { id: u.id, group_id: gid });
                    if (r.success) { showToast(t.key('js.users.revoked')); bootstrap.Modal.getOrCreateInstance($('usGrantModal')).hide(); loadUsers(); }
                    else showToast(r.error || t.key('js.users.revoke_failed'), 'danger');
                }));
                row.appendChild(rm);
                list.appendChild(row);
            });
        }
        bootstrap.Modal.getOrCreateInstance($('usGrantModal')).show();
    }
    function ugNote() {
        const g = state.groups.find(x => String(x.id) === $('ug-group').value);
        const has = g && (grantUser.groups || []).find(x => x.slug === g.slug);
        $('ug-present').hidden = !has || $('ug-duration').value !== 'custom';
        if (has) $('ug-present').textContent = t.key('js.users.grant_present', { term: grantTerm(has) });
        $('ug-unconfirmed').hidden = !state.verifyRequired || !!grantUser.email_verified || !!g && (g.is_default || g.slug === 'admin');
    }
    async function saveGrant() {
        const duration = $('ug-duration').value;
        const body = { id: grantUser.id, group: $('ug-group').value, duration, note: $('ug-note').value.trim(), email: $('ug-email').checked ? 1 : 0 };
        if (duration === 'custom') { body.from = A.momentOf($('ug-from').value); body.to = A.momentOf($('ug-to').value); }
        const group = state.groups.find(g => String(g.id) === body.group);
        const send = async (pw) => {
            const r = await apiCall('admin/user_grant', 'POST', Object.assign({ confirm_password: pw }, body));
            if (r.code !== 'replace') return r;
            if (!(await confirmAction(t.key('js.users.grant_replace_title'), t.key('js.users.grant_replace_body', { now: grantTerm({ expires_at: r.until }), from: fmtDate(r.from) }), { danger: true, okLabel: t.key('js.users.grant_replace_ok') }))) return null;
            body.replace = 1;
            return send(pw);
        };
        const r = group.opens_panel ? await withPassword(t.key('js.users.panel_group_title'),
            t.key('js.users.panel_group_body', { group: group.name, user: grantUser.username }), send) : await send('');
        if (!r) return;
        if (r.success) {
            showToast(r.expires_at ? t.key('js.users.granted_until', { group: r.group, date: fmtDate(r.expires_at) }) : t.key('js.users.granted_permanent', { group: r.group }));
            mailNotSent(r.mail);
            bootstrap.Modal.getOrCreateInstance($('usGrantModal')).hide();
            loadUsers();
        } else {
            $('ug-alert').textContent = '';
            $('ug-alert').appendChild(el('div', { className: 'alert alert-danger py-2 wl-small mt-2', text: r.error || t.key('js.users.grant_failed') }));
        }
    }

    let notifyField = null;
    function notifyBox() {
        if (!notifyField) {
            notifyField = A.adminRichField({ textId: 'un-body', formatId: 'un-format', rows: 4, maxLength: 5000, countMax: 5000, compact: true });
            $('un-rich').appendChild(notifyField.el);
        }
        return notifyField;
    }
    let notifyUser = null;
    function openNotify(u) {
        notifyUser = u;
        titleName('un-name', u);
        $('un-title').value = ''; notifyBox().reset();
        $('un-email').checked = false;
        $('un-alert').textContent = '';
        bootstrap.Modal.getOrCreateInstance($('usNotifyModal')).show();
    }

    async function sendNotify() {
        const r = await apiCall('admin/user_notify', 'POST', { id: notifyUser.id, title: $('un-title').value.trim(), body: notifyBox().getValue().trim(), format: notifyBox().getFormat(), email: $('un-email').checked ? 1 : 0 });
        if (r.success) {
            showToast(t.key(r.mail === 'sent' ? 'js.users.sent_email' : 'js.users.sent'));
            mailNotSent(r.mail);
            bootstrap.Modal.getOrCreateInstance($('usNotifyModal')).hide();
        } else {
            $('un-alert').textContent = '';
            $('un-alert').appendChild(el('div', { className: 'alert alert-danger py-2 wl-small mt-2', text: r.error || t.key('js.users.send_failed') }));
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        const loadUsersDebounced = debounce(() => loadUsers(), DEBOUNCE.sort);
        usSort = makeSortStack({ table: $('us-table'), defaultSort: [{ col: 'created', dir: 'desc' }], onChange: () => { state.us.page = 1; loadUsersDebounced(); } });
        usSort.bindHeaders();
        $('us-search').addEventListener('input', debounce(() => { state.us.search = $('us-search').value.trim(); state.us.page = 1; loadUsers(); }, window.AdminCommon.DEBOUNCE.search));
        let findName = '';
        const fm = /^#find=(.+)$/.exec(location.hash || '');
        if (fm) {
            try { findName = decodeURIComponent(fm[1]); } catch (e) { findName = ''; }
            history.replaceState(null, '', location.pathname + location.search);
        }
        if (findName) { $('us-search').value = findName; state.us.search = findName; }
        bindSearchClear($('us-search'), $('us-search-clear'), () => { state.us.search = ''; state.us.page = 1; loadUsers(); });
        $('us-filter-status').addEventListener('change', () => { state.us.status = $('us-filter-status').value; state.us.page = 1; loadUsers(); });
        $('us-filter-group').addEventListener('change', () => { state.us.group = $('us-filter-group').value; state.us.page = 1; loadUsers(); });
        $('ug-fields').addEventListener('submit', (e) => { e.preventDefault(); withBusy($('ug-save'), saveGrant); });
        $('ug-group').addEventListener('change', () => { $('ug-save').disabled = $('ug-group').value === ''; ugNote(); });
        $('ug-duration').addEventListener('change', () => { $('ug-custom').classList.toggle('d-hidden', $('ug-duration').value !== 'custom'); ugNote(); });
        $('un-fields').addEventListener('submit', (e) => { e.preventDefault(); withBusy($('un-send'), sendNotify); });
        const pickAll = $('us-pick-all');
        if (pickAll) pickAll.addEventListener('change', () => {
            (state.us.rows || []).forEach(u => { if (pickAll.checked) state.picked.add(u.id); else state.picked.delete(u.id); });
            document.querySelectorAll('#us-body .us-pick').forEach(b => { b.checked = pickAll.checked; });
            syncPickAll();
        });
        $('us-picked-clear').addEventListener('click', () => {
            state.picked.clear();
            document.querySelectorAll('#us-body .us-pick').forEach(b => { b.checked = false; });
            syncPickAll();
        });
        const addBtn = $('us-add-btn');
        if (addBtn) addBtn.addEventListener('click', openAdd);
        if ($('ua-fields')) $('ua-fields').addEventListener('submit', (e) => { e.preventDefault(); saveAdd(); });
        const uaGen = $('ua-gen');
        if (uaGen) uaGen.addEventListener('click', uaGenerate);
        const uaVerify = $('ua-verify');
        if (uaVerify) uaVerify.addEventListener('change', () => { uaHint(); uaValidate(); });
        ['ua-username', 'ua-email', 'ua-password'].forEach(id => {
            const f = $(id);
            if (f) { f.addEventListener('input', uaValidate); f.addEventListener('blur', () => { uaLeft.add(id); uaValidate(); }); }
        });
        $('ua-copy').addEventListener('click', () => A.copyToClipboard($('ua-done-login').textContent, $('ua-copy')));
        $('userAddModal').addEventListener('hidden.bs.modal', () => { uaShow(false); $('ua-password').value = ''; });
        loadGroups().then(loadUsers).then(() => {
            if (!findName) return;
            const hit = (state.us.rows || []).find(x => String(x.username).toLowerCase() === findName.toLowerCase());
            if (hit) US.openEdit(hit);
        });
    });

    Object.assign(US, { loadUsers });
})();
