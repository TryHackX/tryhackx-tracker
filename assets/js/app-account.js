(function () {
    'use strict';
    const $id = (x) => document.getElementById(x);
    const App = window.App;
    const { paneWork, csrfToken, liveValidate, focusFirstBad, fetchWithCaptcha, showAlert, escLayer, pulseSeen, siteToast } = App;

    function initAccountTabs() {
        const bar = document.getElementById('acc-tabs');
        if (!bar) return;
        const panes = [...document.querySelectorAll('.acc-pane')];
        const show = () => {
            const [word, who] = location.hash.slice(1).split(':');
            const place = document.getElementById(word);
            const pane = panes.find(p => p.id === 'acc-pane-' + word || p.contains(place)) || document.getElementById('acc-pane-overview');
            const name = pane.id.slice('acc-pane-'.length);
            const other = pane.hidden;
            panes.forEach(p => { p.hidden = p !== pane; });
            if (place && other) place.scrollIntoView();
            bar.querySelectorAll('.rt-tab').forEach(b => b.classList.toggle('active', b.dataset.pane === name));
            paintTabs();
            paneWork.forEach((work, el) => {
                if (!pane.contains(el)) return;
                paneWork.delete(el);
                work();
            });
            if (name === 'messages' && window.PM) window.PM.refresh(who ? decodeURIComponent(who) : null);
        };
        const choose = (b) => {
            history.replaceState(history.state, '', '#' + b.dataset.pane);
            show();
        };
        const paintTabs = tabRow(bar, '.rt-tab', (b) => b.classList.contains('active'), choose);
        bar.addEventListener('click', (e) => { const b = e.target.closest('.rt-tab'); if (b) choose(b); });
        window.addEventListener('hashchange', show);
        show();
    }

    function showChosenTab(row) {
        const on = row && row.querySelector('.active');
        if (on && row.scrollWidth > row.clientWidth) row.scrollLeft = on.offsetLeft - row.offsetLeft - (row.clientWidth - on.offsetWidth) / 2;
    }

    document.addEventListener('DOMContentLoaded', () => { const row = document.getElementById('acc-tabs'); if (row) { showChosenTab(row); row.addEventListener('click', () => requestAnimationFrame(() => showChosenTab(row))); } });

    document.addEventListener('click', (e) => {
        const btn = e.target.closest && e.target.closest('[data-unlink]');
        if (!btn || btn.disabled) return;
        askInPlace(btn, t.key('js.app.unlink_ask'), async () => {
            const r = await postJson('user_update', { csrf_token: csrfToken(btn), unlink: Number(btn.dataset.unlink) });
            if (r.success) { location.reload(); return true; }
            pubTip(btn, siteErrorText(r, 'js.app.update_failed'));
            return false;
        });
    });

    const cameFrom = (form) => form.elements.next.value || APP_BASE + '?action=account';

    function initLogin() {
        const form = $id('login-form');
        if (!form) return;
        const login = $id('login-login'), pass = $id('login-password');
        const vLogin = liveValidate(login, () => login.value.trim() !== '');
        const vPass = liveValidate(pass, () => pass.value !== '');
        const captchaFirst = form.dataset.captchaFirst === '1';
        let solved = false;
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const alert = $id('login-alert'), btn = $id('login-submit');
            const ok = [vLogin(true), vPass(true)].every(Boolean);
            if (!ok) { focusFirstBad(form); return; }
            btn.disabled = true;
            const codeEl = $id('login-code');
            const json = await fetchWithCaptcha('user_login', {
                csrf_token: csrfToken(form),
                login: login.value.trim(),
                password: pass.value,
                session: ($id('login-session') || { value: 'forever' }).value,
                code: codeEl ? codeEl.value.trim() : '',
            }, captchaFirst && !solved);
            solved = !!json && (json.error === 'twofa_required' || json.error === 'twofa_locked');
            if (json && json.success) {
                showAlert(alert, t.key('js.app.signed_in_loading'), true);
                window.location.href = 'recovery_left' in json ? APP_BASE + '?action=account#acc-security' : cameFrom(form);
            } else if (json && json.twofa) {
                const group = $id('login-2fa-group');
                if (group) group.hidden = false;
                showAlert(alert, t.key({ twofa_required: 'js.app.twofa_ask', twofa_locked: 'js.app.twofa_locked' }[json.error] || 'js.app.twofa_bad'),
                          json.error === 'twofa_required');
                if (codeEl) { codeEl.value = ''; codeEl.focus(); }
                btn.disabled = false;
            } else {
                const why = [json.reason && t.key('js.app.ban_reason', { reason: json.reason }), json.contact && t.key('js.app.ban_contact', { email: json.contact })]
                    .filter(Boolean).map((words) => { const p = document.createElement('p'); p.textContent = words; return p; });
                showAlert(alert, [siteErrorText(json, 'js.app.signin_failed'), ...why], false);
                btn.disabled = false;
                if (document.activeElement === document.body || document.activeElement === btn) { pass.focus(); pass.select(); }
            }
        });
    }

    function initRegister() {
        const form = $id('register-form');
        if (!form) return;
        const u = $id('reg-username'), em = $id('reg-email'), p1 = $id('reg-password'), p2 = $id('reg-password2');
        const emailRequired = form.dataset.emailRequired === '1';
        const vUser = liveValidate(u, () => /^[A-Za-z0-9_.-]{3,32}$/.test(u.value.trim()));
        const vMail = liveValidate(em, () => (emailRequired ? em.value.trim() !== '' : true) && (em.value.trim() === '' || Dom.isEmail(em.value.trim())));
        const vP1 = liveValidate(p1, () => window.Passwords.ok(p1));
        const vP2 = liveValidate(p2, () => p2.value === p1.value);
        const terms = $id('reg-terms');
        const vTerms = () => {
            const ok = terms.checked;
            terms.closest('.form-group').classList.toggle('has-error', !ok);
            terms.setAttribute('aria-invalid', String(!ok));
            if (ok) terms.removeAttribute('aria-describedby'); else terms.setAttribute('aria-describedby', 'reg-terms-error');
            return ok;
        };
        terms.addEventListener('change', vTerms);
        if (form.dataset.termsCustom === '1') {
            const overlay = $id('terms-overlay');
            const close = () => { overlay.hidden = true; layer.off(); };
            const layer = escLayer(overlay, close);
            const rules = $id('reg-terms-link') || terms.closest('label').querySelector('a');
            if (rules) rules.addEventListener('click', (e) => { e.preventDefault(); overlay.hidden = false; layer.on(); });
            $id('terms-close').addEventListener('click', close);
            closeOnBackdrop(overlay, close);
        }
        p1.addEventListener('input', () => p2.dispatchEvent(new Event('input')));
        const free = $id('reg-free');
        const offerNames = (names) => {
            free.hidden = !names.length;
            free.replaceChildren(t.key('js.app.names_free'), ...names.flatMap((name) => {
                const b = document.createElement('button');
                b.type = 'button'; b.className = 'btn btn-secondary btn-small'; b.textContent = name;
                b.addEventListener('click', () => { u.value = name; u.dispatchEvent(new Event('input')); offerNames([]); u.focus(); });
                return [' ', b];
            }));
        };
        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            const alert = $id('register-alert'), btn = $id('register-submit');
            const ok = [vUser(true), vMail(true), vP1(true), vP2(true), vTerms()].every(Boolean);
            if (!ok) { if (!focusFirstBad(form) && !terms.checked) terms.focus(); return; }
            btn.disabled = true;
            const json = await fetchWithCaptcha('user_register', {
                csrf_token: csrfToken(form),
                username: u.value.trim(), email: em.value.trim(), password: p1.value,
                session: $id('reg-session').value, terms_accepted: 1,
            }, form);
            offerNames(json.free || []);
            if (json.success) {
                showAlert(alert, [t.key('js.app.account_created')].concat(json.verify_sent ? [' ', t.key('js.app.verify_link_sent')] : []), true);
                window.location.href = cameFrom(form);
            } else {
                showAlert(alert, siteErrorText(json, 'js.app.register_failed'), false);
                btn.disabled = false;
            }
        });
    }

    async function loadAccount() {
        const groupsBox = $id('acc-groups');
        const asked = Date.now();
        const me = await getJson('user_me');
        if (!me || !me.success) { groupsBox.textContent = t.key('js.app.groups_load_failed'); return; }
        groupsBox.textContent = '';
        if (!me.groups.length) {
            const none = document.createElement('span');
            none.className = 'text-muted';
            none.textContent = t.key('js.app.no_groups');
            groupsBox.appendChild(none);
        } else {
            me.groups.forEach(g => {
                const div = document.createElement('div');
                div.className = 'acc-group';
                const name = document.createElement('strong');
                name.textContent = t.find(g.name, 'groups.name_');
                if (g.color && /^#[0-9a-fA-F]{3,8}$/.test(g.color)) name.style.color = g.color;
                div.appendChild(name);
                const until = document.createElement('span');
                until.className = 'text-muted';
                until.replaceChildren(' — ', g.expires_at ? t.key('js.app.group_until', {date: g.expires_time}) : t.key('js.app.group_permanent'));
                div.appendChild(until);
                if (g.description) {
                    const d = document.createElement('div');
                    d.className = 'acc-group-desc text-muted';
                    d.textContent = t.find(g.description, 'groups.description_');
                    div.appendChild(d);
                }
                groupsBox.appendChild(div);
            });
        }
        pulseSeen();
        window.NavUnread.take(me, asked);
        if (window.Sounds) window.Sounds.observe(me);
        const accBadge = $id('acc-unread-badge');
        if (accBadge) { accBadge.textContent = String(me.unread); accBadge.hidden = me.unread <= 0; }
    }
    function richNotifBox(n) {
        if (n.rich_format === 'html') {
            if (!n.rich_doc) return null;
            const fr = document.createElement('iframe');
            fr.className = 'acc-notif-frame';
            fr.setAttribute('sandbox', 'allow-same-origin allow-popups allow-popups-to-escape-sandbox');
            fr.setAttribute('referrerpolicy', 'no-referrer');
            t.attr(fr, 'title', 'js.app.notif_rich_frame');
            const fit = () => {
                try {
                    const d = fr.contentDocument;
                    if (d && d.documentElement) fr.style.height = Math.min(640, Math.max(40, d.documentElement.scrollHeight + 2)) + 'px';
                } catch (e) { }
            };
            fr.addEventListener('load', () => {
                fit();
                try { fr.contentDocument.querySelectorAll('img').forEach((im) => im.addEventListener('load', fit)); } catch (e) { }
                setTimeout(fit, 400);
                setTimeout(fit, 1500);
            });
            fr.srcdoc = n.rich_doc;
            return fr;
        }
        // The site's own renderer wrote this HTML, from escaped words.
        if (n.rich_format !== 'bbcode' && n.rich_format !== 'markdown') return null;
        const box = document.createElement('div');
        box.className = 'acc-notif-rich rt-body';
        box.innerHTML = n.rich_html || '';
        return box;
    }
    let notifPage = 1;
    let notifSeen = { newest: 0, read: 0 };
    async function markRead(n, btn) {
        if (n.read_at) return;
        const box = $id('acc-notifications'), marks = () => [...box.querySelectorAll('.acc-notif-mark')], at = marks().indexOf(btn);
        const r = await postJson('user_notifications', { csrf_token: csrfToken(), ids: [n.id] });
        if (!r.success) { saveFailed(r); return; }
        loadAccount();
        await loadNotifications();
        const next = marks()[at], now = document.activeElement;
        if (next && (now === document.body || box.contains(now))) next.focus({ preventScroll: true });
    }
    async function loadNotifications(page) {
        if (page) notifPage = page;
        const box = $id('acc-notifications');
        const pag = $id('acc-notif-pagination');
        const json = await getJson('user_notifications&page=' + notifPage);
        if (!json || !json.success) { box.textContent = t.key('js.app.notif_load_failed'); return; }
        notifSeen = { newest: json.newest, read: json.read };
        box.textContent = '';
        if (pag) pag.textContent = '';
        if (!json.notifications.length) {
            const none = document.createElement('span');
            none.className = 'text-muted';
            none.textContent = t.key('js.common.nothing_here');
            box.appendChild(none);
            return;
        }
        json.notifications.forEach(n => {
            const item = document.createElement('div');
            const warning = n.type === 'warning';
            item.className = 'acc-notif' + (n.read_at ? ' acc-notif-read' : '') + (warning ? ' acc-notif-warning' : '');
            const head = document.createElement('div');
            head.className = 'acc-notif-head';
            const strongEl = document.createElement('strong');
            if (warning) strongEl.append(Dom.glyph('bi-exclamation-triangle'), ' ');
            strongEl.append(n.title);
            head.appendChild(strongEl);
            const when = document.createElement('span');
            when.className = 'text-muted acc-notif-time';
            when.textContent = n.created_time;
            head.appendChild(when);
            item.appendChild(head);
            if (n.body) {
                const b = document.createElement('div');
                b.className = 'acc-notif-body';
                b.textContent = n.body;
                item.appendChild(b);
            }
            if (n.rich_format && (n.rich_html || n.rich_doc)) {
                const rich = richNotifBox(n);
                if (rich) item.appendChild(rich);
            }
            const NOTIF_TAB = { friend_request: 'people', friend_accepted: 'people' };
            const tab = NOTIF_TAB[n.type];
            const acts = document.createElement('div');
            acts.className = 'acc-notif-acts';
            if (tab) {
                const go = document.createElement('a');
                go.className = 'btn btn-secondary btn-small acc-notif-go';
                go.href = '#' + tab;
                go.textContent = t.key('js.app.notif_go_' + tab);
                go.addEventListener('click', () => markRead(n));
                acts.appendChild(go);
            } else if (typeof n.link === 'string' && /^\?action=[A-Za-z0-9_-]+(?:&[A-Za-z0-9_-]+=[A-Za-z0-9_.%-]*)*(?:#[A-Za-z0-9_-]+)?$/.test(n.link)) {
                const go = document.createElement('a');
                go.className = 'btn btn-secondary btn-small acc-notif-go acc-notif-link';
                go.href = n.link;
                go.textContent = t.key('js.app.notif_go_link');
                go.addEventListener('click', () => {
                    if (n.read_at) return;
                    try {
                        siteFetch(APP_API + 'user_notifications', { method: 'POST', keepalive: true, credentials: 'same-origin',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                            body: JSON.stringify({ csrf_token: csrfToken(), ids: [n.id] }) }).catch(() => {});
                    } catch (e) { }
                });
                acts.appendChild(go);
            }
            if (!n.read_at) {
                const mark = document.createElement('button');
                mark.type = 'button';
                mark.className = 'btn btn-secondary btn-small acc-notif-mark';
                mark.textContent = t.key('js.app.mark_read');
                mark.addEventListener('click', () => markRead(n, mark));
                acts.appendChild(mark);
            }
            if (acts.children.length) item.appendChild(acts);
            box.appendChild(item);
        });
        if (pag && json.pages > 1) {
            const mk = (parts, target, disabled) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.append(...parts);
                b.disabled = !!disabled;
                b.addEventListener('click', () => loadNotifications(target));
                return b;
            };
            pag.appendChild(mk([Dom.glyph('bi-chevron-left'), ' ', t.key('js.common.pg_prev')], json.page - 1, json.page <= 1));
            const info = document.createElement('span');
            info.textContent = t.key('js.app.page_of_total', {page: json.page, pages: json.pages, total: json.total});
            pag.appendChild(info);
            pag.appendChild(mk([t.key('js.common.pg_next'), ' ', Dom.glyph('bi-chevron-right')], json.page + 1, json.page >= json.pages));
        }
    }

    function trimAccountFlow() {
        const flow = document.querySelector('.acc-flow');
        if (!flow || typeof ResizeObserver === 'undefined') return;
        let queued = false;
        const trim = () => {
            queued = false;
            const cards = [...flow.children].filter((c) => c.classList.contains('account-card') && c.getClientRects().length);
            if (!cards.length) { flow.style.marginBottom = ''; return; }
            const low = Math.max(...cards.map((c) => c.getBoundingClientRect().bottom));
            const strip = flow.getBoundingClientRect().bottom - low;
            flow.style.marginBottom = strip > 0.5 ? (-strip).toFixed(2) + 'px' : '';
        };
        const ro = new ResizeObserver(() => { if (!queued) { queued = true; requestAnimationFrame(trim); } });
        ro.observe(flow);
        [...flow.children].forEach((c) => ro.observe(c));
        trim();
    }

    function initAccount() {
        if (!$id('account-form')) return;
        trimAccountFlow();
        loadAccount();
        loadNotifications(1);
        $id('acc-mark-all').addEventListener('click', async (e) => {
            const btn = e.currentTarget;
            const r = await postJson('user_notifications', { csrf_token: csrfToken(), all: 1, up_to: notifSeen.newest });
            if (!r.success) { saveFailed(r); return; }
            pubTip(btn, r.marked > 0 ? t.key('js.app.marked_read', { n: r.marked }) : t.key('js.app.nothing_unread'));
            loadNotifications(); loadAccount();
        });
        $id('acc-delete-read').addEventListener('click', (e) => {
            const btn = e.currentTarget;
            if (!notifSeen.read) { pubTip(btn, t.key('js.app.nothing_to_delete')); return; }
            askInPlace(btn, t.key('js.app.delete_read_ask', { n: notifSeen.read }), async () => {
                const r = await postJson('user_notifications', { csrf_token: csrfToken(), delete_read: 1, up_to: notifSeen.newest });
                if (r.success) loadNotifications(1);
                else saveFailed(r);
                return false;
            });
        });
        const cancelEc = $id('acc-cancel-echange');
        if (cancelEc) cancelEc.addEventListener('click', async () => {
            cancelEc.disabled = true;
            const r = await postJson('user_update', { csrf_token: csrfToken(), cancel_email_change: 1 });
            if (r.success) { location.reload(); return; }
            cancelEc.disabled = false;
            saveFailed(r);
        });
        for (const [id, type] of [['acc-mail-pref', 'account'], ['acc-bulk-pref', 'bulk']]) {
            saveField($id(id), 'user_email_prefs', (on) => ({ enabled: on ? 1 : 0, type }),
                (r) => { $id(id + '-label').textContent = t.key(r.enabled ? 'js.app.pref_enabled' : 'js.app.pref_disabled'); });
        }
        saveField($id('acc-language'), 'user_language', (language) => ({ language }), () => {
            const here = new URL(location.href);
            here.searchParams.delete('lang');
            if (here.href === location.href) location.reload(); else location.replace(here.href);
        });
        saveField($id('acc-timezone'), 'user_update', (timezone) => ({ timezone }), () => window.location.reload());
        saveField($id('acc-pm-who'), 'user_privacy', (who) => ({ pm_who: who }));
        for (const [id, flag] of [['acc-fav-public', 'fav_public'], ['acc-fav-listed', 'fav_listed'], ['acc-votes-public', 'votes_public'], ['acc-votes-listed', 'votes_listed'],
            ['acc-descs-public', 'descriptions_public'], ['acc-credit-public', 'content_credit_public'], ['acc-lists-public', 'lists_public'],
            ['acc-profile-listed', 'profile_listed'], ['acc-images-public', 'images_public']]) {
            saveField($id(id), 'user_privacy', (on) => ({ [flag]: on ? 1 : 0 }), (r) => {
                document.querySelectorAll('.acc-name-hidden').forEach((note) => { note.hidden = r.content_credit_public; });
                if (flag === 'lists_public') document.dispatchEvent(new CustomEvent('lists:section', { detail: { shown: r.lists_public } }));
            });
        }
        $id('account-logout').addEventListener('click', async (e) => {
            const btn = e.currentTarget;
            btn.disabled = true;
            const r = await postJson('user_logout', { csrf_token: csrfToken() });
            if (!r.success) {
                btn.disabled = false;
                siteToast({ text: 'js.app.logout_failed', key: 'logout', life: 10000 });
                return;
            }
            try {
                Object.keys(localStorage).filter(k => k.startsWith('thx_pulse')).forEach(k => localStorage.removeItem(k));
            } catch (e) { }
            window.location.href = APP_BASE;
        });
        const emailIn = $id('acc-new-email'), email2In = $id('acc-new-email2'), passIn = $id('acc-new-pass'), pass2In = $id('acc-new-pass2');
        const pass2Group = $id('acc-new-pass2-group'), email2Group = $id('acc-new-email2-group');
        const emailChanged = () => {
            const box = $id('acc-email');
            const had = box.dataset.hasEmail === '1';
            return emailIn.value.trim() !== (had ? box.textContent.trim() : '');
        };
        const vMail = liveValidate(emailIn, () => emailIn.value.trim() === '' || Dom.isEmail(emailIn.value.trim()));
        const vMail2 = liveValidate(email2In, () => !emailChanged() || emailIn.value.trim() === '' || email2In.value.trim() === emailIn.value.trim());
        const vPass = liveValidate(passIn, () => passIn.value === '' || window.Passwords.ok(passIn));
        const vPass2 = liveValidate(pass2In, () => passIn.value === '' || pass2In.value === passIn.value);
        emailIn.addEventListener('input', () => {
            email2Group.hidden = !emailChanged() || emailIn.value.trim() === '';
            if (email2In.value !== '') email2In.dispatchEvent(new Event('input'));
        });
        passIn.addEventListener('input', () => {
            pass2Group.hidden = passIn.value === '';
            if (pass2In.value !== '') pass2In.dispatchEvent(new Event('input'));
        });
        $id('account-form').addEventListener('submit', async (e) => {
            e.preventDefault();
            const alert = $id('account-alert'), btn = $id('account-save');
            if (![vMail(true), vMail2(true), vPass(true), vPass2(true)].every(Boolean)) return;
            const body = { csrf_token: csrfToken(), current_password: $id('acc-cur-pass').value };
            if (emailChanged()) body.email = emailIn.value.trim();
            if (passIn.value !== '') body.new_password = passIn.value;
            if (body.email === undefined && body.new_password === undefined) { showAlert(alert, t.key('js.app.nothing_to_change'), false); return; }
            btn.disabled = true;
            const json = await postJson('user_update', body);
            btn.disabled = false;
            if (json && json.success) {
                const msg = [t.key('js.common.saved')];
                if (json.changed.includes('password')) msg.push(' ', t.key('js.app.acc_use_new_password'));
                if (json.email_again) msg.push(' ', t.key('js.app.acc_email_change_again'));
                else if (json.email_stage === 'old') msg.push(' ', t.key('js.app.acc_email_change_started'));
                else if (json.email_stage === 'done_direct') msg.push(' ', t.key(json.verify_sent ? 'js.app.acc_verify_link_sent' : (body.email ? 'js.app.acc_email_saved_unsent' : 'js.app.acc_email_saved')));
                showAlert(alert, msg, true);
                $id('acc-cur-pass').value = ''; passIn.value = ''; pass2In.value = ''; pass2Group.hidden = true;
                email2In.value = ''; email2Group.hidden = true; window.Passwords.sync(passIn);
                if (json.email_stage) setTimeout(() => location.reload(), 2500);
            } else {
                showAlert(alert, siteErrorText(json, 'js.app.update_failed'), false);
            }
        });
    }

    function initReset() {
        const reqForm = $id('reset-request-form');
        if (reqForm) {
            reqForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const alert = $id('reset-alert'), btn = $id('reset-submit');
                btn.disabled = true;
                const json = await fetchWithCaptcha('user_reset_request', {
                    csrf_token: csrfToken(reqForm), login: $id('reset-login').value.trim(),
                }, reqForm);
                btn.disabled = false;
                if (json && json.success) showAlert(alert, json.message || t.key('js.app.reset_check_inbox'), true);
                else showAlert(alert, siteErrorText(json, 'js.app.request_failed'), false);
            });
        }
        const confForm = $id('reset-confirm-form');
        if (confForm) {
            confForm.addEventListener('submit', async (e) => {
                e.preventDefault();
                const alert = $id('resetc-alert'), btn = $id('resetc-submit');
                const p1 = $id('resetc-password'), p2 = $id('resetc-password2');
                if (!window.Passwords.ok(p1)) { showAlert(alert, t.key('js.app.pw_requirements'), false); return; }
                if (p1.value !== p2.value) { showAlert(alert, t.key('js.app.pw_mismatch'), false); return; }
                btn.disabled = true;
                const json = await postJson('user_reset_confirm', { csrf_token: csrfToken(confForm), token: $id('resetc-token').value, password: p1.value });
                btn.disabled = false;
                if (json && json.success) {
                    showAlert(alert, t.key('js.app.pw_changed_sign_in'), true);
                    setTimeout(() => { window.location.href = APP_BASE + '?action=login'; }, 1200);
                } else showAlert(alert, siteErrorText(json, 'js.app.reset_failed'), false);
            });
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        initAccountTabs();
        initLogin();
        initRegister();
        initAccount();
        initReset();
    });
})();
