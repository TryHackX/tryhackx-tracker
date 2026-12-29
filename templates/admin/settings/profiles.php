<div class="settings-section" id="section-favourites" data-group="profiles" data-title="<?= _h('settings.fav_heading') ?>">
    <h2 class="h5"><?= _h('settings.fav_heading') ?></h2>
    <p class="settings-hint mb-3"><?= __('settings.fav_intro') ?></p>
    <div class="row g-3">
        <?= settingSwitch('fav_enabled') ?>
        <?= settingNumber('fav_max_per_user', label: 'fav_max', hint: 'fav_max_hint') ?>
        <?= settingNumber('fav_bell_max') ?>
        <?= settingSwitch('fav_public_enabled', label: 'fav_public', hint: 'fav_public_hint') ?>
        <?= settingSwitch('fav_who_enabled', label: 'fav_who', hint: 'fav_who_hint') ?>
        <?= settingSwitch('profiles_enabled', label: 'profiles', hint: 'profiles_hint') ?>
        <?= settingSwitch('wl_submitter_public', label: 'wl_submitter', hint: 'wl_submitter_hint') ?>
    </div>
</div>

<?php
$pmAvSrc = userAvatarSourceRow($db, null);
$pmAvSha = strtolower((string)($cfg['avatar_default_sha'] ?? ''));
$pmCvSha = strtolower((string)($cfg['cover_default_sha'] ?? ''));
$pmState = [
    'avatar' => ['has' => $pmAvSrc !== null && userMediaValidSha($pmAvSha),
                 'src' => $pmAvSrc !== null ? userMediaUrl((string)$pmAvSrc['sha1'], 0, $baseUrl) : '',
                 'preview' => userMediaValidSha($pmAvSha) ? userMediaUrl($pmAvSha, 128, $baseUrl) : '',
                 'x' => (float)($cfg['avatar_default_x'] ?? 50), 'y' => (float)($cfg['avatar_default_y'] ?? 50),
                 'zoom' => (float)($cfg['avatar_default_zoom'] ?? 1)],
    'cover'  => ['has' => userMediaValidSha($pmCvSha),
                 'src' => userMediaValidSha($pmCvSha) ? userMediaUrl($pmCvSha, 0, $baseUrl) : '',
                 'x' => (float)($cfg['cover_default_x'] ?? 50), 'y' => (float)($cfg['cover_default_y'] ?? 50),
                 'zoom' => (float)($cfg['cover_default_zoom'] ?? 1)],
    'max_bytes' => userMediaMaxBytes($cfg), 'max_mp' => userMediaMaxMp($cfg),
    'cover_h' => userCoverHeight($cfg), 'cover_hm' => userCoverHeightMobile($cfg),
    'desk_w' => USER_COVER_DESKTOP_W, 'phone_w' => USER_COVER_PHONE_W,
];
?>
<div class="settings-section" id="section-profiles" data-group="profiles" data-title="<?= _h('settings.profiles_heading') ?>">
    <h2 class="h5"><i class="bi bi-person-badge"></i> <?= _h('settings.profiles_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.profiles_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('avatars_enabled', label: 'profiles_avatars', hint: 'profiles_avatars_hint') ?>
        <?= settingSwitch('covers_enabled', label: 'profiles_covers', hint: 'profiles_covers_hint') ?>
        <?= settingNumber('avatar_max_kb', label: 'profiles_max_kb', hint: 'profiles_max_kb_hint', vars: ['min' => USER_MEDIA_KB_MIN, 'max' => USER_MEDIA_KB_MAX,
            'eff' => langNumber(floor(userMediaMaxBytes($cfg) / 1024)), 'php' => sanitize((string)ini_get('upload_max_filesize'))]) ?>
        <?= settingNumber('avatar_max_mp', label: 'profiles_max_mp', hint: 'profiles_max_mp_hint', vars: ['min' => USER_MEDIA_MP_MIN, 'max' => USER_MEDIA_MP_MAX]) ?>
        <?= settingNumber('cover_height', label: 'profiles_cover_height', hint: 'profiles_cover_height_hint') ?>
        <?= settingNumber('cover_height_mobile', label: 'profiles_cover_height_mobile', hint: 'profiles_cover_height_mobile_hint') ?>
        <?= settingChoice('cover_overlay', 3, ['gradient' => 'profiles_overlay_gradient', 'darken' => 'profiles_overlay_darken', 'none' => 'profiles_overlay_none'], label: 'profiles_overlay', hint: 'profiles_overlay_hint') ?>
        <?= settingChoice('avatar_default', 3, ['generated' => 'profiles_default_generated', 'image' => 'profiles_default_image'], label: 'profiles_default_mode', hint: 'profiles_default_mode_hint') ?>
        <?= settingChoice('account_picture_side', 3, ['left' => 'account_side_left', 'right' => 'account_side_right']) ?>
        <?= settingChoice('account_cover_side', 3, ['left' => 'account_side_left', 'right' => 'account_side_right']) ?>
    </div>
    <script type="application/json" id="adm-media-data"<?= nonceAttr() ?>><?= json_encode($pmState, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_SLASHES) ?></script>
    <div class="row g-3 mt-1">
        <div class="col-md-6" data-setting="avatar_default_image">
            <label for="adm-media-avatar-file" class="form-label"><?= _h('settings.profiles_default_avatar') ?></label>
            <div class="adm-media" id="adm-media-avatar" data-kind="avatar">
                <div class="adm-media-preview adm-media-preview-avatar" id="adm-media-avatar-preview" aria-hidden="true"></div>
                <div class="adm-media-side">
                    <div class="ipl-drop ipl-drop-wide" id="adm-media-avatar-drop">
                        <i class="bi bi-image ipl-drop-icon"></i>
                        <span class="ipl-drop-main"><u><?= _h('settings.profiles_drop_choose') ?></u> <?= _h('settings.fa_drop_or') ?></span>
                        <span class="ipl-drop-sub"><?= _h('settings.profiles_drop_sub') ?></span>
                        <input type="file" class="ipl-drop-input" id="adm-media-avatar-file" accept="image/jpeg,image/png,image/webp,image/gif" aria-label="<?= _h('settings.profiles_drop_aria') ?>">
                    </div>
                    <div class="adm-media-acts">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="adm-media-avatar-adjust" hidden><i class="bi bi-arrows-move"></i> <?= _h('settings.profiles_adjust') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="adm-media-avatar-remove" hidden><i class="bi bi-trash"></i> <?= _h('settings.profiles_remove') ?></button>
                    </div>
                </div>
            </div>
            <small class="settings-hint"><?= __('settings.profiles_default_avatar_hint') ?></small>
        </div>
        <div class="col-md-6" data-setting="cover_default_image">
            <label for="adm-media-cover-file" class="form-label"><?= _h('settings.profiles_default_cover') ?></label>
            <div class="adm-media" id="adm-media-cover" data-kind="cover">
                <div class="adm-media-preview adm-media-preview-cover" id="adm-media-cover-preview" aria-hidden="true"></div>
                <div class="adm-media-side">
                    <div class="ipl-drop ipl-drop-wide" id="adm-media-cover-drop">
                        <i class="bi bi-image ipl-drop-icon"></i>
                        <span class="ipl-drop-main"><u><?= _h('settings.profiles_drop_choose') ?></u> <?= _h('settings.fa_drop_or') ?></span>
                        <span class="ipl-drop-sub"><?= _h('settings.profiles_drop_sub') ?></span>
                        <input type="file" class="ipl-drop-input" id="adm-media-cover-file" accept="image/jpeg,image/png,image/webp,image/gif" aria-label="<?= _h('settings.profiles_drop_aria') ?>">
                    </div>
                    <div class="adm-media-acts">
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="adm-media-cover-adjust" hidden><i class="bi bi-arrows-move"></i> <?= _h('settings.profiles_adjust') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="adm-media-cover-remove" hidden><i class="bi bi-trash"></i> <?= _h('settings.profiles_remove') ?></button>
                    </div>
                </div>
            </div>
            <small class="settings-hint"><?= __('settings.profiles_default_cover_hint') ?></small>
        </div>
    </div>
</div>

<div class="settings-section" id="section-profile-bio" data-group="profiles" data-title="<?= _h('settings.profile_bio_heading') ?>">
    <h2 class="h5"><i class="bi bi-card-text"></i> <?= _h('settings.profile_bio_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.profile_bio_intro', ['links' => PROFILE_BIO_MAX_LINKS, 'lines' => PROFILE_BIO_MAX_LINES]) ?></small>
    <div class="row g-3">
        <?= settingSwitch('profile_bio_enabled') ?>
        <?= settingNumber('profile_bio_max', vars: ['min' => PROFILE_BIO_MAX_MIN, 'max' => PROFILE_BIO_MAX_MAX]) ?>
    </div>
</div>

<div class="settings-section" id="section-profile-votes" data-group="profiles" data-title="<?= _h('settings.profile_votes_heading') ?>">
    <h2 class="h5"><i class="bi bi-hand-thumbs-up"></i> <?= _h('settings.profile_votes_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.profile_votes_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('profile_votes_enabled', label: 'profile_votes_heading', after: repEnabled($cfg) ? '' : settingHint(__('settings.profile_votes_rep_off'), 'd-block text-warning')) ?>
        <?= settingSwitch('who_votes_enabled') ?>
    </div>
</div>

<div class="settings-section" id="section-profile-descs" data-group="profiles" data-title="<?= _h('settings.profile_descs_heading') ?>">
    <h2 class="h5"><i class="bi bi-journal-text"></i> <?= _h('settings.profile_descs_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.profile_descs_intro') ?></small>
    <div class="row g-3">
        <?= settingSwitch('profile_descriptions_enabled', label: 'profile_descs_heading', hint: 'profile_votes_enabled_hint', after: contentEnabled($cfg) ? '' : settingHint(__('settings.profile_descs_content_off'), 'd-block text-warning')) ?>
    </div>
</div>

<div class="settings-section" id="section-lists" data-group="profiles" data-title="<?= _h('settings.lists_heading') ?>">
    <h2 class="h5"><?= _h('settings.lists_heading') ?></h2>
    <p class="settings-hint mb-3"><?= __('settings.lists_intro') ?></p>
    <div class="row g-3">
        <?= settingSwitch('lists_enabled', label: 'lists_heading') ?>
        <?= settingSwitch('lists_public_enabled', label: 'lists_public', hint: 'lists_public_hint') ?>
        <?= settingNumber('lists_max_per_user', label: 'lists_max', hint: 'lists_max_hint') ?>
        <?= settingNumber('lists_max_items', label: 'lists_items', hint: 'lists_items_hint') ?>
    </div>
    <div class="row g-3 mt-1">
        <?= settingNumber('lists_desc_max', vars: ['min' => LIST_DESC_MAX_MIN, 'max' => LIST_DESC_MAX_MAX]) ?>
        <?= settingSwitch('who_lists_enabled') ?>
    </div>
</div>
