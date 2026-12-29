<div class="settings-section" id="section-api" data-group="integrations" data-title="<?= _h('settings.api_title') ?>">
    <h2 class="h5"><?= _h('settings.api_title') ?></h2>
    <p class="settings-hint mb-2">
        <?= __('settings.api_intro') ?>
        <?= _h('settings.api_managed_on') ?> <a href="<?= $baseUrl ?>?action=admin-whitelist"><?= _h('settings.api_whitelist_page') ?></a>.
    </p>
    <div class="row g-3">
        <?= settingSwitch('api_enabled', label: 'api_label') ?>
        <?= settingNumber('api_ban_days') ?>
        <?= settingText('api_ban_exempt_ips', 6, placeholder: '127.0.0.1, ::1, 203.0.113.10', label: 'api_exempt_ips', unit: 'api_exempt_ips_hint') ?>
    </div>
    <p class="settings-hint mt-3 mb-2">
        <?= __('settings.api_budgets_intro') ?>
    </p>
    <div class="row g-3">
        <?= settingNumber('api_rate_limit_per_min', label: 'api_rpm', unit: 'api_per_key', hint: 'api_rpm_hint') ?>
        <?= settingBytes('api_rate_limit_bytes_day', label: 'api_bytes_day', unit: 'api_per_key', hint: 'api_bytes_day_hint') ?>
    </div>
</div>

