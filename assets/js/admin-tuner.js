(function () {
    'use strict';
    const card = document.getElementById('tn-card');
    if (!card) return;
    const { apiCall, el, kv, fmtAgo } = window.AdminCommon;
    const { operation } = window.AdminCards;
    const $ = (id) => document.getElementById(id);

    const POLL_IDLE = 15000;
    const POLL_RUNNING = 5000;
    const POLL_SILENT = 10000;
    let state = {};
    let silent = false;

    const num = (v) => (v === null || v === undefined ? '—' : t.num(Number(v)));

    async function load() {
        const r = await apiCall('admin/tuner', 'POST', { op: 'status' });
        silent = !r || !r.success;
        if (!silent) state = r;
        if (state.success) render();
    }

    const pollAgain = window.AdminCommon.poll(load, () => (silent ? POLL_SILENT : (state.running || state.requested ? POLL_RUNNING : POLL_IDLE)));
    const reload = () => load().then(pollAgain);

    function said(part, text) {
        if (!part || !t.has('js.tuner.say_' + part.key)) return (part && part.text) || text || '';
        const vars = {};
        Object.entries(part.vars || {}).forEach(([k, v]) => { vars[k] = v && v.key ? said(v) : typeof v === 'number' ? t.dec(v, 2, true) : v; });
        return t.key('js.tuner.say_' + part.key, vars);
    }
    const phase = (name) => t.has('js.tuner.phase_' + name) ? t.key('js.tuner.phase_' + name) : name;

    function render() {
        card.classList.toggle('d-hidden', !state.enabled);
        if (!state.enabled) return;

        $('tn-updated').textContent = state.updated_at
            ? t.key('js.tuner.updated_ago', {ago: fmtAgo(Math.max(0, state.server_time - state.updated_at))}) : '';
        const busy = state.running || state.requested;
        $('tn-cancel').classList.toggle('d-hidden', !busy);
        const canStart = state.available && state.helper !== false;
        $('tn-start').disabled = busy || !canStart;
        $('tn-dry').disabled = busy || !canStart;

        const g = $('tn-grid');
        g.textContent = '';
        g.appendChild(kv(t.key('js.tuner.moving'), [el('span', { text: {
            inbound: t.key('js.tuner.what_inbound'), outbound: t.key('js.tuner.what_outbound'), both: t.key('js.tuner.what_both'),
        }[state.what] || t.key('js.tuner.what_inbound') })]));
        g.appendChild(kv(t.key('js.tuner.state'), [
            el('span', { className: 'wl-badge ' + (state.running ? 'wl-b-warn' : 'wl-b-muted'),
                         text: phase(state.phase || (state.running ? 'running' : 'idle')) }),
            state.dry_run ? el('span', { className: 'wl-badge wl-b-muted', text: t.key('js.tuner.test_run') }) : '',
        ]));
        if (state.baseline && state.baseline.arriving_pps) {
            g.appendChild(kv(t.key('js.tuner.arriving_at_start'), t.key('js.tuner.pps', {n: num(Math.round(state.baseline.arriving_pps))})));
        }
        const bo = state.baseline && state.baseline.outside;
        if (bo && (typeof bo.retrans_pct === 'number' || typeof bo.ping_loss_pct === 'number')) {
            g.appendChild(kv(t.key('js.tuner.outside_at_start'), [retransWord(bo.retrans_pct), ' · ', pingWord(bo.ping_loss_pct)]));
        }
        if (state.plan && state.plan.length) {
            g.appendChild(kv(t.key('js.tuner.plan'), t.key('js.tuner.pps', {n: state.plan.map(p => num(p)).join(' → ')})));
        }
        if (state.running && state.eta_s) {
            const left = Math.max(0, state.started_at + state.eta_s - state.server_time);
            g.appendChild(kv(t.key('js.tuner.about'), t.key('js.tuner.time_left', {t: fmtAgo(left)})));
        }
        if (state.launch && state.launch.via) {
            g.appendChild(kv(t.key('js.tuner.runs_as'), state.launch.via === 'unit'
                ? t.key('js.tuner.via_unit', {unit: state.unit || 'tracker-probe'})
                : t.key('js.tuner.via_background')));
        }
        g.appendChild(kv(t.key('js.tuner.way_back'), state.has_restore
            ? [el('span', { className: 'wl-badge wl-b-ok', text: t.key('js.tuner.restore_recorded') }),
               el('div', { className: 'wl-small text-muted', text: t.key('js.tuner.restore_note') })]
            : [el('span', { className: 'wl-badge wl-b-muted', text: t.key('js.tuner.nothing_to_restore') })]));

        renderProgress();
        renderReport();

        const note = $('tn-note');
        if (silent) {
            note.className = 'nl-note nl-note-warn';
            note.textContent = t.key('js.tuner.note_silent');
        } else if (state.restore_failed) {
            note.className = 'nl-note nl-note-bad';
            note.textContent = t.key('js.tuner.note_restore_failed', {error: state.restore_result.out || '—'});
        } else if (state.stale) {
            note.className = 'nl-note nl-note-warn';
            note.textContent = t.key('js.tuner.note_stale');
        } else if (state.requested) {
            note.className = 'nl-note nl-note-info';
            note.textContent = t.key('js.tuner.note_requested');
        } else if (state.error) {
            note.className = 'nl-note nl-note-bad';
            note.textContent = t.key('js.tuner.note_failed', {error: said(state.error_part, state.error)});
        } else if (!state.available) {
            note.className = 'nl-note nl-note-warn';
            note.textContent = t.key('js.tuner.note_unavailable');
        } else if (state.helper === false) {
            note.className = 'nl-note nl-note-warn';
            note.textContent = t.key('js.tuner.note_no_helper');
        } else {
            note.className = 'nl-note nl-note-info';
            note.textContent = t.key('js.tuner.note_idle');
        }
    }

    function renderProgress() {
        const box = $('tn-progress');
        const steps = state.steps || [];
        box.classList.toggle('d-hidden', !steps.length);
        box.textContent = '';
        steps.forEach(s => {
            const row = el('div', { className: 'tn-step' + (s.ok ? '' : ' tn-step-bad') });
            row.appendChild(el('span', { className: 'tn-step-pps', text: t.key('js.tuner.pps', {n: num(s.limit_pps)}) }));
            row.appendChild(el('span', { className: 'tn-step-fig',
                text: t.key('js.tuner.step_served', {n: s.served_pps === null ? '—' : num(Math.round(s.served_pps))}) }));
            row.appendChild(el('span', { className: 'tn-step-fig',
                text: t.key('js.tuner.step_dropped', {n: s.dropped_pps === null ? '—' : num(Math.round(s.dropped_pps))}) }));
            row.appendChild(el('span', { className: 'tn-step-fig',
                text: s.load_per_core === null ? t.key('js.tuner.step_load_none') : t.key('js.tuner.step_load', {n: t.dec(s.load_per_core, 2)}) }));
            row.appendChild(el('span', { className: 'tn-step-fig tn-step-retrans', title: t.key('js.tuner.step_retrans_title'),
                text: retransWord(s.retrans_pct) }));
            row.appendChild(el('span', { className: 'tn-step-fig tn-step-ping', title: t.key('js.tuner.step_ping_title'),
                text: pingWord(s.ping_loss_pct) }));
            row.appendChild(el('span', { className: 'tn-step-verdict', text: s.ok ? t.key('js.tuner.no_harm')
                : (s.harm_kind === 'outside' ? t.key('js.tuner.harm_outside') : said(s.harm_part, s.harm)) }));
            box.appendChild(row);
        });
    }

    function retransWord(v) {
        return typeof v === 'number' ? t.key('js.tuner.step_retrans', {n: t.dec(v, 1)}) : t.key('js.tuner.step_retrans_none');
    }
    function pingWord(v) {
        return typeof v === 'number' ? t.key('js.tuner.step_ping', {n: Math.round(v)}) : t.key('js.tuner.step_ping_none');
    }

    function renderReport() {
        const box = $('tn-report');
        const rep = state.report;
        box.classList.toggle('d-hidden', !rep || state.running);
        if (!rep || state.running) return;
        box.textContent = '';
        box.appendChild(el('div', { className: 'tn-report-head', text: t.key('js.tuner.report_head') }));
        if (rep.inconclusive) {
            box.appendChild(el('div', { className: 'alert alert-warning py-2 wl-small mb-2',
                text: said(rep.inconclusive_part, rep.inconclusive) }));
        }
        const outsideFirst = rep.outside_dry
            ? (rep.outside_first ? t.key('js.tuner.outside_first_dry', {n: num(rep.outside_first)}) : t.key('js.tuner.outside_first_dry_none'))
            : (rep.outside_first ? t.key('js.tuner.outside_first', {n: num(rep.outside_first)}) : null);
        if (outsideFirst) {
            box.appendChild(el('div', { className: 'alert alert-danger py-2 wl-small mb-2 tn-outside-first', text: outsideFirst }));
        }
        const parts = rep.summary_parts || [{ text: rep.summary || '' }];
        box.appendChild(el('div', { className: 'tn-report-summary' }, parts.flatMap((p, i) => i ? [' ', said(p)] : [said(p)])));
        if (typeof rep.retrans_max === 'number' && typeof rep.ping_loss_max === 'number') {
            box.appendChild(el('div', { className: 'wl-small text-muted mt-1 tn-outside-rule',
                text: t.key('js.tuner.outside_rule', {r: t.dec(rep.retrans_max, 1, true), p: t.num(rep.ping_loss_max)}) }));
        }

        const acts = el('div', { className: 'tn-report-acts' });
        const outbound = state.what === 'outbound';
        [['suggested_safe', outbound ? t.key('js.tuner.apply_safe_outbound') : t.key('js.tuner.apply_safe')],
         ['suggested_minimum', outbound ? t.key('js.tuner.apply_minimum_outbound') : t.key('js.tuner.apply_minimum')]]
            .forEach(([key, label]) => {
                const v = rep[key];
                if (!v) return;
                const b = el('button', { needs: 'owner', type: 'button', className: 'btn btn-sm btn-outline-success' },
                    [label, ' (', t.key('js.tuner.pps', {n: num(v)}), ')']);
                b.addEventListener('click', () => applyLimit(v));
                acts.appendChild(b);
            });
        if (!acts.children.length) {
            acts.appendChild(el('span', { className: 'wl-small text-muted',
                text: rep.inconclusive
                    ? t.key('js.tuner.no_value_inconclusive')
                    : (outsideFirst ? t.key('js.tuner.no_value_outside') : t.key('js.tuner.no_value_short')) }));
        }
        box.appendChild(acts);
    }

    const change = (body, title, o) => operation({ endpoint: 'admin/tuner', body, title, card: { again: reload }, ...o });
    const applyLimit = (pps) => change({ op: 'apply', pps }, t.key('js.tuner.apply_title', { n: t.num(Number(pps)) }), { sure: t.key('js.tuner.apply_body'), how: { after: t.key('js.tuner.apply_after'), okLabel: t.key('js.tuner.apply_ok') } });

    function planWords() {
        const p = state.plans || {};
        const ends = $('tn-what').value === 'outbound' ? p.outbound : p.inbound;
        if (!ends) return '';
        const why = p.ceiling ? t.key('js.tuner.plan_ceiling', {n: num(p.ceiling)})
            : (p.limit || $('tn-what').value === 'outbound' ? t.key('js.tuner.plan_no_ceiling') : t.key('js.tuner.plan_no_limit'));
        return t.key('js.tuner.plan_ends', {from: num(ends[0]), to: num(ends[1]), why: why});
    }

    function start(dry) {
        const word = 'js.tuner.start_' + (dry ? 'dry' : 'real');
        change({ op: 'start', dry_run: dry, steps: 6, dwell: dry ? 30 : 180, what: $('tn-what').value }, t.key(word + '_title'),
            { sure: t.key(word + '_body'), how: { after: dry ? planWords() : t.key('js.tuner.start_real_after', { plan: planWords() }), okLabel: t.key(word + '_ok'), danger: !dry } });
    }

    $('tn-start').addEventListener('click', () => start(false));
    $('tn-dry').addEventListener('click', () => start(true));
    $('tn-cancel').addEventListener('click', () => change({ op: 'cancel' }, t.key('js.tuner.stop_title')));
    reload();
})();
