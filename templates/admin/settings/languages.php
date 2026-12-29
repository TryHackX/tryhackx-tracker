<div class="settings-section" id="section-languages" data-group="languages" data-title="<?= _h('settings.languages_title') ?>" data-basic>
    <h2 class="h5"><?= _h('settings.languages_title') ?></h2>
    <p class="settings-hint mb-3"><?= __('settings.languages_intro1') ?></p>
    <p class="settings-hint mb-3"><?= __('settings.languages_intro2') ?></p>

    <div class="row g-3 mb-3">
        <?php $langNames = []; foreach (langEnabled($cfg) as $c => $n) $langNames[$c] = sanitize($n . ' (' . strtoupper($c) . ')'); ?>
        <?= settingAround('default_language', 6, settingSelect('default_language', ['auto' => _h('js.languages.auto_default')] + $langNames, (string)($cfg['default_language'] ?? LANG_FALLBACK)), label: 'languages_default', hint: 'languages_default_hint') ?>
    </div>

    <div class="row g-3 mb-3">
        <?= settingSwitch('lang_swap_enabled', 6, label: 'languages_swap', hint: 'languages_swap_hint') ?>
    </div>

    <div class="alert alert-warning py-2 wl-small d-none" id="lang-writable"><?= __('settings.languages_not_writable', ['user' => sanitize(webAccount())]) ?></div>

    <p class="settings-hint mb-2"><?= _h('settings.languages_table_note') ?></p>
    <div class="lang-table-wrap">
        <table class="table table-dark table-sm align-middle lang-table">
            <thead>
                <tr>
                    <th><?= _h('settings.languages_col_language') ?></th>
                    <th><?= _h('settings.languages_col_completeness') ?> <span class="wl-small text-muted"><?= _h('settings.languages_col_vs') ?> <span id="lang-ref"></span></span></th>
                    <th class="lang-col-sw" title="<?= _h('settings.languages_col_offered_title') ?>"><?= _h('settings.languages_col_offered') ?></th>
                    <th class="lang-col-sw" title="<?= _h('settings.languages_col_switcher_title') ?>"><?= _h('settings.languages_col_switcher') ?></th>
                    <th class="lang-col-sw" title="<?= _h('settings.languages_col_accounts_title') ?>"><?= _h('settings.languages_col_accounts') ?></th>
                    <th class="lang-col-acts"></th>
                </tr>
            </thead>
            <tbody id="lang-body"></tbody>
        </table>
    </div>

    <div class="pc-acts mt-2">
        <button type="button" class="btn btn-sm btn-outline-info" id="lang-add">
            <i class="bi bi-plus-lg"></i> <?= _h('settings.languages_install') ?>
        </button>
        <button type="button" class="btn btn-sm btn-outline-info" id="lang-own"><i class="bi bi-pencil"></i> <?= _h('settings.own_open') ?></button>
        <button type="button" class="btn btn-sm btn-outline-secondary" id="lang-template">
            <i class="bi bi-download"></i> <?= _h('settings.languages_download_template') ?>
        </button>
    </div>
</div>
