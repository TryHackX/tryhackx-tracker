<div class="settings-section" id="section-netlimit" data-group="network" data-title="<?= _h('settings.net_title') ?>">
    <h2 class="h5"><?= _h('settings.net_title') ?></h2>
    <p class="settings-hint mb-2">
        <?= __('settings.net_intro', ['url' => $baseUrl . '?action=admin-traffic#net-card']) ?>
    </p>
    <div class="row g-3">
        <?= settingSwitch('net_monitor_enabled', label: 'net_monitor', hint: 'net_monitor_hint') ?>
        <?= settingNumber('net_sample_seconds', label: 'net_sample', unit: 'net_seconds', hint: 'net_sample_hint') ?>
        <?= settingNumber('net_keep_days', label: 'net_keep', unit: 'index_files_days', hint: 'net_keep_hint') ?>
        <?= settingNumber('net_limit_port', label: 'net_port', hint: 'net_port_hint') ?>
<?php
$nlBox = netlimitBoxesState($cfg);
$nlBoxLine = static function (array $ok) use ($nlBox, $baseUrl): string {
    $out = $ok ? '<span class="text-info">' . _h('settings.net_saved', ['n' => count($ok)]) . ' — <code>' . sanitize(implode(', ', array_slice($ok, 0, 6))) . (count($ok) > 6 ? ' …' : '') . '</code>.</span> ' : '';
    if ($nlBox === 'waiting') return $out . '<span class="text-warning">' . _h('settings.net_boxes_waiting') . ' <a href="' . $baseUrl . '?action=admin-traffic#net-card">' . _h('settings.net_boxes_load') . '</a>.</span>';
    return $ok && $nlBox !== 'unknown' ? $out . _h('settings.net_boxes_' . $nlBox) : $out;
};
?>
        <div class="col-12"<?= settingBasic('net_limit_trusted') ?>>
            <label for="set-net_limit_trusted" class="form-label"><?= _h('settings.net_trusted') ?> <small class="settings-hint"><?= _h('settings.net_trusted_note') ?></small></label>
            <textarea id="set-net_limit_trusted" class="form-control bg-dark text-light border-secondary" name="net_limit_trusted" rows="2" placeholder="203.0.113.10, 198.51.100.0/24, 2001:db8::/32"><?= sanitize($cfg['net_limit_trusted'] ?? '') ?></textarea>
<?php $trOk = netlimitTrusted($cfg); $trBad = netlimitTrustedRejected($cfg); ?>
            <small class="settings-hint">
                <?= __('settings.net_trusted_hint') ?>
                <?= $nlBoxLine($trOk) ?>
                <?php if ($trBad): ?><span class="text-warning"><?= _h('settings.net_not_address') ?> <code><?= sanitize(implode(', ', array_slice($trBad, 0, 4))) ?></code>.</span><?php endif; ?>
                <details class="settings-more"><summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i><?= _h('settings.net_trusted_more') ?></summary><?= __('settings.net_trusted_more_body', ['max' => NET_TRUSTED_MAX]) ?></details>
            </small>
        </div>
        <div class="col-12"<?= settingBasic('net_limit_blocked') ?>>
            <label for="set-net_limit_blocked" class="form-label"><?= _h('settings.net_blocked') ?> <small class="settings-hint"><?= _h('settings.net_blocked_note') ?></small></label>
            <textarea id="set-net_limit_blocked" class="form-control bg-dark text-light border-secondary" name="net_limit_blocked" rows="2" placeholder="5.188.1.7, 45.9.148.0/24, 2a02:c207::/32"><?= sanitize($cfg['net_limit_blocked'] ?? '') ?></textarea>
