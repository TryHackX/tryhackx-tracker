(function () {
    'use strict';

    const toolbar = document.getElementById('settings-toolbar');
    const form = document.getElementById('settings-form');
    if (!toolbar || !form) return;

    const input = document.getElementById('settings-search');
    const clearBtn = document.getElementById('settings-search-clear');
    const countEl = document.getElementById('settings-search-count');
    const emptyEl = document.getElementById('settings-empty');
    const emptyQ = document.getElementById('settings-empty-q');
    const groupBar = document.getElementById('settings-groups');
    const saveRow = document.getElementById('settings-save-row');
    const alertRow = document.getElementById('settings-alert');
    const rule = document.getElementById('settings-rule');

    const norm = (s) => (s || '').toLowerCase().replace(/ł/g, 'l').normalize('NFD').replace(/\p{M}/gu, '').replace(/\s+/g, ' ').trim();
    const textOf = (el) => norm(el ? el.textContent : '');
    const show = (el, on) => { if (el) el.classList.toggle('d-hidden', !on); };

    document.querySelectorAll('select[data-zones]').forEach((box) => {
        const now = box.value;
        document.querySelectorAll('#set-site_timezone optgroup').forEach((region) => {
            const copy = region.cloneNode(true);
            copy.querySelectorAll('option').forEach((o) => o.toggleAttribute('selected', o.value === now));
            box.appendChild(copy);
        });
        box.querySelectorAll(':scope > option:not([value=""])').forEach((o) => o.remove());
        box.value = now;
    });

    function bindSizeFields() {
        const UNITS = [1099511627776, 1073741824, 1048576, 1024, 1];
        [...document.querySelectorAll('input[type="hidden"][data-size-max]')].forEach(raw => {
            const [num, unit] = raw.previousElementSibling.children;
            const lo = Number(raw.dataset.sizeMin || 0);
            const hi = Number(raw.dataset.sizeMax || 0);

            const load = () => {
                const v = Math.max(0, Number(raw.value) || 0);
                const u = UNITS.find(x => v !== 0 && v % x === 0) || 1;
                unit.value = String(u);
                num.value = String(v / u);
            };
            const store = () => {
                const u = Number(unit.value) || 1;
                let v = Math.round((Number(num.value) || 0) * u);
                if (hi && v > hi) v = hi;
                if (lo && v < lo && v !== 0) v = lo;
                raw.value = String(v);
                if (Math.round((Number(num.value) || 0) * u) !== v) load();
            };
            load();
            num.addEventListener('input', store);
            const was = document.createElement('small');
            was.className = 'settings-hint d-block';
            num.closest('.settings-size').after(was);
            unit.addEventListener('change', () => {
                const before = Number(raw.value) || 0;
                store();
                was.textContent = Number(raw.value) === before ? '' : t.key('js.settings.size_was', { size: t.bytes(before) });
            });
        });
    }
    bindSizeFields();

    (function () {
        const slot = document.getElementById('tb-lang');
        const src = document.querySelector('.admin-header-actions .admin-lang');
        const header = document.querySelector('.admin-header-actions');
        if (!slot || !src || !header || !('IntersectionObserver' in window)) return;
        slot.appendChild(src.cloneNode(true));
        slot.removeAttribute('aria-hidden');
        document.addEventListener('langswap', () => { slot.replaceChildren(src.cloneNode(true)); });
        new IntersectionObserver((entries) => {
            const headerVisible = entries.some(e => e.isIntersecting);
            slot.classList.toggle('show', !headerVisible);
        }, { root: null, threshold: 0 }).observe(header);
    })();

    document.querySelectorAll('[data-unlock-on-focus]').forEach(el => {
        const unlock = () => el.removeAttribute('readonly');
        el.addEventListener('focus', unlock, { once: true });
        el.addEventListener('pointerdown', unlock, { once: true });
    });

    const FIELDS = 'input:not([type="hidden"]), select, textarea';
    document.querySelectorAll('.settings-section .settings-hint').forEach((hint, i) => {
        let box = hint.parentElement;
        while (box && !box.querySelector(FIELDS)) box = box.parentElement;
        const fields = box ? [...box.querySelectorAll(FIELDS)] : [];
        if (!fields.length || fields.length > 4 || box.matches('form, .settings-section, .row.g-3')) return;
        hint.id = hint.id || 'hint-' + i;
        fields.forEach((f) => f.setAttribute('aria-describedby', [f.getAttribute('aria-describedby'), hint.id].filter(Boolean).join(' ')));
    });

    function makeItem(el) {
        const controls = [...el.querySelectorAll('input, select, textarea')];
        const names = controls.map(c => norm(c.name || c.id || '')).filter(Boolean);
        if (el.dataset.setting) names.push(norm(el.dataset.setting));
        return {
            el, names,
            label: textOf(el.querySelector('label, .form-label, h3')),
            hint: textOf(el).slice(0, 600),
            keywords: '',
            score: 0,
        };
    }

    const sections = [...document.querySelectorAll('.settings-section')].map((el, i) => {
        const anchor = document.createComment('settings-section');
        el.parentNode.insertBefore(anchor, el);
        const cells = [...el.querySelectorAll('.row > div')].map(makeItem);
        const extras = [...el.children]
            .filter(c => c.tagName !== 'H2' && !c.classList.contains('row'))
            .map(makeItem);
        return {
            el, i, anchor,
            items: cells.concat(extras),
            rows: [...el.querySelectorAll('.row')],
            group: el.dataset.group || '',
            title: norm(el.dataset.title || textOf(el.querySelector('h2'))),
            label: (el.dataset.title || textOf(el.querySelector('h2')) || '').trim(),
            groupText: '',
            inForm: anchor.parentNode === form,
        };
    });

    const MODE = 'settings-mode';
    const modeBox = document.getElementById('settings-mode');
    const isBasic = (x) => x.matches('[data-basic]') || !!x.querySelector('[data-basic]');
    sections.forEach((sec) => {
        if (sec.el.matches('[data-basic]')) return;
        let hidden = 0, sub = null, before = [];
        const more = (x, on) => { x.classList.toggle('is-more', !on); if (!on) hidden += x.matches('[data-setting]') ? 1 : x.querySelectorAll('[data-setting]').length; };
        const close = () => { if (sub) more(sub, false); before.forEach((x) => more(x, false)); sub = null; before = []; };
        [...sec.el.children].filter((c) => !c.matches('h2, .settings-where')).forEach((c) => {
            if (c.tagName === 'H3') { close(); sub = c; return; }
            if (!isBasic(c)) { if (c.matches('p, small, .settings-hint') && !c.querySelector('[data-setting]')) before.push(c); else more(c, false); return; }
            [...c.children].forEach((x) => { if (c.classList.contains('row')) more(x, isBasic(x)); });
            sub = null; before = [];
        });
        close();
        if (!hidden) { sec.el.querySelectorAll('.is-more').forEach((x) => x.classList.remove('is-more')); return; }
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-sm btn-outline-secondary settings-rest';
        const bare = !isBasic(sec.el);
        sec.turn = (open) => {
            sec.el.classList.toggle('is-open', open);
            btn.setAttribute('aria-expanded', String(open));
            btn.replaceChildren(t.child(open ? t.key('js.settings.rest_hide') : t.key(bare ? 'js.settings.rest_all' : 'js.settings.rest_show', { n: hidden })));
        };
        btn.addEventListener('click', () => sec.turn(!sec.el.classList.contains('is-open')));
        sec.el.classList.toggle('is-bare', bare);
        sec.el.appendChild(btn);
        sec.turn(false);
    });
    function setMode(mode) {
        document.body.classList.toggle('settings-basic', mode === 'basic');
        modeBox.querySelectorAll('[data-mode]').forEach((b) => {
            b.classList.toggle('active', b.dataset.mode === mode);
            b.setAttribute('aria-pressed', String(b.dataset.mode === mode));
        });
    }
    modeBox.addEventListener('click', (e) => {
        const b = e.target.closest('[data-mode]');
        if (!b) return;
        try { localStorage.setItem(MODE, b.dataset.mode); } catch (x) { /* a private window */ }
        sections.forEach((sec) => { if (sec.turn) sec.turn(false); });
        setMode(b.dataset.mode);
    });
    let kept = null;
    try { kept = localStorage.getItem(MODE); } catch (x) { /* a private window */ }
    setMode(kept === 'all' ? 'all' : 'basic');
    const openFor = (x) => {
        const sec = sections.find((s) => s.el.contains(x));
        if (sec && sec.turn && (x === sec.el || x.closest('.is-more'))) sec.turn(true);
    };

    const apiBase = document.body.dataset.apiBase || 'api.php?endpoint=';
    let lastCat = null;
    const chipTitle = (id) => {
        const b = groupBar && groupBar.querySelector('.settings-group-btn[data-group="' + id + '"]');
        if (!b) return '';
        const c = b.cloneNode(true);
        c.querySelectorAll('.settings-group-count').forEach(x => x.remove());
        return (c.textContent || '').trim();
    };
    function applyCatalogue(cat) {
        if (cat) lastCat = cat;
        const kw = (cat && cat.keywords) || {};
        const groupKw = {};
        ((cat && cat.groups) || []).forEach(g => { groupKw[g.id] = norm((chipTitle(g.id) || g.title) + ' ' + (g.keywords || '')); });
        sections.forEach(sec => {
            sec.groupText = groupKw[sec.group] || '';
            sec.items.forEach(item => { item.keywords = norm(item.names.map(n => kw[n] || '').join(' ')); });
        });
    }
    applyCatalogue(null);
    siteFetch(apiBase + 'admin/settings_catalog', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(r => r.json())
        .then(j => { if (j && j.success) { applyCatalogue(j); if (norm(input.value)) runSearch(); document.dispatchEvent(new CustomEvent('settings:defaults', { detail: j.defaults || {} })); } })
        .catch(() => { });

    const rxSafe = (t) => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    function itemScore(item, tokens) {
        let total = 0;
        for (const t of tokens) {
            let best = 0;
            for (const n of item.names) {
                if (n === t) best = Math.max(best, 130);
                else if (n.indexOf(t) !== -1) best = Math.max(best, 70);
            }
            if (item.label.indexOf(t) === 0) best = Math.max(best, 60);
            else if (new RegExp('\\b' + rxSafe(t)).test(item.label)) best = Math.max(best, 45);
            else if (item.label.indexOf(t) !== -1) best = Math.max(best, 30);
            if (item.keywords.indexOf(t) !== -1) best = Math.max(best, 22);
            if (item.hint.indexOf(t) !== -1) best = Math.max(best, 8);
            if (!best) return 0;
            total += best;
        }
        return total;
    }
    const TITLE_BONUS = 1000;
    const GROUP_BONUS = 1;

    let group = 'all';

    const divider = document.createElement('div');
    divider.className = 'settings-divider d-hidden';
    divider.id = 'settings-divider';

    function groupTitle(id) {
        const btn = groupBar && groupBar.querySelector('.settings-group-btn[data-group="' + id + '"]');
        if (!btn) return id;
        return (btn.textContent || id).replace(/\s*\d+\s*$/, '').trim();
    }

    function breadcrumbFor(sec) {
        let bc = sec.el.querySelector(':scope > .settings-where');
        if (bc) return bc;
        bc = document.createElement('div');
        bc.className = 'settings-where d-hidden';
        const path = document.createElement('span');
        path.className = 'settings-where-path';
        const jump = document.createElement('button');
        jump.type = 'button';
        jump.className = 'btn btn-sm btn-outline-secondary settings-where-jump';
        jump.textContent = t.key('js.settings.show_me_where');
        jump.addEventListener('click', () => {
            input.value = '';
            group = sec.group || 'all';
            document.body.classList.remove('settings-searching');
            applyGroup();
            openFor(sec.el);
            sec.el.scrollIntoView({ block: 'center' });
            sec.el.classList.add('settings-section-hit');
            setTimeout(() => sec.el.classList.remove('settings-section-hit'), 2500);
        });
        bc.appendChild(path);
        bc.appendChild(jump);
        sec.el.insertBefore(bc, sec.el.firstChild);
        return bc;
    }

    function showWhere(sec, on) {
        const bc = breadcrumbFor(sec);
        bc.classList.toggle('d-hidden', !on);
        if (!on) bc.querySelector('.settings-where-path').textContent = '';
        if (on) {
            const chev = document.createElement('i');
            chev.className = 'bi bi-chevron-right settings-where-sep';
            chev.setAttribute('aria-hidden', 'true');
            bc.querySelector('.settings-where-path').replaceChildren(groupTitle(sec.group), chev, sec.label || sec.title);
        }
    }

    function resetSection(sec, visible) {
        sec.items.forEach(it => it.el.classList.remove('d-hidden', 'settings-hit'));
        sec.rows.forEach(r => r.classList.remove('d-hidden'));
        sec.el.classList.remove('settings-section-hit');
        showWhere(sec, false);
        show(sec.el, visible);
    }
    // A Bootstrap row left empty keeps its negative margins and moves what stands beside it.
    function syncRows(sec) {
        sec.rows.forEach(row => {
            const anyVisible = [...row.children].some(c =>
                !c.classList.contains('d-hidden') && c.style.display !== 'none');
            row.classList.toggle('d-hidden', !anyVisible);
        });
    }
    function restoreOrder() {
        sections.forEach(sec => { if (sec.anchor.nextSibling !== sec.el) sec.anchor.parentNode.insertBefore(sec.el, sec.anchor.nextSibling); });
    }
    function syncChrome() {
        const formVisible = sections.some(s => s.inForm && !s.el.classList.contains('d-hidden'));
        show(saveRow, formVisible);
        show(alertRow, formVisible);
        const credVisible = sections.some(s => !s.inForm && !s.el.classList.contains('d-hidden'));
        show(rule, credVisible);
    }

    function applyGroup() {
        restoreOrder();
        show(divider, false);
        groupBar.classList.remove('settings-groups-muted');
        sections.forEach(sec => resetSection(sec, group === 'all' || sec.group === group));
        if (group === 'all') sections.forEach(sec => showWhere(sec, true));
        show(emptyEl, false);
        countEl.textContent = '';
        [...groupBar.querySelectorAll('.settings-group-btn')].forEach(b => {
            const on = b.dataset.group === group;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        syncChrome();
    }

    function runSearch() {
        const q = norm(input.value);
        show(clearBtn, q !== '');
        document.body.classList.toggle('settings-searching', q !== '');
        if (q === '') { applyGroup(); return; }

        const tokens = q.split(' ').filter(Boolean);
        const ranked = [];
        let fields = 0;

        sections.forEach(sec => {
            const titleHit = tokens.every(t => sec.title.indexOf(t) !== -1);
            const groupHit = tokens.every(t => sec.groupText.indexOf(t) !== -1);
            let best = 0, matched = 0;
            sec.items.forEach(item => {
                item.score = itemScore(item, tokens);
                if (item.score > best) best = item.score;
                if (item.score > 0) matched++;
            });
            const score = (titleHit ? TITLE_BONUS : 0) + best + (groupHit ? GROUP_BONUS : 0);
            if (!score) return;
            ranked.push({ sec, score, whole: titleHit || best === 0 });
            if (best > 0) fields += matched;
        });

        ranked.sort((a, b) => (b.score - a.score) || (a.sec.i - b.sec.i));
        const visible = new Set(ranked.map(r => r.sec));
        sections.forEach(sec => resetSection(sec, visible.has(sec)));
        ranked.forEach(({ sec, whole }) => {
            showWhere(sec, true);
            if (whole) { sec.el.classList.add('settings-section-hit'); return; }
            sec.items.forEach(item => {
                const hit = item.score > 0;
                const inHit = !hit && sec.items.some(o => o.score > 0 && o.el !== item.el && o.el.contains(item.el));
                item.el.classList.toggle('d-hidden', !hit && !inHit);
                item.el.classList.toggle('settings-hit', hit);
            });
            syncRows(sec);
        });

        // The sign-in data is a form of its own and never moves into this one.
        const first = sections.find(s => s.inForm);
        if (first) {
            const mark = first.anchor;
            let dividerPlaced = false;
            ranked.forEach(({ sec, score }) => {
                if (!sec.inForm) return;
                if (!dividerPlaced && score <= GROUP_BONUS && ranked.some(r => r.score > GROUP_BONUS)) {
                    divider.textContent = t.key('js.settings.other_sections');
                    show(divider, true);
                    mark.parentNode.insertBefore(divider, mark);
                    dividerPlaced = true;
                }
                mark.parentNode.insertBefore(sec.el, mark);
            });
            if (!dividerPlaced) show(divider, false);
        }

        const groups = new Set(ranked.map(r => r.sec.group));
        countEl.replaceChildren(...(ranked.length
            ? [fields ? t.key(fields === 1 ? 'js.settings.n_setting' : 'js.settings.n_settings', {n: fields}) : '', fields ? ' · ' : '',
               t.key(ranked.length === 1 ? 'js.settings.n_section' : 'js.settings.n_sections', {n: ranked.length}),
               ' ', t.key(groups.size === 1 ? 'js.settings.in_n_group' : 'js.settings.in_n_groups', {n: groups.size})]
            : []));
        emptyQ.textContent = input.value.trim();
        show(emptyEl, ranked.length === 0);
        [...groupBar.querySelectorAll('.settings-group-btn')].forEach(b => {
            b.classList.toggle('active', b.dataset.group === 'all');
            b.setAttribute('aria-pressed', b.dataset.group === 'all' ? 'true' : 'false');
        });
        groupBar.classList.add('settings-groups-muted');
        syncChrome();
    }

    let timer = null;
    input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(runSearch, 120); });
    input.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { input.value = ''; runSearch(); }
    });
    clearBtn.addEventListener('click', () => { input.value = ''; input.focus(); runSearch(); });
    groupBar.addEventListener('click', (e) => {
        const b = e.target.closest('.settings-group-btn');
        if (!b) return;
        group = b.dataset.group || 'all';
        input.value = '';
        document.body.classList.remove('settings-searching');
        show(clearBtn, false);
        applyGroup();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    });
    document.addEventListener('keydown', (e) => {
        const tag = (e.target.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'select' || tag === 'textarea' || e.target.isContentEditable) return;
        if (document.querySelector('.modal.show')) return;
        if (e.key === '/' || ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k')) {
            e.preventDefault();
            input.focus();
            input.select();
        }
    });

    // Chrome drops the sending of a form without a word when a wrong field is hidden, so it is shown first.
    function revealFor(el) {
        const sec = el.closest('.settings-section');
        for (let n = el; n && n !== sec; n = n.parentElement) n.classList.remove('d-hidden', 'captcha-prov-hidden');
        openFor(el);
        if (sec) { sec.classList.remove('d-hidden'); sec.scrollIntoView({ block: 'center' }); }
        syncChrome();
    }
    window.SettingsPage = { reveal: revealFor };
    document.addEventListener('click', (e) => {
        const btn = e.target.closest && e.target.closest('button[type="submit"], input[type="submit"]');
        if (!btn || !btn.form) return;
        if (btn.form.noValidate || btn.hasAttribute('formnovalidate')) return;
        const bad = [...btn.form.elements].find(el => el.willValidate && !el.validity.valid);
        if (!bad) return;
        revealFor(bad);
    }, true);

    const counts = {};
    sections.forEach(s => { counts[s.group] = (counts[s.group] || 0) + 1; });
    [...groupBar.querySelectorAll('[data-count-for]')].forEach(el => {
        const n = counts[el.dataset.countFor] || 0;
        if (n) el.textContent = n;
    });

    function openHash() {
        let id = (location.hash || '').replace('#', '');
        try { id = decodeURIComponent(id); } catch (e) { }
        if (!id) { applyGroup(); return; }
        const target = document.getElementById(id);
        const sec = sections.find(s => s.el.id === id) || (target ? sections.find(s => s.el.contains(target)) : null);
        if (!sec) { applyGroup(); return; }
        group = sec.group;
        input.value = '';
        applyGroup();
        openFor(target || sec.el);
        (target && target !== sec.el && sec.el.contains(target) ? target : sec.el).scrollIntoView({ block: 'start' });
        sec.el.classList.add('settings-section-hit');
        setTimeout(() => sec.el.classList.remove('settings-section-hit'), 2500);
    }
    window.addEventListener('hashchange', openHash);
    openHash();

    document.addEventListener('langswap', () => {
        sections.forEach(sec => {
            sec.title = norm(sec.el.dataset.title || textOf(sec.el.querySelector('h2')));
            sec.label = (sec.el.dataset.title || textOf(sec.el.querySelector('h2')) || '').trim();
            sec.items.forEach(item => {
                item.label = textOf(item.el.querySelector('label, .form-label, h3'));
                item.hint = textOf(item.el).slice(0, 600);
            });
        });
        applyCatalogue(lastCat);
        if (norm(input.value)) runSearch(); else applyGroup();
    });
})();

