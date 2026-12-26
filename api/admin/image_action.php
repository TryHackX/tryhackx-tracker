<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');

if ($op === 'delete') {
    $id = (int)($input['id'] ?? 0);
    $row = imagesRow($db, $id);
    if ($row === null) jsonResponse(['error' => __('api.images.not_found'), 'code' => 'not_found'], 404);
    $used = imagesRefsCount($db, $id);
    $r = imagesPanelDelete($db, $id, $cfg);
    if ($r['left'] > 0) jsonResponse(['error' => __('api.images.texts_left', ['n' => $r['left']]), 'code' => 'texts_left'], 409);
    if (!$r['ok']) jsonResponse(['error' => __('api.images.not_found'), 'code' => 'not_found'], 404);
    auditNote(['target_type' => 'image', 'target_id' => (string)$id, 'say' => 'image.delete', 'with' => ['id' => $id, 'n' => $used],
               'detail' => ['id' => $id, 'owner_id' => $row['user_id'] === null ? null : (int)$row['user_id'], 'source' => (string)$row['source'],
                            'source_url' => (string)($row['source_url'] ?? ''), 'bytes' => (int)$row['bytes'], 'used' => $used]]);
    jsonResponse(['success' => true, 'used' => $used, 'message' => __('api.images.panel_deleted')]);
}

if ($op === 'sweep') {
    $n = imagesSweep($db, $cfg, true, true);
    auditNote(['target_type' => 'image', 'say' => 'image.sweep', 'with' => ['n' => $n]]);
    jsonResponse(['success' => true, 'n' => $n, 'message' => __('api.images.swept', ['n' => $n])]);
}

if ($op === 'readdress') {
    $step = imagesReaddressStep($db, $cfg, (string)($input['from'] ?? ''));
    if ($step['changed'] > 0) auditNote(['target_type' => 'image', 'say' => 'image.readdress', 'with' => ['n' => $step['changed']]]);
    else auditSuppress();
    jsonResponse(['success' => true] + $step);
}

if ($op === 'recheck') {
    $st = $db->prepare("UPDATE image_remote SET check_after = NOW() WHERE status = 'done'");
    $st->execute();
    $n = $st->rowCount();
    auditNote(['target_type' => 'image_copy', 'target_id' => 'image_remote', 'detail' => ['n' => $n]]);
    jsonResponse(['success' => true, 'n' => $n, 'message' => __('api.images.recheck_queued', ['n' => $n, 'min' => max(1, (int)ceil($n / IMAGES_RECHECK_PER_RUN))])]);
}

if ($op === 'retry_all' || $op === 'forget_all') {
    $n = imagesRemoteAll($db, $op === 'retry_all');
    auditNote(['target_type' => 'image_copy', 'target_id' => 'image_remote', 'detail' => ['n' => $n]]);
    jsonResponse(['success' => true, 'n' => $n, 'message' => __($op === 'retry_all' ? 'api.images.retry_all_queued' : 'api.images.forgotten_all', ['n' => $n])]);
}

if ($op === 'retry' || $op === 'forget') {
    $sha = strtolower((string)($input['id'] ?? ''));
    $ok = preg_match('/^[0-9a-f]{64}$/', $sha) === 1 && ($op === 'retry' ? imagesRemoteRetry($db, $sha) : imagesRemoteForget($db, $sha));
    if (!$ok) jsonResponse(['error' => __('api.images.not_found'), 'code' => 'not_found'], 404);
    auditNote(['target_type' => 'image_copy', 'target_id' => substr($sha, 0, 16)]);
    jsonResponse(['success' => true, 'message' => __($op === 'retry' ? 'api.images.retry_queued' : 'api.images.forgotten')]);
}

jsonResponse(['error' => __('api.common.unknown_op'), 'code' => 'unknown_op'], 400);
