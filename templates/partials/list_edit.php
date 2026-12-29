<?php
$leFormats = richtextFormats($cfg, 'list');
$leCtx = listsContext($db, $cfg, currentUser($db));
$leVis = [
    'private' => ['icon' => 'bi-lock', 'ok' => true],
    'friends' => ['icon' => 'bi-people', 'ok' => !empty($leCtx['may_friends'])],
    'public'  => ['icon' => 'bi-globe2', 'ok' => !empty($leCtx['may_publish'])],
];
$leWhy = [];
if (($leCtx['public_why'] ?? '') === 'sharing_off') {
    $leWhy['sharing'] = __('lists.vis_why_sharing_off');
} else {
    if (($leCtx['friends_why'] ?? '') !== '') $leWhy['friends'] = __('lists.vis_why_' . $leCtx['friends_why']);
    if (($leCtx['public_why'] ?? '') !== '') $leWhy['public'] = __('lists.vis_why_' . $leCtx['public_why'], ['perm' => 'lists.public']);
}
?>
<div class="files-overlay" id="le-overlay" hidden data-desc-max="<?= (int)listsDescMax($cfg) ?>">
    <div class="files-box le-box" id="le-box" role="dialog" aria-modal="true" aria-labelledby="le-title">
        <div class="files-head" id="le-head">
            <h2 id="le-title"><?= _h('lists.edit_title') ?></h2>
            <span class="le-close-hint" id="le-close-hint" role="status" aria-live="polite" hidden></span>
            <button type="button" class="files-close" id="le-close" title="<?= _h('common.close') ?>" aria-label="<?= _h('common.close') ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
        <div class="files-body le-body" id="le-body">
            <div class="form-group" id="le-name-group">
                <label for="le-name" id="le-name-label"><?= _h('lists.edit_name') ?></label>
                <input type="text" id="le-name" maxlength="<?= (int)LIST_NAME_MAX ?>" autocomplete="off" aria-describedby="le-name-hint">
                <p class="form-hint" id="le-name-hint"><?= _h('lists.edit_name_hint') ?></p>
            </div>
            <div class="form-group" id="le-vis-group">
                <span class="le-vis-label" id="le-vis-label"><?= _h('lists.vis_label') ?></span>
                <div class="vis-seg" id="le-vis" role="radiogroup" aria-labelledby="le-vis-label">
                    <?php foreach ($leVis as $v => $o): ?>
                    <button type="button" class="btn btn-secondary btn-small vis-opt vis-opt-<?= $v ?>" id="le-vis-<?= $v ?>" role="radio"
                            aria-checked="false" tabindex="-1" data-vis="<?= $v ?>"<?= $o['ok'] ? '' : ' data-off="1" disabled' ?>><i class="bi <?= $o['icon'] ?>" aria-hidden="true"></i><span id="le-vis-<?= $v ?>-t"><?= _h('lists.vis_' . $v) ?></span></button>
                    <?php endforeach; ?>
                </div>
                <?php foreach (array_keys($leVis) as $v): ?>
                <p class="form-hint le-vis-means" id="le-vis-means-<?= $v ?>" data-vis="<?= $v ?>" hidden><?= _h('lists.vis_' . $v . '_hint') ?></p>
                <?php endforeach; ?>
                <?php foreach ($leWhy as $k => $line): ?>
                <p class="form-hint le-vis-why" id="le-vis-why-<?= $k ?>"><?= $line ?></p>
                <?php endforeach; ?>
                <p class="form-hint le-vis-hidden" id="le-vis-hidden" hidden><?= _h('lists.vis_section_hidden') ?>
                    <button type="button" class="btn btn-secondary btn-small" id="le-vis-show" title="<?= _h('lists.vis_show_title') ?>"><?= _h('lists.vis_show') ?></button></p>
            </div>
            <div class="form-group" id="le-desc-group">
                <label for="le-desc" id="le-desc-label"><?= _h('lists.edit_desc') ?></label>
                <div class="rt-editor" id="le-desc-editor">
                    <div class="rt-tabs" id="le-desc-tabs">
                        <button type="button" class="rt-tab active" data-rt="write" id="le-desc-tab-write"><?= _h('whitelist.write') ?></button>
                        <button type="button" class="rt-tab" data-rt="preview" id="le-desc-tab-preview"><?= _h('whitelist.preview') ?></button>
                        <span class="rt-counter" id="le-desc-count"></span>
                        <?php if (count($leFormats) > 1): ?>
                        <select id="le-desc-format" class="rt-format" title="<?= _h('whitelist.format_title') ?>">
                            <?php foreach ($leFormats as $lef): ?>
                            <option value="<?= sanitize($lef) ?>"><?= richtextFormatLabel($lef) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php else: ?>
                        <input type="hidden" id="le-desc-format" value="<?= sanitize($leFormats[0]) ?>">
                        <span class="rt-format-fixed" id="le-desc-format-fixed"><?= richtextFormatLabel($leFormats[0]) ?></span>
                        <?php endif; ?>
                    </div>
                    <?= richtextToolbar('le-desc', 'list', emojiPickerButton($db, $cfg, $baseUrl, 'list', 'le-desc-emoji')) ?>
                    <textarea id="le-desc" rows="7" maxlength="<?= (int)listDescSourceCap($cfg) ?>" placeholder="<?= _h('lists.edit_desc_ph') ?>"></textarea>
                    <div class="rt-preview rt-body" id="le-desc-preview" hidden></div>
                </div>
                <details class="rt-syntax-fold" id="le-desc-fold">
                    <summary id="le-desc-fold-summary"><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i><?= _h('rt.syntax_help') ?></summary>
                    <div class="form-hint" id="le-desc-syntax"></div>
                </details>
                <div class="form-hint" id="le-desc-help"></div>
                <p class="form-hint" id="le-desc-note"><?= _h('lists.edit_desc_note') ?></p>
            </div>
        </div>
        <div class="le-foot" id="le-foot">
            <span class="le-msg text-muted" id="le-msg" role="status" aria-live="polite"></span>
            <button type="button" class="btn btn-secondary btn-small" id="le-reload" hidden><?= _h('lists.edit_reload') ?></button>
            <span class="le-ask" id="le-ask" hidden>
                <span class="le-ask-q" id="le-ask-q"><?= _h('lists.edit_discard_q') ?></span>
                <button type="button" class="btn btn-secondary btn-small le-discard" id="le-discard"><?= _h('lists.edit_discard') ?></button>
                <button type="button" class="btn btn-secondary btn-small" id="le-keep"><?= _h('lists.edit_keep') ?></button>
            </span>
            <button type="button" class="btn btn-secondary btn-small" id="le-cancel"><?= _h('common.cancel') ?></button>
            <button type="button" class="btn btn-small" id="le-save"><?= _h('common.save') ?></button>
        </div>
    </div>
</div>
