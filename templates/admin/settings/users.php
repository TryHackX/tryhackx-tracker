<div class="settings-section" id="section-users" data-group="users" data-title="<?= _h('settings.users_title') ?>">
    <h2 class="h5"><?= _h('settings.users_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.users_intro', ['url' => $baseUrl . '?action=admin-users']) ?></small>
    <div class="row g-3">
        <?= settingSwitch('users_enabled', label: 'group_users') ?>
        <?= settingSwitch('users_registration_enabled', on: 'users_registration_open', off: 'users_registration_closed', label: 'users_registration', hint: 'users_registration_hint') ?>
        <?= settingSwitch('users_links_visible', on: 'users_links_visible', off: 'users_links_hidden', label: 'users_links', hint: 'users_links_hint') ?>
        <div class="col-md-3"<?= settingBasic('users_default_group') ?>>
            <label for="set-users_default_group" class="form-label"><?= _h('settings.users_default_group') ?></label>
            <?php
            $sgDefault = (string)($cfg['users_default_group'] ?? 'member');
            $sgGroups = [];
            foreach ($db->query("SELECT slug, name, permissions FROM user_groups ORDER BY priority DESC, name")->fetchAll(PDO::FETCH_ASSOC) as $g) {
                $fits = $g['slug'] !== 'guest' && !userGroupOpensPanel($g);
                if ($fits || $g['slug'] === $sgDefault) $sgGroups[$g['slug']] = userGroupSaid($g)['name'] . ' (' . $g['slug'] . ')' . ($fits ? '' : ' — ' . __('settings.users_default_group_unfit'));
            }
            if (!isset($sgGroups[$sgDefault])) $sgGroups[$sgDefault] = $sgDefault . ' — ' . __('settings.users_default_group_gone');
            ?>
            <select id="set-users_default_group" class="form-select bg-dark text-light border-secondary" name="users_default_group">
                <?php foreach ($sgGroups as $slug => $name): ?>
                <option value="<?= sanitize($slug) ?>"<?= (string)$slug === $sgDefault ? ' selected' : '' ?>><?= sanitize($name) ?></option>
                <?php endforeach; ?>
            </select>
            <small class="settings-hint"><?= _h('settings.users_default_group_hint') ?></small>
        </div>
        <?= settingNumber('users_notify_expiry_days', label: 'users_expiry_days', hint: 'users_expiry_days_hint') ?>
        <?= settingSwitch('auto_penalties_enabled', vars: ['url' => $baseUrl . '?action=admin-moderation']) ?>
        <?= settingNumber('cleanup_undo_days', vars: ['url' => $baseUrl . '?action=admin-moderation#recent']) ?>
        <?= settingSwitch('users_require_email_verify', on: 'yes', off: 'no', label: 'users_email_verify', hint: 'users_email_verify_hint') ?>
        <div class="col-md-6" data-setting="users_email_deny_enabled">
            <label for="set-users_email_deny_enabled" class="form-label"><?= _h('settings.users_email_deny') ?></label>
            <select id="set-users_email_deny_enabled" class="form-select bg-dark text-light border-secondary mb-2" name="users_email_deny_enabled">
                <option value="1" <?= ($cfg['users_email_deny_enabled'] ?? '0') === '1' ? 'selected' : '' ?>><?= _h('settings.opt_enabled') ?></option>
                <option value="0" <?= ($cfg['users_email_deny_enabled'] ?? '0') !== '1' ? 'selected' : '' ?>><?= _h('settings.opt_disabled') ?></option>
            </select>
            <textarea id="set-users_email_deny" class="form-control bg-dark text-light border-secondary font-monospace" name="users_email_deny" rows="6" spellcheck="false" aria-label="<?= _h('settings.users_email_deny') ?>"><?= sanitize($cfg['users_email_deny'] ?? '') ?></textarea>
            <small class="settings-hint"><?= __('settings.users_email_deny_hint', ['url' => 'https://github.com/disposable-email-domains/disposable-email-domains']) ?></small>
        </div>
        <div class="col-md-6" data-setting="users_email_allow_enabled">
            <label for="set-users_email_allow_enabled" class="form-label"><?= _h('settings.users_email_allow') ?></label>
            <select id="set-users_email_allow_enabled" class="form-select bg-dark text-light border-secondary mb-2" name="users_email_allow_enabled">
                <option value="1" <?= ($cfg['users_email_allow_enabled'] ?? '0') === '1' ? 'selected' : '' ?>><?= _h('settings.opt_enabled') ?></option>
                <option value="0" <?= ($cfg['users_email_allow_enabled'] ?? '0') !== '1' ? 'selected' : '' ?>><?= _h('settings.opt_disabled') ?></option>
            </select>
            <textarea id="set-users_email_allow" class="form-control bg-dark text-light border-secondary font-monospace" name="users_email_allow" rows="6" spellcheck="false" aria-label="<?= _h('settings.users_email_allow') ?>"><?= sanitize($cfg['users_email_allow'] ?? '') ?></textarea>
            <small class="settings-hint"><?= _h('settings.users_email_allow_hint') ?></small>
        </div>
        <?= settingLines('users_reserved_names', 6, code: true) ?>
        <?= settingNumber('users_email_change_cooldown_days', label: 'users_email_cooldown', hint: 'users_email_cooldown_hint') ?>
        <?= settingNumber('account_alert_days') ?>
        <?= settingNumber('account_delete_days') ?>
        <?= settingSwitch('account_export_enabled') ?>
        <?= settingNumber('users_remember_idle_days') ?>
        <?= settingNumber('account_mail_per_hour') ?>
        <?= settingNumber('account_mail_daily_cap') ?>
        <?= settingLines('users_terms_text', 6, placeholder: __('settings.users_terms_ph'), label: 'users_terms', unit: 'users_terms_hint', hint: 'users_terms_note') ?>
        <?= settingNumber('rate_limit_user_login', label: 'users_rl_login') ?>
        <?= settingNumber('rate_limit_user_register', label: 'users_rl_register') ?>
        <?= settingNumber('rate_limit_user_register_try', label: 'users_rl_register_try', hint: 'users_rl_register_try_hint') ?>
        <?= settingNumber('rate_limit_preview', label: 'users_rl_preview', hint: 'users_rl_preview_hint') ?>
    </div>
