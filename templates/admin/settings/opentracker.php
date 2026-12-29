<div class="settings-section" id="section-service" data-group="opentracker" data-title="<?= _h('settings.ot_title') ?>">
    <h2 class="h5"><?= _h('settings.ot_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.ot_intro') ?></small>
    <div class="row g-3">
        <?= settingText('opentracker_service_name', 6, attr: ['pattern' => '[A-Za-z0-9._@\\-]+'], placeholder: 'opentracker', label: 'ot_service_name', unit: 'ot_service_name_note', hint: 'ot_service_name_hint') ?>
        <?= settingSwitch('opentracker_restart_use_sudo', on: 'ot_sudo_yes', off: 'ot_sudo_no', label: 'ot_sudo', hint: 'ot_sudo_hint') ?>
        <?= settingSwitch('opentracker_auto_reload', on: 'ot_auto_reload_yes', off: 'ot_auto_reload_no', label: 'ot_auto_reload', hint: 'ot_auto_reload_hint') ?>
    </div>
    <?php $pingNow = trackerPingState(); [$pingHost, $pingPort] = trackerPingAddress(['tracker_ping_address' => ''] + $cfg); ?>
    <div class="row g-3 mt-1">
        <?= settingSwitch('tracker_ping_enabled', label: 'ping_enabled', hint: 'ping_enabled_hint', vars: ['n' => PING_MISSES]) ?>
        <?= settingText('tracker_ping_address', 3, placeholder: $pingHost . ':' . $pingPort, label: 'ping_address', hint: 'ping_address_hint') ?>
        <?php if (trackerPingEnabled($cfg) && $pingNow['at'] > 0): ?>
        <div class="col-md-6 d-flex align-items-center">
            <span class="settings-hint<?= $pingNow['ok'] ? '' : ' text-warning' ?>"><i class="bi <?= $pingNow['ok'] ? 'bi-check-circle text-success' : 'bi-exclamation-triangle' ?>" aria-hidden="true"></i>
                <?= $pingNow['ok'] ? _h('settings.ping_ok', ['where' => $pingNow['where'], 'ms' => number_format((float)$pingNow['ms'], 1, langCurrent() === 'en' ? '.' : ',', ''), 'at' => timeWithZone($pingNow['at'], $cfg)])
                    : _h($pingNow['answered_at'] === null ? 'settings.ping_never' : 'settings.ping_miss', ['where' => $pingNow['where'], 'at' => timeWithZone($pingNow['at'], $cfg)]) . ' ' . _h('api.ping.error_' . $pingNow['error']) ?></span>
        </div>
        <?php endif; ?>
    </div>
    <div class="row g-3 mt-1">
        <div class="col-12">
            <div class="form-label d-block"><?= _h('settings.ot_perm_test') ?></div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-outline-info btn-sm" id="btn-test-restart"><i class="bi bi-shield-check"></i> <?= _h('settings.ot_perm_test_restart') ?></button>
                <button type="button" class="btn btn-outline-info btn-sm" id="btn-test-reload"><i class="bi bi-shield-check"></i> <?= _h('settings.ot_perm_test_reload') ?></button>
            </div>
            <small class="settings-hint d-block mt-1"><?= __('settings.ot_perm_test_hint') ?></small>
            <div id="tracker-perm-result" class="mt-1 blacklist-result"></div>
        </div>
    </div>
    <div class="row g-3 mt-1">
        <div class="col-12"><small class="text-info"><?= _h('settings.ot_thresholds') ?></small></div>
        <?= settingNumber('tracker_blacklist_warn_count', label: 'ot_bl_warn', hint: 'ot_bl_warn_hint') ?>
        <?= settingNumber('tracker_blacklist_danger_count', label: 'ot_bl_danger', hint: 'ot_bl_danger_hint') ?>
        <?= settingNumber('tracker_uptime_warn_days', label: 'ot_uptime_warn', hint: 'ot_uptime_warn_hint') ?>
        <?= settingNumber('tracker_uptime_danger_days', label: 'ot_uptime_danger', hint: 'ot_uptime_danger_hint') ?>
    </div>
</div>

