(function () {
    'use strict';


    var el = Dom.el;

    function askPassword(box, why, label, send, onOk, onNo) {
        function clear() { box.textContent = ''; box.hidden = true; }
        box.textContent = '';
        box.hidden = false;
        var pass = el('input', { type: 'password', className: 'profile-search', autocomplete: 'current-password',
                                 placeholder: t.key('js.sec.password_ph'), 'aria-label': t.key('js.sec.password_ph') });
        var go = el('button', { type: 'button', className: 'btn btn-small' }, label);
        var msg = el('span', { className: 'text-muted acc-2fa-msg', role: 'status' });
        var cancel = el('button', { type: 'button', className: 'btn btn-secondary btn-small' }, t.key('js.common.cancel'));
        cancel.addEventListener('click', clear);
        var run = async function () {
            if (!pass.value) { pass.focus(); return; }
            go.disabled = true;
            var r = await send(pass.value);
            go.disabled = false;
            if (!r || !r.success) {
                msg.textContent = window.siteErrorText(r, 'js.sec.err_failed');
                if (r && r.code === 'wrong_password') { pass.value = ''; pass.focus(); }
                if (onNo) onNo(r);
                return;
            }
            clear();
            onOk(r);
        };
        go.addEventListener('click', run);
        pass.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); run(); } });
        box.appendChild(el('p', { className: 'acc-2fa-head' }, why));
        box.appendChild(window.Passwords.field(pass));
        box.appendChild(el('div', { className: 'acc-2fa-row' }, [go, cancel, msg]));
        pass.focus();
    }

    function initTwofa() {
        var box = document.getElementById('acc-2fa-box');
        var toggle = document.getElementById('acc-2fa');
        if (!box || !toggle) return;
        var state = document.getElementById('acc-2fa-state');
        var left = document.getElementById('acc-2fa-left');
        var on = toggle.checked;

        function say(now) {
            on = toggle.checked = now;
            state.textContent = t.key(on ? 'js.sec.on' : 'js.sec.off');
            left.hidden = !on;
        }
        function sayLeft(n) {
            left.className = n <= 2 ? 'acc-perm-warn' : 'text-muted acc-pref-note';
            document.getElementById('acc-2fa-left-text').textContent = t.key(n === 0 ? 'js.sec.left_none' : n <= 2 ? 'js.sec.left_low' : 'js.sec.left_n', { n: n });
        }
        function clear() { box.textContent = ''; box.hidden = true; }
        function ask(op, label, onOk) {
            askPassword(box, t.key('js.sec.password_head'), label, function (password) { return postJson('user_2fa', { op: op, current_password: password }); }, onOk,
                function (r) { if (r && (r.error === 'already_on' || r.error === 'not_on')) say(r.error === 'already_on'); });
        }

        function showRecovery(codes) {
            sayLeft(codes.length);
            box.textContent = '';
            box.hidden = false;
            box.appendChild(el('p', { className: 'acc-2fa-head', text: t.key('js.sec.codes_head') }));
            var list = el('div', { className: 'acc-2fa-codes' });
            codes.forEach(function (c) { list.appendChild(el('code', { text: c })); });
            box.appendChild(list);
            box.appendChild(el('p', { className: 'text-muted', text: t.key('js.sec.codes_note') }));
            var done = el('button', { type: 'button', className: 'btn btn-secondary btn-small', text: t.key('js.sec.done') });
            done.addEventListener('click', clear);
            box.appendChild(done);
        }

        function showSetup(r) {
            box.textContent = '';
            box.hidden = false;
            box.appendChild(el('p', { className: 'acc-2fa-head', text: t.key('js.sec.setup_head') }));
            if (r.qr) {
                var q = el('div', { className: 'acc-2fa-qr' });
                q.innerHTML = r.qr;
                box.appendChild(q);
            }
            box.appendChild(el('a', { className: 'btn btn-secondary btn-small acc-2fa-open', href: r.uri, text: t.key('js.sec.open_app') }));
            box.appendChild(el('p', { className: 'text-muted acc-2fa-keynote', text: t.key('js.sec.secret_is') }));
            box.appendChild(el('code', { className: 'acc-2fa-secret', text: r.secret }));
            var code = el('input', { type: 'text', className: 'profile-search', inputmode: 'numeric',
                                     autocomplete: 'one-time-code', maxlength: 10, placeholder: t.key('js.sec.code_ph'), 'aria-label': t.key('js.sec.code_ph') });
            var go = el('button', { type: 'button', className: 'btn btn-small', text: t.key('js.common.confirm') });
            var msg = el('span', { className: 'text-muted acc-2fa-msg', role: 'status' });
            var cancel = el('button', { type: 'button', className: 'btn btn-secondary btn-small', text: t.key('js.common.cancel') });
            cancel.addEventListener('click', clear);
            var run = async function () {
                if (!code.value.trim()) { code.focus(); return; }
                go.disabled = true;
                var c = await postJson('user_2fa', { op: 'confirm', code: code.value.trim() });
                go.disabled = false;
                if (!c || !c.success) { msg.textContent = window.siteErrorText(c, 'js.sec.err_failed'); return; }
                say(true);
                showRecovery(c.recovery);
            };
            go.addEventListener('click', run);
            code.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); run(); } });
            box.appendChild(code);
            var row = el('div', { className: 'acc-2fa-row' });
            row.appendChild(go); row.appendChild(cancel); row.appendChild(msg);
            box.appendChild(row);
            code.focus();
        }

        toggle.addEventListener('change', function () {
            toggle.checked = on;
            if (on) ask('disable', t.key('js.sec.turn_off'), function () { say(false); });
            else ask('begin', t.key('js.sec.start'), showSetup);
        });

        document.getElementById('acc-2fa-newcodes').addEventListener('click', function () {
            ask('recovery', t.key('js.sec.newcodes'), function (r) { showRecovery(r.recovery); });
        });
    }

    function initSessions() {
        var root = document.getElementById('acc-sessions');
        if (!root) return;
        var head = document.getElementById('acc-sessions-head');
        var list = document.getElementById('acc-sessions-list');
        var act = document.getElementById('acc-sessions-act');
        var pass = document.getElementById('acc-sessions-pass');
        var go = document.getElementById('acc-sessions-go');
        var msg = document.getElementById('acc-sessions-msg');

        async function load() {
            var j = await getJson('user_sessions');
            list.textContent = '';
            if (!j || !j.success) { head.textContent = t.key('js.sec.sessions_failed'); return; }
            var n = j.count || 0;
            head.textContent = n === 1 ? t.key('js.sec.devices_one') : t.key('js.sec.devices_many', { n: n });
            (j.sessions || []).forEach(function (s) {
                var row = el('div', { className: 'acc-session' + (s.current ? ' acc-session-me' : '') });
                row.appendChild(el('span', { className: 'acc-session-what' },
                    [s.device || t.key('js.sec.unknown_device'), s.ip ? ' · ' + s.ip : '']));
                row.appendChild(el('span', { className: 'text-muted acc-session-when' },
                    [s.first ? [t.key('js.common.ps_since', { date: s.first }), ' · '] : [], t.key('js.sec.last', { date: s.last })].flat()));
                if (s.current) row.appendChild(el('span', { className: 'pf-badge', text: t.key('js.sec.this_one') }));
                else if (!pass.disabled) {
                    var out = el('button', { type: 'button', className: 'btn btn-secondary btn-small' }, t.key('js.sec.end_one'));
                    out.addEventListener('click', function () {
                        end(out, { op: 'one', id: s.id }, function (r) { return t.key('js.sec.ended_one', { device: r.device || t('js.sec.unknown_device') }); });
                    });
                    row.appendChild(out);
                }
                list.appendChild(row);
            });
            if (act) act.hidden = false;
        }

        async function end(button, body, done) {
            if (!pass.value) { msg.textContent = t.key('js.sec.password_first'); pass.focus(); return; }
            button.disabled = true;
            body.current_password = pass.value;
            var r = await postJson('user_sessions', body);
            button.disabled = false;
            if (!r || !r.success) {
                msg.textContent = window.siteErrorText(r, 'js.sec.err_failed');
                if (r && r.code === 'wrong_password') { pass.value = ''; pass.focus(); }
                if (r && r.code === 'gone') load();
                return;
            }
            pass.value = '';
            msg.textContent = done(r);
            load();
        }

        if (go) go.addEventListener('click', function () {
            end(go, { op: 'others' }, function (r) { return t.key('js.sec.ended', { n: r.ended || 0 }); });
        });
        load();
    }

    async function fetchExport(password) {
        try {
            var r = await siteFetch(APP_API + 'user_export', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ csrf_token: csrfToken(), current_password: password }) }, 0);
            var name = /filename="([^"]+)"/.exec(r.headers.get('Content-Disposition') || '');
            if (!r.ok || !name) return await r.json();
            var text = await r.text();
            if (!/"complete":true}\s*$/.test(text)) return null;
            return { success: true, name: name[1], file: new Blob([text], { type: 'application/json' }) };
        } catch (e) { return null; }
    }

    function initOwn() {
        var box = document.getElementById('acc-own-box');
        if (!box) return;
        var said = document.getElementById('acc-own-said');
        var get = document.getElementById('acc-export'), end = document.getElementById('acc-delete');
        function say(word) { said.textContent = ''; if (word) said.appendChild(t.child(word)); }
        if (get) get.addEventListener('click', function () {
            say(null);
            askPassword(box, t.key('js.sec.password_own'), t.key('js.sec.export_go'), fetchExport, function (r) {
                var a = el('a', { href: URL.createObjectURL(r.file), download: r.name });
                document.body.appendChild(a); a.click(); a.remove();
                setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
                say(t.key('js.sec.export_done', { name: r.name }));
            });
        });
        if (end) end.addEventListener('click', function () {
            say(null);
            askPassword(box, t.key('js.sec.password_own'), t.key('js.sec.delete_go'), function (password) { return postJson('user_delete', { op: 'ask', current_password: password }); }, function (r) { say(r.message); });
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        initTwofa();
        initSessions();
        initOwn();
    });
})();
