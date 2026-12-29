(function () {
    'use strict';
    const App = window.App;

    // ── TWIN: writtenText() + commentParse()['chars'] (includes/http.php, includes/comments/text.php) — tests/comment_twin_test.php runs this block ──
    const CM_CC = (a, b) => String.fromCharCode(a) + (b === undefined ? '' : '-' + String.fromCharCode(b));
    const CM_STRIP = new RegExp('[' + CM_CC(0x00, 0x09) + CM_CC(0x0B, 0x1F) + CM_CC(0x7F, 0x9F) + CM_CC(0x180E) + CM_CC(0x200B)
        + CM_CC(0x202A, 0x202E) + CM_CC(0x2060, 0x2064) + CM_CC(0x2066, 0x2069) + CM_CC(0xFEFF) + CM_CC(0xFFF9, 0xFFFB) + ']', 'g');
    const CM_NL = new RegExp('\r\n|\r|' + CM_CC(0x2028) + '|' + CM_CC(0x2029), 'g');
    const CM_MAX_LINKS = 3, CM_MAX_DEPTH = 8;
    function commentCleanJs(raw) {
        let s = String(raw == null ? '' : raw).replace(CM_NL, '\n').replace(/\t/g, '    ');
        s = s.replace(CM_STRIP, '').replace(/ +\n/g, '\n').replace(/\n{3,}/g, '\n\n');
        return s.replace(/^[ \n]+|[ \n]+$/g, '');
    }
    const cmTrim = (s) => s.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
    const cmBytes = (s) => { try { return new TextEncoder().encode(s).length; } catch (e) { return s.length; } };
    function commentUrlJs(raw) {
        let u = cmTrim(String(raw));
        if (u.length >= 2 && (u[0] === '"' || u[0] === "'") && u[u.length - 1] === u[0]) u = cmTrim(u.slice(1, -1));
        if (u === '' || /[\s\x00-\x1F\x7F<>\\]/.test(u) || cmBytes(u) > 2000) return null;
        const m = /^https?:\/\/([^\/?#]*)/i.exec(u);
        if (!m) return null;
        let auth = m[1];
        const port = /:(\d*)$/.exec(auth);
        if (port && !(auth[0] === '[' && !/\]:\d*$/.test(auth))) {
            if (port[1] !== '' && Number(port[1]) > 65535) return null;
            auth = auth.slice(0, port.index);
        }
        return /^(?:\[[0-9a-f:.]+\]|[\p{L}\p{M}\p{N}._-]+)$/iu.test(auth) ? u : null;
    }
    function commentTitleJs(raw, max) {
        let t = cmTrim(String(raw));
        if (t.length >= 2 && (t[0] === '"' || t[0] === "'") && t[t.length - 1] === t[0]) t = cmTrim(t.slice(1, -1));
        return [...t].slice(0, max).join('');
    }
    function magnetDecJs(x) {
        const out = [];
        const enc = new TextEncoder();
        for (let i = 0; i < x.length;) {
            if (x[i] === '%' && /^[0-9a-fA-F]{2}$/.test(x.substr(i + 1, 2))) { out.push(parseInt(x.substr(i + 1, 2), 16)); i += 3; continue; }
            const ch = String.fromCodePoint(x.codePointAt(i));
            enc.encode(ch).forEach((b) => out.push(b));
            i += ch.length;
        }
        return new TextDecoder('utf-8').decode(new Uint8Array(out));
    }
    const cmEntities = (s) => s.replace(/&(?:(amp|lt|gt|quot|apos)|#(?:x([0-9a-f]{1,6})|(\d{1,7})));/gi, (all, name, hex, dec) => {
        if (name) return { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" }[name] || all;
        const n = parseInt(hex || dec, hex ? 16 : 10);
        return n > 31 && n < 0x110000 && !(n >= 0x7F && n < 0xA0) && !(n >= 0xD800 && n < 0xE000) ? String.fromCodePoint(n) : all;
    });
    function magnetNameJs(raw, label) {
        const u = cmEntities(raw).replace(/[\r\n\t]+/g, '').replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '').replace(/ /g, '%20');
        if (new TextEncoder().encode(u).length > 12000 || !/^magnet:\?[^ \t\n\x0B\f\r<>"'`]+$/i.test(u)) return null;
        let hash = false, dn = null;
        u.slice(8).split('&').forEach((pair) => {
            const eq = pair.indexOf('=');
            if (eq < 0) return;
            const k = pair.slice(0, eq).toLowerCase(), v = pair.slice(eq + 1);
            if (k === 'xt' && !hash && /^urn:btih:(?:[0-9a-f]{40}|[a-z2-7]{32})$/i.test(magnetDecJs(v))) hash = true;
            else if (k === 'dn' && !dn) dn = [...magnetDecJs(v.replace(/\+/g, ' ')).replace(/[\x00-\x1F\x7F]+/g, ' ')].slice(0, 500).join('');
        });
        if (!hash) return null;
        const t = label !== undefined && label !== null ? commentTitleJs(label, 300) : '';
        let n = (t !== '' ? t : (dn || '').replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '')).replace(/[\x00-\x1F\x7F]+/g, ' ');
        if (t === '') n = n.replace(/[_.]+/g, ' ');
        n = n.replace(/\s+/g, ' ').replace(/^ +| +$/g, '');
        return [...n].length > 300 ? [...n].slice(0, 299).join('') + '…' : n;
    }
    function ownImageJs(url, base) {
        if (!base || url.length <= base.length || url.slice(0, base.length).toLowerCase() !== String(base).toLowerCase()) return false;
        const m = /^i\/(\d{1,10})-(\d{1,5})x(\d{1,5})\.(?:webp|gif)$/.exec(url.slice(base.length));
        return !!m && Number(m[2]) >= 1 && Number(m[3]) >= 1;
    }
    function visibleChars(src, links, img) {
        const s = commentCleanJs(src);
        const re = /\[(?:(b|i|u|s)|\/(b|i|u|s|url|quote|spoiler|code)|(quote|spoiler)(?:=([^\]\n]{0,80}))?|(code)|url(?:(=)([^\]\n]*))?|(img)|(magnet)(?:=([^\]\n]{0,300}))?)\]/gi;
        const len = (x) => [...x].length;
        let n = 0, pos = 0, m, nLinks = 0, nextUrlCloser = -1;
        const stack = [], lit = { quote: 0, spoiler: 0 };
        const has = (tag) => stack.some((f) => f.tag === tag);
        const text = (x) => { n += len(x); };
        const close = (f) => { if (f.tag === 'url' && n === f.mark) text(f.url); };
        re.lastIndex = 0;
        while ((m = re.exec(s)) !== null) {
            text(s.slice(pos, m.index));
            pos = m.index + m[0].length;
            const tok = m[0];
            if (m[1]) { if (stack.length >= CM_MAX_DEPTH) text(tok); else stack.push({ tag: m[1].toLowerCase(), mark: n }); continue; }
            if (m[2]) {
                const name = m[2].toLowerCase();
                if (name === 'code') { text(tok); continue; }
                if ((name === 'quote' || name === 'spoiler') && lit[name] > 0) { lit[name]--; text(tok); continue; }
                let idx = -1;
                for (let k = stack.length - 1; k >= 0; k--) if (stack[k].tag === name) { idx = k; break; }
                if (idx < 0) { text(tok); continue; }
                const reopen = [];
                while (stack.length - 1 > idx) {
                    const f = stack.pop();
                    close(f);
                    if (['b', 'i', 'u', 's'].includes(f.tag)) reopen.unshift(f.tag);
                }
                close(stack.pop());
                reopen.forEach((tg) => stack.push({ tag: tg, mark: n }));
                continue;
            }
            if (m[3]) {
                const kind = m[3].toLowerCase();
                if (has(kind)) { lit[kind]++; text(tok); continue; }
                if (has('url') || stack.length >= CM_MAX_DEPTH) { text(tok); continue; }
                if (m[4] !== undefined) text(commentTitleJs(m[4], kind === 'quote' ? 64 : 80));
                stack.push({ tag: kind, mark: n });
                continue;
            }
            if (m[5]) {
                const c = s.slice(pos).search(/\[\/code\]/i);
                if (c < 0) { text(tok); continue; }
                text(s.slice(pos, pos + c).replace(/^\n+|\n+$/g, ''));
                pos += c + '[/code]'.length;
                re.lastIndex = pos;
                continue;
            }
            if (m[9]) {
                const c = s.slice(pos).search(/\[\/magnet\]/i);
                if (c < 0 || !links || has('url')) { text(tok); continue; }
                const name = magnetNameJs(s.slice(pos, pos + c), m[10]);
                if (name === null || ++nLinks > CM_MAX_LINKS) { text(tok); continue; }
                text(name);
                pos += c + '[/magnet]'.length;
                re.lastIndex = pos;
                continue;
            }
            if (m[8]) {
                if (!img || has('url')) { text(tok); continue; }
                const c = s.slice(pos).search(/\[\/img\]/i);
                if (c < 0) { text(tok); continue; }
                const url = commentUrlJs(s.slice(pos, pos + c));
                if (url === null) { text(tok); continue; }
                const own = ownImageJs(url, img.base);
                if (!own && !img.remote) { text(tok); continue; }
                if (!own) {
                    let host = '';
                    try { host = new URL(url).hostname.toLowerCase(); } catch (e) { host = ''; }
                    const partner = !!host && (img.hosts || []).some((d) => host === d || host.endsWith('.' + d));
                    if (!links) text(url);
                    else if (!partner && ++nLinks > CM_MAX_LINKS) text(url);
                }
                pos += c + '[/img]'.length;
                re.lastIndex = pos;
                continue;
            }
            if (!links || has('url') || stack.length >= CM_MAX_DEPTH) { text(tok); continue; }
            if (m[6]) {
                const url = commentUrlJs(m[7] || '');
                if (url === null || ++nLinks > CM_MAX_LINKS) { text(tok); continue; }
                stack.push({ tag: 'url', mark: n, url });
                continue;
            }
            if (nextUrlCloser < pos) {
                const c = s.slice(pos).search(/\[\/url\]/i);
                nextUrlCloser = c < 0 ? Infinity : pos + c;
            }
            if (nextUrlCloser === Infinity) { text(tok); continue; }
            const url = commentUrlJs(s.slice(pos, nextUrlCloser));
            if (url === null || ++nLinks > CM_MAX_LINKS) { text(tok); continue; }
            text(url);
            pos = nextUrlCloser + '[/url]'.length;
            re.lastIndex = pos;
        }
        text(s.slice(pos));
        while (stack.length) close(stack.pop());
        return n;
    }
    // ── TWIN END ──

    Object.assign(App, { ownImageJs, commentUrlJs, visibleChars });
})();
