<div class="settings-section" id="section-formats" data-group="formatting" data-title="<?= _h('settings.formats_title') ?>">
    <h2 class="h5"><i class="bi bi-fonts"></i> <?= _h('settings.formats_title') ?></h2>
    <p class="settings-hint mb-2"><?= _h('settings.formats_subtitle') ?></p>
    <div class="table-responsive">
        <table class="table table-sm table-dark align-middle mb-1 rtf-table">
            <thead>
                <tr>
                    <th><?= _h('settings.formats_place') ?></th>
                    <?php foreach (richtextRichFormats() as $rtfF): ?>
                    <th class="text-center"><?= richtextFormatLabel($rtfF) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach (array_merge(['description'], richtextPlaces()) as $rtfPlace):
                    $rtfOn = $rtfPlace === 'description'
                        ? array_values(array_filter(richtextRichFormats(), fn($f) => ($cfg['desc_allow_' . $f] ?? '1') === '1'))
                        : richtextFormats($cfg, $rtfPlace); ?>
                <tr class="rtf-row" data-setting="<?= $rtfPlace === 'description' ? 'desc_allow_flarum' : 'rt_formats_' . $rtfPlace ?>">
                    <td>
                        <?= _h('settings.formats_' . $rtfPlace) ?><br>
                        <small class="settings-hint"><?= _h('settings.formats_' . $rtfPlace . '_hint') ?></small>
                        <?php if ($rtfPlace === 'description'): ?>
                        <?php foreach (richtextRichFormats() as $rtfF): ?>
                        <input type="hidden" class="rtf-bool" data-format="<?= $rtfF ?>" name="desc_allow_<?= $rtfF ?>" value="<?= in_array($rtfF, $rtfOn, true) ? '1' : '0' ?>">
                        <?php endforeach; ?>
                        <?php else: ?>
                        <input type="hidden" class="rtf-csv" name="rt_formats_<?= $rtfPlace ?>" value="<?= sanitize(implode(',', $rtfOn)) ?>">
                        <?php endif; ?>
                    </td>
                    <?php foreach (richtextRichFormats() as $rtfF): ?>
                    <td class="text-center">
                        <input type="checkbox" class="form-check-input rtf-check" value="<?= $rtfF ?>" <?= in_array($rtfF, $rtfOn, true) ? 'checked' : '' ?>
                               aria-label="<?= _h('settings.formats_' . $rtfPlace) ?>: <?= richtextFormatLabel($rtfF) ?>">
                    </td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <small class="settings-hint d-block"><?= _h('settings.formats_note') ?></small>
    <div class="row g-3 mt-1">
        <?= settingChoice('rt_youtube', 6, settingWordsFor('rt_youtube')) ?>
        <?= settingSwitch('rt_magnet_self_show', 6, on: 'rt_magnet_self_keep', off: 'rt_magnet_self_hide') ?>
        <?= settingSwitch('rt_video_files', 6, on: 'rt_video_files_play', off: 'rt_video_files_link') ?>
        <?= settingChoice('rt_foreign_images', 6, settingWordsFor('rt_foreign_images')) ?>
        <?= settingText('rt_image_hosts', 6, placeholder: __('settings.content_trusted_domains_ph')) ?>
    </div>
</div>

