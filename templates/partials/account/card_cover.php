<?php if ($accCvOn && ($accMayCv || $accCvGroups || !empty($accMedia['cover']['has']))): ?>
<section class="account-card acc-card acc-media" id="acc-cover">
    <h2><?= _h('account.media_cover_head') ?></h2>
    <p class="acc-card-desc"><?= _h('account.card_cover_desc') ?></p>
    <div class="acc-cover-now<?= $accCover !== null ? ' has-cover' : '' ?><?= $accCover !== null && $accCover['zoom'] < 1 ? ' cv-zoomout' : '' ?> cv-overlay-<?= sanitize(userCoverOverlay($cfg)) ?>" id="acc-cover-now">
        <div class="cv-paint" aria-hidden="true"><div class="cv-shade"></div></div>
        <span class="acc-cover-empty"><?= _h('account.media_cover_none') ?></span>
        <span class="acc-cover-default"<?= $accCover !== null && !empty($accCover['default']) ? '' : ' hidden' ?>><?= _h('account.media_cover_default') ?></span>
    </div>
    <?= userCoverStyleBlock('#acc-cover-now', $accCover, $cfg) ?>
    <div class="acc-media-side acc-media-side-wide">
        <?php if ($accMayCv): ?>
        <div class="emote-drop acc-media-drop" tabindex="0" role="button" aria-label="<?= _h('account.media_drop_aria_cover') ?>">
            <i class="bi bi-image emote-drop-icon" aria-hidden="true"></i>
            <span class="emote-drop-main"><u><?= _h('account.media_drop_choose') ?></u> <?= _h('account.media_drop_or') ?></span>
            <span class="emote-drop-sub"><?= _h('account.media_drop_sub', ['kb' => langNumber($accMaxKb)]) ?></span>
            <input type="file" class="emote-drop-input" accept="image/jpeg,image/png,image/webp,image/gif" aria-label="<?= _h('account.media_drop_aria_cover') ?>">
        </div>
        <?php endif; ?>
        <div class="acc-media-acts">
            <?php if ($accMayCv): ?>
            <button type="button" class="btn btn-secondary btn-small acc-media-adjust"<?= $accMedia['cover']['has'] ? '' : ' hidden' ?>><i class="bi bi-arrows-move" aria-hidden="true"></i> <?= _h('account.media_adjust') ?></button>
            <?php endif; ?>
            <button type="button" class="btn btn-secondary btn-small acc-media-remove"<?= $accMedia['cover']['has'] ? '' : ' hidden' ?>><i class="bi bi-trash" aria-hidden="true"></i> <?= _h('account.media_remove') ?></button>
            <span class="acc-media-status" role="status" aria-live="polite"></span>
        </div>
    </div>
    <p class="text-muted acc-verify-note"><?= _h('account.media_cover_note') ?></p>
    <?php if (!$accMayCv): ?>
        <?php if ($accCvGroups): ?>
    <p class="text-muted acc-verify-note acc-cover-with"><?= __('account.media_cover_with', ['groups' => sanitize(implode(', ', $accCvGroups))]) ?></p>
        <?php endif; ?>
        <?php if (!empty($accMedia['cover']['has'])): ?>
    <p class="acc-perm-warn"><?= __('account.media_cover_kept') ?></p>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
