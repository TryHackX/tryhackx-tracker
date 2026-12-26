<?php
require_once __DIR__ . '/../includes/savedsearch.php';
if (!savedSearchOn($cfg)) jsonResponse(['error' => __('api.search.saved_off')], 404);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
$uid = (int)$me['id'];
$mail = ($cfg['saved_search_mail'] ?? '0') === '1' && userIsEmailTrusted($db, $uid);
$list = static fn(array $more = []): array => $more + ['success' => true, 'rows' => savedSearchList($db, $uid, langCurrent()), 'max' => savedSearchMax($cfg), 'mail' => $mail];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse($list());

$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!rateLimitAllow('savedsearch', 'u' . $uid, 120, 3600)) rateLimitRefuse('savedsearch', 'u' . $uid, 120);
$op = (string)($input['op'] ?? '');
if ($op !== 'remove' && (!userCan($db, $cfg, 'index.view') || !userCan($db, $cfg, 'index.browse'))) jsonResponse(['error' => 'no_permission'], 403);
switch ($op) {
    case 'add':
        $r = savedSearchAdd($db, $cfg, $uid, is_string($input['query'] ?? null) ? $input['query'] : '');
        if (isset($r['error'])) jsonResponse(['error' => $r['error'] === 'limit' ? plural(savedSearchMax($cfg), 'api.search.saved_limit') : __('api.search.saved_nothing')], $r['error'] === 'limit' ? 409 : 400);
        jsonResponse($list(['id' => $r['id']]));
    case 'remove':
        savedSearchRemove($db, $uid, (int)($input['id'] ?? 0));
        jsonResponse($list(['id' => 0]));
    case 'mail':
        if (!$mail) jsonResponse(['error' => __('api.search.saved_off')], 403);
        $db->prepare('UPDATE saved_searches SET mail = ? WHERE id = ? AND user_id = ?')->execute([empty($input['on']) ? 0 : 1, (int)($input['id'] ?? 0), $uid]);
        jsonResponse($list());
}
jsonResponse(['error' => __('api.common.unknown_op')], 400);
