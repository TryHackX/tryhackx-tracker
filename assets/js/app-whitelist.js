(function () {
    'use strict';
    const App = window.App;
    const { wlCountInput, hashCounter, csrfToken, fetchWithCaptcha, startCooldown, showFormSubmitError, wlParseToken } = App;

    function initWhitelistPage() {
        const form = document.getElementById('wl-form');
        const checkForm = document.getElementById('wl-check-form');
        if (form) {
            const ta = document.getElementById('wl-input');
            const counter = document.getElementById('wl-counter');
            let given = '';
            try { given = decodeURIComponent(location.hash.slice(1)); } catch (e) { }
            if (!ta.value && wlCountInput(given).valid) ta.value = given;
            hashCounter(ta, counter);
            form.addEventListener('submit', handleWhitelistSubmit);
        }
        if (checkForm) checkForm.addEventListener('submit', handleWhitelistCheck);
    }

    async function handleWhitelistSubmit(e) {
        e.preventDefault();
        const form = e.target;
        const alert = document.getElementById('wl-alert');
        const btn = document.getElementById('wl-submit');
        const ta = document.getElementById('wl-input');
        const group = ta.closest('.form-group');
        const max = parseInt(ta.dataset.max || '20', 10);
        alert.className = 'alert';
        group.classList.remove('has-error');

        const c = wlCountInput(ta.value);
        if (c.valid === 0) { group.classList.add('has-error'); return; }
        if (c.valid > max) {
            alert.className = 'alert alert-error show';
            alert.textContent = t.key('js.app.wl_too_many', {n: max});
            return;
        }
        const descBusy = document.getElementById('wl-desc');
        if (descBusy && window.ImagesEditor && window.ImagesEditor.busy(descBusy)) {
            alert.className = 'alert alert-error show';
            alert.textContent = t.key('js.images.wait_uploads');
            return;
        }
        btn.disabled = true;
        const busy = (on) => {
            btn.classList.toggle('as-waiting', on);
            if (on) btn.setAttribute('data-as-wait', t.key('js.app.wl_registering')); else btn.removeAttribute('data-as-wait');
        };
        busy(true);
        const srcEl = document.getElementById('wl-source');
        const descEl = document.getElementById('wl-desc');
        const fmtEl = document.getElementById('wl-desc-format');
        const payload = { input: ta.value, csrf_token: csrfToken(form) };
        if (srcEl && srcEl.value.trim()) payload.source_url = srcEl.value.trim();
        if (descEl && descEl.value.trim()) {
            payload.description = descEl.value;
            payload.description_format = fmtEl ? fmtEl.value : 'bbcode';
        }
        const pubEl = document.getElementById('wl-public');
        if (pubEl && pubEl.checked) payload.submitter_public = 1;
        const json = await fetchWithCaptcha('whitelist_submit', payload, form);
        if (json.success) {
            alert.className = 'alert alert-success show';
            const results = Array.isArray(json.results) ? json.results : [];
            const n = {};
            results.forEach(r => { n[r.status] = (n[r.status] || 0) + 1; });
            const parts = ['added', 'exists', 'waiting', 'banned', 'rejected', 'invalid'].filter(k => n[k]).map(k => t.key('js.app.wl_sum_' + k, {n: n[k]}));
            if (n.exists && pubEl && pubEl.checked) parts.push(t.key('js.app.wl_exists_not_yours'));
            const msg = [];
            parts.forEach((p, i) => { if (i) msg.push(', '); msg.push(p); });
            msg.push('.');
            if (n.added) {
                const secs = json.active_in_seconds;
                msg.push(' ', secs === null ? t.key('js.app.wl_active_by_hand') : (secs > 0 ? t.key('js.app.wl_active_within', {n: secs}) : t.key('js.app.wl_active_now')));
            }
            if (json.file_ok === false) msg.push(' ', t.key('js.app.wl_file_warning'));
            if (json.probe && json.probe.on && (json.probe.hashes || []).length) {
                msg.push(' ', t.key('js.app.wl_probe_checking'));
                if (window.wlWatchProbe) window.wlWatchProbe(json.probe.hashes, json.probe.timeout_minutes);
            }
            if (json.content_proposed) {
                msg.push(' ', t.key('js.app.wl_content_proposed'));
            } else if (json.content_pending) {
                msg.push(' ', t.key('js.app.wl_content_pending'));
            } else if (json.content_error) {
                msg.push(' ', t.key('js.app.wl_content_error', {error: json.content_error}));
            }
            if (json.content_note) msg.push(' ', json.content_note);
            alert.replaceChildren(...msg);
            renderWhitelistResults(json);
            const wrong = results.filter(r => r.status === 'invalid' && r.input).map(r => r.input);
            const put = (box, value) => { box.value = value; box.dispatchEvent(new Event('input', { bubbles: true })); };
            put(ta, window.splitHashInput(ta.value).filter(tok => wrong.some(w => tok.startsWith(w))).join('\n'));
            if (json.content_saved || json.content_proposed) {
                if (srcEl) put(srcEl, '');
                if (descEl) {
                    descEl.closest('.rt-editor')?.querySelector('.rt-tab[data-rt="write"]')?.click();
                    put(descEl, '');
                }
            }
            busy(false);
            startCooldown(btn, 10);
        } else {
            busy(false);
            const messages = {
                rate_limit: t.key('js.app.wl_err_rate_limit'),
                daily_cap: t.key('js.app.wl_err_daily_cap'),
                too_many: t.key('js.app.wl_too_many', {n: max}),
                no_valid: t.key('js.app.wl_err_no_valid'),
                registration_disabled: t.key('js.app.wl_err_disabled'),
                registration_unavailable: t.key('js.app.wl_err_unavailable'),
                captcha_cancelled: t.key('js.app.captcha_cancelled_2'),
            };
            const wait = window.Antispam.waitSeconds(json);
            showFormSubmitError(form, alert, btn, json, messages, wait > 0 ? 0 : (json && json.retry_after ? Math.min(120, parseInt(json.retry_after, 10) || 60) : 5));
            if (wait > 0) window.Antispam.countdown(btn, wait, {});
            if (json && Array.isArray(json.results)) renderWhitelistResults(json);
        }
    }

    function renderWhitelistResults(json) {
        const box = document.getElementById('wl-results');
        const list = document.getElementById('wl-results-list');
        if (!box || !list) return;
        list.textContent = '';
        const results = Array.isArray(json.results) ? json.results : [];
        if (!results.length) { box.hidden = true; return; }
        const labels = ['added', 'exists', 'waiting', 'rejected', 'banned', 'invalid'].reduce((o, k) => { o[k] = t.key('js.app.wl_label_' + k); return o; }, {});
        results.forEach(r => {
            const row = document.createElement('div');
            row.className = 'wl-row wl-' + (r.status || 'invalid');
            const badge = document.createElement('span');
            badge.className = 'wl-badge';
            badge.textContent = labels[r.status] || r.status;
            const main = document.createElement('div');
            main.className = 'wl-row-main';
            const hash = document.createElement('code');
            hash.className = r.hash ? 'wl-hash' : 'wl-hash wl-typed';
            hash.textContent = r.hash || r.input || '';
            main.appendChild(hash);
            if (r.error) {
                const err = document.createElement('div');
                err.className = 'wl-error';
                err.textContent = r.error;
                main.appendChild(err);
            }
            const magnet = r.hash && json.magnets ? json.magnets[r.hash] : null;
            if (magnet) {
                const mrow = document.createElement('div');
                mrow.className = 'wl-magnet';
                const mcode = document.createElement('code');
                mcode.textContent = magnet;
                const b = Dom.iconButton('button', 'copy-btn wl-copy', 'bi-copy', t.key('js.app.copy_magnet'));
                b.addEventListener('click', () => window.ShareLink(b, magnet, t.key('js.app.copy_magnet')));
                mrow.appendChild(mcode);
                mrow.appendChild(b);
                main.appendChild(mrow);
            }
            row.appendChild(badge);
            row.appendChild(main);
            list.appendChild(row);
        });
        box.hidden = false;
    }

    async function handleWhitelistCheck(e) {
        e.preventDefault();
        const input = document.getElementById('wl-check-input');
        const alert = document.getElementById('wl-check-alert');
        const btn = document.getElementById('wl-check-submit');
        const raw = input.value.trim();
        alert.className = 'alert';
        const h = wlParseToken(raw);
        if (!h) {
            alert.className = 'alert alert-error show';
            alert.textContent = t.key('js.app.wl_check_enter');
            return;
        }
        btn.disabled = true;
        try {
            const json = await getJson('whitelist_check&hash=' + encodeURIComponent(h));
            if (json.success) {
                if (json.banned) {
                    alert.className = 'alert alert-error show';
                    alert.textContent = t.key('js.app.wl_check_banned', {hash: json.hash});
                } else if (['review', 'rejected', 'failed'].includes(json.state)) {
                    alert.className = 'alert alert-error show';
                    alert.textContent = t.key('js.app.wl_check_' + json.state, {hash: json.hash});
                } else if (json.whitelisted) {
                    alert.className = 'alert alert-success show';
                    alert.replaceChildren(...[t.key('js.app.wl_check_registered', {hash: json.hash})]
                        .concat(json.added_at ? [' ', t.key('js.app.wl_check_since', {date: json.added_at})] : [], ['.']));
                } else {
                    alert.className = 'alert alert-error show';
                    alert.textContent = json.mode === 'whitelist' ? t.key('js.app.wl_check_not_registered', {hash: json.hash}) : t.key('js.app.wl_check_open', {hash: json.hash});
                }
            } else {
                alert.className = 'alert alert-error show';
                alert.textContent = siteErrorText(json, 'js.app.lookup_failed');
            }
        } finally {
            startCooldown(btn, 3);
        }
    }

    (function () {
        'use strict';
        const box = document.getElementById('wl-probe');
        if (!box) return;
        const list = document.getElementById('wl-probe-list');
        const note = document.getElementById('wl-probe-note');
        let timer = null;
        let started = 0;
        let missed = 0;
        let watched = null;

        const LABEL = {
            probing: [t.key('js.app.probe_checking'), 'wl-probe-wait'],
            passed:  [t.key('js.app.probe_passed'), 'wl-probe-ok'],
            failed:  [t.key('js.app.probe_failed'), 'wl-probe-bad'],
            none:    [t.key('js.app.wl_label_added'), 'wl-probe-ok'],
            unknown: [t.key('js.app.probe_failed'), 'wl-probe-bad'],
        };

        function draw(items) {
            list.textContent = '';
            Object.keys(items).forEach(hash => {
                const it = items[hash];
                const li = document.createElement('li');
                const [text, cls] = LABEL[it.state] || LABEL.unknown;
                li.className = 'wl-probe-item ' + cls;

                const head = document.createElement('div');
                head.className = 'wl-probe-head';
                const name = document.createElement('strong');
                name.textContent = it.name || hash.slice(0, 16) + '…';
                head.appendChild(name);
                const st = document.createElement('span');
                st.className = 'wl-probe-state';
                st.textContent = text;
                head.appendChild(st);
                li.appendChild(head);

                const detail = document.createElement('div');
                detail.className = 'wl-probe-detail';
                if (it.state === 'passed' || it.state === 'none') {
                    const bits = [];
                    if (it.seeders != null) bits.push(t.key('js.app.probe_swarm', {seeders: it.seeders, leechers: it.leechers || 0}));
                    if (it.files != null) bits.push(...(bits.length ? [' · '] : []), t.plural(it.files, 'js.app.files'));
                    detail.replaceChildren(...bits);
                } else if (it.state === 'failed' || it.state === 'unknown') {
                    detail.textContent = it.error || t.key('js.app.probe_not_passed');
                } else {
                    detail.textContent = it.meta === 'done'
                        ? t.key('js.app.probe_meta_done')
                        : t.key('js.app.probe_meta_wait');
                }
                li.appendChild(detail);
                list.appendChild(li);
            });
        }

        async function poll() {
            clearTimeout(timer);
            if (document.hidden) { timer = null; return; }
            const me = watched;
            const timeout = me.timeout;
            const r = await getJson('whitelist_probe&hashes=' + encodeURIComponent(me.hashes.join(',')));
            if (me !== watched) return;
            if (!r || !r.success) {
                if (++missed > 3) {
                    note.textContent = siteErrorText(r, 'js.app.probe_progress_failed');
                    watched = null;
                    return;
                }
                timer = setTimeout(poll, [5000, 10000, 20000][missed - 1]);
                return;
            }
            missed = 0;
            draw(r.items);
            const waiting = Object.keys(r.items).filter(h => r.items[h].state === 'probing').length;
            const late = Date.now() - started > (timeout + 1) * 60000;
            if (waiting === 0 || late) {
                note.textContent = waiting === 0 ? t.key('js.common.done') : t.key('js.app.probe_timed_out', {timeout});
                watched = null;
                return;
            }
            const mins = Math.round((Date.now() - started) / 60000);
            note.replaceChildren(t.key('js.app.probe_waiting', {n: waiting, timeout}),
                ...(mins >= 1 ? [' ', t.key('js.app.probe_so_far', {mins: mins})] : []));
            timer = setTimeout(poll, 3000);
        }
        document.addEventListener('visibilitychange', () => { if (!document.hidden && watched) poll(); });

        window.wlWatchProbe = function (hashes, timeoutMinutes) {
            if (!hashes || !hashes.length) return;
            started = Date.now();
            missed = 0;
            watched = { hashes, timeout: timeoutMinutes || 10 };
            box.hidden = false;
            note.textContent = hashes.length === 1 ? t.key('js.app.probe_start_one') : t.key('js.app.probe_start_many', {n: hashes.length});
            poll();
        };
    })();

    document.addEventListener('DOMContentLoaded', () => {
        initWhitelistPage();
    });
})();
