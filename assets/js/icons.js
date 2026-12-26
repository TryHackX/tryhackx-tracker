(function () {
    'use strict';
    var src = document.getElementById('icon-map');
    var MAP = null;
    try { MAP = src ? JSON.parse(src.textContent || 'null') : null; } catch (e) { MAP = null; }
    if (!MAP || typeof MAP !== 'object' || !window.MutationObserver) return;

    var has = Object.prototype.hasOwnProperty;

    function nameOf(cl) {
        for (var i = 0; i < cl.length; i++) {
            var c = cl[i];
            if (c.length > 3 && c.lastIndexOf('bi-', 0) === 0 && has.call(MAP, c.slice(3))) return c.slice(3);
        }
        return null;
    }

    function apply(el) {
        var cl = el.classList;
        if (!cl) return;
        var name = nameOf(cl);
        if (!name && !cl.contains('bi')) return;
        var want = name ? MAP[name].split(' ') : [];
        var drop = [], i;
        for (i = 0; i < cl.length; i++) {
            if (cl[i].lastIndexOf('fa-', 0) === 0 && want.indexOf(cl[i]) < 0) drop.push(cl[i]);
        }
        for (i = 0; i < drop.length; i++) cl.remove(drop[i]);
        for (i = 0; i < want.length; i++) if (!cl.contains(want[i])) cl.add(want[i]);
        if (name) label(el);
    }

    function label(el) {
        var p = el.parentNode, before = false, after = false, past = false;
        if (p) for (var n = p.firstChild; n; n = n.nextSibling) {
            if (n === el) { past = true; continue; }
            var said = n.nodeType === 3 ? /\S/.test(n.nodeValue)
                : n.nodeType === 1 && !(n.classList && n.classList.contains('bi')) && /\S/.test(n.textContent || '');
            if (said) { if (past) after = true; else before = true; }
        }
        var words = before || after;
        if (words !== el.hasAttribute('data-label')) {
            if (words) el.setAttribute('data-label', ''); else el.removeAttribute('data-label');
        }
        if (words) fit(el, !after);
        else if (solo(el)) fit(el, null);
        else if (el.style && el.style.getPropertyValue('--bi-mid')) {
            el.style.removeProperty('--bi-mid');
            if (p && p.style) p.style.removeProperty('--bi-sb');
        }
    }

    function solo(el) {
        var p = el.parentNode;
        return !!(p && p.classList && (p.classList.contains('ic-btn') || p.classList.contains('search-box-icon')));
    }

    var metrics = {}, pending = [], ctx = null;
    function glyphOf(c) {
        var m = /^"((?:[^"\\]|\\.)*)"/.exec(String(c || ''));
        return m ? m[1].replace(/\\(.)/g, '$1') : '';
    }
    function fit(el, wordsBefore) {
        if (!el.style || !document.fonts) return;
        var cs = getComputedStyle(el, '::before');
        var ch = glyphOf(cs.content);
        if (!ch) return;
        var font = cs.fontStyle + ' ' + cs.fontWeight + ' 100px ' + cs.fontFamily;
        if ((el.classList.contains('fa-duotone') || el.classList.contains('fa-sharp-duotone')) && glyphOf(getComputedStyle(el, '::after').content)) {
            var fams = String(cs.fontFamily || '').split(',');
            if (fams.length > 1) {
                font = cs.fontStyle + ' ' + cs.fontWeight + ' 100px ' + fams[fams.length - 1].trim();
                if (!document.fonts.check(font, ch)) {
                    document.fonts.load(font, ch).catch(function () { });
                    pending.push(el);
                    return;
                }
            }
        }
        var key = font + '\n' + ch;
        var g = metrics[key];
        if (!g) {
            if (!document.fonts.check(font, ch)) { pending.push(el); return; }
            ctx = ctx || document.createElement('canvas').getContext('2d');
            ctx.font = font;
            var t = ctx.measureText(ch);
            g = metrics[key] = { mid: (t.actualBoundingBoxAscent - t.actualBoundingBoxDescent) / 200,
                                 l: Math.max(0, -t.actualBoundingBoxLeft / 100),
                                 r: Math.max(0, (t.width - t.actualBoundingBoxRight) / 100),
                                 il: (t.width / 2 + t.actualBoundingBoxLeft) / 100,
                                 ir: (t.actualBoundingBoxRight - t.width / 2) / 100 };
        }
        el.style.setProperty('--bi-mid', g.mid.toFixed(3) + 'em');
        var p = el.parentNode;
        if (wordsBefore !== null && p && p.style) p.style.setProperty('--bi-sb', (wordsBefore ? g.l : g.r).toFixed(3) + 'em');
        if (wordsBefore === null && p && p.style && p.classList && p.classList.contains('fav-star')) {
            p.style.setProperty('--bi-il', g.il.toFixed(3) + 'em');
            p.style.setProperty('--bi-ir', g.ir.toFixed(3) + 'em');
        }
    }
    if (document.fonts && document.fonts.addEventListener) {
        document.fonts.addEventListener('loadingdone', function () {
            var list = pending;
            pending = [];
            for (var i = 0; i < list.length; i++) if (list[i].isConnected && (list[i].hasAttribute('data-label') || solo(list[i]))) label(list[i]);
        });
    }
    function relabel(p) {
        if (!p || p.nodeType !== 1) return;
        for (var c = p.firstElementChild; c; c = c.nextElementSibling) {
            if (c.classList && c.classList.length && nameOf(c.classList)) label(c);
        }
    }
    document.addEventListener('toggle', function (e) {
        var d = e.target, s = d && d.firstElementChild;
        if (d && d.tagName === 'DETAILS' && s && s.tagName === 'SUMMARY') relabel(s);
    }, true);

    function scan(root) {
        if (!root || root.nodeType !== 1) return;
        if (root.classList && root.classList.length) apply(root);
        var list = root.querySelectorAll('[class*="bi-"]');
        for (var i = 0; i < list.length; i++) apply(list[i]);
    }

    var parsed = document.readyState !== 'loading';
    new MutationObserver(function (records) {
        for (var r = 0; r < records.length; r++) {
            var rec = records[r];
            if (rec.type === 'attributes') {
                var t = rec.target, cls = t.getAttribute('class') || '';
                if (cls.indexOf('bi-') >= 0 || cls.indexOf('fa-') >= 0) apply(t);
                continue;
            }
            if (!parsed) continue;
            if (rec.type === 'characterData') { var tp = rec.target.parentNode; relabel(tp); if (tp) relabel(tp.parentNode); continue; }
            for (var j = 0; j < rec.addedNodes.length; j++) scan(rec.addedNodes[j]);
            relabel(rec.target);
            relabel(rec.target.parentNode);
        }
    }).observe(document.documentElement, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['class'] });

    function whole() { parsed = true; scan(document.documentElement); }
    if (parsed) whole();
    else document.addEventListener('DOMContentLoaded', whole);

    window.IconLibrary = {
        html: function (html) {
            var t = document.createElement('template');
            t.innerHTML = String(html || '');
            var list = t.content.querySelectorAll('[class*="bi-"]');
            for (var i = 0; i < list.length; i++) apply(list[i]);
            return t.innerHTML;
        },
    };
})();
