<?php
$for = emojiPickerFor($_GET['for'] ?? null);
if ($for === null) jsonResponse(['error' => 'bad_for'], 400);
if ($for === 'shout') {
    if (!shoutEnabled($cfg)) jsonResponse(['error' => 'disabled'], 403);
    $me = currentUser($db);
    if (!shoutMayView($db, $cfg)) {
        jsonResponse(['error' => $me ? 'no_permission' : 'login_required'], $me ? 403 : 401);
    }
} elseif (($gate = emojiPickerGate($db, $cfg, $for)) !== null) {
    jsonResponse(['error' => $gate['error']], $gate['status']);
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$v = strInput($_GET, 'v');
if (strInput($_GET, 'part') === 'catalog') {
    $ctx = emojiFaContext($cfg);
    if ($ctx['mode'] === 'off' || $ctx['scope'] === 'faces') jsonResponse(['error' => 'off'], 404);
    $id = (string)$ctx['id'];
    $body = iconpackCatalogSummary($id) !== null ? (string)@file_get_contents(iconpackCatalogPath($id)) : '';
    if ($body === '') {
        $c = iconpackCatalogOf($id);
        if ($c === null) jsonResponse(['error' => 'no_catalog'], 404);
        $body = (string)json_encode($c, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $want = iconpackCatalogVersion($ctx['setup']['pack']);
    while (ob_get_level()) ob_end_clean();
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header($v !== '' && hash_equals($want, $v) ? 'Cache-Control: private, max-age=31536000, immutable' : 'Cache-Control: private, no-store');
    if (!ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
    echo $body;
    exit;
}

$lang = strtolower(strInput($_GET, 'lang'));
if (!isset(langAvailable()[$lang])) $lang = langCurrent();
header($v !== '' && hash_equals(emojiFaVersion($cfg), $v) ? 'Cache-Control: private, max-age=86400' : 'Cache-Control: private, no-store');
jsonResponse(['success' => true] + emojiFaClientData($cfg, $lang));
