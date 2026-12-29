(function () {
    'use strict';
    const t = window.t;
    const el = Dom.tag, glyph = Dom.glyph;
    const App = window.App;
    const { ownImageJs, commentUrlJs } = App;

    const IMG_TAG = /\[img\]([^\[\]]*?)\[\/img\]/gi;
    const IMG_LINK = /\.(?:jpe?g|png|gif|webp|avif|bmp)(?:[?#]\S*)?$/i;
    const hostOf = (u) => { try { return new URL(u).hostname.toLowerCase(); } catch (e) { return ''; } };
    const hostMatches = (host, list) => !!host && (list || []).some((d) => host === d || host.endsWith('.' + d));

    function imagesBar(id, me) {
        const part = (tag, cls, suffix) => { const n = el(tag, cls); n.id = id + '-images' + suffix; return n; };
        const root = part('div', 'rt-images cm-images', '');
        root.dataset.place = 'comment';
        root.dataset.labels = '0';
        const bar = el('div', 'rt-images-bar');
        bar.setAttribute('role', 'group');
        bar.setAttribute('aria-labelledby', id + '-images-head');
        const head = part('span', 'rt-images-sr', '-head');
        head.textContent = t.key('js.comments.img_head');
        const add = part('button', 'rt-images-drop', '-add');
        add.type = 'button';
        const icon = glyph('bi-cloud-arrow-up');
        icon.classList.add('rt-images-drop-icon');
        const body = el('span', 'rt-images-drop-body');
        const text = el('span', 'rt-images-drop-text');
        text.textContent = t.key('js.comments.img_drop');
        const hint = part('span', 'rt-images-hint', '-hint');
        hint.textContent = t.key('js.comments.img_hint', { mb: Math.max(1, Math.round((Number(me.images.max_bytes) || 0) / 1048576)) });
        body.append(text, hint);
        add.append(icon, body);
        const mine = part('button', 'btn btn-secondary btn-small rt-images-toggle', '-mine');
        mine.type = 'button';
        mine.setAttribute('aria-expanded', 'false');
        mine.setAttribute('aria-controls', id + '-images-panel');
        mine.append(glyph('bi-collection'), ' ', t.key('js.comments.img_mine'));
        const file = part('input', '', '-file');
        file.type = 'file';
        file.accept = 'image/*';
        file.multiple = true;
        file.hidden = true;
        bar.append(head, add, mine, file);
        const ups = part('ul', 'rt-images-ups', '-ups');
        ups.hidden = true;
        const msg = part('div', 'rt-images-msg', '-msg');
        msg.setAttribute('role', 'alert');
        const say = part('span', 'rt-images-sr', '-say');
        say.setAttribute('aria-live', 'polite');
        const panel = part('div', 'rt-images-panel', '-panel');
        panel.setAttribute('role', 'region');
        panel.setAttribute('aria-labelledby', id + '-images-mine');
        panel.setAttribute('data-esc-layer', '');
        panel.hidden = true;
        root.append(bar, ups, msg, say, panel);
        return root;
    }

    function imageStrip(ta, me) {
        const box = el('div', 'cm-imgs');
        box.hidden = true;
        const max = Number(me.images.max) || 0;
        const found = () => {
            const out = [];
            const re = new RegExp(IMG_TAG.source, 'gi');
            let m;
            while ((m = re.exec(ta.value)) !== null) out.push({ url: m[1].trim(), at: m.index, len: m[0].length });
            return out;
        };
        const removeAt = (i) => {
            const f = found()[i];
            if (!f) return;
            let from = f.at, to = f.at + f.len;
            if (ta.value[to] === ' ') to++;
            else if (from > 0 && ta.value[from - 1] === ' ') from--;
            window.Marks.put(ta, '', from, to);
        };
        const chip = (url, i) => {
            const c = el('span', 'cm-img-chip');
            c.title = url;
            const own = ownImageJs(url, me.images.base || '');
            const host = hostOf(url);
            const copy = !own && hostMatches(host, me.images.hosts);
            if (own || copy) {
                const im = el('img');
                im.alt = '';
                im.decoding = 'async';
                im.referrerPolicy = 'no-referrer';
                im.addEventListener('error', () => im.replaceWith(glyph('bi-image')));
                im.src = url;
                c.appendChild(im);
            } else {
                c.appendChild(glyph('bi-link-45deg'));
            }
            const note = el('span', 'cm-img-chip-note');
            note.append(el('span', 'cm-img-chip-host', own ? t.key('js.comments.img_here') : host),
                el('span', 'cm-img-chip-kind', t.key(own ? 'js.comments.img_kind_own' : (copy ? 'js.comments.img_kind_copy' : 'js.comments.img_kind_link'))));
            c.appendChild(note);
            const x = el('button', 'cm-img-chip-x');
            x.type = 'button';
            x.setAttribute('aria-label', t.key('js.comments.img_remove'));
            x.setAttribute('data-tip', t.key('js.comments.img_remove'));
            x.appendChild(glyph('bi-x-lg'));
            x.addEventListener('click', () => removeAt(i));
            c.appendChild(x);
            return c;
        };
        let last = null;
        const sync = () => {
            const urls = found().map((f) => f.url);
            const sig = urls.join('\n');
            if (sig === last) return;
            last = sig;
            box.textContent = '';
            box.hidden = urls.length === 0;
            if (!urls.length) return;
            urls.forEach((u, i) => box.appendChild(chip(u, i)));
            box.appendChild(el('span', 'cm-imgs-count' + (max && urls.length > max ? ' is-over' : ''), t.key('js.comments.img_count', { n: urls.length, max })));
        };
        ta.addEventListener('input', sync);
        setTimeout(sync, 0);
        return box;
    }

    function pasteImages(ta, me) {
        ta.addEventListener('paste', (e) => {
            const cd = e.clipboardData;
            if (!cd || ta.readOnly || ta.disabled) return;
            const raw = String(cd.getData('text/plain') || '').trim();
            if (!raw || /\s/.test(raw) || commentUrlJs(raw) === null) return;
            const own = ownImageJs(raw, me.images.base || '');
            if (!own && (!me.images.links || !IMG_LINK.test(raw))) return;
            const start = ta.selectionStart, end = ta.selectionEnd;
            const before = ta.value.slice(0, start);
            if (/\[(?:img|url)(?:=[^\]]*)?\]\s*$/i.test(before)) return;
            e.preventDefault();
            const after = ta.value.slice(end);
            const pre = before && !/\s$/.test(before) ? ' ' : '';
            const post = after && !/^\s/.test(after) ? ' ' : '';
            window.Marks.put(ta, pre + '[img]' + raw + '[/img]' + post, start, end);
        });
    }

    const wakeImages = (() => {
        let queued = false;
        const run = () => {
            queued = false;
            document.querySelectorAll('img.cm-img[data-src]').forEach((im) => {
                const src = im.getAttribute('data-src') || '';
                im.removeAttribute('data-src');
                if (/^https?:\/\//i.test(src)) im.src = src;
            });
        };
        return () => {
            if (queued) return;
            queued = true;
            if (typeof window.requestIdleCallback === 'function') window.requestIdleCallback(run, { timeout: 1500 }); else setTimeout(run, 200);
        };
    })();

    Object.assign(App, { imagesBar, imageStrip, pasteImages, wakeImages });
})();
