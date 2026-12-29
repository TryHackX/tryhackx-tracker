<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$st = $db->prepare("SELECT slug, is_system, is_default, permissions, (SELECT COUNT(*) FROM user_group_members m WHERE m.group_id = user_groups.id) AS n FROM user_groups WHERE id = ?");
$st->execute([$id]);
$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) jsonResponse(['error' => __('api.groups.not_found')], 404);
if ((int)$row['is_system'] === 1) jsonResponse(['error' => __('api.groups.system_undeletable')], 400);
if ($row['slug'] === usersDefaultGroupSlug($cfg)) jsonResponse(['error' => __('api.groups.is_start_group')], 400);
if ((int)$row['is_default'] === 1) jsonResponse(['error' => __('api.groups.is_default')], 400);
$db->beginTransaction();
$db->prepare("DELETE FROM user_group_members WHERE group_id = ?")->execute([$id]);
$db->prepare("DELETE FROM user_groups WHERE id = ?")->execute([$id]);
$db->commit();
userPermissionsForget();
auditNote(['target_type' => 'group', 'target_id' => $row['slug'], 'with' => ['group' => $row['slug'], 'n' => (int)$row['n']],
           'detail' => ['id' => $id, 'members' => (int)$row['n'], 'permissions' => array_keys(userGroupPermissions($row['permissions']))]]);
jsonResponse(['success' => true]);
