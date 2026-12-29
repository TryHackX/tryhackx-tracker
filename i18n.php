<?php
require_once __DIR__ . '/includes/lang.php';

$r = langJsServeRequest($_GET, $_SERVER);
http_response_code($r['status']);
foreach ($r['headers'] as $h) header($h);
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') exit;
echo $r['body'];
