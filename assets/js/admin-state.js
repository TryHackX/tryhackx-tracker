(function () {
    'use strict';
    const { apiCall, el, poll } = window.AdminCommon;
    const $ = (id) => document.getElementById(id);
    const ICON = { fail: 'bi-x-octagon-fill', warn: 'bi-exclamation-triangle-fill', ok: 'bi-check-circle-fill', off: 'bi-dash-circle' };
    const EVERY = 60000;
    let asked = 0;

    const open = (page, words) => el('a', { className: 'btn btn-sm btn-outline-secondary st-open', href: '?action=' + page }, [words || t.key('js.state.open'), ' ', Dom.glyph('bi-arrow-right')]);

    function head(level, bad, at) {
        $('st-head').dataset.level = level;
        $('st-icon').className = 'bi ' + ICON[level] + ' st-head-icon';
        $('st-word').replaceChildren(t.child(level === 'ok' ? t.key('js.state.all_ok') : t.plural(bad, 'js.state.some_bad')));
        $('st-at').replaceChildren(t.child(t.key('js.state.looked_at', { time: new Date(at * 1000).toLocaleTimeString() })));
        const mark = document.querySelector('[data-state-mark]');
        if (mark) { mark.hidden = level === 'ok'; mark.dataset.stateMark = level; mark.textContent = String(bad); }
    }

    function row(c) {
        return el('li', { className: 'st-check', dataset: { level: c.level, id: c.id } }, [
            Dom.glyph(ICON[c.level] + ' st-mark'),
            el('div', { className: 'st-words' }, [
                el('h3', {}, [c.title, el('span', { className: 'visually-hidden' }, [': ', t.key('js.state.level_' + c.level)])]),
                ...c.text.map((x) => el('p', { text: x })),
            ]),
            c.page && c.level !== 'ok' ? open(c.page) : null,
        ]);
    }

    const number = (id, n) => (n === null ? '–' : id === 'answers' ? t.dec(n, n < 100 ? 2 : 0) + '%' : t.num(n));

    async function load() {
        const mine = ++asked;
        const r = await apiCall('admin/state');
        if (mine !== asked) return;
        if (!r || !r.success) {
            $('st-head').dataset.level = 'warn';
            $('st-icon').className = 'bi bi-plug st-head-icon';
            $('st-word').replaceChildren(t.child((r && r.error) || t.key('js.state.failed')));
            return;
        }
        const order = ['fail', 'warn', 'ok', 'off'];
        const rows = r.checks.map((c, i) => [order.indexOf(c.level) * 100 + i, c]).sort((a, b) => a[0] - b[0]).map((x) => x[1]);
        head(r.level, rows.filter((c) => c.level === 'fail' || c.level === 'warn').length, r.at);
        $('st-checks').replaceChildren(...rows.map(row));
        $('st-waits-card').hidden = !r.waiting.length;
        $('st-waits').replaceChildren(...r.waiting.map((w) => el('li', {}, [el('a', { href: '?action=' + w.page, text: w.text })])));
        $('st-week-card').hidden = !r.week.length;
        $('st-week').replaceChildren(...r.week.map((w) => el('div', {}, [
            el('dt', { text: w.title }),
            el('dd', {}, [el('strong', { text: number(w.id, w.now) }), w.before === null ? null : el('small', {}, t.key('js.state.before', { n: number(w.id, w.before) }))]),
        ])));
    }

    document.addEventListener('DOMContentLoaded', () => {
        load();
        $('st-again').addEventListener('click', load);
        document.addEventListener('langswap', load);
        poll(load, EVERY);
    });
})();
