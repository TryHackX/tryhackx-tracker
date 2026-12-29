<?php
$rows = [];
$counts = [];
try {
    foreach ($db->query("SELECT group_id, COUNT(*) c FROM user_group_members GROUP BY group_id") as $c) {
        $counts[(int)$c['group_id']] = (int)$c['c'];
    }
} catch (\Throwable $e) {
    error_log('[admin] fetch_groups: the member counts failed: ' . $e->getMessage());
    jsonResponse(['error' => __('api.db_unavailable')], 503);
}
foreach ($db->query("SELECT * FROM user_groups ORDER BY priority DESC, name") as $g) {
    $said = userGroupSaid($g);
    $rows[] = [
        'id' => (int)$g['id'], 'slug' => $g['slug'], 'name' => $said['name'],
        'own' => ['name' => $g['name'], 'description' => $g['description']],
        'color' => $g['color'], 'priority' => (int)$g['priority'], 'is_default' => (int)$g['is_default'],
        'is_system' => (int)$g['is_system'], 'permissions' => userGroupPermissions($g['permissions']),
        'members' => $counts[(int)$g['id']] ?? 0, 'created_at' => $g['created_at'],
        'recommended' => userGroupRecommended((string)$g['slug']) !== null,
        'opens_panel' => userGroupOpensPanel($g), 'is_start' => $g['slug'] === usersDefaultGroupSlug($cfg), 'rev' => userGroupRev($g),
    ];
}
$presets = userGroupPresets();
foreach ($presets as $slug => &$preset) {
    foreach (['label' => 'a.users.rec_name_', 'about' => 'a.users.rec_about_'] as $k => $prefix) {
        $said = __($prefix . $slug);
        if ($said !== $prefix . $slug) $preset[$k] = $said;
    }
}
unset($preset);
jsonResponse(['groups' => $rows, 'permission_list' => userPermissionList(), 'presets' => $presets,
              'consent' => userConsentPermissions(), 'enabled' => usersEnabled($cfg), 'owner' => panelIsOwner($db)]);
