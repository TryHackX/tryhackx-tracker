<?php $accStanding = accountStandingContext($db, $cfg, (int)$meUser['id']); ?>
<?php if ($accStanding): ?>
<section class="account-card acc-card acc-standing" id="acc-card-standing">
    <h2><?= _h('account.standing') ?></h2>
    <p class="acc-card-desc"><?= _h('account.standing_desc') ?></p>
    <?php foreach (['ban' => $accStanding['ban'] ? moderationBanWords($db, $cfg, $meUser)['text'] : null, 'mute' => mutedRefusal($meUser, $cfg)['message'] ?? null] as $accK => $accText): if ($accText === null) continue; ?>
    <p class="acc-standing-restr acc-standing-<?= $accK ?>"><i class="bi bi-<?= $accK === 'ban' ? 'slash-circle' : 'volume-mute' ?>" aria-hidden="true"></i> <?= sanitize($accText) ?></p>
    <?php endforeach; ?>
    <?php if ($accStanding['warnings']): ?>
    <p class="acc-standing-count"><?= _h('account.standing_count', ['n' => (int)$accStanding['count']]) ?></p>
    <ul class="acc-standing-list">
        <?php foreach ($accStanding['warnings'] as $accW): ?>
        <li>
            <span class="acc-standing-when"><?= sanitize($accW['at']) ?></span>
            <strong><?= _h('account.standing_act_' . ($accW['auto'] ? 'auto_' : '') . $accW['action']) ?></strong>
            <?php if ($accW['auto']): ?>
            <div class="acc-standing-reason"><?= _h('account.standing_auto', [
                'warnings' => plural((int)$accW['auto']['count'], 'notify.auto_warnings'), 'window' => plural((int)$accW['auto']['window'], 'notify.auto_window')]) ?></div>
            <?php elseif ($accW['html'] !== ''): ?>
            <div class="acc-standing-reason rt-body richtext" data-lang-keep><?= $accW['html'] ?></div>
            <?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</section>
<?php endif; ?>
