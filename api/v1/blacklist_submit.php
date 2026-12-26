<?php
$rawBody = apiReadRawBody();
$client  = apiAuthenticate($db, $cfg, 'v1/blacklist/submit', $rawBody);
apiRequireScope($client, 'abuse');

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload) || !isset($payload['items']) || !is_array($payload['items'])) {
    jsonResponse(['ok' => false, 'error' => 'invalid_json', 'message' => 'Body must be a JSON object with an "items" array.'], 422);
}
$items = array_values($payload['items']);
if (count($items) === 0) jsonResponse(['ok' => false, 'error' => 'no_items'], 422);
if (count($items) > API_MAX_ITEMS) jsonResponse(['ok' => false, 'error' => 'too_many_items', 'max' => API_MAX_ITEMS], 422);

$autoBlock = (int)($client['abuse_auto_block'] ?? 0) === 1;
$required  = apiClientCleanFields((string)($client['required_fields'] ?? ''), 'abuse');
$clientId  = (int)($client['id'] ?? 0);
$ip        = getClientIp($cfg);

$reporterOf = static function ($src) : array {
    $g = static fn($k) => (is_array($src) && isset($src[$k]) && is_scalar($src[$k])) ? trim((string)$src[$k]) : '';
    return [
        'name'           => mb_substr($g('name'), 0, 255),
        'representative' => mb_substr($g('representative'), 0, 255),
        'company'        => mb_substr($g('company'), 0, 255),
        'email'          => mb_substr($g('email'), 0, 255),
    ];
};
$baseReporter = $reporterOf($payload['reporter'] ?? null);
$baseStatement = $payload['statement'] ?? null;
$statementOf = static fn($v): ?string => $v === true || $v === 1 ? '1'
                              : (is_string($v) && trim($v) !== '' && strtolower(trim($v)) !== 'false' ? mb_substr(typedText($v), 0, 1000) : null);

$maxMsg = (int)($cfg['max_message_length'] ?? 2000);
$results = [];
$toBlock = [];
$summary = ['received' => 0, 'blocked' => 0, 'duplicate' => 0, 'already_blocked' => 0, 'invalid' => 0];

$dupSt   = $db->prepare("SELECT id, api_client_id FROM reports WHERE infoHash = ? AND checked = 0 AND blocked = 0
                          AND (api_client_id = ? OR (email <> '' AND email = ?)) ORDER BY api_client_id = ? DESC, id LIMIT 1");
$insSt   = $db->prepare(
    "INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash,
                          magnet_link, ip, add_message, checked, blocked, api_client_id, statement, timestamp)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, NOW())");

