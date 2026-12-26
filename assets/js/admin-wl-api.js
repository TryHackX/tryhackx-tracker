(function () {
    'use strict';
    const { apiCall, el, badge, iconBtn, stateRow, debounce, DEBOUNCE, showToast, confirmAction, withPassword, withBusy, makeSortStack, renderPagination, fmtBytes, fmtDate, copyToClipboard, bindSearchClear, snapIcons } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const bodyDs = document.body.dataset;
    const WL = window.WL;
    const { turn, state, abWords, abWhy } = WL;

    const OPENS_ACCOUNTS = ['users', 'all'];

    async function loadClients() {
        const body = $('cl-body');
        body.textContent = '';
        const mine = turn('clients');
        const r = await apiCall('admin/fetch_api_clients');
        if (!mine()) return;
        if (r.error) { body.appendChild(stateRow(10, r.error, true)); return; }
        state.cl.accountKeys = r.account_keys || [];
        $('cl-total').replaceChildren(t.key(r.clients.length === 1 ? 'js.wl.clients_one' : 'js.wl.clients_many', { n: r.clients.length }),
            ...(r.api_enabled ? [] : [' · ', t.key('js.wl.api_disabled_in_settings')]));
        if (!r.clients.length) body.appendChild(stateRow(10, t.key('js.wl.no_api_clients')));
        r.clients.forEach(c => {
            const tr = el('tr', { 'data-id': c.id });
            const chip = (icon, text, tone, title) => el('span', { className: 'wl-cl-chip' + (tone ? ' wl-cl-chip-' + tone : ''), title: title || null },
                [Dom.glyph(icon), text]);
            const feats = [];
            if ((c.scope === 'whitelist' || c.scope === 'all') && c.auto_approve === false) feats.push(chip('bi-hourglass-split', t.key('js.wl.cl_approve_rev'), 'warn'));
            if ((c.scope === 'abuse' || c.scope === 'all') && c.abuse_auto_block === true) feats.push(chip('bi-shield-exclamation', t.key('js.wl.cl_abuse_auto_badge'), 'warn'));
            if (c.required_fields && c.required_fields.length) feats.push(chip('bi-asterisk', c.required_fields.join(', ')));
            if ((c.scope === 'whitelist' || c.scope === 'all') && (c.describe_mode === 'queue' || c.describe_mode === 'publish')) {
                feats.push(chip('bi-file-earmark-text', t.key(c.describe_mode === 'publish' ? 'js.wl.cl_describe_badge_publish' : 'js.wl.cl_describe_badge_queue')));
            }
            if (c.image_domains && c.image_domains.length) {
                feats.push(chip('bi-images', t.key('js.wl.cl_imgdomains_badge', { list: c.image_domains.join(', ') }), '', c.image_domains.join(', ')));
                feats.push(chip(c.image_consent === true ? 'bi-check-circle' : 'bi-exclamation-circle',
                    t.key(c.image_consent === true ? 'js.wl.cl_consent_yes' : (c.image_consent === false ? 'js.wl.cl_consent_no' : 'js.wl.cl_consent_none')),
                    c.image_consent === true ? 'ok' : 'warn'));
            }
            if (feats.length) tr.className = 'wl-cl-has-sub';
            tr.appendChild(el('td', { className: 'wl-cl-label', text: c.label, title: c.label }));
            tr.appendChild(el('td', { className: 'col-badge' }, badge(c.scope || 'whitelist', c.scope === 'all' ? 'wl-b-warn' : '')));
            tr.appendChild(el('td', { className: 'wl-mono' }, el('code', { text: c.key_id })));
            tr.appendChild(el('td', { className: 'wl-mono' }, el('code', { className: 'text-muted', text: '····' + (c.secret_hint || '') })));
            const sw = el('input', { type: 'checkbox', className: 'form-check-input', role: 'switch', title: c.enabled ? t.key('js.wl.enabled_click_disable') : t.key('js.wl.disabled_click_enable') });
            sw.checked = !!c.enabled;
            sw.addEventListener('change', async () => {
                const rr = await apiCall('admin/api_client_update', 'POST', { id: c.id, enabled: sw.checked ? 1 : 0 });
                if (rr.success) showToast(sw.checked ? t.key('js.wl.client_enabled') : t.key('js.wl.client_disabled'), 'success'); else { showToast(rr.error || t.key('js.wl.update_failed'), 'danger'); sw.checked = !sw.checked; }
            });
            tr.appendChild(el('td', { className: 'wl-enabled' }, el('div', { className: 'form-check form-switch m-0 d-inline-block' }, sw)));
            tr.appendChild(el('td', { className: 'wl-date', text: fmtDate(c.created_at) }));
            tr.appendChild(el('td', { className: 'wl-date', text: c.last_used_at ? fmtDate(c.last_used_at) : t.key('js.common.never') }));
            tr.appendChild(el('td', { className: 'wl-ip', text: c.last_used_ip || '—', title: c.last_used_ip || '' }));
            tr.appendChild(el('td', { className: 'wl-num', text: String(c.requests_count) }));
            const act = el('td', { className: 'wl-actions' });
            act.appendChild(iconBtn('bi-sliders', t.key('js.wl.cl_settings'), 'btn-outline-secondary', async () => {
                const done = await clientOpts({ title: t.key('js.wl.cl_opts_edit'), client: c, okLabel: t.key('js.common.save'), submit: (v) => {
                    const body = { id: c.id, label: v.label, image_domains: v.image_domains };
                    ['auto_approve', 'abuse_auto_block', 'required_fields', 'describe_mode', 'describe_accounts'].forEach(k => { if (v[k] !== undefined) body[k] = v[k]; });
                    return apiCall('admin/api_client_update', 'POST', body);
                } });
                if (done) { showToast(t.key('js.wl.cl_saved'), 'success'); loadClients(); }
            }));
            act.appendChild(iconBtn('bi-book', t.key('js.wl.cl_docs_copy'), 'btn-outline-secondary', (e) => copyToClipboard(c.docs_url || '', e.currentTarget)));
            act.appendChild(iconBtn('bi-arrow-repeat', t.key('js.wl.cl_rotate'), 'btn-outline-warning', async () => {
                const send = (pw) => apiCall('admin/api_client_rotate', 'POST', { id: c.id, confirm_password: pw });
                const words = t.key('js.wl.cl_rotate_body', { name: c.label });
                const rr = OPENS_ACCOUNTS.includes(c.scope) ? await withPassword(t.key('js.wl.cl_rotate'), words, send)
                    : await confirmAction(t.key('js.wl.cl_rotate'), words, { okLabel: t.key('js.wl.cl_rotate') }) && await send('');
                if (!rr) return;
                if (rr.success) showToken(rr, t.key('js.wl.cl_rotate')); else showToast(rr.error || t.key('js.wl.update_failed'), 'danger');
            }));
            act.appendChild(iconBtn('bi-trash', t.key('js.wl.delete_client'), 'btn-outline-danger', async () => {
                if (!await confirmAction(t.key('js.wl.delete_api_client'), t.key('js.wl.delete_client_confirm', { name: c.label }), { okLabel: t.key('js.common.delete') })) return;
                let rr = await apiCall('admin/api_client_delete', 'POST', { id: c.id });
                if (rr.code === 'in_use') {
                    const what = await askHeir(c, rr);
                    if (!what) return;
                    rr = await apiCall('admin/api_client_delete', 'POST', Object.assign({ id: c.id }, what));
                }
                if (!rr.success) { showToast(rr.error || t.key('js.wl.delete_failed'), 'danger'); return; }
                showToast(rr.accounts_left ? t.key('js.wl.client_deleted_left', { n: rr.accounts_left }) : t.key('js.wl.client_deleted'), rr.accounts_left ? 'warning' : 'success');
                loadClients();
            }));
            tr.appendChild(act);
            body.appendChild(tr);
            if (feats.length) body.appendChild(el('tr', { className: 'wl-cl-sub' }, el('td', { colspan: 10 }, el('div', { className: 'wl-cl-feats' }, feats))));
        });
        snapIcons(body);
    }

    function askHeir(client, said) {
        const modalEl = $('clHeirModal'), modal = bootstrap.Modal.getOrCreateInstance(modalEl), to = $('cl-heir-to'), go = $('cl-heir-go');
        $('cl-heir-name').textContent = client.label;
        $('cl-heir-uses').replaceChildren(...Object.keys(said.uses).map(kind => el('li', null, t.key('js.wl.cl_uses_' + kind, { n: t.num(said.uses[kind]) }))));
        to.replaceChildren(el('option', { value: '', text: t.key(said.heirs.length ? 'js.wl.cl_heir_pick' : 'js.wl.cl_heir_none') }),
            ...said.heirs.map(k => el('option', { value: String(k.id), text: t.key('js.wl.cl_heir_move', { name: k.label }) })),
            el('option', { value: 'force', text: t.key('js.wl.cl_heir_lose') }));
        const sync = () => { go.disabled = to.value === ''; };
        sync();
        return new Promise(resolve => {
            let answer = null;
            const ok = () => { answer = to.value === 'force' ? { force: true } : { move_to: Number(to.value) }; modal.hide(); };
            to.addEventListener('change', sync);
            go.addEventListener('click', ok);
            modalEl.addEventListener('hidden.bs.modal', () => { to.removeEventListener('change', sync); go.removeEventListener('click', ok); resolve(answer); }, { once: true });
            modal.show();
        });
    }

    function clientOpts({ title, client, okLabel, submit }) {
        const modalEl = $('clOptsModal');
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        const label = $('cl-opts-label'), scope = $('cl-opts-scope'), approve = $('cl-opts-approve');
        const abuse = $('cl-opts-abuse');
        const imgDomains = $('cl-opts-imgdomains');
        const describe = $('cl-opts-describe'), describeAcc = $('cl-opts-describe-accounts');
        const describeAccField = $('cl-opts-describe-accounts-field');
        const boxes = [...modalEl.querySelectorAll('.cl-opts-field')];
        const aboxes = [...modalEl.querySelectorAll('.cl-opts-afield')];
        const docs = $('cl-opts-docs'), openLink = $('cl-opts-docs-open');
        $('cl-opts-title').textContent = title;
        $('cl-opts-save').textContent = okLabel;
        label.value = client ? client.label : '';
        scope.value = client ? (client.scope || 'whitelist') : 'whitelist';
        scope.disabled = !!client;
        $('cl-opts-scope-hint').textContent = client ? t.key('js.wl.cl_scope_locked') : t.key('js.wl.cl_scope_hint');
        approve.value = client && client.auto_approve === false ? 'review' : 'auto';
        abuse.value = client && client.abuse_auto_block === true ? 'auto' : 'review';
        const have = new Set((client && client.required_fields) || []);
        imgDomains.value = client && Array.isArray(client.image_domains) ? client.image_domains.join('\n') : '';
        describe.value = client && client.describe_mode ? client.describe_mode : 'off';
        describeAcc.replaceChildren(el('option', { value: '', text: t.key('js.wl.cl_describe_acc_self') }),
            ...(state.cl.accountKeys || []).filter(k => !client || k.id !== client.id).map(k => el('option', { value: String(k.id), text: k.label })));
        describeAcc.value = client && client.describe_accounts ? String(client.describe_accounts) : '';
        if (describeAcc.selectedIndex < 0) describeAcc.value = '';
        boxes.forEach(b => { b.checked = have.has(b.value); });
        aboxes.forEach(b => { b.checked = have.has(b.value); });

        const canSubmit = () => scope.value === 'whitelist' || scope.value === 'all';
        const canAbuse = () => scope.value === 'abuse' || scope.value === 'all';
        const canUsers = () => scope.value === 'users' || scope.value === 'all';

        const read = () => {
            const v = { label: label.value.trim(), scope: scope.value, image_domains: imgDomains.value.split(/[\s,;]+/).filter(Boolean) };
            const fields = [];
            if (canSubmit()) {
                v.auto_approve = approve.value !== 'review' ? 1 : 0;
                v.describe_mode = describe.value;
                v.describe_accounts = describeAcc.value ? Number(describeAcc.value) : null;
                fields.push(...boxes.filter(b => b.checked).map(b => b.value));
            }
            if (canAbuse()) {
                v.abuse_auto_block = abuse.value === 'auto' ? 1 : 0;
                fields.push(...aboxes.filter(b => b.checked).map(b => b.value));
            }
            if (canSubmit() || canAbuse()) v.required_fields = fields;
            return v;
        };
        const paint = () => {
            const v = read();
            const url = docsUrlFor(v.scope, v.auto_approve !== 0, v.required_fields || [], v.abuse_auto_block === 1, v.describe_mode);
            describeAccField.hidden = describe.value === 'off';
            describeAcc.options[0].textContent = t.key(canUsers() ? 'js.wl.cl_describe_acc_self' : 'js.wl.cl_describe_acc_none');
            docs.textContent = url;
            openLink.href = url;
        };

        const ENDPOINTS = {
            whitelist: ['v1/whitelist/submit', 'v1/whitelist/describe', 'v1/whitelist/ping'],
            abuse: ['v1/blacklist/submit'],
            users: ['v1/users/lookup', 'v1/users/provision', 'v1/users/grant', 'v1/users/revoke',
                    'v1/auth/login', 'v1/auth/logout', 'v1/auth/verify', 'v1/auth/merge', 'v1/auth/status'],
            shop: ['v1/users/lookup', 'v1/users/grant', 'v1/users/revoke'],
            federation: ['v1/federation/ping', 'v1/federation/export'],
        };
        ENDPOINTS.all = [...ENDPOINTS.whitelist, ...ENDPOINTS.abuse, ...ENDPOINTS.users, ...ENDPOINTS.federation];

        const bridgeOn = (document.body.dataset.bridgeOn || '0') === '1';
        const submitBlock = $('cl-opts-submit-block');
        const abuseBlock = $('cl-opts-abuse-block');
        const bridgeNote = $('cl-opts-bridge-note');
        const canBox = $('cl-opts-can');

        const applyScope = () => {
            submitBlock.hidden = !canSubmit();
            abuseBlock.hidden = !canAbuse();
            canBox.textContent = '';
            canBox.appendChild(el('div', { className: 'cl-can-head', text: t.key('js.wl.cl_can') }));
            const list = el('div', { className: 'cl-can-list' });
            (ENDPOINTS[scope.value] || []).forEach(e => list.appendChild(el('code', { text: e })));
            canBox.appendChild(list);
            if (!canSubmit()) {
                canBox.appendChild(el('div', { className: 'cl-hint', text: t.key('js.wl.cl_only_wl') }));
            }
            bridgeNote.hidden = !canUsers();
            if (canUsers()) {
                bridgeNote.className = 'cl-note ' + (bridgeOn ? 'cl-note-ok' : 'cl-note-warn');
                bridgeNote.textContent = t.key(bridgeOn ? 'js.wl.cl_bridge_on' : 'js.wl.cl_bridge_off');
            }
            if (scope.value === 'federation') {
                canBox.appendChild(el('div', { className: 'cl-hint', text: t.key('js.wl.cl_fed_note') }));
            }
            if (scope.value === 'shop') {
                canBox.appendChild(el('div', { className: 'cl-hint', text: t.key('js.wl.cl_shop_note') }));
            }
            paint();
        };
        applyScope();
        const watched = [label, approve, abuse, describe, describeAcc, ...boxes, ...aboxes];
        watched.forEach(c => c.addEventListener('change', paint));
        scope.addEventListener('change', applyScope);

        const refused = $('cl-opts-alert');
        refused.textContent = '';
        return new Promise(resolve => {
            let done = null;
            const save = async () => {
                const v = read();
                if (!v.label) { label.focus(); return; }
                $('cl-opts-save').disabled = true;
                refused.textContent = '';
                const r = await submit(v);
                $('cl-opts-save').disabled = false;
                if (r && r.success) { done = r; modal.hide(); return; }
                if (r) refused.replaceChildren(r.error || t.key('js.wl.create_failed'));
            };
            const onHide = () => {
                $('cl-opts-save').removeEventListener('click', save);
                modalEl.removeEventListener('hidden.bs.modal', onHide);
                watched.forEach(c => c.removeEventListener('change', paint));
                scope.removeEventListener('change', applyScope);
                resolve(done);
            };
            $('cl-opts-save').addEventListener('click', save);
            modalEl.addEventListener('hidden.bs.modal', onHide);
            modal.show();
            setTimeout(() => label.focus(), 250);
        });
    }

    function docsUrlFor(scope, autoApprove, fields, autoBlock, describe) {
        const u = new URL((document.body.dataset.apiBase || '/').replace(/api\.php\?endpoint=$/, ''), location.href);
        u.searchParams.set('action', 'apidocs');
        u.searchParams.set('scope', scope || 'whitelist');
        const submits = scope === 'whitelist' || scope === 'all';
        const reports = scope === 'abuse' || scope === 'all';
        if (submits) u.searchParams.set('approve', autoApprove ? 'auto' : 'review');
        if (reports) u.searchParams.set('block', autoBlock ? 'auto' : 'review');
        if (submits && (describe === 'queue' || describe === 'publish')) u.searchParams.set('describe', describe);
        if ((submits || reports) && fields && fields.length) u.searchParams.set('fields', fields.join(','));
        return u.toString();
    }

    function showToken(r, title) {
        $('token-title').textContent = title;
        $('token-label').textContent = r.label;
        $('token-keyid').textContent = r.key_id;
        $('token-value').textContent = r.bearer;
        $('token-docs').textContent = r.docs_url || '';
        $('token-docs-open').href = r.docs_url || '#';
        bootstrap.Modal.getOrCreateInstance($('tokenModal')).show();
        loadClients();
    }

    function initClientCreate() {
        $('btn-cl-create').addEventListener('click', async () => {
            const done = await clientOpts({ title: t.key('js.wl.cl_opts_create'), client: null, okLabel: t.key('js.wl.create'), submit: (v) => {
                const send = (pw) => apiCall('admin/api_client_create', 'POST', Object.assign({ confirm_password: pw }, v));
                return OPENS_ACCOUNTS.includes(v.scope) ? withPassword(t.key('js.wl.cl_opts_create'), t.key('js.wl.cl_password_why'), send) : send('');
            } });
            if (done) showToken(done, t.key('js.wl.token_title'));
        });
        $('token-copy').addEventListener('click', (e) => copyToClipboard($('token-value').textContent, e.currentTarget));
        $('token-docs-copy').addEventListener('click', (e) => copyToClipboard($('token-docs').textContent, e.currentTarget));
        $('cl-opts-docs-copy').addEventListener('click', (e) => copyToClipboard($('cl-opts-docs').textContent, e.currentTarget));
    }

    let abSort = null;
    async function loadApiBans() {
        const body = $('ab-body');
        body.textContent = '';
        body.appendChild(stateRow(9));
        const p = new URLSearchParams({ page: String(state.ab.page), sort: abSort.serialize(), status: state.ab.status });
        if (state.ab.search) p.set('search', state.ab.search);
        const mine = turn('api-bans');
        const r = await apiCall('admin/fetch_api_bans&' + p.toString());
        if (!mine()) return;
        body.textContent = '';
        if (r.error) { body.appendChild(stateRow(9, r.error, true)); return; }
        $('ab-total').textContent = t.key(r.total === 1 ? 'js.wl.bans_one' : 'js.wl.bans_many', { n: r.total });
        if (!r.rows.length) body.appendChild(stateRow(9, state.ab.status === 'active' ? t.key('js.wl.no_active_api_bans') : t.key('js.wl.no_api_bans')));
        r.rows.forEach(b => {
            const tr = el('tr', { className: b.active ? '' : 'wl-row-muted', 'data-id': b.id });
            tr.appendChild(el('td', { className: 'wl-ip wl-mono', title: b.ip }, el('code', { text: b.ip })));
            tr.appendChild(el('td', { className: 'text-muted wl-small wl-mono', text: b.ip_bucket !== b.ip ? b.ip_bucket : '', title: b.ip_bucket !== b.ip ? b.ip_bucket : '' }));
            tr.appendChild(el('td', { className: 'wl-reason col-badge col-start', title: abWords(b) || abWhy(b) }, [badge(abWhy(b), b.reason === 'manual' ? 'wl-b-muted' : 'wl-b-bad'),
                abWords(b) ? el('div', { className: 'text-muted wl-small', text: abWords(b) }) : null]));
            tr.appendChild(el('td', { className: 'wl-mono' }, b.key_id ? el('code', { text: b.key_id }) : '—'));
            tr.appendChild(el('td', { className: 'wl-small wl-endpoint', text: b.endpoint || '—', title: b.endpoint || '' }));
            tr.appendChild(el('td', { className: 'wl-date', text: fmtDate(b.created_at) }));
            tr.appendChild(el('td', { className: 'wl-date', text: fmtDate(b.expires_at) }));
            const lifted = b.lifted_at ? fmtDate(b.lifted_at) + (b.lifted_by ? ' (' + b.lifted_by + ')' : '') : (b.active ? '' : t.key('js.wl.expired'));
            tr.appendChild(el('td', { className: 'wl-date', text: lifted, title: lifted }));
            const act = el('td', { className: 'wl-actions' });
            act.appendChild(iconBtn('bi-eye', b.has_snapshot ? t.key('js.wl.view_request', { size: fmtBytes(b.snapshot_len) }) : t.key('js.wl.view'), 'btn-outline-info', () => openSnapshot(b.id)));
            if (b.active) act.appendChild(iconBtn('bi-unlock', t.key('js.wl.lift_ban'), 'btn-outline-success', () => liftBan(b.id)));
            tr.appendChild(act);
            body.appendChild(tr);
        });
        snapIcons(body);
        state.ab.page = r.page;
        renderPagination($('ab-pagination'), { total: r.total, page: r.page, pages: r.pages, onPage: (p2) => { state.ab.page = p2; loadApiBans(); } });
    }

    async function liftBan(id) {
        if (!await confirmAction(t.key('js.wl.lift_api_ban'), t.key('js.wl.lift_ban_confirm'), { okLabel: t.key('js.wl.lift'), danger: false })) return false;
        const r = await apiCall('admin/api_ban_lift', 'POST', { id });
        if (r.success) { showToast(t.key('js.wl.ban_lifted'), 'success'); loadApiBans(); } else showToast(r.error || t.key('js.common.failed'), 'danger');
        return !!r.success;
    }

    let currentSnapshotJson = '';
    async function openSnapshot(id) {
        const modal = bootstrap.Modal.getOrCreateInstance($('snapshotModal'));
        $('snapshot-title-id').textContent = '#' + id;
        $('snapshot-meta').textContent = '';
        $('snapshot-pre').textContent = t.key('js.common.loading');
        $('snapshot-lift').classList.add('d-hidden');
        modal.show();
        const mine = turn('snapshot');
        const r = await apiCall('admin/fetch_api_bans&id=' + encodeURIComponent(id));
        if (!mine()) return;
        if (r.error) { $('snapshot-pre').textContent = r.error; return; }
        const b = r.ban;
        const meta = $('snapshot-meta');
        const add = (k, v) => meta.appendChild(el('div', { className: 'wl-kv-item' }, [el('div', { className: 'wl-kv-label', text: k }),
            el('div', { className: 'wl-kv-value' }, Array.isArray(v) ? v : [v == null || v === '' ? '—' : (t.isKey(v) ? v : String(v))])]));
        add(t.key('js.wl.snap_ip'), b.ip + (b.ip_bucket !== b.ip ? ' (' + b.ip_bucket + ')' : ''));
        add(t.key('js.wl.snap_reason'), [abWhy(b), abWords(b) ? ': ' + abWords(b) : '']);
        add(t.key('js.wl.snap_key_id'), b.key_id);
        add(t.key('js.wl.snap_endpoint'), b.endpoint);
        add(t.key('js.wl.snap_created'), fmtDate(b.created_at));
        add(t.key('js.wl.snap_expires'), [fmtDate(b.expires_at)].concat(b.active ? [' (', t.key('js.wl.active'), ')'] : []));
        add(t.key('js.wl.snap_lifted'), b.lifted_at ? [fmtDate(b.lifted_at)].concat(b.lifted_by ? [' ', t.key('js.wl.lifted_by', { name: b.lifted_by })] : []) : '');
        currentSnapshotJson = b.request_snapshot == null ? '' : (typeof b.request_snapshot === 'string' ? b.request_snapshot : JSON.stringify(b.request_snapshot, null, 2));
        $('snapshot-pre').textContent = currentSnapshotJson || t.key('js.wl.no_snapshot');
        if (b.active) {
            const lift = $('snapshot-lift');
            lift.classList.remove('d-hidden');
            lift.onclick = async () => { if (await liftBan(b.id)) modal.hide(); };
        }
    }

    function initApiBanAdd() {
        const modal = bootstrap.Modal.getOrCreateInstance($('abAddModal'));
        $('btn-ab-add').addEventListener('click', () => { $('ab-add-ip').value = ''; $('ab-add-days').value = bodyDs.apiBanDays || '30'; $('ab-add-reason').value = ''; $('ab-add-alert').textContent = ''; modal.show(); });
        $('ab-add-form').addEventListener('submit', (e) => {
            e.preventDefault();
            withBusy(e.currentTarget.querySelector('[type="submit"]'), async () => {
                const alert = $('ab-add-alert');
                alert.textContent = '';
                const r = await apiCall('admin/api_ban_add', 'POST', { ip: $('ab-add-ip').value.trim(), days: parseInt($('ab-add-days').value, 10) || 0, reason: $('ab-add-reason').value });
                if (r.success) {
                    const ip = $('ab-add-ip').value.trim();
                    showToast(r.extended ? t.key('js.wl.ip_ban_extended', { ip, date: fmtDate(r.expires_at) }) : t.key('js.wl.ip_banned_for_days', { ip, n: r.days }), 'success');
                    modal.hide(); loadApiBans();
                }
                else alert.appendChild(el('div', { className: 'alert alert-danger py-2 wl-small', text: r.error || t.key('js.common.failed') }));
            });
        });
        $('snapshot-copy').addEventListener('click', (e) => copyToClipboard(currentSnapshotJson || '', e.currentTarget));
    }

    document.addEventListener('DOMContentLoaded', () => {
        const loadAbDebounced = debounce(() => loadApiBans(), DEBOUNCE.sort);
        abSort = makeSortStack({ table: $('ab-table'), defaultSort: [{ col: 'date', dir: 'desc' }], onChange: () => { state.ab.page = 1; loadAbDebounced(); } });
        abSort.bindHeaders();
        initClientCreate();
        initApiBanAdd();
        const abSearch = $('ab-search');
        abSearch.addEventListener('input', debounce(() => { state.ab.search = abSearch.value.trim(); state.ab.page = 1; loadApiBans(); }, window.AdminCommon.DEBOUNCE.search));
        bindSearchClear(abSearch, $('ab-search-clear'), () => { state.ab.search = ''; state.ab.page = 1; loadApiBans(); });
        $('ab-status').addEventListener('change', (e) => { state.ab.status = e.target.value; state.ab.page = 1; loadApiBans(); });
    });

    Object.assign(WL, { loadClients, loadApiBans });
})();
