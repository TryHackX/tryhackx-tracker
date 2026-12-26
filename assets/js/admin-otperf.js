(function () {
    'use strict';

    const card = document.getElementById('ot-card');
    if (!card) return;
    const { apiCall, el, badge, kv } = window.AdminCommon;
    const { statusCard, passwordWindow, previewWindow, note } = window.AdminCards;

    const $ = (id) => document.getElementById(id);
    const num = (v) => (v == null || isNaN(v)) ? '—' : t.num(v);
    const state = { said: null, status: null, cfg: null };

    let prev = null;
    let lastGood = null;

    function measure(s) {
        const clk = Number(s.clk_tck || 0);
        const up = Number(s.uptime_cs || 0);
        const now = up > 0 ? up * 10 : Date.now();
        const cur = {
            at: now, sampled: up > 0,
            busy: Number(s.cpu_busy_ticks || 0), idle: Number(s.cpu_idle_ticks || 0), wait: Number(s.cpu_iowait_ticks || 0),
            drops: Number(s.socket_drops || 0),
            threads: {},
        };
        (s.threads || []).forEach(t => { cur.threads[t.tid] = Number(t.ticks || 0); });

        if (prev && prev.sampled !== cur.sampled) prev = null;
        if (prev && cur.sampled && cur.at === prev.at) return lastGood;

        let out = null, matched = 0, restarted = false;
        // A shorter window would measure the kernel's 10 ms ticks and not the threads.
        const MIN_WINDOW = 3;
        const MAX_BASELINE = 600;
        const age = prev ? (now - prev.at) / 1000 : null;
        if (prev && clk > 0 && age !== null && age >= MIN_WINDOW && age <= MAX_BASELINE) {
            const secs = (now - prev.at) / 1000;
            const cpuTicks = (cur.busy + cur.idle) - (prev.busy + prev.idle);
            const busyTicks = cur.busy - prev.busy;
            const threads = [];
            let total = 0, hottest = 0, busiest = null;
            (s.threads || []).forEach(t => {
                const before = prev.threads[t.tid];
                if (before === undefined) return;
                matched++;
                const d = Number(t.ticks || 0) - before;
                if (d < 0) { restarted = true; return; }
                const pct = (d * 100) / (clk * secs);
                total += pct;
                const one = { tid: t.tid, name: t.name, role: t.role || '', pct: pct };
                if (pct > hottest || !busiest) { hottest = pct; busiest = one; }
                threads.push(one);
            });
            const dropDelta = cur.drops - prev.drops;
            if (hottest > 105) restarted = true;
            if (!restarted && threads.length) {
                threads.sort((a, b) => b.pct - a.pct);
                const udp = threads.filter(x => x.role === 'udp');
                out = {
                    secs: secs, threads: threads, total: total, busiest: busiest,
                    ceiling: udp.length ? udp[0].pct : (threads.some(x => x.role) ? 0 : hottest),
                    waiting: cpuTicks > 0 ? ((cur.wait - prev.wait) * 100) / cpuTicks : null,
                    machine: cpuTicks > 0 ? (busyTicks * 100) / cpuTicks : null,
                    dropsPerSec: dropDelta >= 0 ? dropDelta / secs : null,
                };
            }
        }
        if (out || !prev || age === null || age < 0 || age > MAX_BASELINE || restarted
            || (age >= MIN_WINDOW && matched === 0)) prev = cur;
        if (out) lastGood = out;
        return out;
    }

    function verdict(m, s) {
        const cpus = Math.max(1, Number(s.cpus || 1));
        const workers = Number(s.workers || 0);
        const share = (m.total / (cpus * 100)) * 100;
        const head = t.key('js.otperf.verdict_head', { total: m.total.toFixed(0), cap: cpus * 100, share: share.toFixed(0), hottest: m.busiest.pct.toFixed(0), role: roleWord(m.busiest) });

        if (m.ceiling >= 85 && workers > 0 && workers >= cpus) {
            return { level: 'warn', text: [head, ' ', t.key('js.otperf.verdict_ceiling_second')] };
        }
        if (m.ceiling >= 85) {
            return { level: 'warn', text: [head, ' ', t.key('js.otperf.verdict_ceiling_workers', { workers: workers, cpus: cpus })] };
        }
        const why = (m.dropsPerSec !== null && m.dropsPerSec > 1) ? t.key('js.otperf.verdict_drops') : t.key('js.otperf.verdict_no_drops');
        return { level: 'info', text: [head, ' ', t.key('js.otperf.verdict_far'), ' ', why, ' ', t.key('js.otperf.verdict_second_useless')] };
    }

    function roleWord(th, n) {
        return th.role === 'udp' ? (n ? t.key('js.otperf.role_udp', { n: n }) : t.key('js.otperf.role_udp_any'))
            : th.role === 'main' ? t.key('js.otperf.role_main')
            : th.role === 'other' ? t.key('js.otperf.role_other') : String(th.tid);
    }

    const live = statusCard({
        body: $('ot-grid'), notes: $('ot-notes'), every: 15000, second: 4000, ask: (fresh) => apiCall('admin/ot_status' + (fresh ? '&fresh=1' : '')),
        fault: (j) => (j.error && !j.status ? j.error : null),
        take(j) { Object.assign(state, { said: j, status: j.status, cfg: j.configured }); },
        draw: render,
    });

    function render() {
        const j = state.said, s = j.status || {};
        const c = j.configured || {};
        const g = $('ot-grid');
        g.textContent = '';
        $('ot-updated').textContent = s.unit ? t.key('js.otperf.updated_unit', { unit: s.unit, cpus: s.cpus }) : '';

        g.appendChild(kv(t.key('js.otperf.service'), [
            badge(s.active ? t.key('js.otperf.running') : t.key('js.otperf.stopped'), s.active ? 'wl-b-ok' : 'wl-b-bad'), ' ',
            el('span', { className: 'wl-small text-muted', text: s.unit || '' })]));

        const later = {};
        (j.after_restart || []).forEach(x => { later[x.key] = x; });
        const after = (key) => (later[key] ? el('div', { className: 'wl-small text-warning', text: t.key('js.otperf.after_restart', { v: later[key].next === '' ? t.key('js.otperf.every_core') : String(later[key].next) }) }) : null);
        const runs = (key, set) => (later[key] ? later[key].now : set);
        const wparts = [badge(t.key('js.otperf.threads_count', { n: num(runs('workers', s.workers)) }), s.workers > 0 ? 'wl-b-ok' : 'wl-b-muted')];
        if (typeof s.udp_sockets === 'number' && s.udp_sockets > 0) {
            wparts.push(' ', el('span', { className: 'wl-small text-muted', text: t.key('js.otperf.udp_sockets', { n: num(s.udp_sockets) }) }));
            if (s.udp_sockets === 1 && s.workers > 1) {
                wparts.push(el('div', { className: 'wl-small text-muted', text: t.key('js.otperf.udp_shared_socket') }));
            }
        }
        if (after('workers')) wparts.push(after('workers'));
        if (c.udp_workers && !j.workers_in_sync) {
            wparts.push(' ', el('span', { className: 'wl-small text-warning',
                text: t.key('js.otperf.settings_say', { n: num(c.udp_workers) }) }));
        }
        if (s.workers_consistent === false) {
            wparts.push(el('div', { className: 'wl-small text-warning',
                text: t.key('js.otperf.configs_disagree') }));
        }
        g.appendChild(kv(t.key('js.otperf.udp_workers'), wparts));

        g.appendChild(kv(t.key('js.otperf.scheduling'), [
            el('span', { text: 'nice ' + (s.nice === undefined ? '—' : runs('nice', s.nice)) }),
            el('span', { className: 'nl-unit', text: t.key('js.otperf.weight', { w: s.cpu_weight || t.key('js.otperf.default') }) }),
            after('nice'),
            el('div', { className: 'wl-small text-muted', text: (runs('cpu_affinity', s.cpu_affinity) ? t.key('js.otperf.pinned', { cores: runs('cpu_affinity', s.cpu_affinity) }) : t.key('js.otperf.every_core')) }),
            after('cpu_affinity')]));

        g.appendChild(kv(t.key('js.otperf.open_files'), [el('span', { text: num(runs('limit_nofile', s.limit_nofile)) }),
            el('div', { className: 'wl-small text-muted', text: 'LimitNOFILE' }), after('limit_nofile')]));

        const dparts = [badge(s.dropin_present ? t.key('js.otperf.written') : t.key('js.otperf.not_written'), s.dropin_present ? 'wl-b-ok' : 'wl-b-muted')];
        if (s.dropin_present && j.in_sync === false) {
            dparts.push(' ', el('span', { className: 'wl-small text-warning', text: t.key('js.otperf.out_of_sync') }));
        }
        dparts.push(el('div', { className: 'wl-small text-muted', text: s.dropin || '' }));
        if (s.dropin_writable === false) {
            dparts.push(el('div', { className: 'wl-small text-muted',
                text: t.key('js.otperf.dropin_readonly') }));
        }
        const dropTile = kv(t.key('js.otperf.panel_dropin'), dparts);
        dropTile.classList.add('ot-dropin-tile');
        g.appendChild(dropTile);

        const m = measure(s) || lastGood;
        if (m) {
            const tile = kv(t.key('js.otperf.load_per_thread'), []), box = tile.lastChild;
            tile.classList.add('ot-load-tile');
            box.appendChild(el('div', { className: 'wl-small text-muted' }, [
                t.key('js.otperf.over_last', { secs: Math.round(m.secs) }),
                m.machine !== null ? t.key('js.otperf.whole_machine', { pct: m.machine.toFixed(0) }) : '',
                m.waiting !== null && m.waiting >= 1 ? t.key('js.otperf.waiting_disk', { pct: m.waiting.toFixed(0) }) : '']));
            const udp = m.threads.filter(th => th.role === 'udp').sort((a, b) => a.tid - b.tid);
            if (udp.length) {
                const pcts = udp.map(th => th.pct);
                box.appendChild(el('div', { className: 'wl-small text-muted' }, t.key('js.otperf.udp_summary', {
                    n: udp.length, total: pcts.reduce((a, b) => a + b, 0).toFixed(0),
                    min: Math.min(...pcts).toFixed(0), max: Math.max(...pcts).toFixed(0) })));
            }
            const rank = { udp: 0, main: 1 };
            const rows = m.threads.slice().sort((a, b) => {
                const ra = rank[a.role] ?? 2, rb = rank[b.role] ?? 2;
                if (ra !== rb) return ra - rb;
                return ra === 0 ? a.tid - b.tid : b.pct - a.pct;
            });
            rows.slice(0, 16).forEach(th => {
                const label = roleWord(th, udp.indexOf(th) + 1);
                const row = el('div', { className: 'ot-thread' });
                row.appendChild(el('span', { className: 'ot-thread-tid', title: 'TID ' + th.tid }, label));
                const track = el('span', { className: 'ot-thread-track' });
                const fill = el('span', { className: 'ot-thread-fill' });
                fill.style.width = Math.min(100, th.pct).toFixed(1) + '%';
                if (th.pct >= 85) fill.classList.add('ot-thread-hot');
                track.appendChild(fill);
                row.appendChild(track);
                row.appendChild(el('span', { className: 'ot-thread-pct', text: th.pct.toFixed(0) + '%' }));
                box.appendChild(row);
            });
            g.appendChild(tile);
        } else if (s.threads) {
            g.appendChild(kv(t.key('js.otperf.load_per_thread'), el('span', { className: 'wl-small text-muted',
                text: t.key('js.otperf.measuring') })));
        }

        const notes = $('ot-notes');
        notes.textContent = '';
        if (j.pending) {
            notes.appendChild(note('info', [Dom.glyph('bi-clock-history'), ' ', t.key(j.pending === 'reset' ? 'js.otperf.waits_reset' : 'js.otperf.waits_apply')]));
        }
        if ((j.after_restart || []).length) {
            notes.appendChild(note('warn', [t.key('js.otperf.needs_restart'), el('div', { className: 'sy-verdict-acts' }, [
                el('button', { needs: 'owner', type: 'button', className: 'btn btn-sm btn-outline-warning', onclick: () => ask('restart') }, [Dom.glyph('bi-bootstrap-reboot'), ' ', t.key('js.otperf.restart_ok')])])]));
        }
        if (m) {
            const v = verdict(m, s);
            notes.appendChild(note(v.level, v.text));
        }
        (j.advice || []).forEach(a => {
            notes.appendChild(note(a.level, a.text));
        });
    }

    const LOOK = { apply: 'btn-outline-success', workers: 'btn-outline-warning', reset: 'btn-outline-secondary', restart: 'btn-outline-danger' };
    const askWindow = passwordWindow('ot', {
        endpoint: 'admin/ot_apply', done: live.again,
        copy: (op) => ({ look: LOOK[op], title: t.key('js.otperf.' + op + '_title'), ok: t.key('js.otperf.' + op + '_ok'), text: t.key('js.otperf.' + op + '_text'),
            undo: el('div', { className: 'wl-small text-muted', text: t.key('js.otperf.' + op + '_undo') }) }),
        body: (op) => (op === 'workers' ? { workers: parseInt($('ot-workers-input').value, 10) || 4 } : {}),
    });
    function ask(op) {
        const s = state.status || {}, field = $('ot-workers-input');
        $('ot-workers-row').classList.toggle('d-hidden', op !== 'workers');
        field.value = (state.cfg && state.cfg.udp_workers) || s.workers || 4;
        field.max = String(Math.max(8, (s.cpus || 4) * 4));
        askWindow(op);
    }

    async function preview() {
        const r = await apiCall('admin/ot_apply', 'POST', { op: 'preview' });
        previewWindow('ot', r.file || t.key('js.otperf.preview_title'), r.content || r.error || t.key('js.otperf.nothing'));
    }

    ['apply', 'workers', 'reset', 'restart'].forEach((op) => $('btn-ot-' + op).addEventListener('click', () => ask(op)));
    $('btn-ot-preview').addEventListener('click', preview);
    live.start();
})();
