<?php
$input = readJsonBody();

requireCsrf($input['csrf_token'] ?? null);

$ip = getClientIp($cfg);
if (!rateLimitAllow('appeal_try', ipBucket($ip), 30)) {
    jsonResponse(['error' => 'rate_limit'], 429);
}

if (isCaptchaRequired($cfg, 'appeal')) requireCaptcha($input, $cfg);

$infoHash = strtolower(trim(strInput($input, 'infoHash')));
$reportId = (int)strInput($input, 'report_id', '0');
$appealType = trim(strInput($input, 'appeal_type', 'unblock'));
$name = typedText(strInput($input, 'name'));
$email = trim(strInput($input, 'email'));
$message = typedText(strInput($input, 'message'), true);

$errors = [];
if (!isValidInfoHash($infoHash)) $errors[] = 'infoHash';
if ($name === '' || mb_strlen($name) > 255) $errors[] = 'name';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'email';
if ($message === '') $errors[] = 'message';
if (!in_array($appealType, ['unblock', 'block'], true)) $appealType = 'unblock';

if ($errors) {
    jsonResponse(['error' => __('api.common.validation_failed'), 'fields' => $errors], 400);
}

if ($reportId > 0) {
    $report = null;
    $stmt = $db->prepare("SELECT id FROM reports WHERE id = ? AND infoHash = ?");
    $stmt->execute([$reportId, $infoHash]);
    $report = $stmt->fetch();
    if (!$report) {
        $stmt = $db->prepare("SELECT id FROM archives WHERE id = ? AND infoHash = ?");
        $stmt->execute([$reportId, $infoHash]);
        $report = $stmt->fetch();
    }
    if (!$report) {
        jsonResponse(['error' => __('api.appeal.report_mismatch'), 'fields' => ['report_id']], 404);
    }
} else {
    $stmt = $db->prepare("SELECT id FROM reports WHERE infoHash = ? LIMIT 1");
    $stmt->execute([$infoHash]);
    $report = $stmt->fetch();
    if (!$report) {
        $stmt = $db->prepare("SELECT id FROM archives WHERE infoHash = ? LIMIT 1");
        $stmt->execute([$infoHash]);
        $report = $stmt->fetch();
    }
    if (!$report && ($appealType !== 'unblock' || !isHashBlocked($db, $cfg, $infoHash))) {
        jsonResponse(['error' => __($appealType === 'unblock' ? 'api.appeal.not_blocked' : 'api.appeal.no_report_for_hash')], 404);
    }
    $reportId = $report ? (int)$report['id'] : null;
}

$stmt = $db->prepare("SELECT id FROM appeals WHERE infoHash = ? AND email = ? AND status = 'pending'");
$stmt->execute([$infoHash, $email]);
if ($stmt->fetch()) {
    jsonResponse(['error' => __('api.appeal.pending_exists')], 409);
}

$maxMsg = (int)($cfg['max_appeal_message_length'] ?? $cfg['max_message_length'] ?? 2000);
if (mb_strlen($message) > $maxMsg) {
    jsonResponse(['error' => __('api.report.message_too_long', ['max' => $maxMsg]), 'fields' => ['message']], 400);
}

if (!rateLimitAllow('appeal', ipBucket($ip), (int)($cfg['rate_limit_appeal'] ?? 5))) {
    jsonResponse(['error' => 'rate_limit'], 429);
}

$stmt = $db->prepare(
    "INSERT INTO appeals (infoHash, report_id, name, email, message, appeal_type, status, ip, timestamp)
     VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, NOW())"
);
$stmt->execute([$infoHash, $reportId, $name, $email, $message, $appealType, $ip]);

$appealId = (int)$db->lastInsertId();

try {
    if (confirmMailAllow($cfg)) @sendAppealConfirmation($db, $appealId, $cfg);
} catch (\Throwable $e) {
}

addCaptchaPoints($cfg, 'appeal');
jsonResponse(['success' => true, 'id' => $appealId, 'captcha_solved' => wasCaptchaJustSolved()]);
