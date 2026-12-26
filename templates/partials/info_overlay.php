<?php
$ioViewer = currentUser($db);
$ioFav    = $favCtx ?? favContext($db, $cfg, $ioViewer);
$ioWhoSecs = whoSections($db, $cfg, $ioViewer);
$ioWho    = in_array(true, $ioWhoSecs, true);
$ioShare  = ($cfg['search_share_enabled'] ?? '1') === '1';
$ioLists  = listsContext($db, $cfg, $ioViewer);
?>
<div class="files-overlay" id="info-overlay" hidden
     data-files-mode="<?= sanitize(indexFilesMode($cfg)) ?>"
     data-can-files="<?= userCan($db, $cfg, 'index.files') ? '1' : '0' ?>"
     data-fav="<?= !empty($ioFav['may_use']) ? '1' : '0' ?>"
     data-fav-who="<?= $ioWho ? '1' : '0' ?>"
     data-lists="<?= !empty($ioLists['may_use']) ? '1' : '0' ?>"
     data-resize="<?= ($cfg['info_resize'] ?? '1') === '1' && userCan($db, $cfg, 'info.resize') ? '1' : '0' ?>"
     data-fold="<?= max(0, min(5000, (int)($cfg['info_desc_fold'] ?? 640))) ?>"
     data-rows="<?= ($cfg['rows_open_info'] ?? '1') === '1' ? '1' : '0' ?>">
    <div class="files-box info-box" role="dialog" aria-modal="true" aria-labelledby="info-title">
        <div class="files-head">
            <h2 id="info-title"><?= _h('search.details') ?></h2>
<?php if (($cfg['info_steps'] ?? '1') === '1'): ?>
            <span class="info-steps" id="info-steps" hidden>
                <button type="button" class="search-share ic-btn" data-step="-1" aria-label="<?= _h('search.step_back') ?>" data-tip="<?= _h('search.step_back') ?>"><i class="bi bi-chevron-left" aria-hidden="true"></i><span class="info-step-word"><?= _h('search.step_back_short') ?></span></button>
                <button type="button" class="search-share ic-btn" data-step="1" aria-label="<?= _h('search.step_on') ?>" data-tip="<?= _h('search.step_on') ?>"><span class="info-step-word"><?= _h('search.step_on_short') ?></span><i class="bi bi-chevron-right" aria-hidden="true"></i></button>
            </span>
<?php endif; ?>
            <span class="info-acts" id="info-acts"></span>
<?php if ($ioShare): ?>
            <button type="button" class="search-share share-btn info-share ic-btn" id="info-share"
                    aria-label="<?= _h('search.share') ?>" data-tip="<?= _h('search.share_one_title') ?>"><i class="bi bi-share" aria-hidden="true"></i></button>
<?php endif; ?>
            <button type="button" class="files-close ic-btn" id="info-close" aria-label="<?= _h('common.close') ?>" data-tip="<?= _h('common.close') ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
        <div class="files-body" id="info-body"></div>
    </div>
</div>

<?php if (!empty($ioLists['enabled'])): ?>
<div class="files-overlay" id="list-overlay" hidden>
    <div class="files-box lo-box" role="dialog" aria-modal="true" aria-labelledby="lo-title">
        <div class="files-head">
            <h2 id="lo-title"></h2>
            <button type="button" class="files-close" id="lo-close" title="<?= _h('common.close') ?>" aria-label="<?= _h('common.close') ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
        <div class="files-body" id="lo-body"></div>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($ioLists['may_use'])): ?>
<div class="files-overlay" id="lp-overlay" hidden>
    <div class="files-box lp-box" role="dialog" aria-modal="true" aria-labelledby="lp-title">
        <div class="files-head">
            <h2 id="lp-title"><?= _h('lists.pick_title') ?></h2>
            <button type="button" class="files-close" id="lp-close" title="<?= _h('common.close') ?>" aria-label="<?= _h('common.close') ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
        <div class="files-body">
            <div class="lp-find">
                <input type="text" class="profile-search" id="lp-new-name" maxlength="80" placeholder="<?= _h('lists.find_or_new_ph') ?>" aria-label="<?= _h('lists.find_or_new_ph') ?>" autocomplete="off">
                <button type="button" class="btn btn-small" id="lp-new-go" hidden><?= _h('lists.new') ?></button>
            </div>
            <div id="lp-body"></div>
            <div class="trans-pagination lp-pager" id="lp-pager"></div>
            <div class="lp-msg text-muted" id="lp-msg" role="status"></div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (pmEnabled($cfg) || friendsEnabled($cfg)): ?>
<div class="files-overlay" id="block-overlay" hidden>
    <div class="files-box bk-box" role="dialog" aria-modal="true" aria-labelledby="bk-title">
        <div class="files-head">
            <h2 id="bk-title"><?= _h('people.block_title') ?> <span class="text-muted" id="bk-who"></span></h2>
            <button type="button" class="files-close" id="bk-close" title="<?= _h('common.close') ?>" aria-label="<?= _h('common.close') ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
        <div class="files-body">
            <p class="text-muted"><?= __('people.block_body') ?></p>
            <label class="search-check acc-check"><input type="checkbox" id="bk-hide"><span class="search-check-box" aria-hidden="true"></span>
                <span><?= _h('people.block_hide_label') ?></span></label>
            <p class="text-muted acc-verify-note"><?= __('people.block_hide_hint') ?></p>
            <button type="button" class="btn btn-small" id="bk-go"><?= _h('people.block_go') ?></button>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($ioWho): ?>
