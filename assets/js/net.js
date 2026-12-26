(function () {
    'use strict';

    const READ = 20, WRITE = 60;
    const BYTES_PER_SECOND = 10000;
    const TRIES = 3;

    const isWrite = (opts) => String(opts.method || 'GET').toUpperCase() !== 'GET';
    const weight = (body) => (typeof body === 'string' ? body.length
        : body instanceof FormData ? [...body.values()].reduce((n, v) => n + (v.size || v.length || 0), 0) : 0);

    async function once(url, opts, seconds) {
        const stop = new AbortController();
        const give = () => stop.abort();
        let late = false;
        if (opts.signal) {
            if (opts.signal.aborted) give();
            else opts.signal.addEventListener('abort', give, { once: true });
        }
        const timer = seconds > 0 ? setTimeout(() => { late = true; give(); }, seconds * 1000) : 0;
        try {
            const res = await fetch(url, Object.assign({}, opts, { signal: stop.signal }));
            const body = await res.arrayBuffer();
            return new Response(body.byteLength ? body : null, { status: res.status, statusText: res.statusText, headers: res.headers });
        } catch (e) {
            if (late) throw Object.assign(new Error('timeout'), { name: 'TimeoutError', lost: true });
            throw Object.assign(new Error(String(e && e.message)), { name: e && e.name, lost: true });
        } finally {
            clearTimeout(timer);
            if (opts.signal) opts.signal.removeEventListener('abort', give);
        }
    }

    function keepToken(token) {
        const meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) meta.setAttribute('content', token);
        if (document.body.dataset.csrf) document.body.dataset.csrf = token;
        document.querySelectorAll('input[name="csrf_token"], input[type="hidden"][id$="-csrf"]').forEach((i) => { i.value = token; });
    }

    function withToken(opts, token) {
        const next = Object.assign({}, opts);
        if (opts.headers && 'X-CSRF-Token' in opts.headers) next.headers = Object.assign({}, opts.headers, { 'X-CSRF-Token': token });
        if (opts.body instanceof FormData) {
            if (opts.body.has('csrf_token')) opts.body.set('csrf_token', token);
        } else if (typeof opts.body === 'string') {
            try {
                const body = JSON.parse(opts.body);
                if (body && typeof body === 'object' && 'csrf_token' in body) next.body = JSON.stringify(Object.assign(body, { csrf_token: token }));
            } catch (e) { }
        }
        return next;
    }

    let pressed = null;
    const inPanel = () => !!document.body.dataset.apiBase;
    document.addEventListener('click', (e) => { const b = e.target.closest && e.target.closest('button'); if (b) pressed = b; }, true);
    document.addEventListener('submit', (e) => { pressed = e.submitter || e.target.querySelector('button:not([type="button"])') || pressed; }, true);

    function sending(opts) {
        const button = pressed;
        if (!button || !isWrite(opts) || inPanel()) return () => {};
        let said = false;
        const timer = setTimeout(() => {
            if (!button.isConnected || !button.disabled || button.offsetWidth < 90 || button.classList.contains('as-waiting')) return;
            said = true;
            button.setAttribute('data-as-wait', t.key('js.common.sending'));
            button.classList.add('as-waiting');
        }, 3000);
        return () => {
            clearTimeout(timer);
            if (!said) return;
            button.classList.remove('as-waiting');
            button.removeAttribute('data-as-wait');
        };
    }

    async function siteFetch(url, opts, seconds) {
        opts = opts || {};
        const limit = seconds !== undefined ? seconds : inPanel() ? 0 : (isWrite(opts) ? WRITE + Math.round(weight(opts.body) / BYTES_PER_SECOND) : READ);
        const done = sending(opts);
        try {
            for (let n = 1; ; n++) {
                const res = await once(url, opts, limit);
                if (res.status !== 403 && res.status !== 401) return res;
                const said = await res.clone().json().catch(() => null);
                if (res.status === 403 && said && said.code === 'csrf' && said.csrf_token && n < TRIES) {
                    keepToken(said.csrf_token);
                    opts = withToken(opts, said.csrf_token);
                    continue;
                }
                if (res.status === 401 && said && said.error === 'login_required') document.dispatchEvent(new CustomEvent('site:signedout'));
                return res;
            }
        } finally { done(); }
    }

    async function siteAnswer(url, opts, seconds) {
        const lost = (code, words) => ({ success: false, lost: true, code, error: t.key(words), message: t.key(words) });
        let res;
        try { res = await siteFetch(url, opts, seconds); }
        catch (e) { return e && e.name === 'TimeoutError' ? lost('timeout', 'js.common.net_timeout') : lost('offline', 'js.common.net_offline'); }
        let json = null;
        try { json = await res.json(); } catch (e) { }
        if (json && typeof json === 'object') return json;
        return lost('invalid', res.status === 413 ? 'js.common.net_too_large' : 'js.common.net_invalid');
    }

    const address = (endpoint) => (document.body.dataset.apiBase || (typeof APP_API === 'string' ? APP_API : 'api.php?endpoint=')) + endpoint;
    const token = () => (document.querySelector('meta[name="csrf-token"]') || {}).content || document.body.dataset.csrf || '';

    window.getJson = (endpoint, seconds) => siteAnswer(address(endpoint), { headers: { Accept: 'application/json' } }, seconds);
    window.postJson = (endpoint, body) => siteAnswer(address(endpoint), {
        method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(Object.assign({ csrf_token: token() }, body)),
    });
    // fetch() does not tell how much of a file has gone.
    window.siteUpload = (endpoint, form, headers, onProgress, tries = TRIES) => new Promise((resolve) => {
        const x = new XMLHttpRequest();
        x.open('POST', address(endpoint));
        Object.entries(Object.assign({ Accept: 'application/json' }, headers)).forEach(([k, v]) => x.setRequestHeader(k, v));
        x.upload.addEventListener('progress', (e) => { if (e.lengthComputable && e.total > 0) onProgress(e.loaded / e.total); });
        x.addEventListener('load', () => {
            let json = null;
            try { json = JSON.parse(x.responseText); } catch (e) { }
            if (x.status !== 403 || !json || json.code !== 'csrf' || !json.csrf_token || tries < 2) { resolve({ status: x.status, json }); return; }
            keepToken(json.csrf_token);
            const next = withToken({ headers, body: form }, json.csrf_token);
            resolve(window.siteUpload(endpoint, next.body, next.headers, onProgress, tries - 1));
        });
        ['error', 'abort'].forEach((ev) => x.addEventListener(ev, () => resolve({ status: 0, json: null })));
        x.send(form);
    });
    window.siteToken = keepToken;
    window.siteFetch = siteFetch;
    window.siteAnswer = siteAnswer;
})();
