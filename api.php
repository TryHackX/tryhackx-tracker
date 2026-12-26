<?php
$endpoint = $_GET['endpoint'] ?? $_GET['action'] ?? '';
$endpoint = is_string($endpoint) ? preg_replace('/[^a-z0-9_\/\-]/', '', strtolower($endpoint)) : '';
$isS2S = str_starts_with($endpoint, 'v1/');

$media = ['image' => ['image', 'user_media', 'user_avatar_default', 'shout_emote'], 'audio' => ['sound'], 'video' => []];
if (!in_array($endpoint, $media[$_SERVER['HTTP_SEC_FETCH_DEST'] ?? ''] ?? [$endpoint], true)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/includes/bootstrap.php';
if (!siteInstalled()) {
    http_response_code(503);
    echo json_encode(['error' => 'Not installed']);
    exit;
}
failureGuard(false);
header('Content-Type: application/json; charset=utf-8');
[$db, $cfg] = siteStart(static function (?array $restoring): void {
    echo json_encode($restoring === null
        ? ['success' => false, 'error' => langFor('en', 'api.db_unavailable'), 'retry_after' => 60]
        : ['success' => false, 'error' => langFor('en', 'api.db_restoring'), 'retry_after' => 15, 'restoring' => $restoring]);
});

if (headers_sent($hsFile, $hsLine)) {
    error_log('[tracker] output began at ' . $hsFile . ':' . $hsLine . ' before session_start — the session cookie cannot be set');
}
if ($endpoint === 'image') {
    $early = imagesServe($db, (int)($_GET['id'] ?? 0), (int)($_GET['w'] ?? 0), (int)($_GET['h'] ?? 0),
                         strtolower(strInput($_GET, 'ext')), isset($_GET['full']), null, false, isset($_GET['small']), imagesHave());
    if ($early !== null && $early['public']) {
        sendSecurityHeaders($cfg, 'api');
        imagesSend($early);
    }
    session_cache_limiter('');
}
if (!$isS2S) {
    sessionCookieOnlyWhenUsed();
    session_start(sessionCookieParams($cfg));
    adminSessionReap($cfg);
}
sendSecurityHeaders($cfg, 'api');

$langUser = (!$isS2S && usersEnabled($cfg)) ? currentUser($db) : null;
langInit($cfg, $langUser['language'] ?? null);

whitelistJanitor($db, $cfg);

$at = API_ENDPOINTS[$endpoint] ?? null;
if ($at === null) jsonResponse(['error' => 'Unknown endpoint'], 404);

$GLOBALS['__audit_endpoint'] = $endpoint;

if (str_starts_with($endpoint, 'admin/') && $endpoint !== 'admin/login' && $endpoint !== 'admin/login_2fa') {
    requireAuth($cfg);
    $needPerm = adminEndpointPermission($endpoint);
    if (!panelCan($db, $cfg, $needPerm ?? 'panel.owner.__never__')) {
        jsonResponse(['error' => __($needPerm === null ? 'api.common.owner_only' : 'api.common.no_right'), 'code' => $needPerm === null ? 'owner_only' : 'no_right'], 403);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') requireCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
    if ($_SERVER['REQUEST_METHOD'] === 'GET' ? empty($at['keeps_session']) : !empty($at['frees_session'])) session_write_close();
}

apiCheckMethod($endpoint);
require_once __DIR__ . '/' . apiFile($endpoint);
