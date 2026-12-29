<?php
$accBoxes = pmBoxCounts($db, (int)$meUser['id']);
$accTrashDays = (int)$accPeople['trash_days'];
?>
<div class="acc-pane" id="acc-pane-messages" role="tabpanel" aria-labelledby="acc-tab-messages" hidden>
    <h2 class="section-heading-spaced"><?= _h('account.tab_messages') ?></h2>
    <div id="account-messages" class="profile-section pm-wrap"
         data-trash-days="<?= $accTrashDays ?>">
        <div class="pm-left">
            <div class="profile-toolbar">
                <input type="text" class="profile-search" id="pm-search" maxlength="60" placeholder="<?= _h('pm.search_ph') ?>" aria-label="<?= _h('pm.search_ph') ?>" autocomplete="off">
                <button type="button" class="btn btn-small" id="pm-new"><?= _h('pm.new') ?></button>
            </div>
            <label class="search-check pm-search-deep" title="<?= _h('pm.search_deep_title') ?>"><input type="checkbox" id="pm-deep"><span class="search-check-box" aria-hidden="true"></span> <?= _h('pm.search_deep') ?></label>
            <div class="pm-new-row" id="pm-new-row" hidden>
                <input type="text" class="profile-search" id="pm-new-who" maxlength="32" placeholder="<?= _h('pm.new_ph') ?>" aria-label="<?= _h('pm.new_ph') ?>" autocomplete="off" list="pm-friends">
                <datalist id="pm-friends"></datalist>
                <button type="button" class="btn btn-small" id="pm-new-go"><?= _h('pm.new_go') ?></button>
            </div>
            <div class="rt-tabs pm-views" id="pm-views" role="tablist" aria-label="<?= _h('pm.views_label') ?>">
                <button type="button" class="rt-tab active" id="pm-view-inbox" data-view="inbox" role="tab" aria-selected="true" aria-controls="pm-threads"><i class="bi bi-inbox" aria-hidden="true"></i> <?= _h('pm.view_inbox') ?> <span class="pm-unread-badge pm-view-unread"<?= $accBoxes['unread_inbox'] ? '' : ' hidden' ?>><span class="pm-sr"><?= _h('pm.unread_sr') ?></span><span class="pm-view-unread-n"><?= (int)$accBoxes['unread_inbox'] ?></span></span></button>
                <button type="button" class="rt-tab" id="pm-view-archive" data-view="archive" role="tab" aria-selected="false" aria-controls="pm-threads"><i class="bi bi-archive" aria-hidden="true"></i> <?= _h('pm.view_archive') ?> <span class="pm-view-n">(<?= (int)$accBoxes['archive'] ?>)</span> <span class="pm-unread-badge pm-view-unread"<?= $accBoxes['unread_archive'] ? '' : ' hidden' ?>><span class="pm-sr"><?= _h('pm.unread_sr') ?></span><span class="pm-view-unread-n"><?= (int)$accBoxes['unread_archive'] ?></span></span></button>
                <button type="button" class="rt-tab" id="pm-view-trash" data-view="trash" role="tab" aria-selected="false" aria-controls="pm-threads"<?= ($accTrashDays > 0 || $accBoxes['trash'] > 0) ? '' : ' hidden' ?>><i class="bi bi-trash" aria-hidden="true"></i> <?= _h('pm.view_trash') ?> <span class="pm-view-n">(<?= (int)$accBoxes['trash'] ?>)</span></button>
            </div>
            <p class="text-muted pm-view-note" id="pm-note-archive" hidden><?= _h($accPeople['archive_returns'] ? 'pm.note_archive' : 'pm.note_archive_stays') ?></p>
            <div class="pm-view-note pm-trash-note" id="pm-note-trash" hidden>
                <span class="text-muted"><?= $accTrashDays > 0 ? _h($accTrashDays === 1 ? 'pm.note_trash_one' : 'pm.note_trash_many', ['days' => $accTrashDays]) : _h('pm.note_trash_none') ?></span>
                <button type="button" class="btn btn-danger-soft btn-small" id="pm-empty-trash"><i class="bi bi-trash" aria-hidden="true"></i> <?= _h('pm.empty_trash') ?></button>
            </div>
            <div class="pm-list" id="pm-threads" role="tabpanel" aria-labelledby="pm-view-inbox"></div>
        </div>
        <div class="pm-right" id="pm-thread" hidden></div>
    </div>
    <p class="text-muted pm-note"><?= __('pm.note', ['n' => (int)$accPeople['max_per_day']]) ?></p>

    <div class="files-overlay" id="pmreport-overlay" hidden>
        <div class="files-box pmreport-box" role="dialog" aria-modal="true" aria-labelledby="pmreport-title">
            <div class="files-head">
                <h2 id="pmreport-title"><?= _h('pm.report_head') ?></h2>
                <button type="button" class="files-close" id="pmreport-close" title="<?= _h('common.close') ?>" aria-label="<?= _h('common.close') ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
            </div>
            <div class="files-body">
                <p class="text-muted pmreport-note"><?= __('pm.report_note') ?></p>
                <textarea id="pmreport-why" class="pm-input" rows="3" maxlength="500" placeholder="<?= _h('pm.report_ph') ?>" aria-label="<?= _h('pm.report_ph') ?>"></textarea>
                <div class="pmreport-acts">
                    <button type="button" class="btn btn-small" id="pmreport-go"><?= _h('pm.report_send') ?></button>
                    <span class="text-muted" id="pmreport-msg" role="status"></span>
                </div>
            </div>
        </div>
    </div>

    <template id="pm-editor-tpl">
        <div class="rt-editor pm-editor">
            <div class="rt-tabs">
                <button type="button" class="rt-tab active" data-rt="write"><?= _h('whitelist.write') ?></button>
                <button type="button" class="rt-tab" data-rt="preview"><?= _h('whitelist.preview') ?></button>
                <span class="rt-counter" id="pm-body-count"></span>
                <?php $pmFormats = richtextFormats($cfg, 'message'); ?>
                <?php if (count($pmFormats) > 1): ?>
                <select id="pm-body-format" class="rt-format" title="<?= _h('whitelist.format_title') ?>">
                    <?php foreach ($pmFormats as $pmf): ?>
                    <option value="<?= sanitize($pmf) ?>"><?= richtextFormatLabel($pmf) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php else: ?>
                <input type="hidden" id="pm-body-format" value="<?= sanitize($pmFormats[0]) ?>">
                <span class="rt-format-fixed"><?= richtextFormatLabel($pmFormats[0]) ?></span>
                <?php endif; ?>
            </div>
            <?= richtextToolbar('pm-body', 'full', emojiPickerButton($db, $cfg, $baseUrl, 'message', 'pm-body-emoji')) ?>
            <textarea id="pm-body" class="pm-input" rows="6" maxlength="<?= (int)$accPeople['max_chars'] ?>" placeholder="<?= _h('js.pm.write_ph') ?>" aria-label="<?= _h('js.pm.write_ph') ?>"></textarea>
            <div class="rt-preview rt-body" id="pm-body-preview" hidden></div>
        </div>
        <details class="rt-syntax-fold">
            <summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i><?= _h('rt.syntax_help') ?></summary>
            <div class="form-hint" id="pm-body-syntax"></div>
        </details>
        <div class="form-hint" id="pm-body-help"></div>
    </template>
</div>
