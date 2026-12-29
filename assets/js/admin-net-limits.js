(function () {
    'use strict';
    const card = document.getElementById('net-card');
    if (!card) return;
    const { el, showToast } = window.AdminCommon;
    const { note } = window.AdminCards;
    const $ = (id) => document.getElementById(id);
    const PPS_MIN = parseInt(card.dataset.min, 10) || 1000, PPS_MAX = parseInt(card.dataset.max, 10) || 1000000, STEPS = 1000;
    // The same number as NET_LOAD_BUSY in includes/netlimit_stats.php.
    const BUSY_LOAD = 0.85;
    const HEADROOM = 1.3, SLACK = 1.15, LABEL_GAP = 7, ROW = 1.05;
    const num = (v) => (v == null || isNaN(v)) ? '—' : t.num(v);

    const LOG_MIN = Math.log(PPS_MIN), LOG_SPAN = Math.log(PPS_MAX) - Math.log(PPS_MIN);
    const stepAt = (pps) => pps >= 100000 ? 5000 : (pps >= 10000 ? 1000 : 500);
    function posToPps(pos) {
        const raw = Math.exp(LOG_MIN + (LOG_SPAN * pos) / STEPS), step = stepAt(raw);
        return Math.max(PPS_MIN, Math.min(PPS_MAX, Math.round(raw / step) * step));
    }
    const ppsToPos = (pps) => Math.round(((Math.log(Math.max(PPS_MIN, Math.min(PPS_MAX, pps || PPS_MIN))) - LOG_MIN) / LOG_SPAN) * STEPS);
    const ppsToPct = (pps) => (ppsToPos(pps) / STEPS) * 100;

    let said = {}, recommend = null, sending = 0, known = false;
    const lossGuard = () => !!(said.outside_loss && said.outside_loss.guard);
    const isBlacklist = () => (said.configured || {}).tracker_mode === 'blacklist';
    const busyAt = () => (said.load_curve || {}).busy_pps || 0;
    const egress = () => (said.firewall || {}).egress || {};
    const inboundReference = () => ((said.live || {}).pps || {}).in_passed || 0;
    function ceiling() {
        const all = [(said.configured || {}).ceiling || 0, (said.firewall || {}).cap || 0].filter(Boolean);
        return all.length ? Math.min(...all) : 0;
    }

    function zoneCss(low, ceiling) {
        const stops = [];
        const put = (colour, fromPct, toPct) => {
            if (toPct <= fromPct) return;
            stops.push(colour + ' ' + fromPct + '%', colour + ' ' + toPct + '%');
        };
        const RED = 'rgba(255,82,82,0.42)', AMBER = 'rgba(255,183,77,0.34)', PLAIN = '#1c232b';
        let cursor = 0;
        if (low && low > 0) {
            const red = ppsToPct(low);
            const amber = ppsToPct(Math.min(PPS_MAX, low * HEADROOM));
            put(RED, 0, red); put(AMBER, red, amber); cursor = amber;
        }
        let hiAmber = 100, hiRed = 100;
        if (ceiling && ceiling > 0) {
            hiAmber = ppsToPct(ceiling);
            hiRed = ppsToPct(Math.min(PPS_MAX, ceiling * SLACK));
        }
        put(PLAIN, cursor, Math.max(cursor, hiAmber));
        if (ceiling && ceiling > 0) { put(AMBER, Math.max(cursor, hiAmber), hiRed); put(RED, hiRed, 100); }
        if (!stops.length) return '';
        return 'linear-gradient(90deg, ' + stops.join(', ') + ')';
    }

    function scale(host) {
        const ticks = [1000, 2000, 3000, 5000, 10000, 20000, 30000, 50000, 100000, 200000, 300000, 500000, 1000000].filter((v) => v >= PPS_MIN && v <= PPS_MAX);
        host.replaceChildren(...ticks.map((v, i) => {
            const major = Number.isInteger(Math.log10(v));
            const tick = el('span', { className: 'nl-scale-tick' + (major ? ' nl-scale-major' : '') + (i === 0 ? ' nl-scale-first' : '') + (i === ticks.length - 1 ? ' nl-scale-last' : '') },
                major ? el('span', { className: 'nl-scale-label', text: v >= 1e6 ? (v / 1e6) + 'M' : (v / 1e3) + 'k' }) : null);
            tick.style.left = ppsToPct(v) + '%';
            return tick;
        }));
    }

    function mark(pps, cls, label, title, row, tick) {
        const pct = ppsToPct(pps), name = el('span', { className: 'nl-mark-label', text: label });
        const m = el('span', { className: 'nl-mark ' + cls + (pct > 72 ? ' nl-mark-flip' : ''), title }, name);
        m.style.left = pct + '%';
        if (row !== undefined) m.style.setProperty('--nl-tick-h', tick || (0.5 + row * ROW) + 'rem');
        if (row) name.style.top = (0.15 + row * ROW) + 'rem';
        return m;
    }

    function slider(name, o) {
        const range = $(name + '-range'), input = $(name + '-input');
        const me = { value: o.value };
        me.paint = () => {
            const low = o.low(), top = busyAt(), zones = zoneCss(low, top), pps = me.value;
            range.style.setProperty('--nl-fill', ppsToPct(pps) + '%');
            range.setAttribute('aria-valuetext', t.key('js.net.pps_said', { n: num(pps) }));
            if (zones) range.style.setProperty('--nl-zones', zones); else range.style.removeProperty('--nl-zones');
            const danger = (!!low && pps < low) || (!!top && pps > top * SLACK);
            range.classList.toggle('nl-in-danger', danger);
            range.classList.toggle('nl-in-caution', !danger && ((!!low && pps < low * HEADROOM) || (!!top && pps > top)));
        };
        me.set = (v, typing) => {
            me.value = Math.max(PPS_MIN, Math.min(o.most(), parseInt(v, 10) || PPS_MIN));
            if (!typing) input.value = me.value;
            range.value = ppsToPos(me.value);
            me.paint();
            o.moved();
        };
        // The answer that comes every few seconds leaves the number somebody is typing.
        me.again = () => me.set(me.value, document.activeElement === input);
        me.enable = (on) => o.controls.concat(range, input).forEach((n) => { n.disabled = !on; });
        range.addEventListener('input', () => me.set(posToPps(parseInt(range.value, 10))));
        range.addEventListener('keydown', (e) => {
            const now = me.value, step = stepAt(now), low = stepAt(now - 1), far = Math.max(step, Math.round(now / 10 / step) * step);
            const to = { ArrowRight: now + step, ArrowUp: now + step, ArrowLeft: now - low, ArrowDown: now - low, PageUp: now + far, PageDown: now - far, Home: PPS_MIN, End: PPS_MAX }[e.key];
            if (to === undefined) return;
            e.preventDefault();
            me.set(to);
        });
        input.addEventListener('input', () => me.set(input.value, true));
        input.addEventListener('change', () => me.set(input.value));
        return me;
    }

    const inbound = slider('net-pps', { value: parseInt(card.dataset.pps, 10) || 30000, most: () => ceiling() || PPS_MAX, low: () => (lossGuard() ? 0 : inboundReference()), moved: renderAdvice, controls: [] });
    const outbound = slider('net-epps', { value: 50000, most: () => PPS_MAX, low: () => (isBlacklist() || lossGuard() ? 0 : sending), moved: renderEgressAdvice, controls: [$('btn-net-esuggest'), $('btn-net-eapply')] });
    ['net-scale', 'net-escale'].forEach((id) => scale($(id)));
    inbound.set(inbound.value);

    function renderMarks() {
        const marks = [], r = recommend;
        if (ceiling()) marks.push(mark(ceiling(), 'nl-mark-ceiling', t.key('js.net.ceiling'), t.key('js.net.ceiling_title', { n: num(ceiling()) })));
        if (r && r.samples) {
            if (busyAt()) marks.push(mark(busyAt(), 'nl-mark-busy', t.key('js.net.busy'), t.key('js.net.busy_title', { load: BUSY_LOAD, n: num(busyAt()) }), 3, '2.6rem'));
            const ends = [];
            [[t.key('js.net.mark_median'), r.median, 'nl-mark-median', t.key('js.net.mark_median_title')], ['P95', r.p95, 'nl-mark-p95', t.key('js.net.mark_p95_title')], [t.key('js.net.mark_peak'), r.peak, 'nl-mark-peak', t.key('js.net.mark_peak_title')]]
                .filter((d) => d[1]).sort((a, b) => ppsToPct(a[1]) - ppsToPct(b[1])).forEach(([label, value, cls, title]) => {
                    const pct = ppsToPct(value);
                    let row = 0;
                    while (ends[row] !== undefined && pct - ends[row] < LABEL_GAP) row++;
                    ends[row] = pct;
                    marks.push(mark(value, cls, label, title + ': ' + num(value) + ' pps', row));
                });
        }
        $('net-marks').replaceChildren(...marks);
    }

    function saidPart(p) {
        if (!p || !p.key || !t.has(p.key)) return null;
        const vars = {};
        Object.keys(p.vars || {}).forEach((k) => { const v = p.vars[k]; vars[k] = Number.isInteger(v) ? num(v) : v; });
        return t.key(p.key, vars);
    }
    function adviceWords(r) {
        const said = (Array.isArray(r.parts) ? r.parts : []).map(saidPart);
        if (!said.length || said.some((w) => w === null)) return [r.text || ''];
        const out = [];
        said.forEach((w, i) => { if (i) out.push(' '); out.push(w); });
        return out;
    }

    function renderAdvice() {
        const box = $('net-advice');
        box.textContent = '';
        const r = recommend, cur = inbound.value;
        if (!r) return;
        box.appendChild(el('span', {}, adviceWords(r)));
        if (r.samples && r.suggested) {
            const lc2 = said.load_curve || null;
            if (lc2 && lc2.busy_pps && cur > lc2.busy_pps) {
                box.appendChild(el('div', { className: 'text-warning wl-small', text:
                    t.key('js.net.advice_busy', {load: BUSY_LOAD, busy: num(lc2.busy_pps), cur: num(cur)}) }));
            } else if (lc2 && !lc2.busy_pps && lc2.why) {
                const thin = saidPart(lc2.why_part) ? saidPart(lc2.thin_part) : null;
                box.appendChild(el('div', { className: 'wl-small text-muted' },
                    [t.key('js.net.load_study', {why: saidPart(lc2.why_part) || lc2.why}), thin ? ' ' : null, thin]));
            }
            const ref = inboundReference();
            if (ref > 0 && lossGuard()) {
                if (cur >= ref) {
                    box.appendChild(el('div', { className: 'text-warning wl-small', text: t.key('js.net.advice_loss_above', {cur: num(cur), ref: num(ref)}) }));
                }
            } else if (ref > 0) {
                if (cur < ref) {
                    box.appendChild(el('div', { className: 'text-danger wl-small', text: t.key('js.net.advice_cutting', {cur: num(cur), ref: num(ref)}) }));
                } else if (cur < ref * HEADROOM) {
                    box.appendChild(el('div', { className: 'text-warning wl-small', text: t.key('js.net.advice_headroom', {cur: num(cur), ref: num(ref)}) }));
                } else if (cur > r.peak * 2 && r.peak > 0) {
                    box.appendChild(el('div', { className: 'text-muted wl-small', text: t.key('js.net.advice_far_above', {cur: num(cur)}) }));
                }
            } else if (cur < r.floor && !lossGuard()) {
                box.appendChild(el('div', { className: 'text-warning wl-small', text: t.key('js.net.adv_dropping_arriving', {n: num(cur)}) }));
            } else if (cur > r.peak * 2 && r.peak > 0) {
                box.appendChild(el('div', { className: 'text-muted wl-small', text: t.key('js.net.adv_never_trigger', {n: num(cur)}) }));
            }
        }
        const bh = r.burst_hint;
        if (bh) {
            box.appendChild(el('div', { className: 'nl-burst-hint wl-small text-warning', 'data-hint': 'burst' }, [
                el('span', { text: t.key('js.net.burst_hint', {served: num(bh.served), limit: num(bh.limit), served_pct: bh.served_pct,
                    dropped_pct: bh.dropped_pct, burst: num(bh.burst), suggested: num(bh.suggested), ms: bh.ms}) }), ' ',
                el('a', { href: '?action=settings#section-netlimit-throttle', text: t.key('js.net.burst_open') }),
            ]));
        }
    }

    function renderEgress() {
        const eg = egress();
        $('net-egress-tune').classList.remove('nl-tune-pending');
        if (!eg.table) {
            outbound.enable(false);
            $('net-eadvice').replaceChildren(note('info', t.key('js.net.egress_no_rule')));
            return;
        }
        const sent = (said.live || {}).epps || {}, force = parseInt(eg.pps, 10);
        sending = (sent.announce_ok || 0) + (sent.passed_good || 0) + (sent.capped || 0);
        if (!known && force > 0) { known = true; outbound.set(force); }
        outbound.enable(known);
        if (known) outbound.paint();
        $('net-emarks').replaceChildren(...(sending ? [mark(sending, 'nl-mark-median', t.key('js.net.egress_sending_now'), t.key('js.net.egress_measured_title', { n: num(sending) }), 0)] : []));
        renderEgressAdvice();
    }

    function renderEgressAdvice() {
        const eg = egress(), box = $('net-eadvice'), now = outbound.value;
        box.textContent = '';
        const inForce = parseInt(eg.pps, 10) || 0;
        const blacklist = isBlacklist();
        const lines = [];
        lines.push(el('div', { text: blacklist ? t.key('js.net.egress_in_force_blacklist', {n: num(inForce)})
                                               : t.key('js.net.egress_in_force', {n: num(inForce)}) }));
        if (blacklist) {
            lines.push(el('div', { className: 'text-info', dataset: { note: 'blacklist' }, text: t.key('js.net.egress_blacklist') }));
        }
        if (eg.file === false) {
            lines.push(el('div', { className: 'text-warning', text: t.key('js.net.egress_no_file') }));
        } else if (eg.file_matches === false) {
            lines.push(el('div', { className: 'text-warning', text: t.key('js.net.egress_file_mismatch', {n: num(eg.file_pps || 0)}) }));
        }
        if (!sending) {
            lines.push(el('div', { className: 'text-muted', text: t.key('js.net.egress_no_rate') }));
        } else {
            lines.push(el('div', { text: t.key('js.net.egress_measured_now', {n: num(sending)}) }));
            if (!blacklist && lossGuard()) {
                lines.push(el('div', { className: 'text-warning', dataset: { note: 'loss' }, text: t.key('js.net.egress_loss') }));
            } else if (!blacklist && now < sending) {
                lines.push(el('div', { className: 'text-danger', text: t.key('js.net.egress_too_low', {n: num(now)}) }));
            } else if (!blacklist && now < sending * HEADROOM) {
                lines.push(el('div', { className: 'text-warning', text: t.key('js.net.egress_tight', {n: num(now)}) }));
            }
        }
        lines.forEach(l => box.appendChild(l));
    }

    $('btn-net-suggest').addEventListener('click', () => {
        const r = recommend || {};
        if (!r.suggested) { showToast(t.key(r.guard === 'loss' ? 'js.net.toast_loss_no_value' : 'js.net.toast_no_measurements'), 'warning'); return; }
        inbound.set(r.suggested);
        showToast(t.key('js.net.toast_suggested', { n: num(r.suggested) }), 'success');
    });
    $('btn-net-esuggest').addEventListener('click', () => {
        const no = isBlacklist() ? 'js.net.toast_egress_blacklist' : lossGuard() ? 'js.net.toast_egress_loss' : !sending ? 'js.net.toast_egress_none' : null;
        if (no) { showToast(t.key(no), 'warning'); return; }
        const v = Math.min(PPS_MAX, Math.max(PPS_MIN, Math.round(sending * 2 / 1000) * 1000));
        outbound.set(v);
        showToast(t.key('js.net.toast_egress_suggested', { n: num(v) }), 'success');
    });

    window.NetLimits = {
        inbound: () => inbound.value, outbound: () => outbound.value, ceiling, isBlacklist, egress, saidPart, num,
        show(j) {
            said = j;
            recommend = j.recommend || recommend;
            renderMarks();
            renderEgress();
            inbound.again();
        },
    };
})();
