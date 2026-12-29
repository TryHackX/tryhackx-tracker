<?php
if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['error' => __('api.common.method_not_allowed')], 405);
}
$rawBody = $_SERVER['REQUEST_METHOD'] === 'POST' ? apiReadRawBody() : '';
$client  = apiAuthenticate($db, $cfg, 'v1/whitelist/status', $rawBody);
apiRequireScope($client, 'whitelist');

$items = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $payload = json_decode((string)$rawBody, true);
    if (!is_array($payload)) {
        jsonResponse(['ok' => false, 'error' => 'invalid_json', 'message' => 'Body must be a JSON object.'], 422);
    }
    $items = (array)($payload['items'] ?? $payload['hashes'] ?? []);
} else {
    $q = strInput($_GET, 'hash', strInput($_GET, 'hashes'));
    if ($q !== '') $items = preg_split('/[\s,]+/', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
}
$items = array_values($items);
if (!$items)                          jsonResponse(['ok' => false, 'error' => 'no_items'], 422);
if (count($items) > API_MAX_ITEMS)    jsonResponse(['ok' => false, 'error' => 'too_many_items', 'max' => API_MAX_ITEMS], 422);

$parsed = [];
$wanted = [];
foreach ($items as $i => $it) {
    $token = is_array($it) ? (string)($it['magnet'] ?? $it['hash'] ?? '') : (string)$it;
    $p = parseMagnetOrHash(trim($token));
    $parsed[$i] = $p;
    if ($p['hash'] !== null) $wanted[strtolower($p['hash'])] = true;
}

$rows = [];
foreach (array_chunk(array_keys($wanted), WL_SQL_IN_CHUNK) as $chunk) {
    if (!$chunk) continue;
    $ph = implode(',', array_fill(0, count($chunk), '?'));
    $st = $db->prepare("SELECT info_hash, name, banned, review_status, probe_status, review_note, reviewed_at,
                               created_at, api_client_id
                          FROM whitelist WHERE info_hash IN ($ph)");
    $st->execute($chunk);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[strtolower((string)$r['info_hash'])] = $r;
}

$removals = wlRemovalStates($db, (int)$client['id'], array_keys($rows));

$results = [];
$summary = ['unknown' => 0, 'pending' => 0, 'rejected' => 0, 'failed' => 0, 'live' => 0, 'banned' => 0, 'invalid' => 0];
foreach ($parsed as $i => $p) {
    $input = mb_substr((string)($p['input'] ?? ''), 0, 200);
    if ($p['hash'] === null) {
        $summary['invalid']++;
        $results[] = ['index' => $i, 'input' => $input, 'hash' => null, 'status' => 'invalid',
                      'error' => $p['error'] ?? 'invalid'];
        continue;
    }
    $hash = strtolower($p['hash']);
    $row  = $rows[$hash] ?? null;
    if (!$row) {
        $summary['unknown']++;
        $results[] = ['index' => $i, 'input' => $input, 'hash' => $hash, 'status' => 'unknown',
                      'served' => false, 'mine' => false];
        continue;
    }
    $state = whitelistStateOf($row);
    $status = ['review' => 'pending', 'probing' => 'live'][$state] ?? $state;
    $mine = (int)($row['api_client_id'] ?? 0) === (int)$client['id'];
    $summary[$status]++;
    $results[] = [
        'index'        => $i,
        'input'        => $input,
        'hash'         => $hash,
        'status'       => $status,
        'served'       => $status === 'live',
        'mine'         => $mine,
        'name'         => $row['name'] !== null ? (string)$row['name'] : null,
        'review_note'  => $mine ? ($row['review_note'] !== null ? (string)$row['review_note'] : null) : null,
        'removal'      => $mine ? $removals[$hash] ?? null : null,
        'reviewed_at'  => $row['reviewed_at'] !== null ? date('c', strtotime((string)$row['reviewed_at'])) : null,
        'submitted_at' => $row['created_at'] !== null ? date('c', strtotime((string)$row['created_at'])) : null,
    ];
}

jsonResponse([
    'ok' => true,
    'results' => $results,
    'summary' => $summary,
    'mode' => trackerMode($cfg),
    'server_time' => time(),
]);