<div class="settings-section" id="section-images" data-group="formatting" data-title="<?= _h('settings.images_title') ?>">
    <h2 class="h5"><i class="bi bi-image"></i> <?= _h('settings.images_title') ?></h2>
    <p class="settings-hint mb-2"><?= _h('settings.images_subtitle') ?></p>
    <div class="row g-3">
        <?= settingNumber('images_max_mb') ?>
        <?= settingNumber('images_max_edge') ?>
        <?= settingNumber('images_max_mpx') ?>
        <?= settingNumber('images_webp_quality') ?>
        <?= settingNumber('images_per_day') ?>
        <?= settingNumber('images_per_day_mb') ?>
        <?= settingNumber('images_quota_mb', hint: 'images_per_day_hint') ?>
        <?= settingNumber('images_unused_hours') ?>
        <?= settingNumber('images_sweep_max_pct') ?>
        <?= settingNumber('images_files_mb') ?>
        <?= settingNumber('media_decode_max') ?>
        <?= settingSwitch('images_gallery_enabled') ?>
    </div>
    <div class="mt-3 settings-places">
        <h3 class="mb-1 h6"><?= _h('settings.images_places_h') ?></h3>
        <p class="settings-hint mb-2"><?= _h('settings.images_places_hint') ?></p>
        <div class="table-responsive">
            <table class="table table-dark table-sm align-middle mb-0">
                <thead><tr><th><?= _h('settings.images_places_where') ?></th><th><?= _h('settings.images_places_max') ?></th><th><?= _h('settings.images_places_who') ?></th></tr></thead>
                <tbody>
                <tr data-setting="images_in_pm">
                    <td><label for="set-images_in_pm"><?= _h('settings.images_in_pm') ?></label></td>
                    <td><input id="set-images_in_pm" type="number" class="form-control form-control-sm bg-dark text-light border-secondary" name="images_in_pm" value="<?= sanitize($cfg['images_in_pm'] ?? '4') ?>" min="0" max="10"></td>
                    <td class="settings-hint"><?= _h('settings.images_in_pm_who') ?></td>
                </tr>
                <tr data-setting="images_in_shout">
                    <td><label for="set-images_in_shout"><?= _h('settings.images_in_shout') ?></label></td>
                    <td><input id="set-images_in_shout" type="number" class="form-control form-control-sm bg-dark text-light border-secondary" name="images_in_shout" value="<?= sanitize($cfg['images_in_shout'] ?? '1') ?>" min="0" max="10"></td>
                    <td class="settings-hint"><?= _h('settings.images_in_shout_who') ?></td>
                </tr>
                <tr data-setting="images_in_bio">
                    <td><label for="set-images_in_bio"><?= _h('settings.images_in_bio') ?></label></td>
                    <td><input id="set-images_in_bio" type="number" class="form-control form-control-sm bg-dark text-light border-secondary" name="images_in_bio" value="<?= sanitize($cfg['images_in_bio'] ?? '2') ?>" min="0" max="10"></td>
                    <td class="settings-hint"><?= _h('settings.images_in_shout_who') ?></td>
                </tr>
                <tr data-setting="images_in_list">
                    <td><label for="set-images_in_list"><?= _h('settings.images_in_list') ?></label></td>
                    <td><input id="set-images_in_list" type="number" class="form-control form-control-sm bg-dark text-light border-secondary" name="images_in_list" value="<?= sanitize($cfg['images_in_list'] ?? '4') ?>" min="0" max="10"></td>
                    <td class="settings-hint"><?= _h('settings.images_in_list_who') ?></td>
                </tr>
                <tr data-setting="images_in_mod">
                    <td><label for="set-images_in_mod"><?= _h('settings.images_in_mod') ?></label></td>
                    <td><input id="set-images_in_mod" type="number" class="form-control form-control-sm bg-dark text-light border-secondary" name="images_in_mod" value="<?= sanitize($cfg['images_in_mod'] ?? '4') ?>" min="0" max="10"></td>
                    <td class="settings-hint"><?= _h('settings.images_in_mod_who') ?></td>
                </tr>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="settings-section" id="section-comment-images" data-group="formatting" data-title="<?= _h('settings.cimg_title') ?>">
    <h2 class="h5"><i class="bi bi-chat-left-text"></i> <?= _h('settings.cimg_title') ?></h2>
    <p class="settings-hint mb-2"><?= _h('settings.cimg_subtitle') ?></p>
    <div class="row g-3">
        <?= settingSwitch('comment_images_upload') ?>
        <?= settingSwitch('comment_images_links') ?>
        <?= settingNumber('comment_images_max') ?>
        <?= settingNumber('comment_image_max_mb') ?>
        <?= settingNumber('comment_thumb_h') ?>
        <?= settingNumber('comment_thumb_w') ?>
    </div>
</div>
