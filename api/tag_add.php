<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
$me = usersEnabled($cfg) ? currentUser($db) : null;
if (!$me) jsonResponse(['error' => 'login_required'], 401);
if (!tagsEnabled($cfg) || !schemaReady($db) || !userCan($db, $cfg, 'tags.add')) {
    jsonResponse(['error' => 'forbidden', 'message' => __('api.tags.forbidden')], 403);
}
if (($no = mutedRefusal($me, $cfg)) !== null) jsonResponse($no, 403);
if (!rateLimitAllow('tags', 'u' . (int)$me['id'], 240, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'message' => __('api.tags.rate')], 429);
}
$hash = strtolower(trim((string)($input['hash'] ?? '')));
if (!tagsHashKnown($db, $hash)) jsonResponse(['error' => 'not_found', 'message' => __('api.tags.not_found')], 404);
$moderate = userCan($db, $cfg, 'tags.moderate');
$id = strtolower(trim((string)($input['tag'] ?? '')));
$created = null;
if ($id === '') {
    if (!userCan($db, $cfg, 'tags.create')) jsonResponse(['error' => 'forbidden', 'message' => __('api.tags.forbidden')], 403);
    $created = tagsCreate($db, $cfg, is_string($input['name'] ?? null) ? $input['name'] : '', (int)$me['id'], $moderate, $moderate ? 'moderator' : 'member', !empty($input['new']));
    if (empty($created['ok'])) jsonResponse(['error' => $created['error'], 'message' => tagsMessage($created), 'similar' => $created['similar'] ?? null], $created['error'] === 'similar' ? 409 : 400);
    $id = (string)$created['id'];
}
$r = tagsAttach($db, $cfg, $hash, $id, (int)$me['id'], $moderate ? TAG_ORIGIN_MODERATOR : TAG_ORIGIN_MEMBER, $moderate,
               !$moderate && ($cfg['tags_add_review'] ?? 'open') === 'approve');
if (empty($r['ok'])) jsonResponse(['error' => $r['error'], 'message' => tagsMessage($r)], 400);
tagsLog($db, $hash, $id, 'add', (int)$me['id']);
tagsCount($db, $id);
if (!empty($r['unblocked'])) {
    auditLog($db, 'tags.unblock', ['target_type' => 'hash', 'target_id' => $hash, 'with' => ['tag' => $id]]);
}
$pending = ($created['status'] ?? '') === 'pending';
$waits = !$pending && !empty($r['pending']);
$canContent = userCan($db, $cfg, 'content.view') && (richtextViewerSignedIn($db) || !forumDescMembersOnly($db, $hash));
jsonResponse(['success' => true, 'tag' => $id, 'pending' => $pending || $waits,
              'message' => __($pending ? 'api.tags.pending' : ($waits ? 'api.tags.add_pending' : 'api.tags.added')),
              'facts' => tagsHashChips($db, $cfg, $hash, (int)$me['id'], $moderate, true, $canContent)]);
