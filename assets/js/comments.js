(function () {
    'use strict';
    const t = window.t;
    const el = Dom.tag, glyph = Dom.glyph;
    const App = window.App;
    const { imagesBar, imageStrip, pasteImages, visibleChars, wakeImages } = App;

    const hooks = [];

    const iconBtn = (cls, icon, name, tip) => Dom.iconButton('button', cls, icon, name, tip);
    const profileHref = window.profileHref;
    const tip = (anchor, text) => window.pubTip(anchor, text);

    function buildEditor(id, me, placeholder) {
        const wrap = el('div', 'cm-editor-wrap');
        const ed = el('div', 'rt-editor cm-editor');
        const tabs = el('div', 'rt-tabs');
        const write = el('button', 'rt-tab active', t.key('js.comments.write'));
        write.type = 'button'; write.dataset.rt = 'write';
        const prev = el('button', 'rt-tab', t.key('js.comments.preview'));
        prev.type = 'button'; prev.dataset.rt = 'preview';
        const count = el('span', 'rt-counter');
        count.id = id + '-count';
        const fmt = el('input');
        fmt.type = 'hidden'; fmt.id = id + '-format'; fmt.value = 'bbcode';
        tabs.append(write, prev, count, fmt);
        const tools = el('div', 'rt-tools');
        tools.id = id + '-tools';
        tools.setAttribute('role', 'toolbar');
        tools.setAttribute('aria-label', t.key('js.comments.toolbar'));
        const group = (items) => {
            const g = el('span', 'rt-tool-group');
            items.forEach(([md, icon, title]) => {
                const b = el('button');
                b.type = 'button';
                b.dataset.md = md;
                b.title = title;
                b.setAttribute('aria-label', title);
                b.appendChild(glyph(icon));
                g.appendChild(b);
            });
            return g;
        };
        tools.appendChild(group([['bold', 'bi-type-bold', t.key('js.comments.tb_bold')], ['italic', 'bi-type-italic', t.key('js.comments.tb_italic')],
                                 ['underline', 'bi-type-underline', t.key('js.comments.tb_underline')], ['strike', 'bi-type-strikethrough', t.key('js.comments.tb_strike')]]));
        const blocks = [];
        if (me.links) blocks.push(['link', 'bi-link-45deg', t.key('js.comments.tb_link')], ['magnet', 'bi-magnet', t.key('js.comments.tb_magnet')]);
        blocks.push(['quote', 'bi-quote', t.key('js.comments.tb_quote')], ['spoiler', 'bi-eye-slash', t.key('js.comments.tb_spoiler')], ['code', 'bi-code-slash', t.key('js.comments.tb_code')]);
        tools.appendChild(group(blocks));
        if (me.picker) {
            const g = el('span', 'rt-tool-group rt-tool-emoji');
            const b = el('button', 'rt-emoji-btn');
            b.type = 'button';
            b.id = id + '-emoji';
            const name = t.key(me.picker.emotes ? 'js.comments.emoji_emotes' : 'js.comments.emoji');
            b.title = name;
            b.setAttribute('aria-label', name);
            b.setAttribute('aria-haspopup', 'dialog');
            b.setAttribute('aria-expanded', 'false');
            b.dataset.emojiFor = 'comment';
            b.dataset.emojiFiles = JSON.stringify(me.picker.files || {});
            b.dataset.emojiFa = me.picker.fa || 'off';
            b.dataset.emojiFaV = me.picker.fa_v || '';
            b.dataset.emotes = me.picker.emotes ? '1' : '0';
            b.dataset.stickers = '0';
            b.dataset.emotesPage = me.picker.emotes_page ? '1' : '0';
            b.appendChild(glyph('bi-emoji-smile'));
            g.appendChild(b);
            tools.appendChild(g);
        }
        const ta = el('textarea', 'cm-textarea');
        ta.id = id;
        ta.rows = 3;
        ta.maxLength = Number(me.source_max) || 2000;
        ta.placeholder = placeholder;
        ta.setAttribute('aria-label', placeholder);
        ta.setAttribute('dir', 'auto');
        if (!me.links) {
            ta.addEventListener('keydown', (e) => {
                if ((e.ctrlKey || e.metaKey) && !e.altKey && String(e.key || '').toLowerCase() === 'k') e.stopImmediatePropagation();
            });
        }
        const pv = el('div', 'rt-preview rt-body cm-preview');
        pv.id = id + '-preview';
        pv.hidden = true;
        ed.append(tabs, tools, ta, pv);
        const help = el('div', 'form-hint cm-help');
        help.id = id + '-help';
        help.setAttribute('aria-live', 'polite');
        wrap.append(ed);
        if (me.images) {
            if (me.images.upload) wrap.append(imagesBar(id, me));
            wrap.append(imageStrip(ta, me));
            pasteImages(ta, me);
        }
        wrap.append(help);
        return { wrap, ta };
    }

    function mountEditor(id, me) {
        const max = Number(me.max) || 500;
        const img = me.images ? { base: me.images.base || '', remote: !!me.images.links } : null;
        window.RichText.mount(id, { previewFor: 'comment', measure: (text) => ({ used: visibleChars(text, !!me.links, img), limit: max }) });
    }

    const mentions = (ta, host) => window.Mentions.attach(ta, { from: 'shout_mentions&for=comment', label: 'js.comments.mention_list', host, cls: 'cm-mention-pop' });

    function section(json, hash, opts) {
        const info = json && json.comments;
        if (!info) return null;
        let target = 0;
        const hm = /^#comment-(\d{1,19})$/.exec(location.hash || '');
        if (hm) target = Number(hm[1]);
        const sec = el('details', 'rt-collapse info-section info-comments');
        sec.id = 'info-comments';
        sec.open = !!info.expanded || target > 0 || !!(opts && opts.open);
        sec.dataset.hash = hash;
        const sum = el('summary', 'cm-summary');
        const headText = el('span', 'cm-head-text');
        sum.append(glyph('bi-chevron-right disc-chev'), glyph('bi-chat-left-text cm-head-icon'), headText);
        sec.appendChild(sum);
        const body = el('div', 'cm-section-body');
        sec.appendChild(body);
        let count = Number(info.count) || 0;
        const drawHead = () => { headText.textContent = count > 0 ? t.key('js.comments.heading', { n: count }) : t.key('js.comments.heading_none'); };
        drawHead();
        if (!info.view) {
            body.appendChild(el('p', 'text-muted cm-hidden-note', t.key('js.comments.members_only')));
            return sec;
        }
        const pendingNote = el('p', 'cm-pending-note', '');
        pendingNote.hidden = true;
        const button = (cls, words) => { const b = el('button', 'btn btn-secondary btn-small ' + cls, words); b.type = 'button'; b.hidden = true; return b; };
        const earlierBtn = button('cm-earlier', t.key('js.comments.earlier')), laterBtn = button('cm-later', t.key('js.comments.later'));
        const list = el('div', 'cm-list');
        const spoken = el('p', 'pm-sr');
        spoken.setAttribute('role', 'status');
        const empty = el('p', 'text-muted cm-empty', t.key('js.comments.none_yet'));
        empty.hidden = true;
        const status = el('p', 'text-muted cm-status', t.key('js.common.loading'));
        const compose = el('div', 'cm-compose');
        body.append(spoken, pendingNote, earlierBtn, list, laterBtn, empty, status, compose);
        if ('MutationObserver' in window) new MutationObserver(wakeImages).observe(body, { childList: true, subtree: true });

        let loaded = false, loading = false, me = null, pending = 0;
        const nodes = new Map(), threads = new Map(), folded = new Set();
        const draftKey = (id) => 'comment:' + hash + ':' + Number(id);
        let depth = 0, openRp = 0;

        const threadsOf = () => [...list.querySelectorAll(':scope > .cm-thread')];
        const setCount = (n) => { count = Math.max(0, Number(n) || 0); drawHead(); };
        const syncEmpty = () => { empty.hidden = threadsOf().length > 0; };
        const setPending = (n) => {
            if (n !== undefined) pending = Math.max(0, Number(n) || 0);
            pendingNote.hidden = pending === 0;
            pendingNote.textContent = t.key('js.comments.pending_note', { n: pending });
        };
        const tell = (word) => { spoken.textContent = word; };
        const standAt = (art) => { const to = art || sum; if (art) art.tabIndex = -1; to.focus({ preventScroll: true }); };
        const lost = (b) => b.hidden && (document.activeElement === b || document.activeElement === document.body);
        const edge = (last) => { const all = threadsOf(); return all.length ? Number(all[last ? all.length - 1 : 0].dataset.id) : 0; };

        async function load(from) {
            if (loading) return;
            const { before, after } = from || {}, aim = before || after ? 0 : target;
            loading = true;
            earlierBtn.disabled = laterBtn.disabled = true;
            const j = await getJson('comment_list&hash=' + encodeURIComponent(hash) + (before ? '&before=' + before : after ? '&after=' + after : aim ? '&find=' + aim : ''));
            loading = false;
            earlierBtn.disabled = laterBtn.disabled = false;
            if (!sec.isConnected) return;
            if (!j || !j.success) {
                status.hidden = false;
                status.textContent = (j && j.message) || t.key('js.comments.load_failed');
                return;
            }
            status.hidden = true;
            depth = Math.max(0, Number(j.reply_depth) || 0);
            const rows = Array.isArray(j.rows) ? j.rows : [];
            if (!before && !after) {
                list.textContent = '';
                nodes.clear();
                threads.clear();
            }
            const frag = document.createDocumentFragment();
            rows.forEach((r) => frag.appendChild(drawThread(r)));
            if (before) list.insertBefore(frag, list.firstChild); else list.appendChild(frag);
            threads.forEach((th) => syncThread(th));
            if (!after) earlierBtn.hidden = !j.earlier;
            if (!before) laterBtn.hidden = !j.later;
            if (before || after) {
                tell(t.key('js.comments.loaded', { n: rows.length }));
                if (rows.length && lost(before ? earlierBtn : laterBtn)) standAt(nodes.get(Number(rows[0].id)).art);
            }
            setCount(j.count);
            setPending(j.pending);
            if (!me) { me = j.me || {}; drawComposer(); }
            syncEmpty();
            loaded = true;
            if (!before && !after && openRp) {
                const was = openRp;
                openRp = 0;
                const n = nodes.get(was);
                if (n && n.row.can_reply) openReply(n.row);
            }
            if (aim) land(aim, j.found === 'gone');
        }

        function land(id, gone) {
            target = 0;
            try { history.replaceState(history.state, '', location.pathname + location.search); } catch (e) { }
            if (gone) {
                if (!body.querySelector('.cm-gone-note')) body.prepend(el('p', 'cm-pending-note cm-gone-note', t.key('js.comments.gone')));
                sec.scrollIntoView({ block: 'nearest' });
                return;
            }
            const n = nodes.get(id);
            if (!n) return;
            const th = threads.get(n.root);
            if (th && th.folded) setFold(th, false);
            n.art.classList.add('cm-target');
            n.art.scrollIntoView({ block: 'center' });
            setTimeout(() => n.art.classList.remove('cm-target'), 4000);
        }

        earlierBtn.addEventListener('click', () => load({ before: edge(false) }));
        laterBtn.addEventListener('click', () => load({ after: edge(true) }));

        const late = setInterval(() => {
            if (!sec.isConnected) { clearInterval(late); return; }
            list.querySelectorAll('.cm-acts [data-until]').forEach((b) => { if (Number(b.dataset.until) <= Date.now() && !b.closest('.cm-row').dataset.editing) b.remove(); });
        }, 2000);
        const until = (b, left) => { if (Number(left) > 0) b.dataset.until = String(Date.now() + left * 1000); };

        const nameOf = (r) => {
            if (!r || r.tomb) return '';
            if (r.guest) return r.guest_tag ? t.key('js.comments.guest_named', { tag: r.guest_tag }) : t.key('js.comments.guest');
            if (r.gone || !r.user) return t.key('js.comments.deleted_account');
            return '@' + r.user;
        };

        function drawThread(r) {
            const n = drawNode(r, 0, list, true);
            const node = n.node;
            node.classList.add('cm-thread');
            node.id = 'cm-thread-' + r.id;
            const bar = el('div', 'cm-thread-bar');
            const fold = el('button', 'btn btn-secondary btn-small cm-fold');
            fold.type = 'button';
            fold.id = 'cm-fold-' + r.id;
            fold.setAttribute('aria-controls', n.kids.id);
            bar.appendChild(fold);
            bar.hidden = true;
            node.insertBefore(bar, n.kids);
            const more = el('button', 'btn btn-secondary btn-small cm-more');
            more.type = 'button';
            more.id = 'cm-more-' + r.id;
            more.hidden = true;
            node.appendChild(more);
            n.kids.classList.toggle('cm-kids-flat', depth === 0);
            const th = { root: Number(r.id), n, bar, fold, more, last: 0, more_n: 0, folded: folded.has(Number(r.id)), busy: false };
            threads.set(Number(r.id), th);
            fold.addEventListener('click', () => setFold(th, !th.folded));
            more.addEventListener('click', () => loadMore(th));
            const tr = r.thread || {};
            (Array.isArray(tr.rows) ? tr.rows : []).forEach((x) => placeReply(x));
            th.last = Number(tr.last) || 0;
            th.more_n = Math.max(0, Number(tr.more) || 0);
            syncThread(th);
            return node;
        }

        function drawNode(r, level, box, isRoot) {
            const node = el('div', 'cm-node');
            node.id = 'cm-node-' + r.id;
            node.dataset.id = String(r.id);
            const kids = el('div', 'cm-kids');
            kids.id = 'cm-kids-' + r.id;
            const entry = { row: r, node, art: null, kids, box, level, root: isRoot ? Number(r.id) : Number(r.root || 0), isRoot: !!isRoot };
            nodes.set(Number(r.id), entry);
            entry.art = r.tomb ? drawTomb(r) : drawRow(r);
            node.append(entry.art, kids);
            return entry;
        }

        function placeReply(x) {
            const id = Number(x.id);
            if (!id || nodes.has(id)) return;
            const rootN = nodes.get(Number(x.root));
            if (!rootN) return;
            const p = nodes.get(Number(x.parent)) || rootN;
            const want = Math.min(Number(x.depth) || 1, depth);
            let box, level;
            if (p.level < want) { box = p.kids; level = p.level + 1; }
            else if (p.isRoot) { box = p.kids; level = 0; }
            else { box = p.box; level = p.level; }
            const entry = drawNode(x, level, box, false);
            let before = null;
            for (const c of box.children) {
                if (c.classList.contains('cm-node') && Number(c.dataset.id) > id) { before = c; break; }
            }
            box.insertBefore(entry.node, before);
        }

        function drawTomb(r) {
            const art = el('article', 'cm-row cm-tomb');
            art.id = 'comment-' + r.id;
            art.dataset.id = String(r.id);
            art.appendChild(el('span', 'cm-tomb-text', t.key(r.tomb === 'removed' ? 'js.comments.tomb_removed' : 'js.comments.tomb_deleted')));
            return art;
        }

        function swapRow(r) {
            const n = nodes.get(Number(r.id));
            if (!n) return;
            n.row = r;
            const art = r.tomb ? drawTomb(r) : drawRow(r);
            n.art.replaceWith(art);
            n.art = art;
            const th = threads.get(n.root);
            if (th) syncThread(th);
        }

        const hasKids = (id) => { for (const x of nodes.values()) if (Number(x.row.parent) === id) return true; return false; };

        function removeNode(id, tomb) {
            let n = nodes.get(Number(id));
            if (!n) return;
            const box = rpBoxes.get(Number(id));
            if (box) { box.remove(); rpBoxes.delete(Number(id)); }
            window.Drafts.drop(draftKey(id));
            if (openRp === Number(id)) openRp = 0;
            if (tomb) {
                swapRow(Object.assign({}, n.row, { tomb, status: 'deleted', can_reply: false, can_edit: false, can_delete: null, can_report: false }));
                return;
            }
            const root = n.root;
            for (;;) {
                const parent = n.isRoot ? 0 : Number(n.row.parent);
                if (openRp === Number(n.row.id)) openRp = 0;
                n.node.remove();
                nodes.delete(Number(n.row.id));
                if (n.isRoot) { threads.delete(Number(n.row.id)); break; }
                const p = nodes.get(parent);
                if (!p || !p.row.tomb || hasKids(parent)) break;
                n = p;
            }
            const th = threads.get(root);
            if (th) syncThread(th);
        }

        function removed(id, j) {
            const rows = () => [...list.querySelectorAll('.cm-row')], n = nodes.get(Number(id)), at = n ? rows().indexOf(n.art) : -1;
            const mine = n && (document.activeElement === document.body || n.art.contains(document.activeElement));
            removeNode(id, j.tomb || '');
            setCount(j.count);
            setPending(j.pending);
            syncEmpty();
            tell(t.key('js.comments.deleted'));
            if (mine) standAt(rows()[at] || rows()[at - 1]);
        }

        function syncThread(th) {
            if (!th.n.node.isConnected && !th.n.node.parentNode) return;
            let drawn = 0;
            for (const x of nodes.values()) if (!x.isRoot && x.root === th.root && !x.row.tomb) drawn++;
            const any = th.n.kids.querySelector(':scope > .cm-node') !== null;
            const total = drawn + th.more_n;
            th.bar.hidden = !any;
            th.n.kids.hidden = th.folded;
            th.fold.setAttribute('aria-expanded', th.folded ? 'false' : 'true');
            th.fold.textContent = '';
            th.fold.append(glyph(th.folded ? 'bi-chevron-down' : 'bi-chevron-up'),
                           th.folded ? (total === 1 ? t.key('js.comments.fold_show_one') : t.key('js.comments.fold_show', { n: total })) : t.key('js.comments.fold_hide'));
            th.more.hidden = th.folded || th.more_n <= 0;
            th.more.textContent = th.more_n === 1 ? t.key('js.comments.more_replies_one') : t.key('js.comments.more_replies', { n: th.more_n });
            th.n.node.classList.toggle('cm-folded', th.folded);
        }

        function setFold(th, on) {
            th.folded = !!on;
            if (th.folded) folded.add(th.root); else folded.delete(th.root);
            syncThread(th);
        }

        async function loadMore(th) {
            if (th.busy) return;
            th.busy = true;
            th.more.disabled = true;
            const j = await getJson('comment_list&hash=' + encodeURIComponent(hash) + '&thread=' + th.root + '&after=' + th.last);
            th.busy = false;
            th.more.disabled = false;
            if (!j || !j.success) { tip(th.more, (j && j.message) || t.key('js.comments.load_failed')); return; }
            if (j.reply_depth !== undefined) depth = Math.max(0, Number(j.reply_depth) || 0);
            const rows = Array.isArray(j.rows) ? j.rows : [];
            rows.forEach((x) => placeReply(x));
            th.last = Math.max(th.last, Number(j.last) || 0);
            th.more_n = Math.max(0, Number(j.more) || 0);
            setCount(j.count);
            syncThread(th);
            tell(t.key('js.comments.loaded', { n: rows.length }));
            if (rows.length && lost(th.more)) standAt(nodes.get(Number(rows[0].id)).art);
        }

        const rpBoxes = new Map();

        function openReply(r) {
            const id = Number(r.id);
            const n = nodes.get(id);
            if (!n || !me) return;
            if (openRp && openRp !== id) closeReply(openRp, false);
            const th = threads.get(n.root);
            if (th && th.folded && !n.isRoot) setFold(th, false);
            let box = rpBoxes.get(id);
            if (!box || !box.isConnected) box = buildReply(r);
            if (box.parentNode !== n.node || box.previousElementSibling !== n.art) n.art.after(box);
            box.hidden = false;
            box.dataset.escAt = String(Date.now());
            openRp = id;
            const btn = n.art.querySelector('.cm-reply');
            if (btn) btn.setAttribute('aria-expanded', 'true');
            const ta = box.querySelector('textarea');
            if (ta) {
                ta.focus();
                try { ta.setSelectionRange(ta.value.length, ta.value.length); } catch (e) { }
            }
        }

        function closeReply(id, refocus) {
            const box = rpBoxes.get(Number(id));
            if (box) { box.hidden = true; delete box.dataset.escAt; }
            if (openRp === Number(id)) openRp = 0;
            const n = nodes.get(Number(id));
            const btn = n && n.art ? n.art.querySelector('.cm-reply') : null;
            if (btn) {
                btn.setAttribute('aria-expanded', 'false');
                if (refocus && btn.isConnected) btn.focus();
            }
        }

        function sends(ta, btn, msg, endpoint, more, done, keys) {
            const go = async () => {
                if (btn.disabled) return;
                const body = ta.value.trim();
                if (!body) { msg.textContent = t.key('js.comments.empty'); ta.focus(); return; }
                if (window.ImagesEditor && window.ImagesEditor.busy(ta)) { msg.textContent = t.key('js.images.wait_uploads'); return; }
                const j = await window.Antispam.write(endpoint, Object.assign({ body }, more()), { button: btn, msg, error: 'js.comments.failed', solveFirst: !!me.guest && !!me.captcha });
                if (j) done(j, body);
            };
            btn.addEventListener('click', go);
            ta.addEventListener('keydown', (e) => {
                if (keys && keys(e)) return;
                if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); go(); }
            });
        }

        function buildReply(r) {
            const id = Number(r.id);
            const box = el('div', 'cm-reply-box');
            box.id = 'cm-rp-box-' + id;
            box.dataset.escLayer = '1';
            const head = el('div', 'cm-reply-head');
            head.appendChild(el('span', 'cm-reply-to-label', t.key('js.comments.replying_to', { name: nameOf(r) })));
            const x = iconBtn('btn btn-secondary btn-small cm-reply-x', 'bi-x-lg', t.key('js.comments.reply_cancel'));
            head.appendChild(x);
            let note = null;
            if (me.guest) note = el('p', 'text-muted cm-as cm-reply-as', t.key(me.review ? 'js.comments.as_guest_review' : 'js.comments.as_guest'));
            else if (me.links && me.links_text) note = el('p', 'form-hint cm-hint cm-reply-as', t.key('js.comments.links_text', { days: me.new_days || '' }));
            const taId = 'cm-rp-' + id;
            const { wrap, ta } = buildEditor(taId, me, t.key(me.mentions ? 'js.comments.reply_placeholder' : 'js.comments.reply_placeholder_plain'));
            ta.rows = 2;
            const foot = el('div', 'cm-reply-foot');
            const send = el('button', 'btn btn-small cm-reply-send', t.key('js.comments.reply'));
            send.type = 'button';
            const msg = el('span', 'text-muted cm-reply-msg');
            msg.setAttribute('aria-live', 'polite');
            foot.append(send, msg);
            box.append(head);
            if (note) box.append(note);
            box.append(wrap, foot);
            const n = nodes.get(id);
            n.art.after(box);
            rpBoxes.set(id, box);
            mountEditor(taId, me);
            window.Drafts.bind(ta, draftKey(id));
            x.addEventListener('click', () => closeReply(id, true));
            box.addEventListener('esclayer:close', () => closeReply(id, true));
            sends(ta, send, msg, 'comment_post', () => ({ hash, parent: id }), (j, body) => {
                setCount(j.count);
                const btn = nodes.get(id) && nodes.get(id).art.querySelector('.cm-reply');
                if (window.Drafts.sent(ta, body)) {
                    box.remove();
                    rpBoxes.delete(id);
                    if (openRp === id) openRp = 0;
                    if (btn) btn.setAttribute('aria-expanded', 'false');
                }
                if (j.comment && !j.pending) {
                    tell(t.key('js.comments.added'));
                    placeReply(j.comment);
                    const pn = nodes.get(id);
                    const th = pn ? threads.get(pn.root) : null;
                    if (th) {
                        if (th.folded) setFold(th, false);
                        if (th.more_n <= 0) th.last = Math.max(th.last, Number(j.comment.id) || 0);
                        syncThread(th);
                    }
                    const row = document.getElementById('comment-' + j.comment.id);
                    if (row) {
                        row.classList.add('cm-target');
                        try { row.scrollIntoView({ block: 'nearest' }); } catch (e) { }
                        setTimeout(() => row.classList.remove('cm-target'), 2500);
                    }
                } else if (btn) {
                    tip(btn, j.message || '');
                }
            }, me.mentions ? mentions(ta, box) : null);
            return box;
        }

        function drawRow(r) {
            const row = el('article', 'cm-row' + (r.own ? ' cm-own' : '') + (r.status === 'pending' ? ' cm-held' : ''));
            row.id = 'comment-' + r.id;
            row.dataset.id = String(r.id);
            const head = el('div', 'cm-head');
            const who = el(r.profile ? 'a' : 'span', 'cm-who av-who');
            if (r.guest) {
                who.classList.add('cm-guest');
                who.textContent = r.guest_tag ? t.key('js.comments.guest_named', { tag: r.guest_tag }) : t.key('js.comments.guest');
                who.title = t.key('js.comments.guest_title');
            } else if (r.gone || !r.user) {
                who.classList.add('cm-gone');
                who.textContent = t.key('js.comments.deleted_account');
            } else {
                if (r.profile) who.href = profileHref(r.user);
                const pic = window.userAvatarImg({ username: r.user, avatar: String(r.avatar || '') }, 24, 'avatar cm-av');
                if (pic) who.appendChild(pic);
                who.appendChild(document.createTextNode(r.user));
            }
            const time = el('time', 'cm-time', r.time || '');
            if (r.at) { time.title = r.at; time.dateTime = r.ts ? new Date(r.ts * 1000).toISOString() : ''; }
            head.append(who, time);
            if (r.edited) {
                const ed = el('span', 'cm-edited', t.key(r.edited_mod ? 'js.comments.edited_mod' : 'js.comments.edited'));
                if (r.edited_at) ed.title = t.key('js.comments.edited_title', { at: r.edited_at });
                head.appendChild(ed);
            }
            if (r.status === 'pending') head.appendChild(el('span', 'cm-held-badge', t.key('js.comments.held')));
            const self = nodes.get(Number(r.id));
            if (self && !self.isRoot && (Number(r.depth) || 0) > self.level) {
                const p = nodes.get(Number(r.parent));
                const pn = p ? nameOf(p.row) : '';
                head.appendChild(el('span', 'cm-reply-to', pn ? t.key('js.comments.reply_to', { name: pn }) : t.key('js.comments.reply_to_gone')));
            }
            const acts = el('span', 'cm-acts');
            head.appendChild(acts);
            row.appendChild(head);
            const text = el('div', 'rt-body cm-text');
            text.setAttribute('dir', 'auto');
            text.innerHTML = r.html || '';
            if (r.blocked) {
                const fold = el('div', 'cm-blocked');
                fold.appendChild(el('span', 'text-muted', t.key('js.comments.blocked')));
                const show = el('button', 'btn btn-secondary btn-small cm-blocked-show', t.key('js.comments.show'));
                show.type = 'button';
                show.setAttribute('aria-expanded', 'false');
                show.addEventListener('click', () => {
                    const open = text.hidden;
                    text.hidden = !open;
                    show.textContent = t.key(open ? 'js.comments.hide' : 'js.comments.show');
                    show.setAttribute('aria-expanded', open ? 'true' : 'false');
                });
                fold.appendChild(show);
                text.hidden = true;
                row.appendChild(fold);
            }
            row.appendChild(text);
            drawActs(r, row, acts, text);
            hooks.forEach((fn) => { try { fn(r, acts, { hash, row, reload: () => load() }); } catch (e) { } });
            return row;
        }

        function drawActs(r, row, acts, text) {
            if (r.can_reply) {
                const b = iconBtn('btn btn-secondary btn-small cm-reply', 'bi-reply', t.key('js.comments.reply'), t.key('js.comments.reply_tip'));
                b.setAttribute('aria-expanded', openRp === Number(r.id) ? 'true' : 'false');
                b.setAttribute('aria-controls', 'cm-rp-box-' + r.id);
                b.addEventListener('click', () => {
                    if (openRp === Number(r.id)) { closeReply(r.id, false); return; }
                    openReply(r);
                });
                acts.appendChild(b);
            }
            if (r.can_approve) {
                const b = iconBtn('btn btn-secondary btn-small cm-approve', 'bi-check-lg', t.key('js.comments.approve'), t.key('js.comments.approve_tip'));
                b.addEventListener('click', async () => {
                    b.disabled = true;
                    const j = await postJson('comment_approve', { csrf_token: csrfToken(sec), id: r.id });
                    if (!j || !j.success) { b.disabled = false; tip(b, (j && j.message) || t.key('js.comments.failed')); return; }
                    if (j.comment) swapRow(j.comment);
                    setCount(j.count);
                    setPending(j.pending);
                });
                acts.appendChild(b);
            }
            if (r.can_edit) {
                const b = iconBtn('btn btn-secondary btn-small cm-edit', 'bi-pencil-square', t.key('js.comments.edit'),
                                  t.key(r.own ? 'js.comments.edit_tip_own' : 'js.comments.edit_tip_any'));
                b.addEventListener('click', () => openEdit(r, row, text, acts));
                until(b, r.edit_left);
                acts.appendChild(b);
            }
            if (r.can_delete) {
                const own = r.can_delete === 'own';
                const name = t.key('js.comments.delete');
                const dtip = t.key(own ? 'js.comments.delete_tip_own' : 'js.comments.delete_tip_any');
                const b = iconBtn('btn btn-secondary btn-small cm-delete', 'bi-trash', name, dtip);
                until(b, r.del_left);
                acts.appendChild(b);
                if (own) {
                    let armTimer = 0, armTip = null;
                    const icon = () => b.querySelector(':scope > .bi');
                    const disarm = () => {
                        clearTimeout(armTimer);
                        b.dataset.armed = '0';
                        b.classList.remove('is-armed');
                        if (icon()) icon().className = 'bi bi-trash';
                        b.setAttribute('aria-label', name);
                        b.setAttribute('data-tip', dtip);
                        if (armTip) { armTip.drop(); armTip = null; }
                    };
                    b.addEventListener('click', async () => {
                        if (b.dataset.armed !== '1') {
                            b.dataset.armed = '1';
                            b.classList.add('is-armed');
                            if (icon()) icon().className = 'bi bi-trash-fill';
                            b.setAttribute('aria-label', t.key('js.comments.delete_sure'));
                            b.setAttribute('data-tip', t.key('js.comments.delete_sure'));
                            armTip = window.pubTip(b, t.key('js.comments.delete_sure'), { hold: true });
                            armTimer = setTimeout(disarm, 4000);
                            return;
                        }
                        disarm();
                        b.disabled = true;
                        const j = await postJson('comment_delete', { csrf_token: csrfToken(sec), id: r.id });
                        if (!j || !j.success) { b.disabled = false; tip(b, (j && j.message) || t.key('js.comments.failed')); return; }
                        removed(r.id, j);
                    });
                } else {
                    b.addEventListener('click', () => openReason(r, row, b));
                }
            }
        }

        function openReason(r, row, btn) {
            if (row.querySelector('.cm-reason')) return;
            const box = el('div', 'cm-reason');
            const id = 'cm-reason-' + r.id;
            const lab = el('label', 'cm-reason-label', t.key('js.comments.reason_label'));
            lab.htmlFor = id;
            const inp = el('input', 'profile-search cm-reason-input');
            inp.type = 'text'; inp.id = id; inp.maxLength = 255; inp.placeholder = t.key('js.comments.reason_ph');
            const go = el('button', 'btn btn-small cm-reason-go', t.key('js.comments.reason_go'));
            go.type = 'button';
            const no = el('button', 'btn btn-secondary btn-small cm-reason-cancel', t.key('js.common.cancel'));
            no.type = 'button';
            const msg = el('span', 'text-muted cm-reason-msg');
            msg.setAttribute('aria-live', 'polite');
            box.append(lab, inp, go, no, msg);
            row.appendChild(box);
            btn.disabled = true;
            inp.focus();
            const done = () => { box.remove(); btn.disabled = false; btn.focus(); };
            no.addEventListener('click', done);
            inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); go.click(); } else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); done(); } });
            go.addEventListener('click', async () => {
                const reason = inp.value.trim();
                if (!reason) { msg.textContent = t.key('js.comments.reason_needed'); inp.focus(); return; }
                go.disabled = true;
                const j = await postJson('comment_delete', { csrf_token: csrfToken(sec), id: r.id, reason });
                go.disabled = false;
                if (!j || !j.success) { msg.textContent = (j && j.message) || t.key('js.comments.failed'); return; }
                removed(r.id, j);
            });
        }

        async function openEdit(r, row, text, acts) {
            if (row.dataset.editing) return;
            row.dataset.editing = '1';
            const src = await getJson('comment_edit&id=' + encodeURIComponent(r.id));
            if (!src || !src.success) {
                delete row.dataset.editing;
                tip(acts, (src && src.message) || t.key('js.comments.failed'));
                return;
            }
            const id = 'cm-ed-' + r.id;
            const edMe = Object.assign({}, me || {}, { picker: me && me.picker ? me.picker : null,
                images: me && me.images ? (src.own ? me.images : Object.assign({}, me.images, { upload: false })) : null });
            const { wrap, ta } = buildEditor(id, edMe, t.key('js.comments.placeholder_edit'));
            const box = el('div', 'cm-edit-box');
            box.appendChild(wrap);
            let reason = null;
            if (!src.own) {
                reason = el('input', 'profile-search cm-edit-reason');
                reason.type = 'text'; reason.maxLength = 255; reason.placeholder = t.key('js.comments.edit_reason_ph');
                reason.setAttribute('aria-label', t.key('js.comments.edit_reason_ph'));
                box.appendChild(reason);
            }
            const foot = el('div', 'cm-edit-foot');
            const save = el('button', 'btn btn-small cm-edit-save', t.key('js.common.save'));
            save.type = 'button';
            const cancel = el('button', 'btn btn-secondary btn-small cm-edit-cancel', t.key('js.common.cancel'));
            cancel.type = 'button';
            const msg = el('span', 'text-muted cm-edit-msg');
            msg.setAttribute('aria-live', 'polite');
            foot.append(save, cancel, msg);
            box.appendChild(foot);
            text.hidden = true;
            acts.hidden = true;
            row.appendChild(box);
            ta.value = String(src.body || '');
            mountEditor(id, edMe);
            ta.dispatchEvent(new Event('input', { bubbles: true }));
            ta.focus();
            try { ta.setSelectionRange(ta.value.length, ta.value.length); } catch (e) { }
            window.Drafts.begin(ta);
            if (Number(src.left) > 0) {
                const ends = Date.now() + src.left * 1000, left = el('span', 'text-muted cm-edit-left');
                foot.appendChild(left);
                const say = () => {
                    const s = Math.ceil((ends - Date.now()) / 1000);
                    left.textContent = s > 0 ? t.key('js.comments.edit_left', { time: Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') }) : t.key('js.comments.edit_over');
                    if (s <= 0) save.disabled = true;
                    if (s <= 0 || !box.isConnected) clearInterval(clock);
                };
                const clock = setInterval(say, 1000);
                say();
            }
            let saved = null;
            const close = () => {
                if (saved) { swapRow(saved); return; }
                box.remove(); text.hidden = false; acts.hidden = false;
                delete row.dataset.editing;
            };
            cancel.addEventListener('click', () => window.Drafts.ask(box, close));
            box.dataset.escLayer = '1';
            box.dataset.escAt = String(Date.now());
            box.addEventListener('esclayer:close', () => window.Drafts.ask(box, () => { close(); const e = acts.querySelector('.cm-edit'); if (e) e.focus(); }));
            sends(ta, save, msg, 'comment_edit', () => ({ id: r.id, reason: reason && reason.value.trim() ? reason.value.trim() : undefined }), (j, body) => {
                saved = j.comment || null;
                if (ta.value.trim() === body) close(); else msg.textContent = t.key('js.comments.saved_more');
            });
        }

        function drawComposer() {
            compose.textContent = '';
            if (!me.can_post) {
                const why = me.why || '';
                const p = el('p', 'text-muted cm-why cm-why-' + (why || 'none'));
                if (why === 'login') {
                    p.append(t.key('js.comments.why_login'), ' ');
                    const a = el('a', 'cm-sign-in', t.key('js.comments.sign_in'));
                    a.href = '?action=login&next=' + encodeURIComponent(location.pathname + location.search);
                    p.appendChild(a);
                } else if (why === 'muted') {
                    p.textContent = t.key(me.until ? 'js.err.muted' : 'js.err.muted_forever', { until: me.until || '' });
                } else if (why === 'guest_captcha') {
                    p.textContent = t.key('js.comments.why_guest_captcha');
                } else if (why === 'no_permission') {
                    p.textContent = t.key('js.comments.why_no_permission');
                } else {
                    return;
                }
                compose.appendChild(p);
                return;
            }
            const id = 'cm-new';
            const who = el('p', 'text-muted cm-as');
            who.textContent = me.guest ? t.key(me.review ? 'js.comments.as_guest_review' : 'js.comments.as_guest') : t.key('js.comments.as_member', { name: me.name || '' });
            const { wrap, ta } = buildEditor(id, me, t.key(me.mentions ? 'js.comments.placeholder' : 'js.comments.placeholder_plain'));
            const hintKey = me.images ? (me.links ? 'js.comments.hint_img' : 'js.comments.hint_img_nolinks') : (me.links ? 'js.comments.hint' : 'js.comments.hint_nolinks');
            const hint = el('p', 'form-hint cm-hint', t.key(hintKey));
            if (me.images) hint.append(' ', t.key(me.images.upload ? 'js.comments.img_tip_upload' : 'js.comments.img_tip'));
            if (me.links && me.links_text) hint.append(' ', t.key('js.comments.links_text', { days: me.new_days || '' }));
            const foot = el('div', 'cm-compose-foot');
            const send = el('button', 'btn btn-small cm-send', t.key('js.comments.send'));
            send.type = 'button';
            const msg = el('span', 'text-muted cm-send-msg');
            msg.setAttribute('aria-live', 'polite');
            foot.append(send, msg);
            compose.append(who, wrap, hint, foot);
            mountEditor(id, me);
            window.Drafts.bind(ta, draftKey(0));
            sends(ta, send, msg, 'comment_post', () => ({ hash }), (j, body) => {
                msg.textContent = j.message || '';
                window.Drafts.sent(ta, body);
                if (j.comment && !j.pending) {
                    tell(t.key('js.comments.added'));
                    if (laterBtn.hidden) list.appendChild(drawThread(j.comment));
                    else { target = Number(j.comment.id); load(); }
                    syncEmpty();
                }
                setCount(j.count);
            }, me.mentions ? mentions(ta, compose) : null);
        }

        const kick = () => { if (!loaded && !loading && sec.open) load(); };
        sec.addEventListener('toggle', kick);
        setTimeout(() => {
            if (!sec.isConnected) return;
            if ('IntersectionObserver' in window) {
                const root = sec.closest('.files-body') || null;
                const io = new IntersectionObserver((entries) => {
                    if (entries.some((e) => e.isIntersecting)) { io.disconnect(); kick(); }
                }, { root, rootMargin: '200px' });
                io.observe(sec);
            } else {
                kick();
            }
            if (target) kick();
        }, 0);
        return sec;
    }

    function initPrefs() {
        const box = document.getElementById('acc-comment-prefs');
        if (!box) return;
        box.querySelectorAll('input[type="checkbox"][data-pref]').forEach((cb) => saveField(cb, 'comment_prefs', (on) => ({ [cb.dataset.pref]: on ? 1 : 0 })));
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initPrefs);
    else initPrefs();

    window.Comments = {
        section,
        onActions: (fn) => { hooks.push(fn); },
    };
})();
