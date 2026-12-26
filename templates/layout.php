<?php
$pageTitle = langHas('title.' . $action) ? __('title.' . $action) : __('title.home');
if ($action === 'u' && $profile !== null) $pageTitle = __('title.profile_of', ['name' => $profile['username']]);
$recaptchaNeeded = ($action === 'report' && isCaptchaEnabled($cfg, 'report'))
    || ($action === 'status' && (isCaptchaEnabled($cfg, 'status') || isCaptchaEnabled($cfg, 'block_check') || isCaptchaEnabled($cfg, 'appeal')))
    || ($action === 'whitelist' && captchaConfigured($cfg))
    || (in_array($action, ['register', 'reset'], true) && captchaConfigured($cfg))
    || (in_array($action, ['login', 'adminlogin'], true) && isCaptchaEnabled($cfg, 'login'));
$timelineNeeded = $action === 'stats' && statsTimelineVisible($db, $cfg);
$navUser = usersEnabled($cfg) ? currentUser($db) : null;
$commentsHere = in_array($action, ['search', 'u', 'account'], true) && commentsEnabled($cfg);
$reportsHere = $navUser !== null && contentReportMayReport($db, $cfg, $navUser)
    && (contentReportKindOn($cfg, 'comment') || contentReportKindOn($cfg, 'description') || contentReportKindOn($cfg, 'shout')
        || contentReportKindOn($cfg, 'image'));
if ($commentsHere && !$recaptchaNeeded && $navUser === null && captchaConfigured($cfg)
    && commentMayPost($db, $cfg, $navUser)['ok'] && antispamGuestCaptcha($cfg)) {
    $recaptchaNeeded = true;
}
$mediaEditor = $action === 'account' && (userAvatarsEnabled($cfg) || userCoversEnabled($cfg));
?>
<!DOCTYPE html>
<html <?= langHtmlAttrs((string)$action, (int)($navUser['id'] ?? 0)) ?><?= (int)http_response_code() >= 400 ? ' data-status="' . (int)http_response_code() . '"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php if (session_id() !== '' && !empty($csrfToken)): ?>
    <meta name="csrf-token" content="<?= sanitize((string)$csrfToken) ?>">
    <meta name="account" content="<?= (int)($navUser['id'] ?? 0) ?>">
    <?php endif; ?>
    <?php if ($action === 'apidocs'): ?>
    <meta name="robots" content="noindex, nofollow">
    <?php endif; ?>
    <title><?= sanitize($pageTitle) ?> &mdash; <?= sanitize($cfg['site_name'] ?? 'Tracker') ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= $baseUrl ?>assets/img/favicon.svg">
    <link rel="icon" type="image/x-icon" href="<?= $baseUrl ?>assets/img/favicon.ico">
    <?= langJsBridge($baseUrl, array_merge(LANG_JS_PUBLIC, $action === 'adminlogin' ? ['adminlogin.', 'api.login.'] : [],
                                           $action === 'unsubscribe' ? ['unsub.'] : [], $action === 'status' ? ['status.b_'] : [], $action === 'account' ? ['groups.'] : [])) ?>
    <?= iconFontTag($cfg) ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/shared.css<?= assetVer('assets/css/shared.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/style.css<?= assetVer('assets/css/style.css') ?>">
    <?php if (pageHasTexts($db, $cfg, (string)$action, !empty($customPage))): ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/detail-panel.css<?= assetVer('assets/css/detail-panel.css') ?>">
    <?php endif; ?>
    <?php if ($timelineNeeded): ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/vendor/uplot/uPlot.min.css<?= assetVer('assets/vendor/uplot/uPlot.min.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/chart.css<?= assetVer('assets/css/chart.css') ?>">
    <?php endif; ?>
    <?php if ($mediaEditor): ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/media-editor.css<?= assetVer('assets/css/media-editor.css') ?>">
    <?php endif; ?>
    <?php if ($recaptchaNeeded): ?>
    <?= captchaHeadTags($cfg) ?>
    <?php endif; ?>
</head>
<body<?= in_array($action, ['transparency', 'stats', 'search', 'account', 'u'], true) ? ' class="page-' . $action . '"' : '' ?>>
    <a class="skip-link" href="#main-content"><?= _h('common.skip_to_content') ?></a>
    <div class="container">
        <?php include __DIR__ . '/nav.php'; ?>
        <?php if (!in_array($action, ['account', 'verify'], true)) include __DIR__ . '/partials/verify_nudge.php'; ?>
        <?php include __DIR__ . '/partials/delete_nudge.php'; ?>
        <main id="main-content" tabindex="-1">
            <?php include $pageTemplate; ?>
        </main>
        <?php include __DIR__ . '/footer.php'; ?>
    </div>
    <?php if ($recaptchaNeeded): ?>
    <div class="captcha-overlay" id="captcha-overlay">
        <div class="captcha-box" role="dialog" aria-modal="true" aria-labelledby="captcha-title">
            <p id="captcha-title" data-window-title="1"><?= _h('captcha.verify_human') ?></p>
            <div id="captcha-widget" class="captcha-widget"></div>
            <div class="captcha-actions"><button type="button" class="btn btn-secondary captcha-cancel" id="captcha-cancel"><?= _h('common.cancel') ?></button></div>
        </div>
    </div>
    <?php endif; ?>
    <script<?= nonceAttr() ?>>
    if (window.LangSwap) window.LangSwap.mark();
    const APP_BASE = <?= json_encode((string)$baseUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
    const APP_API = APP_BASE + 'api.php?endpoint=';
    const APP_MEDIA = <?= json_encode(['avatars' => userAvatarsEnabled($cfg), 'def' => userAvatarDefaultMode($cfg) === 'image' ? substr(strtolower((string)$cfg['avatar_default_sha']), 0, 16) : '']) ?>;
    const APP_REPORT_IMAGES = <?= json_encode($reportsHere && contentReportKindOn($cfg, 'image')) ?>;
    const APP_IMG_PLACES = <?= json_encode((object)imagesPlacesFor($db, $cfg, $navUser)) ?>;
    <?php if (($cfg['contact_obfuscate'] ?? '1') === '1' && !empty($cfg['site_email'])): ?>
    const OBF_EMAIL = <?= obfuscateEmail($cfg['site_email']) ?>;
    <?php endif; ?>
    </script>
<?= pageScriptTags($baseUrl, pageScripts($db, $cfg, (string)$action, $navUser, ['comments' => $commentsHere, 'reports' => $reportsHere,
        'sounds' => !empty($navSounds), 'media' => $mediaEditor, 'timeline' => $timelineNeeded, 'custom' => !empty($customPage)])) ?>
</body>
</html>
