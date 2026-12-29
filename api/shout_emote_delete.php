<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
if (!shoutEmotesEnabled($cfg)) jsonResponse(['error' => 'disabled', 'message' => __('api.shout.disabled')], 403);

$mayModerate = userCan($db, $cfg, 'shout.moderate');
$r = shoutEmoteDelete($db, (int)($input['id'] ?? 0), $mayModerate ? null : (int)$me['id']);
if (empty($r['ok'])) {
    $code = substr((string)$r['error'], strlen('api.emote.'));
    jsonResponse(['error' => $code === 'unknown' ? 'not_found' : $code, 'message' => __((string)$r['error'])],
                 (int)($r['status'] ?? 400));
}
if ($r['row']['uploaded_by'] !== (int)$me['id']) {
    auditLog($db, 'shout.emote_delete', ['target_type' => 'emote', 'target_id' => ':' . $r['row']['code'] . ':', 'detail' => ['id' => (int)$r['row']['id']]]);
}
jsonResponse(['success' => true, 'message' => __('api.emote.deleted'), 'id' => (int)$r['row']['id']]);
