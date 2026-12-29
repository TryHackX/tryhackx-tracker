<!DOCTYPE html>
<html <?= langHtmlAttrs((string)($action ?? '')) ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= _h('a.traffic.title') ?> &mdash; <?= sanitize($cfg['site_name'] ?? 'Tracker') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <?= iconFontTag($cfg) ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/shared.css<?= assetVer('assets/css/shared.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/admin.css<?= assetVer('assets/css/admin.css') ?>">
    <link rel="icon" type="image/svg+xml" href="<?= $baseUrl ?>assets/img/favicon.svg">
    <link rel="icon" type="image/x-icon" href="<?= $baseUrl ?>assets/img/favicon.ico">
    <?= langJsBridge($baseUrl, ['js.', 'api.helper.', 'api.net.', 'api.ot.']) ?>
    <?php
    $tlOn  = statsTimelineEnabled($cfg);
    $netOn = netlimitMonitorEnabled($cfg) || netlimitEnabled($cfg);
    $otOn  = otPerfCommand($cfg) !== '';
    $cards = array_filter([
        'timeline' => $tlOn ? ['../vendor/uplot/uPlot.iife.min', 'stats-timeline'] : null,
        'netlimit' => $netOn ? ['../vendor/uplot/uPlot.iife.min', 'admin-net-chart', 'admin-net-limits', 'admin-netlimit'] : null,
        'iplists'  => netlimitCommand($cfg) !== '' ? ['admin-iplists'] : null,
        'otperf'   => $otOn ? ['admin-otperf'] : null,
        'nothing'  => !$tlOn && !$netOn && !$otOn ? [] : null,
        'sysctl'   => sysctlEnabled($cfg) ? ['admin-sysctl-units', 'admin-sysctl-rows', 'admin-sysctl'] : null,
        'dbmem'    => dbmemEnabled($cfg) ? ['admin-dbmem'] : null,
        'cluster'  => otClusterEnabled($cfg) ? ['admin-cluster'] : null,
        'livesync' => livesyncEnabled($cfg) ? ['admin-livesync'] : null,
        'tuner'    => tunerEnabled($cfg) ? ['admin-tuner'] : null,
    ], static fn(?array $scripts): bool => $scripts !== null);
    ?>
    <?php if ($tlOn || $netOn): ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/vendor/uplot/uPlot.min.css<?= assetVer('assets/vendor/uplot/uPlot.min.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/chart.css<?= assetVer('assets/css/chart.css') ?>">
    <?php endif; ?>
</head>
<body class="admin-body admin-hc wl-body"<?= panelRights($db, $cfg) ?> data-api-base="<?= $baseUrl ?>api.php?endpoint=" data-csrf="<?= $csrfToken ?>" data-login-path="<?= sanitize(adminLoginPath($cfg)) ?>">
    <div class="admin-container admin-wide wl-page" role="main">
        <div class="admin-header">
            <h1 class="admin-title"><i class="bi bi-speedometer2"></i> <?= _h('a.traffic.title') ?> <span class="idx-subtitle"><?= _h('a.traffic.subtitle') ?></span></h1>
            <?php $current = 'admin-traffic'; include __DIR__ . '/_header_actions.php'; ?>
        </div>

        <?php if (!panelIsOwner($db)): ?>
        <p class="admin-only-look"><i class="bi bi-eye"></i> <?= _h('a.traffic.only_look') ?></p>
        <?php endif; ?>
        <?php foreach (array_keys($cards) as $card) include __DIR__ . "/traffic/$card.php"; ?>

    </div>
    <?php $footerInPanel = true; include __DIR__ . '/../footer.php'; ?>

    <div class="toast-container position-fixed bottom-0 end-0 p-3" id="toast-container"></div>

    <script<?= nonceAttr() ?>>if (window.LangSwap) window.LangSwap.mark();</script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
<?= pageScriptTags($baseUrl, ['passwords', 'admin-common', 'admin-cards', ...array_unique(array_merge(...array_values($cards)))]) ?>
</body>
</html>
