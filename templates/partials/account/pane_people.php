<div class="acc-pane" id="acc-pane-people" role="tabpanel" aria-labelledby="acc-tab-people" hidden>
    <h2 class="section-heading-spaced"><?= _h('account.tab_people') ?></h2>
    <div id="account-people" class="profile-section">
        <div class="rt-tabs pe-tabs" id="pe-tabs" role="tablist" aria-label="<?= _h('account.tab_people') ?>">
            <button type="button" class="rt-tab active" id="pe-tab-friends" data-view="friends" role="tab" aria-selected="true" aria-controls="pe-list"><?= _h('people.friends') ?></button>
            <button type="button" class="rt-tab" id="pe-tab-incoming" data-view="incoming" role="tab" aria-selected="false" aria-controls="pe-list"><?= _h('people.incoming') ?></button>
            <button type="button" class="rt-tab" id="pe-tab-pending" data-view="pending" role="tab" aria-selected="false" aria-controls="pe-list"><?= _h('people.pending') ?></button>
            <button type="button" class="rt-tab" id="pe-tab-blocks" data-view="blocks" role="tab" aria-selected="false" aria-controls="pe-list"><?= _h('people.blocks') ?></button>
        </div>
        <div class="profile-toolbar">
            <input type="text" class="profile-search" id="pe-search" maxlength="60" placeholder="<?= _h('people.search_ph') ?>" aria-label="<?= _h('people.search_ph') ?>" autocomplete="off">
        </div>
        <div class="profile-list" id="pe-list" role="tabpanel" aria-labelledby="pe-tab-friends"></div>
    </div>
</div>
