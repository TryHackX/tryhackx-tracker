<?php
if (!panelCan($db, $cfg, 'panel.whitelist.content')) {
    jsonResponse(['error' => __('api.common.forbidden')], 403);
}

$input = readJsonBody();
$op = (string)($input['op'] ?? '');
if (!in_array($op, ['approve', 'reject'], true)) jsonResponse(['error' => __('api.common.unknown_op')], 400);

$ids = array_values(array_filter(array_map('intval', (array)($input['ids'] ?? [])), static fn($i) => $i > 0));
$hashes = [];
foreach ((array)($input['hashes'] ?? []) as $h) {
    $h = strtolower(trim((string)$h));
    if (preg_match('/^[0-9a-f]{40}$/', $h)) $hashes[] = $h;
}
if (!$ids && !$hashes) jsonResponse(['error' => __('api.common.invalid_id')], 400);

$note = mb_substr(trim((string)($input['note'] ?? '')), 0, 255) ?: null;
$status = $op === 'approve' ? 'approved' : 'rejected';
$from = $op === 'approve' && !empty($input['force']) && count($ids) + count($hashes) === 1 ? "'pending','rejected'" : "'pending'";

$changed = 0;
foreach ([['id', $ids], ['info_hash', $hashes]] as [$col, $keys]) {
    foreach (array_chunk($keys, WL_SQL_IN_CHUNK) as $chunk) {
        if (!$chunk) continue;
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("UPDATE whitelist SET review_status = ?, review_note = ?, reviewed_at = NOW()
                             WHERE review_status IN ($from) AND `$col` IN ($ph)");
        $st->execute(array_merge([$status, $note], $chunk));
        $changed += $st->rowCount();
    }
}

$regen = $reload = null;
if ($changed > 0 && $op === 'approve') {
    try { $regen = whitelistRegenerate($db, $cfg); } catch (\Throwable $e) { $regen = ['ok' => false, 'error' => $e->getMessage()]; }
    if ($regen['ok'] && trackerMode($cfg) === 'whitelist') {
        whitelistMarkDirty(false);
        $reload = whitelistMaybeReload($cfg);
    }
}

if ($changed > 0 && $op === 'approve') {
    $words = $hashes;
    foreach (array_chunk($ids, WL_SQL_IN_CHUNK) as $chunk) {
        $st = $db->prepare("SELECT info_hash FROM whitelist WHERE id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
        $st->execute($chunk);
        array_push($words, ...$st->fetchAll(PDO::FETCH_COLUMN));
    }
    contentMoveToWhitelist($db, $cfg, $words);
}

if ($changed === 0) auditSuppress();
if ($ids) {
    $some = array_slice($ids, 0, 50);
    $ph = implode(',', array_fill(0, count($some), '?'));
    $st = $db->prepare("SELECT info_hash FROM whitelist WHERE id IN ($ph)");
    $st->execute($some);
    $hashes = array_merge($hashes, $st->fetchAll(PDO::FETCH_COLUMN));
}
auditNote(['target_type' => 'hash', 'target_id' => $hashes[0] ?? '', 'say' => 'whitelist.review.' . $op, 'with' => ['n' => $changed],
           'detail' => ['hashes' => array_slice($hashes, 0, 50), 'changed' => $changed, 'note' => $note]]);
jsonResponse(['success' => true, 'changed' => $changed, 'status' => $status, 'regen' => $regen, 'reload' => $reload]);
