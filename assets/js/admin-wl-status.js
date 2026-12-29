(function () {
    'use strict';
    const { apiCall, el, badge, kv, showToast, confirmAction, promptPassword, fmtBytes, fmtDate, fmtAgo } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const bodyDs = document.body.dataset;
    const WL = window.WL;
    const { state } = WL;

    async function loadStatus() {
        const s = await apiCall('admin/whitelist_status');
        if (s.__expired) return;
        if (s.error) { showToast(t.key('js.wl.status_error', {error: s.error}), 'danger'); return; }
        renderStatus(s);
    }

    async function modeTest(btn) {
        const prev = btn.textContent;
        btn.disabled = true;
        btn.textContent = t.key('js.wl.asking');
        const r = await apiCall('admin/tracker_mode', 'POST', { op: 'status' });
        btn.textContent = prev;
        btn.disabled = false;
        showToast((r && (r.message || r.error)) || t.key('js.wl.no_answer'), r && r.success ? 'success' : 'error');
        loadStatus();
    }

    async function modeSwitch(mode) {
        const to = mode === 'whitelist' ? t.key('js.wl.mode_whitelist') : t.key('js.wl.mode_blacklist');
        if (!await confirmAction(t.key('js.wl.switch_title', {to}),
            t.key('js.wl.switch_body'),
            { after: mode === 'whitelist'
                ? t.key('js.wl.switch_after_whitelist')
                : t.key('js.wl.switch_after_blacklist'),
              okLabel: t.key('js.wl.switch_ok'), danger: true })) return;
        const pw = await promptPassword(t.key('js.wl.switch_pw_title'), t.key('js.common.confirm_password'));
        if (!pw) return;
        const r = await apiCall('admin/tracker_mode', 'POST', { op: 'switch', mode, password: pw });
        showToast((r && (r.message || r.error)) || t.key('js.common.failed'), r && r.success ? 'success' : 'error');
        loadStatus();
    }

    function renderStatus(s) {
        const grid = el('div');
        const st = s.state || {};
        const perm = s.permissions || {};
        const ag = (s.schedule && s.schedule.agreement) || null;
        const modeParts = [badge(s.mode === 'whitelist' ? t.key('js.wl.mode_whitelist') : t.key('js.wl.mode_blacklist'),
                                 s.mode === 'whitelist' ? 'wl-b-ok' : 'wl-b-warn')];
        if (ag && ag.stopped) {
            modeParts.push(' ', badge(t.key('js.wl.tracker_stopped'), 'wl-b-bad'));
            modeParts.push(el('div', { className: 'wl-small text-danger', text: t.key('js.wl.tracker_stopped_desc') }));
        } else if (ag && ag.known && ag.match === false) {
            modeParts.push(' ', badge(t.key('js.wl.tracker_running', {mode: String(ag.actual || '').toUpperCase()}), 'wl-b-bad'));
            modeParts.push(el('div', { className: 'wl-small text-danger', text: t.key('js.wl.mode_disagree') }));
        } else if (ag && ag.known) {
            modeParts.push(' ', el('span', { className: 'wl-small text-muted', text: t.key('js.wl.mode_confirmed') }));
        } else if (ag) {
            modeParts.push(el('div', { className: 'wl-small text-muted' }, [t.key('js.wl.mode_unknown')].concat(ag.error ? [': ', t.find(ag.error, 'api.')] : ['.'])));
        }
        const modeActs = el('div', { className: 'wl-mode-acts' });
        const testBtn = el('button', { needs: 'admin/test_tracker_permission', type: 'button', className: 'btn btn-sm btn-outline-secondary',
            title: t.key('js.wl.test_title') },
            [Dom.glyph('bi-search'), ' ', t.key('js.settings.test')]);
        testBtn.addEventListener('click', () => modeTest(testBtn));
        modeActs.appendChild(testBtn);
        const other = s.mode === 'whitelist' ? 'blacklist' : 'whitelist';
        const modeAcc = (m) => m === 'whitelist' ? t.key('js.wl.mode_whitelist_acc') : t.key('js.wl.mode_blacklist_acc');
        const needsSwitch = ag && ag.known && ag.match === false;
        const swBtn = el('button', { needs: 'admin/tracker_mode', type: 'button',
            className: 'btn btn-sm ' + (needsSwitch ? 'btn-outline-warning' : 'btn-outline-secondary'),
            title: needsSwitch
                ? t.key('js.wl.switch_now_title', {mode: modeAcc(s.mode)})
                : t.key('js.wl.switch_other_title', {mode: modeAcc(other)}) },
            [Dom.glyph('bi-arrow-left-right'),
             ' ', needsSwitch ? t.key('js.wl.switch_now_btn') : t.key('js.wl.switch_other_btn', {mode: modeAcc(other)})]);
        swBtn.addEventListener('click', () => modeSwitch(needsSwitch ? s.mode : other));
        modeActs.appendChild(swBtn);
        modeParts.push(modeActs);
        grid.appendChild(kv(t.key('js.wl.kv_tracker_mode'), modeParts));
        const sc = s.schedule;
        if (sc && sc.enabled) {
            const parts = [];
            if (!sc.valid) {
                parts.push(badge(t.key('js.wl.sched_invalid'), 'wl-b-bad'));
            } else {
                const inSync = sc.desired === s.mode;
                parts.push(badge(t.key('js.wl.sched_wants', {mode: sc.desired === 'whitelist' ? t.key('js.wl.mode_whitelist') : t.key('js.wl.mode_blacklist')}), inSync ? 'wl-b-ok' : 'wl-b-warn'));
                if (!inSync) parts.push(' ', badge(t.key('js.wl.sched_out_of_sync'), 'wl-b-warn'));
                parts.push(' ', el('span', { className: 'text-muted', text: sc.next_change ? t.key('js.wl.sched_next', {when: fmtDate(sc.next_change) + ' (' + (sc.next_change_text || sc.next_change_local || '') + ' ' + sc.tz + ')'}) : t.key('js.wl.sched_none') }));
            }
            parts.push(el('div', { className: 'wl-small text-muted', text: sc.describe_text || sc.describe || '' }));
            if (sc.last_result) {
                const okRes = sc.last_result === 'ok';
                parts.push(el('div', { className: 'wl-small' }, [
                    el('span', { className: 'text-muted', text: t.key('js.wl.sched_last') }), ' ',
                    badge(okRes ? t.key('js.wl.ok') : t.key('js.wl.failed_upper'), okRes ? 'wl-b-ok' : 'wl-b-bad'), ' ',
                    el('span', { className: 'text-muted' }, [sc.last_from && sc.last_to ? sc.last_from + ' → ' + sc.last_to + ' ' : '',
                        sc.last_switch_at ? t.key('js.wl.ago', {ago: fmtAgo(Math.floor(s.server_time - sc.last_switch_at))}) : (sc.last_attempt_at ? t.key('js.wl.attempted_ago', {ago: fmtAgo(Math.floor(s.server_time - sc.last_attempt_at))}) : '')]),
                ]));
                if (!okRes && sc.last_error) parts.push(el('div', { className: 'wl-small text-danger', text: t.find(sc.last_error, 'api.') }));
                if (sc.last_notes) parts.push(el('div', { className: 'wl-small text-muted', text: sc.last_notes }));
            }
            if (!sc.cmd_set) parts.push(el('div', { className: 'wl-small text-muted', text: t.key('js.wl.sched_no_cmd') }));
            grid.appendChild(kv(t.key('js.wl.kv_schedule'), parts));
        } else {
            grid.appendChild(kv(t.key('js.wl.kv_schedule'), [badge(t.key('js.wl.off'), 'wl-b-muted'), ' ', el('span', { className: 'text-muted wl-small', text: t.key('js.wl.sched_fixed') })]));
        }
        grid.appendChild(kv(t.key('js.wl.kv_wl_file'), [
            el('code', { className: 'wl-path', text: s.path || t.key('js.wl.not_configured') }), ' ',
            perm.ok ? badge(t.key('js.wl.ok'), 'wl-b-ok') : badge(t.key('js.wl.problem'), 'wl-b-bad'),
        ]));
        grid.appendChild(kv(t.key('js.wl.kv_db_rows'), [
            el('span', { text: t.key('js.wl.n_active', {n: s.counts.active}) }), ' · ',
            el('span', { text: t.key('js.wl.n_banned_rows', {n: s.counts.banned_rows}) }), ' · ',
            el('span', { text: t.key('js.wl.n_banned_hashes', {n: s.counts.banned_hashes}) }),
        ]));
        grid.appendChild(kv(t.key('js.wl.kv_meta_queue'), [
            el('span', { text: t.key('js.wl.n_pending', {n: s.counts.pending_meta}) }), ' · ',
            el('span', { text: t.key('js.wl.n_fetching', {n: s.counts.fetching_meta}) }),
        ]));
        const f = s.file || {};
        grid.appendChild(kv(t.key('js.wl.kv_file'), f.exists
            ? [el('span', { text: t.key('js.wl.file_lines', {n: f.lines_estimate, size: fmtBytes(f.size)}) }), ' · ', el('span', { className: 'text-muted', text: t.key('js.wl.modified', {when: f.mtime ? fmtDate(f.mtime) : '—'}) })]
            : [badge(t.key('js.wl.missing'), 'wl-b-bad')]));
        grid.appendChild(kv(t.key('js.wl.kv_last_regen'), st.generated_at ? [el('span', {}, [fmtDate(st.generated_at) + ' ', t.key('js.wl.regen_detail', {count: st.count, appended: st.appended_since_regen})])] : [t.key('js.common.never')]));
        const pend = st.pending_reload
            ? [badge(st.urgent ? t.key('js.wl.urgent') : t.key('js.wl.meta_pending'), st.urgent ? 'wl-b-warn' : 'wl-b-pending'), ' ', el('span', { className: 'text-muted' }, st.dirty_since ? [t.key('js.wl.pending_for', {ago: fmtAgo(Math.floor(s.server_time - st.dirty_since))}), s.next_reload_in ? t.key('js.wl.next_in', {s: s.next_reload_in}) : ''] : [])]
            : [badge(t.key('js.wl.in_sync'), 'wl-b-ok')];
        if (st.regen_needed) pend.push(' ', badge(t.key('js.wl.regen_needed'), 'wl-b-warn'));
        grid.appendChild(kv(t.key('js.wl.kv_tracker_reload'), pend));
        const lr = st.last_reload_attempt_at
            ? [badge(st.last_reload_ok ? t.key('js.wl.ok') : t.key('js.wl.failed_upper'), st.last_reload_ok ? 'wl-b-ok' : 'wl-b-bad'), ' ', el('span', { className: 'text-muted' }, [t.key('js.wl.ago', {ago: fmtAgo(Math.floor(s.server_time - st.last_reload_attempt_at))}), st.fail_count ? t.key('js.wl.consecutive_failures', {n: st.fail_count}) : ''])]
            : [t.key('js.common.never')];
        if (!st.last_reload_ok && st.last_reload_output) lr.push(el('div', { className: 'wl-small text-danger', text: t.find(st.last_reload_output, 'api.') }));
        grid.appendChild(kv(t.key('js.wl.kv_last_reload'), lr));
        const hb = s.worker_heartbeat_age;
        grid.appendChild(kv(t.key('js.wl.kv_meta_worker'), hb === null || hb === undefined
            ? [badge(t.key('js.wl.not_running'), 'wl-b-muted'), ' ', el('span', { className: 'text-muted wl-small', text: t.key('js.wl.no_heartbeat') })]
            : [badge(hb < 120 ? t.key('js.wl.alive') : t.key('js.wl.stale'), hb < 120 ? 'wl-b-ok' : 'wl-b-warn'), ' ', el('span', { className: 'text-muted', text: t.key('js.wl.heartbeat_ago', {ago: fmtAgo(hb)}) })]));
        grid.appendChild(kv(t.key('js.wl.kv_service'), [
            el('code', { text: (s.service && s.service.name) || t.key('js.wl.none') }), ' ',
            s.service && s.service.auto_reload ? badge(t.key('js.wl.auto_reload'), 'wl-b-ok') : badge(t.key('js.wl.auto_reload_off'), 'wl-b-warn'),
            s.service && !s.service.exec ? [' ', badge(t.key('js.wl.exec_disabled'), 'wl-b-bad')] : null,
        ].flat()));
        window.AdminCommon.settle($('wl-status-grid'), grid);

        const warn = $('wl-status-warnings');
        warn.textContent = '';
        const list = (s.warnings || []).slice();
        if (!perm.ok && perm.errors && perm.errors.length && !list.some(w => w.code === 'file_problem')) {
            list.unshift(...perm.errors.map((text) => ({ level: 'danger', text })));
        }
        if (list.length) {
            list.forEach(w => warn.appendChild(el('li', { className: 'wl-warn-' + (w.level === 'danger' ? 'danger' : 'warn') }, [Dom.glyph(w.level === 'danger' ? 'bi-exclamation-octagon-fill' : 'bi-exclamation-triangle-fill'), ' ', t.find(w.text, 'api.')])));
            (perm.suggestions || []).forEach(sg => warn.appendChild(el('li', { className: 'wl-warn-hint', text: t.find(sg, 'api.listfile.') })));
            warn.classList.remove('d-hidden');
        } else {
            warn.classList.add('d-hidden');
        }
        $('wl-status-updated').textContent = t.key('js.wl.updated_at', {time: new Date().toLocaleTimeString()});
        $('tab-badge-whitelist').textContent = s.counts.active ? String(s.counts.active) : '';
        $('tab-badge-banned').textContent = s.counts.banned_hashes ? String(s.counts.banned_hashes) : '';
    }

    async function regenerate() {
        if (!await confirmAction(t.key('js.wl.regen_title'), t.key('js.wl.regen_body'), { okLabel: t.key('js.wl.regen_ok'), danger: false })) return;
        const btn = $('btn-wl-regen');
        btn.disabled = true;
        const r = await apiCall('admin/whitelist_regenerate', 'POST', { reload: true });
        if (r.success) {
            showToast([t.key('js.wl.regen_written', {count: r.count, size: fmtBytes(r.bytes), ms: r.ms}), r.reload ? (r.reload.ok ? t.key('js.wl.regen_reloaded') : t.key('js.wl.regen_not_reloaded', {out: r.reload.output || t.key('js.wl.see_status')})) : ''], r.reload && r.reload.ok === false ? 'warning' : 'success');
        } else {
            showToast([t.key('js.wl.regen_failed', {error: r.error || t.key('js.wl.unknown')}), r.suggestions && r.suggestions.length ? ' — ' + r.suggestions.join(' ') : ''], 'danger');
        }
        btn.disabled = false;
        loadStatus();
    }

    async function importBlacklist() {
        if (!await confirmAction(t.key('js.wl.import_title'), t.key('js.wl.import_body'), { okLabel: t.key('js.wl.import_ok'), danger: false })) return;
        const r = await apiCall('admin/whitelist_import_blacklist', 'POST', {});
        if (r.success) showToast(t.key('js.wl.import_done', {n: r.imported, skipped: r.skipped, invalid: r.invalid}), 'success');
        else showToast(t.key('js.wl.import_failed', {error: r.error || t.key('js.wl.unknown')}), 'danger');
        loadStatus();
        if (state.view === 'banned') WL.loadBanned();
    }

    function initReloadModal() {
        const modalEl = $('wlReloadModal');
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        $('btn-wl-reload').addEventListener('click', () => {
            if (!bodyDs.service) { showToast(t.key('js.wl.reload_no_service'), 'warning'); return; }
            $('wl-reload-alert').textContent = '';
            $('wl-reload-password').value = '';
            modal.show();
        });
        $('wl-reload-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const alert = $('wl-reload-alert');
            const pw = $('wl-reload-password').value;
            const btn = e.target.querySelector('button[type=submit]');
            btn.disabled = true;
            alert.textContent = '';
            const r = await apiCall('admin/reload_tracker', 'POST', { password: pw });
            if (r.success) {
                modal.hide();
                showToast(r.message || t.key('js.wl.reloaded'), 'success');
                loadStatus();
            } else {
                alert.appendChild(el('div', { className: 'alert alert-danger py-2 wl-small', text: r.error || t.key('js.wl.reload_failed') }));
            }
            btn.disabled = false;
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        $('btn-wl-regen').addEventListener('click', regenerate);
        $('btn-wl-import').addEventListener('click', importBlacklist);
        initReloadModal();
        loadStatus();
        window.AdminCommon.poll(loadStatus, 30000);
    });

    Object.assign(WL, { loadStatus });
})();