</div>

<div class="settings-section" id="section-passwords" data-group="users" data-title="<?= _h('settings.passwords_title') ?>">
    <h2 class="h5"><i class="bi bi-key"></i> <?= _h('settings.passwords_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.passwords_intro', ['panel' => PASSWORD_PANEL_MIN]) ?></small>
    <?php $pwNow = passwordPolicy($cfg); $pwAsked = array_map('trim', explode(',', (string)($cfg['password_rules'] ?? implode(',', PASSWORD_RULES)))); ?>
    <div class="row g-3">
        <?= settingNumber('password_min_length') ?>
        <div class="col-md-9" data-setting="password_rules" data-basic>
            <div class="form-label" id="password-rules-label"><?= _h('settings.password_rules') ?></div>
            <input type="hidden" name="password_rules" id="set-password_rules" value="<?= sanitize(implode(',', array_intersect(PASSWORD_RULES, $pwAsked))) ?>">
            <div role="group" aria-labelledby="password-rules-label" id="password-rules">
                <?php foreach (PASSWORD_RULES as $pwRule): ?>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="checkbox" id="pw-rule-<?= $pwRule ?>" value="<?= $pwRule ?>"<?= in_array($pwRule, $pwAsked, true) ? ' checked' : '' ?>>
                    <label class="form-check-label" for="pw-rule-<?= $pwRule ?>"><?= _h($pwRule === 'guessable' ? 'settings.password_guessable' : 'password.' . $pwRule) ?></label>
                </div>
                <?php endforeach; ?>
            </div>
            <small class="settings-hint d-block mt-1"><?= _h('settings.password_guessable_hint') ?></small>
        </div>
    </div>
</div>

