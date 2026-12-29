<div class="settings-section" id="section-index" data-group="index" data-title="<?= _h('settings.index_title') ?>">
    <h2 class="h5"><?= _h('settings.index_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.index_intro', ['url' => $baseUrl . '?action=admin-index']) ?></small>
    <div class="row g-3">
        <?= settingSwitch('index_enabled', label: 'index_enable') ?>
        <?= settingText('index_source_url', 6, placeholder: 'http://127.0.0.1:6969/scrape') ?>
        <?= settingNumber('index_poll_minutes', label: 'index_poll_interval', hint: 'index_poll_interval_hint') ?>
        <?= settingNumber('index_min_seeders') ?>
        <?= settingNumber('index_max_rows') ?>
        <div class="col-md-3"<?= settingBasic('index_poll_budget') ?>>
            <label for="set-index_poll_budget" class="form-label"><?= _h('settings.index_poll_budget') ?></label>
            <input id="set-index_poll_budget" type="number" class="form-control bg-dark text-light border-secondary" name="index_poll_budget" value="<?= sanitize($cfg['index_poll_budget'] ?? '45') ?>" min="<?= IDX_POLL_BUDGET_MIN ?>" max="<?= IDX_POLL_BUDGET_MAX ?>">
            <small class="settings-hint"><?= _h('settings.index_poll_budget_hint', ['min' => IDX_POLL_BUDGET_MIN, 'max' => IDX_POLL_BUDGET_MAX]) ?></small>
<?php
    $pollEst = indexPollEstimateNow($db, $cfg);
    $pollNum = static fn(int $n): string => langNumber($n);
?>
            <?php if ($pollEst): ?>
            <small class="settings-hint d-block mt-1" id="idx-budget-estimate" data-needs="<?= (int)$pollEst['needs'] ?>"
                   data-rate="<?= (int)$pollEst['rate'] ?>" data-scrape="<?= (int)$pollEst['scrape'] ?>"><?= _h($pollEst['polls'] > 1 ? 'js.settings.poll_estimate_many' : 'js.settings.poll_estimate_one', [
                'rate' => $pollNum($pollEst['rate']), 'scrape' => $pollNum($pollEst['scrape']), 'needs' => $pollNum($pollEst['needs']),
                'budget' => (int)$pollEst['budget'], 'polls' => (int)$pollEst['polls']]) ?></small>
            <?php else: ?>
            <small class="settings-hint d-block mt-1" id="idx-budget-estimate"><?= _h('settings.index_poll_estimate_none') ?></small>
            <?php endif; ?>
        </div>
        <?= settingNumber('index_grace_days', label: 'index_grace', hint: 'index_grace_hint') ?>
        <?= settingNumber('index_protect_days', label: 'index_protect', hint: 'index_protect_hint') ?>
        <?= settingChoice('index_keep_saved', 3, ['off' => 'keep_saved_off', 'extend' => 'keep_saved_extend', 'forever' => 'keep_saved_forever'], label: 'keep_saved', hint: 'keep_saved_hint') ?>
        <?= settingNumber('index_keep_saved_days', label: 'keep_saved_days', hint: 'keep_saved_days_hint') ?>
        <?= settingNumber('index_meta_daily_budget', label: 'index_meta_budget', hint: 'index_meta_budget_hint') ?>
        <?= settingNumber('index_meta_retry_daily', label: 'index_meta_retry', hint: 'index_meta_retry_hint') ?>
        <?= settingSwitch('index_meta_auto_queue', on: 'index_meta_auto_yes', off: 'index_meta_auto_no', label: 'index_meta_auto', hint: 'index_meta_auto_hint') ?>
        <?= settingNumber('meta_worker_concurrency', label: 'index_worker_conc', unit: 'index_worker_conc_note', hint: false, placeholder: __('settings.index_worker_conc_ph'),
            after: settingHint(__('settings.index_worker_conc_hint') . settingMore(_h('settings.index_worker_conc_more_body'), 'index_worker_conc_more'))) ?>
    </div>
</div>

<div class="settings-section" id="section-index-block" data-group="index" data-title="<?= _h('settings.index_block_title') ?>">
    <h2 class="h5"><?= _h('settings.index_block_title') ?></h2>
    <p class="settings-hint"><?= _h('settings.index_block_intro') ?></p>
    <div class="row g-3">
        <?= settingSwitch('index_block_on') ?>
        <?= settingLines('index_block_words', 4, rows: 6) ?>
        <?= settingLines('index_block_minor', 5, rows: 6) ?>
    </div>
</div>

<div class="settings-section" id="section-fetch-order" data-group="index" data-title="<?= _h('settings.fetch_order_title') ?>">
    <h2 class="h5"><?= _h('settings.fetch_order_title') ?></h2>
<?php
$mixDefaults = metaOrderDefaultMix();
$mixLabels   = metaOrderShareLabels();
$mixOk       = metaOrderAvailable($db);
$modeNow     = (string)($cfg['meta_order_mode'] ?? 'oldest');
?>
    <small class="settings-hint d-block mb-3"><?= __('settings.fetch_order_intro') ?></small>
    <div class="row g-3">
        <div class="col-md-4"<?= settingBasic('meta_order_mode') ?>>
            <label for="meta-order-mode" class="form-label"><?= _h('settings.fetch_order_label') ?></label>
            <select class="form-select bg-dark text-light border-secondary" name="meta_order_mode" id="meta-order-mode">
