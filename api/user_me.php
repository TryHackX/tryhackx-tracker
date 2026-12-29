<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'not_logged_in'], 401);

$groups = [];
foreach (userGroups($db, (int)$u['id']) as $g) {
    $g = userGroupSaid($g);
    $groups[] = [
        'slug' => $g['slug'], 'name' => $g['name'], 'color' => $g['color'], 'description' => $g['description'],
        'granted_at' => $g['granted_at'], 'expires_at' => $g['expires_at'], 'expires_time' => userDisplayAt($g['expires_at'], $u, $cfg), 'note' => $g['note'],
    ];
}
$out = [
    'success' => true,
    'user' => [
        'id' => (int)$u['id'], 'username' => $u['username'], 'email' => $u['email'],
        'email_verified' => (int)$u['email_verified'] === 1,
        'created_at' => $u['created_at'], 'last_login_at' => $u['last_login_at'],
    ],
    'groups' => $groups,
    'permissions' => array_keys(userEffectivePermissions($db, (int)$u['id'], $cfg)),
];
jsonResponse($out + userPulseCounts($db, $cfg, $u));
