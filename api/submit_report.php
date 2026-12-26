<?php
$input = readJsonBody();

requireCsrf($input['csrf_token'] ?? null);

if (isCaptchaRequired($cfg, 'report')) requireCaptcha($input, $cfg);

$name = typedText(strInput($input, 'name'));
$representative = typedText(strInput($input, 'representative'));
$company = typedText(strInput($input, 'company'));
$email = trim(strInput($input, 'email'));
$objectTitle = typedText(strInput($input, 'objectTitle'));
$link = trim(strInput($input, 'link'));
$message = typedText(strInput($input, 'add_message'), true);

$errors = [];
if ($name === '') $errors[] = 'name';
if ($representative === '') $errors[] = 'representative';
if ($company === '') $errors[] = 'company';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'email';
if ($objectTitle === '') $errors[] = 'objectTitle';
$link = richtextSafeUrl($link) ?? '';
if ($link === '') $errors[] = 'link';

$maxMagnetLen = (int)($cfg['max_magnet_link_length'] ?? 0);
$many = isset($input['torrents']);
$items = [];
if ($many) {
    $most = reportTorrentsMax($cfg);
    $read = parseHashInput(strInput($input, 'torrents'), $most);
    if ($read['too_many']) jsonResponse(['error' => __('api.report.too_many', ['n' => $most]), 'fields' => ['torrents']], 400);
    foreach ($read['items'] as $p) {
        if ($p['hash'] === null) $errors['torrents'] = 'torrents';
        elseif ($p['magnet'] !== null && $maxMagnetLen > 0 && mb_strlen($p['magnet']) > $maxMagnetLen) $p['magnet'] = 'magnet:?xt=urn:btih:' . $p['hash'] . ($p['name'] !== null && $p['name'] !== '' ? '&dn=' . rawurlencode($p['name']) : '');
        $items[] = $p;
    }
    if (!$items) $errors[] = 'torrents';
} else {
    $infoHash = strtolower(trim(strInput($input, 'infoHash')));
    $rawMagnet = trim(strInput($input, 'magnet_link'));
    if ($rawMagnet !== '' && $maxMagnetLen > 0 && mb_strlen($rawMagnet) > $maxMagnetLen) jsonResponse(['error' => __('api.report.magnet_too_long', ['max' => $maxMagnetLen]), 'fields' => ['magnet_link']], 400);
    if (!isValidInfoHash($infoHash)) $errors[] = 'infoHash';
    if ($rawMagnet !== '' && (!preg_match('/^magnet:\?/', $rawMagnet) || parseMagnetOrHash($rawMagnet)['hash'] !== $infoHash)) $errors[] = 'magnet_link';
    $items[] = ['hash' => $infoHash, 'magnet' => $rawMagnet !== '' ? $rawMagnet : null];
}

if ($errors) {
    jsonResponse(['error' => __('api.common.validation_failed'), 'fields' => array_values($errors)], 400);
}

$maxMsg = (int)($cfg['max_message_length'] ?? 2000);
if (mb_strlen($name) > 255 || mb_strlen($representative) > 255 || mb_strlen($company) > 255 ||
    mb_strlen($objectTitle) > 255 || mb_strlen($link) > 500) {
    jsonResponse(['error' => __('api.report.field_too_long'), 'fields' => ['length']], 400);
}
if (mb_strlen($message) > $maxMsg) {
    jsonResponse(['error' => __('api.report.message_too_long', ['max' => $maxMsg]), 'fields' => ['add_message']], 400);
}

$ip = getClientIp($cfg);
[$forms, $torrents] = reportsLastHour($db, $ip);
if ($forms >= (int)($cfg['rate_limit'] ?? 5)) jsonResponse(['error' => 'rate_limit'], 429);

$stmt = $db->prepare("SELECT id FROM reports WHERE infoHash = ? AND email = ? AND checked = 0 AND blocked = 0 LIMIT 1");
$new = $skipped = [];
foreach ($items as $it) {
    $stmt->execute([$it['hash'], $email]);
    if ($first = (int)$stmt->fetchColumn()) $skipped[] = ['hash' => $it['hash'], 'why' => 'duplicate', 'id' => $first];
    elseif (isHashBlocked($db, $cfg, $it['hash'])) $skipped[] = ['hash' => $it['hash'], 'why' => 'blocked'];
    else $new[] = $it;
}
if (!$new) {
    $why = array_unique(array_column($skipped, 'why'));
    $each = count($skipped) > 1 ? ['skipped' => $skipped] : [];
    if (count($why) > 1) jsonResponse(['error' => __('api.report.nothing_new'), 'fields' => ['torrents']] + $each, 409);
    if ($why[0] === 'duplicate') jsonResponse(['error' => 'duplicate', 'id' => $skipped[0]['id']] + $each, 409);
    jsonResponse(['error' => __($each ? 'api.report.all_blocked' : 'api.report.already_blocked'), 'fields' => [$many ? 'torrents' : 'infoHash']] + $each, 409);
}
$left = max((int)($cfg['rate_limit_report_torrents'] ?? 60), reportTorrentsMax($cfg)) - $torrents;
if (count($new) > $left) jsonResponse($left > 0 ? ['error' => __('api.report.torrents_left', ['n' => $left]), 'fields' => ['torrents']] : ['error' => 'rate_limit'], 429);

$unknown = trackerMode($cfg) === 'whitelist' ? count(array_filter($new, static fn(array $it): bool => isHashWhitelisted($db, $it['hash']) === null)) : null;

$stmt = $db->prepare(
    "INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash, magnet_link, ip, add_message, checked, blocked, group_id, timestamp)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, NOW())"
);
$ids = [];
$db->beginTransaction();
foreach ($new as $it) {
    $stmt->execute([$name, $representative, $company, $email, $objectTitle, $link, $it['hash'], $it['magnet'], $ip, $message, $ids[0] ?? null]);
    $ids[] = (int)$db->lastInsertId();
}
if (count($ids) > 1) $db->prepare("UPDATE reports SET group_id = id WHERE id = ?")->execute([$ids[0]]);
$db->commit();

try {
    if (confirmMailAllow($cfg)) {
        ob_start();
        @sendSubmissionConfirmation($db, $ids, $cfg);
        ob_end_clean();
    }
} catch (\Throwable $e) {
    if (ob_get_level()) ob_end_clean();
}

addCaptchaPoints($cfg, 'report');
jsonResponse(['success' => true, 'id' => $ids[0], 'ids' => $ids, 'skipped' => $skipped, 'captcha_solved' => wasCaptchaJustSolved(),
              'whitelisted' => $unknown === null ? null : $unknown === 0, 'unknown' => $unknown, 'tracker_mode' => trackerMode($cfg)]);