<div class="settings-section" id="section-federation" data-group="integrations" data-title="<?= _h('settings.federation_title') ?>">
    <h2 class="h5"><?= _h('settings.federation_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.federation_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('fed_enabled', label: 'federation_enabled') ?>
        <?= settingText('fed_node_name', 3, placeholder: __('settings.federation_node_name_ph'), label: 'federation_node_name', hint: 'federation_node_name_hint') ?>
        <?= settingSwitch('fed_export_enabled', on: 'yes', off: 'federation_export_no', label: 'federation_export_enabled') ?>
        <?= settingSwitch('fed_export_files', on: 'yes', off: 'federation_export_files_no', label: 'federation_export_files') ?>
        <?= settingNumber('fed_export_max_batch', label: 'federation_export_max_batch', hint: 'federation_export_max_batch_hint') ?>
        <?= settingBytes('fed_export_max_bytes', label: 'federation_export_max_bytes', hint: 'federation_export_max_bytes_hint') ?>
        <?= settingNumber('fed_import_batch_rows', label: 'federation_import_batch_rows', hint: 'federation_import_batch_rows_hint') ?>
        <?= settingBytes('fed_import_batch_bytes', label: 'federation_import_batch_bytes', hint: 'federation_import_batch_bytes_hint') ?>
        <?= settingNumber('fed_import_max_seconds', label: 'federation_import_max_seconds', hint: 'federation_import_max_seconds_hint') ?>
        <?= settingNumber('fed_worker_mem_mb', label: 'federation_worker_mem_mb', hint: 'federation_worker_mem_mb_hint') ?>
        <?= settingNumber('fed_export_max_files', label: 'federation_export_max_files', hint: 'federation_export_max_files_hint') ?>
        <?= settingSwitch('fed_import_new', on: 'federation_import_new_yes', off: 'federation_import_new_no', label: 'federation_import_new', hint: 'federation_import_new_hint') ?>
        <?= settingNumber('fed_new_keep_days', label: 'federation_new_keep', hint: 'federation_new_keep_hint') ?>
        <?= settingChoice('fed_import_mode', 3, ['fill' => 'federation_import_mode_fill', 'review' => 'federation_import_mode_review'], label: 'federation_import_mode', hint: 'federation_import_mode_hint') ?>
        <?= settingNumber('fed_review_max', label: 'federation_review_max', hint: 'federation_review_max_hint') ?>
        <?= settingNumber('fed_review_keep_days', label: 'federation_review_keep', hint: 'federation_review_keep_hint') ?>
        <?= settingNumber('fed_pull_minutes', label: 'federation_pull_minutes', hint: 'federation_pull_minutes_hint') ?>
    </div>
    <div class="mt-3" id="fed-peers-card">
        <div class="form-label"><?= _h('settings.federation_peers') ?></div>
        <div class="table-responsive">
            <table class="table table-dark table-sm align-middle" id="fed-peers-table">
                <thead><tr><th><?= _h('settings.federation_th_name') ?></th><th><?= _h('settings.federation_th_base_url') ?></th><th><?= _h('settings.federation_th_pull') ?></th><th><?= _h('settings.federation_th_inbound_key') ?></th><th><?= _h('settings.federation_th_last_pull') ?></th><th><?= _h('settings.federation_th_imported') ?></th><th><?= _h('settings.federation_th_status') ?></th><th></th></tr></thead>
                <tbody id="fed-peers-body"><tr><td colspan="8" class="text-muted"><?= _h('settings.federation_loading') ?></td></tr></tbody>
            </table>
        </div>
        <div class="row g-2 align-items-end" id="fed-peer-add">
            <div class="col-md-2"><label for="fp-name" class="form-label"><?= _h('settings.federation_th_name') ?></label><input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="fp-name" maxlength="64" placeholder="<?= _h('settings.federation_peer_name_ph') ?>"></div>
            <div class="col-md-3"><label for="fp-url" class="form-label"><?= _h('settings.federation_th_base_url') ?></label><input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="fp-url" maxlength="255" placeholder="https://tracker.example.org"></div>
            <div class="col-md-3"><label for="fp-bearer" class="form-label"><?= _h('settings.federation_peer_bearer') ?> <small class="settings-hint"><?= _h('settings.federation_peer_bearer_note') ?></small></label><span class="pw-field"><input type="password" class="form-control form-control-sm bg-dark text-light border-secondary" id="fp-bearer" autocomplete="off" placeholder="key_id.secret"><?= passwordEye() ?></span></div>
            <div class="col-md-1"><label for="fp-pull" class="form-label"><?= _h('settings.federation_th_pull') ?></label><select class="form-select form-select-sm bg-dark text-light border-secondary" id="fp-pull"><option value="1"><?= _h('settings.yes') ?></option><option value="0" selected><?= _h('settings.no') ?></option></select></div>
            <div class="col-md-3">
                <button type="button" class="btn btn-sm btn-outline-info" id="fp-add"><i class="bi bi-plus-lg"></i> <?= _h('settings.federation_add_peer') ?></button>
                <div class="form-check form-check-inline ms-1" title="<?= _h('settings.federation_grant_title') ?>">
                    <input class="form-check-input" type="checkbox" id="fp-grant">
                    <label class="form-check-label settings-hint" for="fp-grant"><?= _h('settings.federation_grant_label') ?></label>
                </div>
            </div>
        </div>
        <div id="fp-alert" class="mt-2"></div>
        <small class="settings-hint d-block mt-1"><?= __('settings.federation_exchange_hint') ?></small>
    </div>

    <div class="mt-4 d-hidden" id="fed-review-card">
        <div class="form-label"><?= _h('settings.federation_review_title') ?> <span class="badge bg-warning text-dark" id="fr-count">0</span> <small class="text-muted" id="fr-size"></small></div>
        <small class="settings-hint d-block mb-2"><?= __('settings.federation_review_hint') ?></small>
        <div class="d-flex gap-2 align-items-center flex-wrap mb-2">
            <select class="form-select form-select-sm bg-dark text-light border-secondary" id="fr-peer" style="max-width:14rem;" aria-label="<?= _h('settings.federation_review_peer_aria') ?>"><option value=""><?= _h('js.settings.all_peers') ?></option></select>
            <select class="form-select form-select-sm bg-dark text-light border-secondary" id="fr-state" style="max-width:11rem;" aria-label="<?= _h('settings.federation_review_state_aria') ?>">
                <option value="pending"><?= _h('settings.federation_review_state_pending') ?></option>
                <option value="rejected"><?= _h('settings.federation_review_state_rejected') ?></option>
            </select>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="fr-refresh"><i class="bi bi-arrow-clockwise"></i> <?= _h('settings.federation_review_refresh') ?></button>
            <span class="flex-grow-1"></span>
            <button type="button" class="btn btn-sm btn-outline-success" id="fr-accept-sel" disabled><i class="bi bi-check2"></i> <?= _h('settings.federation_review_accept_sel') ?></button>
            <button type="button" class="btn btn-sm btn-outline-danger" id="fr-reject-sel" disabled><i class="bi bi-x"></i> <?= _h('settings.federation_review_reject_sel') ?></button>
            <button type="button" class="btn btn-sm btn-outline-warning" id="fr-accept-peer" disabled title="<?= _h('settings.federation_review_accept_peer_title') ?>"><i class="bi bi-check2-all"></i> <?= _h('settings.federation_review_accept_peer') ?></button>
        </div>
        <div class="table-responsive">
            <table class="table table-dark table-sm align-middle" id="fed-review-table">
                <thead><tr><th style="width:2rem;"><input type="checkbox" class="form-check-input" id="fr-all" aria-label="<?= _h('settings.federation_review_all_aria') ?>"></th><th><?= _h('settings.federation_th_name') ?></th><th><?= _h('settings.federation_review_th_size') ?></th><th><?= _h('settings.federation_review_th_files') ?></th><th><?= _h('settings.federation_review_th_peer') ?></th><th><?= _h('settings.federation_review_th_resolved') ?></th><th></th></tr></thead>
                <tbody id="fed-review-body"></tbody>
            </table>
        </div>
        <div id="fr-alert" class="mt-2"></div>
    </div>
</div>
