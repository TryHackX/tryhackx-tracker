<?php
$id = (int)($_GET['id'] ?? 0);
$hash = strtolower(trim(strInput($_GET, 'hash')));
if ($id < 1 && !preg_match('/^[0-9a-f]{40}$/', $hash)) {
    jsonResponse(['error' => __('api.common.invalid_id')], 400);
}

if ($id >= 1) {
    $stmt = $db->prepare("SELECT * FROM whitelist WHERE id = ?");
    $stmt->execute([$id]);
} else {
    $stmt = $db->prepare("SELECT * FROM whitelist WHERE info_hash = ? LIMIT 1");
    $stmt->execute([$hash]);
}
$row = $stmt->fetch();
if (!$row) {
    jsonResponse(['error' => __('api.common.not_found')], 404);
}

$scrape = null;
try {
    $scrape = scrapeOpenTracker($db, $cfg, $row, false);
} catch (\Throwable $e) {
    $scrape = null;
}

$idx = null;
try {
    $st = $db->prepare("SELECT first_seen, last_seen, seen_count, last_seeders, last_leechers,
                               last_completed, peak_seeders, meta_status AS idx_meta_status,
                               total_size AS idx_total_size, files_count AS idx_files_count, promoted_at
                          FROM index_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([(string)$row['info_hash']]);
    $idx = $st->fetch() ?: null;
} catch (\Throwable $e) { $idx = null; }

$item = $row;
unset($item['meta_claim']);
$item['id'] = (int)$item['id'];
$item['banned'] = (int)$item['banned'];
$item['probe_error'] = wlProbeWhy($item['probe_error']);
$item['api_client_id'] = $item['api_client_id'] !== null ? (int)$item['api_client_id'] : null;
foreach (['total_size', 'files_count', 'piece_length', 'scrape_seeders', 'scrape_leechers', 'scrape_completed', 'meta_priority'] as $k) {
    if (array_key_exists($k, $item)) $item[$k] = $item[$k] !== null ? (int)$item[$k] : null;
}
$ref = null;
if (!empty($item['source_ref'])) {
    $decoded = json_decode((string)$item['source_ref'], true);
    if (is_array($decoded)) $ref = $decoded;
}
$item['source_ref'] = $ref;
if ($scrape) {
    $item['scrape_seeders'] = $scrape['seeders'];
    $item['scrape_leechers'] = $scrape['leechers'];
    $item['scrape_completed'] = $scrape['completed'];
    $item['scraped_at'] = $scrape['scraped_at'];
}

$filesAll   = (($_GET['files_all'] ?? '') === '1');
$filesMax   = indexFilesAdminMax($cfg);
$filesLimit = $filesAll ? $filesMax : indexFilesAdminBatch($cfg);
[$files, $item['files_count']] = indexFilesPage($db, 'whitelist_files', (int)$row['id'], $item['files_count'] ?? null, $filesLimit + 1);
$sf = indexFilesShortfall($item['files_count'] ?? null, count($files), $filesLimit);
$filesTruncated = $sf['truncated'];
if ($filesTruncated) $files = array_slice($files, 0, $filesLimit);
$filesCapped = indexFilesCapped($filesTruncated, 0, count($files), $filesMax);
if ($filesCapped) $filesTruncated = false;

$bs = $db->prepare("SELECT info_hash, reason, source, source_id, created_at FROM banned_hashes WHERE info_hash = ? LIMIT 1");
$bs->execute([$row['info_hash']]);
$bannedReason = $bs->fetch() ?: null;
if ($bannedReason) {
    $bannedReason['source_id'] = $bannedReason['source_id'] !== null ? (int)$bannedReason['source_id'] : null;
    $bannedReason['reason'] = banReasonText($bannedReason['reason']);
}

$apiClient = null;
if (!empty($row['api_client_id'])) {
    $cs = $db->prepare("SELECT id, label FROM api_clients WHERE id = ? LIMIT 1");
    $cs->execute([(int)$row['api_client_id']]);
    $c = $cs->fetch();
    if ($c) $apiClient = ['id' => (int)$c['id'], 'label' => (string)$c['label']];
}

jsonResponse([
    'item' => whitelistRowForStaff($item, panelCan($db, $cfg, 'panel.users.edit')),
    'magnet' => buildMagnet($row['info_hash'], $row['name'], $cfg),
    'files' => $files,
    'files_truncated' => $filesTruncated,
    'files_capped' => $filesCapped,
    'files_short' => $sf['short'],
    'scrape' => $scrape,
    'banned_reason' => $bannedReason,
    'api_client' => $apiClient,
    'index' => $idx,
    'content' => richtextContentFor($db, $cfg, $row['info_hash'], true),
    'rep_mode' => repMode($cfg),
    'facts' => tagsHashChips($db, $cfg, $row['info_hash'], null, true, true, true, 'panel'),
    'gallery' => thumbsOn($cfg, 'panel') ? thumbsGallery($db, $row['info_hash'], true) : [],
]);
