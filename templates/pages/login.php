<?php $meUser = currentUser($db); ?>
<h1><?= _h('login.h1') ?></h1>

<?php if ($meUser !== null): ?>
<p><?= __('login.already', ['user' => sanitize($meUser['username'])]) ?></p>
<p><a class="btn" href="<?= $baseUrl ?>?action=account"><?= _h('common.go_account') ?></a></p>
<?php else: ?>
<?php
$bridgeLogin = authBridgeEnabled($cfg) ? authBridgeLoginUrl($cfg) : '';
$bridgeName = $bridgeLogin !== '' ? authBridgeProviderName($db, $cfg) : '';
$backTo = userReturnPath(strInput($_GET, 'next'));
?>
<div class="user-card">
    <?php if (($_GET['bridge'] ?? '') === 'failed'): ?>
    <div class="alert alert-warn show"><?= _h('bridge.failed') ?></div>
    <?php endif; ?>
    <div id="login-alert" class="alert"></div>
    <?php if ($bridgeLogin !== ''): ?>
    <div class="bridge-signin">
        <a class="btn bridge-btn" href="<?= sanitize($bridgeLogin) ?>" rel="nofollow noopener"><?= _h('bridge.sign_in_with', ['name' => $bridgeName]) ?></a>
        <div class="bridge-or"><?= _h('bridge.or') ?></div>
    </div>
    <?php endif; ?>
    <form id="login-form" class="user-form" novalidate data-captcha-first="<?= isCaptchaRequired($cfg, 'login') ? '1' : '0' ?>">
        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
        <input type="hidden" name="next" value="<?= sanitize($backTo) ?>">
        <div class="form-group">
            <label for="login-login"><?= _h('login.login_label') ?></label>
            <input type="text" id="login-login" name="login" maxlength="190" autocomplete="username" required>
            <div class="error-msg" id="login-login-error"><?= _h('login.login_err') ?></div>
        </div>
        <div class="form-group">
            <label for="login-password"><?= _h('login.password') ?></label>
            <span class="pw-field"><input type="password" id="login-password" name="password" maxlength="200" autocomplete="current-password" required><?= passwordEye() ?></span>
            <div class="error-msg" id="login-password-error"><?= _h('login.password_err') ?></div>
        </div>
        <div class="form-group" id="login-2fa-group" hidden>
            <label for="login-code"><?= _h('login.code') ?></label>
            <input type="text" id="login-code" name="code" maxlength="32" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false">
            <div class="form-hint"><?= _h('login.code_hint') ?></div>
        </div>
        <?php $stayId = 'login-session'; include __DIR__ . '/../partials/stay_signed_in.php'; ?>
        <div class="form-center"><button type="submit" class="btn" id="login-submit"><?= _h('common.sign_in') ?></button></div>
    </form>
    <p class="user-links">
        <?php if (usersRegistrationEnabled($cfg)): ?><?= _h('login.no_account') ?> <a href="<?= sanitize(userDoorUrl($baseUrl, 'register', $backTo)) ?>"><?= _h('common.register') ?></a> <?= _h('login.free') ?><br><?php endif; ?>
        <?= _h('login.forgot') ?> <a href="<?= $baseUrl ?>?action=reset"><?= _h('login.reset_it') ?></a>.
    </p>
</div>
<?php endif; ?>
