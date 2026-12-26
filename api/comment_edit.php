<?php
$me = currentUser($db);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Cache-Control: private, no-store');
    $r = commentEditSourceRequest($db, $cfg, $me, (int)($_GET['id'] ?? 0));
    jsonResponse($r['body'], (int)$r['status']);
}
$r = commentEditRequest($db, $cfg, $me, readJsonBody(), getClientIp($cfg));
jsonResponse($r['body'], (int)$r['status']);
