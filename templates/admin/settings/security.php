<?php $captchaProviderSel = captchaProvider($cfg); ?>
<div class="settings-section" id="section-captcha" data-group="security" data-title="<?= _h('settings.captcha_heading') ?>">
    <h2 class="h5"><?= _h('settings.captcha_heading') ?></h2>
    <p class="settings-hint mb-2"><?= _h('settings.captcha_intro') ?></p>
    <div class="row g-3">
        <?= settingSwitch('recaptcha_enabled', 4, label: 'captcha_enable') ?>
        <?= settingChoice('captcha_provider', 4, ['recaptcha' => 'captcha_provider_recaptcha', 'recaptcha_v3' => 'captcha_provider_recaptcha_v3', 'turnstile' => 'Cloudflare Turnstile', 'hcaptcha' => 'captcha_provider_hcaptcha']) ?>
        <div class="col-md-4 d-flex align-items-end">
            <div class="settings-hint" id="captcha-state" role="status" data-proven="<?= captchaProven($cfg) ? sanitize(captchaProvider($cfg)) : '' ?>"></div>
        </div>
        <?= settingText('recaptcha_site_key', 6, label: 'captcha_recaptcha_site_key', hint: false, block: ' data-captcha-provider="recaptcha"') ?>
        <?= settingSecret('recaptcha_secret', 6, label: 'captcha_recaptcha_secret', block: ' data-captcha-provider="recaptcha"') ?>
        <?= settingText('recaptcha_v3_site_key', 4, label: 'captcha_recaptcha_v3_site_key', hint: false, block: ' data-captcha-provider="recaptcha_v3"') ?>
        <?= settingSecret('recaptcha_v3_secret', 4, label: 'captcha_recaptcha_v3_secret', block: ' data-captcha-provider="recaptcha_v3"') ?>
        <?= settingNumber('recaptcha_v3_min_score', 4, label: 'captcha_recaptcha_v3_min_score', hint: 'captcha_recaptcha_v3_score_hint', step: 0.1, block: ' data-captcha-provider="recaptcha_v3"') ?>
        <?= settingText('turnstile_site_key', 6, label: 'captcha_turnstile_site_key', hint: false, placeholder: '0x4AAAAAAA...', block: ' data-captcha-provider="turnstile"') ?>
        <?= settingSecret('turnstile_secret', 6, label: 'captcha_turnstile_secret', block: ' data-captcha-provider="turnstile"') ?>
        <?= settingText('hcaptcha_site_key', 6, label: 'captcha_hcaptcha_site_key', hint: false, placeholder: '00000000-0000-0000-0000-000000000000', block: ' data-captcha-provider="hcaptcha"') ?>
        <?= settingSecret('hcaptcha_secret', 6, label: 'captcha_hcaptcha_secret', block: ' data-captcha-provider="hcaptcha"') ?>
        <?= settingSwitch('recaptcha_on_report', 4, label: 'captcha_on_report') ?>
        <?= settingSwitch('recaptcha_on_login', 4, label: 'captcha_on_login') ?>
        <?= settingSwitch('recaptcha_on_status', 4, label: 'captcha_on_status') ?>
        <?= settingSwitch('recaptcha_on_appeal', 4, label: 'captcha_on_appeal') ?>
        <?= settingSwitch('recaptcha_on_block_check', 4, label: 'captcha_on_block_check') ?>
    </div>
</div>

