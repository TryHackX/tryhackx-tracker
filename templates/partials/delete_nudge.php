<?php
$dnUser = $navUser ?? null;
if ($dnUser !== null && ($dnUser['delete_after'] ?? null) !== null):
?>
<div class="alert alert-warn show verify-nudge" role="status">
    <span><?= __('account.deleting', ['when' => sanitize(userWhen($cfg, $dnUser, (string)$dnUser['delete_after']))]) ?></span>
    <button type="button" class="btn btn-secondary btn-small" data-account-keep><?= _h('account.delete_keep') ?></button>
</div>
<?php endif; ?>
