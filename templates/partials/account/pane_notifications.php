<div class="acc-pane" id="acc-pane-notifications" role="tabpanel" aria-labelledby="acc-tab-notifications" hidden>
<h2 class="section-heading-spaced"><?= _h('account.notifications') ?>
    <span class="acc-notif-tools">
        <button type="button" class="btn btn-secondary btn-small" id="acc-mark-all"><?= _h('account.mark_all') ?></button>
        <button type="button" class="btn btn-danger-soft btn-small" id="acc-delete-read" title="<?= _h('account.delete_read_title') ?>"><?= _h('account.delete_read') ?></button>
    </span></h2>
<div id="acc-notifications"><span class="text-muted"><?= _h('common.loading') ?></span></div>
<div class="trans-pagination acc-notif-pagination" id="acc-notif-pagination"></div>
<p class="text-muted acc-notif-note"><?= _h('account.notif_note') ?></p>
<?php if (commentsEnabled($cfg) && commentCan($db, $cfg, $meUser, 'comment.view')): ?>
<?php $accCmPrefs = commentNotifyPrefs($meUser); ?>
<div class="acc-comment-prefs" id="acc-comment-prefs">
    <h3 class="acc-comment-prefs-head" id="acc-comment-prefs-head"><i class="bi bi-chat-left-text" aria-hidden="true"></i> <?= _h('account.comment_prefs_head') ?></h3>
    <p class="text-muted acc-pref-note" id="acc-comment-prefs-note"><?= _h('account.comment_prefs_note') ?></p>
    <?php foreach (['mine', 'desc', 'thread', 'mention', 'reply'] as $accCmKey): ?>
    <label class="search-check acc-check acc-comment-pref"><input type="checkbox" id="acc-cm-<?= $accCmKey ?>" data-pref="<?= $accCmKey ?>"<?= !empty($accCmPrefs[$accCmKey]) ? ' checked' : '' ?>><span class="search-check-box" aria-hidden="true"></span>
        <span id="acc-cm-<?= $accCmKey ?>-label"><?= _h('account.comment_pref_' . $accCmKey) ?></span></label>
    <?php endforeach; ?>
</div>
<?php endif; ?>
</div>
