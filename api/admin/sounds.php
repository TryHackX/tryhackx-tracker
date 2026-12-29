<?php
require_once __DIR__ . '/../../includes/sounds.php';

$base = getBaseUrl();
$listing = function () use ($db, $base): array {
    $rows = [];
    foreach (soundCustomList($db) as $r) {
        $rows[] = ['id' => (int)$r['id'], 'sid' => 'c:' . (int)$r['id'], 'name' => (string)$r['name'], 'mime' => (string)$r['mime'],
                   'bytes' => (int)$r['bytes'], 'ms' => $r['duration_ms'] === null ? null : (int)$r['duration_ms'],
                   'url' => soundCustomUrl($r, $base), 'created_at' => (string)$r['created_at']];
    }
    return $rows;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse([
        'success'   => true,
        'sounds'    => $listing(),
        'builtins'  => soundLibraryForClient(soundBuiltins($base)),
        'max_bytes' => SOUNDS_MAX_BYTES,
        'max_count' => SOUNDS_MAX_CUSTOM,
        'max_ms'    => SOUNDS_MAX_MS,
    ]);
}

if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > SOUNDS_MAX_BYTES * 2) jsonResponse(['error' => __('api.sounds.too_large')], 413);
$input = readJsonBody();
$op = (string)($input['op'] ?? '');

if ($op === 'upload') {
    $b64 = (string)($input['data'] ?? '');
    if (($comma = strpos($b64, ',')) !== false && str_starts_with($b64, 'data:')) $b64 = substr($b64, $comma + 1);
    if (strlen($b64) > (int)(SOUNDS_MAX_BYTES * 4 / 3) + 16) jsonResponse(['error' => __('api.sounds.too_large')], 400);
    $bytes = base64_decode($b64, true);
    if ($bytes === false) jsonResponse(['error' => __('api.sounds.not_audio')], 400);
    $r = soundStore($db, (string)($input['name'] ?? ''), $bytes);
    if (!$r['ok']) jsonResponse(['error' => __($r['error'])], 400);
    auditNote(['target_type' => 'sound', 'target_id' => $r['row']['name'], 'detail' => ['id' => (int)$r['row']['id'], 'bytes' => strlen($bytes)]]);
    jsonResponse(['success' => true, 'message' => __('api.sounds.uploaded'), 'sounds' => $listing(),
                  'added' => ['id' => $r['row']['id'], 'sid' => 'c:' . $r['row']['id'], 'name' => $r['row']['name']]]);
}

if ($op === 'rename') {
    $r = soundRename($db, (int)($input['id'] ?? 0), (string)($input['name'] ?? ''));
    if (!$r['ok']) jsonResponse(['error' => __($r['error'])], $r['error'] === 'api.sounds.unknown' ? 404 : 400);
    auditNote(['target_type' => 'sound', 'target_id' => $r['row']['name'], 'detail' => ['id' => (int)$r['row']['id']]]);
    jsonResponse(['success' => true, 'message' => __('api.sounds.renamed'), 'sounds' => $listing(),
                  'renamed' => ['id' => $r['row']['id'], 'sid' => 'c:' . $r['row']['id'], 'name' => $r['row']['name']]]);
}

if ($op === 'delete') {
    $id = (int)($input['id'] ?? 0);
    auditNote(['target_type' => 'sound', 'target_id' => array_column(soundCustomList($db), 'name', 'id')[$id] ?? $id, 'detail' => ['id' => $id]]);
    if (!soundDelete($db, $id)) jsonResponse(['error' => __('api.sounds.unknown')], 404);
    jsonResponse(['success' => true, 'message' => __('api.sounds.deleted'), 'sounds' => $listing()]);
}

jsonResponse(['error' => __('api.common.unknown_op')], 400);
