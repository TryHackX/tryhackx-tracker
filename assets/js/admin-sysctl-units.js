(function () {
    'use strict';
    const KIB = 1024, MIB = 1024 * 1024;
    const num = (v) => (v === null || v === undefined || isNaN(v)) ? '—' : t.num(v);

    function humanBytes(b) {
        b = Number(b) || 0;
        if (b <= 0) return '0 B';
        const u = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        let i = 0, v = b;
        while (v >= 1024 && i < u.length - 1) { v /= 1024; i++; }
        if (v >= 100 || i === 0) return String(t.num(v)) + ' ' + u[i];
        return t.dec(v, 2, true) + ' ' + u[i];
    }

    const three = (text) => { const p = String(text).split(' ').map((x) => parseInt(x, 10) || 0); return p.length === 3 ? p : [0, 0, 0]; };

    function shown(unit, raw, page) {
        const all = String(raw ?? '').trim().split(/\s+/).map(Number);
        if (!all[0] && all.length < 2) return '—';
        if (unit === 'packets') return num(all[0]);
        const size = unit === 'pages3' ? page : 1;
        return all.map((n) => humanBytes(n * size)).join(' / ') + ' (' + all.map(num).join(' / ') + ')';
    }

    window.SysctlUnits = { KIB, MIB, num, humanBytes, three, shown };
})();
