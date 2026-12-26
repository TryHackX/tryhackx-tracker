<div class="settings-section" id="section-stats" data-group="stats" data-title="<?= _h('settings.stats_title') ?>">
    <h2 class="h5"><?= _h('settings.stats_title') ?></h2>
    <div class="row g-3">
        <?= settingSwitch('tracker_stats_enabled', label: 'stats_enable') ?>
        <div class="col-md-6"<?= settingBasic('tracker_stats_url') ?>>
            <label for="set-tracker_stats_url" class="form-label"><?= _h('settings.stats_source_url') ?></label>
            <input id="set-tracker_stats_url" type="text" class="form-control bg-dark text-light border-secondary" name="tracker_stats_url" value="<?= sanitize($cfg['tracker_stats_url'] ?? '') ?>" placeholder="http://YOUR_TRACKER_HOST:6969/stats?mode=everything">
            <?php $stLast = trackerStatsCopy(); ?>
            <?php if (trackerStatsFailed($stLast)): ?>
            <small class="settings-hint text-warning"><?= _h('settings.stats_last_failed', ['at' => date('Y-m-d H:i', (int)$stLast['last_fetch_error_at']), 'why' => (string)$stLast['last_fetch_error']]) ?></small>
            <?php elseif (!empty($stLast['success'])): ?>
            <small class="settings-hint"><?= _h('settings.stats_last_ok', ['at' => date('Y-m-d H:i', (int)$stLast['fetched_at']), 'n' => langNumber((int)($stLast['last_fetch_duration_ms'] ?? 0))]) ?></small>
            <?php endif; ?>
        </div>
        <?= settingNumber('tracker_stats_interval', label: 'stats_home_interval', hint: 'stats_home_interval_hint') ?>
        <?= settingNumber('tracker_stats_page_interval', label: 'stats_page_interval', hint: 'stats_page_interval_hint') ?>
        <?= settingNumber('tracker_stats_cache_ttl', label: 'stats_cache_ttl', hint: 'stats_cache_ttl_hint') ?>
        <?= settingSwitch('tracker_stats_show_home', label: 'stats_show_home') ?>
        <?= settingChoice('tracker_stats_peer_label_style', 3, ['percent' => 'stats_pls_percent', 'absolute' => 'stats_pls_absolute', 'peers_card' => 'stats_pls_peers_card'], label: 'stats_peer_label_style', hint: 'stats_peer_label_style_hint') ?>
        <?= settingChoice('tracker_stats_livesync_mode', 3, ['upstream' => 'stats_livesync_upstream', 'local' => 'stats_livesync_local'], label: 'stats_livesync', hint: 'stats_livesync_hint') ?>
        <?= settingNumber('tracker_stats_timeout', label: 'stats_timeout') ?>
        <?= settingNumber('tracker_stats_min_loading', step: 50, label: 'stats_min_loading') ?>
        <?= settingNumber('tracker_stats_max_loading', step: 50, label: 'stats_max_loading') ?>
    </div>
    <div class="row mt-1">
        <div class="col-12">
            <small class="settings-hint"><?= _h('settings.stats_loading_hint') ?></small>
        </div>
    </div>
</div>

<div class="settings-section" id="section-timeline" data-group="stats" data-title="<?= _h('settings.timeline_title') ?>">
    <h2 class="h5"><?= _h('settings.timeline_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.timeline_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('stats_timeline_enabled', label: 'timeline_enable') ?>
        <?= settingNumber('stats_timeline_interval', label: 'timeline_interval', hint: 'timeline_interval_hint') ?>
        <?= settingNumber('stats_timeline_raw_days', label: 'timeline_raw_days', hint: 'timeline_raw_days_hint') ?>
        <?= settingNumber('stats_timeline_keep_days', label: 'timeline_keep_days', hint: 'timeline_keep_days_hint') ?>
        <?= settingSwitch('stats_timeline_public', on: 'timeline_public_yes', off: 'timeline_public_no', label: 'timeline_public', hint: 'timeline_public_hint') ?>
    </div>
    <?php $tlEnabledRanges = statsTimelineEnabledRanges($cfg); $tlDefaultRange = statsTimelineDefaultRange($cfg); ?>
    <div class="row g-3 mt-1">
        <div class="col-12"><small class="text-info"><?= _h('settings.timeline_ranges_head') ?></small></div>
        <?= settingAround('stats_timeline_default_range', 3, settingSelect('stats_timeline_default_range', array_combine(array_keys(statsTimelineRangeButtons()), array_map(static fn(string $r): string => sanitize(statsTimelineRangeLabel($r)) . ' (' . $r . ')', array_keys(statsTimelineRangeButtons())))), label: 'timeline_default_range', hint: 'timeline_default_range_hint') ?>
        <div class="col-md-6" data-setting="stats_timeline_ranges">
            <div class="form-label" id="tl-ranges-label"><?= _h('settings.timeline_buttons') ?></div>
            <div class="tl-range-picker" role="group" aria-labelledby="tl-ranges-label">
                <?php foreach (array_keys(statsTimelineRangeButtons()) as $rKey): ?>
                <div class="form-check form-check-inline">
                    <input class="form-check-input tl-range-check" type="checkbox" id="tlr-<?= $rKey ?>" value="<?= $rKey ?>" <?= in_array($rKey, $tlEnabledRanges, true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="tlr-<?= $rKey ?>"><?= sanitize(statsTimelineRangeLabel($rKey)) ?></label>
                </div>
                <?php endforeach; ?>
            </div>
            <small class="settings-hint"><?= _h('settings.timeline_buttons_hint') ?></small>
        </div>
        <?= settingSwitch('stats_timeline_custom_range', on: 'timeline_custom_yes', off: 'no', label: 'timeline_custom', hint: 'timeline_custom_hint', vars: ['s' => ST_API_CACHE_TTL]) ?>
    </div>
</div>
