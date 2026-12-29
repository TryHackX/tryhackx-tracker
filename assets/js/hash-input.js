window.splitHashInput = function (text) {
    const out = [];
    const trimEnd = (s) => { let n = s.length; while (n && ' \t,;'.includes(s[n - 1])) n--; return s.slice(0, n); };
    text.replace(/\ufeff/g, '').split(/[\r\n]+/).forEach(line => line.split(/(?=magnet:\?)/i).forEach(piece => {
        if (/^magnet:\?/i.test(piece)) {
            piece = trimEnd(piece);
            const after = [];
            while (/^[ \t,;][0-9a-f]{40}$/i.test(piece.slice(-41))) {
                after.push(piece.slice(-40));
                piece = trimEnd(piece.slice(0, -41));
            }
            out.push(piece);
            piece = after.reverse().join(' ');
        }
        for (const word of piece.split(/[\s,;]+/)) if (word) out.push(word);
    }));
    return out;
};
