<div class="acc-pane" id="acc-pane-members" role="tabpanel" aria-labelledby="acc-tab-members" hidden>
    <h2 class="section-heading-spaced"><?= _h('people.dir_h1') ?></h2>
    <div id="member-directory" class="profile-section">
        <p class="text-muted lists-intro"><?= __('people.dir_intro') ?></p>
        <div class="profile-toolbar">
            <input type="text" class="profile-search" id="dir-search" maxlength="60" placeholder="<?= _h('people.dir_search_ph') ?>" aria-label="<?= _h('people.dir_search_ph') ?>" autocomplete="off">
            <select id="dir-sort" title="<?= _h('profile.sort') ?>">
                <option value="name:asc"><?= _h('people.dir_sort_name') ?></option>
                <option value="name:desc"><?= _h('people.dir_sort_name_desc') ?></option>
                <option value="since:desc"><?= _h('people.dir_sort_new') ?></option>
                <option value="since:asc"><?= _h('people.dir_sort_old') ?></option>
            </select>
            <span class="profile-total" id="dir-total"></span>
        </div>
        <div class="profile-list" id="dir-list"></div>
        <div class="trans-pagination" id="dir-pager"></div>
    </div>
</div>
