(function () {
    'use strict';
    function el(tag, attrs, kids) {
        const node = document.createElement(tag);
        Object.entries(attrs || {}).forEach(([k, v]) => {
            if (v === null || v === undefined || v === false) return;
            if (k === 'className') node.className = v;
            else if (k === 'text') node.textContent = v;
            else if (k === 'htmlFor') node.setAttribute('for', v);
            else if (k === 'dataset') Object.keys(v).forEach((d) => node.setAttribute('data-' + d.replace(/[A-Z]/g, (c) => '-' + c.toLowerCase()), v[d]));
            else if (typeof v === 'function') node.addEventListener(k.slice(2), v);
            else node.setAttribute(k, v === true ? '' : v);
        });
        (Array.isArray(kids) ? kids : [kids]).forEach((c) => { if (c !== null && c !== undefined && c !== false && c !== '') node.appendChild(t.child(c)); });
        return node;
    }
    const tag = (name, cls, text) => el(name, { className: cls || null, text });
    const glyph = (cls) => el('i', { className: 'bi ' + cls, 'aria-hidden': 'true' });
    // The site's own renderer wrote this HTML, from escaped words.
    const rich = (html, cls, name) => { const node = tag(name || 'div', cls); node.innerHTML = html || ''; return node; };
    const iconButton = (name, cls, icon, label, tip) => el(name, { type: name === 'button' ? 'button' : null, className: cls + ' ic-btn', 'aria-label': label, 'data-tip': tip || label }, glyph(icon));
    const debounce = (fn, ms) => {
        let timer = 0;
        const later = (...a) => { clearTimeout(timer); timer = setTimeout(() => fn(...a), ms); };
        later.cancel = () => clearTimeout(timer);
        return later;
    };

    const CONTROLS = 'a[href], button, input, select, textarea, summary, [tabindex]';
    const ROW = '[data-id], [data-key]', idOf = (row) => row.dataset.id || row.dataset.key;
    const TYPED = 'input:not([type="checkbox"]):not([type="radio"]):not([type="button"]), textarea, select';
    const usable = (el) => !!el && el.isConnected && !el.disabled && el.tabIndex >= 0 && el.getClientRects().length > 0;
    const give = (el) => { try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); } };
    const inside = (nodes, sel) => nodes.flatMap((n) => n.nodeType !== 1 ? [] : [...(n.matches(sel) ? [n] : []), ...n.querySelectorAll(sel)]);
    const before = (node) => { const out = []; for (; node; node = node.previousSibling) out.push(node); return out; };

    // The browser takes the focus without a word from what is disabled and from what leaves the page.
    let last = null, left = null, want = null;
    document.addEventListener('focusin', (e) => { last = e.target; left = want = null; });
    document.addEventListener('focusout', (e) => {
        if (e.target.disabled) return;
        const gone = left = e.target;
        last = null;
        setTimeout(() => { if (left === gone) left = null; });
    });
    const nobody = () => !document.activeElement || document.activeElement === document.body;
    const focusHeld = () => nobody() ? last || left : document.activeElement;

    function placeOf(el, box, nodes, skip) {
        const near = el.closest(ROW), rows = inside(nodes, ROW), row = rows.includes(near) ? near : null;
        const line = row ? inside(skip, ROW).length + rows.indexOf(row) : -1;
        const nth = row ? inside([row], CONTROLS).indexOf(el) : inside(skip, CONTROLS).length + inside(nodes, CONTROLS).indexOf(el);
        const typed = el.matches(TYPED), alike = (c) => [...el.classList].filter((name) => c.classList.contains(name)).length;
        return () => {
            if (usable(el)) return el;
            const same = el.id && document.getElementById(el.id);
            if (usable(same)) return same;
            const lines = row ? [...box.querySelectorAll(ROW)] : [];
            const home = row ? lines.find((r) => idOf(r) === idOf(row)) || lines[Math.min(line, lines.length - 1)] || box : box;
            return inside([home], CONTROLS).map((c, i) => [Math.abs(i - nth), -alike(c), i, c]).sort((a, b) => a[0] - b[0] || a[1] - b[1] || a[2] - b[2]).map((x) => x[3]).find((c) => usable(c) && (typed || !c.matches(TYPED))) || null;
        };
    }

    new MutationObserver((records) => {
        const held = last || left;
        if ((!held && !want) || !nobody()) return;
        let gone = held;
        records.forEach((r) => {
            if (r.type === 'attributes') { if (r.target === held && usable(held)) give(held); return; }
            const out = [...r.removedNodes];
            if (!gone || !out.some((n) => n.contains(gone))) return;
            want = held.closest('[role="alert"], [role="status"]') ? null : { find: placeOf(held, r.target, out, before(r.previousSibling)), box: r.target, until: Date.now() + 8000 };
            gone = r.target;
        });
        if (!want || !nobody()) return;
        const to = Date.now() < want.until && (want.find() || want.box.closest('[role="dialog"][tabindex]'));
        if (to) give(to); else if (Date.now() >= want.until) want = null;
    }).observe(document, { childList: true, subtree: true, attributeFilter: ['disabled'] });
    ['pointerdown', 'keydown'].forEach((name) => document.addEventListener(name, () => { want = null; }, true));

    function focusBack(from, box) {
        if (!nobody() && !(box && box.contains(document.activeElement))) return;
        if (usable(from)) give(from);
    }

    const local = "[A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+", label = '[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?';
    const EMAIL = new RegExp('^' + local + '(?:\\.' + local + ')*@(?:' + label + '\\.)+(?:[A-Za-z]{2,}|xn--[A-Za-z0-9-]{2,})$');
    const isEmail = (v) => v.length <= 190 && EMAIL.test(v);
    // navigator.clipboard does not exist on plain HTTP.
    const toClipboard = (text) => navigator.clipboard && window.isSecureContext ? navigator.clipboard.writeText(String(text)) : Promise.reject(new Error('clipboard'));

    const readFile = (file, as) => new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(String(reader.result));
        reader.onerror = () => reject(reader.error || new Error('read'));
        if (as === 'text') reader.readAsText(file); else reader.readAsDataURL(file);
    });
    // Without preventDefault() the browser leaves the page for the file that was dropped.
    function fileDrop(drop, input, took) {
        ['dragenter', 'dragover'].forEach((ev) => drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('dragging'); }));
        ['dragleave', 'drop'].forEach((ev) => drop.addEventListener(ev, () => drop.classList.remove('dragging')));
        drop.addEventListener('drop', (e) => { e.preventDefault(); const f = e.dataTransfer && e.dataTransfer.files[0]; if (f) took(f); });
        drop.addEventListener('keydown', (e) => { if (e.target === drop && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); input.click(); } });
        input.addEventListener('change', () => { const f = input.files[0]; input.value = ''; if (f) took(f); });
    }
    function fileNamed(drop, file, choose, or) {
        drop.classList.toggle('has-file', !!file);
        drop.querySelector('.ipl-drop-main, .emote-drop-main').replaceChildren(...(file ? [file.name + ' · ' + t.bytes(file.size)] : [el('u', null, t.key(choose)), ' ', t.key(or)]));
    }

    const pad2 = (n) => String(n).padStart(2, '0');
    const dayOf = (d) => pad2(d.getDate()) + '.' + pad2(d.getMonth() + 1), hourOf = (d) => pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    const chartTime = (ts) => { const d = new Date(ts * 1000); return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()) + ' ' + hourOf(d); };
    const chartTick = (ts) => { const d = new Date(ts * 1000); return d.getHours() === 0 && d.getMinutes() === 0 ? dayOf(d) : hourOf(d); };
    const chartNumber = (v) => {
        if (v == null) return '';
        const a = Math.abs(v);
        if (a >= 1e9) return t.dec(v / 1e9, 1, true) + 'G';
        if (a >= 1e6) return t.dec(v / 1e6, 1, true) + 'M';
        if (a >= 1e3) return t.dec(v / 1e3, 1, true) + 'k';
        return String(t.dec(v, 2, true));
    };
    const chartAxis = () => ({ stroke: '#8a8a9a', font: '11px system-ui, -apple-system, Segoe UI, sans-serif', ticks: { stroke: '#2a2a3a', width: 1 }, grid: { stroke: 'rgba(255,255,255,0.06)', width: 1 } });
    // points.show wants yes or no, points.filter the indexes: an array from show() turns every marker on.
    const loneIn = (u, series) => {
        const data = u.data[series], s = u.series[series];
        if (s.loneFor !== data) {
            s.loneFor = data;
            s.lone = [];
            for (let i = 0; i < data.length; i++) if (data[i] != null && (i === 0 || data[i - 1] == null) && (i === data.length - 1 || data[i + 1] == null)) s.lone.push(i);
        }
        return s.lone;
    };
    const lonePoints = { show: (u, i) => loneIn(u, i).length > 0, filter: (u, i) => { const a = loneIn(u, i); return a.length ? a : null; }, size: 5 };

    // A drag that begins in the window and ends outside of it clicks the backdrop too.
    function closeOnBackdrop(box, close) {
        let fromBackdrop = false;
        box.addEventListener('pointerdown', (e) => { fromBackdrop = e.target === box; });
        box.addEventListener('click', (e) => { if (e.target === box && fromBackdrop) close(); });
    }

    function animatedClear(input, done) {
        if (!input || input.__clearing) { if (!input && done) done(); return; }
        input.__clearing = true;
        if (input.value.length > 40) input.value = input.value.slice(-40);
        let delay = 55;
        const step = () => {
            if (!input.value.length) { input.__clearing = false; if (done) done(); return; }
            input.value = input.value.slice(0, -1);
            delay = Math.max(7, delay * 0.82);
            setTimeout(step, delay);
        };
        step();
    }

    // A window pulled by its edges, remembered under `key`. Names: `<name>-sized`, `<name>-grip`, `--<name>-w`, `--<name>-h`.
    function resizable(box, o) {
        const host = o.host || box, name = o.name;
        const stored = () => {
            try { const v = JSON.parse(localStorage.getItem(o.key) || 'null'); return v && v.w > 0 ? { w: Number(v.w), h: Number(v.h) || 0 } : null; } catch (e) { return null; }
        };
        const keep = (v) => { try { if (v) localStorage.setItem(o.key, JSON.stringify(v)); else localStorage.removeItem(o.key); } catch (e) { } };
        const fit = (v) => ({
            w: Math.round(Math.min(Math.max(v.w, o.min[0]), window.innerWidth - 24)),
            h: v.h ? Math.round(Math.min(Math.max(v.h, o.min[1]), window.innerHeight - o.gap)) : 0,
        });
        const set = (side, v) => { if (v) host.style.setProperty('--' + name + '-' + side, v + 'px'); else host.style.removeProperty('--' + name + '-' + side); };
        const apply = (v) => {
            const f = v && window.innerWidth >= (o.from || 0) ? fit(v) : null;
            host.classList.toggle(name + '-sized', !!f);
            host.classList.toggle(name + '-sized-h', !!(f && f.h));
            set('w', f && f.w);
            set('h', f && f.h);
            o.reset.hidden = !f;
        };
        const clear = () => { keep(null); apply(null); };
        o.reset.addEventListener('click', clear);
        ['e', 'w', 's', 'se', 'sw'].forEach((dir) => {
            const grip = el('span', { className: name + '-grip ' + name + '-grip-' + dir, 'aria-hidden': 'true' });
            grip.addEventListener('dblclick', clear);
            grip.addEventListener('pointerdown', (e) => {
                if (e.button !== 0) return;
                e.preventDefault();
                const r = box.getBoundingClientRect(), x0 = e.clientX, y0 = e.clientY, before = stored();
                let now = null;
                grip.setPointerCapture(e.pointerId);
                host.classList.add(name + '-resizing');
                const move = (ev) => {
                    const dx = ev.clientX - x0;
                    now = fit({ w: r.width + (dir.includes('e') ? 2 * dx : dir.includes('w') ? -2 * dx : 0),
                                h: dir.includes('s') ? r.height + ev.clientY - y0 : (before ? before.h : 0) });
                    apply(now);
                };
                const up = () => {
                    grip.removeEventListener('pointermove', move);
                    ['pointerup', 'pointercancel'].forEach((ev) => grip.removeEventListener(ev, up));
                    host.classList.remove(name + '-resizing');
                    if (now) keep(now);
                };
                grip.addEventListener('pointermove', move);
                ['pointerup', 'pointercancel'].forEach((ev) => grip.addEventListener(ev, up));
            });
            box.appendChild(grip);
        });
        apply(stored());
        window.addEventListener('resize', () => apply(stored()));
    }

    let askSeq = 0;
    function askInPlace(btn, question, onYes, opts) {
        opts = opts || {};
        const ask = tag('span', 'shout-confirm ' + (opts.box || ''));
        const q = tag('span', 'shout-confirm-q', question);
        q.id = 'ask-q-' + (++askSeq);
        ask.setAttribute('role', 'group');
        ask.setAttribute('aria-labelledby', q.id);
        const yes = tag('button', opts.yes || 'shout-yes', opts.yesText || t.key('js.shout.yes'));
        const no = tag('button', opts.no || 'shout-no', t.key('js.shout.no'));
        yes.type = no.type = 'button';
        yes.setAttribute('aria-describedby', q.id);
        no.setAttribute('aria-describedby', q.id);
        let timer = 0, open = true;
        const wasHidden = btn.hidden, life = Number(opts.life) > 0 ? Number(opts.life) : 5000;

        const finish = (putBack) => {
            if (!open) return;
            open = false;
            clearTimeout(timer);
            document.removeEventListener('pointerdown', onOutside, true);
            document.removeEventListener('keydown', onEsc, true);
            if (opts.host) opts.host.classList.remove('shout-asking');
            if (putBack && ask.parentNode) { ask.remove(); btn.hidden = wasHidden; }
        };
        const back = () => {
            const held = ask.contains(focusHeld());
            finish(true);
            if (held && btn.isConnected) btn.focus();
        };
        const rest = () => {
            if (!open || opts.stay || yes.disabled) return;
            clearTimeout(timer);
            timer = setTimeout(back, ask.querySelector(':focus-visible') ? Math.max(life, 20000) : life);
        };
        function onOutside(e) { if (!ask.contains(e.target) && !window.LangSwap.isSwitch(e.target)) finish(true); }
        function onEsc(e) { if (e.key === 'Escape') { e.preventDefault(); e.stopImmediatePropagation(); finish(true); btn.focus(); } }

        yes.addEventListener('click', async () => {
            yes.disabled = no.disabled = true;
            ask.setAttribute('aria-busy', 'true');
            clearTimeout(timer);
            document.removeEventListener('pointerdown', onOutside, true);
            document.removeEventListener('keydown', onEsc, true);
            if (await onYes(yes) === false) back(); else finish(false);
        });
        no.addEventListener('click', () => { finish(true); btn.focus(); });
        ask.append(q, yes, no);
        if (opts.host) opts.host.classList.add('shout-asking');
        btn.after(ask);
        btn.hidden = true;
        no.focus();
        if (!opts.stay) document.addEventListener('pointerdown', onOutside, true);
        document.addEventListener('keydown', onEsc, true);
        ['focusin', 'keydown'].forEach((name) => ask.addEventListener(name, rest));
        rest();
        return ask;
    }

    function tabRow(bar, sel, selected, choose) {
        const tabs = () => [...bar.querySelectorAll(sel)].filter((b) => !b.hidden && b.getClientRects().length);
        const sync = () => {
            const all = [...bar.querySelectorAll(sel)], none = !all.some(selected);
            all.forEach((b, i) => {
                const on = !!selected(b);
                b.setAttribute('role', 'tab');
                b.setAttribute('aria-selected', String(on));
                b.tabIndex = on || (none && i === 0) ? 0 : -1;
            });
        };
        bar.setAttribute('role', 'tablist');
        bar.addEventListener('keydown', (e) => {
            const step = { ArrowRight: 1, ArrowLeft: -1, Home: 0, End: 0 }[e.key], all = tabs(), at = all.indexOf(document.activeElement);
            if (step === undefined || at === -1) return;
            e.preventDefault();
            const to = all[e.key === 'Home' ? 0 : e.key === 'End' ? all.length - 1 : (at + step + all.length) % all.length];
            to.focus();
            if (!selected(to)) choose(to);
        });
        sync();
        return sync;
    }

    const tips = new WeakMap();
    function pubTip(target, text, opts) {
        if (!target || !document.body) return null;
        opts = opts || {};
        const old = tips.get(target);
        if (old) old.drop();
        const tip = document.createElement('span');
        tip.className = 'pub-tip';
        if (!opts.quiet) tip.setAttribute('role', 'status');
        tip.textContent = text;
        document.body.appendChild(tip);
        const GAP = 6, EDGE = 8;
        const place = () => {
            if (!tip.isConnected) return;
            if (!target.getClientRects().length) { drop(); return; }
            const a = target.getBoundingClientRect();
            const vw = document.documentElement.clientWidth || window.innerWidth;
            tip.style.left = '0px'; tip.style.top = '0px';
            tip.style.whiteSpace = ''; tip.style.width = '';
            let w = tip.offsetWidth;
            const most = Math.min(420, vw - 2 * EDGE);
            if (w > most) { tip.style.whiteSpace = 'normal'; tip.style.width = most + 'px'; w = tip.offsetWidth; }
            const h = tip.offsetHeight;
            const left = Math.max(EDGE, Math.min(a.left + a.width / 2 - w / 2, vw - EDGE - w));
            const below = a.top - GAP - h < EDGE;
            tip.style.left = Math.round(left) + 'px';
            tip.style.top = Math.round(below ? a.bottom + GAP : a.top - GAP - h) + 'px';
            tip.classList.toggle('pub-tip-below', below);
        };
        const onMove = () => requestAnimationFrame(place);
        let hideTimer = 0, goneTimer = 0;
        const drop = () => {
            clearTimeout(hideTimer); clearTimeout(goneTimer);
            window.removeEventListener('scroll', onMove, true);
            window.removeEventListener('resize', onMove);
            document.removeEventListener('langswap', onMove);
            tip.remove();
            if (tips.get(target) === entry) tips.delete(target);
        };
        const entry = { tip, drop, say: (s) => { tip.textContent = s; place(); } };
        tips.set(target, entry);
        place();
        window.addEventListener('scroll', onMove, true);
        window.addEventListener('resize', onMove);
        document.addEventListener('langswap', onMove);
        requestAnimationFrame(() => tip.classList.add('show'));
        if (!opts.hold) hideTimer = setTimeout(() => { tip.classList.remove('show'); goneTimer = setTimeout(drop, 250); }, opts.ms || 1800);
        return entry;
    }

    document.addEventListener('paste', (e) => {
        const f = e.target, given = e.clipboardData ? e.clipboardData.getData('text') : '';
        if (e.defaultPrevented || !(f.maxLength > 0) || given.length <= f.maxLength - f.value.length + f.selectionEnd - f.selectionStart) return;
        pubTip(f, t.key('js.common.paste_cut', { max: f.maxLength }), { ms: 6000 });
    });

    let cur = null, timer = 0, waiting = null;
    const textOf = (el) => el.getAttribute('data-tip') || (el.hasAttribute('data-tip') ? el.getAttribute('aria-label') : el.title) || '';
    const tipEl = (x) => (x && x.closest ? x.closest('[data-tip]') : null);
    const hide = () => {
        clearTimeout(timer);
        timer = 0; waiting = null;
        if (cur) { if (cur.entry) cur.entry.drop(); cur = null; }
    };
    const show = (el) => {
        const text = textOf(el);
        if (!text || !el.isConnected || text === el.textContent.trim()) return;
        hide();
        cur = { el, entry: pubTip(el, text, { hold: true, quiet: true }) };
    };
    document.addEventListener('pointerover', (e) => {
        if (e.pointerType === 'touch') return;
        const el = tipEl(e.target);
        if (!el || (cur && cur.el === el) || waiting === el || el.dataset.armed === '1') return;
        hide();
        waiting = el;
        timer = setTimeout(() => { timer = 0; waiting = null; show(el); }, 350);
    });
    document.addEventListener('pointerout', (e) => {
        const el = tipEl(e.target);
        if (!el || (e.relatedTarget && el.contains(e.relatedTarget))) return;
        if ((cur && cur.el === el) || waiting === el) hide();
    });
    document.addEventListener('focusin', (e) => {
        const el = tipEl(e.target) || (e.target.matches('button[title], a[title], summary[title]') ? e.target : null);
        if (!el || el.dataset.armed === '1') return;
        if (el.matches(':focus-visible')) show(el);
    });
    document.addEventListener('focusout', (e) => { if (cur && cur.el.contains(e.target)) hide(); });
    document.addEventListener('pointerdown', hide, true);
    document.addEventListener('keydown', (e) => { if (['Escape', 'Enter', ' '].includes(e.key)) hide(); }, true);
    document.addEventListener('langswap', () => {
        if (!cur || !cur.entry) return;
        if (!cur.el.isConnected) { hide(); return; }
        const text = textOf(cur.el);
        if (text) cur.entry.say(text);
    });

    window.Charts = { time: chartTime, tick: chartTick, number: chartNumber, axis: chartAxis, points: lonePoints };
    window.Dom = { el, tag, glyph, rich, iconButton, debounce, isEmail, toClipboard, readFile, fileDrop, fileNamed, animatedClear, resizable };
    Object.assign(window, { focusHeld, focusBack, placeOf, askInPlace, closeOnBackdrop, tabRow, pubTip });
})();
