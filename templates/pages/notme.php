<?php
$nmToken = strtolower(strInput($_GET, 'token'));
$nmLook = userNotMeLook($db, $cfg, $nmToken);
$nmPressed = $_SERVER['REQUEST_METHOD'] === 'POST';
$nmDone = $nmPressed && $nmLook['state'] === 'ready' && verifyCsrfToken($_POST['csrf_token'] ?? '') ? userNotMe($db, $cfg, $nmToken) : null;
?>
<?php if ($nmDone !== null): ?>
<div class="alert alert-success show"><?= _h('notme.done') ?><?= $nmDone['email'] ? '' : ' ' . _h('notme.done_no_address') ?></div>
<?php
$_GET['token'] = $nmDone['reset'];
include __DIR__ . '/reset.php';
return;
endif;
?>
<h1><?= _h('notme.h1') ?></h1>

<?php if ($nmLook['state'] === 'ready'): ?>
<?php if ($nmPressed): ?><div class="alert alert-warn show"><?= _h('verify.press_again') ?></div><?php endif; ?>
<p><?= __('notme.what', ['user' => sanitize($nmLook['user']['username']), 'what' => sanitize($nmLook['what']), 'when' => sanitize(timeWithZone((int)$nmLook['at'], $cfg, $nmLook['user']))]) ?></p>
<p><?= _h('notme.does') ?></p>
<ul class="wl-rules">
    <?php if ($nmLook['user']['delete_after'] !== null): ?><li><?= _h('notme.does_keep') ?></li><?php endif; ?>
    <li><?= _h('notme.does_out') ?></li>
    <li><?= _h('notme.does_password') ?></li>
    <?php if ($nmLook['email'] !== ''): ?><li><?= __('notme.does_email', ['email' => sanitize($nmLook['email'])]) ?></li><?php endif; ?>
    <?php if ($nmLook['twofa']): ?><li><?= _h('notme.does_twofa') ?></li><?php endif; ?>
    <?php foreach ($nmLook['links'] as $nmLink): ?><li><?= __('notme.does_unlink', ['name' => sanitize((string)$nmLink['provider'])]) ?></li><?php endforeach; ?>
</ul>
<form method="post" class="form-center">
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
    <button type="submit" class="btn"><?= _h('notme.button') ?></button>
</form>
<p class="text-muted"><?= _h('notme.was_you') ?></p>
<?php else: ?>
<div class="alert alert-<?= $nmLook['state'] === 'done' ? 'success' : 'error' ?> show"><?= _h($nmLook['state'] === 'done' ? 'notme.pressed' : 'notme.bad') ?></div>
<p><?= __($nmLook['state'] === 'done' ? 'notme.pressed_hint' : 'notme.bad_hint', ['url' => sanitize($baseUrl . '?action=reset')]) ?></p>
<?php endif; ?>
