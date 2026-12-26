(function () {
    'use strict';
    const MIN = 2, WAIT = 250, MOST = 8;
    const answers = {};
    let lists = 0;

    function attach(ta, opts) {
        const known = answers[opts.from] || (answers[opts.from] = new Map());
        let pop = null, names = [], at = -1, typed = 0, sel = 0, timer = 0, flight = false;

        const token = () => {
            if (document.activeElement !== ta || ta.selectionStart !== ta.selectionEnd) return null;
            const m = /(?:^|[^\w@])@((?:[A-Za-z0-9_.-]{0,31}[A-Za-z0-9_])?)$/.exec(ta.value.slice(0, ta.selectionStart));
            return m && m[1].length >= MIN ? { q: m[1].toLowerCase(), at: ta.selectionStart - m[1].length } : null;
        };
        const kept = (q) => {
            for (let n = q.length; n >= MIN; n--) {
                const was = known.get(q.slice(0, n));
                if (was && (n === q.length || was.length < MOST)) return was.filter((name) => name.toLowerCase().startsWith(q));
            }
            return null;
        };
        const close = () => {
            clearTimeout(timer);
            if (pop) {
                pop.remove();
                ['role', 'aria-autocomplete', 'aria-expanded', 'aria-controls', 'aria-activedescendant'].forEach((a) => ta.removeAttribute(a));
            }
            pop = null;
            names = [];
        };
        const mark = () => [...pop.children].forEach((b, i) => {
            b.classList.toggle('active', i === sel);
            b.setAttribute('aria-selected', i === sel ? 'true' : 'false');
            if (i === sel) ta.setAttribute('aria-activedescendant', b.id);
        });
        function pick(name) {
            const add = name + (/^\s/.test(ta.value.slice(at + typed)) ? '' : ' ');
            close();
            window.Marks.put(ta, add, at, at + typed);
        }
        function show(list, tok) {
            close();
            if (!list.length) return;
            names = list;
            at = tok.at;
            typed = tok.q.length;
            sel = Math.min(sel, names.length - 1);
            pop = document.createElement('div');
            pop.className = 'shout-mention-pop' + (opts.cls ? ' ' + opts.cls : '');
            pop.id = 'mention-list-' + (++lists);
            pop.setAttribute('role', 'listbox');
            pop.setAttribute('aria-label', t.key(opts.label));
            names.forEach((name, i) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.id = pop.id + '-' + i;
                b.tabIndex = -1;
                b.className = 'shout-mention-item';
                b.textContent = name;
                b.setAttribute('role', 'option');
                b.addEventListener('mousedown', (e) => { e.preventDefault(); pick(name); });
                pop.appendChild(b);
            });
            opts.host.appendChild(pop);
            ta.setAttribute('role', 'combobox');
            ta.setAttribute('aria-autocomplete', 'list');
            ta.setAttribute('aria-expanded', 'true');
            ta.setAttribute('aria-controls', pop.id);
            mark();
        }
        async function offer() {
            const tok = token();
            if (!tok) { close(); return; }
            const list = kept(tok.q);
            if (list) { show(list, tok); return; }
            if (flight) return;
            flight = true;
            const j = await siteAnswer(APP_API + opts.from + '&q=' + encodeURIComponent(tok.q), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            flight = false;
            if (j.success && Array.isArray(j.names)) known.set(tok.q, j.names.slice(0, MOST).map(String));
            const now = token();
            if (known.has(tok.q) || (now && now.q !== tok.q)) offer();
        }
        ta.addEventListener('input', () => {
            clearTimeout(timer);
            sel = 0;
            if (token()) timer = setTimeout(offer, WAIT); else close();
        });
        ta.addEventListener('blur', () => setTimeout(close, 150));

        return (e) => {
            if (!pop) return false;
            if (e.key === 'Escape') { e.stopPropagation(); close(); }
            else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { sel = (sel + (e.key === 'ArrowDown' ? 1 : names.length - 1)) % names.length; mark(); }
            else if ((e.key === 'Enter' || e.key === 'Tab') && !e.shiftKey && !e.altKey && !e.isComposing) pick(names[sel]);
            else return false;
            e.preventDefault();
            return true;
        };
    }

    window.Mentions = { attach };
})();
