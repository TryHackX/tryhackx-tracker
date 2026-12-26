(function () {
    'use strict';
    const { el } = window.AdminCommon;
    const { KIB, MIB, num, humanBytes, three } = window.SysctlUnits;

    window.SysctlRows = function (state, { kernel, before, want, typed, pageSize, memTotalBytes }) {
        function shell(meta) {
            const now = el('div', { className: 'sy-now' });
            const ctl = el('div', { className: 'sy-ctl' });
            const row = el('div', { className: 'sy-row' + (meta.unit === 'pages3' ? ' sy-row-wide' : '') }, [
                el('div', { className: 'sy-key' }, [
                    el('div', { className: 'sy-key-label', text: meta.label }),
                    el('code', { className: 'sy-key-name', text: meta.sysctl }),
                    el('div', { className: 'sy-key-what', text: meta.what }),
                ]), now, ctl]);
            return { row, now, ctl, echo: el('div', { className: 'sy-echo' }) };
        }
        const field = (attrs) => el('input', Object.assign({ type: 'number', className: 'form-control form-control-sm bg-dark text-light border-secondary', min: '0', step: 'any' }, attrs));

        function bytesRow(k, meta) {
            const { row, now, ctl, echo } = shell(meta);
            const MUL = { B: 1, KiB: KIB, MiB: MIB };
            state.unit[k] = state.unit[k] || 'KiB';
            const inp = field({ 'aria-label': meta.label });
            inp.classList.add('sy-input');
            const sel = el('select', { className: 'form-select form-select-sm bg-dark text-light border-secondary sy-unit', 'aria-label': meta.label });
            Object.keys(MUL).forEach(u => sel.appendChild(el('option', { value: u, text: u, selected: u === state.unit[k] })));
            const sugg = el('div', { className: 'sy-sugg' });
            ctl.append(el('div', { className: 'sy-input-wrap' }, [inp, sel]), echo, sugg);

            const show = () => { inp.value = String(Math.round((Number(want(k)) / MUL[state.unit[k]]) * 1000) / 1000); };
            const say = () => {
                const cur = Number(kernel(k)), bytes = Number(want(k)), mt = memTotalBytes();
                const parts = [t.key('js.sysctl.bytes_echo', {h: humanBytes(bytes), n: num(bytes)})];
                if (mt > 0) parts.push(t.key('js.sysctl.pct_of_memory', {p: t.dec((bytes / mt) * 100, 2)}));
                if (bytes !== cur && cur > 0) parts.push(bytes > cur ? t.key('js.sysctl.times_in_force', {x: t.dec(bytes / cur, 1)}) : t.key('js.sysctl.lower_than_force'));
                echo.replaceChildren(...parts.flatMap((p, i) => (i ? [' · ', t.child(p)] : [t.child(p)])));
                echo.classList.toggle('sy-echo-warn', mt > 0 && bytes > mt / 8);
            };
            inp.addEventListener('input', () => { typed(k, String(Math.round((parseFloat(inp.value) || 0) * MUL[state.unit[k]]))); say(); });
            sel.addEventListener('change', () => { state.unit[k] = sel.value; show(); });

            return { row, paint(fresh) {
                const cur = Number(kernel(k));
                now.replaceChildren(el('div', { className: 'sy-now-v', text: humanBytes(cur) }), el('div', { className: 'sy-now-raw', text: t.key('js.sysctl.n_bytes', {n: num(cur)}) }));
                if (before(k) !== undefined && String(before(k)) !== String(cur)) {
                    now.appendChild(el('div', { className: 'sy-now-base', text: t.key('js.sysctl.was_before', {v: humanBytes(before(k))}) }));
                }
                const s = (state.suggest || {})[k];
                sugg.replaceChildren(...(s ? [t.child(t.key('js.sysctl.suggested', {v: humanBytes(s.value), why: s.why}))] : []));
                if (fresh || !state.edited.has(k)) show();
                say();
            } };
        }

        function packetsRow(k, meta) {
            const { row, now, ctl, echo } = shell(meta);
            const inp = field({ min: String(meta.min), max: String(meta.max), step: '100', 'aria-label': meta.label });
            inp.classList.add('sy-input');
            ctl.append(el('div', { className: 'sy-input-wrap' }, [inp, el('span', { className: 'sy-unit-static', text: t.key('js.sysctl.packets_per_cpu') })]), echo);
            const cpus = () => Math.max(1, Number((state.status || {}).cpus) || 1);
            const say = () => {
                const v = Number(want(k)), cur = Number(kernel(k));
                echo.replaceChildren(t.child(t.key('js.sysctl.packets_echo', {v: num(v), n: num(v * cpus()), c: cpus()})));
                echo.classList.toggle('sy-echo-warn', v > cur * 4 && cur > 0);
            };
            inp.addEventListener('input', () => { typed(k, String(Math.max(0, parseInt(inp.value, 10) || 0))); say(); });
            return { row, paint(fresh) {
                const cur = Number(kernel(k));
                now.replaceChildren(el('div', { className: 'sy-now-v', text: t.key('js.sysctl.n_packets', {n: num(cur)}) }),
                                    el('div', { className: 'sy-now-raw', text: t.key('js.sysctl.per_cpu_across', {n: num(cur * cpus()), c: cpus()}) }));
                if (fresh || !state.edited.has(k)) inp.value = want(k);
                say();
            } };
        }

        function pagesRow(k, meta) {
            const { row, now, ctl, echo } = shell(meta);
            const inputs = ['min', 'pressure', 'max'].map((lab, i) => {
                const inp = field({ 'aria-label': meta.label + ' — ' + lab });
                inp.addEventListener('input', () => {
                    const pages = three(want(k));
                    pages[i] = Math.round(((parseFloat(inp.value) || 0) * MIB) / pageSize());
                    typed(k, pages.join(' '));
                    say();
                });
                return inp;
            });
            ctl.append(el('div', { className: 'sy-three' }, inputs.map((inp, i) => el('div', { className: 'sy-three-cell' }, [el('span', { className: 'sy-three-label', text: ['min', 'pressure', 'max'][i] }), inp]))),
                       el('span', { className: 'sy-unit-static', text: t.key('js.sysctl.mib_each') }), echo);
            const say = () => {
                const pages = three(want(k)), ps = pageSize(), mt = memTotalBytes();
                const rising = pages[0] < pages[1] && pages[1] < pages[2];
                const words = [t.key('js.sysctl.pages_echo', {
                    p: pages.map(num).join(' / '),
                    h: pages.map(p => humanBytes(p * ps)).join(' / '),
                    s: pages.map(p => (mt > 0 ? t.dec((p * ps / mt) * 100, 1) + '%' : '?')).join(' / ') })];
                const mine = state.edited.has(k);
                if (mine && !rising) words.push(t.key('js.sysctl.must_increase'));
                else if (mine && mt > 0 && pages[0] * ps > mt / 100 && pages[0] > three(kernel(k))[0]) words.push(t.key('js.sysctl.min_too_high'));
                echo.replaceChildren(...words.map(w => t.child(w)));
                echo.classList.toggle('sy-echo-warn', words.length > 1 || (mine && mt > 0 && pages[2] * ps > mt / 4));
            };
            return { row, paint(fresh) {
                const cur = three(kernel(k)), ps = pageSize(), used = Number((state.status || {}).udp_pages_used || 0);
                now.replaceChildren(el('div', { className: 'sy-now-v', text: cur.map(p => humanBytes(p * ps)).join(' / ') }),
                                    el('div', { className: 'sy-now-raw', text: t.key('js.sysctl.pages_of', {n: cur.map(num).join(' / '), ps: num(ps)}) }),
                                    el('div', { className: 'sy-now-base', text: t.key('js.sysctl.udp_using', {n: num(used), h: humanBytes(used * ps)}) }));
                if (fresh || !state.edited.has(k)) inputs.forEach((inp, i) => { inp.value = String(Math.round((three(want(k))[i] * ps / MIB) * 100) / 100); });
                say();
            } };
        }

        return (k, meta) => (meta.unit === 'bytes' ? bytesRow : meta.unit === 'packets' ? packetsRow : pagesRow)(k, meta);
    };
})();
