<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$groupId = (int)($input['group_id'] ?? 0);
$victim = userFindById($db, $id);
if (!$victim) jsonResponse(['error' => __('api.users.not_found')], 404);
auditNote(['target_type' => 'user', 'target_id' => $victim['username']]);
if ($groupId <= 0) jsonResponse(['error' => __('api.users.group_id_required')], 400);

if (!panelMayTouchAccount($db, $cfg, $victim)) jsonResponse(['error' => __('api.users.owner_only_staff')], 403);

$gp = $db->prepare("SELECT slug, permissions FROM user_groups WHERE id = ?");
$gp->execute([$groupId]);
$group = $gp->fetch(PDO::FETCH_ASSOC);
if ($group && userGroupOpensPanel($group) && !panelIsOwner($db)) jsonResponse(['error' => __('api.users.owner_only_panel_group_revoke')], 403);
if ($group && $group['slug'] === 'admin' && userIsRootAdmin($victim, $cfg)) jsonResponse(['error' => __('api.users.owner_keeps_admin')], 400);
$ok = userRevokeGroup($db, $id, $groupId);
$slug = (string)($group['slug'] ?? '#' . $groupId);
auditNote(['say' => $ok ? 'user.revoke' : 'user.revoke.none', 'with' => ['name' => $victim['username'], 'group' => $slug], 'detail' => ['group' => $slug, 'removed' => $ok]]);
jsonResponse(['success' => true, 'removed' => $ok]);
