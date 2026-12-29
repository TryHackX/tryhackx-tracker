<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
if (!indexEnabled($cfg) || ($cfg['index_search_enabled'] ?? '1') !== '1') jsonResponse(['error' => 'search_disabled'], 400);
if (!userCan($db, $cfg, 'index.browse') || !userCan($db, $cfg, 'index.files')) {
    jsonResponse(['error' => currentUser($db) ? 'no_permission' : 'login_required'], 403);
}
$perHour = (int)($cfg['rate_limit_index_search'] ?? 120);
if (!rateLimitAllow('idxfiles', ipBucket(getClientIp($cfg)), $perHour, 3600)) rateLimitRefuse('idxfiles', ipBucket(getClientIp($cfg)), $perHour);

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$hash = strtolower(trim(strInput($_GET, 'hash')));
if (!isValidInfoHash($hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);

$batch    = indexFilesBatch($cfg);
$maxTotal = indexFilesMax($cfg);
$limit    = max(IDX_FILES_BATCH_MIN, min($batch, (int)($_GET['limit'] ?? $batch)));
$offset   = max(0, (int)($_GET['offset'] ?? 0));
$canMore = userCan($db, $cfg, 'index.files_all');
if ($offset > 0 && !$canMore) jsonResponse(['error' => 'no_permission'], 403);
if ($offset >= $maxTotal) {
    jsonResponse(['success' => true, 'name' => null, 'files' => [], 'truncated' => false, 'capped' => true,
                  'offset' => $offset, 'next' => $offset, 'can_more' => $canMore,
                  'limit' => 0, 'max' => $maxTotal,
                  'files_count' => null, 'stored_total' => null, 'stored_short' => false]);
}
$limit = min($limit, $maxTotal - $offset);
$files = [];
$name = null;
$filesCount = null;

$filesKind = '';
$filesOwner = null;

$st = $db->prepare("SELECT name, files_count FROM index_hashes WHERE info_hash = ?");
$st->execute([$hash]);
$idx = $st->fetch(PDO::FETCH_ASSOC);
if ($idx && !indexHiddenRows($db, $cfg, [['info_hash' => $hash, 'name' => $idx['name']]])) {
    $name = $idx['name'];
    [$files, $filesCount] = indexFilesPage($db, 'index_files', $hash, $idx['files_count'] !== null ? (int)$idx['files_count'] : null, $limit + 1, $offset);
    $filesKind = 'index';
    $filesOwner = $hash;
} elseif (userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1') {
    $st = $db->prepare("SELECT id, name, files_count FROM whitelist WHERE info_hash = ? AND " . WL_SERVED_SQL);
    $st->execute([$hash]);
    $wl = $st->fetch(PDO::FETCH_ASSOC);
    if ($wl) {
        $name = $wl['name'];
        [$files, $filesCount] = indexFilesPage($db, 'whitelist_files', (int)$wl['id'], $wl['files_count'] !== null ? (int)$wl['files_count'] : null, $limit + 1, $offset);
        $filesKind = 'whitelist';
        $filesOwner = (int)$wl['id'];
    }
}
if ($name === null && !$files) jsonResponse(['error' => __('api.common.not_found')], 404);
$fileIds = array_column($files, 'id');
$files = array_map(static fn(array $f): array => ['path' => $f['path'], 'size' => $f['size']], $files);

$short = indexFilesShortfall($filesCount, count($files), $limit, $offset);
$truncated = $short['truncated'];
if ($truncated) { $files = array_slice($files, 0, $limit); $fileIds = array_slice($fileIds, 0, $limit); }

$matchTerm = mb_substr(trim(strInput($_GET, 'search')), 0, 200);
$matches = null;
if ($matchTerm !== '' && $offset === 0 && $filesKind !== '') {
    $pageLast = $fileIds ? (int)end($fileIds) : 0;
    $matches = indexFileListMatches($db, $cfg, $filesKind, $filesOwner, $matchTerm, $pageLast);
}
$capped = indexFilesCapped($truncated, $offset, count($files), $maxTotal);
if ($capped) $truncated = false;
$blind = $capped || $truncated || (!$files && $offset > 0);
$out = ['success' => true, 'name' => $name, 'files' => $files, 'truncated' => $truncated,
        'capped' => $capped, 'offset' => $offset, 'next' => $offset + count($files), 'can_more' => $canMore,
        'limit' => $limit, 'max' => $maxTotal,
        'files_count' => $filesCount,
        'stored_total' => $blind ? null : $short['stored'],
        'stored_short' => !$blind && $short['short']];
if ($matches !== null) {
    $out['matches'] = $matches['rows'];
    $out['matches_more'] = $matches['more'];
}
jsonResponse($out);
