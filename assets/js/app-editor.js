(function () {
    'use strict';
    const App = window.App;
    const { csrfToken } = App;

    const shutMenu = (m) => {
        m.hidden = true;
        m.classList.remove('rt-menu-up');
        m.style.left = '';
        if (m.previousElementSibling) m.previousElementSibling.setAttribute('aria-expanded', 'false');
    };
    document.addEventListener('click', (e) => document.querySelectorAll('.rt-menu:not([hidden])').forEach((m) => { if (!m.parentElement.parentElement.contains(e.target)) shutMenu(m); }));

    function mountRichtext(id, opts) {
    opts = opts || {};
    const previewFor = opts.previewFor || 'description';
    const measure = typeof opts.measure === 'function' ? opts.measure : null;
    const ta = document.getElementById(id);
    if (!ta || ta.dataset.rtMounted === '1') return;
    ta.dataset.rtMounted = '1';
    const box = document.getElementById(id + '-preview');
    const counter = document.getElementById(id + '-count');
    const help = document.getElementById(id + '-help');
    const syntax = document.getElementById(id + '-syntax');
    const tools = document.getElementById(id + '-tools');
    const editor = ta.closest('.rt-editor') || document;
    const tabs = [...editor.querySelectorAll('.rt-tab')];
    const fmtEl = document.getElementById(id + '-format');
    const csrfOfEditor = () => csrfToken(ta);
    let timer = null;
    let lastShown = null;
    let asked = 0;
    const emojiBtn = document.getElementById(id + '-emoji');
    const picker = emojiBtn && window.EmojiPicker ? window.EmojiPicker.attach({ textarea: ta, button: emojiBtn }) : null;

    const rtGlyph = (cls) => { const i = document.createElement('i'); i.className = cls; i.setAttribute('aria-hidden', 'true'); return i; };
    const MENUS = {
        insert: ['bi-plus-lg', 'js.app.rt_menu_insert', [['magnet', 'bi-magnet', 'js.app.row_magnet'], ['youtube', 'bi-youtube', 'js.app.rt_youtube'],
                                                         ['hide', 'bi-lock', 'js.app.rt_hide']]],
        para: ['bi-text-paragraph', 'js.app.rt_menu_para', [['h1', 'bi-type-h1', 'js.app.rt_h1'], ['h2', 'bi-type-h2', 'js.app.rt_h2'],
                                                            ['h3', 'bi-type-h3', 'js.app.rt_h3'], ['left', 'bi-text-left', 'js.app.rt_left'],
                                                            ['right', 'bi-text-right', 'js.app.rt_right'], ['quote_author', 'bi-quote', 'js.app.rt_quote_author'],
                                                            ['alist', 'bi-list-ol', 'js.app.rt_alist'], ['rlist', 'bi-list-ol', 'js.app.rt_rlist']]],
    };
    const closeMenus = () => { if (tools) tools.querySelectorAll('.rt-menu').forEach(shutMenu); };
    const placeMenu = (menu) => {
        let bounds = { left: 0, top: 0, right: document.documentElement.clientWidth, bottom: window.innerHeight };
        for (let el = menu.parentElement ? menu.parentElement.parentElement : null; el && el !== document.body; el = el.parentElement) {
            if (el.classList.contains('rt-editor')) continue;
            const cs = getComputedStyle(el);
            if (cs.overflowX === 'visible' && cs.overflowY === 'visible') continue;
            const b = el.getBoundingClientRect();
            bounds = { left: Math.max(bounds.left, b.left), top: Math.max(bounds.top, b.top),
                       right: Math.min(bounds.right, b.right), bottom: Math.min(bounds.bottom, b.bottom) };
            break;
        }
        const r = menu.getBoundingClientRect();
        const over = r.right - (bounds.right - 8);
        if (over > 0) menu.style.left = Math.round(Math.max(-over, bounds.left + 8 - r.left)) + 'px';
        const btnH = menu.previousElementSibling ? menu.previousElementSibling.getBoundingClientRect().height : 0;
        if (r.bottom > bounds.bottom - 8 && r.top - btnH - bounds.top > r.height + 8) menu.classList.add('rt-menu-up');
    };
    if (tools && tools.dataset.rtMenus) {
        const group = document.createElement('span');
        group.className = 'rt-tool-group rt-menus';
        tools.dataset.rtMenus.split(/\s+/).forEach(name => {
            const def = MENUS[name];
            if (!def) return;
            const wrap = document.createElement('span');
            wrap.className = 'rt-menu-wrap';
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'rt-menu-btn';
            btn.setAttribute('aria-haspopup', 'true');
            btn.setAttribute('aria-expanded', 'false');
            btn.append(rtGlyph('bi ' + def[0]), ' ', t.key(def[1]), ' ', rtGlyph('bi bi-chevron-down rt-menu-caret'));
            const menu = document.createElement('div');
            menu.className = 'rt-menu';
            menu.setAttribute('role', 'menu');
            menu.hidden = true;
            def[2].forEach(([kind, ic, label]) => {
                const it = document.createElement('button');
                it.type = 'button';
                it.dataset.md = kind;
                it.setAttribute('role', 'menuitem');
                it.append(rtGlyph('bi ' + ic), ' ', t.key(label));
                menu.append(it);
            });
            btn.addEventListener('click', () => {
                const open = menu.hidden;
                closeMenus();
                if (!open) return;
                menu.hidden = false;
                placeMenu(menu);
                btn.setAttribute('aria-expanded', 'true');
                const first = menu.querySelector('[data-md]:not([hidden])');
                if (first) first.focus();
            });
            wrap.append(btn, menu);
            group.append(wrap);
        });
        tools.insertBefore(group, tools.querySelector('.rt-tool-emoji'));
        tools.addEventListener('keydown', (e) => {
            const menu = tools.querySelector('.rt-menu:not([hidden])');
            if (!menu) return;
            const items = [...menu.querySelectorAll('[role="menuitem"]:not([hidden])')], i = items.indexOf(document.activeElement);
            const to = { ArrowDown: i + 1, ArrowUp: i - 1, Home: 0, End: items.length - 1 }[e.key];
            if (e.key !== 'Escape' && to === undefined) return;
            e.preventDefault();
            e.stopPropagation();
            if (to !== undefined) { items[(to + items.length) % items.length].focus(); return; }
            closeMenus();
            menu.previousElementSibling.focus();
        });
    }
    const HINT = {
        markdown: t.key('js.app.hint_markdown'),
        bbcode:   t.key('js.app.hint_bbcode'),
        flarum:   t.key('js.app.hint_flarum'),
    };
    const fmt = () => (fmtEl && (fmtEl.value === 'markdown' || fmtEl.value === 'flarum')) ? fmtEl.value : 'bbcode';
    const looksLikeFlarum = (s) => /\[(?:thxlabels|thxrow|upl-[a-z-]+)\b/i.test(s)
        || (/\[(?:b|i|u|s|center|img|url|code|quote|spoiler|size|color|list)\b[^\]]*\]/i.test(s)
            && /^(?:#{1,6} \S|_{3,}[ \t]*$|-{3,}[ \t]*$|> )/m.test(s));

    function show(which) {
        tabs.forEach(t => { const on = t.dataset.rt === which; t.classList.toggle('active', on); t.setAttribute('aria-pressed', String(on)); });
        ta.hidden = which !== 'write';
        if (tools) tools.hidden = which !== 'write';
        box.hidden = which !== 'preview';
        if (which !== 'write' && picker) picker.close();
        if (which === 'preview') render();
    }

    async function render() {
        const text = ta.value;
        const f = fmt();
        const key = f + String.fromCharCode(31) + text;
        if (lastShown && lastShown.ok && lastShown.key === key) return;
        const mine = ++asked;
        if (!text.trim()) {
            box.textContent = '';
            box.appendChild(Object.assign(document.createElement('p'), {
                className: 'text-muted', textContent: t.key('js.app.nothing_to_preview') }));
            lastShown = { key, ok: true };
            return;
        }
        box.textContent = t.key('js.app.rendering');
        const r = await postJson('richtext_preview', {
            text, format: f, for: previewFor, hash: opts.hash || undefined, csrf_token: csrfOfEditor() });
        if (mine !== asked) return;
        if (!r.success) { box.textContent = siteErrorText(r, 'js.app.render_failed'); lastShown = { key, ok: false }; return; }
        box.innerHTML = r.html;
        lastShown = { key, ok: true };
        if (counter) {
            const bits = [t.key('js.app.count_characters', {used: r.length, limit: r.limit})];
            if (r.images.limit > 0 || r.images.used) bits.push(' · ', t.key('js.app.count_images', {used: r.images.used, limit: r.images.limit}));
            if (r.links.limit > 0 || r.links.used) bits.push(' · ', t.key('js.app.count_links', {used: r.links.used, limit: r.links.limit}));
            counter.replaceChildren(...bits);
            counter.classList.toggle('rt-counter-over', r.limit > 0 && r.length > r.limit);
        }
        if (help) {
            help.textContent = r.problem || r.note || '';
            help.classList.toggle('form-hint-bad', !!(r.problem || r.note));
        }
    }

    function countTyping() {
        if (!counter) return;
        if (measure) {
            const m = measure(ta.value, fmt()) || {}, used = Number(m.used) || 0, limit = Number(m.limit) || 0;
            counter.textContent = t.key('js.app.count_characters', {used, limit});
            counter.classList.toggle('rt-counter-over', limit > 0 && used > limit);
        } else if (ta.maxLength > 0 || Number(ta.dataset.limit) > 0) {
            const limit = ta.maxLength > 0 ? ta.maxLength : Number(ta.dataset.limit);
            counter.textContent = t.key('js.app.count_characters', {used: ta.value.length, limit: limit});
            counter.classList.toggle('rt-counter-over', ta.value.length > limit);
        }
    }

    function syncFormat() {
        if (syntax) syntax.textContent = HINT[fmt()];
        if (tools) {
            const syn = window.Marks.of(fmt());
            tools.querySelectorAll('[data-md]').forEach(b => { b.hidden = !syn[b.dataset.md]; });
            tools.querySelectorAll('.rt-tool-group').forEach(g => {
                const marks = [...g.querySelectorAll('[data-md]')];
                if (marks.length) g.hidden = !marks.some(b => !b.hidden);
            });
        }
        lastShown = null;
        if (measure) countTyping();
        if (!box.hidden) render();
    }

    tabs.forEach(t => t.addEventListener('click', () => show(t.dataset.rt)));
    if (tools) tools.addEventListener('click', (e) => {
        const b = e.target.closest('[data-md]');
        if (!b) return;
        if (b.closest('.rt-menu')) closeMenus();
        window.Marks.mark(ta, fmt(), b.dataset.md);
    });
    ta.addEventListener('keydown', (e) => {
        if (!(e.ctrlKey || e.metaKey) || e.altKey) return;
        const kind = { b: 'bold', i: 'italic', k: 'link' }[e.key.toLowerCase()];
        if (!kind) return;
        e.preventDefault();
        window.Marks.mark(ta, fmt(), kind);
    });
    ta.addEventListener('input', () => {
        clearTimeout(timer);
        countTyping();
        if (!box.hidden) timer = setTimeout(render, 400);
    });
    ta.addEventListener('paste', (e) => {
        if (!fmtEl || fmtEl.tagName !== 'SELECT' || fmtEl.value === 'flarum') return;
        if (![...fmtEl.options].some(o => o.value === 'flarum')) return;
        if (!looksLikeFlarum(e.clipboardData ? e.clipboardData.getData('text/plain') : '')) return;
        fmtEl.value = 'flarum';
        fmtEl.dispatchEvent(new Event('change', { bubbles: true }));
        if (help) {
            help.textContent = t.key('js.app.switched_flarum');
            help.classList.remove('form-hint-bad');
        }
    });
    if (fmtEl && fmtEl.tagName === 'SELECT') fmtEl.addEventListener('change', syncFormat);
    tabs.forEach(t => t.setAttribute('aria-pressed', String(t.classList.contains('active'))));
    syncFormat();
    countTyping();
    if (window.ImagesEditor) window.ImagesEditor.attach({ id, textarea: ta, format: fmt });
    if (opts.images && tools && !document.getElementById(id + '-images') && window.ImagesEditor) {
        window.ImagesEditor.mini({ textarea: ta, place: opts.images, format: fmt, host: tools });
    }
    }

    mountRichtext('wl-desc');
    window.RichText = { mount: mountRichtext };

    // Chrome matches :focus-visible on a select after a click of the mouse as well.
    const RT_FMT = 'select.rt-format';
    document.addEventListener('pointerdown', (e) => {
        const sel = e.target && e.target.closest ? e.target.closest(RT_FMT) : null;
        if (sel) sel.classList.add('rt-pointer');
    }, true);
    document.addEventListener('keydown', () => {
        document.querySelectorAll(RT_FMT + '.rt-pointer').forEach((s) => s.classList.remove('rt-pointer'));
    }, true);
    document.addEventListener('change', (e) => {
        const sel = e.target;
        if (sel && sel.matches && sel.matches(RT_FMT + '.rt-pointer')) sel.blur();
    }, true);
})();
