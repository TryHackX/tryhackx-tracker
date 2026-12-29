(function () {
    'use strict';

    var T = window.t;

    var el = Dom.el, glyph = Dom.glyph;

    function iconBtn(name, label, cls) { return Dom.iconButton('button', 'btn btn-secondary btn-small' + (cls ? ' ' + cls : ''), name, label); }

    function toast(text) {
        window.siteToast({ text: text, key: 'user-images' });
    }

    function when(at) { return new Date(at * 1000).toLocaleDateString(document.documentElement.lang || undefined); }

    var overlay = null;
    var whereSeq = 0;

    function whereOverlay() {
        if (overlay) return overlay;
        var shut = el('button', { className: 'files-close', type: 'button', title: T.key('js.common.close'), 'aria-label': T.key('js.common.close') }, [glyph('bi-x-lg')]);
        var body = el('div', { className: 'files-body ug-where-body' });
        var box = el('div', { className: 'files-overlay', id: 'ug-where-overlay', hidden: true }, [
            el('div', { className: 'files-box ug-where-box', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'ug-where-title' }, [
                el('div', { className: 'files-head' }, [el('h2', { id: 'ug-where-title', text: T.key('js.images.ug_where') }), shut]),
                body,
            ]),
        ]);
        document.body.appendChild(box);
        var from = null;
        var layer = App.escLayer(box, hide);
        function hide() {
            box.hidden = true;
            layer.off();
            whereSeq++;
            if (from && from.isConnected) { try { from.focus(); } catch (e) { from = null; } }
            from = null;
        }
        closeOnBackdrop(box, hide);
        shut.addEventListener('click', hide);
        overlay = {
            body: body,
            open: function (btn) { from = btn; box.hidden = false; layer.on(); shut.focus(); },
        };
        return overlay;
    }

    async function where(btn, r) {
        var w = whereOverlay();
        var mine = ++whereSeq;
        var list = el('div', { className: 'ug-where-list' }, [el('div', { className: 'pf-loading who-msg', text: T.key('js.common.loading') })]);
        w.body.replaceChildren(el('div', { className: 'ug-where-pic' }, [
            el('img', { src: r.thumb_url, alt: '', decoding: 'async' }),
            el('div', { className: 'ug-where-what' }, [
                r.name ? el('div', { className: 'ug-name', text: r.name, title: r.name }) : null,
                el('div', { className: 'ug-dims', text: T.num(r.full_w) + '×' + T.num(r.full_h) + ' · ' + T.bytes(r.bytes) }),
            ]),
        ]), list);
        w.open(btn);
        var j = await getJson('user_images&view=where&id=' + encodeURIComponent(r.id));
        if (mine !== whereSeq) return;
        var used = j && j.success && Array.isArray(j.used) ? j.used : null;
        if (used === null || !used.length) {
            list.replaceChildren(el('div', { className: 'pf-empty who-msg', text: T.key(used === null ? 'js.images.mine_failed' : 'js.images.ug_where_none') }));
            return;
        }
        list.replaceChildren.apply(list, used.map(function (u) {
            var label = u.name ? u.name : (u.page ? u.page + ' (' + u.lang + ')' : '#' + u.id);
            return el('div', { className: 'ug-where-row' }, [
                el('span', { className: 'ug-where-kind', text: T.key('js.images.ug_kind_' + (u.kind || 'description')) }),
                u.link ? el('a', { href: u.link, text: label }) : el('span', { text: label }),
            ]);
        }));
    }

    function mount(root) {
        if (root.dataset.ugMounted) return;
        root.dataset.ugMounted = '1';
        var own = root.dataset.own === '1';
        var user = root.dataset.user || '';
        var S = { offset: 0, per: 0, filter: '', rows: [], loaded: false, seq: 0 };

        var filter = null;
        if (own) {
            filter = el('select', { className: 'ug-filter', 'aria-label': T.key('js.images.ug_filter') }, [
                el('option', { value: '', text: T.key('js.images.ug_filter_all') }),
                el('option', { value: 'used', text: T.key('js.images.ug_filter_used') }),
                el('option', { value: 'unused', text: T.key('js.images.ug_filter_unused') }),
                el('option', { value: 'removal', text: T.key('js.images.ug_filter_removal') }),
            ]);
            filter.addEventListener('change', function () { S.filter = filter.value; S.offset = 0; load(); });
        }
        var total = el('span', { className: 'ug-total' });
        var grid = el('ul', { className: 'ug-grid' });
        var empty = el('p', { className: 'ug-empty', hidden: true });
        var prev = el('button', { className: 'btn btn-secondary btn-small', type: 'button' }, [glyph('bi-chevron-left'), ' ', T.key('js.images.prev')]);
        var next = el('button', { className: 'btn btn-secondary btn-small', type: 'button' }, [T.key('js.images.next'), ' ', glyph('bi-chevron-right')]);
        var info = el('span', { className: 'ug-page' });
        var pager = el('div', { className: 'ug-pager', hidden: true }, [prev, info, next]);
        root.append(el('div', { className: 'ug-toolbar' }, [filter, total]), grid, empty, pager);
        prev.addEventListener('click', function () { S.offset = Math.max(0, S.offset - S.per); load(S.per); });
        next.addEventListener('click', function () { S.offset += S.per; load(S.per); });

        function perPage() {
            var tracks = getComputedStyle(grid).gridTemplateColumns.split(' ').filter(function (x) { return x && x !== 'none'; }).length || 1;
            return Math.max(6, Math.min(60, tracks * Math.max(1, Math.round(30 / tracks))));
        }

        function lightbox(r) {
            if (!window.SiteLightbox) { window.open(r.full_url, '_blank', 'noopener'); return; }
            var list = S.rows.map(function (x) { return { src: x.full_url, href: x.full_url, alt: x.name || '', report: false }; });
            window.SiteLightbox.show(list, Math.max(0, S.rows.indexOf(r)));
        }

        async function remove(btn, li, r) {
            btn.disabled = true;
            var use = r.uses > 0 ? await getJson('user_images&view=where&id=' + encodeURIComponent(r.id)) : null;
            btn.disabled = false;
            var q = T.key(!(r.uses > 0) ? 'js.images.ug_delete_q' : (use && use.success && !use.waits ? 'js.images.ug_delete_now_q' : 'js.images.ug_delete_used_q'));
            var go = async function () {
                var j = await postJson('user_images', { op: 'delete', id: r.id });
                if (!j || !j.success) { toast(window.siteErrorText(j, 'js.images.delete_failed')); return false; }
                toast(j.message || T.key('js.images.deleted'));
                load(S.per);
                return true;
            };
            window.askInPlace(btn, q, go, { host: li });
        }

        async function keep(btn, r) {
            btn.disabled = true;
            var j = await postJson('user_images', { op: 'cancel', id: r.id });
            btn.disabled = false;
            if (!j || !j.success) { toast(window.siteErrorText(j, 'js.images.delete_failed')); return; }
            toast(j.message || '');
            load(S.per);
        }

        function card(r) {
            var img = el('img', { src: r.thumb_url, alt: r.name || '', loading: 'lazy', decoding: 'async', draggable: 'false' });
            if (r.w > 0 && r.h > 0) { img.width = r.w; img.height = r.h; }
            var thumb = el('button', { className: 'ug-thumb', type: 'button', title: T.key('js.images.ug_open'), 'aria-label': T.key('js.images.ug_open') }, [img]);
            thumb.addEventListener('click', function () { lightbox(r); });
            var badges = el('span', { className: 'ug-badges' }, [
                own && r.removal ? el('span', { className: 'ug-badge ug-badge-wait', text: T.key('js.images.ug_removal_badge') }) : null,
                own && !r.removal && r.uses > 0 ? el('span', { className: 'ug-badge', text: T.key('js.images.ug_used', { n: T.num(r.uses) }) }) : null,
                r.animated ? el('span', { className: 'ug-badge', text: 'GIF' }) : null,
            ]);
            var meta = el('div', { className: 'ug-meta' }, [
                own && r.name ? el('div', { className: 'ug-name', text: r.name, title: r.name }) : null,
                el('div', { className: 'ug-dims', text: T.num(r.full_w) + '×' + T.num(r.full_h) + ' · ' + T.bytes(r.bytes) }),
                el('div', { className: 'ug-dims', text: when(r.created_ts) }),
            ]);
            var li = el('li', { className: 'ug-card' + (r.removal ? ' is-removal' : ''), 'data-id': r.id }, [thumb, badges.children.length ? badges : null, meta]);
            if (!own) return li;
            var acts = el('div', { className: 'ug-acts' });
            var copy = iconBtn('bi-link-45deg', T.key('js.images.ug_copy'));
            copy.addEventListener('click', function () { window.ShareLink(copy, r.url, T.key('js.images.ug_copy')); });
            acts.appendChild(copy);
            if (r.uses > 0) {
                var w = iconBtn('bi-diagram-3', T.key('js.images.ug_where'));
                w.setAttribute('aria-haspopup', 'dialog');
                w.addEventListener('click', function () { where(w, r); });
                acts.appendChild(w);
            }
            if (r.removal) {
                var k = el('button', { className: 'btn btn-secondary btn-small ug-keep', type: 'button' }, [glyph('bi-arrow-counterclockwise'), ' ', T.key('js.images.ug_cancel')]);
                k.addEventListener('click', function () { keep(k, r); });
                acts.appendChild(k);
            } else {
                var del = iconBtn('bi-trash', T.key('js.images.ug_delete'), 'ug-del');
                del.addEventListener('click', function () { remove(del, li, r); });
                acts.appendChild(del);
            }
            li.append(acts);
            return li;
        }

        async function load(keepPer) {
            var mine = ++S.seq;
            S.per = keepPer || perPage();
            var qs = 'user_images&offset=' + S.offset + '&per=' + S.per;
            if (own) qs += '&filter=' + encodeURIComponent(S.filter);
            if (user) qs += '&user=' + encodeURIComponent(user) + '&public=1';
            var j = await getJson(qs);
            if (mine !== S.seq) return;
            S.loaded = true;
            if (!j || !j.success) {
                grid.replaceChildren();
                empty.textContent = T.key('js.images.mine_failed');
                empty.hidden = false;
                pager.hidden = true;
                return;
            }
            S.rows = j.rows || [];
            S.offset = Number(j.offset) || 0;
            grid.replaceChildren.apply(grid, S.rows.map(card));
            total.textContent = T.plural(Number(j.total) || 0, 'js.images.ug_total', { n: T.num(Number(j.total) || 0) });
            empty.textContent = T.key(own ? (S.filter ? 'js.images.ug_none_filter' : 'js.images.ug_none') : 'js.images.ug_none_public');
            empty.hidden = S.rows.length > 0;
            pager.hidden = (Number(j.pages) || 1) <= 1;
            prev.disabled = (Number(j.page) || 1) <= 1;
            next.disabled = (Number(j.page) || 1) >= (Number(j.pages) || 1);
            info.textContent = T.key('js.images.page', { page: T.num(Number(j.page) || 1), pages: T.num(Number(j.pages) || 1) });
        }

        var resizeTimer = 0;
        window.addEventListener('resize', function () {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(function () { if (S.loaded && root.offsetParent !== null && perPage() !== S.per) load(); }, 250);
        });
        if ('IntersectionObserver' in window) {
            var io = new IntersectionObserver(function (entries) {
                if (!entries.some(function (e) { return e.isIntersecting; })) return;
                io.disconnect();
                load();
            });
            io.observe(root);
        } else {
            load();
        }
    }

    function init() {
        document.querySelectorAll('.ug-root').forEach(mount);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
