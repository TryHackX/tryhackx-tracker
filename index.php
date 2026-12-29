<?php
if (in_array($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '', ['image', 'audio', 'video'], true)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/includes/bootstrap.php';
if (!siteInstalled()) {
    if (is_file(__DIR__ . '/install.php')) {
        header('Location: install.php');
        exit;
    }
    http_response_code(503);
    header('Content-Security-Policy: ' . CSP_MAINTENANCE);
    $notice = 'not_installed';
    include __DIR__ . '/templates/maintenance.php';
    exit;
}
failureGuard(true);
[$db, $cfg] = siteStart(static function (?array $restoring): void {
    header('Content-Security-Policy: ' . CSP_MAINTENANCE);
    $notice = $restoring === null ? 'body' : 'restoring';
    include __DIR__ . '/templates/maintenance.php';
});

if (ob_get_length() > 0) {
    error_log('[tracker] printed before the page began: ' . mb_substr(trim((string)ob_get_contents()), 0, 300));
}
session_start(sessionCookieParams($cfg));
adminSessionReap($cfg);
sendSecurityHeaders($cfg);

jobsFromVisits($db, $cfg);
whitelistJanitor($db, $cfg);
$csrfToken = generateCsrfToken();

$langUser = usersEnabled($cfg) ? currentUser($db) : null;
langInit($cfg, $langUser['language'] ?? null);

$action = is_array($_GET['action'] ?? null) ? '?' : strInput($_GET, 'action');
$action = $action === '' ? 'home' : preg_replace('/[^a-z0-9_-]/', '', strtolower($action));

$routes = siteRoutes();

$shoutAlias = shoutPageAction($cfg);
if ($shoutAlias !== 'shoutbox' && isset($routes['shoutbox'])) {
    $routes[$shoutAlias] = $routes['shoutbox'];
    if ($action === $shoutAlias) $action = 'shoutbox';
}

$baseUrl = getBaseUrl();

if ($action === 'health') {
    require_once __DIR__ . '/includes/health.php';
    require_once __DIR__ . '/includes/digest.php';
    if (healthAuthorised($cfg, $_SERVER['HTTP_X_HEALTH_TOKEN'] ?? null, $_GET['token'] ?? null)) {
        if (!rateLimitAllow('health', ipBucket(getClientIp($cfg)), 120, 60)) {
            http_response_code(429);
            header('Retry-After: 60');
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'status' => 'rate_limited']);
            exit;
        }
        $health = healthReport($db, $cfg);
        healthSeen($health['status']);
        http_response_code((int)$health['http']);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($health['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$bridgeAsk = authBridgeHandleRoute($db, $cfg, $action, $baseUrl);
if ($bridgeAsk !== null) $routes['bridge'] = 'templates/pages/bridge.php';

iconOutputFilterStart($cfg);

$adminLoginAction = adminLoginPath($cfg);
$adminPanelActions = adminPanelActions();
if (in_array($action, $adminPanelActions, true) || $action === $adminLoginAction) {
    $panelNext = in_array(strInput($_GET, 'next'), $adminPanelActions, true) ? strInput($_GET, 'next') : '';
    if (adminSessionValid($cfg)) {
        if ($action === $adminLoginAction && ($panelNext !== '' || !in_array($action, $adminPanelActions, true))) {
            header('Location: ' . $baseUrl . '?action=' . ($panelNext ?: 'admin'));
            exit;
        }
        if (!adminPageAllowed($db, $cfg, $action)) {
            $first = adminNavItemsFor($db, $cfg);
            if ($first) { header('Location: ' . $baseUrl . '?action=' . $first[0]['action']); exit; }
            adminPanelKeysDrop();
            header('Location: ' . $baseUrl);
            exit;
        }
        cspSend($cfg, 'panel');
        if ($action === 'settings') {
            include __DIR__ . '/templates/admin/settings.php';
        } elseif ($action === 'admin-whitelist') {
            include __DIR__ . '/templates/admin/whitelist.php';
        } elseif ($action === 'admin-index') {
            include __DIR__ . '/templates/admin/index_page.php';
        } elseif ($action === 'admin-users') {
            include __DIR__ . '/templates/admin/users.php';
        } elseif ($action === 'admin-moderation') {
            include __DIR__ . '/templates/admin/moderation.php';
        } elseif ($action === 'admin-images') {
            include __DIR__ . '/templates/admin/images.php';
        } elseif ($action === 'admin-tags') {
            include __DIR__ . '/templates/admin/tags.php';
        } elseif ($action === 'admin-state') {
            include __DIR__ . '/templates/admin/state.php';
        } elseif ($action === 'admin-audit') {
            include __DIR__ . '/templates/admin/audit.php';
        } elseif ($action === 'admin-backups') {
            include __DIR__ . '/templates/admin/backups.php';
        } elseif ($action === 'admin-traffic') {
            include __DIR__ . '/templates/admin/traffic.php';
        } else {
            include __DIR__ . '/templates/admin/dashboard.php';
        }
        exit;
    }
    if (!empty($_SESSION['panel_expired']) && $action !== $adminLoginAction) {
        header('Location: ' . $baseUrl . '?action=' . $adminLoginAction . '&expired=1&next=' . $action);
        exit;
    }
    $behavior = adminHiddenBehavior($cfg);
    $panelOwnerForm = $action === $adminLoginAction || $behavior === 'login';
    $panelGate = $langUser ? userPanelGate($db, $cfg, $langUser) : 'none';
    if ($panelOwnerForm || $panelGate !== 'none') {
        $action = 'adminlogin';
        $pageTemplate = __DIR__ . '/templates/pages/adminlogin.php';
        include __DIR__ . '/templates/layout.php';
        exit;
    }
    if ($behavior !== '404') {
        header('Location: ' . $baseUrl);
        exit;
    }
    $action = '';
}

if (in_array($action, ['login', 'register', 'account', 'reset', 'verify', 'emailchange', 'notme', 'deleteaccount', 'search', 'u', 'members'], true) && !usersEnabled($cfg)) {
    $action = 'home';
}

if ($action === 'members') {
    header('Location: ' . $baseUrl . '?action=account#members', true, 302);
    exit;
}

if (!isset($routes[$action])) {
    http_response_code(404);
    $action = 'notfound';
    $routes['notfound'] = 'templates/pages/notfound.php';
}

$profile = $action === 'u' ? profileOf($db, $cfg, $langUser, trim(strInput($_GET, 'name'))) : null;
if ($action === 'u' && $profile === null && ($langUser !== null || !profilesEnabled($cfg))) http_response_code(404);

$pageTemplate = __DIR__ . '/' . $routes[$action];

$customPage = null;
if (in_array($action, PAGECONTENT_PAGES, true)) {
    $customPage = pageContentActive($db, $action, $cfg);
    if ($customPage) $pageTemplate = __DIR__ . '/templates/pages/_custom.php';
}

include __DIR__ . '/templates/layout.php';
