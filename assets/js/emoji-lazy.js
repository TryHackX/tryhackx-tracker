(function () {
    'use strict';
    const from = document.currentScript.dataset.picker.split(' ');
    let coming = null;

    const fetchOne = (src) => new Promise((ok, no) => {
        const s = document.createElement('script');
        s.src = src;
        s.addEventListener('load', ok);
        s.addEventListener('error', () => { coming = null; s.remove(); no(new Error('no picker')); });
        document.head.appendChild(s);
    });
    const fetchPicker = () => coming || (coming = from.reduce((before, src) => before.then(() => fetchOne(src)), Promise.resolve()));

    function attach(o) {
        const btn = o && o.button;
        if (!btn || !o.textarea) return null;
        if (btn.__emojiPicker) return btn.__emojiPicker;
        let real = null;
        const press = async (e) => {
            e.preventDefault();
            e.stopImmediatePropagation();
            if (btn.getAttribute('aria-busy') === 'true') return;
            btn.setAttribute('aria-busy', 'true');
            const came = await fetchPicker().then(() => true, () => false);
            btn.removeAttribute('aria-busy');
            if (!came) { if (window.siteToast) window.siteToast({ text: 'js.common.net_offline', key: 'emoji' }); return; }
            if (!btn.isConnected) return;
            btn.removeEventListener('click', press, true);
            delete btn.__emojiPicker;
            real = window.EmojiPicker.attach(o);
            btn.click();
        };
        btn.addEventListener('click', press, true);
        return (btn.__emojiPicker = {
            open: () => { if (real) real.open(); else btn.click(); },
            close: () => { if (real) real.close(); },
            destroy: () => { btn.removeEventListener('click', press, true); if (real) real.destroy(); delete btn.__emojiPicker; },
            say: (words) => { if (real) real.say(words); },
        });
    }

    window.EmojiPicker = { attach, attached: () => ({}) };
})();
