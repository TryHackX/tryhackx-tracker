<?php
$adminAccount = ownerAccount($db, $cfg);
$adminEmail = $adminAccount ? trim((string)($adminAccount['email'] ?? '')) : '';
$adminEmailVerified = $adminAccount && (int)$adminAccount['email_verified'] === 1;
$adminEmailPending = $adminAccount ? userEmailChangeState($db, $adminAccount) : null;
$adminEmailCooldown = userEmailChangeCooldownDays($cfg);
?>
<div class="settings-section" id="section-credentials" data-group="credentials" data-title="<?= _h('settings.account_title') ?>" data-basic>
    <h2 class="h5"><?= _h('settings.account_title') ?></h2>
    <?php if ($adminEmailPending): ?>
    <div class="alert alert-info py-2 px-3" id="admin-email-pending">
        <i class="bi bi-hourglass-split"></i> <?= _h('settings.account_email_change_to') ?>
        <strong><?= $adminEmailPending['pending_email'] === '' ? _h('settings.account_email_removal') : sanitize($adminEmailPending['pending_email']) ?></strong>
        <?= __('settings.account_email_waiting', ['stage' => $adminEmailPending['stage'] === 'old' ? __('settings.account_email_stage_current') : __('settings.account_email_stage_new')]) ?>
        <button type="button" class="btn btn-sm btn-outline-secondary ms-2" id="btn-admin-email-cancel"><?= _h('settings.account_email_cancel_change') ?></button>
    </div>
    <?php endif; ?>
    <form id="password-form">
        <div class="row g-3">
            <div class="col-md-6">
                <label for="set-admin_username" class="form-label"><?= _h('settings.account_username') ?></label>
                <input id="set-admin_username" type="text" class="form-control bg-dark text-light border-secondary" name="admin_username" maxlength="32" autocomplete="username" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>">
                <small class="settings-hint"><?= _h('settings.account_username_hint') ?></small>
            </div>
            <div class="col-md-6">
                <label for="set-current_password" class="form-label"><?= _h('settings.account_current_password') ?></label>
                <span class="pw-field"><input id="set-current_password" type="password" class="form-control bg-dark text-light border-secondary" name="current_password" autocomplete="current-password" required><?= passwordEye() ?></span>
            </div>
            <div class="col-md-6">
                <label for="set-admin_email" class="form-label"><?= _h('settings.account_email') ?>
                    <?php if ($adminAccount): ?><span class="badge <?= $adminEmailVerified ? 'text-bg-success' : 'text-bg-warning' ?>"><?= $adminEmailVerified ? _h('settings.account_email_verified') : _h('settings.account_email_unverified') ?></span><?php endif; ?>
                </label>
                <input id="set-admin_email" type="email" class="form-control bg-dark text-light border-secondary" name="admin_email" maxlength="190" autocomplete="off"
                       value="<?= sanitize($adminEmail) ?>" placeholder="<?= $adminAccount ? _h('settings.account_email_ph') : _h('settings.account_email_ph_none') ?>" <?= $adminAccount ? '' : 'disabled' ?>>
                <small class="settings-hint">
                    <?php if ($adminAccount): ?>
                    <?= __('settings.account_email_hint1', ['username' => sanitize($adminAccount['username'])]) ?>
                    <?= __('settings.account_email_hint2') ?>
                    <?= __('settings.account_email_hint3') ?>
                    <?= $adminEmailCooldown > 0 ? _h('settings.account_email_cooldown', ['days' => plural((int)$adminEmailCooldown, 'info.days')]) : '' ?>
                    <?php else: ?>
                    <?= __('settings.account_email_no_account') ?>
                    <?php endif; ?>
                </small>
            </div>
            <div class="col-md-6">
                <label for="set-new_password" class="form-label"><?= _h('settings.account_new_password') ?></label>
                <span class="pw-field"><input id="set-new_password" type="password" class="form-control bg-dark text-light border-secondary" name="new_password" minlength="10" autocomplete="new-password" placeholder="<?= _h('settings.account_new_password_ph') ?>"><?= passwordEye() ?></span>
                <?= passwordChecklist($cfg, 'set-new_password', ['panel' => true, 'optional' => true, 'fields' => ['set-admin_username']]) ?>
            </div>
            <div class="col-md-6">
                <label for="set-confirm_password" class="form-label"><?= _h('settings.account_confirm_password') ?></label>
                <span class="pw-field"><input id="set-confirm_password" type="password" class="form-control bg-dark text-light border-secondary" name="confirm_password" minlength="10" autocomplete="new-password"><?= passwordEye() ?></span>
                <?= passwordMatch('set-new_password', 'set-confirm_password') ?>
            </div>
        </div>
        <div class="mt-3">
            <button type="submit" class="btn btn-outline-warning"><?= _h('settings.account_save') ?></button>
        </div>
    </form>
    <div id="password-alert" class="mt-2"></div>
</div>

<div class="settings-section" id="section-2fa" data-group="credentials" data-title="<?= _h('settings.twofa_title') ?>" data-basic>
    <h2 class="h5"><?= _h('settings.twofa_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.twofa_hint') ?></small>
    <div id="tf-panel" data-setting="admin_2fa_enabled">
        <div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= _h('settings.twofa_reading') ?></div>
    </div>
</div>
