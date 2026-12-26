(function () {
    'use strict';

    var el = Dom.el;

    var lb = null;
    function canReport() {
        return typeof APP_REPORT_IMAGES !== 'undefined' && APP_REPORT_IMAGES === true && !!window.Reports;
    }
    function ownImage(src) {
        try {
            var u = new URL(String(src || ''), location.href);
            if (u.origin !== location.origin) return 0;
            var m = /\/i\/(\d+)-\d+x\d+\.(?:webp|gif)$/.exec(u.pathname);
            return m ? Number(m[1]) : 0;
        } catch (e) { return 0; }
    }
    function build() {
        var img = el('img', { className: 'shout-lb-img', alt: '', referrerpolicy: 'no-referrer' });
        var orig = el('a', { className: 'shout-lb-orig', target: '_blank', rel: 'noopener noreferrer' }, [
            Dom.glyph('bi-box-arrow-up-right'),
            ' ', t.key('js.shout.lb_original'),
        ]);
        var shut = el('button', { type: 'button', className: 'shout-lb-close', title: t.key('js.common.close'),
                                  'aria-label': t.key('js.common.close') },
                      Dom.glyph('bi-x-lg'));
        var prev = el('button', { type: 'button', className: 'shout-lb-prev', title: t.key('js.shout.lb_prev'),
                                  'aria-label': t.key('js.shout.lb_prev') },
                      Dom.glyph('bi-chevron-left'));
        var next = el('button', { type: 'button', className: 'shout-lb-next', title: t.key('js.shout.lb_next'),
                                  'aria-label': t.key('js.shout.lb_next') },
                      Dom.glyph('bi-chevron-right'));
        var flag = el('button', { type: 'button', className: 'shout-lb-report', hidden: true },
                      Dom.glyph('bi-flag'));
        var count = el('div', { className: 'shout-lb-count', role: 'status', 'aria-live': 'polite' });
        var broken = el('div', { className: 'shout-lb-broken', hidden: true }, t.key('js.shout.lb_broken'));
        var frame = el('div', { className: 'shout-lb-frame' }, [img, broken, shut, flag, orig, prev, next, count]);
        var root = el('div', { className: 'shout-lightbox', hidden: true, role: 'dialog', 'aria-modal': 'true',
                               'aria-label': t.key('js.shout.lb_label') }, [frame]);
        var from = null;
        var closed = null;
        var items = [];
        var at = 0;
        var reported = {};
        function dropBox() {
            var box = frame.querySelector(':scope > .report-box');
            if (box) box.remove();
        }
        function flagState(id) {
            var on = !!reported[id];
            var label = t.key(on ? 'js.report.reported_tip' : 'js.report.tip_image');
            flag.dataset.id = id ? String(id) : '';
            flag.classList.toggle('is-reported', on);
            flag.setAttribute('title', label);
            flag.setAttribute('aria-label', label);
            flag.setAttribute('aria-pressed', on ? 'true' : 'false');
            flag.querySelector('i').className = 'bi ' + (on ? 'bi-flag-fill' : 'bi-flag');
        }
        function show(i) {
            at = (i + items.length) % items.length;
            var it = items[at];
            broken.hidden = true;
            frame.classList.remove('is-broken');
            frame.classList.add('is-loading');
            img.alt = it.alt || '';
            img.src = it.src;
            count.hidden = items.length < 2;
            count.textContent = items.length < 2 ? '' : t.key('js.shout.lb_count', { n: t.num(at + 1), of: t.num(items.length) });
            orig.href = it.href || it.src;
            prev.hidden = next.hidden = items.length < 2;
            dropBox();
            var id = canReport() && it.report !== false ? ownImage(it.src) : 0;
            flag.hidden = !id;
            flagState(id);
        }
        img.addEventListener('load', function () {
            frame.classList.remove('is-loading');
            if (items.length > 1) [at + 1, at - 1 + items.length].forEach(function (i) {
                var ahead = new Image();
                ahead.referrerPolicy = 'no-referrer';
                ahead.src = items[i % items.length].src;
            });
        });
        img.addEventListener('error', function () {
            if (root.hidden) return;
            frame.classList.remove('is-loading');
            frame.classList.add('is-broken');
            broken.hidden = false;
        });
        function close() {
            if (root.hidden) return;
            dropBox();
            root.hidden = true;
            img.removeAttribute('src');
            document.removeEventListener('keydown', onKey, true);
            if (closed) closed();
            closed = null;
            var back = from;
            from = null;
            if (back && back.isConnected) back.focus({ preventScroll: true });
        }
        function onKey(e) {
            if (root.hidden) return;
            var a = document.activeElement;
            if (a && a.closest && a.closest('.report-box')) return;
            if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); return; }
            if (items.length > 1 && (e.key === 'ArrowLeft' || e.key === 'ArrowRight')) {
                e.preventDefault();
                show(at + (e.key === 'ArrowLeft' ? -1 : 1));
                return;
            }
            if (e.key !== 'Tab') return;
            var stops = items.length > 1 ? [prev, orig, next, shut] : [orig, shut];
            if (!flag.hidden) stops.unshift(flag);
            var i = stops.indexOf(document.activeElement);
            e.preventDefault();
            stops[(i + (e.shiftKey ? stops.length - 1 : 1) + stops.length) % stops.length].focus();
        }
        var lbFromBackdrop = false;
        var onBackdrop = function (n) { return n === root || (n.classList && n.classList.contains('shout-lb-frame')); };
        root.addEventListener('pointerdown', function (e) { lbFromBackdrop = onBackdrop(e.target); });
        root.addEventListener('click', function (e) {
            if (onBackdrop(e.target) && lbFromBackdrop) close();
        });
        shut.addEventListener('click', close);
        flag.addEventListener('click', function () {
            var id = Number(flag.dataset.id || 0);
            if (!id || !window.Reports || reported[id] || frame.querySelector(':scope > .report-box')) return;
            window.Reports.open(flag, frame, { kind: 'image', id: id }, function () {
                reported[id] = true;
                if (Number(flag.dataset.id || 0) === id) flagState(id);
            });
        });
        prev.addEventListener('click', function () { show(at - 1); });
        next.addEventListener('click', function () { show(at + 1); });
        document.body.appendChild(root);
        function openList(list, index, origin) {
            if (!list || !list.length) return false;
            items = list;
            from = origin || focusHeld();
            show(index || 0);
            root.hidden = false;
            document.addEventListener('keydown', onKey, true);
            if (!closed && window.SiteWindows) closed = window.SiteWindows.open(close);
            shut.focus({ preventScroll: true });
            return true;
        }
        return {
            open: function (link) {
                var href = link.getAttribute('href') || '';
                if (!href) return false;
                var small = link.querySelector('img');
                return openList([{ src: href, href: href, alt: small ? (small.getAttribute('alt') || '') : '' }], 0, link);
            },
            show: openList,
        };
    }

    window.addEventListener('click', function (e) {
        var pressed = e.target && e.target.closest ? e.target.closest('.rt-img-ask') : null;
        if (!pressed) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        (pressed.closest('.rt-body') || pressed.parentNode).querySelectorAll('.rt-img-ask').forEach(function (b) {
            if (b.dataset.host !== pressed.dataset.host) return;
            var img = el('img', { className: b.className.replace('rt-img-ask', 'rt-img'), loading: 'lazy', referrerpolicy: 'no-referrer',
                                  alt: b.dataset.alt || b.dataset.host || '', src: b.dataset.src, tabindex: b === pressed ? '-1' : null });
            b.replaceWith(img);
            if (b === pressed) img.focus({ preventScroll: true });
        });
    }, true);

    function box() { return lb || (lb = build()); }
    window.SiteLightbox = {
        open: function (link) { return box().open(link); },
        show: function (list, index, from) { return box().show(list, index, from); },
    };
})();
