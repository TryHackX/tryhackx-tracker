(function () {
    'use strict';
    const EmojiData = window.EmojiData = {};

    // The same number as EMOJI_FA_CAT_RUN_MAX in includes/emoji.php.
    var CAT_RUN_MAX = 3;

    // The same pattern as EMOJI_FA_TOKEN_RE in includes/emoji.php.
    var FA_TOKEN = /^:fa-([a-z0-9]+(?:-[a-z0-9]+){0,9})(?:\/([a-z0-9]+(?:-[a-z0-9]+){0,4}))?:$/;

    var MARKS = (function () { try { return new RegExp('\\p{M}+', 'gu'); } catch (e) { return new RegExp('[' + String.fromCharCode(0x300) + '-' + String.fromCharCode(0x36f) + ']+', 'g'); } })();
    var NON_WORD = (function () { try { return new RegExp('[^\\p{L}\\p{N}]+', 'gu'); } catch (e) { return /[^a-z0-9]+/g; } })();
    var L_STROKE = new RegExp('[' + String.fromCharCode(0x141, 0x142) + ']', 'g');
    function fold(s) {
        s = String(s || '').toLowerCase();
        try { s = s.normalize('NFD'); } catch (e) { }
        return s.replace(MARKS, '').replace(L_STROKE, 'l').replace(NON_WORD, ' ').trim();
    }

    function prepUnicode(j) {
        if (!j || !Array.isArray(j.e) || !Array.isArray(j.groups)) return null;
        var out = { rows: [], groups: {}, byChar: {} };
        j.groups.forEach(function (g) { out.groups[g] = []; });
        j.e.forEach(function (r, i) {
            if (!Array.isArray(r) || typeof r[1] !== 'string') return;
            var row = { c: r[1], n: String(r[2] || ''), k: String(r[3] || ''), t: Array.isArray(r[4]) && r[4].length === 5 ? r[4] : null,
                        g: j.groups[Number(r[0]) || 0], i: i };
            out.rows.push(row);
            if (out.groups[row.g]) out.groups[row.g].push(row);
            out.byChar[row.c] = { row: row, tone: 0 };
            if (row.t) row.t.forEach(function (v, k) { out.byChar[v] = { row: row, tone: k + 1 }; });
        });
        return out.rows.length ? out : null;
    }

    function prepFa(j) {
        if (!j || !j.success || j.mode === 'off' || !Array.isArray(j.faces) || !j.faces.length || !j.styles) return null;
        var cg = j.catalog && typeof j.catalog.v === 'string' && Array.isArray(j.catalog.cats) ? j.catalog : null;
        var out = { styles: j.styles, pages: Array.isArray(j.pages) ? j.pages : [], faces: [], byName: {},
                    style: String(j.style || ''), classic: String(j.classic || ''),
                    scope: cg && (j.scope === 'search' || j.scope === 'all') ? j.scope : 'faces',
                    catalog: cg ? { v: cg.v, n: Number(cg.n) || 0, names: {}, icons: {}, fallback: typeof cg.fallback === 'string' ? cg.fallback : '' } : null };
        if (cg) cg.cats.forEach(function (c) {
            if (!Array.isArray(c) || typeof c[0] !== 'string') return;
            out.catalog.names[c[0]] = String(c[1] || c[0]);
            out.catalog.icons[c[0]] = Array.isArray(c[2]) ? c[2].filter(function (n) { return typeof n === 'string' && n !== ''; }).slice(0, CAT_RUN_MAX) : [];
        });
        j.faces.forEach(function (f) {
            if (!f || typeof f.n !== 'string' || !Array.isArray(f.v) || !f.v.length) return;
            var face = { n: f.n, p: String(f.p || ''), l: String(f.l || f.n), k: String(f.k || ''), v: f.v.filter(function (s) { return !!j.styles[s]; }), e: String(f.e || '') };
            if (!face.v.length) return;
            out.faces.push(face);
            out.byName[face.n] = face;
        });
        return out.faces.length ? out : null;
    }

    // The same order as emojiFaVariants() in includes/emoji.php.
    function faVariants(fa, has) {
        var v = Object.keys(fa.styles).filter(function (k) { return has.indexOf(k) >= 0; });
        if (!v.length) return v;
        var first = v.indexOf(fa.style) >= 0 ? fa.style : (v.indexOf(fa.classic) >= 0 ? fa.classic : v[0]);
        return [first].concat(v.filter(function (k) { return k !== first; }));
    }

    function faLabel(name) {
        return String(name).split('-').map(function (w) { return w.charAt(0).toUpperCase() + w.slice(1); }).join(' ');
    }

    function prepCatalog(j, fa) {
        if (!j || !Array.isArray(j.icons) || !Array.isArray(j.sets) || !Array.isArray(j.cats)) return null;
        var setVars = j.sets.map(function (s) { return faVariants(fa, Array.isArray(s) ? s : []); });
        var out = { v: fa.catalog ? fa.catalog.v : '', icons: [], byName: {}, cats: j.cats.map(String), byCat: [] };
        out.cats.forEach(function () { out.byCat.push([]); });
        j.icons.forEach(function (r) {
            if (!Array.isArray(r) || typeof r[0] !== 'string') return;
            var v = setVars[Number(r[4])] || [];
            if (!v.length) return;
            var icon = { n: r[0], l: typeof r[1] === 'string' && r[1] !== '' ? r[1] : faLabel(r[0]), w: String(r[2] || ''),
                         c: Array.isArray(r[3]) ? r[3] : [], v: v, icon: true };
            out.icons.push(icon);
            out.byName[icon.n] = icon;
            icon.c.forEach(function (ci) { if (out.byCat[ci]) out.byCat[ci].push(icon); });
        });
        return out.icons.length ? out : null;
    }

    Object.assign(EmojiData, { FA_TOKEN, faLabel, prepUnicode, prepFa, prepCatalog, fold });
})();
