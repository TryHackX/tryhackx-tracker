<?php
$input = readJsonBody();
$scope = strtolower(trim((string)($input['scope'] ?? '')));

if ($scope === 'cancel') {
    $n = whitelistMetaCancel($db);
    jsonResponse(['success' => true, 'scope' => 'cancel', 'cancelled' => $n['cancelled'], 'restored' => $n['restored']]);
}
if ($scope === 'restore') {
    jsonResponse(['success' => true, 'scope' => 'restore', 'restored' => whitelistMetaRestore($db)]);
}
if ($scope === 'date') {
    $range = parseDateRangeInput($input);
    if ($range === null) jsonResponse(['error' => __('api.index.invalid_date_range')], 400);
    $queued = whitelistQueueMetaByDate($db, $range[0], $range[1]);
    jsonResponse(['success' => true, 'scope' => 'date', 'from' => $range[0], 'to' => $range[1], 'queued' => $queued,
                  'worker_heartbeat_age' => whitelistWorkerHeartbeatAge($cfg)]);
}
if (!isset(WHITELIST_META_SCOPES[$scope])) {
    jsonResponse(['error' => __('api.index.invalid_meta_scope')], 400);
}

jsonResponse(['success' => true, 'scope' => $scope, 'queued' => whitelistQueueMetaByScope($db, $scope), 'worker_heartbeat_age' => whitelistWorkerHeartbeatAge($cfg)]);