<div class="settings-section" id="section-livesync" data-group="opentracker" data-title="<?= _h('settings.livesync_title') ?>">
    <h2 class="h5"><i class="bi bi-diagram-3"></i> <?= _h('settings.livesync_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.livesync_intro_p1') ?>
    <br><br><?= __('settings.livesync_intro_p2') ?></small>
    <div class="row g-3">
        <?= settingText('livesync_cmd', 6, placeholder: __('settings.livesync_cmd_ph'), label: 'cluster_cmd', hint: 'cluster_cmd_hint') ?>
        <?= settingSwitch('livesync_enabled', label: 'opt_enabled', hint: 'livesync_card_hint', vars: ['url' => $baseUrl . '?action=admin-traffic#livesync-card']) ?>
        <?= settingNumber('livesync_port') ?>
        <?= settingText('livesync_bind_ip', 3, placeholder: __('settings.livesync_bind_ip_ph')) ?>
        <?= settingText('livesync_peer_ip', 3, placeholder: __('settings.livesync_peer_ip_ph')) ?>
        <?= settingText('livesync_group', 3, placeholder: LIVESYNC_GROUP) ?>
    </div>
    <div class="settings-test mt-3">
        <button type="button" class="btn btn-sm btn-outline-info settings-test-btn" data-test="admin/livesync_test" data-ok-text="<?= _h('settings.livesync_test_ok') ?>"><i class="bi bi-diagram-3"></i> <?= _h('js.settings.test') ?></button>
        <div class="settings-test-out"></div>
    </div>
</div>

<div class="settings-section" id="section-ot-perf" data-group="opentracker" data-title="<?= _h('settings.ot_perf_title') ?>">
    <h2 class="h5"><?= _h('settings.ot_perf_title') ?></h2>
    <p class="settings-hint mb-2">
        <?= __('settings.ot_perf_intro', ['url' => $baseUrl . '?action=admin-traffic#ot-card']) ?>
    </p>
    <div class="row g-3">
        <?= settingAround('ot_perf_cmd', 6, '<div class="input-group">' . settingInput('ot_perf_cmd', 'text', ['maxlength' => 255, 'placeholder' => __('settings.ot_perf_cmd_ph')])
            . '<button class="btn btn-outline-info" type="button" id="btn-ot-test"><i class="bi bi-clipboard-check"></i> ' . _h('js.settings.test') . '</button></div>',
            label: 'cluster_cmd', after: '<div id="ot-test-result" class="mt-2"></div>') ?>
        <?= settingNumber('ot_nice') ?>
        <?= settingNumber('ot_cpu_weight') ?>
        <?= settingText('ot_cpu_affinity', 3, placeholder: __('settings.ot_cpu_affinity_ph')) ?>
        <?= settingNumber('ot_limit_nofile', label: 'ot_nofile', hint: 'ot_nofile_hint') ?>
        <?= settingNumber('ot_udp_workers', placeholder: __('settings.ot_udp_workers_ph')) ?>
    </div>
</div>

<div class="settings-section" id="section-cluster" data-group="opentracker" data-title="<?= _h('settings.cluster_title') ?>">
    <h2 class="h5"><?= _h('settings.cluster_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.cluster_intro', ['url' => $baseUrl . '?action=admin-traffic#ot-card']) ?></small>
    <div class="row g-3">
        <?= settingText('ot_cluster_cmd', 6, placeholder: __('settings.cluster_cmd_ph'), label: 'cluster_cmd', hint: 'cluster_cmd_hint') ?>
        <?= settingSwitch('ot_cluster_enabled', label: 'opt_enabled') ?>
        <?= settingNumber('ot_cluster_port_base', placeholder: __('settings.ot_cluster_port_base_ph')) ?>
    </div>
    <div class="mt-3">
        <button type="button" class="settings-test-btn btn btn-sm btn-outline-info" data-test="admin/ot_cluster_test" data-ok-text="<?= _h('settings.js_cluster_test_ok') ?>"><i class="bi bi-plug"></i> <?= _h('js.settings.test') ?></button>
        <small class="settings-hint d-block mt-2"><?= __('settings.ot_cluster_test_hint') ?></small>
    </div>
</div>
