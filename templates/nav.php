<?php
$navHere = static fn(bool $on): string => $on ? ' aria-current="page"' : '';
$navShowShout = shoutNav($cfg) && shoutMayView($db, $cfg);
$navSounds = !empty($navUser) ? soundClientConfig($db, $cfg, $navUser, $baseUrl) : null;
$navCounts = !empty($navUser)
    ? navUnreadCounts($db, $cfg, $navUser, $navShowShout && shoutEnabled($cfg) && userCan($db, $cfg, 'shout.view'), $navSounds !== null)
    : ['notif' => 0, 'pm' => 0, 'shout' => null, 'all' => null];
$navMain = $navCounts['notif'] + $navCounts['pm'];
$navShout = (int)($navCounts['shout'] ?? 0);
?>
<nav class="main-nav">
    <script<?= nonceAttr() ?>>document.currentScript.parentNode.classList.add('can-fold');</script>
    <a class="nav-brand" href="<?= $baseUrl ?>"><?= sanitize((string)($cfg['site_name'] ?? 'Tracker')) ?></a>
    <button type="button" class="nav-menu-btn<?= $navShout > 0 ? ' has-news' : '' ?>" id="nav-menu-btn" aria-expanded="false" aria-controls="nav-links"><span class="menu-bars" aria-hidden="true"></span> <?= _h('nav.menu') ?></button>
    <div class="nav-links" id="nav-links">
        <a href="<?= $baseUrl ?>" class="<?= $action === 'home' ? 'active' : '' ?>"<?= $navHere($action === 'home') ?>><?= _h('nav.home') ?></a>
        <span class="sep" aria-hidden="true">|</span>
        <a href="<?= $baseUrl ?>?action=info" class="<?= $action === 'info' ? 'active' : '' ?>"<?= $navHere($action === 'info') ?>><?= _h('nav.info') ?></a>
        <span class="sep" aria-hidden="true">|</span>
        <a href="<?= $baseUrl ?>?action=tos" class="<?= $action === 'tos' ? 'active' : '' ?>"<?= $navHere($action === 'tos') ?>><?= _h('nav.terms') ?></a>
        <span class="sep" aria-hidden="true">|</span>
        <?php if ((trackerMode($cfg) === 'whitelist' || scheduleEnabled($cfg)) && ($cfg['whitelist_public_enabled'] ?? '1') === '1'): ?>
        <a href="<?= $baseUrl ?>?action=whitelist" class="<?= $action === 'whitelist' ? 'active' : '' ?>"<?= $navHere($action === 'whitelist') ?>><?= _h('nav.whitelist') ?></a>
        <span class="sep" aria-hidden="true">|</span>
        <?php endif; ?>
        <a href="<?= $baseUrl ?>?action=report" class="<?= $action === 'report' ? 'active' : '' ?>"<?= $navHere($action === 'report') ?>><?= _h('nav.report') ?></a>
        <span class="sep" aria-hidden="true">|</span>
        <a href="<?= $baseUrl ?>?action=status" class="<?= $action === 'status' ? 'active' : '' ?>"<?= $navHere($action === 'status') ?>><?= _h('nav.status') ?></a>
        <?php if (transparencyEnabled($cfg)): ?>
        <span class="sep" aria-hidden="true">|</span>
        <a href="<?= $baseUrl ?>?action=transparency" class="<?= $action === 'transparency' ? 'active' : '' ?>"<?= $navHere($action === 'transparency') ?>><?= _h('nav.transparency') ?></a>
        <?php endif; ?>
        <?php if (($cfg['tracker_stats_enabled'] ?? '0') === '1' && userCan($db, $cfg, 'stats.view')): ?>
        <span class="sep" aria-hidden="true">|</span>
        <a href="<?= $baseUrl ?>?action=stats" class="<?= $action === 'stats' ? 'active' : '' ?>"<?= $navHere($action === 'stats') ?>><?= _h('nav.stats') ?></a>
        <?php endif; ?>
        <?php if (usersEnabled($cfg) && indexEnabled($cfg) && ($cfg['index_search_enabled'] ?? '1') === '1' && userCan($db, $cfg, 'index.view')): ?>
        <span class="sep" aria-hidden="true">|</span>
        <a href="<?= $baseUrl ?>?action=search" class="<?= $action === 'search' ? 'active' : '' ?>"<?= $navHere($action === 'search') ?>><?= _h('nav.search') ?></a>
        <?php endif; ?>
        <?php if ($navShowShout): ?>
        <span class="sep" aria-hidden="true">|</span>
        <a href="<?= sanitize(shoutNavUrl($cfg, $baseUrl)) ?>" class="<?= $action === 'shoutbox' ? 'active' : '' ?>"<?= $navHere($action === 'shoutbox') ?>><?= _h('nav.shoutbox') ?><span class="nav-unread nav-shout-unread" id="nav-shout-unread"<?= $navShout > 0 ? '' : ' hidden' ?> data-uid="<?= (int)($navUser['id'] ?? 0) ?>" data-pulse="<?= (int)siteLiveSeconds($cfg) ?>" data-n-shout="<?= $navShout ?>" title="<?= _h('nav.shoutbox_unread_title') ?>"><?= $navShout > 0 ? $navShout : '' ?></span></a>
        <?php endif; ?>
        <?php $navUser = $navUser ?? (usersEnabled($cfg) ? currentUser($db) : null); ?>
        <?php $accountActive = in_array($action, ['account', 'login', 'register', 'reset', 'verify'], true); ?>
        <?php if ($navUser !== null): ?>
        <span class="sep" aria-hidden="true">|</span>
        <a href="<?= $baseUrl ?>?action=account" class="nav-user nav-keep <?= $accountActive ? 'active' : '' ?>"<?= $navHere($action === 'account') ?>><?= userAvatarHtml($navUser, 20, $baseUrl, 'avatar nav-av js-avatar-me', $cfg) ?><?= sanitize($navUser['username']) ?><span class="nav-unread" id="nav-unread"<?= $navMain > 0 ? '' : ' hidden' ?> data-uid="<?= (int)$navUser['id'] ?>" data-pulse="<?= (int)siteLiveSeconds($cfg) ?>" data-n-notif="<?= (int)$navCounts['notif'] ?>" data-n-pm="<?= (int)$navCounts['pm'] ?>"<?= $navCounts['all'] !== null ? ' data-counts="' . sanitize(json_encode($navCounts['all'])) . '"' : '' ?><?= $navSounds ? ' data-sounds="' . sanitize(json_encode($navSounds, JSON_UNESCAPED_SLASHES)) . '"' : '' ?>><?= $navMain > 0 ? $navMain : '' ?></span></a><?php if ($navSounds): ?><span class="sound-chip" id="sound-chip" hidden title="<?= _h('nav.sounds_locked_title') ?>"><i class="bi bi-volume-mute" aria-hidden="true"></i> <?= _h('nav.sounds_locked') ?></span><?php endif; ?>
        <?php elseif (usersLinksVisible($cfg)): ?>
        <span class="sep" aria-hidden="true">|</span>
        <a href="<?= sanitize(userDoorUrl($baseUrl)) ?>" class="nav-keep <?= $accountActive ? 'active' : '' ?>"<?= $navHere($action === 'login') ?>><?= _h('nav.account') ?></a>
        <?php endif; ?>
<?php
$langOpts = langForSwitcher($cfg);
if (count($langOpts) > 1):
    $langNow = langCurrent();
    $langQuery = $_GET;
    unset($langQuery['lang']);
?>
        <span class="sep" aria-hidden="true">|</span>
        <span class="lang-switch" role="group" aria-label="<?= _h('common.language') ?>">
            <?php foreach ($langOpts as $langCode => $langName):
                $langQuery['lang'] = $langCode;
                $langHref = $baseUrl . '?' . http_build_query($langQuery);
            ?>
            <a href="<?= sanitize($langHref) ?>" class="lang-opt<?= $langCode === $langNow ? ' active' : '' ?>"
               hreflang="<?= sanitize($langCode) ?>" title="<?= sanitize($langName) ?>"
               <?= $langCode === $langNow ? 'aria-current="true"' : '' ?>><?= sanitize(strtoupper($langCode)) ?></a>
            <?php endforeach; ?>
        </span>
<?php endif; ?>
    </div>
</nav>
