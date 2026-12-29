<?php
$npFrom = authIdentityLabel($db, (int)$npUser['id']);
?>
<div class="alert alert-warn show acc-no-pass">
    <span><?= _h('account.no_pass', ['name' => $npFrom !== '' ? $npFrom : __('bridge.provider_default')]) ?></span>
    <?php if (trim((string)($npUser['email'] ?? '')) !== ''): ?>
    <button type="button" class="btn btn-secondary btn-small" data-password-send><?= _h('account.no_pass_send') ?></button>
    <?php else: ?>
    <span><?= _h('account.no_pass_no_email') ?></span>
    <?php endif; ?>
</div>
