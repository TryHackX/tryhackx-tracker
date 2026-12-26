<?php
$me = currentUser($db);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');
$r = commentListRequest($db, $cfg, $me, $_GET);
jsonResponse($r['body'], (int)$r['status']);
