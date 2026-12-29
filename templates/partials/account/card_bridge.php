<?php
$accBridgeOn = authBridgeEnabled($cfg);
$accIdents = $accBridgeOn ? authIdentitiesForUser($db, (int)$meUser['id']) : [];
$accBridgeOut = $accBridgeOn ? authBridgeReturnUrl($cfg) : '';
?>
<?php if ($accBridgeOn): ?>
    <section class="account-card acc-card acc-bridge-block" id="acc-bridge">
            <h2><?= _h('bridge.linked_heading') ?></h2>
            <p class="acc-card-desc"><?= _h('account.card_bridge_desc') ?></p>
            <?php if ($accIdents): ?>
            <?php foreach ($accIdents as $accId): ?>
            <p class="acc-bridge-line">
                <?= _h('bridge.linked_via', ['name' => (string)($accId['provider'] ?? '')]) ?>
                <?php if (!empty($accId['external_name'])): ?>
                <span class="text-muted"><?= _h('bridge.linked_as', ['name' => (string)$accId['external_name']]) ?></span>
                <?php endif; ?>
                <span class="text-muted"><?= _h('bridge.linked_since', ['date' => userDisplayAt($accId['created_at'] ?? null, $meUser, $cfg)]) ?></span>
                <button type="button" class="btn btn-secondary btn-small" data-unlink="<?= (int)$accId['id'] ?>"<?= $accNoPass ? ' disabled title="' . _h('api.account.unlink_needs_password') . '"' : '' ?>><?= _h('bridge.unlink') ?></button>
            </p>
            <?php endforeach; ?>
            <?php if ($accNoPass): ?><p class="acc-perm-warn"><?= __('bridge.no_pass', ['url' => '#acc-security']) ?></p><?php endif; ?>
            <?php if ($accBridgeOut !== ''): ?>
            <p class="acc-bridge-go">
                <a class="btn btn-secondary btn-small" href="<?= $baseUrl ?>?action=bridge_out" rel="nofollow"><?= _h('bridge.continue_to', ['name' => authBridgeProviderName($db, $cfg)]) ?></a>
                <span class="text-muted acc-verify-note"><?= _h('bridge.continue_hint') ?></span>
            </p>
            <?php endif; ?>
            <?php else: ?>
            <p class="text-muted acc-verify-note"><?= _h('bridge.not_linked') ?></p>
            <?php endif; ?>
    </section>
<?php endif; ?>
