<?php
if (!profileImagesEnabled($cfg)) jsonResponse(['error' => 'not_found'], 404);
$me = currentUser($db);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    [$owner, $own] = profileRowsOf($db, $cfg, $me, 'images');
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Cache-Control: private, no-store');
    if (strInput($_GET, 'view') === 'where') {
        $row = imagesRow($db, (int)($_GET['id'] ?? 0));
        if (!$own || !$row || (int)($row['user_id'] ?? 0) !== (int)$me['id']) jsonResponse(['error' => 'not_found'], 404);
        jsonResponse(['success' => true, 'id' => (int)$row['id'], 'used' => profileImagesWhere($db, (int)$row['id']), 'waits' => imagesRemovalWaits($db, $row)]);
    }
    jsonResponse(['success' => true, 'own' => $own] + profileImagesList($db, $cfg, (int)$owner['id'], $own, $_GET));
}

requirePost();
if (!$me) jsonResponse(['error' => 'login_required'], 401);
$input = readJsonBody(false);
requireCsrf($input['csrf_token'] ?? null);
$op = (string)($input['op'] ?? '');
$row = imagesRow($db, (int)($input['id'] ?? 0));
if (!$row || (int)($row['user_id'] ?? 0) !== (int)$me['id']) jsonResponse(['error' => __('api.images.not_found'), 'code' => 'not_found'], 404);

if ($op === 'delete') {
    if ($row['removal_at'] !== null) jsonResponse(['success' => true, 'deleted' => false, 'waiting' => true, 'message' => __('api.images.removal_waits')]);
    $r = imagesRequestRemoval($db, $cfg, $row, $me);
    jsonResponse(['success' => true, 'waiting' => !$r['deleted']] + $r
        + ['message' => __($r['deleted'] ? 'api.images.removed_now' : ($r['reported'] ? 'api.images.removal_reported' : 'api.images.removal_waits'))]);
}

if ($op === 'cancel') {
    if ($row['removal_at'] === null) jsonResponse(['error' => __('api.images.removal_none'), 'code' => 'not_waiting'], 409);
    imagesCancelRemoval($db, $cfg, $row, (int)$me['id']);
    jsonResponse(['success' => true, 'message' => __('api.images.removal_cancelled')]);
}

jsonResponse(['error' => __('api.common.unknown_op'), 'code' => 'unknown_op'], 400);
