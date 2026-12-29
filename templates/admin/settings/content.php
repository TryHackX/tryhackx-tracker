<div class="settings-section" id="section-content" data-group="content" data-title="<?= _h('settings.content_title') ?>">
    <h2 class="h5"><?= _h('settings.content_title') ?></h2>
    <p class="settings-hint mb-2"><?= _h('settings.content_subtitle') ?></p>
    <small class="settings-hint d-block mb-3"><?= __('settings.content_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('wl_allow_source_url', label: 'content_source_url', hint: 'content_source_url_hint') ?>
        <?= settingSwitch('wl_allow_description', label: 'content_description') ?>
        <?= settingSwitch('wl_content_review', on: 'content_review_yes', off: 'content_review_no', label: 'content_review', hint: 'content_review_note', vars: ['url' => $baseUrl . '?action=admin-moderation#review']) ?>
        <?= settingNumber('wl_edit_max_pending', label: 'content_edit_max_pending', hint: 'content_edit_max_pending_hint') ?>
        <?= settingText('link_trusted_domains', 3, placeholder: __('settings.content_trusted_domains_ph'), label: 'content_trusted_domains', hint: 'content_trusted_domains_hint') ?>
        <?= settingNumber('desc_max_chars', 2, label: 'content_max_chars') ?>
        <?= settingNumber('desc_max_images', 2, label: 'content_max_images', hint: 'content_max_images_hint') ?>
        <?= settingNumber('desc_max_links', 2, label: 'content_max_links') ?>
        <?= settingSwitch('torrent_reports_enabled') ?>
        <?= settingSwitch('search_allow_sl_refresh', label: 'content_sl_refresh', hint: 'content_sl_refresh_hint') ?>
        <?= settingNumber('search_sl_refresh_seconds', label: 'content_sl_refresh_seconds', hint: 'content_sl_refresh_seconds_hint') ?>
        <?= settingNumber('rate_limit_sl_refresh', label: 'content_sl_refresh_limit', hint: 'content_sl_refresh_limit_hint') ?>
    </div>
    <h3 class="mt-4 mb-1 h6" id="section-content-forum"><i class="bi bi-chat-left-text"></i> <?= _h('settings.forum_desc_heading') ?> <small class="settings-hint fw-normal"><?= _h('settings.forum_desc_sub') ?></small></h3>
    <div class="row g-3">
        <?= settingChoice('forum_desc_conflict', 5, ['proposal' => 'forum_desc_conflict_proposal', 'keep' => 'forum_desc_conflict_keep', 'replace' => 'forum_desc_conflict_replace']) ?>
    </div>
</div>

<div class="settings-section" id="section-comments" data-group="content" data-title="<?= _h('settings.comments_heading') ?>">
    <h2 class="h5"><i class="bi bi-chat-left-text"></i> <?= _h('settings.comments_heading') ?></h2>
    <small class="settings-hint d-block mb-2"><?= __('settings.comments_intro') ?></small>
    <small class="settings-hint d-block mb-3" id="comments-guests-note"><?= __('settings.comments_guests_intro', ['captcha' => '#section-captcha']) ?></small>
    <div class="row g-3">
        <?= settingSwitch('comments_enabled', label: 'comments_heading') ?>
        <?= settingNumber('comment_max_chars', vars: ['min' => COMMENT_MAX_MIN, 'max' => COMMENT_MAX_MAX, 'lines' => COMMENT_MAX_LINES]) ?>
        <?= settingSwitch('comment_links', on: 'comment_links_on', off: 'comment_links_off', vars: ['max' => COMMENT_MAX_LINKS]) ?>
        <?= settingNumber('comments_per_page') ?>
        <?= settingChoice('comments_position', 3, settingWordsFor('comments_position')) ?>
        <?= settingSwitch('comments_expanded', on: 'comments_expanded_on', off: 'comments_expanded_off') ?>
        <?= settingNumber('comments_reply_depth', vars: ['max' => COMMENT_REPLY_DEPTH_MAX]) ?>
        <?= settingNumber('comment_edit_minutes') ?>
        <?= settingNumber('comment_delete_own_minutes') ?>
        <?= settingNumber('comment_rate_per_hour') ?>
        <?= settingNumber('captcha_pts_comment', vars: ['url' => '#section-captcha-smart']) ?>
        <?= settingSwitch('comments_guest_review', on: 'comments_guest_review_on', off: 'comments_guest_review_off') ?>
    </div>
    <details class="gr-matrix-wrap mt-3" id="comment-matrix-wrap">
        <summary class="wl-small text-muted"><i class="bi bi-chevron-right gr-matrix-chev" aria-hidden="true"></i><?= _h('settings.comment_matrix_title') ?></summary>
        <small class="settings-hint d-block mt-2"><?= __('settings.shout_matrix_hint') ?></small>
        <div class="table-responsive mt-2"><table class="table table-dark table-sm gr-matrix" id="comment-matrix"></table></div>
    </details>
</div>

<div class="settings-section" id="section-reputation" data-group="content" data-title="<?= _h('settings.rep_heading') ?>">
    <h2 class="h5"><i class="bi bi-hand-thumbs-up"></i> <?= _h('settings.rep_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.rep_intro_1') ?>
    <br><?= __('settings.rep_intro_2') ?></small>
    <div class="row g-3">
        <?= settingSwitch('rep_enabled', on: 'rep_on', off: 'rep_off', label: 'rep_heading') ?>
        <?= settingChoice('rep_mode', 3, ['thumbs' => 'rep_mode_thumbs', 'stars' => 'rep_mode_stars']) ?>
        <?= settingChoice('rep_who_can_vote', 3, ['off' => 'rep_who_off', 'users' => 'rep_who_users', 'all' => 'rep_who_all'], label: 'rep_who', hint: 'rep_who_hint') ?>
        <?= settingSwitch('rep_show_in_results', on: 'rep_show_column', off: 'rep_show_info', label: 'rep_show') ?>
        <?= settingSwitch('rep_chip') ?>
        <?= settingNumber('rep_ban_keep_days') ?>
        <?= settingNumber('rep_min_votes') ?>
        <?= settingNumber('rep_anon_weight') ?>
        <?= settingNumber('rep_rate_per_hour') ?>
        <?= settingNumber('captcha_pts_vote', label: 'rep_captcha_pts_vote', hint: 'rep_captcha_pts_vote_hint') ?>
    </div>
</div>
