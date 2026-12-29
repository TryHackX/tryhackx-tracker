<div class="settings-section" id="section-shout" data-group="shoutbox" data-title="<?= _h('settings.shout_title') ?>">
    <h2 class="h5"><i class="bi bi-chat-left-dots"></i> <?= _h('settings.shout_title') ?></h2>
    <small class="settings-hint d-block mb-2"><?= __('settings.shout_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('shout_enabled', label: 'shout_title') ?>
        <?= settingChoice('shout_placement', 3, settingWordsFor('shout_placement')) ?>
        <?= settingChoice('shout_order', 3, settingWordsFor('shout_order')) ?>
        <?= settingChoice('shout_format', 3, settingWordsFor('shout_format')) ?>
        <?= settingNumber('shout_live_seconds') ?>
        <?= settingNumber('shout_widget_rows') ?>
        <?= settingNumber('shout_page_rows') ?>
        <?= settingNumber('shout_max_chars') ?>
        <?= settingNumber('shout_flood_seconds') ?>
        <?= settingNumber('shout_edit_minutes') ?>
        <?= settingNumber('shout_delete_own_minutes') ?>
        <?= settingNumber('shout_keep_rows') ?>
        <?= settingNumber('shout_keep_days') ?>
        <?= settingText('shout_rules', 6, placeholder: __('settings.shout_rules_ph')) ?>
    </div>
    <h3 class="mt-4 mb-1 h6" id="section-shout-nav"><?= _h('settings.shout_nav_heading') ?> <small class="settings-hint fw-normal"><?= _h('settings.shout_nav_heading_sub') ?></small></h3>
    <div class="row g-3">
        <?= settingSwitch('shout_nav', 4) ?>
        <?= settingNumber('shout_live_seconds_guest', 4) ?>
        <?= settingSwitch('shout_system_lines', 4) ?>
        <?= settingText('shout_page_action', attr: ['autocomplete' => 'off', 'spellcheck' => 'false'], placeholder: 'shoutbox') ?>
    </div>
    <details class="gr-matrix-wrap mt-3" id="shout-matrix-wrap">
        <summary class="wl-small text-muted"><i class="bi bi-chevron-right gr-matrix-chev" aria-hidden="true"></i><?= _h('settings.shout_matrix_title') ?></summary>
        <small class="settings-hint d-block mt-2"><?= __('settings.shout_matrix_hint') ?></small>
        <div class="table-responsive mt-2"><table class="table table-dark table-sm gr-matrix" id="shout-matrix"></table></div>
    </details>
    <div class="mt-3" id="admin-shout">
        <label for="shout-purge-days" class="form-label"><?= _h('settings.shout_purge') ?></label>
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <input type="number" class="form-control bg-dark text-light border-secondary" id="shout-purge-days" min="0" max="3650" placeholder="<?= _h('settings.shout_purge_days_ph') ?>">
            </div>
            <div class="col-md-3">
                <button type="button" class="btn btn-outline-danger w-100" id="shout-purge-run"><i class="bi bi-trash"></i> <?= _h('settings.shout_purge_run') ?></button>
            </div>
        </div>
        <small class="settings-hint"><?= __('settings.shout_purge_hint') ?></small>
    </div>
</div>
