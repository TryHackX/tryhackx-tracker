<?php
$viewer = usersEnabled($cfg) ? currentUser($db) : null;
$panel = panelIsOwner($db);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$row = userMediaFind($db, $cfg, strtolower(strInput($_GET, 'h')), (int)($_GET['s'] ?? 0),
                     $viewer ? (int)$viewer['id'] : null, $panel);
if ($row === null) jsonResponse(['error' => 'not_found'], 404);

$private = $row['kind'] === 'avatar_src';
$etag = '"' . $row['sha1'] . '-' . $row['kind'] . '-' . (int)($row['size'] ?? 0) . '"';
header('ETag: ' . $etag);
header('Cache-Control: ' . ($private ? 'private, no-store' : 'public, max-age=31536000, immutable'));
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-site');
header_remove('Content-Security-Policy');
header_remove('Content-Security-Policy-Report-Only');
header("Content-Security-Policy: default-src 'none'");
if (!$private && trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}
$data = userMediaData($db, (int)$row['id']);
if ($data === '') jsonResponse(['error' => 'not_found'], 404);
$name = match ($row['kind']) {
    'avatar'      => 'avatar-' . (int)$row['size'],
    'avatar_src'  => 'avatar-source',
    'cover_thumb' => 'cover-thumb',
    default       => 'cover',
};
header('Content-Type: image/webp');
header('Content-Length: ' . strlen($data));
header('Content-Disposition: inline; filename="' . $name . '.webp"');
header('Accept-Ranges: none');
echo $data;
exit;
