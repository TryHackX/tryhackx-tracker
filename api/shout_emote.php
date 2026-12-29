<?php
require_once __DIR__ . '/../includes/shout.php';

$row = shoutEmoteGet($db, (int)($_GET['id'] ?? 0));
$live = $row !== null && (int)$row['enabled'] === 1 && shoutEmotesEnabled($cfg);
if ($row !== null && !$live) {
    $me = currentUser($db);
    $mine = $me !== null && $row['uploaded_by'] !== null && (int)$row['uploaded_by'] === (int)$me['id'];
    if (!$mine && !panelIsOwner($db) && !userCan($db, $cfg, 'shout.moderate')) $row = null;
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if ($row === null) {
    header('Cache-Control: no-store');
    jsonResponse(['error' => 'not_found'], 404);
}

$etag = '"' . $row['sha1'] . '"';
header('ETag: ' . $etag);
header('Cache-Control: ' . ($live ? 'public, max-age=2592000, immutable' : 'private, no-store'));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'; sandbox");
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}
header('Content-Type: ' . $row['mime']);
header('Content-Length: ' . strlen((string)$row['data']));
header('Content-Disposition: ' . ($row['mime'] === 'image/svg+xml' ? 'attachment' : 'inline') . '; filename="emote-' . (int)$row['id'] . '.' . shoutEmoteExt((string)$row['mime']) . '"');
header('Accept-Ranges: none');
echo $row['data'];
exit;
