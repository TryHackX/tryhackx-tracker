<?php
$vnUser = $navUser ?? null;
if ($vnUser !== null && userEmailVerifyRequired($cfg) && !userIsEmailTrusted($db, (int)$vnUser['id']) && !userIsAdminGroup($db, (int)$vnUser['id'])):
    $vnHasEmail = trim((string)($vnUser['email'] ?? '')) !== '';
    $vnSent = $vnHasEmail && userVerifyPending($db, (int)$vnUser['id']);
?>
<div class="alert alert-warn show verify-nudge" role="status">
    <?php if ($vnHasEmail): ?>
    <span><?= _h($vnSent ? 'account.nudge_has' : 'account.nudge_unsent') ?></span>
    <button type="button" class="btn btn-secondary btn-small" data-verify-send title="<?= _h($vnSent ? 'account.resend_title' : 'account.send_title') ?>"><?= _h($vnSent ? 'account.resend' : 'account.send_link') ?></button>
    <?php else: ?>
    <span><?= __('account.nudge_none', ['url' => sanitize($baseUrl . '?action=account')]) ?></span>
    <?php endif; ?>
</div>
<?php endif; ?>
