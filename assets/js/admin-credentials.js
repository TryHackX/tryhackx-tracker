(function () {
    'use strict';
    const { apiCall, el, showToast, withBusy, busyWith } = window.AdminCommon;
    const form = document.getElementById('password-form');
    const note = document.getElementById('password-alert');
    const refuse = (words, field) => {
        note.replaceChildren(el('div', { className: 'alert alert-danger py-2 px-3 mb-0', role: 'alert', text: words }));
        if (field) field.focus();
    };

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        note.replaceChildren();
        const name = form.admin_username, mail = form.admin_email, current = form.current_password, next = form.new_password;
        if (!current.value) return refuse(t.key('settings.js_current_password_required'), current);
        if (next.value && !window.Passwords.ok(next)) return refuse(t.key('settings.js_password_unmet'), next);
        if (next.value && next.value !== form.confirm_password.value) return refuse(t.key('settings.js_passwords_mismatch'), form.confirm_password);
        const newName = name.value.trim(), newMail = mail && !mail.disabled && mail.value.trim() !== mail.defaultValue ? mail.value.trim() : null;
        const signIn = newName !== name.defaultValue || next.value !== '';
        if (!signIn && newMail === null) return refuse(t.key('settings.js_nothing_to_change'));

        await busyWith(form.querySelector('button[type="submit"]'), t.key('js.common.saving'), async () => {
            let done = true;
            if (signIn) {
                const r = await apiCall('admin/change_password', 'POST', Object.assign({ current_password: current.value, admin_username: newName }, next.value ? { new_password: next.value } : {}));
                if (r.success) { showToast(r.message || t.key('settings.js_saved_short')); name.defaultValue = newName; } else { done = false; refuse(r.error || t.key('settings.js_error')); }
            }
            if (done && newMail !== null) {
                const r = await apiCall('admin/account_email', 'POST', { current_password: current.value, email: newMail });
                if (r.success) {
                    showToast(r.message || t.key('settings.js_email_change_started'));
                    if (r.stage === 'done_direct') mail.defaultValue = newMail; else mail.value = mail.defaultValue;
                } else { done = false; refuse(r.error || t.key('settings.js_error'), mail); }
            }
            if (!done) return;
            [current, next, form.confirm_password].forEach((f) => { f.value = ''; });
            next.dispatchEvent(new Event('input'));
        });
    });

    const cancel = document.getElementById('btn-admin-email-cancel');
    if (cancel) cancel.addEventListener('click', () => withBusy(cancel, async () => {
        const r = await apiCall('admin/account_email', 'POST', { cancel: 1 });
        if (!r.success) { showToast(r.error || t.key('settings.js_error'), 'error'); return; }
        showToast(r.message || t.key('settings.js_cancelled'));
        document.getElementById('admin-email-pending')?.remove();
    }));
})();
