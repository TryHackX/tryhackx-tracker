<?php
$rows = reportsAsked($db, $input = readJsonBody(), 'reports');
$open = array_values(array_filter($rows, static fn(array $r): bool => !$r['blocked']));
if (!$open) jsonResponse(['error' => __('api.report.already_blocked_2')], 400);

$each = [];
foreach ($open as $r) $each[strtolower($r['infoHash'])] = ['source_id' => (int)$r['id'], 'reason' => 'Report #' . $r['id'] . ' blocked'];
$hashes = array_keys($each);
$block = trackerBlockHashes($db, $cfg, $hashes, ['source' => 'report'], $each);
if (!$block['ok']) jsonResponse(['error' => __('api.report.block_not_done', ['problem' => $block['problem']]), 'suggestions' => $block['suggestions']], 409);

$closed = closeBlockedReports($db, $cfg, $hashes);

$response = ['success' => true, 'message' => count($open) > 1 ? __('api.report.many_blocked', ['n' => count($open)])
    : ($block['mode'] === 'whitelist' ? __('api.report.hash_banned_archived') : __('api.report.hash_blocked_archived')), 'archived' => true, 'closed' => count($closed)];
if ($block['warning'] !== null) $response['blacklist_warning'] = $block['warning'];
if ($block['reload']) $response['reload'] = $block['reload'];
$response['auto_closed'] = 0;
foreach ($hashes as $hash) $response['auto_closed'] += closeFulfilledAppeals($db, $hash, 'block', 0, $cfg);
jsonResponse($response);
