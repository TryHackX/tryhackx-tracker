<?php
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $input = readJsonBody();
    $hash = strtolower(trim(strInput($input, 'hash')));

    if (isCaptchaRequired($cfg, 'block_check')) requireCaptcha($input, $cfg);
} else {
    $hash = strtolower(trim(strInput($_GET, 'hash')));
}

if (!isValidInfoHash($hash)) {
    jsonResponse(['error' => __('api.check.invalid_info_hash')], 400);
}

if (!rateLimitAllow('block_check', ipBucket(getClientIp($cfg)), (int)($cfg['rate_limit_block_check'] ?? 30))) {
    jsonResponse(['error' => __('api.check.too_many_lookups')], 429);
}

addCaptchaPoints($cfg, 'block_check');

$blocked = isHashBlocked($db, $cfg, $hash);
$whitelisted = trackerMode($cfg) === 'whitelist' && !$blocked && userCan($db, $cfg, 'whitelist.view') ? in_array(whitelistRowState($db, $hash), WL_SERVED_STATES, true) : null;

if (!$blocked) {
    jsonResponse([
        'success' => true,
        'infoHash' => $hash,
        'blocked' => false,
        'whitelisted' => $whitelisted,
        'captcha_solved' => wasCaptchaJustSolved(),
    ]);
}

$named = reportNamesSql($cfg);
$st = $db->prepare("SELECT company, representative FROM reports WHERE infoHash = ? AND blocked = 1 AND $named UNION ALL
                    SELECT company, representative FROM archives WHERE infoHash = ? AND blocked = 1 AND $named LIMIT 1");
$st->execute([$hash, $hash]);
$report = $st->fetch() ?: ['company' => null, 'representative' => null];
jsonResponse([
    'success' => true,
    'infoHash' => $hash,
    'blocked' => true,
    'company' => $report['company'],
    'representative' => $report['representative'],
    'whitelisted' => $whitelisted,
    'captcha_solved' => wasCaptchaJustSolved(),
]);
