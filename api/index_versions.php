<?php
if (!indexEnabled($cfg) || ($cfg['index_search_enabled'] ?? '1') !== '1') jsonResponse(['error' => __('api.index.search_unavailable')], 404);
if (!userCan($db, $cfg, 'index.browse')) jsonResponse(['error' => __('api.index.search_access_required')], 403);
$hash = strtolower(trim(strInput($_GET, 'hash')));
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (!isValidInfoHash($hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);
$canWl = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
$canMagnet = userCan($db, $cfg, 'index.magnet');
[$idx, $wl] = indexInfoRows($db, $cfg, $hash, $canWl);
if (!$idx && !$wl) jsonResponse(['error' => __('api.index.not_found_dot')], 404);

$by = factsVersionsBy($db, $cfg, $hash, (string)($idx['name'] ?? $wl['name']));
$rows = $by !== null ? factsVersions($db, $cfg, $by, $hash, $canWl) : [];
$tags = factsChipsOn($cfg, 'info') ? tagsForHashes($db, array_column($rows, 'info_hash'), null, false) : [];
jsonResponse(['success' => true, 'rows' => array_map(static fn(array $r): array => [
    'info_hash' => $canMagnet ? $r['info_hash'] : null,
    'name' => $r['name'], 'size' => $r['size'], 'seeders' => (int)$r['seeders'], 'leechers' => (int)$r['leechers'],
    'facts' => tagsMergeChips(factsRowChips(null, (string)$r['name'], $cfg, 'info'), $tags[$r['info_hash']] ?? null, $cfg),
], $rows)]);