<?php $ioWhoMode = repMode($cfg) === 'stars' ? 'stars' : 'thumbs'; ?>
<div class="files-overlay" id="who-overlay" hidden>
    <div class="files-box" role="dialog" aria-modal="true" aria-labelledby="who-title">
        <div class="files-head">
            <h2 id="who-title"><?= _h('js.fav.who') ?></h2>
            <button type="button" class="files-close" id="who-close" title="<?= _h('common.close') ?>" aria-label="<?= _h('common.close') ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
        <div class="files-body" id="who-body">
<?php foreach ($ioWhoSecs as $ioSec => $ioOpen): if (!$ioOpen) continue; ?>
<?php     $ioSecTitle = $ioSec === 'votes' ? 'who.votes_' . $ioWhoMode : 'who.' . $ioSec; ?>
            <section class="who-sec" id="who-sec-<?= $ioSec ?>" data-sec="<?= $ioSec ?>"<?= $ioSec === 'votes' ? ' data-mode="' . $ioWhoMode . '"' : '' ?> aria-labelledby="who-<?= $ioSec ?>-title">
                <div class="who-sec-head">
                    <h3 class="who-sec-title" id="who-<?= $ioSec ?>-title"><?= _h($ioSecTitle) ?></h3>
                    <span class="who-sec-count text-muted" id="who-<?= $ioSec ?>-count" aria-live="polite" data-lang-keep></span>
                    <input type="text" class="profile-search who-sec-search" id="who-<?= $ioSec ?>-search" maxlength="<?= (int)WHO_SEARCH_MAX ?>"
                           placeholder="<?= _h('who.search_' . $ioSec) ?>" aria-label="<?= _h('who.search_' . $ioSec) ?>" autocomplete="off" hidden>
                </div>
                <div class="who-sec-body" id="who-<?= $ioSec ?>-body" data-lang-keep></div>
                <button type="button" class="btn btn-secondary btn-small who-more" id="who-<?= $ioSec ?>-more" data-lang-keep hidden></button>
            </section>
<?php endforeach; ?>
            <p class="text-muted who-why" id="who-why"><?= _h('who.why') ?></p>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (contentEnabled($cfg)): ?>
<?php $ioFormats = richtextFormats($cfg); ?>
<template id="info-desc-tpl">
<div class="info-desc-editor" id="info-desc-editor">
<?php if (($cfg['wl_allow_source_url'] ?? '0') === '1'): ?>
    <div class="form-group">
        <label for="info-desc-source"><?= _h('search.desc_source') ?></label>
        <input type="url" id="info-desc-source" maxlength="500" placeholder="https://example.org/torrents/12345">
    </div>
<?php endif; ?>
<?php if (($cfg['wl_allow_description'] ?? '0') === '1'): ?>
    <div class="form-group">
        <label for="info-desc"><?= _h('whitelist.desc') ?></label>
        <div class="rt-editor">
            <div class="rt-tabs">
                <button type="button" class="rt-tab active" data-rt="write"><?= _h('whitelist.write') ?></button>
                <button type="button" class="rt-tab" data-rt="preview"><?= _h('whitelist.preview') ?></button>
                <span class="rt-counter" id="info-desc-count"></span>
                <?php if (count($ioFormats) > 1): ?>
                <select id="info-desc-format" class="rt-format" title="<?= _h('whitelist.format_title') ?>">
                    <?php foreach ($ioFormats as $iof): ?>
                    <option value="<?= sanitize($iof) ?>"><?= richtextFormatLabel($iof) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php else: ?>
                <input type="hidden" id="info-desc-format" value="<?= sanitize($ioFormats[0]) ?>">
                <span class="rt-format-fixed"><?= richtextFormatLabel($ioFormats[0]) ?></span>
                <?php endif; ?>
            </div>
            <?= richtextToolbar('info-desc', 'full', emojiPickerButton($db, $cfg, $baseUrl, 'description', 'info-desc-emoji')) ?>
            <textarea id="info-desc" rows="6" data-limit="<?= (int)richtextMaxChars($cfg) ?>" placeholder="<?= _h('whitelist.desc_ph') ?>"></textarea>
            <div class="rt-preview rt-body" id="info-desc-preview" hidden></div>
        </div>
        <?php if (imagesMayUpload($db, $cfg, $ioViewer)): ?>
        <?php $imgFor = 'info-desc'; include __DIR__ . '/images_bar.php'; ?>
        <?php endif; ?>
        <details class="rt-syntax-fold">
    <summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i><?= _h('rt.syntax_help') ?></summary>
    <div class="form-hint" id="info-desc-syntax"></div>
</details>
        <div class="form-hint" id="info-desc-help"></div>
    </div>
<?php endif; ?>
<?php if (($cfg['wl_content_review'] ?? '1') === '1'): ?>
    <p class="form-hint"><?= __('whitelist.review_note') ?></p>
<?php endif; ?>
    <p class="form-hint info-desc-public" id="info-desc-public"><?= contentPublicLine($ioViewer, $baseUrl) ?></p>
    <div class="info-desc-foot">
        <button type="button" class="btn btn-small" id="info-desc-send"><?= _h('search.desc_send') ?></button>
        <button type="button" class="btn btn-secondary btn-small" id="info-desc-cancel"><?= _h('common.cancel') ?></button>
        <span class="text-muted info-desc-msg" id="info-desc-msg" aria-live="polite"></span>
    </div>
</div>
</template>
<?php endif; ?>
