<?php
$resetToken = strtolower(strInput($_GET, 'token'));
$resetUser = userFindById($db, (int)userResetConsume($db, $resetToken, false));
?>
<h1><?= _h('reset.h1') ?></h1>

<?php if ($resetToken !== '' && $resetUser === null): ?>
<div class="alert alert-error show"><?= _h('reset.bad') ?></div>
<?php endif; ?>
<?php if ($resetUser !== null): ?>
<p><?= __('reset.set_new', ['user' => sanitize($resetUser['username'])]) ?></p>
<div id="resetc-alert" class="alert"></div>
<form id="reset-confirm-form" class="user-form" novalidate>
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
    <input type="hidden" id="resetc-token" value="<?= sanitize($resetToken) ?>">
    <div class="form-group">
        <label for="resetc-password"><?= _h('reset.new_pass') ?></label>
        <span class="pw-field"><input type="password" id="resetc-password" maxlength="200" autocomplete="new-password" required><?= passwordEye() ?></span>
        <?= passwordChecklist($cfg, 'resetc-password', ['names' => [$resetUser['username']]]) ?>
    </div>
    <div class="form-group">
        <label for="resetc-password2"><?= _h('reset.repeat') ?></label>
        <span class="pw-field"><input type="password" id="resetc-password2" maxlength="200" autocomplete="new-password" required><?= passwordEye() ?></span>
        <?= passwordMatch('resetc-password', 'resetc-password2') ?>
    </div>
    <div class="form-center"><button type="submit" class="btn" id="resetc-submit"><?= _h('reset.submit_new') ?></button></div>
</form>
<?php elseif (!captchaConfigured($cfg)): ?>
<p><?= _h('reset.no_captcha') ?></p>
<?php else: ?>
<p><?= _h('reset.intro') ?></p>
<div id="reset-alert" class="alert"></div>
<form id="reset-request-form" class="user-form" novalidate data-captcha-first="<?= captchaConfigured($cfg) ? 'always' : '0' ?>">
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
    <div class="form-group">
        <label for="reset-login"><?= _h('login.login_label') ?></label>
        <input type="text" id="reset-login" maxlength="190" autocomplete="username" required>
    </div>
    <div class="form-center"><button type="submit" class="btn" id="reset-submit"><?= _h('reset.send') ?></button></div>
</form>
<?php endif; ?>
<p class="user-links"><a href="<?= $baseUrl ?>?action=login"><?= _h('reset.back') ?></a></p>
