<?php
if ($panelOwnerForm) $_SESSION['admin_login_form_at'] = time();
$panelAsked = $panelGate !== 'none';
?>
<h1><?= _h($panelAsked ? 'adminlogin.account_open' : 'adminlogin.h1') ?></h1>
<p class="text-muted"><?= __('adminlogin.staff_area', ['site' => sanitize($cfg['site_name'] ?? __('adminlogin.this_tracker'))]) ?></p>

<div class="user-card">
    <div id="admin-login-alert" class="alert" role="alert"></div>
    <?php if (!empty($_SESSION['panel_expired']) || !empty($_GET['expired'])): ?><div class="alert alert-warn show"><?= _h('adminlogin.session_over') ?></div><?php endif; ?>
    <?php if ($panelGate === ''): ?>
    <form id="panel-account-form" class="user-form" novalidate>
        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
        <input type="text" value="<?= sanitize($langUser['username']) ?>" autocomplete="username" class="pm-sr" tabindex="-1" aria-hidden="true" readonly>
        <p><?= __('adminlogin.account_ask', ['user' => sanitize($langUser['username'])]) ?></p>
        <div class="form-group">
            <label for="pa-password"><?= _h('login.password') ?></label>
            <span class="pw-field"><input type="password" id="pa-password" name="password" maxlength="200" autocomplete="current-password" required autofocus><?= passwordEye() ?></span>
        </div>
        <div class="form-group" id="pa-code-group" hidden>
            <label for="pa-code"><?= _h('login.code') ?></label>
            <input type="text" id="pa-code" name="code" maxlength="32" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false">
            <div class="form-hint"><?= _h('login.code_hint') ?></div>
        </div>
        <div class="form-center"><button type="submit" class="btn" id="pa-submit"><?= _h('adminlogin.account_open') ?></button></div>
    </form>
    <?php elseif ($panelAsked): ?>
    <div class="alert alert-warn show"><?= _h('adminlogin.needs_' . $panelGate) ?></div>
    <?php if ($panelGate === 'twofa'): ?><div class="form-center"><a class="btn" href="<?= sanitize((string)$baseUrl) ?>?action=account#acc-security"><?= _h('adminlogin.to_twofa') ?></a></div><?php endif; ?>
    <?php endif; ?>
    <?php if ($panelAsked && $panelOwnerForm): ?>
    <div class="form-center" id="al-other"><button type="button" class="btn btn-secondary btn-small"><?= _h('adminlogin.owner_instead') ?></button></div>
    <?php endif; ?>
    <?php if ($panelOwnerForm): ?>
    <form id="admin-login-form" class="user-form" novalidate<?= $panelAsked ? ' hidden' : '' ?>>
        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
        <div class="form-group">
            <label for="al-username"><?= _h('register.username') ?></label>
            <input type="text" id="al-username" name="username" maxlength="190" autocomplete="username" required<?= $panelAsked ? '' : ' autofocus' ?>>
        </div>
        <div class="form-group">
            <label for="al-password"><?= _h('login.password') ?></label>
            <span class="pw-field"><input type="password" id="al-password" name="password" maxlength="200" autocomplete="current-password" required><?= passwordEye() ?></span>
        </div>
        <div class="form-center"><button type="submit" class="btn" id="al-submit"><?= _h('common.sign_in') ?></button></div>
    </form>

    <form id="admin-2fa-form" class="user-form" novalidate style="display:none;">
        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
        <div class="form-group">
            <label for="al-code"><?= _h('adminlogin.code_label') ?></label>
            <input type="text" id="al-code" name="code" maxlength="32" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" placeholder="123456">
            <small class="settings-hint" id="al-code-hint"><?= _h('adminlogin.code_hint') ?></small>
        </div>
        <div class="form-center"><button type="submit" class="btn" id="al-code-submit"><?= _h('adminlogin.continue') ?></button></div>
    </form>
    <?php endif; ?>
    <?php if (usersEnabled($cfg) && !$langUser): ?><p class="user-links"><?= __('adminlogin.staff_site', ['url' => sanitize((string)$baseUrl) . '?action=login']) ?></p><?php endif; ?>
    <p class="user-links"><a href="<?= sanitize((string)$baseUrl) ?>"><?= _h('adminlogin.back_tracker') ?></a></p>
</div>

