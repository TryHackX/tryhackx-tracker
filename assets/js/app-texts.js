(function () {
    'use strict';
    const App = window.App;
    const { escLayer } = App;

    const PICTURE_TEXT = '.rt-body, .rt, .acc-bio-text, .profile-bio:not(.is-editable)';

    (() => {
        if (!window.SiteLightbox) return;
        const plain = `:is(${PICTURE_TEXT}) img.rt-img:not(a img):not([role])`;
        const name = (pic) => {
            pic.tabIndex = 0;
            pic.setAttribute('role', 'button');
            pic.setAttribute('aria-label', pic.alt ? t.key('js.app.picture_open_named', { name: pic.alt }) : t.key('js.app.picture_open'));
        };
        const find = (box) => { if (box.matches(plain)) name(box); box.querySelectorAll(plain).forEach(name); };
        find(document.documentElement);
        new MutationObserver((seen) => seen.forEach((m) => m.addedNodes.forEach((n) => { if (n.nodeType === 1) find(n); }))).observe(document.documentElement, { childList: true, subtree: true });
        document.addEventListener('keydown', (e) => {
            if ((e.key !== 'Enter' && e.key !== ' ') || !e.target.matches || !e.target.matches('img.rt-img[role="button"]')) return;
            e.preventDefault();
            e.target.click();
        });
    })();

    let openBox = null, layer = null;
    function closeLeave() {
        if (!openBox) return;
        openBox.remove();
        openBox = null;
        layer.off();
    }
    function askBeforeLeaving(url) {
        const box = document.createElement('div');
        box.className = 'leave-modal';
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-labelledby', 'leave-title');
        box.setAttribute('aria-describedby', 'leave-body leave-url');

        const inner = document.createElement('div');
        inner.className = 'leave-box';

        const h = document.createElement('h2');
        h.id = 'leave-title';
        h.textContent = t.key('js.app.leave_title');
        inner.appendChild(h);

        const p1 = document.createElement('p');
        p1.id = 'leave-body';
        p1.textContent = t.key('js.common.leave_body');
        inner.appendChild(p1);

        const u = document.createElement('code');
        u.className = 'leave-url';
        u.id = 'leave-url';
        u.textContent = url;
        inner.appendChild(u);

        const acts = document.createElement('div');
        acts.className = 'leave-acts';
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'btn btn-secondary';
        cancel.textContent = t.key('js.common.leave_stay');
        cancel.addEventListener('click', closeLeave);
        const go = document.createElement('a');
        go.className = 'btn';
        go.href = url;
        go.target = '_blank';
        go.rel = 'nofollow noopener noreferrer ugc';
        go.textContent = t.key('js.common.leave_open');
        go.addEventListener('click', closeLeave);
        acts.appendChild(cancel);
        acts.appendChild(go);
        inner.appendChild(acts);

        box.appendChild(inner);
        closeOnBackdrop(box, closeLeave);
        closeLeave();
        document.body.appendChild(box);
        openBox = box;
        layer = escLayer(box, closeLeave);
        layer.on();
        cancel.focus();
    }

    document.addEventListener('click', function (e) {
        const a = e.target && e.target.closest ? e.target.closest('a[data-external]') : null;
        if (!a) return;
        const href = a.getAttribute('href') || '';
        if (!/^https?:\/\//i.test(href)) return;
        e.preventDefault();
        askBeforeLeaving(href);
    }, true);

    document.addEventListener('click', (e) => {
        const pic = e.target.closest('img.rt-img');
        const text = pic && pic.closest(PICTURE_TEXT);
        if (text && !pic.closest('a') && window.SiteLightbox && e.button === 0 && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey) {
            const all = [...text.querySelectorAll('img.rt-img')].filter((im) => !im.closest('a'));
            e.preventDefault();
            window.SiteLightbox.show(all.map((im) => ({ src: im.dataset.full || im.currentSrc || im.src, alt: im.alt })), all.indexOf(pic), pic);
        }
    });
})();
