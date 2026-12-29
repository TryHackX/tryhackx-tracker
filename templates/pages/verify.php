<?php
$verifyToken = strtolower(strInput($_GET, 'token'));
$verifyLook = userVerifyLook($db, $verifyToken);
$verifyPressed = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($verifyPressed && $verifyLook['state'] === 'ready' && verifyCsrfToken($_POST['csrf_token'] ?? '')) {
    $verifyLook['state'] = userVerifyConsume($db, $verifyToken) !== null ? 'done' : 'invalid';
}
?>
<h1><?= _h('verify.h1') ?></h1>

<?php if ($verifyLook['state'] === 'done'): ?>
<div class="alert alert-success show"><?= __('verify.ok') ?></div>
<p class="form-center"><a class="btn" href="<?= $baseUrl ?>?action=<?= currentUser($db) !== null ? 'account' : 'login' ?>"><?= _h(currentUser($db) !== null ? 'common.go_account' : 'common.sign_in') ?></a></p>
<?php elseif ($verifyLook['state'] === 'ready'): ?>
<?php if ($verifyPressed): ?><div class="alert alert-warn show"><?= _h('verify.press_again') ?></div><?php endif; ?>
<p><?= __('verify.ask', ['email' => sanitize($verifyLook['user']['email']), 'user' => sanitize($verifyLook['user']['username'])]) ?></p>
<form method="post" class="form-center">
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
    <button type="submit" class="btn"><?= _h('verify.confirm') ?></button>
</form>
<?php else: ?>
<div class="alert alert-error show"><?= _h('verify.bad') ?></div>
<p><?= __('verify.bad_hint', ['url' => sanitize($baseUrl . '?action=account')]) ?></p>
<?php $vfMe = currentUser($db); ?>
<?php if ($vfMe !== null && trim((string)($vfMe['email'] ?? '')) !== '' && (int)$vfMe['email_verified'] !== 1): ?>
<p class="form-center"><button type="button" class="btn" data-verify-send title="<?= _h('account.resend_title') ?>"><?= _h('account.resend') ?></button></p>
<?php endif; ?>
<?php endif; ?>
