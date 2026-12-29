<?php
$daToken = strtolower(strInput($_GET, 'token'));
$daLook = accountDeleteLook($db, $cfg, $daToken);
$daPressed = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($daPressed && $daLook['state'] === 'ready' && verifyCsrfToken($_POST['csrf_token'] ?? '') && accountDeleteSet($db, $cfg, $daToken) !== null) $daLook = accountDeleteLook($db, $cfg, $daToken);
?>
<h1><?= _h('deleteaccount.h1') ?></h1>

<?php if ($daLook['state'] === 'ready'): ?>
<?php if ($daPressed): ?><div class="alert alert-warn show"><?= _h('verify.press_again') ?></div><?php endif; ?>
<p><?= __('deleteaccount.ask', ['user' => sanitize($daLook['user']['username']), 'when' => sanitize(timeWithZone(time() + accountDeleteDays($cfg) * 86400, $cfg, $daLook['user']))]) ?></p>
<p><?= _h('info.a_delete_what') ?></p>
<form method="post" class="form-center">
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
    <button type="submit" class="btn btn-danger-soft"><?= _h('deleteaccount.button') ?></button>
</form>
<p class="text-muted"><?= _h('deleteaccount.not_you') ?></p>
<?php elseif ($daLook['state'] === 'waiting'): ?>
<div class="alert alert-success show"><?= __('deleteaccount.set', ['user' => sanitize($daLook['user']['username']), 'when' => sanitize(timeWithZone((int)dbInstant($daLook['user']['delete_after']), $cfg, $daLook['user']))]) ?></div>
<p class="form-center"><a class="btn" href="<?= $baseUrl ?>?action=account"><?= _h('common.go_account') ?></a></p>
<?php elseif ($daLook['state'] === 'refused'): ?>
<div class="alert alert-error show"><?= _h('account.delete_not_' . $daLook['why']) ?></div>
<?php else: ?>
<div class="alert alert-error show"><?= _h('deleteaccount.bad') ?></div>
<p><?= __('deleteaccount.bad_hint', ['url' => sanitize($baseUrl . '?action=account')]) ?></p>
<?php endif; ?>
