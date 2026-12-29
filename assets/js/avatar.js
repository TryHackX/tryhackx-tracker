(function () {
    'use strict';
    var SIZES = [64, 128, 256];
    var COLOURS = ['#1565c0', '#2e7d32', '#c62828', '#6a1b9a', '#d84315', '#00695c',
                   '#283593', '#ad1457', '#4e342e', '#37474f', '#558b2f', '#00838f'];
    var tag = document.currentScript;
    function media() {
        if (typeof APP_MEDIA === 'object' && APP_MEDIA) return APP_MEDIA;
        var d = tag && tag.dataset;
        return d ? { avatars: d.avatars === '1', def: d.def || '' } : { avatars: false, def: '' };
    }
    function base() {
        if (typeof APP_BASE === 'string') return APP_BASE;
        return (tag && tag.dataset && typeof tag.dataset.base === 'string') ? tag.dataset.base : '/';
    }
    function squareAtLeast(px) {
        for (var i = 0; i < SIZES.length; i++) if (SIZES[i] >= px) return SIZES[i];
        return SIZES[SIZES.length - 1];
    }
    function variantFor(css) { return squareAtLeast(css * 2); }
    function letter(name) { var m = String(name || '').match(/[A-Za-z0-9]/); return m ? m[0].toUpperCase() : 'U'; }
    function colour(name) {
        var s = String(name || '').toLowerCase(), h = 2166136261;
        for (var i = 0; i < s.length; i++) { h ^= s.charCodeAt(i) & 0xFF; h = Math.imul(h, 16777619) >>> 0; }
        return (h >>> 0) % 12;
    }
    function generated(name) { return base() + 'api.php?endpoint=user_avatar_default&l=' + letter(name) + '&c=' + colour(name); }
    function siteUrl() { return base() + 'assets/img/favicon.svg'; }
    function quote(s) { return String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
    function letterSvg(l, c) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="128" height="128" viewBox="0 0 128 128">'
             + '<rect width="128" height="128" fill="' + COLOURS[c] + '"/>'
             + '<text x="64" y="64" dy="0.35em" text-anchor="middle" fill="#ffffff" '
             + 'font-family="Segoe UI, Helvetica Neue, Arial, sans-serif" font-size="62" font-weight="600">'
             + l + '</text></svg>';
    }
    function enc(s) {
        return encodeURIComponent(s).replace(/[!'()*]/g, function (ch) { return '%' + ch.charCodeAt(0).toString(16).toUpperCase(); });
    }
    function letterSrc(l, c) { return 'data:image/svg+xml,' + enc(letterSvg(l, c)); }
    function letterAddr(u) {
        return new RegExp('^' + quote(base()) + 'api\\.php\\?endpoint=user_avatar_default&l=([A-Z0-9])&c=([0-9]|1[01])$').exec(String(u || ''));
    }
    function drawn(u) { var m = letterAddr(u); return m ? letterSrc(m[1], Number(m[2])) : String(u || ''); }
    function isLetterSrc(u) {
        u = String(u || '');
        if (u.indexOf('data:image/svg+xml,') !== 0) return false;
        var m = /fill%3D%22%23([0-9a-f]{6})%22%2F%3E.*%3E([A-Z0-9])%3C%2Ftext%3E%3C%2Fsvg%3E$/.exec(u);
        var c = m ? COLOURS.indexOf('#' + m[1]) : -1;
        return c >= 0 && letterSrc(m[2], c) === u;
    }
    function kind(u) {
        u = String(u || '');
        var b = quote(base());
        var m = new RegExp('^(' + b + 'api\\.php\\?endpoint=user_media&h=[0-9a-f]{16}&s=)[0-9]{1,3}$').exec(u);
        if (m) return { kind: 'media', prefix: m[1] };
        if (letterAddr(u) || isLetterSrc(u)) return { kind: 'letter' };
        return u === siteUrl() ? { kind: 'site' } : null;
    }
    function sized(u, css) {
        var k = kind(u);
        if (!k) return null;
        return k.kind === 'media' ? k.prefix + variantFor(css) : String(u);
    }
    function srcset(u, css) {
        var k = kind(u);
        if (!k || k.kind !== 'media') return '';
        var pairs = [];
        [1, 2, 3].forEach(function (d) {
            var v = squareAtLeast(css * d);
            if (pairs.length && pairs[pairs.length - 1][0] === v) pairs[pairs.length - 1][1] = d;
            else pairs.push([v, d]);
        });
        return pairs.length < 2 ? '' : pairs.map(function (p) { return k.prefix + p[0] + ' ' + p[1] + 'x'; }).join(', ');
    }
    function url(u, css) {
        u = u || {};
        var size = Number(css) || 32;
        if (typeof u.avatar === 'string') return (u.avatar !== '' && sized(u.avatar, size)) || generated(u.username);
        var m = media();
        if (!m.avatars) return generated(u.username);
        var v = variantFor(size);
        var own = String(u.avatar_sha || '').toLowerCase();
        if (/^[0-9a-f]{40}$/.test(own)) return base() + 'api.php?endpoint=user_media&h=' + own.slice(0, 16) + '&s=' + v;
        if (/^[0-9a-f]{16}$/.test(String(m.def || ''))) return base() + 'api.php?endpoint=user_media&h=' + m.def + '&s=' + v;
        return generated(u.username);
    }
    function img(u, css, cls) {
        u = u || {};
        if (!media().avatars) return null;
        if (typeof u.avatar === 'string' && u.avatar === '') return null;
        var size = Math.max(8, Math.min(512, Number(css) || 32));
        var el = document.createElement('img');
        el.className = ((cls || 'avatar') + ' js-avatar').trim();
        var addr = url(u, size);
        var src = drawn(addr);
        el.setAttribute('src', src);
        var ss = srcset(addr, size);
        if (ss) el.setAttribute('srcset', ss);
        var fb = drawn(generated(u.username));
        if (fb !== src) el.dataset.fallback = fb;
        el.width = size;
        el.height = size;
        el.alt = '';
        el.loading = 'lazy';
        el.decoding = 'async';
        return el;
    }
    function set(el, u) {
        if (!el || typeof u !== 'string' || u === '') return;
        var size = Number(el.getAttribute('width')) || 32;
        var addr = sized(u, size);
        if (!addr) return;
        var src = drawn(addr);
        var was = el.getAttribute('src') || '';
        var fb = drawn(el.getAttribute('data-fallback') || ((kind(was) || {}).kind === 'letter' ? was : ''));
        el.setAttribute('src', src);
        var ss = srcset(addr, size);
        if (ss) el.setAttribute('srcset', ss); else el.removeAttribute('srcset');
        if (fb && fb !== src) el.setAttribute('data-fallback', fb); else el.removeAttribute('data-fallback');
    }
    function slot(i) { return '\u0001' + i + '\u0001'; }
    function phrase(text, people) {
        var frag = document.createDocumentFragment();
        var keyed = t.isKey(text);
        var host = frag;
        if (keyed) { host = document.createElement('span'); host.className = 'av-phrase'; frag.appendChild(host); }
        String(text || '').split(/\u0001(\d+)\u0001/).forEach(function (part, i) {
            if (i % 2 === 0) { if (part) host.appendChild(document.createTextNode(part)); return; }
            var who = document.createElement('span');
            who.className = 'av-who';
            who.setAttribute('data-slot', part);
            var p = (people || [])[Number(part)];
            (Array.isArray(p) ? p : [p]).forEach(function (n) {
                if (n === null || n === undefined || n === '') return;
                who.appendChild(t.child(n));
            });
            host.appendChild(who);
        });
        if (keyed) t.phraseMark(host, text);
        return frag;
    }
    window.userAvatarUrl = url;
    window.userAvatarDrawn = drawn;
    window.userAvatarImg = img;
    window.userAvatarSet = set;
    window.userAvatarSlot = slot;
    window.userAvatarPhrase = phrase;
    // The error event of an image does not bubble, hence the capture.
    document.addEventListener('error', function (e) {
        var t = e.target;
        if (!t || t.tagName !== 'IMG' || !t.classList || !t.classList.contains('js-avatar')) return;
        var fb = t.getAttribute('data-fallback');
        if (fb && t.getAttribute('src') !== fb) {
            t.removeAttribute('data-fallback');
            t.removeAttribute('srcset');
            t.setAttribute('src', fb);
        }
    }, true);
})();
