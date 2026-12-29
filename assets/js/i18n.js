(function () {
    'use strict';
    var strings = {}, lang = 'en', swap = false, noFew = {};
    function dictFor(data) {
        if (data.strings) return data.strings;
        var all = window.I18N_DICT || {};
        if (data.id && all[data.id]) return all[data.id];
        if (data.src) {
            try {
                var x = new XMLHttpRequest();
                x.open('GET', data.src, false);
                x.send(null);
                var body = x.status === 200 ? String(x.responseText || '') : '';
                var at = body.indexOf(']=');
                if (at > 0) {
                    var json = body.slice(at + 2).replace(/;\s*$/, '');
                    var got = JSON.parse(json);
                    (window.I18N_DICT = window.I18N_DICT || {})[data.id] = got;
                    return got;
                }
            } catch (e) { }
        }
        return {};
    }
    function load() {
        try {
            var node = document.getElementById('i18n-data');
            if (!node) { lang = String(document.documentElement.lang || 'en').toLowerCase(); return; }
            var data = JSON.parse(node.textContent || '{}');
            strings = dictFor(data);
            lang = data.lang || String(document.documentElement.lang || 'en').toLowerCase();
            swap = data.swap === true;
            noFew = {};
            String(strings['#few'] || '').split(' ').forEach(function (k) { if (k) noFew[k] = 1; });
        } catch (e) { strings = {}; }
    }
    load();

    var NUM = '#n', numFmt = {};
    function fmtNum(n, code, how) {
        var v = Number(n);
        if (n === null || n === undefined || n === '' || !isFinite(v)) return '—';
        code = String(code || 'en').toLowerCase();
        var big = how.c && Math.abs(v) >= 1e6, dec = how.d !== undefined;
        if (!big && !dec) v = v < 0 ? -Math.round(-v) : Math.round(v);
        var id = (big ? 'c:' : dec ? how.d + (how.t ? 't:' : ':') : '') + code;
        var f = numFmt[id];
        if (!f) {
            var opt = big ? { notation: 'compact', maximumFractionDigits: 2 } : { maximumFractionDigits: dec ? how.d : 0, minimumFractionDigits: dec && !how.t ? how.d : 0 };
            try { f = new Intl.NumberFormat(code, opt); }
            catch (e) { f = new Intl.NumberFormat('en', opt); }
            numFmt[id] = f;
        }
        return f.format(v || 0);
    }
    var BYTES = '#b', byteFmt = {};
    function fmtBytes(n, code) {
        var v = Number(n);
        if (n === null || n === undefined || n === '' || !isFinite(v) || v <= 0) return '—';
        var u = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'], i = 0;
        while (v >= 1024 && i < u.length - 1) { v /= 1024; i++; }
        var d = i === 0 ? 0 : (v >= 100 ? 0 : v >= 10 ? 1 : 2);
        code = String(code || 'en').toLowerCase();
        var id = code + ':' + d, f = byteFmt[id];
        if (!f) {
            var opt = { minimumFractionDigits: d, maximumFractionDigits: d, useGrouping: false };
            try { f = new Intl.NumberFormat(code, opt); } catch (e) { f = new Intl.NumberFormat('en', opt); }
            byteFmt[id] = f;
        }
        return f.format(v) + ' ' + u[i];
    }
    var plRules = {};
    function countOf(v) {
        if (v instanceof Keyed) {
            if (v.key === NUM && v.params) return Number(v.params['#']);
            v = String(v);
        } else if (v && typeof v === 'object' && v.$t === NUM && v.$p) return Number(v.$p['#']);
        if (typeof v === 'number') return v;
        if (typeof v !== 'string') return NaN;
        var s = v.trim().replace(/[\s\u00a0\u202f]/g, '').replace(/(\d),(?=\d{3}(?:,|$))/g, '$1');
        return /^-?\d{1,15}$/.test(s) ? Number(s) : NaN;
    }
    function pluralCat(code, n) {
        var r = plRules[code];
        if (r === undefined) {
            try { r = new Intl.PluralRules(code); } catch (e) { r = null; }
            plRules[code] = r;
        }
        if (r) return r.select(n);
        return n === 1 ? 'one' : 'other';
    }
    function pluralKey(key, params) {
        var n = countOf(params.n);
        if (!isFinite(n) || Math.floor(n) !== n) return key;
        var base = key.slice(0, -5), has = function (k) { return Object.prototype.hasOwnProperty.call(strings, k); };
        if (!has(base + '_one')) return key;
        var cat = pluralCat(lang, Math.abs(n));
        if ((cat === 'few' || cat === 'two') && has(base + '_few') && !noFew[base + '_few']) return base + '_few';
        if (cat === 'one' && (Math.abs(n) === 1 || String(strings[base + '_one']).indexOf(':n') !== -1)) return base + '_one';
        return key;
    }
    var slotsOf = {};
    function slots(names) {
        var id = names.join('\n');
        return slotsOf[id] || (slotsOf[id] = new RegExp(':(' + names.sort(function (a, b) { return b.length - a.length; })
            .map(function (n) { return n.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }).join('|') + ')', 'g'));
    }
    function words(key, params) {
        if (key === NUM) return fmtNum(params ? params['#'] : null, lang, params || {});
        if (key === BYTES) return fmtBytes(params ? params['#'] : null, lang);
        if (params && typeof params === 'object' && params.n !== undefined && key.slice(-5) === '_many') key = pluralKey(key, params);
        var s = Object.prototype.hasOwnProperty.call(strings, key) ? strings[key] : key;
        if (params && typeof params === 'object') {
            var names = Object.keys(params);
            if (names.length) s = s.replace(slots(names), function (whole, k) {
                var v = params[k];
                if (v && typeof v === 'object' && !(v instanceof String) && typeof v.$t === 'string') v = words(v.$t, v.$p);
                return String(v);
            });
        }
        return s;
    }

    var TEXT = 'data-i18n', ATTRS = 'data-i18n-a', ARGS = 'data-i18n-p', PHRASE = 'data-i18n-ph';
    class Keyed extends String {
        constructor(key, params) { super(words(key, params)); this.key = key; this.params = params; }
        toString() { return words(this.key, this.params); }
        valueOf() { return words(this.key, this.params); }
        toJSON() { return words(this.key, this.params); }
    }
    function t(key, params) { return words(key, params); }
    t.key = function (key, params) { return new Keyed(key, params); };
    t.num = function (n, style) {
        var v = Number(n);
        if (n === null || n === undefined || n === '' || !isFinite(v)) return '—';
        var p = {};
        p['#'] = v;
        if (style === 'compact') p.c = 1;
        return new Keyed(NUM, p);
    };
    t.dec = function (n, places, trim) {
        var v = Number(n);
        if (n === null || n === undefined || n === '' || !isFinite(v)) return '—';
        var p = {};
        p['#'] = v;
        p.d = places;
        if (trim) p.t = 1;
        return new Keyed(NUM, p);
    };
    t.plural = function (n, base, params) {
        var p = {}, k;
        for (k in (params || {})) if (Object.prototype.hasOwnProperty.call(params, k)) p[k] = params[k];
        if (p.n === undefined) p.n = t.num(n);
        return new Keyed(base + (Number(n) === 1 ? '_one' : '_many'), p);
    };
    t.bytes = function (n) {
        var v = Number(n);
        if (n === null || n === undefined || n === '' || !isFinite(v) || v <= 0) return '—';
        var p = {};
        p['#'] = v;
        return new Keyed(BYTES, p);
    };
    t.words = words;
    t.isKey = function (v) { return v instanceof Keyed; };
    t.find = function (text, prefix) {
        if (text == null || text instanceof Keyed || typeof text !== 'string' || text === '') return text;
        var found = null;
        for (var k in strings) {
            if (!Object.prototype.hasOwnProperty.call(strings, k) || (prefix && k.indexOf(prefix) !== 0)) continue;
            var v = strings[k];
            if (v === text) return new Keyed(k);
            if (found || v.indexOf(':') === -1 || v.replace(/:[a-z][a-z0-9_]*/gi, '').replace(/[^A-Za-z\u00C0-\u024F]/g, '').length < 4) continue;
            var names = [];
            var src = v.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/:([a-z][a-z0-9_]*)/gi, function (m, n) { names.push(n); return '([\\s\\S]*?)'; });
            var m = new RegExp('^' + src + '$').exec(text);
            if (m) { var p = {}; names.forEach(function (n, i) { p[n] = m[i + 1]; }); found = new Keyed(k, p); }
        }
        return found || text;
    };
    t.lang = lang;
    t.swap = swap;
    t.has = function (key) { return Object.prototype.hasOwnProperty.call(strings, key); };
    t.reload = function () { load(); t.lang = lang; t.swap = swap; };

    var nativeText = Object.getOwnPropertyDescriptor(Node.prototype, 'textContent').set;
    var nativeSetAttr = Element.prototype.setAttribute;
    function enc(params) {
        return JSON.stringify(params, function (k, v) {
            var o = this[k];
            return o instanceof Keyed ? { $t: o.key, $p: o.params } : v;
        });
    }
    function argsOf(node) {
        var s = node.getAttribute(ARGS);
        if (!s) return undefined;
        try { return JSON.parse(s); } catch (e) { return undefined; }
    }
    function setArgs(node, params) {
        if (!params || typeof params !== 'object' || !Object.keys(params).length) return;
        try { nativeSetAttr.call(node, ARGS, enc(Object.assign(argsOf(node) || {}, params))); } catch (e) { }
    }
    function pairsOf(node) {
        var s = node.getAttribute(ATTRS);
        if (!s) return [];
        return s.split(' ').map(function (p) { var at = p.indexOf('='); return at > 0 ? [p.slice(0, at), p.slice(at + 1)] : null; })
            .filter(Boolean);
    }
    function setPair(node, name, key) {
        var list = pairsOf(node).filter(function (p) { return p[0] !== name; });
        if (key) list.push([name, key]);
        if (list.length) nativeSetAttr.call(node, ATTRS, list.map(function (p) { return p[0] + '=' + p[1]; }).join(' '));
        else node.removeAttribute(ATTRS);
    }
    function ownTextOf(node) {
        if (!node.firstElementChild) return node.textContent;
        for (var c = node.firstChild; c; c = c.nextSibling) if (c.nodeType === 3 && c.nodeValue.trim()) return c.nodeValue;
        return '';
    }
    function setOwnText(node, s) {
        if (!node.firstElementChild) { if (node.textContent !== s) nativeText.call(node, s); return; }
        var done = false;
        for (var c = node.firstChild; c; c = c.nextSibling) {
            if (c.nodeType !== 3 || !c.nodeValue.trim()) continue;
            if (done) { c.nodeValue = ''; continue; }
            var v = c.nodeValue, lead = v.match(/^\s*/)[0], trail = v.match(/\s*$/)[0];
            c.nodeValue = lead + s + trail;
            done = true;
        }
        if (!done) node.appendChild(document.createTextNode((node.lastChild && node.lastChild.nodeType === 1 ? ' ' : '') + s));
    }
    function setAttr(node, name, s) {
        if (name === 'value' && 'value' in node) node.value = s;
        nativeSetAttr.call(node, name, s);
    }
    var norm = function (s) { return String(s == null ? '' : s).replace(/\s+/g, ' ').trim(); };

    t.text = function (node, key, params) {
        if (!node) return node;
        nativeSetAttr.call(node, TEXT, key);
        setArgs(node, params);
        setOwnText(node, words(key, argsOf(node)));
        return node;
    };
    t.attr = function (node, name, key, params) {
        if (!node) return node;
        if (name && typeof name === 'object') {
            Object.keys(name).forEach(function (n) { t.attr(node, n, name[n], key); });
            return node;
        }
        setPair(node, name, key);
        if (params !== undefined) setArgs(node, params);
        setAttr(node, name, words(key, argsOf(node)));
        return node;
    };
    t.node = function (key, params) {
        if (key instanceof Keyed) { params = key.params; key = key.key; }
        return t.text(document.createElement('span'), key, params);
    };
    t.child = function (c) {
        if (c instanceof Keyed) return t.node(c);
        return (typeof c === 'string' || typeof c === 'number' || c instanceof String) ? document.createTextNode(String(c)) : c;
    };
    var ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
    var esc = function (s) { return String(s).replace(/[&<>"']/g, function (c) { return ESC[c]; }); };
    t.html = function (key, params) {
        if (key instanceof Keyed) { params = key.params; key = key.key; }
        var p = params && typeof params === 'object' && Object.keys(params).length ? params : null;
        var s;
        try { s = p ? enc(p) : ''; } catch (e) { s = ''; p = null; }
        return '<span ' + TEXT + '="' + esc(key) + '"' + (p && s ? ' ' + ARGS + '="' + esc(s) + '"' : '') + '>'
            + esc(words(key, params)) + '</span>';
    };
    var SLOT = /\u0001(\d+)\u0001/;
    t.phraseMark = function (node, word) {
        if (!node || !(word instanceof Keyed)) return node;
        nativeSetAttr.call(node, PHRASE, word.key);
        setArgs(node, word.params);
        return node;
    };
    function phraseWords(node) {
        var s = '';
        for (var c = node.firstChild; c; c = c.nextSibling) if (c.nodeType === 3) s += c.nodeValue;
        return s;
    }
    function sayPhrase(node, sentence) {
        var who = {};
        for (var c = node.firstElementChild; c; c = c.nextElementSibling) if (c.hasAttribute('data-slot')) who[c.getAttribute('data-slot')] = c;
        var kids = [];
        String(sentence).split(SLOT).forEach(function (part, i) {
            if (i % 2 === 0) { if (part) kids.push(document.createTextNode(part)); } else if (who[part]) kids.push(who[part]);
        });
        while (node.firstChild) node.removeChild(node.firstChild);
        kids.forEach(function (k) { node.appendChild(k); });
    }

    t.esc = function (v) { return v instanceof Keyed ? t.html(v) : esc(v == null ? '' : v); };
    t.ah = function (name, key, params) {
        var map = {};
        if (name && typeof name === 'object') { map = name; params = key; } else map[name] = key;
        var names = Object.keys(map), out = '';
        names.forEach(function (n) { out += ' ' + n + '="' + esc(words(map[n], params)) + '"'; });
        out += ' ' + ATTRS + '="' + esc(names.map(function (n) { return n + '=' + map[n]; }).join(' ')) + '"';
        if (params && typeof params === 'object' && Object.keys(params).length) {
            try { out += ' ' + ARGS + '="' + esc(enc(params)) + '"'; } catch (e) { }
        }
        return out;
    };

    function teachSetter(proto, prop, slot) {
        var d = proto && Object.getOwnPropertyDescriptor(proto, prop);
        if (!d || !d.set || !d.configurable) return;
        Object.defineProperty(proto, prop, {
            configurable: true, enumerable: d.enumerable, get: d.get,
            set: function (v) {
                var keyed = v instanceof Keyed;
                d.set.call(this, keyed ? String(v) : v);
                if (this.nodeType !== 1) return;
                if (slot === 'text') {
                    if (keyed) { nativeSetAttr.call(this, TEXT, v.key); setArgs(this, v.params); }
                    else if (this.hasAttribute(TEXT)) { this.removeAttribute(TEXT); bare(this); }
                } else if (keyed) { setPair(this, slot, v.key); setArgs(this, v.params); }
                else if (this.hasAttribute(ATTRS)) { setPair(this, slot, null); bare(this); }
            },
        });
    }
    function bare(node) {
        if (node.hasAttribute(ARGS) && !node.hasAttribute(TEXT) && !node.hasAttribute(ATTRS) && !node.hasAttribute(PHRASE)) node.removeAttribute(ARGS);
    }
    teachSetter(Node.prototype, 'textContent', 'text');
    teachSetter(HTMLElement.prototype, 'innerText', 'text');
    teachSetter(HTMLElement.prototype, 'title', 'title');
    teachSetter(HTMLInputElement.prototype, 'placeholder', 'placeholder');
    teachSetter(HTMLTextAreaElement.prototype, 'placeholder', 'placeholder');
    Element.prototype.setAttribute = function (name, value) {
        if (value instanceof Keyed) {
            nativeSetAttr.call(this, name, String(value));
            setPair(this, String(name).toLowerCase(), value.key);
            setArgs(this, value.params);
            return;
        }
        nativeSetAttr.call(this, name, value);
        if (name !== ATTRS && name !== TEXT && name !== ARGS && this.hasAttribute(ATTRS)) { setPair(this, String(name).toLowerCase(), null); bare(this); }
    };
    ['append', 'prepend', 'replaceChildren', 'before', 'after'].forEach(function (m) {
        [Element.prototype, DocumentFragment.prototype].forEach(function (proto) {
            var orig = proto[m];
            if (typeof orig !== 'function') return;
            proto[m] = function () {
                var args = Array.prototype.map.call(arguments, function (a) { return a instanceof Keyed ? t.node(a) : a; });
                return orig.apply(this, args);
            };
        });
    });

    function keyed(root) {
        var out = [];
        if (!root) return out;
        if (root.nodeType === 1 && (root.hasAttribute(TEXT) || root.hasAttribute(ATTRS) || root.hasAttribute(PHRASE))) out.push(root);
        if (root.querySelectorAll) out.push.apply(out, root.querySelectorAll('[' + TEXT + '],[' + ATTRS + '],[' + PHRASE + ']'));
        return out;
    }
    t.ours = function (root) {
        var list = [];
        keyed(root || document.body).forEach(function (n) {
            var p = argsOf(n), e = { n: n, text: null, attrs: [], ph: null };
            var k = n.getAttribute(TEXT);
            if (k && norm(ownTextOf(n)) === norm(words(k, p))) e.text = k;
            pairsOf(n).forEach(function (pr) { if (n.getAttribute(pr[0]) === words(pr[1], p)) e.attrs.push(pr); });
            var ph = n.getAttribute(PHRASE);
            if (ph && norm(phraseWords(n)) === norm(words(ph, p).split(SLOT).filter(function (x, i) { return i % 2 === 0; }).join(''))) e.ph = ph;
            if (e.text || e.attrs.length || e.ph) list.push(e);
        });
        return list;
    };
    function sayAll(list) {
        (list || []).forEach(function (e) {
            var p = argsOf(e.n);
            if (e.text) setOwnText(e.n, words(e.text, p));
            e.attrs.forEach(function (pr) { setAttr(e.n, pr[0], words(pr[1], p)); });
            if (e.ph) sayPhrase(e.n, words(e.ph, p));
        });
    }
    t.say = sayAll;
    window.t = t;
})();
