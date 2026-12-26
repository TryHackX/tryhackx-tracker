<?php
require_once __DIR__ . '/includes/iconpack_serve.php';

$r = iconpackServeRequest($_GET, $_SERVER);
http_response_code($r['status']);
foreach ($r['headers'] as $h) header($h);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD' || $r['status'] === 304) exit;
if (isset($r['body'])) {
    echo $r['body'];
} elseif (isset($r['path'])) {
    readfile($r['path']);
}