(function () {
    const mode = document.getElementById('meta-order-mode');
    const wrap = document.getElementById('meta-order-mix');
    if (!mode || !wrap) return;
    const fields = Array.from(document.querySelectorAll('.meta-order-share'));
    const notes = Array.from(document.querySelectorAll('.meta-order-note'));
    const sumEl = document.getElementById('meta-order-sum');
    const conc = document.querySelector('input[name="meta_worker_concurrency"]');

    const val = f => Math.max(0, Math.min(100, parseInt(f.value, 10) || 0));
    const showMix = () => { wrap.style.display = mode.value === 'mix' ? '' : 'none'; };

    function concurrency() {
        const raw = conc ? parseInt(conc.value, 10) : NaN;
        return raw > 0 ? Math.min(64, raw) : 8;
    }

    function paint() {
        const c = concurrency();
        let total = 0;
        fields.forEach(f => { total += val(f); });
        if (sumEl) {
            sumEl.textContent = total === 100 ? t.key('js.settings.adds_up_ok') : t.key('js.settings.adds_up_bad', {n: total});
            sumEl.classList.toggle('text-warning', total !== 100);
        }
        notes.forEach(n => {
            const f = fields.find(x => x.dataset.share === n.dataset.note);
            if (!f) return;
            const p = val(f);
            f.classList.remove('is-thin');
            if (p === 0) {
                n.textContent = f.dataset.share === 'whitelist' ? t.key('js.settings.whitelist_drains_default') : t.key('js.settings.is_off');
                n.classList.remove('text-warning');
                return;
            }
            const perWave = (p * c) / 100;
            if (perWave >= 1) {
                n.textContent = t.key('js.settings.per_wave', {n: t.dec(perWave, perWave >= 10 ? 0 : 1), c: c});
                n.classList.remove('text-warning');
            } else {
                n.textContent = t.key('js.settings.thin_share', {n: Math.round(1 / perWave), c: c});
                n.classList.add('text-warning');
                f.classList.add('is-thin');
            }
        });
    }

    function rebalance(changed) {
        const others = fields.filter(f => f !== changed);
        const want = val(changed), pool = 100 - want;
        const had = others.map(val), have = had.reduce((sum, v) => sum + v, 0);
        const exact = had.map((v, i) => (have ? v * pool / have : i === others.findIndex(f => f.dataset.share !== 'whitelist') ? pool : 0));
        const got = exact.map(Math.floor);
        let rest = pool - got.reduce((sum, v) => sum + v, 0);
        exact.map((v, i) => [v - got[i], i]).sort((a, b) => b[0] - a[0]).forEach(([, i]) => { if (rest > 0) { got[i]++; rest--; } });
        others.forEach((f, i) => { f.value = got[i]; });
        changed.value = want;
        paint();
    }

    fields.forEach(f => {
        f.addEventListener('change', () => rebalance(f));
        f.addEventListener('input', () => {
            const v = parseInt(f.value, 10);
            if (v > 100) f.value = 100;
            if (v < 0) f.value = 0;
            paint();
        });
    });
    if (conc) conc.addEventListener('input', paint);
    mode.addEventListener('change', () => { showMix(); paint(); });
    const reset = document.getElementById('meta-order-reset');
    if (reset) reset.addEventListener('click', () => {
        fields.forEach(f => { f.value = f.dataset.default; });
        paint();
    });
    showMix();
    paint();
})();

(function () {
    const line = document.getElementById('idx-budget-estimate');
    const field = document.querySelector('input[name="index_poll_budget"]');
    if (!line || !field || !line.dataset.needs) return;
    const needs = parseInt(line.dataset.needs, 10) || 0;
    const lo = parseInt(field.min, 10) || 5, hi = parseInt(field.max, 10) || 300;
    function paint() {
        const raw = parseInt(field.value, 10);
        if (!needs || isNaN(raw)) return;
        const budget = Math.max(lo, Math.min(hi, raw));
        const polls = Math.max(1, Math.ceil(needs / budget));
        line.textContent = t.key(polls > 1 ? 'js.settings.poll_estimate_many' : 'js.settings.poll_estimate_one', {
            rate: t.num(Number(line.dataset.rate)), scrape: t.num(Number(line.dataset.scrape)), needs: t.num(needs), budget: budget, polls: polls,
        });
    }
    field.addEventListener('input', paint);
})();