<div class="settings-section" id="section-user2fa" data-group="users" data-title="<?= _h('settings.user2fa_heading') ?>">
    <h2 class="h5"><i class="bi bi-shield-lock"></i> <?= _h('settings.user2fa_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.user2fa_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('user_2fa_enabled', 4, on: 'user2fa_on', off: 'user2fa_off', label: 'user2fa_enabled') ?>
        <?= settingChoice('user_2fa_required', 4, ['off' => 'user2fa_required_none', 'panel' => 'user2fa_panel', 'all' => 'user2fa_all'], label: 'user2fa_required') ?>
        <?= settingNumber('twofa_code_tries', 4) ?>
    </div>
</div>

<div class="settings-section" id="section-people" data-group="users" data-title="<?= _h('settings.pm_heading') ?>">
    <h2 class="h5"><?= _h('settings.pm_heading') ?></h2>
    <p class="settings-hint mb-3"><?= __('settings.pm_intro') ?></p>
    <div class="row g-3">
        <?= settingSwitch('pm_enabled') ?>
        <?= settingChoice('pm_who', 3, ['all' => 'pm_who_all', 'friends' => 'pm_who_friends', 'nobody' => 'pm_who_nobody']) ?>
        <?= settingNumber('pm_max_per_day', label: 'pm_day', hint: 'pm_day_hint') ?>
        <?= settingNumber('rate_limit_pm', vars: ['url' => '#section-antispam']) ?>
        <?= settingNumber('pm_max_chars', label: 'pm_chars', hint: 'pm_chars_hint') ?>
        <?= settingNumber('pm_live_seconds', label: 'pm_live', hint: 'pm_live_hint') ?>
        <?= settingNumber('site_live_seconds', label: 'site_live', hint: 'site_live_hint') ?>
        <?= settingSwitch('pm_typing_enabled', label: 'pm_typing', hint: 'pm_typing_hint') ?>
        <?= settingSwitch('pm_archive_returns', on: 'pm_archive_returns_yes', off: 'pm_archive_returns_no') ?>
        <?= settingNumber('pm_trash_days') ?>
        <?= settingNumber('pm_hidden_days') ?>
        <?= settingNumber('pm_report_keep_days') ?>
        <?= settingSwitch('friends_enabled') ?>
        <?= settingSwitch('directory_enabled') ?>
    </div>
</div>

<div class="settings-section" id="section-authbridge" data-group="users" data-title="<?= _h('settings.bridge_heading') ?>">
    <h2 class="h5"><?= _h('settings.bridge_heading') ?></h2>
    <p class="settings-hint mb-3"><?= __('settings.bridge_intro') ?></p>
    <div class="alert alert-warning py-2 settings-hint mb-3"><?= __('settings.bridge_warning') ?></div>
    <?php if (safeHttpUrl((string)($cfg['site_url'] ?? '')) === ''): ?>
    <div class="alert alert-danger py-2 settings-hint mb-3"><?= _h('settings.bridge_needs_site_url') ?></div>
    <?php endif; ?>
    <div class="row g-3">
        <?= settingSwitch('auth_bridge_enabled', label: 'bridge_enabled', hint: 'bridge_enabled_hint') ?>
        <?= settingSwitch('auth_bridge_create', label: 'bridge_create', hint: 'bridge_create_hint') ?>
        <?= settingChoice('auth_bridge_merge', 3, ['none' => 'bridge_merge_none', 'email_verified' => 'bridge_merge_email'], label: 'bridge_merge', hint: 'bridge_merge_hint') ?>
        <?= settingNumber('auth_bridge_ttl', label: 'bridge_ttl', hint: 'bridge_ttl_hint') ?>
        <?= settingText('auth_bridge_login_url', 6, type: 'url', placeholder: 'https://forum.example.org/login', label: 'bridge_login_url', hint: 'bridge_login_url_hint') ?>
        <?= settingText('auth_bridge_return_url', 6, type: 'url', placeholder: 'https://forum.example.org/auth/tracker', label: 'bridge_return_url', hint: 'bridge_return_url_hint') ?>
        <?= settingSwitch('auth_bridge_logout', label: 'bridge_logout', hint: 'bridge_logout_hint') ?>
    </div>
    <p class="settings-hint mt-3 mb-0"><?= __('settings.bridge_endpoints') ?></p>
</div>
