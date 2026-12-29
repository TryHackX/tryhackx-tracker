<?php
$current = $current ?? '';
$navExtra = $navExtra ?? null;
require_once __DIR__ . '/../../includes/sitestate.php';
$navQueues = queueMenu($db, $cfg);
$navWaits = static function (string $page) use ($navQueues): string {
    if (!isset($navQueues[$page])) return '';
    $sum = array_sum($navQueues[$page]);
    return ' <span class="appeals-count-badge' . ($sum ? '' : ' d-hidden') . '" data-waits-page="' . sanitize($page) . '" data-waits="' . sanitize((string)json_encode($navQueues[$page]))
        . '" title="' . _h('a.head.waits') . '">' . ($sum ?: '') . '</span>';
};
$navSum = array_sum(array_map('array_sum', $navQueues));
?>
<button type="button" class="btn btn-sm btn-outline-info admin-menu-btn" id="admin-menu-btn" aria-expanded="false" aria-controls="admin-menu"><span class="menu-bars" aria-hidden="true"></span> <?= _h('nav.menu') ?> <span class="appeals-count-badge<?= $navSum ? '' : ' d-hidden' ?>" id="admin-menu-sum" title="<?= _h('a.head.waits') ?>"><?= $navSum ?: '' ?></span></button>
<div class="admin-header-actions" id="admin-menu"<?php foreach (adminSessionLeft($cfg) as $limit => $left) { echo ' data-panel-left="' . $left . ' ' . $limit . '"'; break; } ?>>
    <?php if (!empty($navExtra) && is_file($navExtra)) include $navExtra; ?>
    <?php foreach (adminNavItemsFor($db, $cfg) as $item): ?>
        <?php
        $isHere = $item['action'] === $current;
        $labelKey = 'a.head.nav.' . str_replace('-', '_', $item['action']);
        $label = langHas($labelKey) ? _h($labelKey) : htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8');
        $navBadge = $navWaits($item['action']);
        if ($item['action'] === 'admin-state') {
            [$navLevel, $navBad] = siteStateMark();
            $navBadge = ' <span class="appeals-count-badge" data-state-mark="' . $navLevel . '"' . ($navLevel === 'ok' ? ' hidden' : '') . ' title="' . _h('a.head.state_bad') . '">' . max(1, $navBad) . '</span>';
        }
        ?>
        <a href="<?= $baseUrl ?>?action=<?= $item['action'] ?>"
           class="btn btn-sm btn-outline-info<?= $isHere ? ' active' : '' ?>"
           <?= $isHere ? 'aria-current="page"' : '' ?>><i class="bi <?= $item['icon'] ?>"></i> <?= $label ?><?= $navBadge ?></a>
    <?php endforeach; ?>
    <?php
    $anchor = '';
    foreach (adminNavItems() as $item) { if ($item['action'] === $current) { $anchor = $item['anchor']; break; } }
    if (!empty($navQueues['settings']['emotes'])) $anchor = '#section-emotes';
    ?>
    <?php if (adminPageAllowed($db, $cfg, 'settings')): ?>
    <a href="<?= $baseUrl ?>?action=settings<?= $anchor ?>"
       class="btn btn-sm btn-outline-info<?= $current === 'settings' ? ' active' : '' ?>"
       <?= $current === 'settings' ? 'aria-current="page"' : '' ?>><i class="bi bi-gear"></i> <?= _h('a.head.settings') ?><?= $navWaits('settings') ?></a>
    <?php endif; ?>
    <?php
    $hdrLangs = langForSwitcher($cfg);
    if (count($hdrLangs) > 1):
        $hdrNow = langCurrent();
        $hdrQuery = $_GET; unset($hdrQuery['lang']);
    ?>
    <span class="admin-lang" role="group" aria-label="<?= _h('common.language') ?>">
        <?php foreach ($hdrLangs as $hc => $hn): $hdrQuery['lang'] = $hc; ?>
        <a href="<?= $baseUrl ?>?<?= sanitize(http_build_query($hdrQuery)) ?>" class="admin-lang-opt<?= $hc === $hdrNow ? ' active' : '' ?>"
           hreflang="<?= sanitize($hc) ?>" title="<?= sanitize($hn) ?>" <?= $hc === $hdrNow ? 'aria-current="true"' : '' ?>><?= sanitize(strtoupper($hc)) ?></a>
        <?php endforeach; ?>
    </span>
    <?php endif; ?>
    <button type="button" class="btn btn-sm btn-outline-info" data-panel-sessions title="<?= _h('a.head.sessions') ?>" aria-label="<?= _h('a.head.sessions') ?>"><i class="bi bi-display"></i> <span class="menu-word"><?= _h('a.head.sessions_word') ?></span></button>
    <button class="btn btn-sm btn-outline-danger" id="btn-logout"><i class="bi bi-box-arrow-right"></i> <?= _h('a.head.logout') ?></button>
</div>
<?php $silent = trackerPingProblem($cfg); if ($silent !== null): ?>
<div class="panel-alarm" role="alert"><i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i> <?= sanitize($silent) ?></div>
<?php endif; ?>
