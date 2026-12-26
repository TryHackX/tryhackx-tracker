<?php if ($accAvOn): ?>
<section class="account-card acc-card acc-media" id="acc-avatar">
    <h2><?= _h('account.media_avatar_head') ?></h2>
    <p class="acc-card-desc"><?= _h('account.card_avatar_desc') ?></p>
    <div class="acc-media-row">
        <div class="acc-media-now" aria-hidden="true">
            <?= userAvatarHtml($meUser, 64, $baseUrl, 'acc-av', $cfg) ?>
            <?= userAvatarHtml($meUser, 32, $baseUrl, 'acc-av', $cfg) ?>
            <?= userAvatarHtml($meUser, 24, $baseUrl, 'acc-av', $cfg) ?>
        </div>
        <div class="acc-media-side">
            <?php if ($accMayAv): ?>
            <div class="emote-drop acc-media-drop" tabindex="0" role="button" aria-label="<?= _h('account.media_drop_aria_avatar') ?>">
                <i class="bi bi-person-square emote-drop-icon" aria-hidden="true"></i>
                <span class="emote-drop-main"><u><?= _h('account.media_drop_choose') ?></u> <?= _h('account.media_drop_or') ?></span>
                <span class="emote-drop-sub"><?= _h('account.media_drop_sub', ['kb' => langNumber($accMaxKb)]) ?></span>
                <input type="file" class="emote-drop-input" accept="image/jpeg,image/png,image/webp,image/gif" aria-label="<?= _h('account.media_drop_aria_avatar') ?>">
            </div>
            <?php endif; ?>
            <div class="acc-media-acts">
                <?php if ($accMayAv): ?>
                <button type="button" class="btn btn-secondary btn-small acc-media-adjust"<?= $accMedia['avatar']['has'] ? '' : ' hidden' ?>><i class="bi bi-arrows-move" aria-hidden="true"></i> <?= _h('account.media_adjust') ?></button>
                <?php endif; ?>
                <button type="button" class="btn btn-secondary btn-small acc-media-remove"<?= $accMedia['avatar']['has'] ? '' : ' hidden' ?>><i class="bi bi-trash" aria-hidden="true"></i> <?= _h('account.media_remove') ?></button>
                <span class="acc-media-status" role="status" aria-live="polite"></span>
            </div>
        </div>
    </div>
    <p class="text-muted acc-verify-note"><?= _h('account.media_avatar_note') ?></p>
    <?php if (!$accMayAv): ?>
    <p class="acc-perm-warn"><?= $accWhyNot('profile.avatar', 'account.media_no_grant') ?></p>
    <?php endif; ?>
</section>
<?php endif; ?>
