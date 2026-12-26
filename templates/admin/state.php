<!DOCTYPE html>
<html <?= langHtmlAttrs((string)($action ?? '')) ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= _h('a.state.title') ?> &mdash; <?= sanitize($cfg['site_name'] ?? 'Tracker') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <?= iconFontTag($cfg) ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/shared.css<?= assetVer('assets/css/shared.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/admin.css<?= assetVer('assets/css/admin.css') ?>">
    <link rel="icon" type="image/svg+xml" href="<?= $baseUrl ?>assets/img/favicon.svg">
    <link rel="icon" type="image/x-icon" href="<?= $baseUrl ?>assets/img/favicon.ico">
    <?= langJsBridge($baseUrl) ?>
</head>
<body class="admin-body admin-hc wl-body"<?= panelRights($db, $cfg) ?> data-api-base="<?= $baseUrl ?>api.php?endpoint=" data-csrf="<?= $csrfToken ?>"
      data-login-path="<?= sanitize(adminLoginPath($cfg)) ?>">
    <div class="admin-container admin-wide wl-page" role="main">
        <div class="admin-header">
            <h1 class="admin-title"><i class="bi bi-heart-pulse"></i> <?= _h('a.state.title') ?> <span class="idx-subtitle"><?= _h('a.state.subtitle') ?></span></h1>
            <?php $current = 'admin-state'; include __DIR__ . '/_header_actions.php'; ?>
        </div>

        <div class="st-head" id="st-head">
            <i class="bi bi-hourglass-split st-head-icon" id="st-icon" aria-hidden="true"></i>
            <div class="st-head-words" role="status">
                <h2 id="st-word"><?= _h('js.state.loading') ?></h2>
                <span class="wl-small text-muted" id="st-at"></span>
            </div>
            <button type="button" class="btn btn-sm btn-outline-info" id="st-again"><i class="bi bi-arrow-clockwise"></i> <?= _h('a.state.again') ?></button>
        </div>

        <div class="st-cols">
            <ul class="st-checks" id="st-checks" aria-label="<?= _h('a.state.title') ?>"></ul>
            <div class="st-side">
                <section class="wl-status-card" id="st-waits-card" hidden>
                    <h2 class="st-h"><i class="bi bi-inbox"></i> <?= _h('a.state.waits') ?></h2>
                    <ul class="st-waits" id="st-waits"></ul>
                </section>
                <section class="wl-status-card" id="st-week-card" hidden>
                    <h2 class="st-h"><i class="bi bi-graph-up"></i> <?= _h('a.state.week') ?></h2>
                    <dl class="st-week" id="st-week"></dl>
                </section>
            </div>
        </div>
    </div>
    <?php $footerInPanel = true; include __DIR__ . '/../footer.php'; ?>

    <div id="toast-container" class="toast-container position-fixed bottom-0 end-0 p-3"></div>
    <script<?= nonceAttr() ?>>if (window.LangSwap) window.LangSwap.mark();</script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script src="<?= $baseUrl ?>assets/js/passwords.js<?= assetVer('assets/js/passwords.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-common.js<?= assetVer('assets/js/admin-common.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-state.js<?= assetVer('assets/js/admin-state.js') ?>"></script>
</body>
</html>
