<div class="settings-section" id="section-mail" data-group="mail" data-title="<?= _h('settings.mail_heading') ?>">
    <h2 class="h5"><?= _h('settings.mail_heading') ?></h2>
    <div class="row g-3">
        <?= settingText('site_email', 6, type: 'email', label: 'mail_site_email', unit: 'mail_site_email_sub') ?>
        <?php
        $mfah = mailFromAllowedHosts($cfg);
        $mfCur = trim((string)($cfg['mail_from_email'] ?? ''));
        $mfLocal = ''; $mfDomain = $mfah[0] ?? '';
        if ($mfCur !== '' && str_contains($mfCur, '@')) {
            [$mfLocal, $mfDomain] = explode('@', $mfCur, 2);
            $mfDomain = strtolower($mfDomain);
        }
        $mfDomains = $mfah;
        if ($mfDomain !== '' && !in_array($mfDomain, $mfDomains, true)) array_unshift($mfDomains, $mfDomain);
        ?>
        <div class="col-md-6"<?= settingBasic('mail_from_email') ?>>
            <label for="<?= $mfDomains ? 'mail-from-local' : 'set-mail_from_email' ?>" class="form-label"><?= _h('settings.mail_from') ?> <small class="settings-hint"><?= _h('settings.mail_from_sub') ?></small></label>
            <?php if ($mfDomains): ?>
            <div class="input-group">
                <input type="text" class="form-control bg-dark text-light border-secondary" id="mail-from-local" value="<?= sanitize($mfLocal) ?>" placeholder="<?= _h('settings.mail_local_ph') ?>" maxlength="64" autocomplete="off" spellcheck="false">
                <span class="input-group-text bg-dark text-secondary border-secondary">@</span>
                <select class="form-select bg-dark text-light border-secondary" id="mail-from-domain" style="max-width:16rem;" aria-label="<?= _h('settings.mail_from_domain_aria') ?>">
                    <?php foreach ($mfDomains as $d): ?>
                    <option value="<?= sanitize($d) ?>" <?= $d === $mfDomain ? 'selected' : '' ?>><?= sanitize($d) ?><?= in_array($d, $mfah, true) ? '' : ' ' . _h('settings.mail_domain_not_allowed') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <input type="hidden" name="mail_from_email" id="mail-from-email" value="<?= sanitize($mfCur) ?>">
            <small class="settings-hint"><?= _h('settings.mail_from_hint') ?></small>
            <?php else: ?>
            <input id="set-mail_from_email" type="email" class="form-control bg-dark text-light border-secondary" name="mail_from_email" value="<?= sanitize($mfCur) ?>" placeholder="noreply@example.com">
            <small class="settings-hint"><?= __('settings.mail_from_hint_nodomain') ?></small>
            <?php endif; ?>
        </div>
        <?= settingSwitch('contact_visible', label: 'mail_show_contact') ?>
        <?= settingSwitch('contact_obfuscate', label: 'mail_obfuscate') ?>
        <?php $generate = static fn(string $key, string $note): string => '<button class="btn btn-outline-info" type="button" data-generate="set-' . $key . '" data-generate-note="' . $note . '"><i class="bi bi-key" aria-hidden="true"></i> ' . _h('settings.hmac_generate') . '</button>'; ?>
        <?= settingSecret('hmac_secret', 12, label: 'mail_hmac', hint: 'secret_hint', button: $generate('hmac_secret', 'hmac-new-note'), after: '<div class="mt-1" id="hmac-new-note" role="status" hidden>' . settingHint(_h('settings.hmac_generate_note'), 'text-warning') . '</div>') ?>
        <?= settingNumber('confirm_mail_daily_cap', 6, label: 'confirm_mail_cap', hint: 'confirm_mail_cap_hint', vars: ['n' => langNumber(confirmMailSentToday())]) ?>
        <?= settingSwitch('report_mail_opened', 6) ?>
    </div>
</div>

<div class="settings-section" id="section-bulkmail" data-group="mail" data-title="<?= _h('settings.bulk_mail_title') ?>">
    <h2 class="h5"><i class="bi bi-envelope-paper"></i> <?= _h('settings.bulk_mail_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= _h('settings.bulk_mail_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('bulk_mail_enabled', label: 'bulk_mail_label', hint: 'bulk_mail_hint', vars: ['url' => $baseUrl . '?action=admin-users', 'days' => BULK_STALE_DAYS]) ?>
        <?= settingNumber('bulk_mail_per_minute', vars: ['n' => $def['bulk_mail_per_minute']]) ?>
        <?= settingNumber('bulk_mail_max_attempts', label: 'bulk_mail_retries', hint: 'bulk_mail_retries_hint') ?>
        <?= settingNumber('bulk_mail_daily_cap') ?>
        <?= settingText('mail_sender_address', 6, attr: ['autocomplete' => 'off']) ?>
    </div>
</div>

<div class="settings-section" id="section-digest" data-group="mail" data-title="<?= _h('settings.digest_heading') ?>">
    <h2 class="h5"><i class="bi bi-envelope-paper"></i> <?= _h('settings.digest_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.digest_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('digest_enabled', on: 'digest_on', off: 'digest_off') ?>
        <?= settingText('digest_to', 3, type: 'email', placeholder: $cfg['site_email'] ?? 'ops@example.org') ?>
        <?= settingNumber('digest_hours') ?>
        <?= settingNumber('digest_min') ?>
    </div>
    <h3 class="settings-sub mt-4 h6"><?= _h('settings.state_heading') ?></h3>
    <small class="settings-hint d-block mb-3"><?= __('settings.state_intro', ['url' => sanitize($baseUrl) . '?action=admin-state']) ?></small>
    <div class="row g-3">
        <?= settingSwitch('state_alarm_mail', label: 'state_alarm', hint: 'state_alarm_hint') ?>
        <?= settingSwitch('state_mail', label: 'state_week', hint: 'state_week_hint') ?>
        <?= settingAround('state_mail_day', 3, settingSelect('state_mail_day', array_combine(range(1, 7), array_map(static fn(int $d): string => _h('settings.day_' . $d), range(1, 7)))), label: 'state_day') ?>
        <?= settingNumber('state_mail_hour', label: 'state_hour', hint: 'state_hour_hint', vars: ['tz' => siteTimezone($cfg)]) ?>
    </div>
</div>