<script<?= nonceAttr() ?>>
(function () {
    const CAPTCHA_ON = <?= isCaptchaRequired($cfg, 'login') ? 'true' : 'false' ?>;
    const CAPTCHA_PROVEN = <?= captchaProven($cfg) ? 'true' : 'false' ?>;   // keys that have never worked do not keep the owner out
    const T = (k, p) => t.key('adminlogin.' + k, p);
    const said = (s) => t.find(t.find(s, 'api.login.'), 'adminlogin.');
    const alertEl = document.getElementById('admin-login-alert');
    const api = <?= json_encode((string)$baseUrl . 'api.php?endpoint=', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    const fail = (msg) => { alertEl.className = 'alert alert-error show'; alertEl.textContent = msg; };
    const ask = (endpoint, form, data) => siteAnswer(api + endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(Object.assign({}, data, { csrf_token: form.csrf_token.value })) });

    const account = document.getElementById('panel-account-form');
    if (account) account.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('pa-submit');
        const codeBox = document.getElementById('pa-code-group');
        btn.disabled = true;
        try {
            const json = await ask('user_panel_open', account, { password: account.password.value, code: account.code.value });
            if (json.success) {
                window.location.reload();
            } else if (json.twofa) {
                codeBox.hidden = false;
                alertEl.className = 'alert show ' + (json.error === 'twofa_required' ? 'alert-warn' : 'alert-error');
                alertEl.textContent = T({ twofa_required: 'enter_code', twofa_locked: 'code_locked' }[json.error] || 'code_wrong');
                account.code.value = '';
                account.code.focus();
            } else {
                fail(said(json.error) || T('login_failed'));
                account.password.select();
            }
        } finally {
            btn.disabled = false;
        }
    });

    const form = document.getElementById('admin-login-form');
    if (!form) return;
    const twofaForm = document.getElementById('admin-2fa-form');
    const codeInput = document.getElementById('al-code');
    const other = document.getElementById('al-other');
    if (other) other.addEventListener('click', () => {
        other.hidden = true;
        if (account) account.hidden = true;
        form.hidden = false;
        form.username.focus();
    });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('al-submit');
        const data = {
            username: form.username.value,
            password: form.password.value,
        };
        const post = () => ask('admin/login', form, data);

        btn.disabled = true;
        try {
            try { await fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' }); } catch {}

            if (CAPTCHA_ON) {
                const first = await window.showCaptchaModal({ action: 'admin_login' });
                if (!first && CAPTCHA_PROVEN) {
                    fail(window.captchaWasUnavailable && window.captchaWasUnavailable()
                        ? T('captcha_unavailable')
                        : T('captcha_cancelled'));
                    return;
                }
                data['captcha_token'] = first || '';
                data['g-recaptcha-response'] = first || '';
            }
            let json = await post();
            for (let attempt = 0; attempt < 2 && json.captcha_required; attempt++) {
                const token = await window.showCaptchaModal({ action: 'admin_login' });
                if (!token) { fail(window.captchaWasUnavailable && window.captchaWasUnavailable() ? T('captcha_unavailable') : T('captcha_cancelled')); return; }
                data['captcha_token'] = token;
                data['g-recaptcha-response'] = token;
                json = await post();
            }

            if (json.success) {
                window.location.reload();
            } else if (json.needs_2fa) {
                form.style.display = 'none';
                twofaForm.style.display = '';
                alertEl.className = 'alert alert-info show';
                alertEl.textContent = said(json.message) || T('enter_code');
                if (typeof json.recovery_left === 'number' && json.recovery_left <= 2) {
                    document.getElementById('al-code-hint').textContent = T('code_hint_low', { n: json.recovery_left });
                }
                setTimeout(() => codeInput.focus(), 50);
            } else {
                fail(said(json.error) || T('login_failed'));
            }
        } finally {
            btn.disabled = false;
        }
    });

    twofaForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('al-code-submit');
        btn.disabled = true;
        try {
            const json = await ask('admin/login_2fa', twofaForm, { code: codeInput.value });
            if (json.success) {
                if (json.used_recovery && json.message) {
                    alertEl.className = 'alert alert-info show';
                    alertEl.textContent = json.message;
                    setTimeout(() => window.location.reload(), 2500);
                } else {
                    window.location.reload();
                }
            } else {
                fail(said(json.error) || T('code_wrong'));
                codeInput.select();
            }
        } finally {
            btn.disabled = false;
        }
    });
})();
</script>
