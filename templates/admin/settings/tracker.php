<div class="settings-section" id="section-whitelist" data-group="tracker" data-title="<?= _h('settings.whitelist_title') ?>">
    <h2 class="h5"><?= _h('settings.whitelist_title') ?></h2>
    <p class="settings-hint mb-2">
        <?= __('settings.whitelist_intro_black') ?>
        <?= __('settings.whitelist_intro_white') ?>
    </p>
    <div class="row g-3">
        <?= settingChoice('tracker_mode', 3, ['blacklist' => 'whitelist_mode_blacklist', 'whitelist' => 'whitelist_mode_whitelist'], label: 'whitelist_tracker_mode', hint: false, after: scheduleEnabled($cfg)
            ? settingHint('<i class="bi bi-exclamation-triangle"></i> ' . __('settings.whitelist_mode_sched_warn'), 'text-warning d-block mt-1') : settingHint(__('settings.whitelist_mode_hint'), 'd-block mt-1')) ?>
        <div class="col-md-9"<?= settingBasic('blacklist_path') ?><?= settingBasic('whitelist_path') ?>>
            <label for="set-whitelist_path" class="form-label"><?= _h('settings.whitelist_path') ?> <small class="settings-hint"><?= __('settings.whitelist_path_small') ?></small></label>
            <div class="input-group">
                <input id="set-whitelist_path" type="text" class="form-control bg-dark text-light border-secondary" name="whitelist_path" value="<?= sanitize($cfg['whitelist_path'] ?? '') ?>" placeholder="/home/tracker/accesslist/whitelist">
                <button type="button" class="btn btn-outline-info btn-sm" id="btn-test-whitelist"><?= _h('js.settings.test') ?></button>
            </div>
            <div id="whitelist-result" class="mt-1 blacklist-result"></div>
            <label for="set-blacklist_path" class="form-label mt-3"><?= _h('settings.limits_blacklist_path') ?></label>
            <div class="input-group">
                <input id="set-blacklist_path" type="text" class="form-control bg-dark text-light border-secondary" name="blacklist_path" value="<?= sanitize($cfg['blacklist_path'] ?? '') ?>" placeholder="/home/tracker/blacklist">
                <button type="button" class="btn btn-outline-info btn-sm" id="btn-test-blacklist"><?= _h('js.settings.test') ?></button>
            </div>
            <div id="blacklist-result" class="mt-1 blacklist-result"></div>
        </div>
        <?= settingSwitch('whitelist_public_enabled') ?>
        <?= settingChoice('whitelist_submit_mode', 3, ['public' => 'whitelist_submit_public', 'users' => 'whitelist_submit_users']) ?>
        <?= settingNumber('whitelist_max_per_submission') ?>
        <?= settingNumber('rate_limit_whitelist', label: 'whitelist_rate_limit') ?>
        <?= settingNumber('whitelist_ip_daily_max', unit: 'limits_zero_off') ?>
        <?= settingNumber('whitelist_daily_cap', unit: 'limits_zero_off') ?>
        <?= settingNumber('whitelist_reload_min_interval', unit: 'whitelist_reload_min_interval_small') ?>
        <?= settingText('whitelist_scrape_url', 6, placeholder: 'http://127.0.0.1:6969/scrape', unit: 'whitelist_scrape_url_small') ?>
        <?= settingSwitch('whitelist_require_tracker', on: 'whitelist_require_tracker_on', off: 'whitelist_require_tracker_off') ?>
        <?= settingText('whitelist_tracker_hosts', 9, placeholder: 'tryhackx.org, 203.0.113.10', unit: 'whitelist_tracker_hosts_small') ?>
        <?= settingNumber('wl_meta_retry_days', label: 'wl_meta_retry', hint: 'wl_meta_retry_hint') ?>
    </div>
    <div class="settings-hint mt-2"><?= _h('settings.whitelist_manage_hint') ?> <a href="<?= $baseUrl ?>?action=admin-whitelist"><?= _h('settings.whitelist_manage_link') ?></a>.</div>
</div>

<div class="settings-section" id="section-probe" data-group="tracker" data-title="<?= _h('settings.probe_title') ?>">
    <h2 class="h5"><?= _h('settings.probe_title') ?></h2>
    <p class="settings-hint mb-2"><?= _h('settings.probe_subtitle') ?></p>
    <small class="settings-hint d-block mb-3"><?= _h('settings.probe_intro_p1') ?>
    <br><br><?= __('settings.probe_intro_p2') ?></small>
    <div class="row g-3">
        <?= settingSwitch('wl_probe_required', label: 'probe_required', hint: 'probe_required_hint') ?>
        <?= settingNumber('wl_probe_timeout_minutes', label: 'probe_timeout', hint: 'probe_timeout_hint') ?>
        <?= settingChoice('wl_probe_on_fail', 3, ['delete' => 'probe_on_fail_delete', 'keep' => 'probe_on_fail_keep'], label: 'probe_on_fail', hint: 'probe_on_fail_hint') ?>
        <?= settingNumber('wl_probe_max_batch', placeholder: __('settings.probe_max_batch_ph'), label: 'probe_max_batch', hint: 'probe_max_batch_hint') ?>
    </div>
