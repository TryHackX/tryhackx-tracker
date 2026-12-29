(function () {
    'use strict';
    const card = document.getElementById('net-card');
    if (!card) return;
    const { apiCall, el, badge, kv, showToast, fmtAgo, fmtBytes, settle, busyWith } = window.AdminCommon;
    const { statusCard, passwordWindow, note } = window.AdminCards;
    const { ceiling, isBlacklist, egress, saidPart, num } = window.NetLimits;
    const $ = (id) => document.getElementById(id);
    const STORE_COLLAPSE = 'tracker_net_collapsed';
    const state = { burst: parseInt(card.dataset.burst, 10), port: parseInt(card.dataset.port, 10) || 6969, status: null, collapsed: false };
    try { state.collapsed = localStorage.getItem(STORE_COLLAPSE) === '1'; } catch (e) { }

    const live = statusCard({
        body: $('net-grid'), every: 5000, ask: () => apiCall('admin/net_status'), folded: () => state.collapsed,
        fault: (j) => (j.error && !j.configured ? j.error : null),
        take(j) { state.status = j; },
        draw() { window.NetLimits.show(state.status); renderStatus(); },
    });

    function persistNote(fw, j) {
        if (fw.dir_writable === false || j.persist_deferred) {
            return el('div', { className: 'wl-small text-muted' }, [
                Dom.glyph('bi-clock-history'),
                ' ', t.key('js.net.persist_deferred', {path: (fw.file_path || '/etc/nftables.d')})]);
        }
        if (fw.include_ok === false) {
            return el('div', { className: 'wl-small text-warning', text: t.key('js.net.persist_no_include') });
        }
        if (fw.file_matches === false && fw.file_present) {
            return el('div', { className: 'wl-small text-warning', text:
                t.key('js.net.persist_differs', {what: (fw.file_mode === 'count' ? t.key('js.net.counting_only') : t.key('js.net.pps_value', {n: num(fw.file_pps)}))}) });
        }
        return el('div', { className: 'wl-small text-warning', text: t.key('js.net.persist_not_saved') });
    }

    function renderStatus() {
        const grid = el('div');
        const j = state.status, fw = j.firewall || {};
        const live = j.live || {};
        const pps = live.pps || {};
        const epps = live.epps || {};
        const cfg = j.configured || {};

        if (j.error) {
            grid.appendChild(kv(t.key('js.net.firewall'), [badge(t.key('js.net.unavailable'), 'wl-b-bad'), ' ',
                el('span', { className: 'wl-small text-muted', text: t.find(j.error, 'api.') })]));
        } else if (!fw.nft) {
            grid.appendChild(kv(t.key('js.net.firewall'), [badge(t.key('js.net.no_nftables'), 'wl-b-bad'), ' ',
                el('span', { className: 'wl-small text-muted', text: t.key('js.net.nft_missing') })]));
        } else if (fw.table && fw.mode === 'count') {
            const parts = [badge(t.key('js.net.counting_only'), 'wl-b-pending'), ' ',
                el('span', { className: 'text-muted', text: t.key('js.net.port_nothing_dropped', {port: fw.port}) }),
                el('div', { className: 'wl-small text-muted', text: t.key('js.net.counting_rules_note') })];
            if (!fw.persistent) parts.push(persistNote(fw, j));
            grid.appendChild(kv(t.key('js.net.inbound_limit'), parts));
        } else if (fw.table) {
            const parts = [badge(t.key('js.net.pps_value', {n: num(fw.pps)}), 'wl-b-ok'), ' ',
                el('span', { className: 'text-muted', text: t.key('js.net.burst_port', {burst: num(fw.burst), port: fw.port}) })];
            if (!fw.persistent) parts.push(persistNote(fw, j));
            if (ceiling() && fw.pps > ceiling()) parts.push(el('div', { className: 'wl-small text-warning', text: t.key('js.net.above_ceiling', {n: num(ceiling())}) }));
            const la = j.last_apply || null;
            const src = la && (la.words || la.source);
            if (src) {
                const line = la.at ? t.key('js.net.set_by', {src: src, ago: t.key('js.net.ago', {t: fmtAgo(Math.floor(j.server_time - la.at))})})
                                   : t.key('js.net.set_by_noago', {src: src});
                parts.push(el('div', { className: 'wl-small text-muted nl-set-by', text: line }));
            }
            grid.appendChild(kv(t.key('js.net.inbound_limit'), parts));
        } else {
            grid.appendChild(kv(t.key('js.net.inbound_limit'), [badge(t.key('js.net.not_loaded'), 'wl-b-muted'), ' ',
                el('span', { className: 'wl-small text-muted', text: cfg.limit ? t.key('js.net.settings_say_on') : t.key('js.net.panel_drops_nothing') })]));
        }

        const hasLive = Object.keys(pps).length > 0;
        grid.appendChild(kv(live.stale ? [t.key('js.net.arriving'), ' ', t.key('js.net.last_known')] : t.key('js.net.arriving'), hasLive
            ? [el('strong', { text: num(pps.in_total) }), el('span', { className: 'nl-unit', text: ' pps' }),
               el('div', { className: 'wl-small text-muted', text: t.key('js.net.measured_over', {s: (live.span || 0)}) })]
            : [el('span', { className: 'text-muted', text: t.key('js.net.measuring') })]));
        const foreign = (fw.manual_rules || []).length > 0;
        const passedParts = hasLive
            ? [el('strong', { text: num(pps.in_passed) }), el('span', { className: 'nl-unit', text: ' pps' })]
            : [el('span', { className: 'text-muted', text: '—' })];
        if (hasLive && foreign) passedParts.push(el('div', { className: 'wl-small text-warning', text: t.key('js.net.foreign_rule_less') }));
        grid.appendChild(kv(foreign ? t.key('js.net.past_our_rules') : t.key('js.net.served_to_tracker'), passedParts));
        const dropped = hasLive ? (pps.in_capped || 0) : null;
        const listed = hasLive ? (pps.in_blocked || 0) + (pps.in_softcap || 0) : 0;
        const lost = (dropped || 0) + listed;
        grid.appendChild(kv(t.key('js.net.dropped_by_limit'), hasLive
            ? [el('strong', { className: dropped > 0 ? 'text-warning' : '', text: num(dropped) }), el('span', { className: 'nl-unit', text: ' pps' }),
               el('div', { className: 'wl-small text-muted', text: lost > 0
                   ? t.key('js.net.pct_never_reaches', {pct: Math.round((lost / Math.max(1, pps.in_total)) * 100)})
                   : t.key('js.net.nothing_dropped_now') })]
            : [el('span', { className: 'text-muted', text: '—' })]));
        if (listed > 0) {
            grid.appendChild(kv(t.key('js.net.series_listed'), [
                el('strong', { text: num(listed) }), el('span', { className: 'nl-unit', text: ' pps' }),
                el('div', { className: 'wl-small text-muted', text: t.key('js.net.listed_split', {blocked: num(pps.in_blocked || 0), soft: num(pps.in_softcap || 0)}) }),
            ]));
        }

        grid.appendChild(outsideTile(j));

        const hs = j.handshakes;
        if (hs && (hs.hour || hs.day)) {
            const vals = [];
            if (hs.hour) vals.push(t.key('js.net.handshakes_hour', {v: t.dec(hs.hour.ratio, 2)}));
            if (hs.day) vals.push(t.key('js.net.handshakes_day', {v: t.dec(hs.day.ratio, 2)}));
            const w = hs.hour || hs.day;
            const tileHs = kv(t.key('js.net.handshakes'), [
                el('span', { className: w.ratio >= 2 ? 'text-warning' : '', text: vals.join(' · '),
                             title: t.key('js.net.handshakes_title', {c: num(w.connects), a: num(w.announces)}) }),
                el('div', { className: 'wl-small text-muted', text: t.key('js.net.handshakes_note') }),
            ]);
            tileHs.dataset.tile = 'handshakes';
            grid.appendChild(tileHs);
        }

        const eg = fw.egress || {};
        if (eg.table) {
            const hasE = Object.keys(epps).length > 0;
            grid.appendChild(kv(t.key('js.net.outbound_budget'), [
                badge(t.key('js.net.pps_value', {n: num(eg.pps)}), 'wl-b-ok'), ' ',
                el('span', { className: 'wl-small text-muted', text: hasE ? t.key('js.net.out_capped', {out: num((epps.announce_ok || 0) + (epps.passed_good || 0)), capped: num(epps.capped)}) : t.key('js.net.measuring') }),
                el('div', { className: 'wl-small text-muted', text: isBlacklist() ? t.key('js.net.egress_note_blacklist') : t.key('js.net.egress_note') }),
            ]));
        }

        if (cfg.auto) {
            const a = j.auto_state || {};
            const parts = [badge(t.key('js.net.on'), 'wl-b-ok'), ' ',
                el('span', { className: 'text-muted', text: t.key('js.net.auto_target', {target: num(cfg.auto_target), min: num(cfg.auto_min), max: num(cfg.auto_max)}) })];
            if (a.over || a.under) parts.push(el('div', { className: 'wl-small text-muted', text: t.key('js.net.for_samples', {dir: (a.over ? t.key('js.net.above_target') : t.key('js.net.below_target')), n: Math.max(a.over, a.under), h: a.hysteresis}) }));
            if (a.last_move_at) {
                const why = saidPart(a.note_part) || a.note;
                parts.push(el('div', { className: 'wl-small text-muted', text: t.key('js.net.last_move', {
                    move: t.key(a.last_move === 'up' ? 'js.net.move_up' : 'js.net.move_down'), ago: t.key('js.net.ago', {t: fmtAgo(Math.floor(j.server_time - a.last_move_at))}) }) }));
                if (why) parts.push(el('div', { className: 'wl-small text-muted' }, [why]));
            }
            grid.appendChild(kv(t.key('js.net.automatic_mode'), parts));
        }

        if (j.panic) {
            grid.appendChild(kv(t.key('js.net.emergency_throttle'), [
                badge(t.key('js.net.min_left', {n: Math.ceil(j.panic.seconds_left / 60)}), 'wl-b-warn'), ' ',
                el('span', { className: 'wl-small text-muted', text: j.panic.restore_enabled ? t.key('js.net.then_back_to', {n: num(j.panic.restore_pps)})
                    : (j.panic.restore_mode === 'count' ? t.key('js.net.then_counting') : t.key('js.net.then_removed')) }),
                el('button', { needs: 'owner', className: 'btn btn-sm btn-outline-secondary ms-2', type: 'button', onclick: () => ask('restore') }, [Dom.glyph('bi-arrow-counterclockwise'), ' ', t.key('js.net.undo_now')]),
            ]));
        }

        if (typeof j.load_per_core === 'number') {
            grid.appendChild(kv(t.key('js.net.machine_load'), [
                el('span', { text: t.key('js.net.per_core', {n: t.dec(j.load_per_core, 2)}) }), ' ',
                el('span', { className: 'wl-small text-muted', text: j.cpus ? t.key('js.net.cores', {n: j.cpus}) : '' }),
            ]));
            if (j.procs && Object.keys(j.procs).length) {
                const wrap = el('div', { className: 'nl-procs' });
                Object.keys(j.procs).forEach(k => {
                    const p = j.procs[k];
                    if (!p.procs || k === 'worker') return;
                    wrap.appendChild(el('span', { className: 'nl-proc', title: t.key('js.net.proc_title', { n: p.procs }) }, [
                        el('span', { className: 'nl-proc-name', text: p.label }),
                        el('span', { className: 'nl-proc-cpu', text: p.cpu_pct === null || p.cpu_pct === undefined ? '—' : t.dec(p.cpu_pct, p.cpu_pct < 10 ? 1 : 0) + ' %' }),
                        el('span', { className: 'nl-proc-rss', text: fmtBytes(p.rss_bytes || 0) }),
                    ]));
                });
                grid.appendChild(kv(t.key('js.net.procs'), [wrap]));
            }
        }

        const worker = (j.procs || {}).worker;
        if (worker) {
            const share = worker.cpu_pct;
            const quiet = (text) => el('span', { className: 'wl-small text-muted', text: text });
            grid.appendChild(kv(t.key('js.net.metadata_worker'), !worker.procs ? [quiet(t.key('js.net.worker_not_here'))]
                : share === null ? [quiet(t.key('js.net.worker_first_reading'))]
                : [el('span', { className: share > 90 ? 'text-warning' : '', text: t.key('js.net.pct_of_core', {n: share.toFixed(0)}) }), ' ',
                   quiet(t.key('js.net.pct_of_box', {box: t.dec(share / (j.cpus || 1), 1), s: worker.secs}))]));
        }

        settle($('net-grid'), grid);
        renderNotes(j);
        $('net-updated').textContent = t.key('js.net.port_updated', {port: (fw.port || cfg.port), time: new Date().toLocaleTimeString()});
    }

    const LOSS_TEXT = { ok: '', warn: 'text-warning', bad: 'text-danger' };
    const LOSS_BADGE = { ok: 'wl-b-ok', warn: 'wl-b-warn', bad: 'wl-b-bad' };
    const LOSS_LEVEL = { ok: () => t.key('js.net.outside_lvl_ok'), warn: () => t.key('js.net.outside_lvl_warn'), bad: () => t.key('js.net.outside_lvl_bad') };
    const LOSS_SAYS = { ok: () => t.key('js.net.outside_ok'), warn: () => t.key('js.net.outside_warn'), bad: () => t.key('js.net.outside_bad') };

    function outsideTile(j) {
        const ol = j.outside_loss || null;
        const parts = [];
        if (ol && typeof ol.pct === 'number') {
            const lvl = LOSS_SAYS[ol.level] ? ol.level : 'ok';
            parts.push(el('strong', { className: LOSS_TEXT[lvl], text: t.dec(ol.pct, 1) + ' %' }),
                       el('span', { className: 'nl-unit' }, [' ', t.key('js.net.outside_unit')]), ' ',
                       badge(LOSS_LEVEL[lvl](), LOSS_BADGE[lvl]),
                       el('div', { className: 'wl-small ' + (LOSS_TEXT[lvl] || 'text-muted'), text: LOSS_SAYS[lvl]() }));
        } else {
            const why = ol ? ol.why : '';
            parts.push(el('span', { className: 'text-muted', text: '—' }),
                       el('div', { className: 'wl-small text-muted', text: why === 'few' ? t.key('js.net.outside_few')
                           : why === 'unreadable' ? t.key('js.net.outside_unreadable')
                           : why === 'stale' ? t.key('js.net.outside_stale', {t: fmtAgo(Math.max(0, Math.floor(j.server_time - ol.at)))})
                           : t.key('js.net.outside_none') }));
        }
        if (ol && typeof ol.hour_pct === 'number') {
            parts.push(el('div', { className: 'wl-small ' + (LOSS_TEXT[ol.hour_level] || 'text-muted'),
                                   text: t.key('js.net.outside_hour', {n: t.dec(ol.hour_pct, 1)}) }));
        }
        const tile = kv(t.key('js.net.outside_title'), parts);
        tile.id = 'net-tile-outside';
        tile.dataset.tile = 'outside';
        tile.dataset.level = (ol && ol.level) || 'none';
        tile.setAttribute('title', t.key('js.net.outside_tile_title'));
        return tile;
    }

    function renderNotes(j) {
        const box = el('div');
        const fw = j.firewall || {};
        const rules = fw.manual_rules || [];
        if (rules.length) {
            const list = el('ul', { className: 'nl-note-list' });
            rules.forEach(r => {
                list.appendChild(el('li', {}, [
                    el('code', { text: r.family + ' ' + r.table + ' / ' + r.chain }), ' ',
                    el('span', { className: 'text-muted', text: r.rule }),
                    el('div', { className: 'wl-small' }, [
                        el('span', { className: 'text-muted', text: t.key('js.net.remove_yourself') }), ' ',
                        el('code', { text: r.undo }),
                    ]),
                ]));
            });
            box.appendChild(el('div', { className: 'nl-note nl-note-info' }, [
                el('div', {}, [Dom.glyph('bi-info-circle'), ' ', el('strong', { text: t.key('js.net.foreign_rule_title') }),
                    ' ', el('span', { text: t.key('js.net.foreign_rule_body') })]),
                list,
            ]));
        }
        const say = (kind, icon, words) => box.appendChild(note(kind, [Dom.glyph(icon), ' ', el('span', {}, words)]));
        const ago = (at) => t.key('js.net.ago_paren', {t: fmtAgo(Math.max(0, Math.floor(j.server_time - at)))});
        if (j.apply_error) {
            say('bad', 'bi-exclamation-triangle', [t.key('js.net.apply_failed', {src: j.apply_error.words || j.apply_error.source, err: j.apply_error.text, ago: ago(j.apply_error.at)})]);
        }
        if (j.probe) say('info', 'bi-info-circle', [t.key('js.net.probe_running')]);
        if (j.boxes_state === 'waiting') say('warn', 'bi-clock-history', [t.key('js.net.boxes_waiting')]);
        if (j.unpersist_deferred) say('info', 'bi-clock-history', [t.key('js.net.unpersist_deferred')]);
        if ((fw.egress || {}).rules > 1) {
            say('warn', 'bi-exclamation-triangle', [t.key('js.net.egress_twice'), ' ', el('code', { text: 'sudo nft delete table inet ottrack && sudo nft -f /etc/nftables.d/ottrack.nft' })]);
        }
        if (j.last_error) {
            box.appendChild(el('div', { className: 'nl-note nl-note-bad' }, [
                Dom.glyph('bi-exclamation-triangle'),
                el('span', {}, [' ', t.key('js.net.last_failure', {err: j.last_error, ago: (j.last_error_at ? t.key('js.net.ago_paren', {t: fmtAgo(Math.floor(j.server_time - j.last_error_at))}) : '')})]),
            ]));
        }
        if (j.configured && j.configured.monitor && fw.nft && !fw.table && !j.error) {
            box.appendChild(el('div', { className: 'nl-note nl-note-warn' }, [
                el('div', {}, [Dom.glyph('bi-exclamation-triangle'),
                    ' ', el('strong', { text: t.key('js.net.monitor_not_counting_title') }),
                    ' ', el('span', { text: t.key('js.net.monitor_not_counting_body') })]),
                el('button', { needs: 'owner', className: 'btn btn-sm btn-outline-info mt-2', type: 'button',
                               onclick: () => ask('monitor') }, [Dom.glyph('bi-activity'), ' ', t.key('js.net.start_counting')]),
            ]));
        }
        if (j.configured && j.configured.monitor && j.last_tick_at && (j.server_time - j.last_tick_at) > 300) {
            box.appendChild(el('div', { className: 'nl-note nl-note-warn' }, [
                Dom.glyph('bi-clock-history'),
                ' ', el('span', { text: t.key('js.net.janitor_stale', {t: fmtAgo(Math.floor(j.server_time - j.last_tick_at))}) }),
            ]));
        }
        settle($('net-notes'), box);
    }

    const LOOK = { apply: 'btn-outline-success', off: 'btn-outline-warning', panic: 'btn-outline-danger', egress: 'btn-outline-success', monitor: 'btn-outline-info', restore: 'btn-outline-success' };
    const UNDO = { apply: 'js.net.modal_apply_undo', monitor: 'js.net.modal_apply_undo', off: 'js.net.modal_off_undo', panic: 'js.net.modal_panic_undo', egress: 'js.net.modal_egress_undo' };
    const ask = passwordWindow('net', {
        endpoint: 'admin/net_apply',
        copy(op) {
            const says = { apply: { pps: num(window.NetLimits.inbound()), port: state.port, burst: num(state.burst) }, egress: { n: num(window.NetLimits.outbound()) } }[op] || { port: state.port };
            const undo = UNDO[op] ? [el('span', { text: t.key(UNDO[op], { n: num(egress().pps) }) })] : null;
            if (op === 'apply' || op === 'monitor') undo.push(el('code', { text: 'sudo nft delete table inet ottrack_in && sudo rm /etc/nftables.d/ottrack-in.nft' }));
            return { look: LOOK[op], title: t.key('js.net.modal_' + op + '_title'), ok: t.key('js.net.modal_' + op + '_ok'), text: t.key('js.net.modal_' + op + '_text', says), undo: undo && el('div', { className: 'wl-small text-muted' }, undo) };
        },
        body: (op) => ({ apply: { pps: window.NetLimits.inbound(), burst: state.burst, port: state.port }, monitor: { port: state.port }, egress: { pps: window.NetLimits.outbound() } }[op] || {}),
        done(op, r) {
            const did = r.applied || {};
            if (did.persist_deferred) showToast(t.key('js.net.persist_deferred', { path: '/etc/nftables.d' }), 'info');
            else if (did.unpersist_deferred) showToast(t.key('js.net.unpersist_deferred'), 'info');
            else if ((op === 'apply' || op === 'monitor') && r.persistent === false) showToast(t.key('js.net.not_persistent'), 'warning');
            live.again();
        },
    });

    async function preview() {
        const r = await busyWith($('btn-net-preview'), t.key('js.net.rendering'), () => apiCall('admin/net_apply', 'POST', { op: 'preview', pps: window.NetLimits.inbound(), burst: state.burst, port: state.port }));
        if (!r.success) { showToast(r.error || t.key('js.net.preview_failed'), 'danger'); return; }
        $('net-preview-file').textContent = r.file || '/etc/nftables.d/ottrack-in.nft';
        $('net-preview-body').textContent = r.ruleset || '';
        bootstrap.Modal.getOrCreateInstance($('netPreviewModal')).show();
    }

    function setCollapsed(v) {
        state.collapsed = v;
        $('net-body').classList.toggle('d-hidden', v);
        const btn = $('btn-net-toggle');
        btn.setAttribute('aria-expanded', v ? 'false' : 'true');
        btn.querySelector('span').textContent = v ? t.key('js.net.expand') : t.key('js.net.collapse');
        btn.querySelector('i').className = v ? 'bi bi-chevron-down' : 'bi bi-chevron-up';
        try { localStorage.setItem(STORE_COLLAPSE, v ? '1' : '0'); } catch (e) {}
    }

    setCollapsed(state.collapsed);
    $('btn-net-toggle').addEventListener('click', () => {
        setCollapsed(!state.collapsed);
        if (!state.collapsed) { live.again(); window.NetChart.load(); }
    });
    $('btn-net-preview').addEventListener('click', preview);
    $('btn-net-apply').addEventListener('click', () => ask('apply'));
    $('btn-net-off').addEventListener('click', () => ask('off'));
    $('btn-net-panic').addEventListener('click', () => ask('panic'));
    $('btn-net-eapply').addEventListener('click', () => ask('egress'));
    live.start();
    window.NetChart.start();
})();
