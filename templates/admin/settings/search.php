<div class="settings-section" id="section-search" data-group="search" data-title="<?= _h('settings.search_title') ?>">
    <h2 class="h5"><i class="bi bi-search"></i> <?= _h('settings.search_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= _h('settings.search_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('index_search_enabled', on: 'opt_enabled', off: 'users_search_disabled', label: 'users_search', hint: 'users_search_hint') ?>
        <?= settingSwitch('index_search_include_whitelist', on: 'users_search_whitelist_yes', off: 'users_search_whitelist_no', label: 'users_search_whitelist', hint: 'users_search_whitelist_hint') ?>
        <?= settingNumber('search_time_budget', label: 'users_search_budget', hint: 'users_search_budget_hint') ?>
        <?= settingNumber('rate_limit_index_search', label: 'users_rl_search') ?>
        <?= settingNumber('rate_limit_hash_check', label: 'users_rl_hashcheck', hint: 'users_rl_hashcheck_hint') ?>
        <?= settingSwitch('search_share_enabled', label: 'users_share', hint: 'users_share_hint') ?>
        <?= settingSwitch('search_count_common_words', on: 'users_search_common_yes', off: 'users_search_common_no', label: 'users_search_common', hint: 'users_search_common_hint') ?>
        <?= settingLines('index_files_skip_words', 6, rows: 3) ?>
    </div>
</div>

<div class="settings-section" id="section-info" data-group="search" data-title="<?= _h('settings.info_title') ?>">
    <h2 class="h5"><i class="bi bi-image"></i> <?= _h('settings.info_title') ?></h2>
    <small class="settings-hint d-block mb-3"><?= _h('settings.info_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('thumbs_search', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingSwitch('thumbs_lists', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingSwitch('thumbs_panel', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingSwitch('thumbs_info', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingNumber('thumbs_width', 4) ?>
        <?= settingNumber('thumbs_speed', 4) ?>
        <?= settingNumber('thumbs_max', 4) ?>
        <?= settingSwitch('info_resize') ?>
        <?= settingNumber('info_desc_fold', step: 20) ?>
        <?= settingSwitch('rows_open_info') ?>
        <?= settingSwitch('info_steps') ?>
        <?= settingNumber('saved_search_max') ?>
        <?= settingNumber('saved_search_minutes') ?>
        <?= settingSwitch('saved_search_mail') ?>
        <?= settingSwitch('search_paste_opens') ?>
    </div>
</div>

<div class="settings-section" id="section-facts" data-group="search" data-title="<?= _h('settings.facts_heading') ?>">
    <h2 class="h5"><i class="bi bi-tags"></i> <?= _h('settings.facts_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= _h('settings.facts_intro') ?></small>
    <div class="row g-3">
        <?= settingChoice('facts_source', 4, settingWordsFor('facts_source'), after: ($cfg['facts_source'] ?? 'desc') === 'desc_name' && ($cfg['name_facts_cursor'] ?? '') !== 'done' ? settingHint(_h('settings.facts_source_reading'), 'text-warning') : '') ?>
        <?= settingSwitch('facts_chips_search', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingSwitch('facts_chips_info', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingSwitch('info_versions', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingNumber('info_versions_max', 4) ?>
        <?= settingSwitch('facts_chips_panel', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingSwitch('facts_chips_lists', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingNumber('facts_chips_max', 4) ?>
        <?= settingSwitch('facts_chips_rates', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingSwitch('facts_chips_ratings', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingSwitch('tags_enabled', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingChoice('tags_review', 4, ['approve' => 'tags_review_approve', 'open' => 'tags_review_open']) ?>
        <?= settingNumber('tags_max_per_torrent', 4) ?>
        <?= settingNumber('tags_name_max', 4) ?>
        <?= settingNumber('tags_create_per_day', 4) ?>
        <?= settingSwitch('tags_prune_unused', 4) ?>
        <?= settingNumber('tags_popular_max', 4) ?>
        <?= settingChoice('tags_add_review', 4, ['open' => 'tags_add_review_open', 'approve' => 'tags_review_approve']) ?>
        <?= settingSwitch('tags_forum', 4, on: 'facts_on', off: 'facts_off') ?>
        <?= settingChoice('tags_forum_review', 4, ['bypass' => 'tags_forum_review_bypass', 'queue' => 'tags_forum_review_queue']) ?>
        <?= settingSwitch('facts_filter_counts', 4, on: 'facts_on', off: 'facts_off') ?>
    </div>
</div>
