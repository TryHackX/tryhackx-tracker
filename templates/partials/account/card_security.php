<?php
$accNeed = user2faRequiredFor($db, $cfg, $meUser);
$accTwofa = ['offered' => user2faFeatureEnabled($cfg), 'enabled' => user2faEnabled($db, (int)$meUser['id']),
         'required' => (bool)$accNeed['required'], 'why' => $accNeed['why'], 'left' => user2faRecoveryLeft($db, (int)$meUser['id'])];
$accTwofa['show'] = $accTwofa['offered'] || $accTwofa['enabled'];
$accPanelGate = userPanelGate($db, $cfg, $meUser);
$accFirstAddress = $accNoPass && !$accVerified && authBridgeJustArrived();
$accEnd = accountDeleteRefusal($db, $cfg, $meUser);
?>
<section class="account-card acc-card acc-wide acc-security-block" id="acc-security">
    <h2><?= _h('account.security') ?></h2>
    <p class="acc-card-desc"><?= _h($accTwofa['show'] ? 'account.card_security_desc' : 'account.card_security_desc_sessions') ?></p>
    <div class="acc-change" id="acc-change">
    <?php if ($accNoPass) include __DIR__ . '/../no_password.php'; ?>
    <?php if ($accNoPass && !$accVerified && !$accFirstAddress): ?><p><?= _h('account.no_pass_come_again', ['name' => authBridgeProviderName($db, $cfg)]) ?></p><?php endif; ?>
    <form id="account-form" class="user-form" novalidate<?= $accNoPass && !$accFirstAddress ? ' hidden' : '' ?>>
        <h3 class="acc-sub"><?= _h('account.change_head') ?></h3>
        <div id="account-alert" class="alert"></div>
        <div class="form-group"<?= $accNoPass ? ' hidden' : '' ?>>
            <label for="acc-cur-pass"><?= _h('account.cur_pass') ?></label>
            <span class="pw-field"><input type="password" id="acc-cur-pass" autocomplete="current-password" maxlength="200" aria-describedby="acc-cur-pass-hint" required><?= passwordEye() ?></span>
            <small class="form-hint" id="acc-cur-pass-hint"><?= _h('account.cur_pass_hint') ?> <?= __('account.pass_unknown', ['url' => sanitize($baseUrl . '?action=reset')]) ?></small>
        </div>
        <div class="acc-change-part">
        <div class="form-group">
            <label for="acc-new-email"><?= _h('account.email') ?></label>
            <input type="email" id="acc-new-email" maxlength="190" autocomplete="email" value="<?= sanitize((string)($meUser['email'] ?? '')) ?>">
            <?php if ($accHasEmail): ?>
            <small class="form-hint"><?= _h('account.email_hint') ?> <?= _h($accVerified ? 'account.email_hint_confirm' : 'account.email_hint_direct') ?><?=
                $accVerified && $accCooldownDays > 0 ? ' ' . _h('account.email_hint_cooldown', ['days' => plural($accCooldownDays, 'info.days')]) : '' ?></small>
            <?php endif; ?>
            <div class="error-msg" id="acc-new-email-error"><?= _h('account.email_err') ?></div>
        </div>
        <div class="form-group" id="acc-new-email2-group" hidden>
            <label for="acc-new-email2"><?= _h('account.email2') ?></label>
            <input type="email" id="acc-new-email2" maxlength="190" autocomplete="off">
            <div class="error-msg" id="acc-new-email2-error"><?= _h('account.email2_err') ?></div>
        </div>
        </div>
        <div class="acc-change-part"<?= $accNoPass ? ' hidden' : '' ?>>
        <div class="form-group">
            <label for="acc-new-pass"><?= _h('account.new_pass') ?></label>
            <span class="pw-field"><input type="password" id="acc-new-pass" maxlength="200" autocomplete="new-password"><?= passwordEye() ?></span>
            <small class="form-hint"><?= _h('account.new_pass_hint') ?></small>
            <?= passwordChecklist($cfg, 'acc-new-pass', ['optional' => true, 'names' => [$meUser['username'], $meUser['email']], 'fields' => ['acc-new-email']]) ?>
            <div class="error-msg" id="acc-new-pass-error"><?= _h('account.new_pass_err') ?></div>
        </div>
        <div class="form-group" id="acc-new-pass2-group" hidden>
            <label for="acc-new-pass2"><?= _h('account.new_pass2') ?></label>
            <span class="pw-field"><input type="password" id="acc-new-pass2" maxlength="200" autocomplete="new-password"><?= passwordEye() ?></span>
            <?= passwordMatch('acc-new-pass', 'acc-new-pass2', false) ?>
            <div class="error-msg" id="acc-new-pass2-error"><?= _h('account.new_pass2_err') ?></div>
        </div>
        </div>
        <div class="acc-change-save"><button type="submit" class="btn" id="account-save"><?= _h('account.save') ?></button></div>
    </form>
    </div>
    <?php if ($accTwofa['show']): ?>
    <label class="search-check acc-pref-row">
        <input type="checkbox" id="acc-2fa"<?= $accTwofa['enabled'] ? ' checked' : '' ?><?= $accNoPass ? ' disabled' : '' ?>><span class="search-check-box" aria-hidden="true"></span>
        <span class="acc-pref-text">
            <span class="acc-pref-name"><?= _h('account.twofa') ?> <span class="acc-pref-state" id="acc-2fa-state"><?= _h($accTwofa['enabled'] ? 'account.twofa_on' : 'account.twofa_off') ?></span></span>
            <span class="acc-pref-note"><?= _h('account.twofa_note') ?><?= authBridgeEnabled($cfg) ? ' ' . _h('account.twofa_bridge', ['name' => authBridgeProviderName($db, $cfg)]) : '' ?></span>
        </span>
    </label>
    <?php if (!$accTwofa['enabled'] && ($accTwofa['required'] || $accPanelGate === 'twofa')): ?>
    <p class="acc-perm-warn"><?= __('account.twofa_required_' . ($accTwofa['why'] ?? 'panel')) ?></p>
    <?php endif; ?>
    <?php if (!$accTwofa['offered']): ?>
    <p class="text-muted acc-pref-note"><?= _h('account.twofa_withdrawn') ?></p>
    <?php endif; ?>
    <p class="<?= $accTwofa['left'] <= 2 ? 'acc-perm-warn' : 'text-muted acc-pref-note' ?>" id="acc-2fa-left"<?= $accTwofa['enabled'] ? '' : ' hidden' ?>>
        <span id="acc-2fa-left-text"><?= _h($accTwofa['left'] === 0 ? 'js.sec.left_none' : ($accTwofa['left'] <= 2 ? 'js.sec.left_low' : 'js.sec.left_n'), ['n' => $accTwofa['left']]) ?></span>
        <button type="button" class="btn btn-secondary btn-small" id="acc-2fa-newcodes"><?= _h('account.twofa_newcodes') ?></button></p>
    <?php if (userIdHasPermission($db, $cfg, (int)$meUser['id'], 'panel.access')): ?>
    <p class="text-muted acc-pref-note"><?= __('account.twofa_panel_note') ?></p>
    <?php endif; ?>
    <div class="acc-2fa-box" id="acc-2fa-box" hidden></div>
    <?php elseif ($accPanelGate === 'twofa_off'): ?>
    <p class="acc-perm-warn"><?= _h('adminlogin.needs_twofa_off') ?></p>
    <?php endif; ?>

    <div class="acc-sessions" id="acc-sessions">
        <p class="acc-sessions-head" id="acc-sessions-head"><?= _h('common.loading') ?></p>
        <div class="acc-sessions-list" id="acc-sessions-list"></div>
        <div class="acc-sessions-act" id="acc-sessions-act" hidden>
            <span class="pw-field"><input type="password" class="profile-search" id="acc-sessions-pass" autocomplete="current-password" placeholder="<?= _h('account.cur_pass') ?>" aria-label="<?= _h('account.cur_pass') ?>"<?= $accNoPass ? ' disabled' : '' ?>><?= passwordEye() ?></span>
            <button type="button" class="btn btn-secondary btn-small" id="acc-sessions-go"<?= $accNoPass ? ' disabled' : '' ?>><?= _h('account.sessions_clear') ?></button>
            <?php if (!$accNoPass): ?><span class="text-muted acc-pref-note"><?= __('account.pass_unknown', ['url' => sanitize($baseUrl . '?action=reset')]) ?></span><?php endif; ?>
            <span class="text-muted" id="acc-sessions-msg" role="status"></span>
        </div>
        <p class="text-muted acc-pref-note"><?= __('account.sessions_note') ?></p>
    </div>
    <?php if (accountExportOn($cfg) || $accEnd !== 'off'): ?>
    <div class="acc-own" id="acc-own">
        <p class="acc-sessions-head"><?= _h('account.own_head') ?></p>
        <div class="acc-own-acts">
            <?php if (accountExportOn($cfg)): ?><button type="button" class="btn btn-secondary btn-small" id="acc-export"<?= $accNoPass ? ' disabled' : '' ?>><?= _h('account.export') ?></button><?php endif; ?>
            <?php if ($accEnd !== 'off' && $meUser['delete_after'] === null): ?><button type="button" class="btn btn-secondary btn-small" id="acc-delete"<?= $accEnd !== '' ? ' disabled' : '' ?>><?= _h('account.delete') ?></button><?php endif; ?>
        </div>
        <div class="acc-2fa-box" id="acc-own-box" hidden></div>
        <p class="acc-own-said" role="status" id="acc-own-said"></p>
        <?php if (accountExportOn($cfg)): ?><p class="text-muted acc-pref-note"><?= _h('account.export_note') ?></p><?php endif; ?>
        <?php if ($accEnd === '' && $meUser['delete_after'] === null): ?><p class="text-muted acc-pref-note"><?= _h('account.delete_note', ['days' => pageContentDays(accountDeleteDays($cfg))]) ?></p>
        <?php elseif ($accEnd !== 'off' && $accEnd !== ''): ?><p class="text-muted acc-pref-note"><?= _h('account.delete_not_' . $accEnd) ?></p><?php endif; ?>
    </div>
    <?php endif; ?>
</section>
