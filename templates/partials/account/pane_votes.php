<div class="acc-pane" id="acc-pane-votes" role="tabpanel" aria-labelledby="acc-tab-votes" hidden>
    <h2 class="section-heading-spaced" id="acc-votes-heading"><?= _h('profile.votes_' . $accVotes['mode']) ?></h2>
    <div id="account-votes" class="profile-section">
        <?php $pvUser = ''; $pvSelf = true; $pvExtra = $accExtra; include __DIR__ . '/../votes_section.php'; ?>
    </div>
</div>
