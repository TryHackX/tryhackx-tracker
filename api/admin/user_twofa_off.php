<?php
$input = readJsonBody();
$u = userFindById($db, (int)($input['id'] ?? 0));
if (!$u) jsonResponse(['error' => __('api.users.not_found')], 404);
$id = (int)$u['id'];
if (!user2faEnabled($db, $id)) jsonResponse(['error' => __('api.users.no_second_factor')], 409);
requireAdminReauth((string)($input['confirm_password'] ?? ''), $cfg);
user2faDisable($db, $id);
auditNote(['target_type' => 'user', 'target_id' => $u['username'], 'with' => ['name' => $u['username']]]);
$lang = recipientLang($cfg, $u);
userNotify($db, $id, 'account', langFor($lang, 'notify.twofa_off'), langFor($lang, 'notify.by_admin'));
userAlert($db, $cfg, $u, 'twofa_off', [], 'staff');
jsonResponse(['success' => true]);