<div class="settings-section" id="section-captcha-smart" data-group="security" data-title="<?= _h('settings.captcha_smart_heading') ?>">
    <h2 class="h5"><?= _h('settings.captcha_smart_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= _h('settings.captcha_smart_intro') ?></small>
    <div class="row g-3">
        <?= settingNumber('captcha_threshold', 4, label: 'captcha_smart_threshold', hint: 'captcha_smart_threshold_hint') ?>
        <?= settingNumber('captcha_grace_minutes', 4, label: 'captcha_smart_grace', hint: 'captcha_smart_grace_hint') ?>
    </div>
    <div class="row g-3 mt-1">
        <div class="col-12"><small class="text-info"><?= _h('settings.captcha_smart_points_title') ?></small></div>
        <?= settingNumber('captcha_pts_report', 2, label: 'captcha_smart_pts_report') ?>
        <?= settingNumber('captcha_pts_status', 2, label: 'captcha_smart_pts_status') ?>
        <?= settingNumber('captcha_pts_block_check', 2, label: 'captcha_smart_pts_block_check') ?>
        <?= settingNumber('captcha_pts_appeal', 2, label: 'captcha_smart_pts_appeal') ?>
    </div>
</div>

<?php
$asOn = antispamOn($cfg);
$asLabels = ['shout' => 'settings.antispam_ctx_shout', 'message' => 'settings.antispam_ctx_message',
             'comment' => 'settings.antispam_ctx_comment', 'description' => 'settings.antispam_ctx_description',
             'report' => 'settings.antispam_ctx_report', 'list' => 'settings.antispam_ctx_list',
             'bio' => 'settings.antispam_ctx_bio', 'emote' => 'settings.antispam_ctx_emote', 'vote' => 'settings.antispam_ctx_vote'];
$asPmMember = antispamPmLimits($cfg, false);
$asPmNew = antispamPmLimits($cfg, true);
?>
<div class="settings-section" id="section-antispam" data-group="security" data-title="<?= _h('settings.antispam_heading') ?>">
    <h2 class="h5"><?= _h('settings.antispam_heading') ?></h2>
    <p class="settings-hint mb-2"><?= __('settings.antispam_intro') ?></p>
    <?php if (!antispamCaptchaAvailable($cfg)): ?>
    <p class="alert alert-warning py-2 small mb-3" id="antispam-no-captcha"><?= __('settings.antispam_no_captcha', ['url' => '#section-captcha']) ?></p>
    <?php endif; ?>
    <div class="row g-3">
        <?= settingSwitch('antispam_enabled', vars: ['url' => '#section-shout']) ?>
        <?= settingNumber('antispam_captcha_after') ?>
        <?= settingSwitch('antispam_guest_captcha') ?>
        <?= settingSwitch('antispam_staff_exempt') ?>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-antispam-ladders"><i class="bi bi-bar-chart-steps"></i> <?= _h('settings.antispam_ladders_heading') ?> <small class="settings-hint fw-normal"><?= _h('settings.antispam_ladders_sub') ?></small></h3>
    <div class="antispam-ladders">
        <div class="row g-2 d-none d-md-flex antispam-ladder-head" aria-hidden="true">
            <div class="col-md-4"><?= _h('settings.antispam_col_where') ?></div>
            <div class="col-md-2"><?= _h('settings.antispam_col_burst') ?></div>
            <div class="col-md-4"><?= _h('settings.antispam_col_steps') ?></div>
            <div class="col-md-2"><?= _h('settings.antispam_col_reset') ?></div>
        </div>
        <?php foreach ($asLabels as $c => $said): ?>
        <div class="row g-2 align-items-center antispam-ladder" data-ctx="<?= $c ?>">
            <div class="col-12 col-md-4"><span class="antispam-ladder-name"><?= _h($said) ?></span><?= settingHint(__($said . '_hint'), 'd-block') ?></div>
            <?php foreach (['burst' => 'col-4 col-md-2', 'steps' => 'col-8 col-md-4', 'reset' => 'col-12 col-md-2'] as $part => $width):
                $key = 'antispam_' . $c . '_' . $part;
                $words = __('settings.antispam_col_' . $part);
                $attr = $part === 'steps' ? ['inputmode' => 'numeric', 'maxlength' => settingLength($key), 'autocomplete' => 'off'] : array_combine(['min', 'max'], settingLimits($key)); ?>
            <div class="<?= $width ?>"<?= settingBasic($key) ?>><label for="set-<?= $key ?>" class="form-label d-md-none small"><?= sanitize($words) ?></label><?=
                settingInput($key, $part === 'steps' ? 'text' : 'number', $attr + ['aria-label' => __($said) . ' — ' . $words], ' form-control-sm') ?></div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-antispam-new"><i class="bi bi-person-plus"></i> <?= _h('settings.antispam_new_heading') ?> <small class="settings-hint fw-normal"><?= _h('settings.antispam_new_sub') ?></small></h3>
    <div class="row g-3">
        <?= settingNumber('antispam_new_days', 4) ?>
        <?= settingNumber('antispam_new_factor', 4) ?>
        <?= settingSwitch('antispam_new_links', 4) ?>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-antispam-pm"><i class="bi bi-envelope"></i> <?= _h('settings.antispam_pm_heading') ?> <small class="settings-hint fw-normal"><?= __('settings.antispam_pm_sub', ['url' => '#section-people']) ?></small></h3>
    <div class="row g-3">
        <?= settingNumber('antispam_pm_new_hour', 'col-6 col-md-2') ?>
        <?= settingNumber('antispam_pm_new_day', 'col-6 col-md-2') ?>
        <?= settingNumber('antispam_pm_new_hour_new', 'col-6 col-md-2') ?>
        <?= settingNumber('antispam_pm_new_day_new', 'col-6 col-md-2') ?>
        <?= settingNumber('antispam_pm_spread', 'col-12 col-md-4') ?>
        <div class="col-12"><small class="settings-hint"><?= _h('settings.antispam_pm_limits_hint') ?></small></div>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-antispam-dup"><i class="bi bi-files"></i> <?= _h('settings.antispam_dup_heading') ?></h3>
    <div class="row g-3">
        <?= settingNumber('antispam_dup_seconds', 4) ?>
        <div class="col-md-8"><small class="settings-hint d-block mt-md-4"><?= _h('settings.antispam_dup_hint', ['short' => ANTISPAM_DUP_MIN_PROSE, 'room' => ANTISPAM_DUP_MIN_CHARS]) ?></small></div>
    </div>
</div>

<div class="settings-section" id="section-limits" data-group="security" data-title="<?= _h('settings.limits_title') ?>">
    <h2 class="h5"><?= _h('settings.limits_title') ?></h2>
    <div class="row g-3">
        <?= settingNumber('rate_limit', 4, label: 'limits_rate_limit') ?>
        <?= settingNumber('report_batch_max', 4) ?>
        <?= settingNumber('rate_limit_report_torrents', 4) ?>
        <?= settingNumber('rate_limit_status', 4, label: 'limits_rate_limit_status', unit: 'limits_zero_off') ?>
        <?= settingNumber('rate_limit_block_check', 4, label: 'limits_rate_limit_block_check', unit: 'limits_zero_off') ?>
        <?= settingNumber('rate_limit_appeal', 4, label: 'limits_rate_limit_appeal', unit: 'limits_zero_off') ?>
        <?= settingNumber('rate_limit_captcha', 4, label: 'limits_rate_limit_captcha', unit: 'limits_zero_off', hint: 'limits_rate_limit_captcha_hint') ?>
        <?= settingNumber('items_per_page', 4, label: 'limits_items_per_page') ?>
        <?= settingNumber('admin_near_pages', 4, label: 'limits_admin_near_pages', hint: 'limits_admin_near_pages_hint') ?>
        <?= settingNumber('max_message_length', 4, label: 'limits_max_message_length') ?>
        <?= settingNumber('max_appeal_message_length', 4, label: 'limits_max_appeal_message_length') ?>
        <?= settingNumber('max_magnet_link_length', 4, label: 'limits_max_magnet_link_length', unit: 'limits_zero_unlimited') ?>
    </div>
</div>

<div class="settings-section" id="section-admin-access" data-group="security" data-title="<?= _h('settings.admin_access_title') ?>">
    <h2 class="h5"><?= _h('settings.admin_access_title') ?></h2>
    <?php $adminPathNow = adminLoginPath($cfg); $adminHiddenNow = adminHiddenBehavior($cfg); ?>
    <div class="row g-3">
        <?= settingAround('admin_login_path', 6, '<div class="input-group"><span class="input-group-text bg-dark text-secondary border-secondary">?action=</span>'
            . settingInput('admin_login_path', 'text', ['maxlength' => 64, 'pattern' => '[A-Za-z0-9_\-]+', 'placeholder' => 'admin']) . '</div>', label: 'admin_access_login_path', hint: 'admin_access_login_path_hint') ?>
        <?= settingChoice('admin_hidden_behavior', 6, ['home' => 'admin_access_hidden_home', 'login' => 'admin_access_hidden_login', '404' => 'admin_access_hidden_404'], label: 'admin_access_hidden_behavior', hint: 'admin_access_hidden_behavior_hint') ?>
        <?= settingNumber('admin_session_idle_minutes', label: 'admin_access_session_idle', unit: 'limits_zero_off', hint: 'admin_access_session_idle_hint') ?>
        <?= settingNumber('admin_session_absolute_hours', label: 'admin_access_session_absolute', unit: 'limits_zero_off', hint: 'admin_access_session_absolute_hint') ?>
        <?= settingNumber('login_lockout_attempts', label: 'admin_access_lockout_attempts') ?>
        <?= settingNumber('login_lockout_minutes', label: 'admin_access_lockout_minutes') ?>
        <?= settingNumber('admin_reauth_max_attempts', label: 'admin_access_reauth_max_attempts', hint: 'admin_access_reauth_max_attempts_hint') ?>
        <?= settingChoice('panel_place_mail', 6, settingWordsFor('panel_place_mail'), vars: ['days' => PANEL_PLACE_DAYS],
            after: '<div class="mt-2"><button type="button" class="btn btn-sm btn-outline-info" data-panel-sessions><i class="bi bi-display"></i> ' . _h('a.head.sessions') . '</button></div>') ?>
        <?= settingText('trusted_proxy_ips', 6, placeholder: __('settings.admin_access_trusted_proxy_ips_ph'), label: 'admin_access_trusted_proxy_ips', unit: 'admin_access_trusted_proxy_ips_note', hint: 'admin_access_trusted_proxy_ips_hint') ?>
        <?= settingText('client_ip_header', 6, placeholder: __('settings.admin_access_client_ip_header_ph'), label: 'admin_access_client_ip_header', unit: 'admin_access_client_ip_header_note', hint: 'admin_access_client_ip_header_hint') ?>
    </div>
</div>

<div class="settings-section" id="section-transport" data-group="security" data-title="<?= _h('settings.transport_title') ?>">
    <h2 class="h5"><?= _h('settings.transport_title') ?></h2>
    <?php
    $trSignal   = requestHttpsSignal($cfg);
    $trIsHttps  = $trSignal !== 'none';
    $trMode     = cookieSecureMode($cfg);
    $trDropped  = trustedProxyRejected($cfg);
    $trSiteHost = parse_url((string)($cfg['site_url'] ?? ''), PHP_URL_HOST);
    $trSiteTls  = stripos(trim((string)($cfg['site_url'] ?? '')), 'https://') === 0;
    $trAnnounce = trim((string)($cfg['announce_url_https'] ?? ''));
    $trAnnHost  = $trAnnounce !== '' ? parse_url($trAnnounce, PHP_URL_HOST) : null;
    $trAnnClash = $trAnnHost && $trSiteHost && strcasecmp((string)$trAnnHost, (string)$trSiteHost) === 0
                  && stripos($trAnnounce, 'http://') === 0;
    $trSignalKey = 'settings.transport_diag_by_' . $trSignal;
    ?>
    <p class="settings-hint mb-2"><?= __('settings.transport_intro') ?></p>
    <div class="alert <?= $trIsHttps ? 'alert-secondary' : 'alert-warning' ?> py-2 px-3">
        <div><strong><?= _h('settings.transport_diag_label') ?></strong>
            <?= $trIsHttps ? _h('settings.transport_diag_https') : _h('settings.transport_diag_http') ?>
            <span class="text-secondary">(<?= _h($trSignalKey) ?>)</span>
        </div>
        <div class="settings-hint"><?= _h('settings.transport_diag_remote') ?>
            <code><?= sanitize((string)($_SERVER['REMOTE_ADDR'] ?? '')) ?></code></div>
        <?php if (!$trIsHttps && $trSiteTls): ?>
            <div class="mt-2"><?= __('settings.transport_warn_no_tls') . settingMore(__('settings.transport_warn_no_tls_more')) ?></div>
        <?php endif; ?>
        <?php if ($trDropped): ?>
            <div class="mt-2"><?= __('settings.transport_warn_proxy_dropped', ['entries' => sanitize(implode(', ', $trDropped))]) ?></div>
        <?php endif; ?>
    </div>
    <div class="row g-3">
        <?= settingChoice('cookie_secure_mode', 6, ['auto' => 'transport_cookie_secure_auto', 'always' => 'transport_cookie_secure_always', 'never' => 'transport_cookie_secure_never'], label: 'transport_cookie_secure', hint: false,
            after: settingHint(__('settings.transport_cookie_secure_hint') . settingMore(__('settings.transport_cookie_secure_more')))) ?>
        <?= settingText('client_proto_header', 6, placeholder: 'X-Forwarded-Proto', label: 'transport_proto_header', unit: 'transport_proto_header_note', hint: 'transport_proto_header_hint') ?>
        <?php if ($trAnnClash): ?>
        <div class="col-12">
            <div class="alert alert-warning py-2 px-3 mb-0"><?= __('settings.transport_hsts_warn_announce', ['host' => sanitize((string)$trSiteHost)]) ?></div>
        </div>
        <?php endif; ?>
        <?= settingSwitch('hsts_enabled', 6, label: 'transport_hsts', hint: 'transport_hsts_hint') ?>
        <?= settingNumber('hsts_max_age', 6, label: 'transport_hsts_max_age', hint: 'transport_hsts_max_age_hint') ?>
        <?= settingSwitch('hsts_include_subdomains', 6, label: 'transport_hsts_subdomains', hint: 'transport_hsts_subdomains_hint') ?>
        <?= settingSwitch('hsts_preload', 6, label: 'transport_hsts_preload', hint: 'transport_hsts_preload_hint') ?>
    </div>
</div>

<div class="settings-section" id="section-csp" data-group="security" data-title="<?= _h('settings.csp_title') ?>">
    <h2 class="h5"><?= _h('settings.csp_title') ?></h2>
    <?php
    $cspModeNow  = cspMode($cfg);
    $cspBadHosts = cspExtraHostsRejected($cfg);
    ?>
    <p class="settings-hint mb-2"><?= __('settings.csp_intro') ?></p>
    <div class="alert <?= $cspModeNow === 'enforce' ? 'alert-success' : 'alert-secondary' ?> py-2 px-3">
        <div><?= __('settings.csp_now_' . $cspModeNow) ?></div>
        <details class="mt-1">
            <summary><?= _h('settings.csp_diag_label') ?></summary>
            <?php foreach (['public' => 'settings.csp_diag_public', 'panel' => 'settings.csp_diag_panel'] as $cspScope => $cspWhere): ?>
                <div class="settings-hint mt-2"><?= _h($cspWhere) ?></div>
                <?php foreach (cspHeaders($cfg, $cspScope) as $cspName => $cspText): ?>
                    <div class="mb-1"><code class="small text-break"><?= sanitize($cspName . ': ' . cspMaskNonce($cspText)) ?></code></div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </details>
        <?php if ($cspBadHosts): ?>
            <div class="mt-2"><?= __('settings.csp_warn_hosts_dropped', ['entries' => sanitize(implode(', ', $cspBadHosts))]) ?></div>
        <?php endif; ?>
    </div>
    <div class="row g-3">
        <?= settingChoice('csp_mode', 6, settingWordsFor('csp_mode'), hint: false, after: settingHint(__('settings.csp_mode_hint') . settingMore(__('settings.csp_mode_more')))) ?>
        <?= settingText('csp_extra_hosts', 6, placeholder: __('settings.csp_extra_hosts_ph')) ?>
        <?= settingSwitch('csp_report_enabled', 6) ?>
        <?= settingNumber('csp_report_keep_rows', 6) ?>
    </div>
    <div class="csp-reports-block" data-setting="csp_reports">
    <hr class="border-secondary my-3">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
        <strong><?= _h('settings.csp_reports_title') ?></strong>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="csp-reload"><?= _h('settings.csp_reports_refresh') ?></button>
        <button type="button" class="btn btn-sm btn-outline-danger" id="csp-clear"><?= _h('settings.csp_reports_clear') ?></button>
    </div>
    <small class="settings-hint d-block mb-2"><?= __('settings.csp_reports_hint') ?></small>
    <div id="csp-alert"></div>
    <div class="table-responsive">
        <table class="table table-dark table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th><?= _h('settings.csp_col_scope') ?></th>
                    <th><?= _h('settings.csp_col_directive') ?></th>
                    <th><?= _h('settings.csp_col_blocked') ?></th>
                    <th><?= _h('settings.csp_col_page') ?></th>
                    <th><?= _h('settings.csp_col_hits') ?></th>
                    <th><?= _h('settings.csp_col_last') ?></th>
                </tr>
            </thead>
            <tbody id="csp-reports-body"></tbody>
        </table>
    </div>
    </div>
</div>
