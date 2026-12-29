(function () {
    'use strict';

    const { apiCall, el, badge, kv, stateRow, showToast, fmtAgo, fmtBytes, fmtDate, makeSortStack, busyWith } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const POLL_IDLE = 15000;
    const POLL_BUSY = 2000;

    const state = {
        dbName: document.body.dataset.backupDb || 'tracker',
        archives: [],
        status: null,
        pending: null,
        restoreId: null,
        busy: false,
        restoring: false,
    };

    const when = (ts) => ts ? fmtDate(ts) : '—';
    const bytes = (n) => (Number(n) > 0 ? fmtBytes(n) : '0 B');
    const NL2 = String.fromCharCode(10, 10);

    async function load() {
        const j = await apiCall('admin/backup_status');
        if (!j) return;
        if (j.restoring) { closedForLoading(j.restoring); return; }
        if (j.lost || j.__status >= 500) return;
        if (state.restoring) {
            state.restoring = false;
            if (j.status && j.status.state === 'done') showToast(t.key('js.backups.restored_ok'), 'success');
        }
        state.status = j;
        state.archives = j.archives || [];
        renderStatus(j);
        renderRows(j);
        const running = !!(j.status && j.status.running);
        renderSafety(j);
        renderProgress(j.status, running);
        poll(running);
        $('btn-bk-cancel').classList.toggle('d-hidden', !running || ['closing', 'loading', 'undoing'].includes(j.status.step));
        $('btn-bk-run').disabled = running;
        $('btn-bk-prune').disabled = false;
    }

    let pollAgain = () => {};
    function poll(busy) {
        if (busy === state.busy) return;
        state.busy = busy;
        pollAgain();
    }

    function closedForLoading(r) {
        state.restoring = true;
        poll(true);
        ['btn-bk-run', 'btn-bk-prune'].forEach(id => { $(id).disabled = true; });
        $('btn-bk-cancel').classList.add('d-hidden');
        renderProgress({ step: r.step, percent: r.percent, started_at: r.since }, true);
    }

    function renderStatus(j) {
        const grid = $('bk-status-grid');
        grid.textContent = '';
        const cfg = j.configured || {};
        const chk = j.check || {};
        const st = j.status || {};

        if (j.error && !chk.mode) {
            grid.appendChild(kv(t.key('js.backups.label_backups'), [badge(t.key('js.backups.unavailable'), 'wl-b-bad'), ' ',
                el('span', { className: 'wl-small text-muted', text: t.find(j.error, 'api.') })]));
        } else if (chk.mode === 'script') {
            grid.appendChild(kv(t.key('js.backups.label_covers'), [badge(t.key('js.backups.covers_db_files'), 'wl-b-ok'), ' ',
                el('span', { className: 'text-muted', text: t.key('js.backups.via_script') }),
                el('div', { className: 'wl-small text-muted', text: t.key('js.backups.covers_script_desc') })]));
        } else if (chk.mariadb_dump) {
            grid.appendChild(kv(t.key('js.backups.label_covers'), [badge(t.key('js.backups.db_only'), 'wl-b-ok'), ' ',
                el('span', { className: 'text-muted', text: t.key('js.backups.covers_tracker_db') }),
                el('div', { className: 'wl-small text-muted', text: t.key('js.backups.covers_db_only_desc') })]));
        } else {
            grid.appendChild(kv(t.key('js.backups.label_mode'), [badge(t.key('js.backups.nothing_available'), 'wl-b-bad'),
                el('div', { className: 'wl-small text-muted', text: (chk.error || t.key('js.backups.no_tools')) })]));
        }

        grid.appendChild(kv(t.key('js.backups.label_profile'), [
            el('span', { text: cfg.profile_label ? t.find(cfg.profile_label, 'api.backup.profile_') : (cfg.profile || '—') }),
            el('div', { className: 'wl-small text-muted', text: cfg.items || '' }),
        ]));

        const sc = j.schedule || {};
        const schedParts = cfg.enabled
            ? [sc.valid ? badge(t.key('js.backups.on'), 'wl-b-ok') : badge(t.key('js.backups.off'), 'wl-b-muted'), ' ',
               el('span', { className: 'text-muted', text: sc.describe || '' })]
            : [badge(t.key('js.backups.off'), 'wl-b-muted'), ' ',
               el('span', { className: 'wl-small text-muted', text: t.key('js.backups.sched_off_desc') })];
        if (cfg.enabled && sc.next) {
            schedParts.push(el('div', { className: 'wl-small text-muted', text: t.key('js.backups.next_run', { when: when(sc.next) }) }));
        }
        grid.appendChild(kv(t.key('js.backups.label_schedule'), schedParts));

        if (st.state && st.state !== 'idle') {
            const okRun = st.state === 'done';
            const isRestore = st.mode === 'restore-db', isTrial = st.mode === 'trial';
            const parts = [badge(okRun ? t.key('js.backups.status_ok') : (st.state === 'running' ? t.key('js.backups.status_running') : t.key('js.backups.status_failed')),
                                 okRun ? 'wl-b-ok' : (st.state === 'running' ? 'wl-b-pending' : 'wl-b-bad')), ' ',
                el('span', { className: 'text-muted', text: st.finished_at ? t.key('js.backups.ago', { t: fmtAgo(Math.floor(j.server_time - st.finished_at)) }) : (st.started_at ? t.key('js.backups.started_ago', { t: fmtAgo(Math.floor(j.server_time - st.started_at)) }) : '') })];
            if (isTrial && st.said) parts.push(el('div', { className: 'wl-small text-muted', text: st.said }));
            if (st.bytes && !isRestore && !isTrial) parts.push(el('div', { className: 'wl-small text-muted' }, [bytes(st.bytes), st.encrypted ? t.key('js.backups.encrypted_suffix') : '']));
            if (st.error) parts.push(el('div', { className: 'wl-small text-danger', text: t.find(st.error, 'api.') }));
            if (st.pruned) parts.push(el('div', { className: 'wl-small text-muted', text: t.key('js.backups.rotation_removed', { n: st.pruned }) }));
            grid.appendChild(kv(isRestore ? t.key('js.backups.label_last_restore') : isTrial ? t.key('js.backups.label_last_trial') : t.key('js.backups.label_last_run'), parts));
        } else {
            grid.appendChild(kv(t.key('js.backups.label_last_run'), [el('span', { className: 'text-muted', text: t.key('js.backups.never_run') })]));
        }

        grid.appendChild(kv(t.key('js.backups.label_directory'), [
            el('code', { className: 'wl-path', text: cfg.dir || '—' }),
            el('div', { className: 'wl-small text-muted' }, [
                t.key('js.backups.usage', { n: (j.archives || []).length, used: bytes(j.total_bytes || 0) }),
                j.free_bytes ? t.key('js.backups.free', { free: bytes(j.free_bytes) }) : '' ]),
        ]));
        grid.appendChild(kv(t.key('js.backups.label_retention'), [
            el('span', {}, [cfg.keep_full ? t.key('js.backups.keep_full_n', { n: cfg.keep_full }) : '', cfg.keep_full && cfg.keep ? ', ' : '',
                cfg.keep ? t.key('js.backups.keep_n', { n: cfg.keep }) : '', cfg.keep_full || cfg.keep ? '' : t.key('js.backups.no_count_limit'),
                ' · ', cfg.keep_days ? t.key('js.backups.n_days', { n: cfg.keep_days }) : t.key('js.backups.no_age_limit'),
                ' · ', cfg.max_gb ? t.key('js.backups.max_gb', { n: cfg.max_gb }) : t.key('js.backups.no_size_limit')]),
            el('div', { className: 'wl-small text-muted', text: t.key('js.backups.retention_desc') }),
        ]));
        const newest = (j.archives || [])[0];
        grid.appendChild(kv(t.key('js.backups.label_encryption'), cfg.gpg
            ? [chk.gpg_key === false ? badge(t.key('js.backups.encryption_no_key'), 'wl-b-bad') : badge('gpg', newest && !newest.encrypted ? 'wl-b-warn' : 'wl-b-ok'), ' ',
               el('span', { className: 'text-muted', text: cfg.gpg }),
               newest && !newest.encrypted ? el('div', { className: 'wl-small text-muted', text: t.key('js.backups.encryption_last_plain') }) : null]
            : [badge(t.key('js.backups.none'), 'wl-b-warn'), ' ', el('span', { className: 'wl-small text-muted', text: t.key('js.backups.encryption_none_desc') })]));

        $('bk-dir-label').textContent = cfg.dir || '';
        $('bk-total').textContent = t.key('js.backups.total', { n: (j.archives || []).length, size: bytes(j.total_bytes || 0) });
        $('bk-status-updated').textContent = t.key('js.backups.updated_at', { time: new Date().toLocaleTimeString() });
        renderNotes(j);
    }

    function renderNotes(j) {
        const box = $('bk-notes');
        box.textContent = '';
        const chk = j.check || {};
        if (chk.hint) box.appendChild(el('div', { className: 'nl-note nl-note-info' }, [Dom.glyph('bi-info-circle'), ' ' + chk.hint]));
        const note = (cls, icon, words) => box.appendChild(el('div', { className: 'nl-note ' + cls }, [Dom.glyph(icon), el('span', {}, [' '].concat(words))]));
        if ((j.error || chk.error) && chk.mode) note('nl-note-warn', 'bi-exclamation-triangle', [t.find(j.error || chk.error, 'api.')]);
        const pr = j.problem;
        if (pr && pr.kind === 'late') note('nl-note-bad', 'bi-calendar-x', [t.key('js.backups.late', { when: when(pr.newest) })]);
        if (pr && pr.kind === 'trial') note('nl-note-bad', 'bi-x-octagon', [t.key('js.backups.trial_failed_note')]);
        if (pr && pr.retry_at) note('nl-note-info', 'bi-arrow-repeat', [t.key('js.backups.retry_at', { when: when(pr.retry_at) })]);
        if (j.last_error) box.appendChild(el('div', { className: 'nl-note nl-note-bad' }, [
            Dom.glyph('bi-x-octagon'),
            el('span', {}, [' ', t.key('js.backups.last_failure', { error: t.find(j.last_error, 'api.') })]
                .concat(j.last_error_at ? [' (', t.key('js.backups.ago', { t: fmtAgo(Math.floor(j.server_time - j.last_error_at)) }), ')'] : [])),
        ]));
        if (!(j.archives || []).length && (chk.mode)) box.appendChild(el('div', { className: 'nl-note nl-note-warn' }, [
            Dom.glyph('bi-hdd-stack'),
            el('span', {}, [' ', t.key('js.backups.no_backup_yet')]),
        ]));
    }

    const STEPS = ['starting', 'checksumming', 'verifying', 'saving', 'closing', 'loading', 'undoing', 'trying', 'counting'];
    function stepWord(step) {
        const s = String(step || '');
        const known = STEPS.includes(s) ? s : s.startsWith('dumping') ? 'dumping' : s.startsWith('running') ? 'toolkit' : s.startsWith('encrypting') ? 'encrypting' : '';
        return known ? t.key('js.backups.step_' + known) : (s || t.key('js.common.working'));
    }

    function renderProgress(st, running) {
        const box = $('bk-progress');
        box.classList.toggle('d-hidden', !running);
        if (!running) return;
        $('bk-progress-step').textContent = stepWord(st.step);
        const loading = ['loading', 'undoing', 'trying'].includes(st.step);
        const percent = st.percent !== undefined ? st.percent : (loading && st.bytes ? Math.min(100, Math.floor(100 * (st.loaded || 0) / st.bytes)) : null);
        const bits = [];
        if (st.started_at) bits.push(t.key('js.backups.started_at', { when: when(st.started_at) }));
        if (loading && st.bytes) bits.push(t.key('js.backups.loaded_of', { loaded: bytes(st.loaded || 0), total: bytes(st.bytes) }));
        else if (st.written) bits.push(t.key('js.backups.saved_so_far', { size: bytes(st.written) }));
        if (percent !== null && loading) bits.push(percent + '%');
        $('bk-progress-meta').replaceChildren(...bits.flatMap((x, i) => i ? [' · ', x] : [x]));
        const bar = $('bk-progress-bar');
        bar.classList.toggle('d-hidden', !loading || percent === null);
        bar.setAttribute('aria-valuenow', String(percent || 0));
        bar.firstElementChild.style.width = (percent || 0) + '%';
        const log = $('bk-progress-log');
        log.classList.toggle('d-hidden', !st.log_tail);
        log.textContent = st.log_tail || '';
        log.scrollTop = log.scrollHeight;
    }

    function renderSafety(j) {
        const list = j.safety || [];
        $('bk-safety').classList.toggle('d-hidden', !list.length);
        $('bk-safety-total').textContent = t.key('js.backups.safety_total', { n: list.length, size: bytes(j.safety_bytes || 0) });
        $('bk-safety-rows').replaceChildren(...list.map(a => el('li', {}, [
            el('span', {}, [el('span', { text: when(a.ts) }), ' ', el('code', { text: databaseOf(a) })]),
            el('span', { className: 'text-muted', text: bytes(a.size) }),
            actionsFor(a),
        ])));
    }
    const databaseOf = (a) => (/^before-restore-(.+)-\d{8}-\d{6}$/.exec(a.id) || [])[1] || '';

    let bkSort = null;
    let lastList = [];
    let lastServerTime = 0;
    let lastCheck = null;
    const SORT_KEYS = {
        when:      a => a.ts || 0,
        profile:   a => String(profileName(a)).toLowerCase(),
        size:      a => a.size || 0,
        integrity: a => (a.verified === false ? 0 : a.verified === true ? 2 : 1),
    };
    function sortList(list) {
        const stack = bkSort ? bkSort.get() : [];
        if (!stack.length) return list;
        return list.slice().sort((x, y) => {
            for (const { col, dir } of stack) {
                const get = SORT_KEYS[col];
                if (!get) continue;
                const a = get(x), b = get(y);
                if (a < b) return dir === 'asc' ? -1 : 1;
                if (a > b) return dir === 'asc' ? 1 : -1;
            }
            return 0;
        });
    }

    function renderRows(j) {
        const tb = $('bk-rows');
        tb.textContent = '';
        lastList = j.archives || [];
        if (j.server_time) lastServerTime = j.server_time;
        if (j.check) lastCheck = j.check;
        const list = sortList(lastList);
        if (!list.length) {
            tb.appendChild(stateRow(6, t.key(j.check && j.check.mode ? 'js.backups.no_archives' : 'js.backups.not_available_here')));
            return;
        }
        list.forEach(a => {
            const integrity = a.verified === true ? [badge(t.key('js.backups.verified'), 'wl-b-ok')]
                : a.verified === false ? [badge(t.key('js.backups.status_failed'), 'wl-b-bad')]
                : [badge(t.key('js.backups.not_checked'), 'wl-b-muted')];
            if (a.tried) integrity.push(' ', el('span', { className: 'wl-badge ' + (a.triedok ? 'wl-b-ok' : 'wl-b-bad'), title: a.triedsaid || '' },
                [Dom.glyph('bi-database-check'), ' ', t.key(a.triedok ? 'js.backups.tried' : 'js.backups.tried_bad', { when: when(a.tried).slice(0, 10) })]));
            if (a.encrypted) integrity.push(' ', el('i', { className: 'bi bi-lock-fill text-info', title: t.key('js.backups.encrypted_gpg') }));

            tb.appendChild(el('tr', { 'data-id': a.id }, [
                el('td', {}, [el('span', { text: when(a.ts) }), el('div', { className: 'wl-small bk-on-phone', text: profileName(a) + ' · ' + bytes(a.size || 0) }),
                              el('div', { className: 'wl-small text-muted', text: a.ts ? t.key('js.backups.ago', { t: fmtAgo(Math.floor(j.server_time - a.ts)) }) : '' })]),
                el('td', {}, [el('span', { text: profileName(a), title: a.profile || '' }),
                    a.items ? el('div', { className: 'wl-small text-muted', title: a.items,
                                          text: includesFullDb(a) ? t.key('js.backups.full_db_files') : t.key('js.backups.n_items', { n: String(a.items).split(',').length }) }) : '',
                              a.mode === 'builtin' ? el('div', { className: 'wl-small text-warning', text: t.key('js.backups.builtin_dump') }) : null]),
                el('td', {}, [
                    el('span', { text: bytes(a.size || 0) }),
                    (a.size && state.status && state.status.db_bytes && includesFullDb(a))
                        ? el('div', { className: 'wl-small text-muted',
                                      title: t.key('js.backups.db_size_title', { size: bytes(state.status.db_bytes) }),
                                      text: t.key('js.backups.compressed', { n: Math.round(state.status.db_bytes / a.size) }) })
                        : '',
                ]),
                el('td', {}, [el('span', { className: 'wl-small text-muted', text: a.items || (a.mode === 'builtin' ? t.key('js.backups.tracker_db') : '—'), title: a.items || '' })]),
                el('td', { className: 'col-badge' }, integrity),
                el('td', { className: 'th-actions' }, [actionsFor(a)]),
            ]));
        });
    }

    function actionsFor(a) {
        const button = (look, icon, title, onclick) => el('button', { needs: 'admin/backup_action', className: 'btn btn-sm wl-act btn-outline-' + look, type: 'button', title: title, 'aria-label': title, onclick: onclick },
                                                           [Dom.glyph(icon)]);
        return el('div', { className: 'wl-actions' }, [
            button('info', 'bi-patch-check', t.key('js.backups.verify_title'), () => ask('verify', { id: a.id, archive: a })),
            button('secondary', 'bi-download', t.key('js.backups.download_title'), () => ask('token', { id: a.id })),
            button('warning', 'bi-arrow-counterclockwise', t.key('js.backups.restore_title'), () => openRestore(a)),
            button('danger', 'bi-trash', t.key('js.backups.delete_title'), () => ask('delete', { id: a.id })),
        ]);
    }

    function profileName(a) {
        const known = ((state.status && state.status.profiles) || []).find(x => x.id === a.profile);
        if (known) return String(t.find(known.label, 'api.backup.profile_')).split(' — ')[0];
        return a.profile || (a.mode === 'builtin' ? t.key('js.backups.db_only') : '—');
    }
    const itemsOf = (a) => String(a.items || '').split(',').map(s => s.trim()).filter(Boolean);
    const includesFullDb = (a) => itemsOf(a).includes('tracker-db');

    const COPY = {
        run: {
            title: t.key('js.backups.run_title'), ok: t.key('js.backups.run_ok'), cls: 'btn-outline-success',
            text: () => {
                const c = (state.status && state.status.configured) || {};
                return [t.key('js.backups.run_text', { dir: c.dir || t.key('js.backups.backup_dir') }),
                        c.nice !== undefined ? t.key('js.backups.run_nice', { n: c.nice }) : '',
                        t.key('js.backups.run_text_tail')];
            },
        },
        cancel: { title: t.key('js.backups.cancel_title'), ok: t.key('js.backups.cancel_ok'), cls: 'btn-outline-warning',
                  text: () => t.key('js.backups.cancel_text') },
        verify: { title: t.key('js.backups.verify_modal_title'), ok: t.key('js.backups.verify_ok'), cls: 'btn-outline-info',
                  text: () => t.key('js.backups.verify_text') },
        prune:  { title: t.key('js.backups.prune_title'), ok: t.key('js.backups.prune_ok'), cls: 'btn-outline-secondary',
                  text: () => t.key('js.backups.prune_text') },
        delete: { title: t.key('js.backups.delete_title'), ok: t.key('js.common.delete'), cls: 'btn-outline-danger',
                  text: () => t.key('js.backups.delete_text') },
        token:  { title: t.key('js.backups.token_title'), ok: t.key('js.backups.token_ok'), cls: 'btn-outline-secondary',
                  text: () => t.key('js.backups.token_text') },
        restore: { title: t.key('js.backups.restore_files_title'), ok: t.key('js.backups.restore_ok'), cls: 'btn-outline-warning',
                   text: () => t.key('js.backups.restore_text') },
        'restore-dry': { title: t.key('js.backups.restore_dry_title'), ok: t.key('js.backups.restore_dry_ok'), cls: 'btn-outline-info',
                         text: () => t.key('js.backups.restore_dry_text') },
        'restore-db': {
            title: t.key('js.backups.restore_db_title'), ok: t.key('js.backups.restore_db_ok'), cls: 'btn-outline-danger', needsName: true,
            text: () => [t.key('js.backups.restore_db_text', { db: state.dbName })]
                .concat(state.restoreLight ? [' ', el('strong', { text: t.key('js.backups.restore_db_light') })] : []),
        },
    };

    function ask(op, opts) {
        const c = COPY[op === 'restore' && opts.dry_run ? 'restore-dry' : op];
        if (!c) return;
        state.pending = Object.assign({ op: op }, opts || {});
        $('bk-modal-title').textContent = c.title;
        const said = c.text();
        $('bk-modal-text').replaceChildren(...(Array.isArray(said) ? said : [said]));
        const extra = $('bk-modal-extra');
        extra.textContent = '';
        if (state.pending.id) extra.appendChild(el('div', { className: 'wl-small text-muted mb-2' }, [
            el('span', { text: t.key('js.backups.archive_label') }), el('code', { text: state.pending.id })]));
        if (state.pending.items) extra.appendChild(el('div', { className: 'wl-small text-muted mb-2' }, [
            el('span', { text: t.key('js.backups.items_label') }), el('code', { text: state.pending.items })]));
        const profRow = $('bk-confirm-profile-row');
        const profSel = $('bk-confirm-profile');
        profRow.classList.toggle('d-hidden', op !== 'run');
        if (op === 'prune') showWhatGoes(extra);
        if (op === 'verify') howDeep(extra, state.pending.archive);
        if (op === 'run') {
            const cfgNow = Object.assign({}, (state.status && state.status.configured) || {});
            const alone = !(state.status && state.status.check && state.status.check.mode === 'script');
            const list = ((state.status && state.status.profiles) || []).filter(x => !alone || /^tracker-db(-lekka)?$/.test(x.hint));
            if (alone && !list.some(x => x.id === cfgNow.profile)) {
                const same = list.find(x => x.hint === (includesFullDb(cfgNow) ? 'tracker-db' : 'tracker-db-lekka'));
                if (same) cfgNow.profile = same.id;
            }
            profSel.textContent = '';
            list.forEach(pr => profSel.appendChild(el('option', {
                value: pr.id, text: pr.id === cfgNow.profile ? t.key('js.backups.profile_configured', { label: t.find(pr.label, 'api.backup.profile_') })
                                                             : t.find(pr.label, 'api.backup.profile_') })));
            profSel.value = cfgNow.profile || (list[0] && list[0].id) || '';
            const hint = $('bk-confirm-profile-hint');
            const describe = () => {
                const chosen = list.find(x => x.id === profSel.value);
                hint.textContent = (chosen && chosen.hint) || '';
            };
            profSel.onchange = describe;
            describe();
        }
        $('bk-confirm-name-row').classList.toggle('d-hidden', !c.needsName);
        $('bk-confirm-name').value = '';
        if (c.needsName) $('bk-confirm-name').placeholder = state.dbName;
        const okBtn = $('bk-confirm-ok');
        okBtn.className = 'btn btn-sm ' + c.cls;
        okBtn.textContent = '';
        okBtn.appendChild(Dom.glyph('bi-check-lg'));
        okBtn.appendChild(document.createTextNode(' ' + c.ok));
        $('bk-confirm-alert').textContent = '';
        $('bk-confirm-password').value = '';
        bootstrap.Modal.getOrCreateInstance($('bkConfirmModal')).show();
    }

    function howDeep(box, a) {
        const ways = [['quick', true], ['deep', !a.encrypted && a.mode !== 'builtin' && !databaseOf(a)], ['trial', !a.encrypted && !databaseOf(a)]];
        ways.forEach(([way, can], i) => box.appendChild(el('div', { className: 'form-check mb-1' }, [
            el('input', { className: 'form-check-input', type: 'radio', name: 'bk-how', id: 'bk-how-' + way, value: way, checked: i === 0, disabled: !can }),
            el('label', { className: 'form-check-label', for: 'bk-how-' + way }, [t.key('js.backups.how_' + way), el('div', { className: 'wl-small text-muted', text: t.key('js.backups.how_' + way + '_hint') })]),
        ])));
        if (includesFullDb(a)) $('bk-how-trial').parentNode.lastChild.lastChild.replaceChildren(t.key('js.backups.how_trial_big'));
    }

    async function showWhatGoes(box) {
        const line = box.appendChild(el('div', { className: 'wl-small mb-2' }));
        const r = await apiCall('admin/backup_action', 'POST', { op: 'prune', dry_run: true });
        if (!line.isConnected) return;
        if (!r.success) { line.textContent = r.error || ''; return; }
        line.replaceChildren(...(r.removed.length ? [t.key('js.backups.prune_will_go'), el('code', { text: r.removed.join(', ') })] : [t.key('js.backups.nothing_to_prune')]));
    }

    async function runPending(e) {
        e.preventDefault();
        const p = state.pending;
        if (!p) return;
        const alert = $('bk-confirm-alert');
        alert.textContent = '';

        const body = { op: p.op, password: $('bk-confirm-password').value };
        if (p.id) body.id = p.id;
        if (p.items) body.items = p.items;
        if (p.op === 'run') {
            const chosen = $('bk-confirm-profile').value;
            if (chosen) body.profile = chosen;
        }
        if (p.dry_run) body.dry_run = true;
        const how = p.op === 'verify' ? document.querySelector('input[name="bk-how"]:checked').value : '';
        if (how === 'deep') body.deep = true;
        if (how === 'trial') body.op = 'trial';
        if (p.op === 'restore-db') { body.db = state.dbName; body.confirm = $('bk-confirm-name').value.trim(); }

        const r = await busyWith($('bk-confirm-ok'), t.key('js.common.working'), () => apiCall('admin/backup_action', 'POST', body));
        if (r.success) {
            bootstrap.Modal.getOrCreateInstance($('bkConfirmModal')).hide();
            if (p.op === 'token' && r.url) {
                showToast(t.key('js.backups.download_starting'), 'success');
                window.location.href = r.url;
                if (r.sha256) {
                    window.AdminCommon.confirmAction(t.key('js.backups.sum_title'), t.key('js.backups.sum_body', { file: r.file }),
                        { code: r.sha256, after: t.key('js.backups.sum_after', { file: r.file }), okLabel: t.key('js.common.close'), danger: false });
                }
            } else if (p.op === 'verify') {
                showToast(r.message || t.key('js.backups.checked'), 'success');
            } else {
                showToast(r.message || t.key('js.backups.done'), 'success');
            }
            if (p.op === 'restore') {
                const outEl = $('bk-restore-output');
                outEl.textContent = (r.message || '') + (r.output ? NL2 + r.output : '');
                outEl.classList.remove('d-hidden');
            }
            if (p.op === 'run' || p.op === 'restore-db' || how === 'trial') poll(true);
            if (p.op === 'restore-db') bootstrap.Modal.getOrCreateInstance($('bkRestoreModal')).hide();
            state.pending = null;
            load();
        } else {
            alert.appendChild(el('div', { className: 'alert alert-danger py-2 wl-small', text: r.error || t.key('js.common.failed') }));
            if (r.output) alert.appendChild(el('pre', { className: 'bk-log', text: r.output }));
        }
        if (p.op === 'restore' && !r.success) {
            const outEl = $('bk-restore-output');
            outEl.textContent = (r.error || '') + (r.output ? NL2 + r.output : '');
            outEl.classList.remove('d-hidden');
        }
    }

    function openRestore(a) {
        state.restoreId = a.id;
        $('bk-restore-id').textContent = a.id;
        $('bk-restore-alert').textContent = '';
        $('bk-restore-output').textContent = '';
        $('bk-restore-output').classList.add('d-hidden');

        const box = $('bk-restore-items');
        box.textContent = '';
        const items = databaseOf(a) ? ['tracker-db'] : itemsOf(a);
        state.restoreLight = items.includes('tracker-db-lekka');
        state.dbName = databaseOf(a) || document.body.dataset.backupDb || 'tracker';
        const fileItems = items.filter(i => !/-db(-lekka)?$/.test(i));
        const dbItems = items.filter(i => /-db(-lekka)?$/.test(i));
        if (!fileItems.length) {
            box.appendChild(el('div', { className: 'wl-small text-muted', text:
                a.mode === 'builtin' || databaseOf(a) ? t.key('js.backups.builtin_no_files')
                                     : t.key('js.backups.no_file_items') }));
        } else {
            fileItems.forEach(i => {
                const id = 'bk-it-' + i;
                box.appendChild(el('div', { className: 'form-check' }, [
                    el('input', { className: 'form-check-input', type: 'checkbox', id: id, value: i }),
                    el('label', { className: 'form-check-label', for: id, text: i }),
                ]));
            });
        }
        $('bk-db-restore-box').classList.toggle('d-hidden', !dbItems.length);
        bootstrap.Modal.getOrCreateInstance($('bkRestoreModal')).show();
    }

    function selectedItems() {
        return [...document.querySelectorAll('#bk-restore-items input:checked')].map(c => c.value).join(',');
    }

    async function restoreDry() {
        const items = selectedItems();
        const alert = $('bk-restore-alert');
        alert.textContent = '';
        if (!items) { alert.appendChild(el('div', { className: 'alert alert-warning py-2 wl-small', text: t.key('js.backups.tick_one') })); return; }
        ask('restore', { id: state.restoreId, items: items, dry_run: true });
    }

    function init() {
        bkSort = makeSortStack({
            table: $('bk-table'),
            defaultSort: [{ col: 'when', dir: 'desc' }],
            onChange: window.AdminCommon.debounce(() => renderRows({ archives: lastList, server_time: lastServerTime, check: lastCheck }), window.AdminCommon.DEBOUNCE.sort),
        });
        bkSort.bindHeaders();
        $('btn-bk-run').addEventListener('click', () => ask('run', {}));
        $('btn-bk-cancel').addEventListener('click', () => ask('cancel', {}));
        $('btn-bk-prune').addEventListener('click', () => ask('prune', {}));
        $('bk-confirm-form').addEventListener('submit', runPending);
        // Bootstrap takes body.modal-open away with the window on top, and the one under it loses its scrolling.
        $('bkConfirmModal').addEventListener('hidden.bs.modal', () => {
            if (document.querySelector('.modal.show')) document.body.classList.add('modal-open');
        });
        $('btn-bk-restore-dry').addEventListener('click', restoreDry);
        $('btn-bk-restore-go').addEventListener('click', () => {
            const items = selectedItems();
            const alert = $('bk-restore-alert');
            alert.textContent = '';
            if (!items) { alert.appendChild(el('div', { className: 'alert alert-warning py-2 wl-small', text: t.key('js.backups.tick_one') })); return; }
            ask('restore', { id: state.restoreId, items: items });
        });
        $('btn-bk-restore-db').addEventListener('click', () => ask('restore-db', { id: state.restoreId }));
        load();
        pollAgain = window.AdminCommon.poll(load, () => (state.busy ? POLL_BUSY : POLL_IDLE));
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
