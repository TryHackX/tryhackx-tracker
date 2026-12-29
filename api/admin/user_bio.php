<?php
$bioState = function (array $u) use ($db, $cfg): array {
    $src = profileBioClean((string)($u['bio'] ?? ''));
    return ['id' => (int)$u['id'], 'username' => (string)$u['username'], 'has_bio' => $src !== '',
            'html' => profileBioRender($src, $cfg, $db), 'shown' => profileBioFor($db, $cfg, $u) !== ''];
};

$input = readJsonBody();
if ((string)($input['op'] ?? '') !== 'clear') jsonResponse(['error' => __('api.common.unknown_op')], 400);
$u = userFindById($db, (int)($input['id'] ?? 0));
if (!$u) jsonResponse(['error' => __('api.users.not_found')], 404);
if (!panelMayTouchAccount($db, $cfg, $u)) jsonResponse(['error' => __('api.users.owner_only_staff')], 403);

$was = profileBioClean((string)($u['bio'] ?? ''));
if (!profileBioClear($db, (int)$u['id'])) {
    auditSuppress();
    jsonResponse(['success' => true, 'cleared' => false, 'message' => __('api.bio.admin_nothing'), 'user' => $bioState($u)]);
}
auditNote(['target_type' => 'user', 'target_id' => $u['username'], 'with' => ['name' => $u['username']],
           'detail' => ['chars' => mb_strlen($was, 'UTF-8'), 'excerpt' => mb_substr($was, 0, 300, 'UTF-8')]]);
$uLang = recipientLang($cfg, $u);
userNotify($db, (int)$u['id'], 'account', langFor($uLang, 'notify.bio_cleared'), langFor($uLang, 'notify.bio_cleared_body'));
jsonResponse(['success' => true, 'cleared' => true, 'message' => __('api.bio.admin_cleared'),
              'user' => $bioState(userFindById($db, (int)$u['id']) ?? $u)]);