</div>

<div class="settings-section" id="section-wlreq" data-group="tracker" data-title="<?= _h('settings.wlreq_title') ?>">
    <h2 class="h5"><?= _h('settings.wlreq_title') ?></h2>
    <p class="settings-hint mb-3"><?= _h('settings.wlreq_intro') ?></p>
    <div class="row g-3">
        <?= settingSwitch('wl_req_enabled', label: 'wlreq_enabled') ?>
        <?= settingNumber('wl_req_days', label: 'wlreq_days', hint: 'wlreq_days_hint') ?>
        <?= settingNumber('wl_req_per_day', label: 'wlreq_per_day', hint: 'wlreq_per_day_hint') ?>
        <?= settingSwitch('wl_req_note', label: 'wlreq_note') ?>
        <?= settingNumber('wl_removal_per_day', label: 'wlremoval_per_day', hint: 'wlremoval_per_day_hint') ?>
    </div>
</div>

<div class="settings-section" id="section-wlupkeep" data-group="tracker" data-title="<?= _h('settings.wlupkeep_title') ?>">
    <h2 class="h5"><?= _h('settings.wlupkeep_title') ?></h2>
    <p class="settings-hint mb-2"><?= _h('settings.wlupkeep_subtitle') ?></p>
    <small class="settings-hint d-block mb-3"><?= __('settings.wlupkeep_intro') ?></small>
    <div class="row g-3">
        <?= settingNumber('wl_scrape_every_hours', label: 'wlupkeep_scrape_every', hint: 'wlupkeep_scrape_every_hint') ?>
        <?= settingNumber('wl_scrape_batch', label: 'wlupkeep_scrape_batch', hint: 'wlupkeep_scrape_batch_hint') ?>
        <?= settingNumber('wl_dead_after_days', label: 'wlupkeep_dead_after', hint: 'wlupkeep_dead_after_hint') ?>
        <?= settingChoice('wl_dead_action', 3, ['mark' => 'wlupkeep_dead_mark', 'delete' => 'wlupkeep_dead_delete', 'none' => 'wlupkeep_dead_none'], label: 'wlupkeep_dead_action', hint: 'wlupkeep_dead_action_hint') ?>
        <?= settingNumber('wl_dead_every_days', label: 'wlupkeep_dead_every') ?>
        <div class="col-md-9">
            <div class="settings-hint mt-4"><?php
                $wmCount = wlMaintDeadCount($db, $cfg);
                if (wlMaintDeadDays($cfg) > 0) {
                    echo __('settings.wlupkeep_match_many', ['n' => (int)$wmCount]);
                    if ($wmCount > 0) echo ' <a href="' . $baseUrl . '?action=admin-whitelist&amp;show=dead">' . _h('settings.wlupkeep_match_show') . '</a>';
                    $wmLast = wlMaintState()['last_dead'] ?? null;
                    if (!empty($wmLast['at'])) {
                        echo '<br>', _h('settings.wlupkeep_last', ['date' => timeWithZone((int)$wmLast['at'], $cfg), 'marked' => (int)$wmLast['marked'], 'deleted' => (int)$wmLast['deleted']]);
                        if (!empty($wmLast['waits'])) echo ' ', _h('settings.wlupkeep_waits_' . $wmLast['waits']);
                    }
                } else {
                    echo _h('settings.wlupkeep_match_unset');
                }
            ?></div>
        </div>
    </div>
</div>

