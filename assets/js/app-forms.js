(function () {
    'use strict';
    const App = window.App;
    const { csrfToken } = App;

    function requestCaptchaToken(action) {
        if (typeof window.showCaptchaModal !== 'function') return Promise.resolve(null);
        return window.showCaptchaModal({ action: action || 'submit' });
    }

    function captchaUnavailable() {
        return typeof window.captchaWasUnavailable === 'function' && window.captchaWasUnavailable();
    }

    const noCaptcha = () => captchaUnavailable() ? { error: t.key('js.app.captcha_unavailable'), code: 'captcha_unavailable' }
        : { error: t.key('js.app.captcha_cancelled'), code: 'captcha_cancelled' };

    async function fetchWithCaptcha(endpoint, data, solveFirst) {
        if (solveFirst instanceof HTMLElement) solveFirst = solveFirst.dataset.captchaFirst === 'always' || (solveFirst.dataset.captchaFirst === '1' && !captchaSolved);
        const json = await withCaptcha(endpoint, data, solveFirst);
        if (json && json.captcha_solved) captchaSolved = true;
        return json;
    }
    let captchaSolved = false;

    async function withCaptcha(endpoint, data, solveFirst) {
        if (solveFirst && !data['captcha_token']) {
            const pre = await requestCaptchaToken(endpoint);
            if (!pre) return noCaptcha();
            data['captcha_token'] = pre;
            data['g-recaptcha-response'] = pre;
        }
        const json = await postJson(endpoint, data);

        if (json.captcha_required) {
            const token = await requestCaptchaToken(endpoint);
            if (!token) return noCaptcha();
            data['captcha_token'] = token;
            data['g-recaptcha-response'] = token;
            if (data.csrf_token) data.csrf_token = csrfToken();
            let last = null;
            for (let attempt = 1; attempt <= 3; attempt++) {
                last = await postJson(endpoint, data);
                if (!last.captcha_required) return last;
                if (attempt < 3) await new Promise(r => setTimeout(r, 1000));
            }
            return last;
        }
        return json;
    }

    const cooldowns = new WeakMap();
    function startCooldown(btn, seconds) {
        if (cooldowns.has(btn)) cooldowns.get(btn)();
        let remaining = seconds;
        btn.disabled = true;
        const draw = () => btn.setAttribute('data-as-wait', t.key('js.app.wait_seconds', {n: remaining}));
        btn.classList.add('as-waiting');
        draw();
        document.addEventListener('langswap', draw);
        const stop = () => {
            clearInterval(interval);
            cooldowns.delete(btn);
            document.removeEventListener('langswap', draw);
            btn.classList.remove('as-waiting');
            btn.removeAttribute('data-as-wait');
            btn.disabled = false;
        };
        const interval = setInterval(() => { if (--remaining <= 0) stop(); else draw(); }, 1000);
        cooldowns.set(btn, stop);
    }

    async function submitOnce(btn, work) {
        if (btn.disabled) return;
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.setAttribute('data-as-wait', t.key('js.app.checking'));
        btn.classList.add('as-waiting');
        try { await work(); } finally {
            btn.classList.remove('as-waiting');
            btn.removeAttribute('data-as-wait');
            btn.removeAttribute('aria-busy');
            btn.disabled = false;
            if (document.activeElement === document.body) btn.focus();
        }
    }

    function showFormSubmitError(form, alert, btn, json, messages = {}, seconds = 5) {
        const map = { rate_limit: t.key('js.app.rate_limit'), ...messages };
        const code = json && (map[json.code] ? json.code : json.error);
        alert.className = 'alert alert-error show';
        alert.textContent = (code && map[code]) ? map[code] : ((json && typeof json.message === 'string' && json.message) || code || t.key('js.app.error_occurred'));
        if (json && Array.isArray(json.fields)) {
            json.fields.forEach(f => {
                const input = form.querySelector(`[name="${f}"]`);
                if (!input) return;
                input.closest('.form-group')?.classList.add('has-error');
                input.setAttribute('aria-invalid', 'true');
            });
        }
        showAnswer(alert);
        if (seconds > 0) startCooldown(btn, seconds);
    }

    function liveValidate(input, check) {
        if (!input) return () => true;
        const group = input.closest('.form-group');
        const msg = group ? group.querySelector('.error-msg') : null;
        if (msg && !msg.id) msg.id = (input.id || 'field') + '-error';
        let touched = false;
        const apply = () => {
            const bad = touched && !check();
            if (group) group.classList.toggle('has-error', bad);
            input.setAttribute('aria-invalid', bad ? 'true' : 'false');
            if (msg) {
                const ids = (input.getAttribute('aria-describedby') || '').split(/\s+/).filter((x) => x && x !== msg.id);
                if (bad) ids.push(msg.id);
                if (ids.length) input.setAttribute('aria-describedby', ids.join(' ')); else input.removeAttribute('aria-describedby');
            }
            return bad;
        };
        input.addEventListener('input', apply);
        // Not when it is left for the send button: the message would push that button from under the finger.
        input.addEventListener('blur', (e) => { if (e.relatedTarget && e.relatedTarget.type === 'submit') return; touched = true; apply(); });
        return (forceTouch) => { if (forceTouch) touched = true; apply(); return check(); };
    }
    function focusFirstBad(form) {
        const bad = form && form.querySelector('[aria-invalid="true"]');
        if (bad) { try { bad.focus({ preventScroll: false }); } catch (e) { bad.focus(); } return true; }
        return false;
    }
    function formFields(form, checks) {
        const tests = Object.entries(checks).map(([name, check]) => liveValidate(form.elements[name], () => check(form.elements[name].value.trim())));
        return () => tests.map((test) => test(true)).every(Boolean) || !focusFirstBad(form) && false;
    }
    function countSigns(field, out) {
        if (!field || !out) return;
        const max = parseInt(field.dataset.maxlength || '2000', 10);
        const say = () => {
            const n = field.value.length;
            out.textContent = n + '/' + max;
            out.style.color = n >= max ? 'var(--error)' : n > max * 0.9 ? 'var(--warning)' : '';
        };
        field.addEventListener('input', say);
        say();
    }
    function showAnswer(box) { box.scrollIntoView({ block: 'center' }); }
    function showResult(box) { box.style.display = 'block'; box.focus({ preventScroll: true }); box.scrollIntoView({ block: 'nearest' }); }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('.form-group input, .form-group textarea').forEach(el => {
            el.addEventListener('input', () => {
                el.closest('.form-group')?.classList.remove('has-error');
                el.removeAttribute('aria-invalid');
            });
        });
    });

    Object.assign(App, { fetchWithCaptcha, showResult, showFormSubmitError, formFields, showAnswer, startCooldown, liveValidate, focusFirstBad, submitOnce, countSigns });
})();
