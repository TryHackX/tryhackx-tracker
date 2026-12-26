(function () {
    'use strict';
    const card = document.getElementById('net-card');
    if (!card) return;
    const { apiCall, el } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const num = (v) => (v == null || isNaN(v)) ? '—' : t.num(v);
    const fmtAxis = Charts.number, fmtTime = Charts.time;
    const RANGES = [['1h', '1h'], ['6h', '6h'], ['24h', '24h'], ['7d', '7d'], ['14d', '2w'], ['30d', '1m']];
    const SERIES = [
        { key: 'pps_total',  label: t.key('js.net.arriving'),  color: '#4a9eff', on: true },
        { key: 'pps_passed', label: t.key('js.net.series_served'),    color: '#66bb6a', on: true },
        { key: 'pps_capped', label: t.key('js.net.series_dropped'),   color: '#ff5252', on: true },
        { key: 'pps_listed', label: t.key('js.net.series_listed'),    color: '#ba68c8', on: false, whenAny: true },
        { key: 'limit_pps',  label: t.key('js.net.series_limit'),     color: '#ffb74d', on: true, dash: [6, 4] },
    ];
    const STORE_RANGE = 'tracker_net_range';

    const state = { range: '24h', chart: null, ping: null, events: [], eventLit: -1, eventsAll: false };
    try {
        const saved = localStorage.getItem(STORE_RANGE);
        if (RANGES.some((r) => r[0] === saved)) state.range = saved;
    } catch (e) { }

    function buildChart(host = $('net-chart'), lines = SERIES, height = 200, write = num, axis = fmtAxis) {
        if (typeof uPlot === 'undefined') return null;
        const w = Math.max(200, host.clientWidth || card.clientWidth || 800);
        const axisBase = Charts.axis;
        const series = [{ label: t.key('js.net.chart_time'), value: (u, v) => v == null ? '—' : fmtTime(v) }];
        lines.forEach(s => series.push(Object.assign({
            label: s.label, stroke: s.color, width: 1.5, show: s.on, spanGaps: false,
            dash: s.dash || undefined, points: Charts.points, value: (u, v) => write(v),
        }, s.draw || {})));
        return new uPlot({
            width: w, height: height,
            scales: { x: { time: true }, y: { auto: true, range: (u, min, max) => [0, Math.max(1, (isFinite(max) ? max : 0) * 1.05)] } },
            axes: [Object.assign(axisBase(), { space: 70, values: (u, vals) => vals.map(Charts.tick) }),
                   Object.assign(axisBase(), { size: 56, values: (u, vals) => vals.map(axis) })],
            series: series,
            legend: { live: true },
            cursor: { x: true, y: false, drag: { x: false, y: false } },
            hooks: { draw: [(u) => drawEvents(u, host.id === 'net-chart')] },
            padding: [8, 18, 0, 4],
        }, [[]].concat(lines.map(() => [])), host);
    }

    const EVENT_COLOR = { restart: '#ffd54f', reboot: '#ff8a80', mode: '#ce93d8', limit: '#4fc3f7', version: '#81c784', gap: '#9aa4b2', silent: '#ff5252' };
    const EVENTS_SHOWN = 6;

    function drawEvents(u, named) {
        const c = u.ctx, box = u.bbox, k = window.devicePixelRatio || 1;
        let taken = -Infinity;
        c.save();
        (state.events || []).forEach((e, i) => {
            const x = Math.round(u.valToPos(e.ts, 'x', true));
            if (x < box.left || x > box.left + box.width) return;
            c.strokeStyle = c.fillStyle = EVENT_COLOR[e.kind] || '#9aa4b2';
            c.lineWidth = (state.eventLit === i ? 3 : 1) * k;
            c.setLineDash([4 * k, 3 * k]);
            c.beginPath(); c.moveTo(x, box.top); c.lineTo(x, box.top + box.height); c.stroke();
            if (!named || x - taken < 16 * k) return;
            taken = x;
            c.setLineDash([]);
            c.beginPath(); c.arc(x, box.top + 7 * k, 7 * k, 0, 2 * Math.PI); c.fill();
            c.fillStyle = '#0b0f14';
            c.font = '600 ' + 10 * k + 'px system-ui, -apple-system, Segoe UI, sans-serif';
            c.textAlign = 'center'; c.textBaseline = 'middle';
            c.fillText(String(state.events.length - i), x, box.top + 7.5 * k);
        });
        c.restore();
    }

    function listEvents() {
        const all = (state.events || []).map((e, i) => [e, i]).reverse();
        $('net-events').hidden = !all.length;
        const light = (i) => { state.eventLit = i; [state.chart, state.ping].forEach(c => c && c.redraw(false)); };
        $('net-events-list').replaceChildren(...all.slice(0, state.eventsAll ? all.length : EVENTS_SHOWN).map(([e, i]) => {
            const dot = el('span', { className: 'nl-event-n', text: String(state.events.length - i) });
            dot.style.background = EVENT_COLOR[e.kind] || '#9aa4b2';
            return el('li', { onmouseenter: () => light(i), onmouseleave: () => light(-1) }, [dot, el('time', { text: fmtTime(e.ts) }), el('span', { text: e.text }), e.who ? el('small', { text: e.who }) : null]);
        }));
        const more = $('net-events-more');
        more.hidden = all.length <= EVENTS_SHOWN || state.eventsAll;
        more.replaceChildren(t.child(t.key('js.net.events_all', { n: all.length })));
    }

    const PING = [
        { key: 'ping_ms', label: t.key('js.net.ping_ms'), color: '#6cc38a', on: true },
        { key: 'ping_missed', label: t.key('js.net.ping_missed'), color: '#ff5252', on: true, draw: { paths: () => null, points: { show: true, size: 7, fill: '#ff5252' }, value: (u, v) => (v == null ? '—' : t.key('js.net.ping_no')) } },
    ];
    function drawPing(s) {
        const ms = s.ping_ms || [], missed = s.ping_missed || [];
        const any = ms.some(v => v != null) || missed.some(v => v != null);
        $('net-ping-box').hidden = !any;
        if (!any) return;
        const write = v => (v == null ? '—' : num(Math.round(v * 10) / 10) + ' ms');
        if (!state.ping) state.ping = buildChart($('net-ping'), PING, 110, write, v => num(v));
        if (state.ping) state.ping.setData([s.t || [], ms, missed.map(v => (v == null ? null : 0))]);
    }

    let chartSeq = 0;

    async function loadChart() {
        if ($('net-body').classList.contains('d-hidden')) return;
        if (!state.chart) state.chart = buildChart();
        if (!state.chart) return;
        const seq = ++chartSeq;
        const asked = state.range;
        const j = await apiCall('admin/net_samples&range=' + encodeURIComponent(asked));
        if (seq !== chartSeq) return;
        if (!j || !j.ok) return;
        const s = j.series || {};
        state.events = j.events || [];
        listEvents();
        const data = [s.t || []].concat(SERIES.map(def => (s[def.key] || []).map(v => (v == null ? null : Number(v)))));
        state.chart.setData(data);
        SERIES.forEach((def, i) => { if (def.whenAny) state.chart.setSeries(i + 1, { show: data[i + 1].some(v => v > 0) }); });
        drawPing(s);
        const empty = !(s.t && s.t.length);
        $('net-chart').classList.toggle('nl-chart-empty', empty);
        $('net-chart').setAttribute('data-empty', empty
            ? (j.monitor ? t.key('js.net.chart_no_samples') : t.key('js.net.chart_monitor_off'))
            : '');
    }

    $('net-events-more').addEventListener('click', () => { state.eventsAll = true; listEvents(); });

    function renderRanges() {
        const box = $('net-ranges');
        box.textContent = '';
        RANGES.forEach(([key, label]) => {
            const b = el('button', { className: 'tl-range-btn' + (key === state.range ? ' active' : ''), type: 'button', text: label });
            b.dataset.range = key;
            box.appendChild(b);
        });
    }

    $('net-ranges').addEventListener('click', (e) => {
        const b = e.target.closest('.tl-range-btn');
        if (!b) return;
        state.range = b.dataset.range;
        try { localStorage.setItem(STORE_RANGE, state.range); } catch (err) {}
        renderRanges();
        loadChart();
    });
    window.addEventListener('resize', Dom.debounce(() => {
        if (state.chart) state.chart.setSize({ width: Math.max(200, $('net-chart').clientWidth || 800), height: 200 });
        if (state.ping) state.ping.setSize({ width: Math.max(200, $('net-ping').clientWidth || 800), height: 110 });
    }, 200));

    window.NetChart = { load: loadChart, start() { renderRanges(); loadChart(); window.AdminCommon.poll(loadChart, 60000); } };
})();
