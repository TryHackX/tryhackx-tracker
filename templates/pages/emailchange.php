<?php
$ecToken = strtolower(strInput($_GET, 'token'));
$ecLook = userEmailChangeLook($db, $ecToken);
$ecPressed = $_SERVER['REQUEST_METHOD'] === 'POST';
$ecError = '';
if ($ecPressed && $ecLook['state'] === 'ready' && verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    $ecResult = userEmailChangeConsume($db, $cfg, $ecToken);
    $ecError = (string)($ecResult['error'] ?? '');
    if ($ecError === '') $ecLook = userEmailChangeLook($db, $ecToken);
}
?>
<h1><?= _h('emailchange.h1') ?></h1>

<?php if ($ecError !== '' && $ecError !== 'invalid'): ?>
<div class="alert alert-error show"><?= _h('emailchange.' . $ecError) ?></div>
<?php elseif ($ecLook['state'] === 'step1_done'): ?>
<div class="alert alert-success show"><?= _h('emailchange.step1') ?></div>
<p><?= __('emailchange.step1_note', ['email' => sanitize($ecLook['pending'])]) ?></p>
<?php elseif ($ecLook['state'] === 'done'): ?>
<?php $ecNow = trim((string)($ecLook['user']['email'] ?? '')); ?>
<div class="alert alert-success show"><?= $ecNow !== '' ? __('emailchange.done', ['email' => sanitize($ecNow)]) : __('emailchange.removed') ?></div>
<p class="form-center"><a class="btn" href="<?= $baseUrl ?>?action=account"><?= _h('common.go_account') ?></a></p>
<?php elseif ($ecLook['state'] === 'ready'): ?>
<?php if ($ecPressed): ?><div class="alert alert-warn show"><?= _h('verify.press_again') ?></div><?php endif; ?>
<p><?= __($ecLook['pending'] === '' ? 'emailchange.ask_removal' : 'emailchange.ask_' . $ecLook['step'],
           ['user' => sanitize($ecLook['user']['username']), 'old' => sanitize($ecLook['user']['email']), 'new' => sanitize($ecLook['pending'])]) ?></p>
<form method="post" class="form-center">
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
    <button type="submit" class="btn"><?= _h('verify.confirm') ?></button>
</form>
<p class="text-muted"><?= _h('emailchange.not_you') ?></p>
<?php else: ?>
<div class="alert alert-error show"><?= _h('emailchange.bad') ?></div>
<p><?= __('emailchange.bad_hint', ['url' => sanitize($baseUrl . '?action=account')]) ?></p>
<?php endif; ?>
