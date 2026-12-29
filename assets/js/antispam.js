(function () {
    'use strict';

    function tr(key, vars, fallback, keyed) {
        if (t.has(key)) return keyed ? t.key(key, vars || {}) : t(key, vars || {});
        return fallback !== undefined ? fallback : key;
    }

    function sentence(r, left) {
        const a = r && r.antispam;
        if (!a) return (r && r.message) || '';
        if (a.key && t.has(a.key)) {
            return t.key(a.key, Object.assign({}, a.vars || {}, left > 0 ? { time: timeText(left) } : {}));
        }
        if (left > 0 && typeof a.tpl === 'string' && a.tpl.indexOf('{time}') !== -1) return a.tpl.split('{time}').join(timeText(left));
        return r.message || '';
    }

    function isCaptcha(r) {
        return !!(r && (r.captcha_required || (r.antispam && r.antispam.kind === 'captcha')));
    }

    function waitSeconds(r) {
        if (!r || !r.antispam || r.antispam.kind === 'captcha') return 0;
        return Math.max(0, Math.round(Number(r.retry_after || r.antispam.seconds || 0)));
    }

    function timeText(s) {
        s = Math.max(1, Math.round(s));
        const u = (k, d) => tr('js.antispam.u_' + k, null, d);
        if (s < 60) return s + ' ' + u('s', 's');
        if (s < 3600) {
            const m = Math.floor(s / 60), r = s % 60;
            return m + ' ' + u('min', 'min') + (r ? ' ' + r + ' ' + u('s', 's') : '');
        }
        let h = Math.floor(s / 3600), m = Math.ceil((s % 3600) / 60);
        if (m === 60) { h++; m = 0; }
        return h + ' ' + u('h', 'h') + (m ? ' ' + m + ' ' + u('min', 'min') : '');
    }

    function clock(s) {
        s = Math.max(0, Math.round(s));
        if (s < 60) return s + ' ' + tr('js.antispam.u_s', null, 's');
        const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), r = s % 60;
        const pad = (n) => (n < 10 ? '0' : '') + n;
        return h > 0 ? h + ':' + pad(m) + ':' + pad(r) : m + ':' + pad(r);
    }

    const running = new Map();

    function waiting(button) { return !!button && running.has(button); }

    function stop(button) {
        const e = running.get(button);
        if (e) e.finish(true);
    }

    function countdown(button, seconds, opts) {
        opts = opts || {};
        if (!button || !(seconds > 0)) return Promise.resolve();
        stop(button);
        const until = Date.now() + seconds * 1000;
        const note = typeof opts.note === 'function' ? opts.note : null;
        const tpl = typeof opts.tpl === 'string' && opts.tpl.indexOf('{time}') !== -1 ? opts.tpl : '';
        const answer = opts.answer && opts.answer.antispam ? opts.answer : null;
        button.classList.add('as-waiting');
        button.setAttribute('aria-disabled', 'true');
        return new Promise((resolve) => {
            let entry = null;
            const finish = (quiet) => {
                if (!entry) return;
                clearInterval(entry.timer);
                running.delete(button);
                entry = null;
                button.removeAttribute('data-as-wait');
                button.classList.remove('as-waiting');
                button.removeAttribute('aria-disabled');
                button.disabled = false;
                if (!quiet && note) note(opts.doneText !== undefined ? opts.doneText : '');
                if (!quiet && typeof opts.onDone === 'function') opts.onDone();
                resolve();
            };
            const tick = () => {
                const left = Math.ceil((until - Date.now()) / 1000);
                if (left <= 0) { finish(false); return; }
                button.disabled = true;
                button.setAttribute('data-as-wait', clock(left));
                if (note && answer) note(sentence(answer, left));
                else if (note && tpl) note(tpl.split('{time}').join(timeText(left)));
            };
            entry = { timer: setInterval(tick, 250), finish };
            running.set(button, entry);
            tick();
        });
    }

    async function solve(answer, action) {
        window.captchaEnsure(answer && answer.captcha ? answer.captcha : null);
        const tok = await window.showCaptchaModal({ action: action || 'submit' });
        return tok || null;
    }

    function cancelled() {
        const gone = window.captchaWasUnavailable();
        return { success: false, error: 'captcha_cancelled',
                 message: tr(gone ? 'js.app.captcha_unavailable' : 'js.app.captcha_cancelled', null, undefined, true) };
    }

    async function send(doPost, opts) {
        opts = opts || {};
        const note = typeof opts.note === 'function' ? opts.note : null;
        let extra = {};
        if (opts.solveFirst) {
            const tok = await solve(null, opts.action);
            if (!tok) return cancelled();
            extra = { captcha_token: tok, 'g-recaptcha-response': tok };
        }
        let r = await doPost(extra);
        for (let i = 0; i < 2 && isCaptcha(r); i++) {
            if (note && r && r.message) note(sentence(r, 0));
            const tok = await solve(r, opts.action);
            if (!tok) return cancelled();
            if (note) note(tr('js.antispam.solving', null, '', true));
            r = await doPost({ captcha_token: tok, 'g-recaptcha-response': tok });
        }
        const s = waitSeconds(r);
        if (s > 0 && opts.button) {
            countdown(opts.button, s, { note, tpl: r.antispam && r.antispam.tpl, answer: r, doneText: opts.doneText });
        }
        return r;
    }

    // One thing a person sends: the button waits, `msg` says what happened. The answer, or null when it was refused.
    async function write(endpoint, body, o) {
        o.button.disabled = true;
        o.msg.textContent = t.key('js.common.sending');
        const r = await send((extra) => postJson(endpoint, Object.assign({}, body, extra)),
            { button: o.button, note: (s) => { o.msg.textContent = s || ''; }, action: endpoint, solveFirst: o.solveFirst });
        const waits = waiting(o.button);
        if (!waits) o.button.disabled = false;
        if (!waits || r.success) o.msg.textContent = r.success ? '' : o.failed ? o.failed(r) : window.siteErrorText(r, o.error);
        return r.success ? r : null;
    }

    window.Antispam = { send, write, countdown, waitSeconds, waiting, sentence };
})();
