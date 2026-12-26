(function () {
    'use strict';

    const SWAP = { '@': 'a', '4': 'a', '3': 'e', '1': 'i', '!': 'i', '0': 'o', '5': 's', '$': 's', '7': 't' };
    const core = (text) => text.toLowerCase().replace(/^[^\p{L}@$]+|[^\p{L}]+$/gu, '').replace(/[@4310!5$7]/g, (c) => SWAP[c]).replace(/[^\p{L}]+/gu, '');
    const size = (text) => [...text].length;

    function hasName(password, names) {
        const plain = password.toLowerCase(), bare = core(password);
        return names.some((given) => {
            const name = given.trim().split('@')[0].toLowerCase(), letters = core(name);
            return (size(name) >= 4 && (plain.includes(name) || (size(letters) >= 4 && bare.includes(letters)))) || (letters !== '' && bare === letters);
        });
    }
    function isPopular(password, list) {
        const plain = password.toLowerCase();
        return [plain, plain.replace(/[0-9!@#$%^&*()_\-+=.,;:?/]+$/, ''), core(password)].some((form) => form !== '' && list.has(form));
    }
    const RULES = {
        length: (p, o) => size(p) >= o.min && size(p) <= 200,
        lower: (p) => /[a-z]/.test(p),
        upper: (p) => /[A-Z]/.test(p),
        digit: (p) => /[0-9]/.test(p),
        special: (p) => /[^a-zA-Z0-9]/.test(p),
        common: (p, o) => p !== '' && !(o.list && isPopular(p, o.list)),
        name: (p, o) => p !== '' && !hasName(p, o.names),
    };

    const files = {};
    const popular = (src) => files[src] ||= fetch(src).then((r) => (r.ok ? r.text() : Promise.reject(r.status)))
        .then((text) => new Set(text.split('\n').filter(Boolean)));

    const checks = new Map();
    function bind(box) {
        const input = document.getElementById(box.dataset.for);
        if (!input || checks.has(input)) return;
        const items = [...box.querySelectorAll('.pw-req')], bar = box.querySelector('.pw-bar span');
        const from = (box.dataset.fields || '').split(' ').filter(Boolean).map((id) => document.getElementById(id)).filter(Boolean);
        let list = null;
        const about = () => ({ min: Number(box.dataset.min), list, names: JSON.parse(box.dataset.names || '[]').concat(from.map((f) => f.value)) });
        const sync = () => {
            const p = input.value, o = about();
            let met = 0;
            if ('optional' in box.dataset) box.hidden = p === '';
            for (const item of items) {
                const rule = item.dataset.rule, ok = RULES[rule](p, o) && !(rule === 'common' && !list);
                item.classList.toggle('ok', ok);
                item.classList.toggle('wait', rule === 'common' && !list && p !== '');
                met += ok ? 1 : 0;
            }
            const of = items.filter((i) => !i.hidden).length;
            bar.style.width = (of ? met / of : 1) * 100 + '%';
            box.dataset.met = p === '' ? '' : met === of ? 'all' : met > of / 2 ? 'most' : 'few';
        };
        const load = () => {
            if (list || !box.dataset.list) return;
            popular(box.dataset.list).then((got) => { list = got; }, () => { items.forEach((i) => { if (i.dataset.rule === 'common') i.hidden = true; }); }).then(sync);
        };
        input.addEventListener('focus', load, { once: true });
        input.addEventListener('input', () => { load(); sync(); });
        from.forEach((f) => f.addEventListener('input', sync));
        input.setAttribute('aria-describedby', [input.getAttribute('aria-describedby'), box.id].filter(Boolean).join(' '));
        checks.set(input, { sync: () => { load(); sync(); }, issues: () => items.map((i) => i.dataset.rule).filter((rule) => !RULES[rule](input.value, about())) });
        sync();
    }
    function bindMatch(note) {
        const first = document.getElementById(note.dataset.for), again = document.getElementById(note.dataset.repeat);
        if (!first || !again) return;
        const sync = () => {
            const same = again.value === first.value, started = first.value.startsWith(again.value) && document.activeElement === again;
            note.dataset.is = again.value === '' ? '' : same ? 'same' : started ? '' : 'other';
        };
        [first, again].forEach((f) => ['input', 'blur'].forEach((name) => f.addEventListener(name, sync)));
    }

    function show(eye, on) {
        const input = eye.parentElement.querySelector('input');
        input.type = on ? 'text' : 'password';
        input.spellcheck = !on;
        input.setAttribute('autocapitalize', 'off');
        eye.setAttribute('aria-pressed', String(on));
    }
    const hide = (root) => root.querySelectorAll('.pw-eye[aria-pressed="true"]').forEach((eye) => show(eye, false));
    document.addEventListener('click', (e) => {
        const eye = e.target.closest ? e.target.closest('.pw-eye') : null;
        if (!eye) return;
        show(eye, eye.getAttribute('aria-pressed') !== 'true');
        eye.parentElement.querySelector('input').focus({ preventScroll: true });
    });
    document.addEventListener('submit', (e) => hide(e.target), true);
    document.addEventListener('hidden.bs.modal', (e) => hide(e.target));
    window.addEventListener('pagehide', () => hide(document));

    function field(input) {
        const holder = document.createElement('span'), eye = document.createElement('button');
        holder.className = 'pw-field';
        eye.type = 'button';
        eye.className = 'pw-eye';
        eye.setAttribute('aria-pressed', 'false');
        eye.setAttribute('aria-label', window.t.key('js.common.pw_show'));
        eye.title = window.t.key('js.common.pw_show');
        for (const name of ['bi bi-eye', 'bi bi-eye-slash']) {
            const icon = document.createElement('i');
            icon.className = name;
            icon.setAttribute('aria-hidden', 'true');
            eye.appendChild(icon);
        }
        holder.append(input, eye);
        return holder;
    }

    window.Passwords = {
        field,
        ok: (input) => !checks.has(input) || checks.get(input).issues().length === 0,
        sync: (input) => { if (checks.has(input)) checks.get(input).sync(); },
        judge: { hasName, isPopular },
    };
    const start = () => {
        document.querySelectorAll('.pw-check').forEach(bind);
        document.querySelectorAll('.pw-match').forEach(bindMatch);
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
