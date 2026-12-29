(function () {
    'use strict';
    const $id = (x) => document.getElementById(x);
    const App = window.App = {};

    window.NavUnread = {
        notif: 0,
        pm: 0,
        shout: 0,
        seed: function () {
            var b = document.getElementById('nav-unread'), s = document.getElementById('nav-shout-unread');
            if (b) { this.notif = Math.max(0, Number(b.dataset.nNotif) || 0); this.pm = Math.max(0, Number(b.dataset.nPm) || 0); }
            if (s) this.shout = Math.max(0, Number(s.dataset.nShout) || 0);
        },
        set: function (kind, n) {
            this[kind] = Math.max(0, Number(n) || 0);
            this.render();
        },
        readAt: 0,
        take: function (answer, asked) {
            this.notif = Math.max(0, Number(answer.unread) || 0);
            if (asked >= this.readAt) this.shout = Math.max(0, Number(answer.unread_shout) || 0);
            this.set('pm', answer.unread_pm);
        },
        shoutRead: function () {
            this.readAt = Date.now();
            this.set('shout', 0);
        },
        render: function () {
            var b = document.getElementById('nav-unread');
            if (b) {
                var total = this.notif + this.pm;
                b.textContent = total ? String(total) : '';
                b.hidden = total <= 0;
            }
            var s = document.getElementById('nav-shout-unread');
            if (s) {
                s.textContent = this.shout ? String(this.shout) : '';
                s.hidden = this.shout <= 0;
                var menu = document.getElementById('nav-menu-btn');
                if (menu) menu.classList.toggle('has-news', this.shout > 0);
            }
        },
    };

    window.siteErrorText = function (answer, fallback) {
        const said = String((answer && (answer.message || answer.error)) || '');
        if (!/^[a-z0-9_]*$/.test(said)) return said;
        return t.key(t.has('js.err.' + said) ? 'js.err.' + said : fallback, { n: Math.ceil((Number(answer && answer.retry_after) || 3600) / 60) });
    };

    window.saveFailed = function (answer) {
        if (answer && answer.error === 'login_required') return;
        siteToast({ text: siteErrorText(answer, 'js.app.update_failed'), key: 'save-failed', life: 8000 });
    };

    window.saveField = function (field, endpoint, body, done) {
        if (!field) return;
        const value = field.type === 'checkbox' ? 'checked' : 'value';
        let saved = field[value];
        field.addEventListener('change', async () => {
            const focused = document.activeElement === field;
            field.disabled = true;
            const r = await postJson(endpoint, Object.assign({ csrf_token: csrfToken() }, body(field[value])));
            field.disabled = false;
            if (focused) field.focus({ preventScroll: true });
            if (!r.success) {
                field[value] = saved;
                saveFailed(r);
                return;
            }
            saved = field[value];
            pubTip(value === 'checked' ? field.closest('label').querySelector('.search-check-box') || field : field, t.key('js.common.saved'));
            if (done) done(r);
        });
    };

    function copyText(btn, sourceId) {
        const from = document.getElementById(sourceId), text = from ? from.textContent.trim() : '';
        if (text) window.ShareLink(btn, text, btn.getAttribute('aria-label') || btn.textContent.trim());
    }

    function revealEmail(el) {
        if (typeof OBF_EMAIL === 'undefined') return;
        const email = OBF_EMAIL.map(c => String.fromCharCode(c)).join('');
        el.textContent = email;
        el.href = 'mailto:' + email;
        el.removeAttribute('data-reveal-email');
    }

    const paneWork = new Map();

    function whenOpened(el, work) {
        const pane = el.closest('.acc-pane');
        if (pane && pane.hidden) paneWork.set(el, work);
        else work();
    }

    function sortMarkPub(th, dir, first) {
        if (dir && first) th.setAttribute('aria-sort', dir === 'asc' ? 'ascending' : 'descending');
        else th.removeAttribute('aria-sort');
    }

    function escHtml(str) {
        if (t.isKey(str)) return t.html(str);
        if (!str) return '';
        const d = document.createElement('div');
        d.textContent = str;
        return d.innerHTML;
    }

    function escAttr(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;').replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    function csrfToken(el) {
        const node = el && el.nodeType === 1 ? el : null;
        const namer = node ? node.closest('[data-csrf]') : null;
        const named = namer ? document.getElementById(namer.dataset.csrf) : null;
        if (named && typeof named.value === 'string' && named.value !== '') return named.value;
        const form = node ? node.closest('form') : null;
        const own = form ? form.querySelector('input[name="csrf_token"]') : null;
        if (own && own.value) return own.value;
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    }

    window.csrfToken = csrfToken;

    window.SiteWindows = (() => {
        const open = [], waiting = [];
        let held = !!(history.state && history.state.over), leaving = false;
        const hold = () => {
            if (held || leaving) return;
            try { history.pushState({ over: 1 }, '', location.href); held = true; } catch (e) { }
        };
        const settle = () => { while (!leaving && waiting.length) waiting.shift()(); };
        window.addEventListener('popstate', (e) => {
            const ours = leaving;
            leaving = false;
            held = !!(e.state && e.state.over);
            if (!ours && !open.length) return;
            e.stopImmediatePropagation();
            if (!ours) open[open.length - 1].close();
            if (open.length) {
                hold();
                open.forEach((one) => { if (one.again) one.again(); });
            }
            settle();
        });
        return {
            open: (close, again) => {
                const one = { close, again };
                open.push(one);
                document.documentElement.classList.add('window-open');
                hold();
                return () => {
                    const at = open.indexOf(one);
                    if (at < 0) return;
                    open.splice(at, 1);
                    if (open.length) return;
                    document.documentElement.classList.remove('window-open');
                    if (!held) return;
                    held = false;
                    leaving = true;
                    history.back();
                };
            },
            any: () => open.length > 0,
            settled: (then) => { waiting.push(then); settle(); },
        };
    })();
    const escLayerZ = (n) => { const z = parseInt(getComputedStyle(n).zIndex, 10); return Number.isFinite(z) ? z : 0; };
    const escLayerTop = (box) => {
        const over = (sel) => [...document.querySelectorAll(sel)].some((n) => n !== box && !n.contains(box));
        if (over('.leave-modal, .shout-lightbox:not([hidden]), dialog[open]')) return false;
        if (over('.captcha-overlay.show, .shout-mention-pop, .cm-reason:focus-within, .report-box:focus-within')) return false;
        if ([...document.querySelectorAll('.shout-picker')].some((p) => !p.hidden)) return false;
        if (box.querySelector('.rt-menu:not([hidden]), .shout-confirm')) return false;
        const mine = escLayerZ(box);
        for (const o of document.querySelectorAll('.files-overlay')) {
            if (o === box || o.hidden) continue;
            const z = escLayerZ(o);
            if (z > mine || (z === mine && (box.compareDocumentPosition(o) & Node.DOCUMENT_POSITION_FOLLOWING))) return false;
        }
        return true;
    };
    const escLayerFocusables = (box) => [...box.querySelectorAll(
        'a[href], button, input, select, textarea, summary, iframe, [tabindex]:not([tabindex="-1"]), [contenteditable="true"]')]
        .filter((n) => !n.disabled && n.getClientRects().length > 0 && !n.closest('[hidden], [inert]') && getComputedStyle(n).visibility !== 'hidden');
    const escLayerTitle = (box) => box.querySelector('[role="dialog"] .files-head h2, [role="dialog"] h2, [role="dialog"] [data-window-title]');
    const escLayerTab = (box, e) => {
        if (e.key !== 'Tab' || e.altKey || e.ctrlKey || e.metaKey || !escLayerTop(box)) return;
        const list = escLayerFocusables(box);
        if (!list.length) { e.preventDefault(); return; }
        const first = list[0], last = list[list.length - 1], a = document.activeElement;
        if (!a || !box.contains(a)) { e.preventDefault(); (e.shiftKey ? last : first).focus(); return; }
        const i = list.indexOf(a);
        const before = i === -1 && !!(a.compareDocumentPosition(first) & Node.DOCUMENT_POSITION_FOLLOWING);
        const after = i === -1 && !!(last.compareDocumentPosition(a) & Node.DOCUMENT_POSITION_FOLLOWING);
        if (e.shiftKey && (i === 0 || before)) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && (i === list.length - 1 || after)) { e.preventDefault(); first.focus(); }
    };
    const escLayer = (box, close, again) => {
        let from = null, active = false, done = null;
        const onKey = (e) => {
            if (e.isComposing || box.hidden) return;
            escLayerTab(box, e);
            if (e.key !== 'Escape' || !escLayerTop(box)) return;
            e.preventDefault();
            e.stopImmediatePropagation();
            const inner = [...box.querySelectorAll('[data-esc-layer][data-esc-at]')].filter((n) => !n.hidden && n.getClientRects().length > 0);
            if (inner.length) {
                inner.sort((a, b) => (Number(b.dataset.escAt) || 0) - (Number(a.dataset.escAt) || 0));
                inner[0].dispatchEvent(new CustomEvent('esclayer:close'));
                return;
            }
            close();
        };
        return {
            on: (opener) => {
                window.addEventListener('keydown', onKey, true);
                if (active) return;
                active = true;
                done = window.SiteWindows.open(close, again);
                const a = document.activeElement;
                from = a && a !== document.body && !box.contains(a) ? a : opener || null;
                if (a && box.contains(a)) return;
                const to = escLayerTitle(box) || escLayerFocusables(box)[0];
                if (!to) return;
                if (!to.matches('a[href], button, input, select, textarea, summary, [tabindex]')) to.setAttribute('tabindex', '-1');
                try { to.focus({ preventScroll: true }); } catch (e) { to.focus(); }
            },
            off: () => {
                window.removeEventListener('keydown', onKey, true);
                if (!active) return;
                active = false;
                done();
                const back = from, a = document.activeElement;
                from = null;
                if (!back || !back.isConnected || !back.getClientRects().length) return;
                if (a && a !== document.body && !box.contains(a)) return;
                if (!back.disabled) { back.focus({ preventScroll: true }); return; }
                // It waits for an answer, and a disabled button takes no focus.
                new MutationObserver((seen, watch) => {
                    if (back.disabled) return;
                    watch.disconnect();
                    const now = document.activeElement;
                    if (!now || now === document.body || !now.getClientRects().length) back.focus({ preventScroll: true });
                }).observe(back, { attributes: true, attributeFilter: ['disabled'] });
            },
        };
    };

    window.nothingFound = (input, ask) => {
        const box = Object.assign(document.createElement('div'), { className: 'pf-empty nothing-found' });
        const clear = Object.assign(document.createElement('button'), { type: 'button', className: 'btn btn-secondary btn-small' });
        clear.textContent = t.key('js.common.clear_search');
        clear.addEventListener('click', () => { if (input) { input.value = ''; input.focus(); } ask(); });
        box.append(t.child(t.key('js.descs.none_match')), ' ', clear);
        return box;
    };

    const siteToast = (() => {
        const MAX = 3;
        let box = null;
        const open = [];
        const region = () => {
            if (box && box.isConnected) return box;
            box = document.createElement('div');
            box.className = 'site-toasts';
            box.setAttribute('role', 'region');
            box.setAttribute('aria-live', 'polite');
            box.setAttribute('aria-label', t.key('js.common.toast_region'));
            document.body.appendChild(box);
            return box;
        };
        const say = (entry) => {
            entry.msg.textContent = t.isKey(entry.text) ? entry.text : t.key(entry.text, entry.args || undefined);
            if (entry.undoBtn) entry.undoBtn.textContent = t.key(entry.undoText);
            entry.x.setAttribute('aria-label', t.key('js.common.toast_close'));
            entry.x.setAttribute('data-tip', t.key('js.common.toast_close'));
        };
        document.addEventListener('langswap', () => {
            if (box) box.setAttribute('aria-label', t.key('js.common.toast_region'));
            open.forEach(say);
        });
        function show(opts) {
            opts = opts || {};
            if (opts.key) open.filter((e) => e.key === opts.key).forEach((e) => e.close(true));
            while (open.length >= MAX) open[0].close(true);
            const host = region();
            const el = document.createElement('div');
            el.className = 'site-toast';
            const msg = document.createElement('span');
            msg.className = 'site-toast-text';
            el.appendChild(msg);
            const entry = { el, msg, key: opts.key || null, text: t.isKey(opts.text) ? opts.text : String(opts.text || ''), args: opts.args || null,
                            undoBtn: null, undoText: opts.undoText || 'js.common.toast_undo', x: null, timer: 0, left: Math.max(1500, Number(opts.life) || 5000), since: 0,
                            hover: false, focus: false, given: false, paused: false, gone: false };
            if (typeof opts.undo === 'function') {
                const u = document.createElement('button');
                u.type = 'button';
                u.className = 'site-toast-undo';
                u.addEventListener('click', async () => {
                    if (u.disabled) return;
                    u.disabled = true;
                    entry.close(true);
                    try { await opts.undo(); } catch (e) { }
                });
                entry.undoBtn = u;
                el.appendChild(u);
            }
            const x = document.createElement('button');
            x.type = 'button';
            x.className = 'site-toast-x ic-btn';
            const xi = document.createElement('i');
            xi.className = 'bi bi-x-lg';
            xi.setAttribute('aria-hidden', 'true');
            x.appendChild(xi);
            x.addEventListener('click', () => entry.close());
            entry.x = x;
            el.appendChild(x);
            say(entry);
            const tick = () => {
                clearTimeout(entry.timer);
                if (entry.paused || entry.gone) return;
                entry.since = Date.now();
                entry.timer = setTimeout(() => entry.close(), entry.left);
            };
            const sync = () => {
                const held = entry.hover || entry.focus;
                if (held && !entry.paused) {
                    entry.paused = true;
                    clearTimeout(entry.timer);
                    entry.left = Math.max(1500, entry.left - (Date.now() - entry.since));
                } else if (!held && entry.paused) {
                    entry.paused = false;
                    tick();
                }
            };
            el.addEventListener('pointerenter', () => { entry.hover = true; sync(); });
            el.addEventListener('pointerleave', () => { entry.hover = false; sync(); });
            el.addEventListener('focusin', () => { if (entry.given) { entry.given = false; return; } entry.focus = true; sync(); });
            el.addEventListener('focusout', (e) => { if (!el.contains(e.relatedTarget)) { entry.focus = false; sync(); } });
            el.addEventListener('keydown', (e) => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); entry.close(); } });
            entry.close = (quiet) => {
                if (entry.gone) return;
                entry.gone = true;
                clearTimeout(entry.timer);
                const had = el.contains(document.activeElement);
                const i = open.indexOf(entry);
                if (i !== -1) open.splice(i, 1);
                el.classList.remove('show');
                if (had && !quiet) {
                    const home = typeof opts.home === 'function' ? opts.home() : opts.home;
                    const next = open[open.length - 1];
                    if (home && home.isConnected && typeof home.focus === 'function') home.focus({ preventScroll: true });
                    else if (next) (next.undoBtn || next.x).focus({ preventScroll: true });
                }
                setTimeout(() => el.remove(), 200);
            };
            open.push(entry);
            // A live region filled in the moment it is made is not read aloud.
            requestAnimationFrame(() => {
                if (entry.gone) return;
                host.appendChild(el);
                requestAnimationFrame(() => el.classList.add('show'));
                const a = document.activeElement;
                if ((!a || a === document.body || !a.isConnected) && entry.undoBtn) {
                    entry.given = true;
                    entry.undoBtn.focus({ preventScroll: true });
                    entry.given = false;
                }
                tick();
            });
            return { close: () => entry.close(), el };
        }
        return show;
    })();

    window.siteToast = siteToast;

    document.addEventListener('site:signedout', () => {
        if (!document.querySelector('.main-nav .nav-user')) return;
        siteToast({ text: 'js.err.login_required', key: 'signed-out', life: 15000, undoText: 'js.app.sign_in_tab',
            undo: () => { window.open(APP_BASE + '?action=login', '_blank', 'noopener'); } });
    });

    document.addEventListener('langswap:kept', (e) => {
        e.preventDefault();
        if (e.detail.why === 'signedout') { document.dispatchEvent(new CustomEvent('site:signedout')); return; }
        siteToast({ text: 'js.common.lang_kept', key: 'lang', life: 15000, undoText: 'js.common.try_again', undo: e.detail.again });
    });

    (() => {
        const btn = document.getElementById('nav-menu-btn');
        if (!btn) return;
        const nav = btn.closest('.main-nav');
        const open = (on) => { nav.classList.toggle('is-open', on); btn.setAttribute('aria-expanded', String(on)); };
        btn.addEventListener('click', () => open(!nav.classList.contains('is-open')));
        nav.addEventListener('keydown', (e) => { if (e.key === 'Escape' && nav.classList.contains('is-open')) { open(false); btn.focus(); } });
        document.addEventListener('click', (e) => { if (!nav.contains(e.target)) open(false); });
    })();

    (function () {
        'use strict';
        const row = document.querySelector('.main-nav .nav-links');
        if (!row || typeof ResizeObserver === 'undefined') return;
        const sameLine = (a, b) => { const x = a.getBoundingClientRect(), y = b.getBoundingClientRect(); return x.top < y.bottom && y.top < x.bottom; };
        function mark() {
            row.querySelectorAll(':scope > .sep').forEach((s) => s.classList.remove('sep-lead', 'sep-trail'));
            const items = [...row.children].filter((n) => n.getClientRects().length > 0);
            items.forEach((n, i) => {
                if (!n.classList.contains('sep')) return;
                const prev = items[i - 1], next = items[i + 1];
                if (!prev || !sameLine(prev, n)) n.classList.add('sep-lead');
                else if (!next || !sameLine(n, next)) n.classList.add('sep-trail');
            });
        }
        let queued = false;
        const later = () => { if (queued) return; queued = true; requestAnimationFrame(() => { queued = false; mark(); }); };
        const ro = new ResizeObserver(later);
        ro.observe(row);
        [...row.children].forEach((n) => ro.observe(n));
        mark();
        if (document.fonts && document.fonts.ready) document.fonts.ready.then(later);
        document.addEventListener('langswap', later);
    })();

    document.addEventListener('click', async (e) => {
        const btn = e.target.closest('[data-verify-send], [data-password-send]');
        if (!btn || btn.disabled) return;
        let said = btn.parentNode.querySelector('.send-said');
        if (!said) {
            said = document.createElement('span');
            said.className = 'send-said';
            said.setAttribute('role', 'status');
            btn.after(said);
        }
        said.textContent = '';
        btn.disabled = true;
        const r = 'passwordSend' in btn.dataset ? await postJson('user_update', { csrf_token: csrfToken(btn), set_password: 1 })
            : await postJson('user_verify_send', { csrf_token: csrfToken(btn) });
        if (r && r.success && r.sent) { btn.replaceChildren(t.key('js.app.verify_sent'), ' ', Dom.glyph('bi-check-lg')); return; }
        said.textContent = siteErrorText(r, 'js.app.verify_could_not_send');
        btn.disabled = false;
    });

    function showAlert(el, msg, ok) {
        el.className = 'alert show ' + (ok ? 'alert-success' : 'alert-error');
        el.setAttribute('role', ok ? 'status' : 'alert');
        if (Array.isArray(msg)) el.replaceChildren(...msg);
        else el.textContent = msg;
    }

    function swapGlyph(btn, icon, ms) {
        const i = btn.querySelector(':scope > .bi');
        if (!i) return;
        if (!btn.dataset.glyph) btn.dataset.glyph = [...i.classList].filter((c) => !c.startsWith('fa-')).join(' ');
        i.className = 'bi ' + icon;
        clearTimeout(btn.__glyphTimer);
        btn.__glyphTimer = setTimeout(() => {
            const j = btn.querySelector(':scope > .bi');
            if (j && btn.dataset.glyph) j.className = btn.dataset.glyph;
            delete btn.dataset.glyph;
        }, ms || 1500);
    }

    document.addEventListener('click', (e) => {
        const a = e.target.closest && e.target.closest('a[href*="action=login"], a[href*="action=register"]');
        const here = new URLSearchParams(location.search).get('action');
        if (!a || !a.href.includes('next=') || here === 'login' || here === 'register') return;
        const to = new URL(a.href);
        to.searchParams.set('next', location.pathname + location.search + location.hash);
        a.href = to.href;
    }, true);

    let pulseFreshAt = 0;
    function pulseSeen() { pulseFreshAt = Date.now(); }

    function initPulse() {
        window.NavUnread.seed();
        pulseSeen();
        const badge = $id('nav-unread') || $id('nav-shout-unread');
        if (!badge || !Number(badge.dataset.uid)) return;
        const every = Math.max(0, parseInt(badge.dataset.pulse || '0', 10) || 0);
        if (every <= 0) return;
        const KEY = 'thx_pulse:' + (badge.dataset.uid || '0');
        let inFlight = false, stopped = false;
        const stored = () => { try { return JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (e) { return null; } };
        const adopt = (v) => { window.NavUnread.take(v, v.at); if (window.Sounds) window.Sounds.adopt(v); };
        const tick = async () => {
            if (stopped || inFlight) return;
            if (document.hidden && !(window.Sounds && window.Sounds.wants())) return;
            const s = stored();
            if (s && typeof s.at === 'number' && Date.now() - s.at < every * 1000 * 0.8) {
                if (s.at > pulseFreshAt) adopt(s);
                return;
            }
            inFlight = true;
            const asked = Date.now();
            try {
                const r = await getJson('user_pulse');
                if (!r.success) { stopped = typeof r.live === 'number'; return; }
                pulseSeen();
                window.NavUnread.take(r, asked);
                if (window.Sounds) window.Sounds.observe(r);
                try { localStorage.setItem(KEY, JSON.stringify(Object.assign({}, r, { at: Date.now() }))); } catch (e) { }
                if (Number(r.live) <= 0) stopped = true;
            } finally { inFlight = false; }
        };
        window.addEventListener('storage', (e) => {
            if (e.key !== KEY || !e.newValue) return;
            try { const v = JSON.parse(e.newValue); pulseSeen(); adopt(v); } catch (err) { }
        });
        document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
        setInterval(tick, every * 1000);
        window.PulseTick = tick;
    }

    function initKeep() {
        document.querySelectorAll('[data-account-keep]').forEach((b) => b.addEventListener('click', async () => {
            b.disabled = true;
            const json = await postJson('user_delete', { csrf_token: csrfToken(), op: 'keep' });
            if (json && json.success) { window.location.reload(); return; }
            b.disabled = false;
            saveFailed(json);
        }));
    }

    function shareFallbackFor(btn, label) {
        let box = btn.nextElementSibling;
        if (!box || !box.classList.contains('share-url')) {
            box = document.createElement('input');
            box.type = 'text';
            box.className = 'share-url';
            box.readOnly = true;
            btn.after(box);
        }
        box.setAttribute('aria-label', label);
        return box;
    }
    function dropShareBox(btn) {
        const box = btn && btn.nextElementSibling;
        if (box && box.classList.contains('share-url')) { box.hidden = true; box.value = ''; }
    }
    function dropAllShareBoxes() {
        document.querySelectorAll('.share-url').forEach(box => { box.hidden = true; box.value = ''; });
    }
    function flashShared(btn) {
        if (btn.classList.contains('ic-btn')) {
            swapGlyph(btn, 'bi-check-lg', 1500);
            btn.classList.add('copied');
            setTimeout(() => btn.classList.remove('copied'), 1500);
            pubTip(btn, t.key('js.common.copied'));
            return;
        }
        if (btn.dataset.flashing === '1') return;
        const kept = [...btn.childNodes];
        let timer = 0;
        btn.dataset.flashing = '1';
        btn.replaceChildren(t.key('js.app.copied'));
        btn.classList.add('copied');
        const restore = () => {
            clearTimeout(timer);
            document.removeEventListener('langswap:begin', restore);
            btn.replaceChildren(...kept);
            btn.classList.remove('copied');
            delete btn.dataset.flashing;
        };
        document.addEventListener('langswap:begin', restore);
        timer = setTimeout(restore, 1500);
    }
    const forOthers = (url) => {
        if (!/^https?:/i.test(url)) return url;
        const u = new URL(url);
        u.searchParams.delete('lang');
        return u.href;
    };
    function share(btn, url, label, done) {
        url = forOthers(url);
        const reveal = () => {
            const box = shareFallbackFor(btn, label);
            box.value = url;
            box.hidden = false;
            box.focus();
            box.select();
        };
        Dom.toClipboard(url).then(() => {
            dropShareBox(btn);
            if (done) done(); else flashShared(btn);
        }, reveal);
    }

    window.ShareLink = share;

    function profileHref(name) {
        try {
            const u = new URL(location.href);
            u.search = ''; u.hash = '';
            u.searchParams.set('action', 'u');
            u.searchParams.set('name', name);
            return u.href;
        } catch (e) { return '#'; }
    }

    window.profileHref = profileHref;

    (function () {
        const mark = () => document.querySelectorAll('div.alert[id]:not([role])').forEach((a) => a.setAttribute('role', 'alert'));
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mark); else mark();
    })();

    document.addEventListener('DOMContentLoaded', () => {
        document.addEventListener('click', (e) => {
            const copy = e.target.closest('[data-copy]');
            if (copy) { copyText(copy, copy.dataset.copy); return; }
            const mail = e.target.closest('[data-reveal-email]');
            if (mail) { e.preventDefault(); revealEmail(mail); return; }
        });
    });

    document.addEventListener('DOMContentLoaded', () => {
        initPulse();
        initKeep();
    });

    Object.assign(App, { csrfToken, escAttr, escHtml, paneWork, sortMarkPub, showAlert, escLayer, pulseSeen, siteToast, share, escLayerTop, profileHref, dropAllShareBoxes, escLayerTab, whenOpened });
})();
