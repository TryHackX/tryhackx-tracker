<?php
$rawBody = apiReadRawBody();
$client  = apiAuthenticate($db, $cfg, 'v1/whitelist/submit', $rawBody);
apiRequireScope($client, 'whitelist');

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload) || !isset($payload['items']) || !is_array($payload['items'])) {
    jsonResponse(['ok' => false, 'error' => 'invalid_json', 'message' => 'Body must be a JSON object with an "items" array.'], 422);
}
$client = imagesConsentNote($db, $client, $payload['copy_images'] ?? null);
$items = array_values($payload['items']);
if (count($items) === 0) {
    jsonResponse(['ok' => false, 'error' => 'no_items'], 422);
}
if (count($items) > API_MAX_ITEMS) {
    jsonResponse(['ok' => false, 'error' => 'too_many_items', 'max' => API_MAX_ITEMS], 422);
}
$source = (isset($payload['source']) && $payload['source'] === 'forum') ? 'forum' : 'api';

$autoApprove = (int)($client['auto_approve'] ?? 1) === 1;
$requiredFields = apiClientCleanFields((string)($client['required_fields'] ?? ''), 'whitelist');

$parsed = [];
foreach ($items as $i => $it) {
    $token = '';
    $name = null; $ref = null;
    if (is_array($it)) {
        if (!empty($it['magnet']) && is_string($it['magnet'])) $token = $it['magnet'];
        elseif (!empty($it['hash']) && is_string($it['hash'])) $token = $it['hash'];
        if (isset($it['name']) && is_string($it['name'])) $name = cleanTorrentName($it['name']);
        if (isset($it['ref']) && is_array($it['ref'])) {
            $ref = [];
            foreach (['post_id', 'discussion_id'] as $k) if (isset($it['ref'][$k]) && is_numeric($it['ref'][$k])) $ref[$k] = (int)$it['ref'][$k];
            if (!empty($it['ref']['url']) && is_string($it['ref']['url']) && preg_match('#^https?://#i', $it['ref']['url'])) $ref['url'] = mb_substr($it['ref']['url'], 0, 300);
            if (($it['ref']['first'] ?? null) === true) $ref['first'] = true;
        }
    } elseif (is_string($it)) {
        $token = $it;
    }
    $p = parseMagnetOrHash(trim($token));
    if ($p['name'] === null && $name !== null) $p['name'] = $name;
    $p['ref'] = $ref;
    if ($p['hash'] !== null && $requiredFields) {
        $have = [
            'name'      => $p['name'] !== null && trim((string)$p['name']) !== '',
            'url'       => is_array($ref) && !empty($ref['url']),
            'source_id' => is_array($ref) && (!empty($ref['post_id']) || !empty($ref['discussion_id'])),
        ];
        $missing = array_values(array_filter($requiredFields, static fn($f) => empty($have[$f])));
        if ($missing) {
            $p['hash'] = null;
            $p['error'] = 'missing_' . $missing[0];
        }
    }
    $parsed[$i] = $p;
}

$results = array_fill(0, count($parsed), null);
$summary = ['added' => 0, 'exists' => 0, 'banned' => 0, 'invalid' => 0, 'pending' => 0];
$groups = [];
foreach ($parsed as $i => $p) {
    $gk = $p['ref'] ? json_encode($p['ref']) : '';
    $groups[$gk][] = $i;
}
$activeIn = 0;
foreach ($groups as $gk => $idxs) {
    $chunk = [];
    foreach ($idxs as $i) $chunk[] = $parsed[$i];
    $r = whitelistAddHashes($db, $cfg, $chunk, [
        'source' => $source, 'ip' => getClientIp($cfg), 'api_client_id' => (int)$client['id'],
        'ref' => $gk !== '' ? json_decode($gk, true) : null,
        'review' => $autoApprove ? 'none' : 'pending', 'quiet' => true,
    ]);
    foreach ($r['results'] as $j => $res) {
        $i = $idxs[$j];
        $status = ($res['status'] === 'added' && !$autoApprove) ? 'pending' : $res['status'];
        $results[$i] = ['index' => $i, 'input' => mb_substr((string)$res['input'], 0, 200), 'hash' => $res['hash'], 'status' => $status, 'error' => $res['error']];
    }
    foreach (['exists', 'banned', 'invalid'] as $k) $summary[$k] += (int)($r['summary'][$k] ?? 0);
    $summary[$autoApprove ? 'added' : 'pending'] += (int)($r['summary']['added'] ?? 0);
    if ($activeIn >= 0) $activeIn = $r['active_in_seconds'] === null ? -1 : max($activeIn, $r['active_in_seconds']);
}
if ($summary['added'] > 0) shoutSystemWhitelistAdded($db, $cfg, $summary['added'], null);

$new = array_values(array_filter(array_map(fn($one) => in_array($one['status'], ['added', 'pending'], true) ? $one['hash'] : null, $results)));
if (!$new) auditSuppress();
auditNote(['target_type' => 'hash', 'target_id' => $new[0] ?? '', 'with' => ['n' => count($new), 'exists' => $summary['exists']], 'detail' => ['hashes' => array_slice($new, 0, 50)] + $summary]);
jsonResponse([
    'ok' => true,
    'results' => $results,
    'summary' => $summary,
    'active_in_seconds' => $activeIn,
    'mode' => trackerMode($cfg),
    'auto_approve' => $autoApprove,
    'required_fields' => $requiredFields,
    'server_time' => time(),
] + imagesClientState($client));
