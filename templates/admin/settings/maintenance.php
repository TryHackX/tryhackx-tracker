<?php
$bkPlan = backupParseSchedule((string)($cfg['backup_schedule'] ?? ''));
$bkDays = $bkPlan['days'] ?? [];
$bkTime = $bkPlan ? sprintf('%02d:%02d', intdiv($bkPlan['minutes'], 60), $bkPlan['minutes'] % 60) : '04:00';
$bkTz   = backupTimezone($cfg);
$bkItems = backupSanitizeItems((string)($cfg['backup_items'] ?? ''));
$bkItemsSel = $bkItems === '' ? [] : explode(',', $bkItems);
?>
<div class="settings-section" id="section-backups" data-group="maintenance" data-title="<?= _h('settings.backups_heading') ?>">
    <h2 class="h5"><?= _h('settings.backups_heading') ?></h2>
    <p class="settings-hint mb-2">
        <?= __('settings.backups_about', ['url' => $baseUrl . '?action=admin-backups']) ?>
    </p>
    <div class="row g-3">
        <?= settingSwitch('backup_enabled', on: 'backups_on', off: 'opt_disabled', label: 'backups_heading', hint: 'backups_enabled_hint') ?>
        <?= settingAround('backup_dir', 6, '<div class="input-group">' . settingInput('backup_dir', 'text', ['maxlength' => 255, 'placeholder' => BACKUP_DEFAULT_DIR])
            . '<button type="button" class="btn btn-outline-info btn-sm" id="btn-test-backup-dir">' . _h('js.settings.test') . '</button></div>', label: 'backups_dir_label', unit: 'backups_dir_label_sub', hint: 'backups_dir_hint') ?>
        <?= settingText('backup_db_name', 3, attr: ['pattern' => '[A-Za-z0-9_]+'], placeholder: 'tracker', label: 'backups_db_label', hint: 'backups_db_hint') ?>
        <div class="col-12">
            <div id="backup-dir-result" class="blacklist-result"></div>
        </div>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-backups-what"><?= _h('settings.backups_what_heading') ?></h3>
    <div class="row g-3">
        <?= settingAround('backup_profile', 4, settingSelect('backup_profile', array_combine(BACKUP_PROFILES, array_map(static fn(string $p): string => sanitize(backupProfileLabel($p)), BACKUP_PROFILES))), label: 'backups_profile_label', hint: 'backups_profile_hint') ?>
        <div class="col-md-8" data-setting="backup_items" id="backup-items-cell">
            <div class="form-label"><?= _h('settings.backups_custom_label') ?> <small class="settings-hint"><?= _h('settings.backups_custom_label_sub') ?></small></div>
            <div class="bk-item-grid">
                <?php $bkItemBox = static function (string $it) use ($bkItemsSel): void { ?>
                <div class="form-check">
                    <input class="form-check-input bk-item-check" type="checkbox" id="bk-set-<?= sanitize($it) ?>" value="<?= sanitize($it) ?>" <?= in_array($it, $bkItemsSel, true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="bk-set-<?= sanitize($it) ?>"><code><?= sanitize($it) ?></code></label>
                </div>
                <?php };
                array_map($bkItemBox, backupTrackerItems()); ?>
            </div>
            <label class="form-label mt-2 mb-1" for="bk-items-own"><?= _h('settings.backups_custom_others') ?></label>
            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="bk-items-own" value="<?= sanitize(implode(', ', array_diff($bkItemsSel, backupTrackerItems()))) ?>" autocomplete="off" spellcheck="false" aria-describedby="bk-items-own-hint">
            <small class="settings-hint d-block" id="bk-items-own-hint"><?= __('settings.backups_custom_others_hint', ['cmd' => 'sudo ' . sanitize(backupScriptPath($cfg) ?: '/usr/local/sbin/Backup-serwera.sh') . ' --list']) ?></small>
            <div class="wl-small text-warning d-hidden" id="bk-items-bad" role="status"></div>
            <div class="wl-small text-warning d-hidden" id="backup-items-empty"><?= _h('settings.backups_custom_empty') ?></div>
            <input type="hidden" name="backup_items" id="backup-items-json" value="<?= sanitize($bkItems) ?>">
            <small class="settings-hint"><?= __('settings.backups_custom_hint') ?></small>
        </div>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-backups-when"><?= _h('settings.backups_when_heading') ?></h3>
    <div class="row g-3">
        <div class="col-12" data-setting="backup_schedule" data-basic>
            <div class="form-label" id="bk-days-label"><?= _h('settings.backups_auto_label') ?></div>
            <div class="bk-sched-row" role="group" aria-labelledby="bk-days-label">
                <?php foreach (BACKUP_DAYS as $i => $d): ?>
                <div class="form-check form-check-inline">
                    <input class="form-check-input bk-day-check" type="checkbox" id="bk-day-<?= $d ?>" value="<?= $d ?>" <?= in_array($d, $bkDays, true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="bk-day-<?= $d ?>"><?= _h('common.dow_' . ($i + 1)) ?></label>
                </div>
                <?php endforeach; ?>
                <span class="bk-sched-at"><?= _h('settings.backups_sched_at') ?></span>
                <input type="time" class="form-control form-control-sm bg-dark text-light border-secondary bk-sched-time" id="bk-sched-time" value="<?= sanitize($bkTime) ?>" step="60" aria-label="<?= _h('settings.backups_sched_time_aria') ?>">
            </div>
            <input type="hidden" name="backup_schedule" id="backup-schedule-json" value="<?= sanitize((string)($cfg['backup_schedule'] ?? '')) ?>">
            <small class="settings-hint">
                <?= _h('settings.backups_sched_hint') ?>
                <span id="bk-sched-summary" class="d-block mt-1"><?= sanitize(backupScheduleDescribe((string)($cfg['backup_schedule'] ?? ''), $bkTz)) ?></span>
            </small>
        </div>
        <?php $bkNext = backupEnabled($cfg) ? backupScheduleNext((string)($cfg['backup_schedule'] ?? ''), $bkTz) : null; ?>
        <?= settingZone('backup_schedule_tz', 4, _h('settings.backups_tz_site', ['zone' => siteTimezone($cfg)]), label: 'schedule_tz', after: $bkNext !== null ? settingHint(_h('settings.backups_next', ['at' => timeWithZone($bkNext, $cfg)])) : '') ?>
        <?= settingNumber('backup_nice', 4, label: 'backups_nice_label', unit: 'backups_nice_label_sub', hint: 'backups_nice_hint') ?>
        <?= settingNumber('backup_trial_days', label: 'backups_trial', hint: 'backups_trial_hint') ?>
        <?= settingSwitch('backup_verify_after', 4, on: 'backups_verify_yes', off: 'no', label: 'backups_verify_label', hint: 'backups_verify_hint') ?>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-backups-keep"><?= _h('settings.backups_keep_heading') ?></h3>
    <div class="row g-3">
        <?= settingNumber('backup_keep_full', label: 'backups_keep_full_label', unit: 'backups_keep_label_sub', hint: 'backups_keep_full_hint') ?>
        <?= settingNumber('backup_keep', label: 'backups_keep_label', unit: 'backups_keep_label_sub', hint: 'backups_keep_hint') ?>
        <?= settingNumber('backup_keep_days', label: 'backups_keep_days_label', unit: 'backups_keep_days_label_sub') ?>
        <?= settingNumber('backup_max_size_gb', label: 'backups_max_gb_label', unit: 'backups_max_gb_label_sub', hint: 'backups_max_gb_hint') ?>
        <?= settingText('backup_gpg_recipient', 6, label: 'backups_gpg_label', unit: 'backups_gpg_label_sub', hint: 'backups_gpg_hint', placeholder: 'backup@example.org') ?>
        <?= settingSwitch('backup_notify', 6, label: 'backups_notify_label', hint: 'backups_notify_hint', vars: ['n' => BACKUP_RETRY_MAX]) ?>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-backups-tools"><?= _h('settings.backups_tools_heading') ?></h3>
    <div class="row g-3">
        <?= settingText('backup_cmd', 6, placeholder: __('settings.net_cmd_ph', ['cmd' => BACKUP_DEFAULT_CMD]), label: 'net_cmd_label', unit: 'backups_cmd_label_sub', hint: 'net_cmd_hint') ?>
        <?= settingText('backup_script_path', 6, label: 'backups_script_label', unit: 'backups_script_label_sub', hint: 'backups_script_hint', placeholder: BACKUP_DEFAULT_SCRIPT) ?>
        <div class="col-12">
            <div class="form-label"><?= _h('settings.net_install_once') ?></div>
            <pre class="settings-code mb-0"><code>sudo install -m 0755 tools/opentracker/tracker-backup.sh /usr/local/sbin/
echo '<?= sanitize(webAccount()) ?> ALL=(root) NOPASSWD: /usr/local/sbin/tracker-backup.sh' \
  | sudo tee /etc/sudoers.d/tracker-backup
sudo chmod 440 /etc/sudoers.d/tracker-backup
sudo install -d -m 0700 <?= sanitize(backupDir($cfg)) ?></code></pre>
        </div>
    </div>
</div>

<div class="settings-section" id="section-public-pages" data-group="maintenance" data-title="<?= _h('settings.pages_heading') ?>">
    <h2 class="h5"><?= _h('settings.pages_heading') ?></h2>
    <div class="row g-3">
        <?= settingNumber('auto_archive_days', 4, label: 'pages_archive_reports', unit: 'pages_zero_disabled', hint: 'pages_archive_reports_hint') ?>
        <?= settingNumber('auto_archive_appeal_days', 4, label: 'pages_archive_appeals', unit: 'pages_zero_disabled', hint: 'pages_archive_appeals_hint') ?>
        <?= settingNumber('archives_retention_days', 4, label: 'pages_archive_people', unit: 'pages_email_log_sub', hint: 'pages_archive_people_hint') ?>
        <?= settingNumber('sent_emails_retention_days', 4, label: 'pages_email_log', unit: 'pages_email_log_zero', hint: 'pages_email_log_hint') ?>
    </div>
</div>

<div class="settings-section" id="section-health" data-group="maintenance" data-title="<?= _h('settings.health_heading') ?>">
    <h2 class="h5"><i class="bi bi-activity"></i> <?= _h('settings.health_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.health_intro') ?></small>
    <div class="row g-3">
        <?php $healthTok = trim((string)($cfg['health_token'] ?? '')); ?>
        <div class="col-md-6" data-setting="health_token">
            <label for="set-health_token" class="form-label"><?= _h('settings.health_token') ?></label>
            <div class="input-group">
                <span class="pw-field"><input id="set-health_token" type="password" class="form-control bg-dark text-light border-secondary" name="health_token" data-secret="1"
                       value="" minlength="<?= HEALTH_TOKEN_MIN ?>" maxlength="128" autocomplete="new-password"
                       placeholder="<?= _h($healthTok !== '' ? 'settings.secret_set' : 'settings.health_token_ph') ?>"><?= passwordEye() ?></span>
                <button class="btn btn-outline-info" type="button" data-generate="set-health_token" data-generate-note="health-new-note"><i class="bi bi-key" aria-hidden="true"></i> <?= _h('settings.hmac_generate') ?></button>
            </div>
            <div class="mt-1" id="health-new-note" role="status" hidden>
                <small class="settings-hint text-warning"><?= _h('settings.health_token_copy_note') ?></small>
                <button type="button" class="btn btn-sm btn-link p-0" id="health-token-copy"><?= _h('settings.health_token_copy') ?></button>
            </div>
            <div class="form-check mt-1"<?= $healthTok === '' ? ' hidden' : '' ?> id="health-token-off">
                <input class="form-check-input" type="checkbox" value="1" id="health-token-clear">
                <label class="form-check-label small" for="health-token-clear"><?= _h('settings.health_token_clear') ?></label>
            </div>
            <small class="settings-hint"><?= __('settings.health_token_hint') ?></small>
        </div>
        <?php $healthUrl = rtrim((string)($cfg['site_url'] ?? ''), '/') . '/?action=health'; $healthAsked = healthSeen(); ?>
        <div class="col-md-6">
            <?php foreach (['url' => $healthUrl, 'header' => 'X-Health-Token: ' . __('settings.health_token_in_url')] as $what => $text): ?>
            <label for="health-<?= $what ?>" class="form-label<?= $what === 'header' ? ' mt-2' : '' ?>"><?= _h('settings.health_' . $what) ?></label>
            <div class="input-group">
                <input id="health-<?= $what ?>" type="text" class="form-control bg-dark text-light border-secondary" readonly value="<?= sanitize($text) ?>">
                <button class="btn btn-outline-info" type="button" data-copy-field="health-<?= $what ?>"><i class="bi bi-clipboard" aria-hidden="true"></i> <?= _h('settings.health_token_copy') ?></button>
            </div>
            <?php endforeach; ?>
            <?php if ($healthTok !== ''): ?>
            <small class="d-block mt-2 settings-hint<?= $healthAsked['at'] === 0 || time() - $healthAsked['at'] > 3600 ? ' text-warning' : '' ?>">
                <?= $healthAsked['at'] === 0 ? _h('settings.health_never_asked') : _h('settings.health_asked', ['at' => timeWithZone($healthAsked['at'], $cfg), 'told' => __('settings.health_told_' . $healthAsked['told'])]) ?></small>
            <?php endif; ?>
        </div>
        <div class="col-12">
            <ol class="settings-hint settings-steps mb-0">
                <?php foreach (['step_account', 'step_check', 'step_try'] as $step): ?><li><?= __('settings.health_' . $step) ?></li><?php endforeach; ?>
            </ol>
            <small class="settings-hint d-block mt-2"><?= __('settings.health_no_header', ['url' => sanitize($healthUrl . '&token=' . __('settings.health_token_in_url'))]) ?></small>
        </div>
    </div>
</div>

<div class="settings-section" id="section-audit" data-group="maintenance" data-title="<?= _h('settings.audit_title') ?>">
    <h2 class="h5"><?= _h('settings.audit_title') ?></h2>
    <p class="settings-hint mb-2"><?= _h('settings.audit_intro') ?></p>
    <div class="row g-3">
        <?= settingSwitch('audit_enabled', 4, on: 'audit_opt_record', off: 'audit_opt_no_record', label: 'audit_recording', hint: 'audit_recording_hint') ?>
        <?= settingNumber('audit_keep_days', 4) ?>
    </div>
</div>
