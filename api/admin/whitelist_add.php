<?php
$input = readJsonBody();
$text = (string)($input['input'] ?? '');
$name = isset($input['name']) ? cleanTorrentName((string)$input['name']) : null;

if (trim($text) === '') {
    jsonResponse(['error' => __('api.wl.no_input')], 400);
}

$parsed = parseHashInput($text, 500);
$items = $parsed['items'];

$hasValid = false;
foreach ($items as &$it) {
    if ($it['hash'] !== null) {
        $hasValid = true;
        if ($name !== null && ($it['name'] === null || $it['name'] === '')) $it['name'] = $name;
    }
}
unset($it);

if (!$hasValid) {
    $results = [];
    foreach ($items as $i => $it) {
        $results[] = ['index' => $i, 'input' => $it['input'], 'hash' => null, 'status' => 'invalid', 'error' => $it['error'] ?? 'invalid'];
    }
    jsonResponse(['error' => __('api.wl.no_valid_hashes'), 'results' => $results, 'too_many' => $parsed['too_many']], 400);
}

$r = whitelistAddHashes($db, $cfg, $items, ['source' => 'admin', 'ip' => getClientIp($cfg), 'auto_meta' => true]);

$added = array_values(array_filter(array_map(fn($one) => $one['status'] === 'added' ? $one['hash'] : null, $r['results'])));
auditNote(['target_type' => 'hash', 'target_id' => $added[0] ?? ($r['results'][0]['hash'] ?? ''), 'with' => ['added' => (int)$r['summary']['added'], 'exists' => (int)($r['summary']['exists'] ?? 0)],
           'detail' => ['added' => array_slice($added, 0, 50)] + $r['summary']]);
jsonResponse([
    'success' => true,
    'results' => $r['results'],
    'summary' => $r['summary'],
    'file' => $r['file'],
    'reload' => $r['reload'],
    'active_in_seconds' => $r['active_in_seconds'],
    'too_many' => $parsed['too_many'],
]);
