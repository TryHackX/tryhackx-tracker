<?php
require_once __DIR__ . '/../includes/content.php';

$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
$me = usersEnabled($cfg) ? currentUser($db) : null;
if ($me === null) jsonResponse(['error' => __('api.content.delete_denied')], 401);
if (!rateLimitAllow('contentdel', 'u' . (int)$me['id'], 30, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
}
$p = parseMagnetOrHash((string)($input['hash'] ?? ''));
if ($p['hash'] === null) jsonResponse(['error' => __('api.common.invalid_hash')], 400);

$rec = contentRecordFor($db, $p['hash']);
$canWl = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
if ($rec !== null && $rec['kind'] === 'wl' && !$canWl) $rec = null;
if ($rec === null || !contentOccupied($rec)) jsonResponse(['error' => __('api.content.nothing_to_delete')], 404);
$right = contentDeleteRight($db, $cfg, $rec, $me);
if ($right === null) jsonResponse(['error' => __('api.content.delete_denied')], 403);

$r = contentDelete($db, $cfg, $rec, $me, $right);
jsonResponse([
    'success'   => true,
    'right'     => $right,
    'withdrawn' => (int)$r['withdrawn'],
    'message'   => __($right === 'own' ? 'api.content.deleted_own' : 'api.content.deleted_any'),
]);
