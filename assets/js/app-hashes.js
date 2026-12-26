(function () {
    'use strict';
    const App = window.App;

    function extractHashFromMagnet(magnet) {
        const m = magnet.match(/urn:btih:([a-fA-F0-9]{40})/i);
        if (m) return m[1].toLowerCase();
        const b32 = magnet.match(/urn:btih:([A-Z2-7]{32})/i);
        if (b32) {
            try {
                const decoded = base32ToHex(b32[1].toUpperCase());
                if (decoded && decoded.length === 40) return decoded.toLowerCase();
            } catch {}
        }
        return null;
    }

    function base32ToHex(base32) {
        const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        let bits = '';
        for (const c of base32) {
            const val = alphabet.indexOf(c);
            if (val === -1) return null;
            bits += val.toString(2).padStart(5, '0');
        }
        let hex = '';
        for (let i = 0; i + 4 <= bits.length; i += 4) {
            hex += parseInt(bits.substr(i, 4), 2).toString(16);
        }
        return hex;
    }

    function wlParseToken(tok) {
        tok = tok.trim();
        if (!tok) return null;
        if (/^magnet:\?/i.test(tok)) return extractHashFromMagnet(tok) || '';
        if (/^(urn:btih:)?[a-f0-9]{40}$/i.test(tok)) return tok.replace(/^urn:btih:/i, '').toLowerCase();
        if (/^(urn:btih:)?[a-z2-7]{32}$/i.test(tok)) {
            try { const h = base32ToHex(tok.replace(/^urn:btih:/i, '').toUpperCase()); if (h && h.length === 40) return h; } catch {}
        }
        return '';
    }

    function wlCountInput(text) {
        const seen = new Set();
        let valid = 0, invalid = 0;
        window.splitHashInput(text).forEach(tok => {
            const h = wlParseToken(tok);
            if (h === null) return;
            if (h) { if (!seen.has(h)) { seen.add(h); valid++; } } else invalid++;
        });
        return { valid, invalid };
    }

    function hashCounter(ta, counter) {
        const max = parseInt(ta.dataset.max || '20', 10);
        const refresh = () => {
            const c = wlCountInput(ta.value);
            const parts = [t.key('js.app.wl_count_valid', {n: c.valid})];
            if (c.invalid) parts.push(' / ', t.key('js.app.wl_sum_invalid', {n: c.invalid}));
            if (c.valid > max) parts.push(' — ', t.key('js.app.wl_count_max', {n: max}));
            counter.replaceChildren(...parts);
            counter.style.color = (c.valid > max) ? 'var(--error)' : (c.invalid ? 'var(--warning)' : '');
        };
        ta.addEventListener('input', refresh);
        refresh();
    }

    Object.assign(App, { extractHashFromMagnet, wlCountInput, hashCounter, wlParseToken });
})();
