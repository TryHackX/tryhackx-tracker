<?php
$rows = reportsAsked($db, $input = readJsonBody(), 'archives');
$open = array_values(array_filter($rows, static fn(array $r): bool => !$r['blocked'] || !isHashBlocked($db, $cfg, $r['infoHash'])));
if (!$open) jsonResponse(['error' => __('api.report.already_blocked_2')], 400);

$each = [];
foreach ($open as $r) $each[strtolower($r['infoHash'])] = ['source_id' => (int)$r['id'], 'reason' => 'Report #' . $r['id'] . ' blocked (archive)'];
$hashes = array_keys($each);
$block = trackerBlockHashes($db, $cfg, $hashes, ['source' => 'report'], $each);
if (!$block['ok']) jsonResponse(['error' => __('api.report.block_not_done', ['problem' => $block['problem']]), 'suggestions' => $block['suggestions']], 409);

$ids = array_map('intval', array_column($open, 'id'));
$db->prepare("UPDATE archives SET blocked = 1, checked = 1 WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")")->execute($ids);
$closed = closeBlockedReports($db, $cfg, $hashes);
sendStatusNotification($db, $ids, 'blocked', $cfg, 'archives');

$response = ['success' => true, 'message' => count($open) > 1 ? __('api.report.many_blocked_archive', ['n' => count($open)])
    : ($block['mode'] === 'whitelist' ? __('api.report.hash_banned_archive') : __('api.report.hash_blocked_archive')), 'closed' => count($closed) + count($open)];
if ($block['warning'] !== null) $response['blacklist_warning'] = $block['warning'];
if ($block['reload']) $response['reload'] = $block['reload'];
$response['auto_closed'] = 0;
foreach ($hashes as $hash) $response['auto_closed'] += closeFulfilledAppeals($db, $hash, 'block', 0, $cfg);
jsonResponse($response);
