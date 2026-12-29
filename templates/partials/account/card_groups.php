<section class="account-card acc-card" id="acc-card-groups">
    <h2><?= _h('account.groups') ?></h2>
    <p class="acc-card-desc"><?= _h('account.card_groups_desc') ?></p>
    <div id="acc-groups"><?php
        $accGroupRows = array_map('userGroupSaid', userGroups($db, (int)$meUser['id']));
        if (!$accGroupRows): ?><span class="text-muted"><?= _h('js.app.no_groups') ?></span><?php
        else: foreach ($accGroupRows as $accG):
            ?><div class="acc-group"><strong<?= preg_match('/^#[0-9a-fA-F]{3,8}$/', (string)($accG['color'] ?? '')) ? ' style="color:' . sanitize((string)$accG['color']) . '"' : '' ?>><?= sanitize((string)$accG['name']) ?></strong><span class="text-muted"> — <?= $accG['expires_at']
            ? _h('js.app.group_until', ['date' => userDisplayAt($accG['expires_at'], $meUser, $cfg)])
            : _h('js.app.group_permanent') ?></span><?php if (trim((string)($accG['description'] ?? '')) !== ''): ?><div class="acc-group-desc text-muted"><?= sanitize((string)$accG['description']) ?></div><?php endif; ?></div><?php
        endforeach; endif; ?></div>
</section>
