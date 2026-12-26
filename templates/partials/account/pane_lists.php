<div class="acc-pane" id="acc-pane-lists" role="tabpanel" aria-labelledby="acc-tab-lists" hidden>
    <h2 class="section-heading-spaced"><?= _h('account.tab_lists') ?></h2>
    <div id="account-lists" class="profile-section"
         data-magnet="<?= userCan($db, $cfg, 'index.magnet') ? '1' : '0' ?>"
         data-share="<?= (($cfg['search_share_enabled'] ?? '1') === '1' && profilesEnabled($cfg)) ? '1' : '0' ?>"
         data-may-publish="<?= $accLists['may_publish'] ? '1' : '0' ?>"
         data-announce="<?= sanitize($cfg['announce_url'] ?? '') ?>"
         data-announce-https="<?= sanitize($cfg['announce_url_https'] ?? '') ?>"
         data-announce-extra="<?= sanitize(implode(' ', $accExtra)) ?>">
        <div class="profile-toolbar">
            <input type="text" class="profile-search" id="ul-search" maxlength="80" placeholder="<?= _h('lists.search_ph') ?>" aria-label="<?= _h('lists.search_ph') ?>" autocomplete="off">
            <label class="search-check" title="<?= _h('lists.find_items_title') ?>"><input type="checkbox" id="ul-items"><span class="search-check-box" aria-hidden="true"></span> <?= _h('lists.find_items') ?></label>
            <?php if ($mayFileSearch): ?>
            <label class="search-check" title="<?= _h('search.files_title') ?>"><input type="checkbox" id="ul-files"><span class="search-check-box" aria-hidden="true"></span> <?= _h('search.files') ?></label>
            <?php endif; ?>
            <button type="button" class="btn btn-small" id="ul-new"><?= _h('lists.new') ?></button>
            <span class="profile-total" id="ul-total"></span>
        </div>
        <p class="text-muted lists-intro"><?= __('lists.intro') ?></p>
        <div class="lists-cards" id="ul-cards"></div>
    </div>
</div>
<?php include __DIR__ . '/../list_edit.php'; ?>
