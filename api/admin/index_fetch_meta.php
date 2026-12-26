<?php
$input = readJsonBody();
$scope = strtolower(trim(strInput($input, 'scope')));
if ($scope !== '') {
    $range = $scope === 'date' ? parseDateRangeInput($input) : [];
    if ($range === null) jsonResponse(['error' => __('api.index.invalid_date_range')], 400);
    $after = strtolower(strInput($input, 'after'));
    if (!isset(INDEX_META_SCOPES[$scope]) || !preg_match('/^(?:[a-f0-9]{40})?$/', $after)) jsonResponse(['error' => __('api.index.invalid_meta_scope')], 400);
    $page = substr(preg_replace('/[^a-z0-9]/', '', strtolower(strInput($input, 'page'))), 0, 32);
    if (!indexMetaBulkTurn($page, $scope)) jsonResponse(['error' => __('api.index.bulk_busy')], 409);
    $r = indexMetaStep($db, $cfg, $scope, $after, $range);
    if ($r['next'] === null) indexMetaBulkTurn($page, $scope, true);
    jsonResponse(['success' => true, 'scope' => $scope, 'n' => $r['n'], 'restored' => $r['restored'], 'next' => $r['next'],
                  'pct' => $r['next'] === null ? 100 : indexKeyPct($r['next']),
                  'from' => $range[0] ?? null, 'to' => $range[1] ?? null, 'worker_heartbeat_age' => whitelistWorkerHeartbeatAge($cfg)]);
}
$hashes = $input['hashes'] ?? [];
if (!is_array($hashes)) $hashes = [$hashes];
if (!$hashes) jsonResponse(['error' => __('api.index.no_hashes_or_scope')], 400);
if (count($hashes) > 500) jsonResponse(['error' => __('api.index.too_many_hashes')], 400);
$queued = indexRequestMeta($db, $hashes, 5, $cfg);
jsonResponse(['success' => true, 'queued' => $queued, 'worker_heartbeat_age' => whitelistWorkerHeartbeatAge($cfg)]);
