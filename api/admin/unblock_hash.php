<?php
$input = readJsonBody();
$source = ($input['source'] ?? '') === 'archives' ? 'archives' : 'reports';
$rows = array_values(array_filter(reportsAsked($db, $input, $source), static fn(array $r): bool => (bool)$r['blocked']));
if (!$rows) jsonResponse(['error' => __('api.report.not_blocked')], 400);

$freed = [];
$response = ['success' => true, 'auto_closed' => 0];
$problem = null;
foreach ($rows as $r) {
    $unblock = trackerUnblockHash($db, $cfg, $r['infoHash']);
    if (!$unblock['ok']) { $problem = $unblock['problem']; break; }
    $freed[] = (int)$r['id'];
    if ($unblock['warning'] !== null) $response['blacklist_warning'] = $unblock['warning'];
    if ($unblock['reload']) $response['reload'] = $unblock['reload'];
    $response['auto_closed'] += closeFulfilledAppeals($db, $r['infoHash'], 'unblock', 0, $cfg);
}
if (!$freed) jsonResponse(['error' => $problem], 409);
if ($problem !== null) $response['blacklist_warning'] = $problem;
sendStatusNotification($db, $freed, 'unblocked', $cfg, $source);

$response['message'] = count($freed) > 1 ? __('api.report.many_unblocked', ['n' => count($freed)])
    : ($unblock['mode'] === 'whitelist' ? __('api.report.hash_unbanned') : __('api.report.hash_unblocked'));
jsonResponse($response);
