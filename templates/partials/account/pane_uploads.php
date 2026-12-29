<div class="acc-pane" id="acc-pane-uploads" role="tabpanel" aria-labelledby="acc-tab-uploads" hidden>
    <h2 class="section-heading-spaced"><?= _h('account.tab_uploads') ?></h2>
    <div id="account-uploads" class="profile-section"
         data-magnet="<?= userCan($db, $cfg, 'index.magnet') ? '1' : '0' ?>"
         data-may-publish="<?= $accFav['uploads_pub'] ? '1' : '0' ?>"
         data-announce="<?= sanitize($cfg['announce_url'] ?? '') ?>"
         data-announce-https="<?= sanitize($cfg['announce_url_https'] ?? '') ?>"
         data-announce-extra="<?= sanitize(implode(' ', $accExtra)) ?>"
         data-empty-text="<?= _h('account.uploads_none') ?>">
        <div class="profile-toolbar">
            <input type="text" class="profile-search" id="au-search" maxlength="120" placeholder="<?= _h('profile.search_ph') ?>" aria-label="<?= _h('profile.search_ph') ?>" autocomplete="off">
            <select id="au-status" title="<?= _h('profile.status') ?>">
                <option value=""><?= _h('profile.status_any') ?></option>
                <option value="live"><?= _h('profile.status_live') ?></option>
                <option value="waiting"><?= _h('profile.status_waiting') ?></option>
                <option value="refused"><?= _h('profile.status_refused') ?></option>
                <option value="blocked"><?= _h('profile.status_blocked') ?></option>
            </select>
            <select id="au-sort" title="<?= _h('profile.sort') ?>">
                <option value="added:desc"><?= _h('profile.sort_added') ?></option>
                <option value="name:asc"><?= _h('profile.sort_name') ?></option>
                <option value="size:desc"><?= _h('profile.sort_size') ?></option>
                <option value="seeders:desc"><?= _h('profile.sort_seeders') ?></option>
            </select>
            <span class="profile-total" id="au-total"></span>
        </div>
        <?php if ($accFav['uploads_blocked']): ?>
        <p class="acc-perm-warn"><?= $accWhyNot('uploads.public', 'account.uploads_not_shown') ?></p>
        <?php endif; ?>
        <div class="profile-list" id="au-list"></div>
        <div class="trans-pagination" id="au-pager"></div>
    </div>
</div>
