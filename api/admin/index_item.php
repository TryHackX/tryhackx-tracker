<?php
$hash = strtolower(trim(strInput($_GET, 'hash')));
if (!isValidInfoHash($hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);

$stmt = $db->prepare("SELECT * FROM index_hashes WHERE info_hash = ?");
$stmt->execute([$hash]);
$row = $stmt->fetch();
if (!$row) jsonResponse(['error' => __('api.index.entry_gone')], 404);

$item = $row;
unset($item['meta_claim']);
foreach (['seen_count', 'last_seeders', 'last_leechers', 'last_completed', 'peak_seeders', 'total_size', 'files_count', 'piece_length', 'meta_priority'] as $k) {
    if (array_key_exists($k, $item)) $item[$k] = $item[$k] !== null ? (int)$item[$k] : null;
}
$item['protected'] = ($item['protected_until'] !== null && strtotime((string)$item['protected_until']) >= time());
$item['promoted'] = $item['promoted_at'] !== null;

$scrape = null;
try { $scrape = indexScrapeOne($db, $cfg, $hash); } catch (\Throwable $e) { $scrape = null; }
if ($scrape) {
    $item['last_seeders'] = $scrape['seeders'];
    $item['last_leechers'] = $scrape['leechers'];
    $item['last_completed'] = $scrape['completed'];
}

$filesAll   = (($_GET['files_all'] ?? '') === '1');
$filesMax   = indexFilesAdminMax($cfg);
$filesLimit = $filesAll ? $filesMax : indexFilesAdminBatch($cfg);
[$files, $item['files_count']] = indexFilesPage($db, 'index_files', $hash, $item['files_count'] ?? null, $filesLimit + 1);
$sf = indexFilesShortfall($item['files_count'] ?? null, count($files), $filesLimit);
$filesTruncated = $sf['truncated'];
if ($filesTruncated) $files = array_slice($files, 0, $filesLimit);
$filesCapped = indexFilesCapped($filesTruncated, 0, count($files), $filesMax);
if ($filesCapped) $filesTruncated = false;

$wl = $db->prepare("SELECT id FROM whitelist WHERE info_hash = ? LIMIT 1");
$wl->execute([$hash]);
$isWhitelisted = (bool)$wl->fetchColumn();
$isBanned = isHashBanned($db, $hash);

jsonResponse([
    'item' => $item,
    'magnet' => buildMagnet($hash, $row['name'], $cfg),
    'files' => $files,
    'files_truncated' => $filesTruncated,
    'files_capped' => $filesCapped,
    'files_short' => $sf['short'],
    'scrape' => $scrape,
    'whitelisted' => $isWhitelisted,
    'banned' => $isBanned,
    'content' => richtextContentFor($db, $cfg, $hash, true),
    'facts' => tagsHashChips($db, $cfg, $hash, null, true, true, true, 'panel'),
    'gallery' => thumbsOn($cfg, 'panel') ? thumbsGallery($db, $hash, true) : [],
]);
