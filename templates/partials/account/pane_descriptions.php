<div class="acc-pane" id="acc-pane-descriptions" role="tabpanel" aria-labelledby="acc-tab-descriptions" hidden>
    <h2 class="section-heading-spaced" id="acc-descs-heading"><?= _h('account.descs_heading') ?></h2>
    <div id="account-descs" class="profile-section">
        <?php $pdUser = ''; $pdSelf = true; $pdExtra = $accExtra; include __DIR__ . '/../descs_section.php'; ?>
    </div>
</div>
