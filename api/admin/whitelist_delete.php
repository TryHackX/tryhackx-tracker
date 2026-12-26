<?php
$input = readJsonBody();
$ids = $input['ids'] ?? [];
if (!is_array($ids)) $ids = [$ids];
$ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($v) => $v > 0)));

if (!$ids) {
    jsonResponse(['error' => __('api.wl.no_ids')], 400);
}
if (count($ids) > 500) {
    jsonResponse(['error' => __('api.wl.too_many_ids')], 400);
}

if (!empty($input['look'])) {
    auditSuppress();
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT COUNT(*) FROM whitelist WHERE id IN ($in) AND (description IS NOT NULL OR source_url IS NOT NULL)");
    $st->execute($ids);
    jsonResponse(['success' => true, 'texts' => (int)$st->fetchColumn()]);
}

$some = array_slice($ids, 0, 30);
$in = implode(',', array_fill(0, count($some), '?'));
$st = $db->prepare("SELECT info_hash, name FROM whitelist WHERE id IN ($in)");
$st->execute($some);
$torrents = array_map(fn($name) => mb_substr((string)$name, 0, 60), $st->fetchAll(PDO::FETCH_KEY_PAIR));
$removed = whitelistRemove($db, $cfg, $ids);
auditNote(['target_type' => 'hash', 'target_id' => array_key_first($torrents) ?? (string)$ids[0], 'with' => ['n' => $removed], 'detail' => ['torrents' => $torrents, 'n' => count($ids)]]);

jsonResponse(['success' => true, 'removed' => $removed]);
