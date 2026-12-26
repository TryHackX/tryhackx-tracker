<section class="account-card acc-card" id="acc-card-profile">
    <h2><?= _h('account.profile') ?></h2>
    <p class="acc-card-desc"><?= _h('account.card_profile_desc') ?></p>
    <table class="account-kv">
        <tr><td><?= _h('account.username') ?></td><td><?= sanitize($meUser['username']) ?></td></tr>
        <tr><td><?= _h('account.email') ?></td><td>
            <div class="acc-email-line">
                <span id="acc-email" class="acc-email-addr" data-has-email="<?= $accHasEmail ? '1' : '0' ?>"><?= $accHasEmail ? sanitize($meUser['email']) : '<em>' . _h('common.none') . '</em>' ?></span>
                <?php if ($accHasEmail): ?>
                <span id="acc-email-badge" class="acc-badge <?= $accVerified ? 'acc-badge-ok' : 'acc-badge-warn' ?>"><?= _h($accVerified ? 'account.verified' : 'account.unverified') ?></span>
                <?php endif; ?>
                <a class="acc-email-change" href="#acc-change"><?= _h('account.change') ?></a>
            </div>
            <?php if ($accHasEmail && !$accVerified): ?>
            <button type="button" class="btn btn-secondary btn-small acc-email-resend" id="acc-verify-send" data-verify-send title="<?= _h($accLinkSent ? 'account.resend_title' : 'account.send_title') ?>"><?= _h($accLinkSent ? 'account.resend' : 'account.send_link') ?></button>
            <?php endif; ?>
        </td></tr>
        <tr><td><?= _h('account.member_since') ?></td><td><?= userDisplayAt($meUser['created_at'], $meUser, $cfg) ?></td></tr>
        <tr><td><?= _h('account.last_login') ?></td><td><?= userDisplayAt($meUser['last_login_at'] ?? null, $meUser, $cfg) ?: '—' ?></td></tr>
        <?php if (profilesEnabled($cfg) && profileBioMayWrite($db, $cfg, $meUser)): ?>
        <?php $accBio = profileBioFor($db, $cfg, $meUser); ?>
        <tr id="acc-bio-row"><td><?= _h('account.bio') ?></td><td>
            <?php if ($accBio !== ''): ?>
            <div class="acc-bio-text" id="acc-bio-text" dir="auto" data-lang-keep><?= $accBio ?></div>
            <?php else: ?>
            <em class="text-muted" id="acc-bio-none"><?= _h('account.bio_none') ?></em>
            <?php endif; ?>
            <a class="acc-bio-edit" id="acc-bio-edit" href="<?= $baseUrl ?>?action=u&amp;name=<?= urlencode((string)$meUser['username']) ?>#bio"><i class="bi bi-pencil" aria-hidden="true"></i> <?= _h('account.bio_edit') ?></a>
        </td></tr>
        <?php endif; ?>
    </table>
    <?php if ($accHasEmail && !$accVerified): ?>
    <p class="text-muted acc-verify-note"><?= _h($accLinkSent ? 'account.verify_note' : 'account.verify_note_unsent') ?> <?= __('account.verify_wrong', ['url' => '#acc-change']) ?></p>
    <?php endif; ?>
</section>
