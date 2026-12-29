<?php
$me = currentUser($db);
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if (!$post && session_status() === PHP_SESSION_ACTIVE) session_write_close();
$r = commentPrefsRequest($db, $cfg, $me, $post ? readJsonBody() : [], $post);
jsonResponse($r['body'], (int)$r['status']);
