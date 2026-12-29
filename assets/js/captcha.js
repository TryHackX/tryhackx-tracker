(function () {
    let captchaWidgetId = null;
    let captchaResolve = null, layer = null, opener = null;
    // What the reader was on: the button of a form is disabled, and out of the focus, by the time the box opens.
    document.addEventListener('focusin', (e) => { if (!e.target.closest('.captcha-overlay')) opener = e.target; });
    let widgetErrors = 0;

    window.onCaptchaApiLoad = window.onCaptchaApiLoad || function () { window.captchaApiReady = true; };

    const PROVIDERS = ['recaptcha', 'recaptcha_v3', 'turnstile', 'hcaptcha'];

    let lazy = null;
    let lazyScript = false;

    function provider() {
        if (typeof CAPTCHA_PROVIDER !== 'undefined') return PROVIDERS.indexOf(CAPTCHA_PROVIDER) !== -1 ? CAPTCHA_PROVIDER : 'recaptcha';
        if (lazy && PROVIDERS.indexOf(lazy.provider) !== -1) return lazy.provider;
        return 'recaptcha';
    }

    function siteKey() {
        if (typeof CAPTCHA_SITEKEY !== 'undefined') return CAPTCHA_SITEKEY;
        return lazy ? String(lazy.site_key || '') : '';
    }

    window.captchaEnsure = function (info) {
        if (typeof CAPTCHA_PROVIDER === 'undefined') {
            if (!lazy) {
                if (!info || PROVIDERS.indexOf(String(info.provider || '')) === -1 || !info.site_key) return false;
                lazy = { provider: String(info.provider), site_key: String(info.site_key) };
            }
            if (!lazyScript) {
                lazyScript = true;
                const p = provider();
                const s = document.createElement('script');
                s.async = true;
                s.defer = true;
                s.src = p === 'turnstile' ? 'https://challenges.cloudflare.com/turnstile/v0/api.js?onload=onCaptchaApiLoad&render=explicit'
                      : p === 'hcaptcha' ? 'https://js.hcaptcha.com/1/api.js?onload=onCaptchaApiLoad&render=explicit'
                      : p === 'recaptcha_v3' ? 'https://www.google.com/recaptcha/api.js?render=' + encodeURIComponent(siteKey())
                      : 'https://www.google.com/recaptcha/api.js?onload=onCaptchaApiLoad&render=explicit';
                document.head.appendChild(s);
            }
        }
        if (provider() !== 'recaptcha_v3' && !document.getElementById('captcha-overlay')) {
            const overlay = document.createElement('div');
            overlay.className = 'captcha-overlay';
            overlay.id = 'captcha-overlay';
            const box = document.createElement('div');
            box.className = 'captcha-box';
            box.setAttribute('role', 'dialog');
            box.setAttribute('aria-modal', 'true');
            box.setAttribute('aria-labelledby', 'captcha-title');
            const p = document.createElement('p');
            p.id = 'captcha-title';
            p.dataset.windowTitle = '1';
            p.textContent = t.key('js.captcha.verify_human');
            const w = document.createElement('div');
            w.id = 'captcha-widget';
            w.className = 'captcha-widget';
            const acts = document.createElement('div');
            acts.className = 'captcha-actions';
            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'btn btn-secondary captcha-cancel';
            cancel.id = 'captcha-cancel';
            cancel.textContent = t.key('js.common.cancel');
            acts.appendChild(cancel);
            box.append(p, w, acts);
            overlay.appendChild(box);
            document.body.appendChild(overlay);
        }
        return siteKey() !== '';
    };

    function libReady() {
        // hCaptcha is not ready when its global appears, only when it calls back.
        if (provider() === 'hcaptcha') return window.captchaApiReady === true && libUsable();
        return libUsable();
    }

    function libUsable() {
        const p = provider();
        if (p === 'turnstile') return typeof turnstile !== 'undefined' && typeof turnstile.render === 'function';
        if (p === 'hcaptcha') return typeof hcaptcha !== 'undefined' && typeof hcaptcha.render === 'function';
        if (p === 'recaptcha_v3') {
            return typeof grecaptcha !== 'undefined' && typeof grecaptcha.ready === 'function' && typeof grecaptcha.execute === 'function';
        }
        return typeof grecaptcha !== 'undefined' && typeof grecaptcha.render === 'function';
    }

    function hideOverlay() {
        const overlay = document.getElementById('captcha-overlay');
        if (overlay) overlay.classList.remove('show');
        if (layer) layer.off();
    }

    function finish(token) {
        hideOverlay();
        if (token) window.captchaLastError = null;
        if (captchaResolve) {
            const r = captchaResolve;
            captchaResolve = null;
            r(token);
        }
    }

    window.captchaWasUnavailable = function () { return !!window.captchaLastError; };

    function onWidgetError(kind) {
        widgetErrors++;
        if (widgetErrors <= 1) { resetWidget(); return; }
        window.captchaLastError = kind || 'widget-error';
        try { console.warn('[captcha] ' + provider() + ' widget error (' + window.captchaLastError + ') — check the site key and its allowed domains'); } catch {}
        finish(null);
    }

    // The first widget's number is 0, so only null means none.
    function hasWidget() { return captchaWidgetId !== null && captchaWidgetId !== undefined; }

    function dropWidget() {
        const p = provider();
        try {
            if (hasWidget()) {
                if (p === 'turnstile' && typeof turnstile.remove === 'function') turnstile.remove(captchaWidgetId);
                else if (p === 'hcaptcha' && typeof hcaptcha.remove === 'function') hcaptcha.remove(captchaWidgetId);
            }
        } catch {}
        captchaWidgetId = null;
        const box = document.getElementById('captcha-widget');
        if (box) box.innerHTML = '';
    }

    function resetWidget() {
        if (!hasWidget()) return;
        try {
            const p = provider();
            if (p === 'turnstile') turnstile.reset(captchaWidgetId);
            else if (p === 'hcaptcha') hcaptcha.reset(captchaWidgetId);
            else grecaptcha.reset(captchaWidgetId);
        } catch {}
    }

    function renderWidget(container) {
        const key = siteKey();
        const p = provider();
        if (p === 'turnstile') {
            return turnstile.render(container, {
                sitekey: key,
                theme: 'dark',
                retry: 'never',
                callback: (token) => finish(token),
                'error-callback': (code) => { onWidgetError(code); },
                'expired-callback': () => { resetWidget(); },
            });
        }
        if (p === 'hcaptcha') {
            return hcaptcha.render(container, {
                sitekey: key,
                theme: 'dark',
                callback: (token) => finish(token),
                'error-callback': (err) => { onWidgetError(err); },
                'expired-callback': () => { resetWidget(); },
                'chalexpired-callback': () => { resetWidget(); },
            });
        }
        return grecaptcha.render(container, {
            sitekey: key,
            theme: 'dark',
            callback: (token) => finish(token),
            'error-callback': () => { onWidgetError('recaptcha-error'); },
            'expired-callback': () => { resetWidget(); },
        });
    }

    function v3Action(name) {
        const clean = String(name || '').replace(/[^A-Za-z0-9/_]/g, '');
        return clean || 'submit';
    }

    function waitForLib(ms) {
        return new Promise((resolve) => {
            if (libReady()) { resolve(true); return; }
            const started = Date.now();
            const timer = setInterval(() => {
                if (libReady()) { clearInterval(timer); resolve(true); }
                else if (Date.now() - started >= ms) { clearInterval(timer); resolve(false); }
            }, 100);
        });
    }

    function executeV3(action) {
        return new Promise((resolve) => {
            let done = false;
            const settle = (t) => { if (!done) { done = true; resolve(t || null); } };
            const guard = setTimeout(() => { window.captchaLastError = 'v3-timeout'; settle(null); }, 15000);
            try {
                grecaptcha.ready(() => {
                    try {
                        Promise.resolve(grecaptcha.execute(siteKey(), { action: action }))
                            .then((t) => { clearTimeout(guard); settle(t); }, () => { clearTimeout(guard); settle(null); });
                    } catch { clearTimeout(guard); settle(null); }
                });
            } catch { clearTimeout(guard); settle(null); }
        });
    }

    window.showCaptchaModal = function (opts) {
        if (provider() === 'recaptcha_v3') {
            window.captchaLastError = null;
            if (!siteKey()) { window.captchaLastError = 'no-sitekey'; return Promise.resolve(null); }
            const action = v3Action(opts && opts.action);
            return waitForLib(4000).then((ok) => {
                if (!ok) { window.captchaLastError = 'loader-timeout'; return null; }
                return executeV3(action).then((t) => {
                    window.captchaLastError = t ? null : (window.captchaLastError || 'v3-execute-failed');
                    return t;
                });
            });
        }
        const overlay = document.getElementById('captcha-overlay');
        const container = document.getElementById('captcha-widget');
        if (!overlay || !container || !siteKey()) return Promise.resolve(null);
        if (captchaResolve) { const r = captchaResolve; captchaResolve = null; r(null); }
        let settle;
        const prompt = new Promise((resolve) => { settle = resolve; });
        captchaResolve = settle;
        widgetErrors = 0;
        window.captchaLastError = null;
        // Opened first: a widget drawn in a hidden box comes out with no size.
        overlay.classList.add('show');
        if (!layer) layer = App.escLayer(overlay, () => finish(null));
        if (layer) layer.on(opener);
        waitForLib(8000).then((ok) => {
            if (captchaResolve !== settle) return;
            if (!ok && !libUsable()) { window.captchaLastError = 'loader-timeout'; finish(null); return; }
            try {
                if (hasWidget()) {
                    resetWidget();
                } else {
                    // A provider that refuses gives undefined and throws nothing.
                    const id = renderWidget(container);
                    if (id === null || id === undefined) {
                        dropWidget();
                        window.captchaLastError = 'render-failed';
                        finish(null);
                        return;
                    }
                    captchaWidgetId = id;
                }
            } catch (e) {
                dropWidget();
                window.captchaLastError = 'render-failed';
                finish(null);
            }
        });
        return prompt;
    };

    let pressedOnOverlay = false;
    document.addEventListener('mousedown', (e) => {
        const overlay = document.getElementById('captcha-overlay');
        pressedOnOverlay = !!overlay && e.target === overlay;
    }, true);
    document.addEventListener('click', (e) => {
        const overlay = document.getElementById('captcha-overlay');
        if (!overlay || !overlay.classList.contains('show')) return;
        if (e.target === overlay) {
            if (pressedOnOverlay) finish(null);
            pressedOnOverlay = false;
            return;
        }
        if (e.target.closest && e.target.closest('.captcha-cancel, #captcha-cancel')) {
            e.preventDefault();
            finish(null);
        }
    });
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        const overlay = document.getElementById('captcha-overlay');
        if (overlay && overlay.classList.contains('show')) finish(null);
    });
})();