<?php $blOk = netlimitBlocked($cfg); $blBad = netlimitBlockedRejected($cfg); ?>
            <small class="settings-hint">
                <?= __('settings.net_blocked_hint') ?>
                <?= $nlBoxLine($blOk) ?>
                <?php if ($blBad): ?><span class="text-warning"><?= _h('settings.net_not_address') ?> <code><?= sanitize(implode(', ', array_slice($blBad, 0, 4))) ?></code>.</span><?php endif; ?>
                <details class="settings-more"><summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i><?= _h('settings.net_blocked_more') ?></summary>
                    <?= _h('settings.net_blocked_order', ['max' => NET_TRUSTED_MAX]) ?>
                </details>
            </small>
        </div>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-netlimit-throttle"><?= _h('settings.net_throttle_heading') ?> <small class="settings-hint fw-normal"><?= _h('settings.net_throttle_heading_sub') ?></small></h3>
    <p class="settings-hint mb-2">
        <?= __('settings.net_limit_intro', ['url' => $baseUrl . '?action=admin-traffic#net-card']) ?>
    </p>
    <div class="row g-3">
        <?= settingSwitch('net_limit_enabled', on: 'opt_enabled', off: 'net_limit_off', label: 'net_throttle_heading') ?>
        <?= settingNumber('net_limit_pps', label: 'net_pps_label', hint: 'net_pps_hint', vars: ['min' => langNumber(NET_PPS_MIN), 'max' => langNumber(NET_PPS_MAX)]) ?>
        <?= settingNumber('net_limit_burst', label: 'net_burst_label', unit: 'net_burst_label_sub', hint: 'net_burst_hint', vars: ['limit' => langNumber(netlimitPps($cfg)), 'suggested' => langNumber(netlimitBurstSuggest(netlimitPps($cfg)))]) ?>
        <?= settingNumber('net_limit_ceiling', step: 1000, label: 'net_ceiling_label', unit: 'net_ceiling_sub', hint: 'net_ceiling_hint') ?>
        <?= settingSwitch('net_limit_guard', on: 'net_guard_on', off: 'opt_disabled', label: 'net_guard_label', hint: 'net_guard_hint') ?>
        <div class="col-md-3">
            <div class="form-label d-block"><?= _h('settings.net_avail_test_label') ?></div>
            <button type="button" class="btn btn-outline-info btn-sm w-100" id="btn-test-netlimit"><i class="bi bi-shield-check"></i> <?= _h('settings.net_avail_test_btn') ?></button>
            <small class="settings-hint d-block mt-1"><?= __('settings.net_avail_test_hint') ?></small>
        </div>
        <div class="col-12">
            <div id="netlimit-result" class="blacklist-result"></div>
        </div>
        <?= settingText('net_limit_cmd', 6, placeholder: __('settings.net_cmd_ph', ['cmd' => NET_DEFAULT_CMD]), label: 'net_cmd_label', unit: 'net_cmd_label_sub', hint: 'net_cmd_hint') ?>
        <div class="col-md-6">
            <div class="form-label"><?= _h('settings.net_install_once') ?></div>
            <pre class="settings-code mb-0"><code>sudo install -m 0755 tools/opentracker/tracker-netlimit.sh /usr/local/sbin/
echo '<?= sanitize(webAccount()) ?> ALL=(root) NOPASSWD: /usr/local/sbin/tracker-netlimit.sh' \
  | sudo tee /etc/sudoers.d/tracker-netlimit
sudo chmod 440 /etc/sudoers.d/tracker-netlimit</code></pre>
        </div>
    </div>

    <h3 class="mt-4 mb-1 h6" id="section-netlimit-auto"><?= _h('settings.net_auto_heading') ?> <small class="settings-hint fw-normal"><?= _h('settings.net_auto_heading_sub') ?></small></h3>
    <p class="settings-hint mb-2">
        <?= _h('settings.net_auto_intro', ['step' => (int)(NET_AUTO_STEP * 100), 'n' => NET_AUTO_HYSTERESIS]) ?>
    </p>
    <div class="row g-3">
        <?= settingSwitch('net_auto_enabled', on: 'net_auto_on', off: 'opt_disabled', label: 'net_auto_heading') ?>
        <?= settingNumber('net_auto_target', label: 'net_auto_target_label', unit: 'net_ceiling_sub') ?>
        <?= settingNumber('net_auto_min', label: 'net_auto_min_label') ?>
        <?= settingNumber('net_auto_max', label: 'net_auto_max_label') ?>
        <?php $nlCpus = netlimitCpuCount(); $nlCores = $nlCpus > 0 ? ' ' . __('settings.net_auto_cpu_cores_hint', ['cores' => $nlCpus, 'pct' => netlimitAutoTargetCpu($cfg), 'load' => number_format($nlCpus * netlimitAutoTargetCpu($cfg) / 100, 1)]) : ''; ?>
        <?= settingNumber('net_auto_target_cpu', label: 'net_auto_cpu_label', unit: 'net_auto_cpu_label_sub', hint: false, after: settingHint(_h('settings.net_auto_cpu_hint') . $nlCores)) ?>
    </div>
</div>

