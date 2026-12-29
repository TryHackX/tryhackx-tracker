(function () {
    'use strict';

    var LINKS = 'a.lang-opt, a.admin-lang-opt';
    var PLACE_KEY = 'thx_lang_place';
    var PLACE_MAX_AGE = 15000;
    var SWAP_DEADLINE = 4000;
    var SETTLE_MS = 2500;

    function describe(el) {
        var steps = [], node = el, guard = 0;
        while (node && node.nodeType === 1 && node !== document.body && node.parentNode && guard++ < 60) {
            if (node.id) return { id: node.id, steps: steps };
            var i = 0;
            for (var c = node.parentNode.firstElementChild; c && c !== node; c = c.nextElementSibling) {
                if (c.tagName === node.tagName) i++;
            }
            steps.unshift(node.tagName + ':' + i);
            node = node.parentNode;
        }
        return { id: null, steps: steps };
    }

    function resolve(desc) {
        var node = desc.id ? document.getElementById(desc.id) : document.body;
        if (!node) return null;
        for (var s = 0; s < desc.steps.length; s++) {
            var bits = desc.steps[s].split(':'), tag = bits[0], want = parseInt(bits[1], 10), i = 0, found = null;
            for (var c = node.firstElementChild; c; c = c.nextElementSibling) {
                if (c.tagName === tag) { if (i === want) { found = c; break; } i++; }
            }
            if (!found) return null;
            node = found;
        }
        return node;
    }

    function pinned(el) {
        for (var n = el, guard = 0; n && n !== document.body && guard++ < 12; n = n.parentElement) {
            var pos = getComputedStyle(n).position;
            if (pos === 'fixed' || pos === 'sticky') return true;
        }
        return false;
    }

    function anchorAtTop() {
        var short = [];
        var cands = document.querySelectorAll(
            '[id], h1, h2, h3, h4, h5, h6, .settings-section, .row > div, .card, section, article, tr, p, li');
        for (var i = 0; i < cands.length; i++) {
            var el = cands[i], r = el.getBoundingClientRect();
            if (!r.height || !r.width) continue;
            if (r.bottom < 0 || r.top > window.innerHeight) continue;
            var d = Math.abs(r.top);
            if (short.length === 8 && d >= short[7].d) continue;
            var at = 0;
            while (at < short.length && short[at].d <= d) at++;
            short.splice(at, 0, { el: el, d: d });
            if (short.length > 8) short.pop();
        }
        for (i = 0; i < short.length; i++) if (!pinned(short[i].el)) return short[i].el;
        return null;
    }

    function bareUrl(href) {
        try {
            var u = new URL(href, location.href);
            u.searchParams.delete('lang');
            var q = u.searchParams.toString();
            return u.pathname + (q ? '?' + q : '');
        } catch (e) { return href; }
    }

    function capturePlace() {
        var el = anchorAtTop();
        var search = document.getElementById('settings-search');
        var group = document.querySelector('.settings-group-btn.active');
        return {
            path: bareUrl(location.href),
            y: window.scrollY,
            at: Date.now(),
            anchor: el ? describe(el) : null,
            top: el ? el.getBoundingClientRect().top : 0,
            search: search ? search.value : '',
            group: group ? group.dataset.group : '',
        };
    }

    function jump(method, top) {
        try {
            window[method]({ top: top, left: 0, behavior: 'instant' });
            return;
        } catch (e) { }
        var root = document.documentElement, was = root.style.scrollBehavior;
        root.style.scrollBehavior = 'auto';
        window[method](0, top);
        root.style.scrollBehavior = was;
    }

    function restorePlace(place, settleMs) {
        var settle = settleMs || SETTLE_MS;
        var deadline = Date.now() + settle;
        var done = false;
        var ro = null;
        var timers = [];

        var stop = function () {
            if (done) return;
            done = true;
            if (ro) { ro.disconnect(); ro = null; }
            timers.forEach(clearTimeout);
            ['wheel', 'touchstart', 'pointerdown', 'keydown'].forEach(function (ev) {
                window.removeEventListener(ev, stop, true);
            });
        };
        ['wheel', 'touchstart', 'pointerdown', 'keydown'].forEach(function (ev) {
            window.addEventListener(ev, stop, true);
        });

        var apply = function () {
            if (done) return;
            if (place.anchor) {
                var el = resolve(place.anchor);
                if (el) {
                    var delta = el.getBoundingClientRect().top - place.top;
                    if (Math.abs(delta) > 0.5) jump('scrollBy', delta);
                    return;
                }
            }
            jump('scrollTo', place.y || 0);
        };
        apply();
        if (window.ResizeObserver) {
            ro = new ResizeObserver(function () {
                if (Date.now() > deadline) { stop(); return; }
                apply();
            });
            ro.observe(document.body);
        }
        [60, 200, 500, 900, 1600, 2400].forEach(function (ms) {
            if (ms > settle) return;
            timers.push(setTimeout(function () { if (Date.now() <= deadline + 200) apply(); }, ms));
        });
        timers.push(setTimeout(stop, settle + 300));
    }

    function restoreViewState(place) {
        var search = document.getElementById('settings-search');
        if (search && place.search && search.value !== place.search) {
            search.removeAttribute('readonly');
            search.value = place.search;
            search.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (place.group && place.group !== 'all') {
            var b = document.querySelector('.settings-group-btn[data-group="' + place.group + '"]');
            if (b && !b.classList.contains('active')) b.click();
        }
    }

    function currentHrefFor(a) {
        var code = (a.getAttribute('hreflang') || '').toLowerCase();
        if (!code) return a.href;
        try {
            var u = new URL(location.href);
            u.searchParams.set('lang', code);
            return u.href;
        } catch (e) { return a.href; }
    }

    function refreshSwitcherHref(a) {
        if (!a) return;
        var href = currentHrefFor(a);
        if (href !== a.href) a.href = href;
    }
    ['pointerdown', 'auxclick', 'contextmenu', 'keydown'].forEach(function (ev) {
        document.addEventListener(ev, function (e) {
            refreshSwitcherHref(e.target && e.target.closest ? e.target.closest(LINKS) : null);
        }, true);
    });
    document.addEventListener('click', function (e) {
        var a = e.target.closest ? e.target.closest(LINKS) : null;
        if (!a) return;
        refreshSwitcherHref(a);
        try { sessionStorage.setItem(PLACE_KEY, JSON.stringify(capturePlace())); }
        catch (err) { }
    }, true);

    function onReady(fn) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
        else fn();
    }

    onReady(function () {
        var place = null;
        try { place = JSON.parse(sessionStorage.getItem(PLACE_KEY) || 'null'); sessionStorage.removeItem(PLACE_KEY); }
        catch (err) { place = null; }
        if (!place || Date.now() - (place.at || 0) > PLACE_MAX_AGE) return;
        if (place.path !== bareUrl(location.href)) return;
        restoreViewState(place);
        restorePlace(place);
    });

    var ATTRS = ['title', 'placeholder', 'aria-label', 'alt', 'data-title', 'data-tip', 'label', 'aria-description',
                 'aria-roledescription', 'aria-valuetext', 'aria-placeholder', 'data-label', 'data-empty-text',
                 'data-tooltip', 'data-snd-label', 'data-ok-text', 'data-s', 'data-name', 'data-cats', 'data-catalog', 'data-favs'];
    var OPAQUE = { SCRIPT: 1, STYLE: 1, NOSCRIPT: 1, TEXTAREA: 1, SVG: 1, CANVAS: 1 };
    var BUTTONISH = { submit: 1, button: 1, reset: 1 };

    var marked = false;
    var serverEl = new WeakSet(), serverText = new WeakMap(), serverAttr = new WeakMap(), serverId = new WeakMap();
    var serverButtons = [], buttonHtml = new WeakMap(), counterpart = new WeakMap(), lent = [], watcher = null;
    function noteButton(el) {
        if (el.tagName !== 'BUTTON') return;
        if (!buttonHtml.has(el)) serverButtons.push(el);
        buttonHtml.set(el, el.innerHTML);
    }
    function wholeServer(node) {
        for (var c = node.firstChild; c; c = c.nextSibling) {
            if (c.nodeType === 3) { if (c.nodeValue.trim() !== '' && serverText.get(c) !== c.nodeValue) return false; continue; }
            if (c.nodeType !== 1) continue;
            if (!serverEl.has(c) || (!OPAQUE[c.tagName] && !wholeServer(c))) return false;
        }
        return true;
    }
    function regainButtons() {
        serverButtons.forEach(function (b) {
            var html = buttonHtml.get(b);
            if (html === undefined || b.innerHTML !== html || wholeServer(b)) return;
            markTree(b);
        });
    }
    function rememberButtons() {
        serverButtons = serverButtons.filter(function (b) { return b.isConnected; });
        lent = [];
        serverButtons.forEach(function (b) {
            if (wholeServer(b)) { buttonHtml.set(b, b.innerHTML); counterpart.delete(b); }
            else if (counterpart.has(b)) lent.push(b);
        });
        if (watcher) watcher.disconnect();
        watcher = null;
        if (!lent.length || !window.MutationObserver) return;
        watcher = new MutationObserver(giveBack);
        lent.forEach(function (b) { watcher.observe(b, { childList: true, subtree: true, characterData: true, attributes: true }); });
    }
    function giveBack() {
        lent = lent.filter(function (b) {
            if (!b.isConnected) return false;
            if (b.innerHTML !== buttonHtml.get(b)) return true;
            var out = [], fresh = counterpart.get(b);
            counterpart.delete(b);
            markTree(b);
            try { planNode(b, fresh, out, 0); } catch (e) { out = []; }
            applyPlan(out);
            buttonHtml.set(b, b.innerHTML);
            return false;
        });
        if (!lent.length && watcher) { watcher.disconnect(); watcher = null; }
    }
    function attrsOf(el) {
        var o = null;
        for (var i = 0; i < ATTRS.length; i++) {
            var v = el.getAttribute(ATTRS[i]);
            if (v !== null) (o || (o = {}))[ATTRS[i]] = v;
        }
        if (el.tagName === 'A' && el.hasAttribute('href')) (o || (o = {})).href = el.getAttribute('href');
        if (el.tagName === 'INPUT' && BUTTONISH[(el.getAttribute('type') || '').toLowerCase()] && el.hasAttribute('value')) (o || (o = {})).value = el.getAttribute('value');
        return o;
    }
    function markTree(node) {
        for (var c = node.firstChild; c; c = c.nextSibling) {
            if (c.nodeType === 3) { serverText.set(c, c.nodeValue); continue; }
            if (c.nodeType !== 1) continue;
            serverEl.add(c);
            if (c.id) serverId.set(c, c.id);
            var a = attrsOf(c);
            if (a) serverAttr.set(c, a);
            if (c.tagName === 'TEMPLATE' && c.content) markTree(c.content);
            else if (!OPAQUE[c.tagName]) { markTree(c); if (c.isConnected) noteButton(c); }
        }
    }
    function mark() {
        if (marked || !document.body) return;
        markTree(document.body);
        marked = true;
    }
    var adopted = [];
    function markNode(n) {
        if (n.nodeType === 3) { serverText.set(n, n.nodeValue); return; }
        if (n.nodeType !== 1) return;
        serverEl.add(n);
        if (n.id) serverId.set(n, n.id);
        var a = attrsOf(n);
        if (a) serverAttr.set(n, a);
        if (!OPAQUE[n.tagName]) markTree(n);
    }
    function adopt(nodes, templateId) {
        nodes = Array.prototype.slice.call(nodes || []).filter(function (n) { return meaningful(n); });
        if (!nodes.length || !templateId) return;
        nodes.forEach(markNode);
        adopted = adopted.filter(function (a) { return a.nodes.some(function (n) { return n.isConnected; }); });
        adopted.push({ nodes: nodes, id: templateId });
    }
    function isSwitch(el) { return !!(el && el.closest && el.closest(LINKS)); }
    window.LangSwap = { mark: mark, adopt: adopt, isSwitch: isSwitch };
    onReady(mark);
    function idOf(el) { return marked ? serverId.get(el) || '' : el.id; }
    function isServer(n) { return !marked || (n.nodeType === 3 ? serverText.has(n) : serverEl.has(n)); }
    function stillServer(el, name, value) {
        if (!marked) return true;
        var a = serverAttr.get(el);
        return !!a && a[name] === value;
    }

    function swapEnabled() {
        return !!t.swap && document.querySelectorAll(LINKS).length > 1;
    }

    function meaningful(n) {
        return n.nodeType === 1 || (n.nodeType === 3 && n.nodeValue.trim() !== '');
    }

    function sigOf(n) {
        if (n.nodeType !== 1) return 'T';
        var name = n.getAttribute('name');
        return n.tagName + (name ? '@' + name : '');
    }

    function alignByOrder(a, b) {
        var n = a.length, m = b.length, i, j, pairs = [];
        if (!n || !m) return pairs;
        var sa = new Array(n), sb = new Array(m);
        for (i = 0; i < n; i++) sa[i] = sigOf(a[i]);
        for (j = 0; j < m; j++) sb[j] = sigOf(b[j]);
        if (n * m > 40000) {
            var cursor = 0;
            for (i = 0; i < n; i++) {
                for (j = cursor; j < m; j++) if (sa[i] === sb[j]) { pairs.push([i, j]); cursor = j + 1; break; }
            }
            return pairs;
        }
        var dp = new Array(n + 1);
        for (i = 0; i <= n; i++) dp[i] = new Int32Array(m + 1);
        for (i = n - 1; i >= 0; i--) {
            for (j = m - 1; j >= 0; j--) {
                dp[i][j] = sa[i] === sb[j] ? dp[i + 1][j + 1] + 1
                                           : (dp[i + 1][j] >= dp[i][j + 1] ? dp[i + 1][j] : dp[i][j + 1]);
            }
        }
        i = 0; j = 0;
        while (i < n && j < m) {
            if (sa[i] === sb[j]) { pairs.push([i, j]); i++; j++; }
            else if (dp[i + 1][j] >= dp[i][j + 1]) i++;
            else j++;
        }
        return pairs;
    }

    function planNode(live, fresh, out, depth) {
        if (depth > 60) throw new Error('too deep');
        if (live.nodeType === 3) {
            if (live.nodeValue !== fresh.nodeValue && (!marked || serverText.get(live) === live.nodeValue)) out.push({ text: live, v: fresh.nodeValue });
            return;
        }
        if (live.nodeType !== 1) return;
        if (live.tagName !== fresh.tagName) throw new Error('tag mismatch');
        if (live.hasAttribute('data-lang-keep')) return;
        if (marked && live.tagName === 'BUTTON' && buttonHtml.has(live) && !wholeServer(live)) counterpart.set(live, fresh);

        for (var i = 0; i < ATTRS.length; i++) {
            var a = ATTRS[i];
            var lv = live.getAttribute(a), fv = fresh.getAttribute(a);
            if (lv !== null && fv !== null && lv !== fv && stillServer(live, a, lv)) out.push({ el: live, attr: a, v: fv });
        }
        if (live.tagName === 'INPUT' && BUTTONISH[(live.getAttribute('type') || '').toLowerCase()]) {
            var bl = live.getAttribute('value'), bf = fresh.getAttribute('value');
            if (bl !== null && bf !== null && bl !== bf && stillServer(live, 'value', bl)) out.push({ el: live, attr: 'value', v: bf });
        }
        if (live.tagName === 'A') {
            var hl = live.getAttribute('href'), hf = fresh.getAttribute('href');
            if (hl !== null && hf !== null && hl !== hf && stillServer(live, 'href', hl)) out.push({ el: live, attr: 'href', v: hf });
        }
        if (live.tagName === 'TEMPLATE') {
            if (live.content && fresh.content) planChildren(live.content, fresh.content, out, depth);
            return;
        }
        if (OPAQUE[live.tagName]) return;
        if (planPhrase(live, fresh, out)) return;

        planChildren(live, fresh, out, depth);
    }

    var INLINE = { CODE: 1, B: 1, I: 1, EM: 1, STRONG: 1, SMALL: 1, KBD: 1, MARK: 1, SUP: 1, SUB: 1, BR: 1, SPAN: 1, A: 1, ABBR: 1,
                   U: 1, S: 1, Q: 1, CITE: 1, DFN: 1, VAR: 1, SAMP: 1, TIME: 1 };
    function phraseOnly(el, live) {
        for (var c = el.firstChild; c; c = c.nextSibling) {
            if (c.nodeType === 3) { if (live && marked && serverText.get(c) !== c.nodeValue) return false; continue; }
            if (c.nodeType !== 1) continue;
            if (!INLINE[c.tagName] || (live ? idOf(c) : c.id) || (live && marked && !serverEl.has(c)) || !phraseOnly(c, live)) return false;
        }
        return true;
    }
    function shapeOf(el) {
        var s = [];
        for (var c = el.firstChild; c; c = c.nextSibling) if (meaningful(c)) s.push(c.nodeType === 3 ? 'T' : c.tagName);
        return s.join(',');
    }
    function planPhrase(live, fresh, out) {
        if (!live.firstChild || shapeOf(live) === shapeOf(fresh)) return false;
        if (!phraseOnly(live, true) || !phraseOnly(fresh, false)) return false;
        if (live.textContent.replace(/\s+/g, ' ').trim() === fresh.textContent.replace(/\s+/g, ' ').trim()) return false;
        out.push({ phrase: live, from: fresh });
        return true;
    }

    function planChildren(live, fresh, out, depth) {
        var lk = [], fk = [], n;
        for (n = live.firstChild; n; n = n.nextSibling) if (meaningful(n) && isServer(n)) lk.push(n);
        for (n = fresh.firstChild; n; n = n.nextSibling) if (meaningful(n)) fk.push(n);
        planList(lk, fk, out, depth);
    }

    function planList(lk, fk, out, depth) {
        var k;
        var byId = {}, met = {}, liveRest = [], freshRest = [];
        for (k = 0; k < fk.length; k++) {
            if (fk[k].nodeType === 1 && fk[k].id) byId[fk[k].id] = fk[k];
            else freshRest.push(fk[k]);
        }
        for (k = 0; k < lk.length; k++) {
            var id = lk[k].nodeType === 1 ? idOf(lk[k]) : '';
            if (!id) { liveRest.push(lk[k]); continue; }
            if (Object.prototype.hasOwnProperty.call(byId, id)) { met[id] = true; planNode(lk[k], byId[id], out, depth + 1); }
        }
        if (marked) Object.keys(byId).forEach(function (id) {
            if (met[id] || !byId[id].isConnected) return;
            var moved = document.getElementById(id);
            if (moved && serverEl.has(moved) && moved.tagName === byId[id].tagName && !moved.closest('[data-lang-keep]')) planNode(moved, byId[id], out, depth + 1);
        });
        var pairs = alignByOrder(liveRest, freshRest);
        for (k = 0; k < pairs.length; k++) planNode(liveRest[pairs[k][0]], freshRest[pairs[k][1]], out, depth + 1);
    }

    function applyPlan(out) {
        for (var i = 0; i < out.length; i++) {
            var c = out[i];
            if (c.phrase) {
                var kids = [];
                for (var f = c.from.firstChild; f; f = f.nextSibling) kids.push(document.importNode(f, true));
                while (c.phrase.firstChild) c.phrase.removeChild(c.phrase.firstChild);
                kids.forEach(function (k) { c.phrase.appendChild(k); });
                if (marked) markTree(c.phrase);
                continue;
            }
            if (c.text) {
                c.text.nodeValue = c.v;
                if (marked) serverText.set(c.text, c.v);
            } else {
                c.el.setAttribute(c.attr, c.v);
                var sa = marked ? serverAttr.get(c.el) : null;
                if (sa) sa[c.attr] = c.v;
            }
        }
    }

    function markActive(code) {
        var all = document.querySelectorAll(LINKS);
        for (var i = 0; i < all.length; i++) {
            var on = (all[i].getAttribute('hreflang') || '').toLowerCase() === code;
            all[i].classList.toggle('active', on);
            if (on) all[i].setAttribute('aria-current', 'true');
            else all[i].removeAttribute('aria-current');
        }
    }

    var busy = false;

    function unsaved() {
        return !!(window.Drafts && window.Drafts.unsent(document.body).length) || !!(window.SettingsSave && window.SettingsSave.unsaved());
    }

    function dictReady(meta) {
        if (meta.strings || !meta.id || (window.I18N_DICT && window.I18N_DICT[meta.id])) return Promise.resolve();
        if (!meta.src) return Promise.reject(new Error('no dictionary'));
        return new Promise(function (ok, no) {
            var s = document.createElement('script'), done = false;
            var finish = function (good) {
                if (done) return;
                done = true;
                clearTimeout(late);
                if (good && window.I18N_DICT && window.I18N_DICT[meta.id]) ok(); else no(new Error('no dictionary'));
            };
            var late = setTimeout(function () { finish(false); }, SWAP_DEADLINE);
            s.addEventListener('load', function () { finish(true); });
            s.addEventListener('error', function () { finish(false); });
            s.src = meta.src;
            document.head.appendChild(s);
        });
    }

    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var a = e.target.closest ? e.target.closest(LINKS) : null;
        if (!a || !a.href) return;
        if (!swapEnabled()) return;
        var code = (a.getAttribute('hreflang') || '').toLowerCase();
        if (!code) return;
        e.preventDefault();
        if (code === t.lang || busy) return;
        busy = true;

        var href = currentHrefFor(a);
        var place = capturePlace();
        var group = a.closest('[role="group"]');
        document.documentElement.setAttribute('data-lang-swapping', '');
        a.setAttribute('data-wait', '');
        if (group) group.setAttribute('aria-busy', 'true');
        var idle = function () {
            document.documentElement.removeAttribute('data-lang-swapping');
            a.removeAttribute('data-wait');
            if (group) group.removeAttribute('aria-busy');
        };

        var ctrl = window.AbortController ? new AbortController() : null;
        var timer = setTimeout(function () { if (ctrl) ctrl.abort(); }, SWAP_DEADLINE);
        document.dispatchEvent(new CustomEvent('langswap:begin', { detail: { lang: code } }));

        var giveUp = function (why) {
            clearTimeout(timer);
            document.dispatchEvent(new CustomEvent('langswap:end', { detail: { lang: code, ok: false } }));
            if (why || unsaved()) {
                var kept = new CustomEvent('langswap:kept', { cancelable: true, detail: { lang: code, why: why || 'failed', again: function () { if (a.isConnected) a.click(); else location.assign(href); } } });
                if (!document.dispatchEvent(kept)) {
                    idle();
                    try { sessionStorage.removeItem(PLACE_KEY); } catch (err) { }
                    return;
                }
            }
            try { sessionStorage.setItem(PLACE_KEY, JSON.stringify(place)); } catch (err) { }
            location.assign(href);
        };

        fetch(href, {
            credentials: 'same-origin',
            headers: { 'Accept': 'text/html', 'X-Lang-Swap': '1' },
            signal: ctrl ? ctrl.signal : undefined,
        }).catch(function (err) {
            throw { why: err && err.name === 'AbortError' && navigator.onLine !== false ? '' : 'offline' };
        }).then(function (res) {
            return res.text().then(function (html) { return { res: res, html: html }; });
        }).then(function (back) {
            clearTimeout(timer);
            var doc = new DOMParser().parseFromString(back.html, 'text/html');
            var here = document.documentElement, there = doc.documentElement;
            var whose = here.getAttribute('data-user') || '0';
            if (whose !== '0' && there.hasAttribute('data-user') && there.getAttribute('data-user') !== whose) throw { why: 'signedout' };
            var was = Number(here.getAttribute('data-status') || 0);
            if (!back.res.ok && !(was && back.res.status === was)) throw new Error('HTTP ' + back.res.status);
            var dataNode = doc.getElementById('i18n-data');
            var bundle = dataNode ? JSON.parse(dataNode.textContent || '{}') : null;
            if (!bundle || bundle.lang !== code || !doc.body || here.getAttribute('data-page') !== there.getAttribute('data-page')) throw new Error('not the same page');
            return dictReady(bundle).then(function () { return { doc: doc, dataNode: dataNode }; });
        }).then(function (got) {
            var doc = got.doc, dataNode = got.dataNode;

            var out = [];
            if (marked) regainButtons();
            planChildren(document.body, doc.body, out, 0);
            adopted = adopted.filter(function (a) { return a.nodes.some(function (n) { return n.isConnected; }); });
            adopted.forEach(function (a) {
                var tpl = doc.getElementById(a.id);
                if (!tpl || !tpl.content) return;
                var fresh = [];
                for (var f = tpl.content.firstChild; f; f = f.nextSibling) if (meaningful(f)) fresh.push(f);
                planList(a.nodes.filter(function (n) { return n.isConnected; }), fresh, out, 0);
            });
            var ours = t.ours(document.body);
            if (!out.length && !ours.length) throw new Error('nothing to change');

            applyPlan(out);
            var liveData = document.getElementById('i18n-data');
            if (liveData) liveData.textContent = dataNode.textContent;
            t.reload();
            t.say(ours);
            if (marked) rememberButtons();
            document.documentElement.lang = code;
            if (doc.title) document.title = doc.title;
            markActive(code);
            try { history.replaceState(history.state, '', href); } catch (err) { }
            try { sessionStorage.removeItem(PLACE_KEY); } catch (err) { }

            busy = false;
            idle();
            document.dispatchEvent(new CustomEvent('langswap', { detail: { lang: code, changed: out.length } }));
            document.dispatchEvent(new CustomEvent('langswap:end', { detail: { lang: code, ok: true } }));
            restorePlace(place, 700);
        }).catch(function (err) {
            busy = false;
            giveUp(err && err.why || '');
        });
    });
})();
