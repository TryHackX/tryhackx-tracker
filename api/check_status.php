<?php
$input = readJsonBody();

if (isCaptchaRequired($cfg, 'status')) requireCaptcha($input, $cfg);

$query = trim(strInput($input, 'search_query'));
$email = trim(strInput($input, 'email'));

if (empty($query)) {
    jsonResponse(['error' => __('api.status.query_required')], 400);
}

if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    jsonResponse(['error' => __('api.status.email_required')], 400);
}

if (!rateLimitAllow('status', ipBucket(getClientIp($cfg)), (int)($cfg['rate_limit_status'] ?? 20))) {
    jsonResponse(['error' => __('api.status.too_many')], 429);
}

$report = null;
$isArchived = false;
$cols = 'id, group_id, name, email, company, representative, objectTitle, link, infoHash, magnet_link, opened_at, checked, blocked, timestamp';

if (preg_match('/^[a-fA-F0-9]{40}$/', $query)) {
    foreach (['reports', 'archives'] as $table) {
        $stmt = $db->prepare("SELECT $cols FROM `$table` WHERE infoHash = ? AND email = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([strtolower($query), $email]);
        $found = $stmt->fetch();
        if ($found && (!$report || (int)$found['id'] > (int)$report['id'])) [$report, $isArchived] = [$found, $table === 'archives'];
    }
} else {
    $reportId = (int)$query;
    if ($reportId < 1) {
        jsonResponse(['error' => __('api.status.invalid_number')], 400);
    }

    $stmt = $db->prepare("SELECT $cols FROM reports WHERE id = ? AND email = ?");
    $stmt->execute([$reportId, $email]);
    $report = $stmt->fetch();

    if (!$report) {
        $stmt = $db->prepare("SELECT $cols FROM archives WHERE id = ? AND email = ?");
        $stmt->execute([$reportId, $email]);
        $report = $stmt->fetch();
        if ($report) $isArchived = true;
    }
}

addCaptchaPoints($cfg, 'status');

if (!$report) {
    jsonResponse(['error' => 'not_found']);
}

$report['blocked'] = isHashBlocked($db, $cfg, (string)$report['infoHash']) ? 1 : 0;
$case = $report['group_id'] !== null ? reportCaseRows($db, $report) : [];

$ids = implode(',', array_map('intval', array_column($case, 'id')) ?: [(int)$report['id']]);
$stmt = $db->prepare("SELECT message, message_format, timestamp FROM sent_emails WHERE report_id IN ($ids) AND to_email = ?
                         AND message NOT IN ('Submission confirmation', 'Report is now under review.') AND message NOT LIKE 'Status changed to: %' ORDER BY id DESC LIMIT 1");
$stmt->execute([$report['email']]);
$letter = $stmt->fetch();

$response = [
    'success' => true,
    'id' => (int)$report['id'],
    'name' => maskName($report['name']),
    'email' => maskEmail($report['email']),
    'company' => $report['company'],
    'representative' => $report['representative'],
    'objectTitle' => $report['objectTitle'],
    'link' => $report['link'],
    'infoHash' => $report['infoHash'],
    'status' => $isArchived ? 'archived' : reportState($report),
    'blocked' => (bool)$report['blocked'],
    'checked' => (bool)$report['checked'],
    'archived' => $isArchived,
    'timestamp' => mailWhen($report['timestamp'], $cfg),
    'full_access' => true,
    'team_message' => $letter ? ['html' => reportTextHtml((string)$letter['message'], (string)$letter['message_format'], $cfg), 'date' => mailWhen($letter['timestamp'], $cfg)] : null,
];
if (count($case) > 1) foreach ($case as $r) {
    $is = isHashBlocked($db, $cfg, (string)$r['infoHash']);
    $response['torrents'][] = ['id' => (int)$r['id'], 'infoHash' => $r['infoHash'], 'status' => $r['archived'] ? 'archived' : reportState(['blocked' => $is] + $r),
                               'blocked' => $is, 'checked' => (bool)$r['checked'], 'archived' => $r['archived']];
}
if (!empty($report['magnet_link'])) {
    $response['magnet_link'] = $report['magnet_link'];
}

$response['captcha_solved'] = wasCaptchaJustSolved();
jsonResponse($response);
