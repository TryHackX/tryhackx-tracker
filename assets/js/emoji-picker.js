(function () {
    'use strict';
    var BASE = (typeof APP_BASE === 'string') ? APP_BASE : '';
    var el = Dom.el;
    const EmojiData = window.EmojiData;
    const { FA_TOKEN, faLabel, prepUnicode, prepFa, prepCatalog, fold } = EmojiData;

    var GROUPS = [
        { id: 'smileys',    icon: 'bi bi-emoji-smile' },
        { id: 'people',     icon: 'bi bi-person' },
        { id: 'animals',    icon: 'bi bi-tree' },
        { id: 'food',       icon: 'bi bi-cup-hot' },
        { id: 'travel',     icon: 'bi bi-car-front' },
        { id: 'activities', icon: 'bi bi-trophy' },
        { id: 'objects',    icon: 'bi bi-lightbulb' },
        { id: 'symbols',    icon: 'bi bi-heart' },
        { id: 'flags',      icon: 'bi bi-flag' },
    ];
    var RECENT_KEY = 'thx_emoji_recent', TONE_KEY = 'thx_emoji_tone', FACAT_KEY = 'thx_emoji_facat', RECENT_MAX = 36, RECENT_LEN = 96;
    var HOLD_MS = 450;
    var FIRST_CELLS = 120, MORE_CELLS = 200, SEARCH_MAX = 300, FA_SEARCH_MAX = 300;

    var DASH = ' ' + String.fromCharCode(0x2014) + ' ';

    function storeGet(key) { try { return window.localStorage.getItem(key); } catch (e) { return null; } }
    function storeSet(key, v) { try { window.localStorage.setItem(key, v); } catch (e) { } }

    var jsonCache = {};
    function fetchJson(url) {
        if (!jsonCache[url]) {
            jsonCache[url] = fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .catch(function () { return null; })
                .then(function (j) { if (!j) delete jsonCache[url]; return j; });
        }
        return jsonCache[url];
    }

    function faGlyph(fa, name, style, icon) {
        var st = fa.styles[style];
        return el('i', { className: (icon ? 'fai ' : 'fae ') + (st ? st.classes : 'fa-solid') + ' fa-' + name, 'aria-hidden': 'true' });
    }

    var emotesPromises = {};
    function emotesLoad(ctx) {
        ctx = ctx || 'shout';
        if (emotesPromises[ctx]) return emotesPromises[ctx];
        var p = emotesPromises[ctx] = getJson('shout_emotes' + (ctx === 'shout' ? '' : '&for=' + encodeURIComponent(ctx))).then(function (j) {
            var rows = j ? (j.emotes || j.rows || j.list) : null;
            if (!Array.isArray(rows)) {
                if (emotesPromises[ctx] === p) delete emotesPromises[ctx];
                return null;
            }
            return rows.filter(function (r) { return r && r.code && r.url; });
        });
        return p;
    }

    function emoteImg(row, cls) {
        return el('img', { className: cls, src: row.url, alt: ':' + row.code + ':',
                           title: row.name || row.code, loading: 'lazy' });
    }

    function mountPicker(opts) {
        var btn = opts.button;
        if (!btn) return null;
        var CONTEXTS = ['shout', 'message', 'description', 'bio', 'list', 'comment'];
        var ctx = CONTEXTS.indexOf(opts.for) >= 0 ? opts.for : 'shout';
        var forQ = ctx === 'shout' ? '' : '&for=' + ctx;
        var pid = /^[a-z][a-z0-9-]{0,48}$/.test(String(opts.id || '')) ? String(opts.id) : 'shout-picker';
        var floating = !opts.host;
        var host = opts.host || (btn.closest && btn.closest('[role="dialog"]')) || document.body;
        var files = opts.files || {};
        var faMode = opts.fa === 'fa' || opts.fa === 'mixed' ? opts.fa : 'off';

        var panel = el('div', { className: 'shout-picker' + (floating ? ' shout-picker-float' : ''), id: pid, hidden: true, role: 'dialog' });
        var searchIn = el('input', { type: 'search', className: 'shout-picker-search', id: pid + '-search',
                                     autocomplete: 'off', spellcheck: 'false', enterkeyhint: 'done', 'aria-controls': pid + '-grid' });
        var clearBtn = el('button', { type: 'button', className: 'shout-picker-clear', id: pid + '-clear', hidden: true },
                          [Dom.glyph('bi-x-lg')]);
        var head = el('div', { className: 'shout-picker-head' },
                      [Dom.glyph('bi-search shout-picker-search-ic'), searchIn, clearBtn]);
        var tabsEl = el('div', { className: 'shout-picker-tabs', role: 'tablist' });
        var catsEl = el('div', { className: 'shout-picker-cats', id: pid + '-cats', role: 'toolbar', hidden: true });
        var gridEl = el('div', { className: 'shout-picker-grid', id: pid + '-grid', role: 'group' });
        var statusEl = el('div', { className: 'shout-picker-status', id: pid + '-status', 'aria-live': 'polite' });
        var varEl = el('div', { className: 'shout-picker-var', id: pid + '-var', role: 'listbox', hidden: true });
        [head, tabsEl, catsEl, gridEl, statusEl, varEl].forEach(function (n) { panel.appendChild(n); });
        var allLink = null;
        if (opts.emotesPage !== undefined ? !!opts.emotesPage && !!opts.emotes : !!opts.emotes) {
            allLink = el('a', { className: 'shout-picker-all', href: BASE + '?action=emotes' });
            panel.appendChild(el('div', { className: 'shout-picker-foot' }, [allLink]));
        }
        host.appendChild(panel);

        function relabel() {
            panel.setAttribute('aria-label', t.key('js.shout.emoji'));
            var sq = fa && fa.scope !== 'faces' ? t.key('js.shout.search_icons') : t.key('js.shout.search');
            searchIn.setAttribute('placeholder', sq);
            searchIn.setAttribute('aria-label', sq);
            catsEl.setAttribute('aria-label', t.key('js.shout.fa_cats'));
            clearBtn.title = t.key('js.common.clear_search');
            clearBtn.setAttribute('aria-label', t.key('js.common.clear_search'));
            if (allLink) allLink.textContent = t.key('js.shout.all_emotes');
            pages.forEach(function (p) { p.label = p.labelOf(); });
            Array.prototype.forEach.call(tabsEl.children, function (b) {
                var p = pageById(b.dataset.g);
                if (p) { b.title = p.label; b.setAttribute('aria-label', p.label); }
            });
        }

        var lang = '', uni = null, fa = null, en = null, enAsked = false, loading = null;
        var emotePlain = [], emoteStick = [], emotesIn = false, emotesFrom = null, emotesWait = false, recentWaitsEm = false;
        var pages = [];
        var current = '', lastPage = '';
        var items = [];
        var job = 0;
        var cat = null, catAsked = null, catFailed = false, faCat = storeGet(FACAT_KEY) || '', recentWaits = false;

        function pageById(id) { return pages.filter(function (p) { return p.id === id; })[0] || null; }
        function toneNow() { var n = Number(storeGet(TONE_KEY)); return n >= 0 && n <= 5 ? Math.floor(n) : 0; }
        function recentGet() {
            var r = [];
            try { r = JSON.parse(storeGet(RECENT_KEY) || '[]'); } catch (e) { r = []; }
            return Array.isArray(r) ? r.filter(function (x) { return typeof x === 'string' && x !== '' && x.length <= RECENT_LEN; }).slice(0, RECENT_MAX) : [];
        }
        function recentAdd(text) {
            var r = recentGet().filter(function (x) { return x !== text; });
            r.unshift(text);
            storeSet(RECENT_KEY, JSON.stringify(r.slice(0, RECENT_MAX)));
        }
        function currentLang() {
            var l = String(document.documentElement.lang || 'en').toLowerCase();
            return files[l] ? l : (files[l.split('-')[0]] ? l.split('-')[0] : 'en');
        }

        function toneLabel(n) { return t.key('js.shout.tone_' + n); }
        function uniItem(row, exact, toneOf) {
            var tn = toneOf !== undefined ? toneOf : (row.t ? toneNow() : 0);
            var text = exact || (tn > 0 && row.t ? row.t[tn - 1] : row.c);
            return { kind: 'u', text: text, row: row, tone: tn, label: row.n + (row.t && tn > 0 ? ', ' + toneLabel(tn) : ''), vars: !!row.t };
        }
        function faItem(face, style) {
            var def = face.v[0];
            var st = style && face.v.indexOf(style) >= 0 ? style : def;
            var stl = fa.styles[st] ? fa.styles[st].label : st;
            return { kind: 'f', face: face, style: st, text: ':fa-' + face.n + (st === def ? '' : '/' + st) + ':',
                     label: face.l + (st === def ? '' : ' (' + stl + ')'), vars: face.v.length > 1 };
        }
        function emoteItem(r, sticker) {
            return { kind: sticker ? 's' : 'e', r: r, code: r.code, text: ':' + r.code + ':', label: ':' + r.code + ':', vars: false };
        }
        function itemForText(text) {
            var m = FA_TOKEN.exec(text);
            if (m) {
                if (!fa) return null;
                var f = fa.byName[m[1]] || (cat && cat.byName[m[1]]) || null;
                if (f) return m[2] && f.v.indexOf(m[2]) < 0 ? null : faItem(f, m[2] || '');
                if (fa.scope === 'faces' || cat) return null;
                var st = m[2] || fa.style;
                if (!fa.styles[st]) return null;
                recentWaits = true;
                return { kind: 'f', face: { n: m[1], l: faLabel(m[1]), v: [st], icon: true }, style: st, text: text, label: faLabel(m[1]), vars: false };
            }
            var e = /^:([a-z0-9_]{2,32}):$/.exec(text);
            if (e) {
                if (!emotesIn) {
                    if (!emotesWait) return null;
                    recentWaitsEm = true;
                    return { kind: 'e', r: null, code: e[1], text: text, label: text, vars: false };
                }
                var r = emotePlain.filter(function (x) { return x.code === e[1]; })[0];
                return r ? emoteItem(r, false) : null;
            }
            var hit = uni ? uni.byChar[text] : null;
            if (hit) return uniItem(hit.row, text, hit.tone);
            return { kind: 'u', text: text, row: null, tone: 0, label: text, vars: false };
        }

        function cellFor(it, k) {
            if (it.kind === 'h') return el('div', { className: 'shout-picker-group', dataset: { k: String(k) } }, it.label);
            var b = document.createElement('button');
            b.type = 'button';
            b.tabIndex = -1;
            b.className = 'shout-picker-cell' + (it.kind === 'f' ? ' shout-picker-fa' : '') + (it.vars ? ' has-var' : '');
            b.setAttribute('data-k', String(k));
            var title = it.label + (it.vars ? DASH + t('js.shout.variants_hint') : '');
            b.title = title;
            b.setAttribute('aria-label', title);
            if (it.kind === 'u') b.textContent = it.text;
            else if (it.kind === 'f') b.appendChild(faGlyph(fa, it.face.n, it.style, it.face.icon));
            else if (it.r) b.appendChild(emoteImg(it.r, it.kind === 's' ? 'shout-picker-sticker' : 'shout-emote'));
            return b;
        }

        function render(list, wide) {
            job++;
            var mine = job, i = 0;
            items = list;
            closeVariants(false);
            gridEl.textContent = '';
            gridEl.scrollTop = 0;
            gridEl.className = 'shout-picker-grid' + (wide ? ' shout-picker-grid-wide' : '');
            function slice(n) {
                var frag = document.createDocumentFragment();
                for (var end = Math.min(list.length, i + n); i < end; i++) frag.appendChild(cellFor(list[i], i));
                gridEl.appendChild(frag);
            }
            slice(FIRST_CELLS);
            var c0 = gridEl.querySelector('.shout-picker-cell');
            if (c0) c0.tabIndex = 0;
            (function more() {
                if (mine !== job || i >= list.length) return;
                requestAnimationFrame(function () { if (mine !== job) return; slice(MORE_CELLS); more(); });
            })();
        }
        function status(text) { statusEl.textContent = text || ''; statusEl.hidden = !text; }

        function show(id) {
            var page = pageById(id);
            if (!page) return;
            current = id;
            lastPage = id;
            Array.prototype.forEach.call(tabsEl.children, function (b) {
                var on = b.dataset.g === id;
                b.classList.toggle('active', on);
                if (on) {
                    var l = b.offsetLeft, r = l + b.offsetWidth;
                    if (l < tabsEl.scrollLeft) tabsEl.scrollLeft = l - 4;
                    else if (r > tabsEl.scrollLeft + tabsEl.clientWidth) tabsEl.scrollLeft = r - tabsEl.clientWidth + 4;
                }
            });
            paintTabs();
            if (page.cats && !cat) {
                catsEl.hidden = true;
                render([], false);
                status(t.key('js.shout.fa_loading'));
                catalogLoad().then(function (c) { if (!c && current === id && !panel.hidden) status(t.key('js.shout.fa_failed')); });
                onMove();
                return;
            }
            catsEl.hidden = !page.cats;
            if (page.cats) drawCats();
            var list = page.fill();
            render(list, page.wide);
            status(page.note ? page.note() : (!list.length && page.empty ? page.empty() : ''));
            onMove();
        }

        function tabFor(page) {
            var b = el('button', { type: 'button', className: 'shout-picker-tab', role: 'tab', title: page.label,
                                   'aria-label': page.label, 'aria-selected': 'false', dataset: { g: page.id } });
            if (page.img) b.appendChild(emoteImg(page.img, 'shout-emote'));
            else if (page.faTab) b.appendChild(faGlyph(fa, page.faTab, fa.byName[page.faTab] ? fa.byName[page.faTab].v[0] : 'solid'));
            else if (page.faIcon) b.appendChild(faGlyph(fa, page.faIcon, 'solid', true));
            else b.appendChild(el('i', { className: page.icon, 'aria-hidden': 'true' }));
            b.addEventListener('click', function () { if (searchIn.value) { searchIn.value = ''; clearBtn.hidden = true; } show(page.id); });
            return b;
        }
        var paintTabs = window.tabRow(tabsEl, '.shout-picker-tab', function (b) { return b.dataset.g === current; }, function (b) { b.click(); });

        function buildPages() {
            pages = [{ id: 'recent', icon: 'bi bi-clock-history', labelOf: function () { return t.key('js.shout.tab_recent'); },
                       fill: function () { return recentGet().map(itemForText).filter(Boolean); },
                       empty: function () { return t.key('js.shout.recent_empty'); } }];
            if (uni) GROUPS.forEach(function (g) {
                if (!uni.groups[g.id] || !uni.groups[g.id].length) return;
                pages.push({ id: g.id, icon: g.icon, labelOf: function () { return t.key('js.shout.tab_' + g.id); },
                             fill: function () { return uni.groups[g.id].map(function (row) { return uniItem(row); }); } });
            });
            if (fa) fa.pages.forEach(function (p) {
                pages.push({ id: p.id, faTab: p.tab, labelOf: function () { return t.key('js.shout.tab_' + String(p.id).replace(/-/g, '_')); },
                             fill: function () { return fa.faces.filter(function (f) { return f.p === p.id; }).map(function (f) { return faItem(f, ''); }); } });
            });
            if (fa && fa.scope === 'all') {
                pages.push({ id: 'fa-all', faIcon: 'icons', cats: true, labelOf: function () { return t.key('js.shout.tab_fa_all'); },
                             fill: catalogItems, note: catalogNote });
            }
            addEmotePages();
            pages.forEach(function (p) { p.label = p.labelOf(); });
            tabsEl.textContent = '';
            pages.forEach(function (p) { tabsEl.appendChild(tabFor(p)); });
            relabel();
        }
        function addEmotePages() {
            if (!emotesIn) return;
            if (emotePlain.length && !pageById('emotes')) {
                pages.push({ id: 'emotes', img: emotePlain[0], labelOf: function () { return t.key('js.shout.tab_emotes'); },
                             fill: function () { return emotePlain.map(function (r) { return emoteItem(r, false); }); } });
            }
            if (emoteStick.length && !pageById('stickers')) {
                pages.push({ id: 'stickers', img: emoteStick[0], wide: true, labelOf: function () { return t.key('js.shout.tab_stickers'); },
                             fill: function () { return emoteStick.map(function (r) { return emoteItem(r, true); }); },
                             note: function () { return t.key(typeof opts.sticker === 'function' ? 'js.shout.sticker_hint' : 'js.shout.sticker_insert_hint'); } });
            }
        }
        function firstPage() {
            if (recentGet().some(function (x) { return !!itemForText(x); })) return 'recent';
            return pages[1] ? pages[1].id : 'recent';
        }

        function emotesWant() {
            if (!opts.emotes) return;
            var p = emotesLoad(ctx);
            if (p === emotesFrom) return;
            emotesFrom = p;
            emotesWait = true;
            p.then(function (rows) {
                if (emotesFrom !== p) return;
                emotesWait = false;
                if (!rows) { emotesFrom = null; emotesArrived(false); return; }
                emotePlain = rows.filter(function (r) { return !r.sticker; });
                emoteStick = opts.stickers ? rows.filter(function (r) { return !!r.sticker; }) : [];
                emotesIn = true;
                emotesArrived(true);
            });
        }
        function emotesArrived(ok) {
            if (ok && pages.length) {
                pages = pages.filter(function (p) { return p.id !== 'emotes' && p.id !== 'stickers'; });
                Array.prototype.slice.call(tabsEl.children).forEach(function (b) {
                    if (b.dataset.g === 'emotes' || b.dataset.g === 'stickers') tabsEl.removeChild(b);
                });
                var before = pages.length;
                addEmotePages();
                pages.slice(before).forEach(function (p) { p.label = p.labelOf(); tabsEl.appendChild(tabFor(p)); });
                paintTabs();
                if (lastPage && !pageById(lastPage)) lastPage = '';
            }
            if (panel.hidden || !pages.length) return;
            if (current === 'search') {
                if (searchIn.value.trim()) runSearch();
            } else if ((current === 'recent' && recentWaitsEm) || current === 'emotes' || current === 'stickers') {
                recentWaitsEm = false;
                var a = document.activeElement, k = a && a !== gridEl && gridEl.contains(a) ? a.getAttribute('data-k') : null;
                show(pageById(current) ? current : firstPage());
                var c = k !== null ? gridEl.querySelector('.shout-picker-cell[data-k="' + k + '"]') : null;
                if (c) c.focus({ preventScroll: true });
            }
            onMove();
        }

        function ensureData() {
            var want = currentLang();
            if (loading && lang === want) return loading;
            lang = want; uni = null; fa = null; en = null; enAsked = false; pages = []; tabsEl.textContent = '';
            var uniUrl = files[want] || files.en || '';
            var faUrl = faMode !== 'off' ? APP_API + 'shout_emoji&v=' + encodeURIComponent(opts.faVer || '') + '&lang=' + encodeURIComponent(want) + forQ : '';
            var mine = loading = Promise.all([
                faMode !== 'fa' && uniUrl ? fetchJson(uniUrl).then(function (j) { if (lang === want) uni = prepUnicode(j); }) : null,
                faUrl ? fetchJson(faUrl).then(function (j) { if (lang === want) fa = prepFa(j); }) : null,
            ]).then(function () {
                if (lang === want && faMode === 'fa' && !fa && uniUrl) return fetchJson(uniUrl).then(function (j) { if (lang === want) uni = prepUnicode(j); });
            }).then(function () {
                if (lang !== want || loading !== mine) return;
                if (!uni && !fa) { loading = null; return; }
                if (cat && (!fa || !fa.catalog || fa.catalog.v !== cat.v)) { cat = null; catAsked = null; }
                buildPages();
            });
            return mine;
        }

        function catalogLoad() {
            if (!fa || !fa.catalog || fa.scope === 'faces') return Promise.resolve(null);
            if (cat) return Promise.resolve(cat);
            if (catAsked) return catAsked;
            var v = fa.catalog.v, url = APP_API + 'shout_emoji&part=catalog&v=' + encodeURIComponent(v) + forQ;
            var p = catAsked = fetchJson(url).then(function (j) {
                if (catAsked !== p) return cat;
                delete jsonCache[url];
                cat = fa && fa.catalog && fa.catalog.v === v ? prepCatalog(j, fa) : null;
                if (!cat) { catAsked = null; return null; }
                catalogArrived();
                return cat;
            });
            return p;
        }
        function catalogArrived() {
            if (panel.hidden) return;
            if (current === 'search') { if (searchIn.value.trim()) runSearch(); }
            else if (current === 'fa-all' || (current === 'recent' && recentWaits)) show(current);
        }
        function catOrder() {
            if (!cat || !fa || !fa.catalog) return [];
            var names = fa.catalog.names, out = [];
            cat.cats.forEach(function (id, i) {
                if (cat.byCat[i].length) out.push({ id: id, i: i, l: names[id] || faLabel(id), n: cat.byCat[i].length, last: id === 'brands' || id === 'other' });
            });
            return out.sort(function (a, b) {
                if (a.last !== b.last) return a.last ? 1 : -1;
                if (a.last) return a.id === 'brands' ? -1 : 1;
                return a.l.localeCompare(b.l, lang || undefined, { sensitivity: 'base' });
            });
        }
        function catNow() {
            var order = catOrder();
            return order.filter(function (c) { return c.id === faCat; })[0] || order[0] || null;
        }
        function catGlyphs(c) {
            var want = fa.catalog.icons[c.id] || [], fb = fa.catalog.fallback;
            var names = want.length && want.every(function (n) { return !!cat.byName[n]; }) ? want
                      : fb && cat.byName[fb] ? [fb]
                      : cat.byCat[c.i][0] ? [cat.byCat[c.i][0].n] : [];
            return names.map(function (n) { return faGlyph(fa, n, cat.byName[n].v[0], true); });
        }
        function drawCats() {
            var now = catNow();
            catsEl.textContent = '';
            catOrder().forEach(function (c) {
                var on = !!now && c.id === now.id;
                var g = catGlyphs(c);
                var b = el('button', { type: 'button', className: 'shout-picker-cat' + (g.length > 1 ? ' shout-picker-cat-run' : g.length ? '' : ' shout-picker-cat-text') + (on ? ' active' : ''),
                                       'aria-pressed': on ? 'true' : 'false', 'aria-label': c.l, tabindex: on ? '0' : '-1',
                                       dataset: { c: c.id, tip: t.key('js.shout.fa_cat_title', { name: c.l, n: c.n }) } }, g.length ? g : c.l);
                b.addEventListener('click', function () { chooseCat(c.id); });
                catsEl.appendChild(b);
            });
            keepChipInView();
        }
        function keepChipInView() {
            var b = catsEl.querySelector('.shout-picker-cat.active');
            if (!b) return;
            var l = b.offsetLeft, r = l + b.offsetWidth;
            if (l < catsEl.scrollLeft) catsEl.scrollLeft = l - 4;
            else if (r > catsEl.scrollLeft + catsEl.clientWidth) catsEl.scrollLeft = r - catsEl.clientWidth + 4;
        }
        function chooseCat(id) {
            if (!cat) return;
            faCat = id;
            storeSet(FACAT_KEY, id);
            if (current !== 'fa-all') { show('fa-all'); return; }
            Array.prototype.forEach.call(catsEl.children, function (b) {
                var on = b.dataset.c === id;
                b.classList.toggle('active', on);
                b.setAttribute('aria-pressed', on ? 'true' : 'false');
                b.tabIndex = on ? 0 : -1;
            });
            keepChipInView();
            render(catalogItems(), false);
            status(catalogNote());
            onMove();
        }
        function catalogItems() {
            var c = catNow();
            if (!c) return [];
            return cat.byCat[c.i].map(function (ic) { return fa.byName[ic.n] ? faItem(fa.byName[ic.n], '') : faItem(ic, ''); });
        }
        function catalogNote() {
            var c = catNow();
            return c ? t.key('js.shout.fa_cat_title', { name: c.l, n: c.n }) : '';
        }

        var searchTimer = 0;
        function hay(s, name, kw) {
            if (s.h === undefined) {
                s.nf = fold(name);
                s.h = ' ' + s.nf + ' ' + fold(String(kw || '').replace(/\|/g, ' ')) + ' ';
            }
            return s;
        }
        function rank(h, nf, q, words) {
            for (var i = 0; i < words.length; i++) if (h.indexOf(' ' + words[i]) < 0) return -1;
            if (nf.indexOf(q) === 0) return 0;
            return (' ' + nf).indexOf(' ' + words[0]) >= 0 ? 1 : 2;
        }
        function runSearch() {
            var raw = searchIn.value.trim();
            var q = fold(raw);
            if (!q) { if (current === 'search') show(lastPage || firstPage()); return; }
            if (!pages.length) return;
            if (uni && lang !== 'en' && files.en && !enAsked) {
                enAsked = true;
                fetchJson(files.en).then(function (j) { en = prepUnicode(j); if (current === 'search' && searchIn.value.trim()) runSearch(); });
            }
            var words = q.split(' '), buckets = [[], [], []], late = [], seen = {};
            if (uni) uni.rows.forEach(function (row) {
                var s = hay(row, row.n, row.k), r = rank(s.h, s.nf, q, words);
                if (r >= 0) { buckets[r].push(uniItem(row)); seen[row.i] = true; }
            });
            if (fa) fa.faces.forEach(function (f) {
                var s = hay(f, f.l, f.k + '|' + f.n), r = rank(s.h, s.nf, q, words);
                if (r >= 0) buckets[r].push(faItem(f, ''));
            });
            emotePlain.forEach(function (r0) {
                var s = hay(r0._s || (r0._s = {}), String(r0.code).replace(/_/g, ' '), String(r0.name || ''));
                var r = rank(s.h, s.nf, q, words);
                if (r >= 0) buckets[r].push(emoteItem(r0, false));
            });
            if (uni && en && en.rows.length === uni.rows.length) en.rows.forEach(function (row) {
                if (seen[row.i]) return;
                var s = hay(row, row.n, row.k);
                if (rank(s.h, s.nf, q, words) >= 0) late.push(uniItem(uni.rows[row.i]));
            });
            var list = buckets[0].concat(buckets[1], buckets[2], late).slice(0, SEARCH_MAX);
            var faList = [], faPending = false;
            if (fa && fa.scope !== 'faces') {
                if (cat) faList = faSearch(q, words, raw);
                else if (!catFailed) {
                    faPending = true;
                    catalogLoad().then(function (c) { if (!c) { catFailed = true; if (current === 'search' && searchIn.value.trim()) runSearch(); } });
                }
            }
            current = 'search';
            catsEl.hidden = true;
            Array.prototype.forEach.call(tabsEl.children, function (b) { b.classList.remove('active'); });
            paintTabs();
            render(faList.length ? list.concat([{ kind: 'h', label: t.key('js.shout.fa_group', { n: faList.length }) }], faList) : list, false);
            status(faList.length ? t.key('js.shout.search_found_fa', { n: list.length, m: faList.length })
                   : list.length ? t.key('js.shout.search_found', { n: list.length })
                   : faPending ? t.key('js.shout.fa_loading') : t.key('js.shout.search_none', { q: raw }));
            onMove();
        }
        function faSearch(q, words, raw) {
            var exact = raw.toLowerCase().replace(/\s+/g, '-'), hitCat = {}, anyCat = false;
            var has = function (h) { for (var i = 0; i < words.length; i++) if (h.indexOf(' ' + words[i]) < 0) return false; return true; };
            cat.cats.forEach(function (id, i) {
                if (has(' ' + fold((fa.catalog.names[id] || '') + ' ' + id) + ' ')) { hitCat[i] = true; anyCat = true; }
            });
            var buckets = [[], [], [], [], []];
            cat.icons.forEach(function (ic) {
                if (fa.byName[ic.n]) return;
                if (ic.h === undefined) {
                    ic.nf = fold(ic.n);
                    ic.lf = fold(ic.l);
                    ic.lh = ' ' + ic.lf + ' ' + ic.nf + ' ';
                    ic.h = ic.lh + fold(ic.w) + ' ';
                }
                var r = ic.n === exact || ic.nf === q ? 0 : ic.lf.indexOf(q) === 0 ? 1 : has(ic.lh) ? 2 : has(ic.h) ? 3
                      : anyCat && ic.c.some(function (ci) { return hitCat[ci]; }) ? 4 : -1;
                if (r >= 0) buckets[r].push(ic);
            });
            var out = [];
            buckets.forEach(function (b, r) {
                if (r > 0 && r < 4) b.sort(function (x, y) { return x.l.length - y.l.length; });
                out = out.concat(b);
            });
            return out.slice(0, FA_SEARCH_MAX).map(function (ic) { return faItem(ic, ''); });
        }
        searchIn.addEventListener('input', function () {
            clearBtn.hidden = searchIn.value === '';
            clearTimeout(searchTimer);
            searchTimer = setTimeout(runSearch, 60);
        });
        clearBtn.addEventListener('click', function () {
            searchIn.value = '';
            clearBtn.hidden = true;
            runSearch();
            searchIn.focus();
        });

        function itemOf(cell) { return cell ? items[Number(cell.getAttribute('data-k'))] || null : null; }
        function cellOf(target) {
            var c = target && target.closest ? target.closest('.shout-picker-cell') : null;
            return c && gridEl.contains(c) ? c : null;
        }
        function pick(it) {
            if (!it) return;
            if (it.kind === 's' && typeof opts.sticker === 'function') { close(); opts.sticker(it.code); return; }
            if (opts.insert(it.text) !== false && it.kind !== 's') recentAdd(it.text);
        }

        var varFor = null, hold = null, suppress = false;
        function variantsOf(it) {
            if (it.kind === 'u' && it.row && it.row.t) {
                var base = it.row;
                return [0, 1, 2, 3, 4, 5].map(function (n) {
                    return { text: n ? base.t[n - 1] : base.c, label: base.n + ', ' + toneLabel(n), tone: n, current: n === it.tone };
                });
            }
            if (it.kind === 'f') {
                return it.face.v.map(function (s) {
                    var f = faItem(it.face, s);
                    return { text: f.text, label: it.face.l + ' (' + (fa.styles[s] ? fa.styles[s].label : s) + ')', face: it.face, style: s, current: s === it.style };
                });
            }
            return [];
        }
        function openVariants(cell) {
            var it = itemOf(cell);
            if (!it || !it.vars) return;
            if (!varEl.hidden && varFor === cell) return;
            closeVariants(false);
            varFor = cell;
            varEl.textContent = '';
            varEl.setAttribute('aria-label', t.key('js.shout.variants', { name: it.kind === 'f' ? it.face.l : it.row.n }));
            variantsOf(it).forEach(function (o, i) {
                var b = el('button', { type: 'button', className: 'shout-picker-vopt' + (o.current ? ' current' : ''), role: 'option',
                                       title: o.label, 'aria-label': o.label, 'aria-selected': o.current ? 'true' : 'false', dataset: { i: String(i) } });
                if (o.face) b.appendChild(faGlyph(fa, o.face.n, o.style, o.face.icon)); else b.textContent = o.text;
                b.addEventListener('click', function () {
                    if (o.tone !== undefined) storeSet(TONE_KEY, String(o.tone));
                    pick({ kind: it.kind, text: o.text });
                    closeVariants(true);
                    if (o.tone !== undefined) retone();
                });
                varEl.appendChild(b);
            });
            varEl.hidden = false;
            cell.setAttribute('aria-expanded', 'true');
            placeVariants(cell);
            var first = varEl.querySelector('.current') || varEl.firstElementChild;
            if (first) first.focus({ preventScroll: true });
        }
        function closeVariants(focusBack) {
            if (varEl.hidden) return;
            varEl.hidden = true;
            varEl.textContent = '';
            if (varFor) {
                varFor.removeAttribute('aria-expanded');
                if (focusBack && gridEl.contains(varFor)) varFor.focus({ preventScroll: true });
            }
            varFor = null;
        }
        function placeVariants(cell) {
            varEl.style.left = '0px'; varEl.style.top = '0px';
            var pr = panel.getBoundingClientRect(), cr = cell.getBoundingClientRect();
            var w = varEl.offsetWidth, h = varEl.offsetHeight;
            var left = cr.left + cr.width / 2 - w / 2 - pr.left - panel.clientLeft;
            left = Math.max(4, Math.min(left, panel.clientWidth - w - 4));
            var top = cr.top - pr.top - panel.clientTop - h - 4;
            if (top < 4) top = cr.bottom - pr.top - panel.clientTop + 4;
            varEl.style.left = Math.round(left) + 'px';
            varEl.style.top = Math.round(top) + 'px';
        }
        function retone() {
            Array.prototype.forEach.call(gridEl.children, function (cell) {
                var it = itemOf(cell);
                if (!it || it.kind !== 'u' || !it.row || !it.row.t || current === 'recent') return;
                var fresh = uniItem(it.row);
                items[Number(cell.getAttribute('data-k'))] = fresh;
                cell.textContent = fresh.text;
                var title = fresh.label + DASH + t('js.shout.variants_hint');
                cell.title = title;
                cell.setAttribute('aria-label', title);
            });
        }
        function cancelHold() { if (hold) { clearTimeout(hold.timer); hold = null; } }

        gridEl.addEventListener('pointerdown', function (e) {
            cancelHold();
            suppress = false;
            var cell = cellOf(e.target);
            if (!cell || !cell.classList.contains('has-var') || (e.pointerType === 'mouse' && e.button !== 0)) return;
            hold = { x: e.clientX, y: e.clientY, timer: setTimeout(function () { hold = null; suppress = true; openVariants(cell); }, HOLD_MS) };
        });
        gridEl.addEventListener('pointermove', function (e) {
            if (hold && (Math.abs(e.clientX - hold.x) > 8 || Math.abs(e.clientY - hold.y) > 8)) cancelHold();
        });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (ev) { gridEl.addEventListener(ev, cancelHold); });
        gridEl.addEventListener('scroll', function () { cancelHold(); closeVariants(false); }, { passive: true });
        gridEl.addEventListener('click', function (e) {
            var cell = cellOf(e.target);
            if (!cell) return;
            if (suppress) { suppress = false; return; }
            pick(itemOf(cell));
        });
        gridEl.addEventListener('contextmenu', function (e) {
            var cell = cellOf(e.target);
            if (!cell || !cell.classList.contains('has-var')) return;
            e.preventDefault();
            cancelHold();
            openVariants(cell);
        });
        gridEl.addEventListener('focusin', function (e) {
            var cell = cellOf(e.target);
            if (!cell) return;
            Array.prototype.forEach.call(gridEl.querySelectorAll('.shout-picker-cell[tabindex="0"]'), function (c) { if (c !== cell) c.tabIndex = -1; });
            cell.tabIndex = 0;
        });

        function cells() { return Array.prototype.slice.call(gridEl.querySelectorAll('.shout-picker-cell')); }

        function focusAbove() {
            var chip = catsEl.hidden ? null : catsEl.querySelector('.shout-picker-cat[tabindex="0"]');
            if (chip) chip.focus({ preventScroll: true }); else searchIn.focus();
        }
        function move(from, dx, dy) {
            var all = cells();
            var i = all.indexOf(from);
            if (i < 0) return;
            if (dx) { all[Math.max(0, Math.min(all.length - 1, i + dx))].focus(); return; }
            var top = from.offsetTop, left = from.offsetLeft, rowTop = null, best = null;
            all.forEach(function (c) {
                var ct = c.offsetTop;
                if (dy > 0 ? ct <= top : ct >= top) return;
                if (rowTop === null || (dy > 0 ? ct < rowTop : ct > rowTop)) { rowTop = ct; best = c; }
                else if (ct === rowTop && Math.abs(c.offsetLeft - left) < Math.abs(best.offsetLeft - left)) best = c;
            });
            if (best) best.focus();
            else if (dy < 0) focusAbove();
        }

        function onKey(e) {
            if (panel.hidden) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                if (!varEl.hidden) { closeVariants(true); return; }
                if (searchIn.value !== '') { searchIn.value = ''; clearBtn.hidden = true; runSearch(); searchIn.focus(); return; }
                close(); btn.focus(); return;
            }
            if (!panel.contains(e.target)) return;
            if (e.target === searchIn) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    var chip = catsEl.hidden ? null : catsEl.querySelector('.shout-picker-cat[tabindex="0"]');
                    var c0 = chip || gridEl.querySelector('.shout-picker-cell');
                    if (c0) c0.focus({ preventScroll: true });
                } else if (e.key === 'Enter' && !e.isComposing) {
                    e.preventDefault();
                    pick(itemOf(gridEl.querySelector('.shout-picker-cell')));
                }
                return;
            }
            if (catsEl.contains(e.target)) {
                var chips = Array.prototype.slice.call(catsEl.children), at0 = chips.indexOf(e.target);
                if (e.key === 'ArrowLeft' || e.key === 'ArrowRight' || e.key === 'Home' || e.key === 'End') {
                    e.preventDefault();
                    var to = e.key === 'Home' ? 0 : e.key === 'End' ? chips.length - 1 : at0 + (e.key === 'ArrowRight' ? 1 : -1);
                    var nb = chips[Math.max(0, Math.min(chips.length - 1, to))];
                    if (nb && nb !== e.target) { chooseCat(nb.dataset.c); nb.focus({ preventScroll: true }); }
                } else if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    var g0 = gridEl.querySelector('.shout-picker-cell');
                    if (g0) g0.focus({ preventScroll: true });
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    searchIn.focus();
                }
                return;
            }
            var d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
            if (varEl.contains(e.target)) {
                if (!d) return;
                e.preventDefault();
                var opts2 = Array.prototype.slice.call(varEl.children), at = opts2.indexOf(e.target);
                var nx = opts2[Math.max(0, Math.min(opts2.length - 1, at + (d[0] || d[1])))];
                if (nx) nx.focus();
                return;
            }
            var cell = cellOf(e.target);
            if (!cell) return;
            if ((e.key === 'Enter' && e.shiftKey) || e.key === 'ContextMenu') {
                e.preventDefault();
                openVariants(cell);
                return;
            }
            if (!d) return;
            e.preventDefault();
            move(cell, d[0], d[1]);
        }
        function onOutside(e) {
            if (!varEl.hidden && !varEl.contains(e.target) && !(varFor && varFor.contains(e.target))) closeVariants(false);
            if (panel.contains(e.target) || btn.contains(e.target)) return;
            if (window.LangSwap.isSwitch(e.target)) return;
            close();
        }

        var EDGE = 8, GAP = 6;
        function place() {
            if (panel.hidden) return;
            if (floating && (!btn.isConnected || !btn.getClientRects().length)) { close(); return; }
            panel.style.left = '0px'; panel.style.top = '0px'; panel.style.width = '';
            var vw = document.documentElement.clientWidth || window.innerWidth;
            var vh = document.documentElement.clientHeight || window.innerHeight;
            var pw = panel.offsetWidth;
            if (pw > vw - 2 * EDGE) { pw = vw - 2 * EDGE; panel.style.width = pw + 'px'; }
            var ph = panel.offsetHeight;
            var b = btn.getBoundingClientRect();
            if (floating && (b.bottom < 0 || b.top > vh || b.right < 0 || b.left > vw)) { close(); return; }
            var left = Math.max(EDGE, Math.min(b.right - pw, vw - EDGE - pw));
            var roomAbove = b.top - GAP - EDGE, roomBelow = vh - b.bottom - GAP - EDGE;
            var above = ph <= roomAbove || roomAbove >= roomBelow;
            var top = above ? b.top - GAP - ph : b.bottom + GAP;
            if (top < EDGE) top = EDGE;
            if (floating) {
                panel.style.left = Math.round(left) + 'px';
                panel.style.top = Math.round(top) + 'px';
            } else {
                var h = host.getBoundingClientRect();
                panel.style.left = Math.round(left - h.left - host.clientLeft) + 'px';
                panel.style.top = Math.round(top - h.top - host.clientTop) + 'px';
            }
            panel.classList.toggle('shout-picker-below', !above);
        }
        function onMove() { if (!panel.hidden) requestAnimationFrame(place); }
        function onScroll(e) {
            var tg = e && e.target;
            if (tg && tg.nodeType === 1 && panel.contains(tg)) return;
            onMove();
        }

        [tabsEl, catsEl].forEach(function (row) {
            row.addEventListener('wheel', function (e) {
                if (row.scrollWidth <= row.clientWidth || Math.abs(e.deltaY) <= Math.abs(e.deltaX)) return;
                row.scrollLeft += e.deltaY;
                e.preventDefault();
            }, { passive: false });
        });

        var viaTouch = false;
        btn.addEventListener('pointerdown', function (e) { viaTouch = e.pointerType === 'touch' || e.pointerType === 'pen'; });

        function open() {
            relabel();
            panel.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
            document.addEventListener('click', onOutside, true);
            document.addEventListener('keydown', onKey, true);
            window.addEventListener('resize', onMove);
            if (floating) window.addEventListener('scroll', onScroll, true);
            var ready = !!pages.length && lang === currentLang();
            if (!ready) { gridEl.textContent = ''; items = []; status(t.key('js.common.loading')); }
            place();
            if (!viaTouch) searchIn.focus({ preventScroll: true });
            catFailed = false;
            var data = ensureData();
            emotesWant();
            data.then(function () {
                if (panel.hidden) return;
                if (!pages.length) { status(t.key('js.shout.emoji_failed')); return; }
                recentWaits = false;
                recentWaitsEm = false;
                if (searchIn.value.trim()) runSearch();
                else show(firstPage());
                if (viaTouch || document.activeElement === document.body) {
                    var first = gridEl.querySelector('.shout-picker-cell');
                    if (first) first.focus({ preventScroll: true });
                }
                onMove();
                if (fa && !cat && (recentWaits || fa.scope === 'all')) {
                    if (recentWaits) catalogLoad();
                    else if (window.requestIdleCallback) window.requestIdleCallback(function () { if (!panel.hidden) catalogLoad(); }, { timeout: 400 });
                    else setTimeout(function () { if (!panel.hidden) catalogLoad(); }, 50);
                }
            });
        }
        function close() {
            if (panel.hidden) return;
            cancelHold();
            closeVariants(false);
            panel.hidden = true;
            btn.setAttribute('aria-expanded', 'false');
            document.removeEventListener('click', onOutside, true);
            document.removeEventListener('keydown', onKey, true);
            window.removeEventListener('resize', onMove);
            if (floating) window.removeEventListener('scroll', onScroll, true);
        }
        function toggle() { if (panel.hidden) open(); else close(); }
        btn.addEventListener('click', toggle);
        function onLangSwap() {
            relabel();
            if (lang === currentLang()) return;
            if (panel.hidden) { gridEl.textContent = ''; items = []; catsEl.textContent = ''; return; }
            var was = current;
            ensureData().then(function () {
                if (panel.hidden || !pages.length) return;
                if (searchIn.value.trim()) runSearch();
                else show(pageById(was) ? was : firstPage());
                onMove();
            });
        }
        document.addEventListener('langswap', onLangSwap);
        function destroy() {
            close();
            btn.removeEventListener('click', toggle);
            document.removeEventListener('langswap', onLangSwap);
            if (panel.parentNode) panel.parentNode.removeChild(panel);
            if (btn.__emojiPicker) delete btn.__emojiPicker;
        }
        relabel();
        return {
            open: open, close: close, panel: panel, button: btn, place: place, destroy: destroy,
            say: function (text) { status(text); },
        };
    }

    var attached = {};

    function isToken(text) {
        return /^:[a-z0-9_]+:$/.test(text) || FA_TOKEN.test(text);
    }

    function insertInto(ta, text, say) {
        var s = ta.selectionStart, e = ta.selectionEnd, held = document.activeElement;
        var before = ta.value.slice(0, s), after = ta.value.slice(e), pad = isToken(text);
        var add = (pad && before !== '' && !/\s$/.test(before) ? ' ' : '') + text + (pad && !/^\s/.test(after) ? ' ' : '');
        if (ta.maxLength > 0 && before.length + add.length + after.length > ta.maxLength) {
            say(t.key('js.shout.err_too_long', { limit: ta.maxLength }));
            return false;
        }
        window.Marks.put(ta, add, s, e, window.matchMedia('(pointer: coarse)').matches);
        if (held && held !== ta && held !== document.body) held.focus({ preventScroll: true });
        return true;
    }

    function attach(o) {
        o = o || {};
        var ta = o.textarea, btn = o.button;
        if (!ta || !btn) return null;
        if (btn.__emojiPicker) return btn.__emojiPicker;
        Object.keys(attached).forEach(function (id) {
            if (!attached[id].button.isConnected) { attached[id].destroy(); delete attached[id]; }
        });
        var d = o.data || btn.dataset || {};
        var pid = String(ta.id || 'emoji') + '-picker';
        if (attached[pid]) { attached[pid].destroy(); delete attached[pid]; }
        var files = {};
        try { files = JSON.parse(d.emojiFiles || '{}') || {}; } catch (err) { files = {}; }
        var handle = null;
        handle = mountPicker({
            button: btn,
            id: pid,
            for: String(d.emojiFor || 'description'),
            insert: function (text) { return insertInto(ta, text, function (words) { handle.say(words); }); },
            sticker: null,
            emotes: d.emotes === '1',
            stickers: d.stickers === '1',
            emotesPage: d.emotesPage === '1',
            files: files,
            fa: d.emojiFa || 'off',
            faVer: d.emojiFaV || '',
        });
        if (!handle) return null;
        btn.__emojiPicker = handle;
        attached[pid] = handle;
        return handle;
    }

    window.EmojiPicker = {
        mount: mountPicker,
        attach: attach,
        insert: insertInto,
        forgetEmotes: function () { emotesPromises = {}; },
        attached: function () { return attached; },
    };
})();
