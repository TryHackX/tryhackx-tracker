<?php
require_once __DIR__ . '/../includes/sounds.php';

if (!soundsEnabled($cfg) && !isLoggedIn()) jsonResponse(['error' => 'not_found'], 404);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$id = (int)($_GET['id'] ?? 0);
$row = soundCustomGet($db, $id);
if ($row === null) jsonResponse(['error' => 'not_found'], 404);

$etag = '"' . $row['sha1'] . '"';
header('ETag: ' . $etag);
header('Cache-Control: public, max-age=2592000, immutable');
header('X-Content-Type-Options: nosniff');
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}
$ext = ['audio/mpeg' => 'mp3', 'audio/ogg' => 'ogg', 'audio/wav' => 'wav'][$row['mime']] ?? 'bin';
header('Content-Type: ' . $row['mime']);
header('Content-Length: ' . strlen((string)$row['data']));
header('Content-Disposition: inline; filename="sound-' . (int)$row['id'] . '.' . $ext . '"');
header('Accept-Ranges: none');
echo $row['data'];
exit;