foreach ($items as $i => $it) {
    $row = ['index' => $i, 'input' => null, 'hash' => null, 'status' => 'invalid', 'report_id' => null, 'error' => null];
    $token = '';
    if (is_array($it)) {
        if (!empty($it['magnet']) && is_string($it['magnet'])) $token = $it['magnet'];
        elseif (!empty($it['hash']) && is_string($it['hash'])) $token = $it['hash'];
    } elseif (is_string($it)) {
        $token = $it;
    }
    $row['input'] = mb_substr(trim($token), 0, 120);
    $p = parseMagnetOrHash(trim($token));
    if ($p['hash'] === null) {
        $row['error'] = $p['error'] ?? 'invalid_hash';
        $summary['invalid']++; $results[] = $row; continue;
    }
    $hash = strtolower($p['hash']);
    $row['hash'] = $hash;

    $title    = is_array($it) && isset($it['title']) && is_string($it['title']) ? trim($it['title']) : (string)($p['name'] ?? '');
    $evidence = is_array($it) && isset($it['evidence_url']) && is_string($it['evidence_url']) ? trim($it['evidence_url']) : '';
    $reason   = is_array($it) && isset($it['reason']) && is_string($it['reason']) ? trim($it['reason']) : '';
    $reporter = (is_array($it) && isset($it['reporter']) && is_array($it['reporter']))
        ? $reporterOf($it['reporter']) : $baseReporter;
    $statement = $statementOf((is_array($it) && array_key_exists('statement', $it)) ? $it['statement'] : $baseStatement);

    $evidence = $evidence === '' || strlen($evidence) > 500 ? '' : (richtextSafeUrl($evidence) ?? '');

    if ($reporter['email'] !== '' && filter_var($reporter['email'], FILTER_VALIDATE_EMAIL) === false) {
        $row['error'] = 'invalid_email';
        $summary['invalid']++; $results[] = $row; continue;
    }

    $have = [
        'title'        => $title !== '',
        'evidence_url' => $evidence !== '',
        'reason'       => $reason !== '',
        'reporter'     => $reporter['name'] !== '' && $reporter['representative'] !== ''
                          && $reporter['company'] !== '' && $reporter['email'] !== '',
        'statement'    => $statement !== null,
    ];
    $missing = array_values(array_filter($required, static fn($f) => empty($have[$f])));
    if ($missing) {
        $row['error'] = 'missing_' . $missing[0];
        $summary['invalid']++; $results[] = $row; continue;
    }

    if (isHashBlocked($db, $cfg, $hash)) {
        $row['status'] = 'already_blocked';
        $summary['already_blocked']++; $results[] = $row; continue;
    }
    $dupSt->execute([$hash, $clientId, $reporter['email'], $clientId]);
    $existing = $dupSt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($existing && (!$autoBlock || isset($toBlock[$hash]))) {
        $row['status'] = 'duplicate';
        $row['report_id'] = (int)$existing['id'];
        $summary['duplicate']++; $results[] = $row; continue;
    }
    if ($existing && (int)$existing['api_client_id'] === $clientId) {
        $row['report_id'] = (int)$existing['id'];
        $row['status'] = 'received';
        $summary['received']++;
        $toBlock[$hash] = ['source_id' => $row['report_id'], 'reason' => 'API report #' . $row['report_id'] . ' (' . ($client['label'] ?? $client['key_id']) . ')'];
        $results[] = $row; continue;
    }

    $magnet = str_starts_with(strtolower(trim($token)), 'magnet:') ? mb_substr(trim($token), 0, 2000) : null;
    $insSt->execute([
        mb_substr($reporter['name'], 0, 255),
        mb_substr($reporter['representative'], 0, 255),
        mb_substr($reporter['company'], 0, 255),
        mb_substr($reporter['email'], 0, 255),
        mb_substr($title, 0, 255),
        mb_substr($evidence, 0, 500),
        $hash,
        $magnet,
        $ip,
        mb_substr($reason, 0, max(1, $maxMsg)),
        $clientId ?: null,
        $statement,
    ]);
    $reportId = (int)$db->lastInsertId();
    $row['report_id'] = $reportId;
    $row['status'] = 'received';
    $summary['received']++;

    if ($autoBlock) {
        $toBlock[$hash] = ['source_id' => $reportId, 'reason' => 'API report #' . $reportId . ' (' . ($client['label'] ?? $client['key_id']) . ')'];
    }
    $results[] = $row;
}

if ($toBlock) {
    $block = trackerBlockHashes($db, $cfg, array_map('strval', array_keys($toBlock)), ['source' => 'report'], $toBlock);
    $done = [];
    foreach ($results as &$row) {
        if ($row['status'] !== 'received') continue;
        $row['status'] = 'blocked';
        $summary['blocked']++; $summary['received']--;
        if (!$block['ok']) { $row['error'] = 'blocked_in_database_only'; continue; }
        $done[] = $row['hash'];
    }
    unset($row);
    closeBlockedReports($db, $cfg, $done, array_column($toBlock, 'source_id'));
}

auditNote(['target_type' => 'api_client', 'target_id' => $client['label'] ?? $client['key_id'], 'with' => ['n' => count($items)], 'detail' => $summary + ['auto_block' => $autoBlock]]);

jsonResponse([
    'ok' => true,
    'results' => $results,
    'summary' => $summary,
    'auto_block' => $autoBlock,
    'required_fields' => $required,
    'server_time' => time(),
]);
