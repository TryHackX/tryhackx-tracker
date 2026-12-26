<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'login_required'], 401);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    $sets = [];
    $args = [];
    foreach (['fav_public', 'fav_listed', 'lists_public', 'content_credit_public', 'descriptions_public', 'votes_listed',
              'profile_listed', 'votes_public', 'images_public'] as $flag) {
        if (!array_key_exists($flag, $input)) continue;
        $sets[] = "`$flag` = ?";
        $args[] = !empty($input[$flag]) ? 1 : 0;
    }
    if (array_key_exists('pm_who', $input)) {
        $v = (string)$input['pm_who'];
        $sets[] = "`pm_who` = ?";
        $args[] = in_array($v, ['all', 'friends', 'nobody'], true) ? $v : null;
    }
    if (!$sets) jsonResponse(['error' => 'nothing_to_change'], 400);
    $args[] = (int)$u['id'];
    $db->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?")->execute($args);
    $u = userFindById($db, (int)$u['id']) ?: $u;
}

jsonResponse([
    'success'     => true,
    'fav_public'  => (int)($u['fav_public'] ?? 0) === 1,
    'fav_listed'  => (int)($u['fav_listed'] ?? 0) === 1,
    'lists_public' => (int)($u['lists_public'] ?? 0) === 1,
    'profile_listed' => (int)($u['profile_listed'] ?? 0) === 1,
    'pm_who'       => $u['pm_who'] ?? null,
    'pm_who_default' => pmDefaultWho($cfg),
    'may_publish' => favPublicEnabled($cfg) && userIdHasGrantedPermission($db, $cfg, (int)$u['id'], 'favourites.public'),
    'who_enabled' => favWhoEnabled($cfg),
    'lists_may_publish' => listsMayPublish($db, $cfg, (int)$u['id']),
    'lists_may_friends' => listsMayShareFriends($db, $cfg, (int)$u['id']),
    'votes_public' => (int)($u['votes_public'] ?? 0) === 1,
    'votes_may_publish' => profileVotesContext($db, $cfg, $u)['may_publish'],
    'votes_listed' => (int)($u['votes_listed'] ?? 0) === 1,
    'votes_who_enabled' => whoVotesEnabled($cfg),
    'content_credit_public' => (int)($u['content_credit_public'] ?? 1) === 1,
    'descriptions_public' => (int)($u['descriptions_public'] ?? 0) === 1,
    'descriptions_may_publish' => ($dc = profileDescsContext($db, $cfg, $u))['may_publish'] && !$dc['name_hidden'],
    'images_public' => (int)($u['images_public'] ?? 0) === 1,
    'images_may_publish' => profileImagesContext($db, $cfg, $u)['may_publish'],
]);
