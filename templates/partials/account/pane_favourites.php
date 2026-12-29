<div class="acc-pane" id="acc-pane-favourites" role="tabpanel" aria-labelledby="acc-tab-favourites" hidden>
    <h2 class="section-heading-spaced"><?= _h('account.tab_favourites') ?></h2>
    <div id="account-fav" class="profile-section"
         data-magnet="<?= userCan($db, $cfg, 'index.magnet') ? '1' : '0' ?>"
         data-announce="<?= sanitize($cfg['announce_url'] ?? '') ?>"
         data-announce-https="<?= sanitize($cfg['announce_url_https'] ?? '') ?>"
         data-announce-extra="<?= sanitize(implode(' ', $accExtra)) ?>"
         data-empty-text="<?= _h('account.fav_none') ?>">
        <div class="profile-toolbar">
            <input type="text" class="profile-search" id="af-search" maxlength="120" placeholder="<?= _h('profile.search_ph') ?>" aria-label="<?= _h('profile.search_ph') ?>" autocomplete="off">
            <select id="af-sort" title="<?= _h('profile.sort') ?>">
                <option value="added:desc"><?= _h('profile.sort_added') ?></option>
                <option value="name:asc"><?= _h('profile.sort_name') ?></option>
                <option value="size:desc"><?= _h('profile.sort_size') ?></option>
                <option value="seeders:desc"><?= _h('profile.sort_seeders') ?></option>
            </select>
            <?php if ($mayFileSearch): ?>
            <label class="search-check" title="<?= _h('search.files_title') ?>"><input type="checkbox" id="af-files" checked><span class="search-check-box" aria-hidden="true"></span> <?= _h('search.files') ?></label>
            <?php endif; ?>
            <span class="profile-total" id="af-total"></span>
        </div>
        <div class="profile-list" id="af-list"></div>
        <div class="trans-pagination" id="af-pager"></div>
    </div>
</div>
