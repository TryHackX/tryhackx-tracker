/* What a page looks like to somebody who sees less well or has no mouse: the contrast of every text, the edge of
   every tick box, the smallest letters, and whether each stop of the Tab key shows itself. Used by legibility_test.py. */
window.legible = (() => {
    const shown = (e) => { const r = e.getBoundingClientRect(); if (!r.width || !r.height) return false; const s = getComputedStyle(e); return s.visibility !== 'hidden' && s.display !== 'none' && !e.closest('.visually-hidden, .sr-only'); };
    const name = (e) => { let s = e.tagName.toLowerCase(); if (e.id) return s + '#' + e.id; const c = String(e.getAttribute('class') || '').split(/\s+/).filter(Boolean).slice(0, 3); if (c.length) s += '.' + c.join('.'); const p = e.parentElement; const pc = p && String(p.getAttribute('class') || '').split(/\s+/)[0]; return (p && p.id ? '#' + p.id + ' > ' : pc ? '.' + pc + ' > ' : '') + s; };
    const canvas = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
    const colours = new Map();
    const rgb = (c) => { if (!colours.has(c)) { canvas.clearRect(0, 0, 1, 1); canvas.fillStyle = '#000'; canvas.fillStyle = c; canvas.fillRect(0, 0, 1, 1); const d = canvas.getImageData(0, 0, 1, 1).data; colours.set(c, [d[0], d[1], d[2], d[3] / 255]); } return colours.get(c); };
    const over = (a, b) => [0, 1, 2].map((i) => a[i] * a[3] + b[i] * (1 - a[3]));
    const light = (c) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]); };
    const ratio = (a, b) => { const x = light(a), y = light(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
    const gradient = (s) => (s.match(/(?:rgba?|color|oklab|oklch|hsla?)\([^()]*\)|#[0-9a-f]{3,8}/gi) || []).map(rgb);
    /* The grounds an element stands on: one per colour of a gradient, none when a picture is under it. */
    const grounds = (e) => {
        const chain = [];
        for (let p = e; p; p = p.parentElement) chain.unshift(p);
        let out = [[0, 0, 0]];
        for (const p of chain) {
            const s = getComputedStyle(p);
            const c = rgb(s.backgroundColor);
            if (c[3]) out = out.map((b) => over(c, b));
            if (s.backgroundImage !== 'none' && s.backgroundClip !== 'text') {
                if (/url\(/.test(s.backgroundImage)) { if (!p.matches('select, input, .form-check-input, .btn-close')) return []; continue; }
                const g = gradient(s.backgroundImage);
                if (g.length) out = out.flatMap((b) => g.map((x) => over(x, b))).slice(0, 8);
            }
        }
        return out;
    };
    const faint = (e) => { let o = 1; for (let p = e; p; p = p.parentElement) o *= +getComputedStyle(p).opacity; return o; };
    const skip = 'script, style, option, optgroup, :disabled, .disabled, [aria-disabled="true"], fieldset[disabled] *, svg, .emoji-font, .tbl-loading *, .nl-tune-pending *';
    const texts = () => {
        const bad = {}, small = {};
        const walk = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
        const range = document.createRange();
        while (walk.nextNode()) {
            const t = walk.currentNode, e = t.parentElement;
            if (!/[\p{L}\p{N}]/u.test(t.textContent) || !e || e.closest(skip) || !shown(e)) continue;
            range.selectNodeContents(t);
            if (!range.getClientRects().length) continue;
            const s = getComputedStyle(e), px = parseFloat(s.fontSize);
            if (px > 0 && px < 11) small[name(e)] = Math.round(px * 10) / 10;
            const c = rgb(s.color), o = faint(e);
            if (o < 0.06 || !c[3]) continue;
            const big = px >= 24 || (px >= 18.66 && +s.fontWeight >= 700);
            for (const g of grounds(e)) {
                const k = ratio(over([c[0], c[1], c[2], c[3] * o], g), g);
                if (k < (big ? 3 : 4.5) - 0.01) { const n = name(e); if (!bad[n] || bad[n][0] > k) bad[n] = [Math.round(k * 100) / 100, s.color, t.textContent.trim().slice(0, 40)]; }
            }
        }
        for (const f of document.querySelectorAll('input[placeholder], textarea[placeholder]')) {
            if (!shown(f) || f.value || !f.placeholder || f.matches(':disabled')) continue;
            const s = getComputedStyle(f, '::placeholder'), c = rgb(s.color), o = +s.opacity * faint(f);
            for (const g of grounds(f)) { const k = ratio(over([c[0], c[1], c[2], c[3] * o], g), g); if (k < 4.49) bad[name(f) + '::placeholder'] = [Math.round(k * 100) / 100, s.color, f.placeholder.slice(0, 40)]; }
        }
        return { bad, small };
    };
    /* A box one can tick: its edge or its ground against what lies round it. */
    const boxes = () => {
        const bad = {};
        for (const e of document.querySelectorAll('.search-check-box, .toggle-slider, .form-check-input, input[type="checkbox"]:not(.form-check-input), input[type="radio"]:not(.form-check-input)')) {
            if (!shown(e) || faint(e) < 0.06 || e.closest('.tbl-loading') || e.matches(':disabled') || (e.previousElementSibling && e.previousElementSibling.matches('input:disabled'))) continue;
            const s = getComputedStyle(e), round = grounds(e.parentElement);
            if (!round.length || (e.matches('input') && s.appearance === 'auto')) continue;
            const o = faint(e), see = (c) => Math.min(...round.map((g) => ratio(over([c[0], c[1], c[2], c[3] * o], g), g)));
            const shadow = s.boxShadow === 'none' ? null : gradient(s.boxShadow)[0];
            const k = Math.max(parseFloat(s.borderTopWidth) ? see(rgb(s.borderTopColor)) : 1, see(rgb(s.backgroundColor)), shadow ? see(shadow) : 1);
            if (k < 2.99) bad[name(e)] = Math.round(k * 100) / 100;
        }
        return bad;
    };
    const look = (e) => { const s = getComputedStyle(e, e.matches('.shout-input-wrap') ? '::after' : null); return { line: s.outlineStyle === 'none' ? '' : s.outlineWidth + ' ' + s.outlineColor, shadow: s.boxShadow, edge: s.borderTopWidth + ' ' + s.borderTopColor, ground: s.backgroundColor, word: s.color, under: s.textDecorationLine }; };
    const around = (e) => [e, e.nextElementSibling, e.closest('label'), e.closest('.rt-editor, .search-box, .toolbar-search, .ipl-drop, .emote-drop, .input-group, .shout-input-wrap')].filter(Boolean);
    /* The keyboard has to have moved once before (a real Tab), then every focus() below is drawn as the keyboard's. */
    const stops = () => {
        const bad = {};
        const all = [...document.querySelectorAll('a[href], button, input:not([type="hidden"]), select, textarea, summary, [tabindex]')].filter((e) => e.tabIndex >= 0 && !e.matches(':disabled') && e.getClientRects().length + (e.matches('input') ? 1 : 0) && getComputedStyle(e).visibility !== 'hidden' && !e.closest('[inert]') && (e.offsetParent || getComputedStyle(e).position === 'fixed' || e.matches('input')));
        let n = 0;
        for (const e of all) {
            if (e.matches('input') && !e.offsetParent) continue;
            e.focus({ preventScroll: true });
            if (document.activeElement !== e) continue;
            n++;
            const places = around(e);
            places.map(look);
            places.forEach((x) => x.getAnimations().forEach((a) => a.finish()));
            const done = places.map(look);
            e.blur();
            places.forEach((x) => x.getAnimations().forEach((a) => a.finish()));
            const off = places.map(look);
            let best = 0;
            places.forEach((p, i) => {
                const g = grounds(p.parentElement || p), a = done[i], b = off[i];
                const see = (c) => (g.length ? Math.min(...g.map((x) => ratio(over(rgb(c), x), x))) : 9);
                const bare = (x) => x.replace(/^\S+ /, ''), g0 = g[0] || [0, 0, 0];
                const apart = (x, y) => { const c = over(rgb(bare(x)), g0), d = over(rgb(bare(y)), g0); return ratio(c, d) >= 2 || Math.hypot(c[0] - d[0], c[1] - d[1], c[2] - d[2]) >= 120; };
                if (a.line && a.line !== b.line && (parseFloat(a.line) >= 1.5 || (b.line && apart(a.line, b.line)))) best = Math.max(best, see(bare(a.line)));
                if (a.shadow !== b.shadow && a.shadow !== 'none') { const m = gradient(a.shadow); if (m.length) best = Math.max(best, ...m.map((x) => Math.min(...(g.length ? g : [[0, 0, 0]]).map((y) => ratio(over(x, y), y))))); }
                if (a.edge !== b.edge && parseFloat(a.edge) >= 1 && apart(a.edge, b.edge)) best = Math.max(best, see(bare(a.edge)));
            });
            if (best < 2.99) bad[name(e)] = Math.round(best * 100) / 100;
        }
        const hidden = [...document.querySelectorAll('input[type="file"]')].filter((e) => e.tabIndex >= 0 && !e.hidden && e.closest('[role="button"][tabindex="0"], label[tabindex="0"]')).map(name);
        return { bad, n, hidden };
    };
    const loose = () => Object.fromEntries([...document.querySelectorAll('[hidden]')].filter((e) => getComputedStyle(e).display !== 'none').map((e) => [name(e), getComputedStyle(e).display]));
    return { texts, boxes, stops, loose };
})();