<?php foreach (metaOrderModeLabels() as $ov => $ol): ?>
                <option value="<?= $ov ?>" <?= $modeNow === $ov ? 'selected' : '' ?><?= empty($mixOk[$ov]) ? ' disabled' : '' ?>><?= $ol ?><?= empty($mixOk[$ov]) ? ' — ' . _h('settings.fetch_order_still_building') : '' ?></option>
<?php endforeach; ?>
            </select>
            <small class="settings-hint"><?= __('settings.fetch_order_wl_hint') ?></small>
        </div>
        <div class="col-12 meta-order-mix" id="meta-order-mix">
            <div class="p-3 rounded border border-secondary">
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <strong class="me-auto"><?= _h('settings.fetch_order_mix_title') ?></strong>
                    <span class="settings-hint" id="meta-order-sum"></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="meta-order-reset"><?= _h('settings.fetch_order_mix_reset') ?></button>
                </div>
                <div class="row g-3">
                    <?php foreach (['whitelist', 'seeders', 'newest', 'seen', 'completed', 'random', 'oldest'] as $m): ?>
                    <?= settingShare($m, $mixLabels[$m] . (empty($mixOk[$m]) ? ' <span class="badge bg-secondary" title="' . _h('settings.fetch_order_building_title') . '">' . _h('settings.fetch_order_building') . '</span>' : '')) ?>
                    <?php endforeach; ?>
                </div>
                <small class="settings-hint d-block mt-2"><?= __('settings.fetch_order_mix_hint') ?>
                    <details class="settings-more"><summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i><?= _h('settings.fetch_order_mix_wl_more') ?></summary><?= __('settings.fetch_order_mix_wl_more_body') ?></details>
                </small>
            </div>
        </div>
    </div>
</div>

<div class="settings-section" id="section-index-files" data-group="index" data-title="<?= _h('settings.index_files_title') ?>">
    <h2 class="h5"><?= _h('settings.index_files_title') ?></h2>
    <div class="row g-3">
        <?= settingSwitch('index_keep_files', on: 'yes', off: 'index_files_keep_no', label: 'index_files_keep', hint: 'index_files_keep_hint') ?>
        <?= settingNumber('meta_max_files', label: 'index_max_files', unit: 'index_worker_conc_note', hint: false, placeholder: __('settings.index_max_files_ph'),
            after: settingHint(__('settings.index_max_files_hint', ['max' => langNumber(META_MAX_FILES_MAX)]) . settingMore(__('settings.index_max_files_more_body'), 'index_max_files_more'))) ?>
        <?= settingNumber('index_poll_keep_days', label: 'index_files_poll_keep', unit: 'index_files_days', hint: 'index_poll_keep_note', vars: ['url' => $baseUrl . '?action=admin-index']) ?>
    </div>
</div>

<?php
$fileModeLabel = [
    'scroll' => _h('settings.filelist_mode_scroll'),
    'button' => _h('settings.filelist_mode_button'),
    'all'    => _h('settings.filelist_mode_all'),
];
$fileModePub   = indexFilesMode($cfg);
$fileModeAdmin = indexFilesAdminMode($cfg);
$nbsp = fn(int $n) => langNumber($n);
?>
<div class="settings-section" id="section-filelist" data-group="index" data-title="<?= _h('settings.filelist_title') ?>">
    <h2 class="h5"><?= _h('settings.filelist_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.filelist_intro') ?></small>
    <div class="row g-3">
        <?= settingAround('index_files_mode', 4, settingSelect('index_files_mode', $fileModeLabel), label: 'filelist_pub_mode', unit: 'filelist_pub_note', hint: 'filelist_pub_mode_hint') ?>
        <?= settingNumber('index_files_batch', 4, label: 'filelist_pub_batch', hint: 'filelist_pub_batch_hint', vars: ['max' => $nbsp(IDX_FILES_BATCH_MAX)]) ?>
        <?= settingNumber('index_files_max', 4, label: 'filelist_pub_max', hint: 'filelist_pub_max_hint', vars: ['max' => $nbsp(IDX_FILES_MAX_HARD)]) ?>
    </div>
    <div class="row g-3 mt-1">
        <?= settingAround('index_files_admin_mode', 4, settingSelect('index_files_admin_mode', $fileModeLabel), label: 'filelist_admin_mode', unit: 'filelist_admin_note', hint: 'filelist_admin_mode_hint') ?>
        <?= settingNumber('index_files_admin_batch', 4, label: 'filelist_admin_batch', hint: 'filelist_admin_batch_hint', vars: ['max' => $nbsp(IDX_FILES_ADMIN_BATCH_MAX)]) ?>
        <?= settingNumber('index_files_admin_max', 4, label: 'filelist_admin_max', hint: 'filelist_admin_max_hint', vars: ['max' => $nbsp(IDX_FILES_ADMIN_MAX_HARD)]) ?>
    </div>
</div>
