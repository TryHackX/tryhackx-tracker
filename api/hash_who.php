<?php

$section = strInput($_GET, 'section');
$me = currentUser($db);
$open = whoSections($db, $cfg, $me);
if (!in_array($section, WHO_SECTIONS, true) || empty($open[$section])) jsonResponse(['error' => 'not_found'], 404);

$perHour = (int)($cfg['rate_limit_index_search'] ?? 120);
if (!rateLimitAllow('hashwho', ipBucket(getClientIp($cfg)), $perHour * count(WHO_SECTIONS), 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
}

$hash = strtolower(trim(strInput($_GET, 'hash')));
if (!preg_match('/^[0-9a-f]{40}$/', $hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);
if (isHashBanned($db, $hash)) jsonResponse(['error' => 'not_found'], 404);

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$res = whoPage($db, $cfg, $section, $hash, (int)$me['id'], whoParams($_GET));
jsonResponse(['success' => true, 'section' => $section] + $res);
