(function () {
    'use strict';

    const RANGES = [['24h', t.key('js.timeline.range_24h')], ['7d', t.key('js.timeline.range_7d')], ['14d', t.key('js.timeline.range_2w')], ['30d', t.key('js.timeline.range_1m')], ['90d', t.key('js.timeline.range_3m')], ['all', t.key('js.timeline.range_all')]];
    const GAUGES = [
        { key: 'seeds',           label: t.key('js.timeline.seeds'), color: '#4a9eff', scale: 'peers',    on: true  },
        { key: 'leechers',        label: t.key('js.timeline.leechers'), color: '#ff5252', scale: 'peers',    on: true  },
        { key: 'peers',           label: t.key('js.timeline.peers'), color: '#ffb74d', scale: 'peers',    on: true  },
        { key: 'torrents',        label: t.key('js.timeline.torrents'), color: '#b388ff', scale: 'torrents', on: true  },
        { key: 'whitelist_count', label: t.key('js.timeline.whitelisted_torrents'), color: '#9e9e9e', scale: 'torrents', on: false },
        { key: 'index_rows',      label: t.key('js.timeline.indexed_hashes'), color: '#26a69a', scale: 'torrents', on: false },
        { key: 'index_fetched',   label: t.key('js.timeline.fetched_hashes'), color: '#7e57c2', scale: 'torrents', on: false },
    ];
    const RATES = [
        { key: 'udp_rps',     label: t.key('js.timeline.udp_announces'), color: '#26c6da', on: true  },
        { key: 'tcp_rps',     label: t.key('js.timeline.http_announces'), color: '#66bb6a', on: true  },
        { key: 'connect_rps', label: t.key('js.timeline.udp_connects'), color: '#8d6e63', on: false },
        { key: 'scrape_rps',  label: t.key('js.timeline.scrapes'), color: '#ec407a', on: false },
    ];
    const OPEN_FILL = 'rgba(255, 152, 0, 0.075)';
    const STORE_KEY = 'tracker_timeline_range';
    const CUSTOM_STOPS = [3600, 7200, 10800, 21600, 43200, 86400, 172800, 259200, 432000, 604800,
        864000, 1209600, 1814400, 2592000, 3888000, 5184000, 7776000, 10368000, 15552000, 23328000,
        31536000, 47304000, 63072000, 94608000, 157680000];

    const fmtInt = (v) => (v == null || isNaN(v)) ? '—' : t.num(v);
    const fmtRate = (v) => (v == null || isNaN(v)) ? '—' : (v >= 100 ? t.num(v) : t.dec(v, v >= 10 ? 1 : 2));
    const fmtAxis = Charts.number, fmtTime = Charts.time;
    const pad2 = (n) => (n < 10 ? '0' : '') + n;
    const el = Dom.tag;
    const fmtSpan = (sec) => {
        if (sec < 86400) return t.key('js.timeline.unit_h', {n: t.dec(sec / 3600, 1, true)});
        const d = sec / 86400;
        if (d < 61) return t.key('js.timeline.unit_d', {n: t.dec(d, 1, true)});
        if (d < 365) return t.key('js.timeline.unit_mo', {n: Math.round(d / 30.44)});
        const y = Math.round((d / 365.25) * 10) / 10;
        return t.plural(y, 'js.timeline.years', {n: t.dec(y, 1, true)});
    };

    function alignLegend(u) {
        const legend = u && u.root && u.root.querySelector('.u-legend');
        if (!legend) return;
        const body = legend.querySelector('tbody') || legend;
        const rows = legend.querySelectorAll('.u-series');
        if (rows.length < 2) return;
        const val = rows[0].querySelector('.u-value');
        if (val) {
            const prev = val.textContent;
            val.style.minWidth = '';
            val.textContent = '0000-00-00 00:00';
            const w = Math.ceil(val.getBoundingClientRect().width);
            val.textContent = prev;
            if (w > 0) val.style.minWidth = w + 'px';
        }
        body.style.display = 'block';
        body.style.paddingLeft = '0px';
        body.style.textIndent = '0px';
        let indent = (rows[1].offsetTop === rows[0].offsetTop) ? rows[1].offsetLeft - rows[0].offsetLeft : 0;
        const width = legend.clientWidth || 0;
        if (!(indent > 0) || (width && indent > width * 0.45)) indent = 0;
        body.style.paddingLeft = indent + 'px';
        body.style.textIndent = (-indent) + 'px';
    }

    function drawOpenSpans(u, data) {
        const mode = data && data.mode;
        if (!mode || !mode.length) return;
        const ctx = u.ctx, t = u.data[0];
        const top = u.bbox.top, h = u.bbox.height, left = u.bbox.left, right = u.bbox.left + u.bbox.width;
        ctx.save(); ctx.fillStyle = OPEN_FILL;
        let i = 0;
        while (i < t.length) {
            if (mode[i] === 0) {
                let j = i;
                while (j + 1 < t.length && mode[j + 1] === 0) j++;
                const tEnd = (j + 1 < t.length) ? t[j + 1] : t[j] + (u.scales.x.max - u.scales.x.min) * 0.002;
                const x0 = Math.max(left, u.valToPos(t[i], 'x', true));
                const x1 = Math.min(right, u.valToPos(tEnd, 'x', true));
                if (x1 > x0) ctx.fillRect(x0, top, x1 - x0, h);
                i = j + 1;
            } else i++;
        }
        ctx.restore();
    }

    const timeLabels = (vals, step) => vals.map((v, i) => {
        const d = new Date(v * 1000), day = pad2(d.getDate()) + '.' + pad2(d.getMonth() + 1);
        if (step >= 28 * 86400) return pad2(d.getMonth() + 1) + '.' + d.getFullYear();
        if (step < 86400) return d.getHours() || d.getMinutes() ? pad2(d.getHours()) + ':' + pad2(d.getMinutes()) : day;
        return i && new Date(vals[i - 1] * 1000).getFullYear() !== d.getFullYear() ? day + '.' + d.getFullYear() : day;
    });

    const axisBase = Charts.axis;

    function makeChart(host, width, height, defs, yFmt, legendFmt, payloadRef, sync, isRate, onXScale, onSeries) {
        const scales = { x: { time: true } };
        const axes = [Object.assign(axisBase(), { space: 70, values: (u, vals, axis, space, step) => timeLabels(vals, step) })];
        const zeroBased = (u, min, max) => [0, Math.max(1, (isFinite(max) ? max : 0) * 1.05)];
        if (isRate) {
            scales.rps = { auto: true, range: zeroBased };
            axes.push(Object.assign(axisBase(), { scale: 'rps', size: 56, values: (u, vals) => vals.map(yFmt) }));
        } else {
            scales.peers = { auto: true, range: zeroBased };
            scales.torrents = { auto: true, range: zeroBased };
            axes.push(Object.assign(axisBase(), { scale: 'peers', size: 56, values: (u, vals) => vals.map(yFmt) }));
            axes.push(Object.assign(axisBase(), { scale: 'torrents', side: 1, size: 56, stroke: '#b388ff', grid: { show: false }, values: (u, vals) => vals.map(yFmt) }));
        }
        const series = [{ label: t.key('js.timeline.time'), value: (u, v) => v == null ? '—' : fmtTime(v) }];

        defs.forEach(d => series.push({ label: d.label, stroke: d.color, width: 1.5, scale: isRate ? 'rps' : d.scale, show: d.on, spanGaps: false, points: Charts.points, value: (u, v) => legendFmt(v) }));
        const opts = {
            width, height, scales, axes, series,
            legend: { live: true },
            cursor: { x: true, y: false, sync: sync ? { key: sync, setSeries: false } : undefined, drag: { x: true, y: false, setScale: true } },
            hooks: {
                drawClear: [u => drawOpenSpans(u, payloadRef.current)],
                setScale: onXScale ? [(u, key) => { if (key === 'x') onXScale(u); }] : [],
                setSeries: [u => { speakLegend(u); onSeries(); }],
            },
            padding: [8, isRate ? 18 : 8, 0, 4],
        };
        const data = [[]].concat(defs.map(() => []));
        const u = new uPlot(opts, data, host);
        const legend = u.root.querySelector('.u-legend');
        legend.setAttribute('role', 'group');
        legend.setAttribute('aria-label', t.key('js.timeline.legend_label'));
        legend.querySelectorAll('tbody, tr, td').forEach(n => n.setAttribute('role', 'presentation'));
        legendButtons(u).forEach(th => {
            th.tabIndex = 0;
            th.setAttribute('role', 'button');
            th.addEventListener('keydown', ev => { if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); th.click(); } });
        });
        speakLegend(u);
        u.ctx.canvas.setAttribute('role', 'img');
        return u;
    }

    const legendButtons = (u) => [...u.root.querySelectorAll('.u-legend .u-series')].slice(1).map(row => row.querySelector('th'));
    const speakLegend = (u) => legendButtons(u).forEach((th, i) => th.setAttribute('aria-pressed', String(!!u.series[i + 1].show)));

    function mount(container) {
        if (container.__timelineMounted) return; container.__timelineMounted = true;
        const api = container.dataset.api || (typeof APP_API !== 'undefined' ? APP_API : (document.body.dataset.apiBase || 'api.php?endpoint='));
        const compact = container.dataset.compact === '1';
        const wanted = (container.dataset.ranges || '').split(',').map(s => s.trim()).filter(Boolean);
        let rangeDefs = wanted.length ? RANGES.filter(r => wanted.indexOf(r[0]) !== -1) : RANGES.slice();
        if (!rangeDefs.length) rangeDefs = RANGES.slice();
        const customOn = container.dataset.custom === '1';
        const nearestStop = (sec) => CUSTOM_STOPS.reduce((a, b) => Math.abs(b - sec) < Math.abs(a - sec) ? b : a, CUSTOM_STOPS[0]);
        const dflt = container.dataset.range || '';
        let range = rangeDefs.some(r => r[0] === dflt) ? dflt : rangeDefs[0][0];
        let customSpan = 3 * 86400;
        try {
            const saved = localStorage.getItem(STORE_KEY) || '';
            if (saved.indexOf('custom:') === 0) {
                const n = parseInt(saved.slice(7), 10);
                if (customOn && n > 0) { customSpan = nearestStop(n); range = 'custom'; }
            } else if (rangeDefs.some(r => r[0] === saved)) range = saved;
        } catch (e) {}
        const rememberRange = () => { try { localStorage.setItem(STORE_KEY, range === 'custom' ? 'custom:' + customSpan : range); } catch (e) {} };
        const rangeQuery = () => (range === 'custom'
            ? 'range=custom&span=' + customSpan
            : 'range=' + encodeURIComponent(range));

        const head = el('div', 'tl-head');
        const ranges = el('div', 'tl-ranges');
        ranges.setAttribute('role', 'group');
        ranges.setAttribute('aria-label', t.key('js.timeline.ranges_label'));
        const markRange = () => ranges.querySelectorAll('.tl-range-btn').forEach(x => { x.classList.toggle('active', x.dataset.range === range); x.setAttribute('aria-pressed', String(x.dataset.range === range)); });
        rangeDefs.forEach(([key, label]) => { const b = el('button', 'tl-range-btn', label); b.type = 'button'; b.dataset.range = key; ranges.appendChild(b); });
        if (customOn) {
            const b = el('button', 'tl-range-btn', t.key('js.timeline.custom'));
            b.type = 'button'; b.dataset.range = 'custom'; b.title = t.key('js.timeline.custom_title');
            ranges.appendChild(b);
        }
        markRange();
        const meta = el('div', 'tl-meta');
        const status = el('span', 'tl-status', t.key('js.common.loading'));
        const hint = el('span', 'tl-hint', t.key(window.matchMedia('(pointer: coarse)').matches ? 'js.timeline.hint_touch' : 'js.timeline.hint'));
        meta.appendChild(status);
        head.appendChild(ranges); head.appendChild(meta);
        container.appendChild(head);
        const customRow = el('div', 'tl-custom' + (range === 'custom' ? '' : ' d-hidden'));
        const slider = el('input', 'tl-custom-slider');
        slider.type = 'range'; slider.min = '0'; slider.max = String(CUSTOM_STOPS.length - 1); slider.step = '1';
        slider.value = String(Math.max(0, CUSTOM_STOPS.indexOf(customSpan)));
        slider.setAttribute('aria-label', t.key('js.timeline.custom_aria'));
        const customLabel = el('span', 'tl-custom-label');
        const saySpan = () => { customLabel.textContent = fmtSpan(customSpan); slider.setAttribute('aria-valuetext', fmtSpan(customSpan)); };
        saySpan();
        customRow.appendChild(el('span', 'tl-custom-cap', t.key('js.timeline.last')));
        customRow.appendChild(slider);
        customRow.appendChild(customLabel);
        if (customOn) container.appendChild(customRow);
        const mainHost = el('div', 'tl-chart tl-chart-main');
        const rateTitle = el('div', 'tl-subtitle', t.key('js.timeline.rate_title'));
        const rateHost = el('div', 'tl-chart tl-chart-rate');
        const rangerHost = el('div', 'tl-chart tl-ranger');
        const empty = el('div', 'tl-empty d-hidden', t.key('js.timeline.no_samples'));
        container.appendChild(mainHost); container.appendChild(rateTitle); container.appendChild(rateHost); container.appendChild(rangerHost); container.appendChild(empty); container.appendChild(hint);
        const tableBtn = el('button', 'tl-table-btn', t.key('js.timeline.table_show'));
        tableBtn.type = 'button';
        tableBtn.setAttribute('aria-expanded', 'false');
        const tableBox = el('div', 'tl-table d-hidden');
        tableBox.tabIndex = 0;
        tableBox.setAttribute('role', 'region');
        tableBox.setAttribute('aria-label', t.key('js.timeline.table_label'));
        container.append(tableBtn, tableBox);

        const payloadRef = { current: null };
        const syncKey = 'tl-' + Math.random().toString(36).slice(2);
        const mainH = compact ? 220 : 300, rateH = compact ? 110 : 140, rangerH = 46;
        const MIN_W = 200;
        const w = Math.max(MIN_W, container.clientWidth || 800);
        const main = makeChart(mainHost, w, mainH, GAUGES, fmtAxis, fmtInt, payloadRef, syncKey, false, (u) => xScaleSync(u), () => drawTable());
        const rate = makeChart(rateHost, w, rateH, RATES, fmtAxis, fmtRate, payloadRef, syncKey, true, (u) => xScaleSync(u), () => drawTable());

        const ranger = new uPlot({
            width: w, height: rangerH,
            scales: { x: { time: true }, y: { auto: true, range: (u, min, max) => [0, Math.max(1, (isFinite(max) ? max : 0) * 1.05)] } },
            axes: [{ show: false }, { show: false }],
            legend: { show: false },
            cursor: { show: false, drag: { x: false, y: false } },
            series: [{}, { stroke: '#4a9eff', width: 1, fill: 'rgba(74, 158, 255, 0.10)', points: { show: false }, spanGaps: false }],
            padding: [2, 8, 2, 4],
        }, [[], []], rangerHost);
        const over = ranger.over || ranger.root.querySelector('.u-over');
        const brush = el('div', 'tl-brush');
        const hL = el('div', 'tl-brush-h tl-brush-l');
        const hR = el('div', 'tl-brush-h tl-brush-r');
        brush.appendChild(hL); brush.appendChild(hR);
        brush.tabIndex = 0;
        brush.setAttribute('role', 'slider');
        brush.setAttribute('aria-label', t.key('js.timeline.window_label'));
        ranger.ctx.canvas.setAttribute('aria-hidden', 'true');
        over.appendChild(brush);
        over.style.touchAction = 'none';

        let syncing = false;
        function dataExt() { const t = ranger.data && ranger.data[0]; return (t && t.length > 1) ? [t[0], t[t.length - 1]] : null; }
        function updateBrush() {
            const ext = dataExt();
            if (!ext) { brush.style.display = 'none'; return; }
            const l = ranger.valToPos(Math.max(ext[0], main.scales.x.min), 'x');
            const r = ranger.valToPos(Math.min(ext[1], main.scales.x.max), 'x');
            if (!isFinite(l) || !isFinite(r)) { brush.style.display = 'none'; return; }
            brush.style.display = '';
            brush.style.left = Math.max(0, Math.min(l, r)) + 'px';
            brush.style.width = Math.max(6, Math.abs(r - l)) + 'px';
            const x = main.scales.x, seen = { from: fmtTime(Math.max(ext[0], x.min)), to: fmtTime(Math.min(ext[1], x.max)) };
            brush.setAttribute('aria-valuemin', Math.round(ext[0]));
            brush.setAttribute('aria-valuemax', Math.round(ext[1]));
            brush.setAttribute('aria-valuenow', Math.round((x.min + x.max) / 2));
            brush.setAttribute('aria-valuetext', t.key('js.timeline.window_from_to', seen));
            main.ctx.canvas.setAttribute('aria-label', t.key('js.timeline.main_label', seen));
            rate.ctx.canvas.setAttribute('aria-label', t.key('js.timeline.rate_label', seen));
            drawTable();
        }
        let tableTimer = 0;
        function drawTable() {
            clearTimeout(tableTimer);
            if (tableBox.classList.contains('d-hidden')) return;
            tableTimer = setTimeout(() => {
                const times = main.data[0], x = main.scales.x;
                const cols = [[main, GAUGES, fmtInt], [rate, RATES, fmtRate]].flatMap(([u, defs, fmt]) => defs.map((d, i) => ({ label: d.label, fmt, on: u.series[i + 1].show, data: u.data[i + 1] })).filter(c => c.on));
                const at = times.map((v, i) => i).filter(i => times[i] >= x.min && times[i] <= x.max).reverse();
                const row = (head, cells, tag) => {
                    const tr = el('tr'), th = el('th', '', head);
                    th.scope = tag === 'th' ? 'col' : 'row';
                    tr.append(th);
                    cells.forEach(c => { const td = el(tag || 'td', '', c); if (tag) td.scope = 'col'; tr.append(td); });
                    return tr;
                };
                const of = (c, pick) => { const v = at.map(i => c.data[i]).filter(n => n != null); return c.fmt(v.length ? pick(v) : null); };
                const table = el('table'), head = el('thead'), sums = el('tbody'), body = el('tbody');
                head.append(row(t.key('js.timeline.time'), cols.map(c => c.label), 'th'));
                sums.append(row(t.key('js.timeline.table_last'), cols.map(c => of(c, v => v[0]))), row(t.key('js.timeline.table_min'), cols.map(c => of(c, v => v.reduce((a, b) => Math.min(a, b))))),
                            row(t.key('js.timeline.table_max'), cols.map(c => of(c, v => v.reduce((a, b) => Math.max(a, b))))));
                const every = Math.ceil(at.length / 50) || 1;
                at.filter((i, n) => n % every === 0).forEach(i => body.append(row(fmtTime(times[i]), cols.map(c => c.fmt(c.data[i])))));
                table.append(head, sums, body);
                tableBox.replaceChildren(table);
            }, 150);
        }
        tableBtn.addEventListener('click', () => {
            const open = tableBox.classList.toggle('d-hidden') === false;
            tableBtn.setAttribute('aria-expanded', String(open));
            tableBtn.textContent = t.key(open ? 'js.timeline.table_hide' : 'js.timeline.table_show');
            drawTable();
        });
        function applyWindow(min, max) {
            const ext = dataExt(); if (!ext) return;
            const minSpan = Math.max((payloadRef.current && payloadRef.current.step || 60) * 3, 300);
            min = Math.max(ext[0], Math.min(min, ext[1] - minSpan));
            max = Math.min(ext[1], Math.max(max, min + minSpan));
            syncing = true;
            main.setScale('x', { min, max });
            rate.setScale('x', { min, max });
            syncing = false;
            updateBrush();
            requestWindow(false);
        }
        function xScaleSync(u) {
            if (syncing) return;
            syncing = true;
            const s = u.scales.x;
            (u === main ? rate : main).setScale('x', { min: s.min, max: s.max });
            syncing = false;
            updateBrush();
            requestWindow(false);
        }
        brush.addEventListener('keydown', (ev) => {
            const ext = dataExt(), dir = { ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1 }[ev.key], end = ev.key === 'End';
            if (!ext || !(dir || end || ev.key === 'Home')) return;
            ev.preventDefault();
            const min = main.scales.x.min, max = main.scales.x.max, span = max - min;
            if (dir && ev.shiftKey) { applyWindow(min - dir * span / 10, max + dir * span / 10); return; }
            const from = Math.max(ext[0], Math.min(ext[1] - span, dir ? min + dir * span / 10 : end ? ext[1] : ext[0]));
            applyWindow(from, from + span);
        });
        let dragMode = null, dragStartX = 0, dragWin = null;
        const startDrag = (mode) => (ev) => {
            if (!dataExt()) return;
            dragMode = mode; dragStartX = ev.clientX;
            dragWin = [main.scales.x.min, main.scales.x.max];
            ev.preventDefault(); ev.stopPropagation();
        };
        brush.addEventListener('pointerdown', startDrag('move'));
        hL.addEventListener('pointerdown', startDrag('l'));
        hR.addEventListener('pointerdown', startDrag('r'));
        over.addEventListener('pointerdown', (ev) => {
            if (ev.target !== over) return;
            const ext = dataExt(); if (!ext) return;
            const rect = over.getBoundingClientRect();
            const tAt = ranger.posToVal(ev.clientX - rect.left, 'x');
            const span = main.scales.x.max - main.scales.x.min;
            applyWindow(tAt - span / 2, tAt + span / 2);
            dragMode = 'move'; dragStartX = ev.clientX;
            dragWin = [main.scales.x.min, main.scales.x.max];
            ev.preventDefault();
        });
        document.addEventListener('pointermove', (ev) => {
            if (!dragMode) return;
            const ext = dataExt(); if (!ext) { dragMode = null; return; }
            const s = ranger.scales.x;
            const secPerPx = (s.max - s.min) / Math.max(1, over.clientWidth);
            const dt = (ev.clientX - dragStartX) * secPerPx;
            if (dragMode === 'move') {
                const span = dragWin[1] - dragWin[0];
                let nmin = Math.max(ext[0], Math.min(dragWin[0] + dt, ext[1] - span));
                applyWindow(nmin, nmin + span);
            } else if (dragMode === 'l') applyWindow(dragWin[0] + dt, dragWin[1]);
            else applyWindow(dragWin[0], dragWin[1] + dt);
        });
        ['pointerup', 'pointercancel'].forEach(ev => document.addEventListener(ev, () => { dragMode = null; }));
        over.addEventListener('dblclick', () => { const ext = dataExt(); if (ext) applyWindow(ext[0], ext[1]); });

        let seq = 0, pending = false, timer = 0, asked = 0;
        const isZoomed = (u) => { const d = u.data && u.data[0]; return !!d && d.length > 1 && (u.scales.x.min > d[0] || u.scales.x.max < d[d.length - 1]); };
        const put = (u, d, keepZoom) => { if (keepZoom && isZoomed(u)) { u.setData(d, false); u.redraw(); } else u.setData(d); };
        const stepTxt = (s) => s >= 3600 ? t.key('js.timeline.unit_h', {n: s / 3600}) : (s >= 60 ? t.key('js.timeline.unit_min', {n: s / 60}) : t.key('js.timeline.unit_s', {n: s}));
        const say = (p) => {
            const whole = basePayload.torrents;
            let i = whole.length - 1;
            while (i >= 0 && whole[i] == null) i--;
            const time = fmtTime(Math.min(basePayload.t[i] + (basePayload.table === 'raw' ? 0 : basePayload.step), basePayload.generated_at)), stopped = i < whole.length - 1;
            status.classList.toggle('tl-stopped', stopped);
            status.textContent = stopped ? t.key('js.timeline.stopped', {time})
                : t.key('js.timeline.status', {points: t.num(p.points), how: t.key(p.table === 'raw' ? 'js.timeline.how_raw' : 'js.timeline.how_avg', {step: stepTxt(p.step)}), zoom: winState.active ? t.key('js.timeline.status_zoom') : '', time});
        };
        let basePayload = null;
        const winState = { active: false, from: 0, to: 0, step: 0, seq: 0, floor: 0, floorSpan: 0 };
        let winTimer = null;
        const setCharts = (p) => {
            payloadRef.current = p;
            const ts = p.t || [];
            main.setData([ts].concat(GAUGES.map(d => p[d.key] || ts.map(() => null))), false);
            rate.setData([ts].concat(RATES.map(d => p[d.key] || ts.map(() => null))), false);
            main.redraw(); rate.redraw();
            alignLegend(main); alignLegend(rate);
            drawTable();
        };
        const applyBase = () => {
            if (!basePayload) return;
            winState.active = false; winState.seq++;
            winState.floor = 0; winState.floorSpan = 0;
            setCharts(basePayload);
            say(basePayload);
        };
        const candidateStep = (span, from) => {
            const p = basePayload || {};
            const interval = p.interval || 60;
            const now = p.generated_at || Math.floor(Date.now() / 1000);
            if (from >= now - (p.raw_days || 7) * 86400 && Math.floor(span / interval) <= 3000) return interval;
            if (from >= now - (p.keep_days || 60) * 86400 && Math.floor(span / 300) <= 4500) return 300;
            return 3600;
        };
        function requestWindow(force) {
            clearTimeout(winTimer);
            winTimer = setTimeout(() => fetchWindow(force), 350);
        }
        async function fetchWindow(force) {
            const ext = dataExt();
            if (!ext || !basePayload) return;
            const min = main.scales.x.min, max = main.scales.x.max;
            if (!isFinite(min) || !isFinite(max) || max <= min) return;
            if (min <= ext[0] && max >= ext[1]) { if (winState.active) applyBase(); return; }
            if (winState.active) {
                const d = main.data && main.data[0];
                if (d && d.length > 1 && min <= d[0] && max >= d[d.length - 1]) {
                    applyBase();
                    applyWindow(ext[0], ext[1]);
                    return;
                }
            }
            const span = max - min;
            const pad = span * 0.25;
            const from = Math.max(ext[0], Math.floor(min - pad));
            const to = Math.ceil(Math.min(ext[1] + 3600, max + pad));
            const cand = candidateStep(to - from, from);
            const curStep = winState.active ? winState.step : basePayload.step;
            const covered = winState.active && min >= winState.from && max <= winState.to;
            const floored = covered && winState.floor && cand < winState.floor && (to - from) >= winState.floorSpan;
            if (!force && (cand >= curStep || floored) && (covered || !winState.active)) return;
            const my = ++winState.seq;
            try {
                const r = await fetch(api + 'stats_timeline&' + rangeQuery() + '&from=' + from + '&to=' + to, { credentials: 'same-origin', cache: 'no-store' });
                const j = await r.json();
                if (my !== winState.seq || !r.ok || !j || !j.success || !j.t) return;
                if (!force && winState.active && j.step >= winState.step && covered) {
                    winState.floor = j.step; winState.floorSpan = to - from;
                    return;
                }
                winState.active = true; winState.from = j.from; winState.to = j.to; winState.step = j.step;
                winState.floor = j.step; winState.floorSpan = j.to - j.from;
                setCharts(j);
                updateBrush();
                say(j);
            } catch (e) { }
        }
        const apply = (p, keepZoom) => {
            basePayload = p;
            const ts = p.t || [];
            if (keepZoom && winState.active) {
                ranger.setData([ts, p.seeds || ts.map(() => null)]);
                updateBrush();
                requestWindow(true);
                return;
            }
            winState.active = false; winState.seq++;
            winState.floor = 0; winState.floorSpan = 0;
            payloadRef.current = p;
            put(main, [ts].concat(GAUGES.map(d => p[d.key] || ts.map(() => null))), keepZoom);
            put(rate, [ts].concat(RATES.map(d => p[d.key] || ts.map(() => null))), keepZoom);
            ranger.setData([ts, p.seeds || ts.map(() => null)]);
            // The scale may be set after this task, and requestAnimationFrame never comes in a hidden tab.
            updateBrush();
            setTimeout(updateBrush, 0);
            const none = !ts.length;
            empty.classList.toggle('d-hidden', !none);
            mainHost.classList.toggle('d-hidden', none); rateHost.classList.toggle('d-hidden', none); rateTitle.classList.toggle('d-hidden', none);
            rangerHost.classList.toggle('d-hidden', none);
            if (none) { status.classList.remove('tl-stopped'); status.textContent = t.key('js.timeline.no_data_range'); }
            else say(p);
            alignLegend(main); alignLegend(rate);
            setTimeout(() => { alignLegend(main); alignLegend(rate); }, 0);
        };
        let every = 60;
        const unseen = () => document.hidden || !container.isConnected || container.classList.contains('d-hidden');
        const again = () => {
            clearTimeout(timer);
            if (pending || unseen()) return;
            timer = setTimeout(() => { if (!unseen()) load(false); }, Math.max(0, asked + every * 1000 - Date.now()));
        };
        const load = (force) => {
            if (pending && !force) return;
            clearTimeout(timer);
            const my = ++seq; pending = true; asked = Date.now();
            every = 60;
            status.textContent = t.key('js.common.loading');
            let url = api + 'stats_timeline&' + rangeQuery();
            if (force) url += '&_=' + Date.now();
            fetch(url, { credentials: 'same-origin', cache: 'no-store' })
                .then(r => r.json().then(j => ({ ok: r.ok, j })))
                .then(({ ok, j }) => {
                    if (my !== seq) return;
                    if (!ok || !j || !j.success) { status.textContent = (j && j.error) ? j.error : t.key('js.timeline.unavailable'); return; }
                    apply(j, !force);
                    every = Math.max(60, j.step);
                })
                .catch(() => { if (my === seq) status.textContent = t.key('js.timeline.unavailable_network'); })
                .finally(() => { if (my === seq) { pending = false; again(); } });
        };
        ranges.addEventListener('click', (ev) => {
            const b = ev.target.closest('.tl-range-btn'); if (!b) return;
            range = b.dataset.range;
            customRow.classList.toggle('d-hidden', range !== 'custom');
            rememberRange();
            markRange();
            load(true);
        });
        let customTimer = null;
        slider.addEventListener('input', () => {
            customSpan = CUSTOM_STOPS[+slider.value] || customSpan;
            saySpan();
            if (range !== 'custom') return;
            clearTimeout(customTimer);
            customTimer = setTimeout(() => { rememberRange(); load(true); }, 400);
        });
        document.addEventListener('visibilitychange', again);
        if (typeof ResizeObserver !== 'undefined') {
            let raf = null;
            new ResizeObserver(() => { if (raf) return; raf = requestAnimationFrame(() => { raf = null; const cw = Math.max(MIN_W, container.clientWidth || w); main.setSize({ width: cw, height: mainH }); rate.setSize({ width: cw, height: rateH }); ranger.setSize({ width: cw, height: rangerH }); updateBrush(); alignLegend(main); alignLegend(rate); }); }).observe(container);
        }
        again();
        container.__timeline = { main, reload: () => load(true) };
    }

    function bindCollapse() {
        document.querySelectorAll('[data-tl-collapse]').forEach(btn => {
            const target = document.getElementById(btn.dataset.tlCollapse);
            if (!target) return;
            const key = 'tracker_timeline_collapsed_' + btn.dataset.tlCollapse;
            const label = btn.querySelector('span'), icon = btn.querySelector('i');
            const setState = (collapsed) => {
                target.classList.toggle('d-hidden', collapsed);
                btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
                if (label) label.textContent = collapsed ? t.key('js.timeline.expand') : t.key('js.timeline.collapse');
                if (icon) icon.className = collapsed ? 'bi bi-chevron-down' : 'bi bi-chevron-up';
            };
            let collapsed = false;
            try { collapsed = localStorage.getItem(key) === '1'; } catch (e) {}
            setState(collapsed);
            btn.addEventListener('click', () => { collapsed = !collapsed; try { localStorage.setItem(key, collapsed ? '1' : '0'); } catch (e) {} setState(collapsed); if (!collapsed && target.__timeline) target.__timeline.reload(); });
        });
    }

    function boot() {
        if (typeof uPlot === 'undefined') return;
        bindCollapse();
        document.querySelectorAll('[data-timeline]').forEach(mount);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
