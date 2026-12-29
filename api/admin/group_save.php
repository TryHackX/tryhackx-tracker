<?php
$input = readJsonBody();
$id = isset($input['id']) ? (int)$input['id'] : 0;
$slug = strtolower(trim((string)($input['slug'] ?? '')));
$name = trim((string)($input['name'] ?? ''));
if (!preg_match('/^[a-z0-9_-]{2,64}$/', $slug)) jsonResponse(['error' => __('api.groups.slug_rules')], 400);
if ($name === '' || mb_strlen($name) > 64) jsonResponse(['error' => __('api.groups.name_rules')], 400);
$desc = mb_substr(trim((string)($input['description'] ?? '')), 0, 255);
$color = trim((string)($input['color'] ?? ''));
if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{3,8}$/', $color)) jsonResponse(['error' => __('api.groups.color_hex')], 400);
$priority = max(-1000, min(1000, (int)($input['priority'] ?? 0)));
$isDefault = !empty($input['is_default']) ? 1 : 0;

$known = userPermissionList();
$perms = [];
foreach ((array)($input['permissions'] ?? []) as $k => $v) {
    if (isset($known[$k]) && $v) $perms[$k] = true;
}
$keepCaps = function (string $slug, array $perms): array {
    if ($slug !== 'admin') return $perms;
    foreach (userCapabilityPermissions() as $p) $perms[$p] = true;
    return $perms;
};
$askWhenPanelOpens = function (string $slug, array $perms, array $was) use ($input, $isDefault, $cfg): void {
    $opens = fn(array $p): bool => userGroupOpensPanel(['slug' => $slug, 'permissions' => json_encode($p)]);
    $panel = implode(', ', array_filter(array_keys($perms), 'userIsPanelPermission'));
    if ($isDefault && $opens($perms) && ($slug === 'admin' || ($was && userGroupOpensPanel($was)))) jsonResponse(['error' => __('api.groups.panel_not_default')], 400);
    if ($panel !== '' && $slug !== 'admin' && ($isDefault || ($was['slug'] ?? $slug) === usersDefaultGroupSlug($cfg))) {
        jsonResponse(['error' => __('api.groups.default_no_panel', ['what' => $panel])], 400);
    }
    if ($slug !== 'admin' && $opens(array_diff_key($perms, userGroupPermissions($was['permissions'] ?? null)))) {
        requireAdminReauth((string)($input['confirm_password'] ?? ''), $cfg);
    }
};
$cur = [];
$stale = static function (): void {
    auditSuppress();
    jsonResponse(['error' => __('api.groups.rec_changed'), 'code' => 'changed'], 409);
};

try {
    if ($id > 0) {
        $st = $db->prepare("SELECT * FROM user_groups WHERE id = ?");
        $st->execute([$id]);
        $cur = $st->fetch(PDO::FETCH_ASSOC);
        if (!$cur) jsonResponse(['error' => __('api.groups.not_found')], 404);
        if (isset($input['rev']) && (string)$input['rev'] !== userGroupRev($cur)) $stale();
        if ((int)$cur['is_system'] === 1) $slug = $cur['slug'];
        $perms = $keepCaps($slug, $perms);
        $askWhenPanelOpens($slug, $perms, $cur);
        $up = $db->prepare("UPDATE user_groups SET slug = ?, name = ?, description = ?, color = ?, priority = ?, is_default = ?, permissions = ?
                             WHERE id = ? AND permissions <=> ?");
        $new = [$slug, $name, $desc, $color, $priority, $isDefault, json_encode($perms, JSON_UNESCAPED_SLASHES)];
        $up->execute([...$new, $id, $cur['permissions']]);
        if ($up->rowCount() === 0) {
            $st->execute([$id]);
            if (($st->fetch(PDO::FETCH_ASSOC)['permissions'] ?? null) !== $cur['permissions']) $stale();
        }
    } else {
        $perms = $keepCaps($slug, $perms);
        $askWhenPanelOpens($slug, $perms, []);
        $db->prepare("INSERT INTO user_groups (slug, name, description, color, priority, is_default, permissions) VALUES (?, ?, ?, ?, ?, ?, ?)")
           ->execute([$slug, $name, $desc, $color, $priority, $isDefault, json_encode($perms, JSON_UNESCAPED_SLASHES)]);
        $id = (int)$db->lastInsertId();
    }
} catch (PDOException $e) {
    if ((int)$e->errorInfo[1] === 1062) jsonResponse(['error' => __('api.groups.slug_exists')], 400);
    throw $e;
}
if ($cur && $slug !== $cur['slug'] && $cur['slug'] === usersDefaultGroupSlug($cfg)) setSettings($db, ['users_default_group' => $slug]);
userPermissionsForget();
$was = userGroupPermissions($cur['permissions'] ?? null);
$added = array_keys(array_diff_key($perms, $was));
$removed = array_keys(array_diff_key($was, $perms));
auditNote(['target_type' => 'group', 'target_id' => $slug, 'say' => $cur ? 'group.save' : 'group.save.new', 'with' => ['group' => $slug, 'added' => count($added), 'removed' => count($removed)],
           'detail' => ['id' => $id, 'added' => $added, 'removed' => $removed, 'is_default' => $isDefault, 'priority' => $priority]]);
jsonResponse(['success' => true, 'id' => $id]);