<?php
$schedDays   = scheduleParseJson((string)($cfg['tracker_schedule'] ?? '')) ?? array_fill_keys(SCHEDULE_DAYS, 'none');
$schedTz     = scheduleTimezone($cfg);
$schedOn     = scheduleEnabled($cfg);
$schedSt     = scheduleStatus($cfg);
?>
<div class="settings-section" id="section-schedule" data-group="tracker" data-title="<?= _h('settings.schedule_title') ?>">
    <h2 class="h5"><?= _h('settings.schedule_title') ?></h2>
    <p class="settings-hint mb-2"><?= _h('settings.schedule_subtitle') ?></p>
    <p class="settings-hint mb-2">
        <?= __('settings.schedule_intro') ?>
    </p>
    <div class="row g-3">
        <?= settingSwitch('tracker_schedule_enabled', 2, label: 'schedule_enabled') ?>
        <?= settingZone('tracker_schedule_tz', 4, label: 'schedule_tz') ?>
        <?= settingText('tracker_mode_switch_cmd', 6, placeholder: __('settings.schedule_switch_cmd_ph'), label: 'schedule_switch_cmd', unit: 'schedule_switch_cmd_hint') ?>
        <div class="col-12"<?= settingBasic('tracker_schedule') ?>>
            <input type="hidden" name="tracker_schedule" id="sched-json" value="<?= sanitize(json_encode($schedDays)) ?>">
            <div class="table-responsive">
                <table class="table table-dark table-sm align-middle mb-1 sched-table" id="sched-table">
                    <thead><tr><th style="width:5rem"><?= _h('settings.schedule_th_day') ?></th><th style="width:16rem"><?= _h('settings.schedule_th_rule') ?></th><th style="width:9rem"><?= _h('settings.schedule_th_from') ?></th><th style="width:9rem"><?= _h('settings.schedule_th_to') ?></th><th></th></tr></thead>
                    <tbody>
                    <?php foreach (SCHEDULE_DAYS as $d):
                        $v = $schedDays[$d] ?? 'none';
                        $kind = is_array($v) ? 'window' : $v;
                        $from = is_array($v) ? $v['from'] : '10:00';
                        $to   = is_array($v) ? $v['to'] : '02:30';
                        $dayName = __('common.dow_' . (array_search($d, SCHEDULE_DAYS, true) + 1));
                    ?>
                    <tr data-sched-day="<?= $d ?>">
                        <td><strong><?= sanitize($dayName) ?></strong></td>
                        <td>
                            <select class="form-select form-select-sm bg-dark text-light border-secondary" data-sched-kind aria-label="<?= _h('settings.schedule_cell_aria', ['day' => $dayName, 'what' => __('settings.schedule_th_rule')]) ?>">
                                <option value="all" <?= $kind === 'all' ? 'selected' : '' ?>><?= _h('settings.schedule_kind_all') ?></option>
                                <option value="window" <?= $kind === 'window' ? 'selected' : '' ?>><?= _h('settings.schedule_kind_window') ?></option>
                                <option value="none" <?= $kind === 'none' ? 'selected' : '' ?>><?= _h('settings.schedule_kind_none') ?></option>
                            </select>
                        </td>
                        <td><input type="time" class="form-control form-control-sm bg-dark text-light border-secondary" data-sched-from value="<?= sanitize($from) ?>" step="60" aria-label="<?= _h('settings.schedule_cell_aria', ['day' => $dayName, 'what' => __('settings.schedule_th_from')]) ?>"></td>
                        <td><input type="time" class="form-control form-control-sm bg-dark text-light border-secondary" data-sched-to value="<?= sanitize($to) ?>" step="60" aria-label="<?= _h('settings.schedule_cell_aria', ['day' => $dayName, 'what' => __('settings.schedule_th_to')]) ?>"></td>
                        <td class="settings-hint" data-sched-note></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="settings-hint">
                <?= __('settings.schedule_window_hint') ?>
            </div>
            <?php if ($schedSt): ?>
            <div class="settings-hint mt-2" id="sched-summary">
                <strong><?= _h('settings.schedule_saved') ?></strong> <?= sanitize($schedSt['describe_text'] ?? $schedSt['describe']) ?>.
                <?php if ($schedSt['enabled']): ?>
                    <?= _h('settings.schedule_desired_now') ?> <strong><?= sanitize($schedSt['desired'] ?? __('settings.schedule_invalid')) ?></strong> (<?= _h('settings.schedule_tracker_is_in') ?> <strong><?= sanitize($schedSt['current']) ?></strong>);
                    <?= _h('settings.schedule_next_change') ?> <strong><?= sanitize($schedSt['next_change_text'] ?? __('settings.schedule_none')) ?></strong> <?= $schedSt['next_change_text'] ? '(' . sanitize($schedSt['tz']) . ')' : '' ?>.
                    <?php if ($schedSt['last_result']): ?>
                        <?= _h('settings.schedule_last_switch') ?> <strong><?= sanitize($schedSt['last_result']) ?></strong><?= $schedSt['last_switch_at'] ? ' ' . __('settings.schedule_switch_at') . ' ' . userDisplayTime((int)$schedSt['last_switch_at'], new DateTimeZone($schedSt['tz']), 'Y-m-d H:i') . ' (' . sanitize($schedSt['tz']) . ') (' . sanitize((string)$schedSt['last_from']) . ' → ' . sanitize((string)$schedSt['last_to']) . ')' : '' ?><?= $schedSt['last_error'] ? ' — <span class="text-danger">' . sanitize($schedSt['last_error']) . '</span>' : '' ?>.
                    <?php endif; ?>
                <?php else: ?>
                    <?= _h('settings.schedule_off_note') ?>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
