<?php require_once __DIR__ . '/../../includes/settings_catalog.php'; require_once __DIR__ . '/../../includes/settings_save.php'; require_once __DIR__ . '/../../includes/bulkmail.php'; require_once __DIR__ . '/../../includes/meta_order.php'; require_once __DIR__ . '/settings/fields.php'; $def = settingsFresh(); ?>
<!DOCTYPE html>
<html <?= langHtmlAttrs((string)($action ?? '')) ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= _h('settings.title') ?> &mdash; <?= sanitize($cfg['site_name'] ?? 'Tracker') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <?= iconFontTag($cfg) ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/shared.css<?= assetVer('assets/css/shared.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/admin.css<?= assetVer('assets/css/admin.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/media-editor.css<?= assetVer('assets/css/media-editor.css') ?>">
    <link rel="icon" type="image/svg+xml" href="<?= $baseUrl ?>assets/img/favicon.svg">
    <link rel="icon" type="image/x-icon" href="<?= $baseUrl ?>assets/img/favicon.ico">
    <?= langJsBridge($baseUrl, ['js.', 'settings.js_', 'settings.sched_', 'settings.donation_field_', 'settings.mail_domain_not_allowed', 'api.iconpack.', 'perm.',
                                'tos.h1', 'info.h1', 'a.pages.', 'a.home.', 'settings.secret_set', 'settings.health_token_ph']) ?>
</head>
<body class="admin-body admin-hc"<?= panelRights($db, $cfg) ?> data-api-base="<?= $baseUrl ?>api.php?endpoint=" data-csrf="<?= $csrfToken ?>" data-login-path="<?= sanitize(adminLoginPath($cfg)) ?>">
    <div class="admin-container admin-wide" role="main">
        <div class="admin-header">
            <h1 class="admin-title"><i class="bi bi-gear"></i> <?= _h('settings.title') ?></h1>
            <?php $current = 'settings'; include __DIR__ . '/_header_actions.php'; ?>
        </div>

        <div class="settings-layout">
        <div class="settings-groups" id="settings-groups" role="group" aria-label="<?= _h('settings.groups_aria') ?>">
            <button type="button" class="settings-group-btn active" data-group="all" aria-pressed="true"><i class="bi bi-ui-checks-grid"></i> <?= _h('settings.groups_all') ?></button>
            <?php foreach (settingsCatalogGroups() as $g): ?>
            <button type="button" class="settings-group-btn" data-group="<?= sanitize($g['id']) ?>" aria-pressed="false"><i class="bi <?= sanitize($g['icon']) ?>"></i> <?= sanitize(settingsGroupTitle($g)) ?><span class="settings-group-count" data-count-for="<?= sanitize($g['id']) ?>" aria-hidden="true"></span></button>
            <?php endforeach; ?>
        </div>
        <div class="settings-main">
        <div class="settings-toolbar" id="settings-toolbar">
            <div class="settings-search-row">
                <span class="tb-lang" id="tb-lang" aria-hidden="true"></span>
                <div class="settings-search-box">
                    <i class="bi bi-search settings-search-icon"></i>
                    <input type="search" id="settings-search" name="settings-q" class="form-control bg-dark text-light border-secondary" placeholder="<?= _h('settings.search_ph') ?>" autocomplete="off" data-lpignore="true" data-1p-ignore data-bwignore data-form-type="other" autocapitalize="off" spellcheck="false" readonly data-unlock-on-focus="1" aria-label="<?= _h('settings.search_aria') ?>" aria-describedby="settings-search-count">
                    <button type="button" class="settings-search-clear d-hidden" id="settings-search-clear" title="<?= _h('settings.search_clear') ?>" aria-label="<?= _h('settings.search_clear') ?>"><i class="bi bi-x-lg"></i></button>
                </div>
                <span class="settings-mode" id="settings-mode" role="group" aria-label="<?= _h('settings.mode_aria') ?>">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-mode="basic" aria-pressed="false"><?= _h('settings.mode_basic') ?></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-mode="all" aria-pressed="false"><?= _h('settings.mode_all') ?></button>
                </span>
                <span class="settings-search-count" id="settings-search-count" role="status" aria-live="polite"></span>
            </div>
        </div>
        <div class="settings-empty d-hidden" id="settings-empty">
            <i class="bi bi-search"></i> <?= _h('settings.search_no_match') ?> <strong id="settings-empty-q"></strong>.
            <span class="settings-hint"><?= __('settings.search_no_match_hint') ?></span>
        </div>

        <form id="settings-form" autocomplete="off">
            <?php foreach (settingsCatalogGroups() as $g) if ($g['id'] !== 'credentials') include __DIR__ . '/settings/' . $g['id'] . '.php'; ?>

            <div class="mt-3 mb-4" id="settings-save-row">
                <button type="submit" class="btn btn-primary"><?= _h('settings.save_settings') ?></button>
                <button type="button" class="btn btn-outline-secondary" id="settings-history-open"><i class="bi bi-clock-history"></i> <?= _h('settings.history_title') ?></button>
            </div>
            <div class="settings-foot"><div id="settings-alert"></div></div>
        </form>

        <div class="settings-narrow">
        <hr class="border-secondary" id="settings-rule">

        <?php include __DIR__ . '/settings/credentials.php'; ?>

        </div>
        </div>
        </div>
    </div>

    <?php include __DIR__ . '/settings/dialogs.php'; ?>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <?php $footerInPanel = true; include __DIR__ . '/../footer.php'; ?>

    <script<?= nonceAttr() ?>>if (window.LangSwap) window.LangSwap.mark();</script>
    <script src="<?= $baseUrl ?>assets/js/admin-settings.js<?= assetVer('assets/js/admin-settings.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/passwords.js<?= assetVer('assets/js/passwords.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-common.js<?= assetVer('assets/js/admin-common.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-twofa.js<?= assetVer('assets/js/admin-twofa.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-sounds.js<?= assetVer('assets/js/admin-sounds.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-iconpacks.js<?= assetVer('assets/js/admin-iconpacks.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/media-editor.js<?= assetVer('assets/js/media-editor.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-profiles.js<?= assetVer('assets/js/admin-profiles.js') ?>"></script>
    <?= userAvatarScriptTag($baseUrl, $cfg) ?>
    <script src="<?= $baseUrl ?>assets/js/admin-shout.js<?= assetVer('assets/js/admin-shout.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-languages.js<?= assetVer('assets/js/admin-languages.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-langtexts.js<?= assetVer('assets/js/admin-langtexts.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-homelayout.js<?= assetVer('assets/js/admin-homelayout.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-pagecontent.js<?= assetVer('assets/js/admin-pagecontent.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-federation.js<?= assetVer('assets/js/admin-federation.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-settings-parts.js<?= assetVer('assets/js/admin-settings-parts.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-settings-tests.js<?= assetVer('assets/js/admin-settings-tests.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-csp.js<?= assetVer('assets/js/admin-csp.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-credentials.js<?= assetVer('assets/js/admin-credentials.js') ?>"></script>
    <script type="application/json" id="settings-marks"<?= nonceAttr() ?>><?= json_encode(settingsMarks($cfg)) ?></script>
    <script src="<?= $baseUrl ?>assets/js/admin-settings-save.js<?= assetVer('assets/js/admin-settings-save.js') ?>"></script>
</body>
</html>