<div class="settings-section" id="section-iplists" data-group="network" data-title="<?= _h('settings.iplists_heading') ?>">
    <h2 class="h5"><?= _h('settings.iplists_heading') ?></h2>
    <p class="settings-hint mb-2">
        <?= __('settings.iplists_about', ['url' => $baseUrl . '?action=admin-traffic#iplists-card']) ?>
    </p>
    <p class="settings-hint mb-2">
        <?= __('settings.iplists_kinds') ?>
    </p>
    <div class="row g-3">
        <?= settingSwitch('net_lists_enabled', 4, on: 'iplists_on', off: 'iplists_off', label: 'iplists_label', hint: 'iplists_enabled_hint') ?>
        <?= settingNumber('net_lists_ttl_default', 4, label: 'iplists_ttl_label', unit: 'iplists_ttl_label_sub', hint: 'iplists_ttl_hint', step: 15) ?>
        <div class="col-md-4">
            <label for="set-iplists-capacity" class="form-label"><?= _h('settings.iplists_capacity_label') ?></label>
            <input id="set-iplists-capacity" type="text" class="form-control bg-dark text-light border-secondary" value="<?= _h('settings.iplists_capacity_value', ['n' => langNumber(IPLIST_MAX_TOTAL)]) ?>" readonly disabled>
            <small class="settings-hint">
                <?= __('settings.iplists_capacity_note', ['url' => $baseUrl . '?action=admin-traffic#iplists-card']) ?>
            </small>
        </div>
    </div>
</div>

<div class="settings-section" id="section-tuner" data-group="network" data-title="<?= _h('settings.tuner_title') ?>">
    <h2 class="h5"><?= _h('settings.tuner_title') ?></h2>
    <p class="settings-hint mb-2">
        <?= __('settings.tuner_intro') ?>
    </p>
    <div class="row g-3">
        <?= settingSwitch('tuner_enabled', 4, on: 'tuner_enabled_opt', off: 'opt_disabled', label: 'tuner_title') ?>
        <?= settingText('tuner_python', placeholder: 'python3') ?>
        <?= settingNumber('tuner_load_headroom', 4, step: 0.05, label: 'tuner_headroom', unit: 'tuner_per_core', hint: 'tuner_headroom_hint') ?>
        <?= settingNumber('tuner_load_hard', 4, step: 0.1, label: 'tuner_hard', unit: 'tuner_load_per_core', hint: 'tuner_hard_hint') ?>
        <?= settingText('tuner_loss_targets', placeholder: '1.1.1.1 9.9.9.9', label: 'tuner_targets', hint: 'tuner_targets_hint', vars: ['max' => TUNER_TARGETS_MAX]) ?>
        <?= settingNumber('tuner_retrans_max', 4, unit: '(%)', step: 0.1, vars: ['n' => (int)settingDefault('tuner_retrans_max')]) ?>
        <?= settingNumber('tuner_ping_loss_max', 4, unit: '(%)', vars: ['n' => settingDefault('tuner_ping_loss_max')]) ?>
    </div>
</div>

<div class="settings-section" id="section-sysctl" data-group="network" data-title="<?= _h('settings.sysctl_title') ?>">
    <h2 class="h5"><?= _h('settings.sysctl_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.sysctl_about', ['url' => $baseUrl . '?action=admin-traffic#sysctl-card']) ?></small>
    <div class="row g-3">
        <?= settingText('sysctl_cmd', 6, placeholder: __('settings.sysctl_cmd_ph'), label: 'cluster_cmd') ?>
        <?= settingSwitch('sysctl_enabled', label: 'opt_enabled') ?>
        <?= settingNumber('sysctl_confirm_seconds', step: 60) ?>
    </div>
    <div class="mt-3">
        <button type="button" class="settings-test-btn btn btn-sm btn-outline-info" data-test="admin/sysctl_test" data-ok-text="<?= _h('settings.js_sysctl_test_ok') ?>"><i class="bi bi-plug"></i> <?= _h('js.settings.test') ?></button>
    </div>
</div>

<div class="settings-section" id="section-dbmem" data-group="network" data-title="<?= _h('settings.dbmem_title') ?>">
    <h2 class="h5"><?= _h('settings.dbmem_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.dbmem_about', ['url' => $baseUrl . '?action=admin-traffic#dbmem-card']) ?></small>
    <div class="row g-3">
        <?= settingText('dbmem_cmd', 8, attr: ['autocomplete' => 'off', 'spellcheck' => 'false'], placeholder: 'sudo -n /usr/local/sbin/tracker-dbmem.sh', label: 'cluster_cmd') ?>
        <?= settingSwitch('dbmem_enabled', 4, label: 'opt_enabled') ?>
    </div>
    <div class="mt-3">
        <button type="button" class="settings-test-btn btn btn-sm btn-outline-info" data-test="admin/dbmem_test" data-ok-text="<?= _h('settings.js_dbmem_test_ok') ?>"><i class="bi bi-plug"></i> <?= _h('settings.dbmem_test') ?></button>
    </div>
</div>
