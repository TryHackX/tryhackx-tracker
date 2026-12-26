<?php
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$l = strInput($_GET, 'l');
$c = strInput($_GET, 'c');
if (!preg_match('/^[A-Z0-9]$/', $l) || !preg_match('/^(?:[0-9]|1[01])$/', $c)) jsonResponse(['error' => 'not_found'], 404);

$etag = '"av1-' . $l . '-' . $c . '"';
header('ETag: ' . $etag);
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-site');
header_remove('Content-Security-Policy');
header_remove('Content-Security-Policy-Report-Only');
header("Content-Security-Policy: default-src 'none'");
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}
$svg = userAvatarDefaultSvg($l, (int)$c);
header('Content-Type: image/svg+xml');
header('Content-Length: ' . strlen($svg));
header('Content-Disposition: inline; filename="avatar-' . $l . '.svg"');
echo $svg;
exit;
