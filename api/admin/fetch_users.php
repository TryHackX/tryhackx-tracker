<?php
$fullPii = panelCan($db, $cfg, 'panel.users.edit');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, (int)($cfg['items_per_page'] ?? 25));

$groupSortExpr = "(SELECT g2.name FROM user_group_members m2 JOIN user_groups g2 ON g2.id = m2.group_id
                   WHERE m2.user_id = users.id AND m2.granted_at <= NOW() AND (m2.expires_at IS NULL OR m2.expires_at >= NOW())
                   ORDER BY g2.priority DESC, g2.name LIMIT 1)";
$allowedSorts = ['id' => 'id', 'username' => 'username', 'email' => 'email', 'status' => 'status',
                 'created' => 'created_at', 'login' => 'last_login_at', 'group' => $groupSortExpr];
if (!$fullPii) unset($allowedSorts['email']);
$orderParts = [];
foreach (explode(',', strInput($_GET, 'sort', 'created:desc')) as $part) {
    $pieces = explode(':', trim($part));
    $col = $allowedSorts[$pieces[0] ?? ''] ?? null;
    if (!$col) continue;
    $orderParts[] = $col . ((strtolower($pieces[1] ?? 'asc') === 'desc') ? ' DESC' : ' ASC');
}
if (!$orderParts) $orderParts[] = 'created_at DESC';
$orderParts[] = 'id DESC';

$where = []; $params = [];
$search = trim(strInput($_GET, 'search'));
if ($search !== '') {
    $like = '%' . likeEscape($search) . '%';
    $where[] = $fullPii ? "(username LIKE ? OR email LIKE ?)" : "username LIKE ?";
    array_push($params, $like, ...($fullPii ? [$like] : []));
}
$status = strInput($_GET, 'status');
if (in_array($status, ['active', 'banned'], true)) { $where[] = "status = ?"; $params[] = $status; }
if ($status === 'muted') $where[] = "(pm_muted_until IS NOT NULL AND pm_muted_until > NOW())";
if ($status === 'warned') $where[] = "EXISTS (SELECT 1 FROM user_warnings w WHERE w.user_id = users.id AND " . MODERATION_COUNTED . ")";
$groupFilter = (int)($_GET['group_id'] ?? 0);
if ($groupFilter > 0) { $where[] = "id IN (SELECT user_id FROM user_group_members WHERE group_id = ?)"; $params[] = $groupFilter; }
$only = (int)($_GET['id'] ?? 0);
if ($only > 0) { $where[] = "id = ?"; $params[] = $only; }
$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$count = $db->prepare("SELECT COUNT(*) FROM users $whereClause");
$count->execute($params);
$total = (int)$count->fetchColumn();
[$page, $pages, $offset] = listPage($total, $page, $perPage);

$stmt = $db->prepare("SELECT id, username, email, status, email_verified, created_at, created_ip, last_login_at, last_login_ip,
                             avatar_sha, cover_sha, bio, pm_muted_until, banned_until, delete_after
                      FROM users $whereClause ORDER BY " . implode(', ', $orderParts) . " LIMIT ? OFFSET ?");
$i = 1;
foreach ($params as $v) $stmt->bindValue($i++, $v, PDO::PARAM_STR);
$stmt->bindValue($i++, $perPage, PDO::PARAM_INT);
$stmt->bindValue($i, $offset, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$ids = array_map(fn($r) => (int)$r['id'], $rows);
$byUser = [];
if ($ids) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $gm = $db->prepare(
        "SELECT m.user_id, g.slug, g.name, g.color, m.expires_at, m.granted_at,
                (m.granted_at <= NOW() AND (m.expires_at IS NULL OR m.expires_at >= NOW())) AS active
         FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE m.user_id IN ($in)
         ORDER BY g.priority DESC, g.name");
    $gm->execute($ids);
    foreach ($gm->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $g = userGroupSaid($g);
        $byUser[(int)$g['user_id']][] = ['slug' => $g['slug'], 'name' => $g['name'], 'color' => $g['color'],
            'granted_at' => $g['granted_at'], 'expires_at' => $g['expires_at'], 'active' => (bool)$g['active']];
    }
}
$bridgeBy = [];
if ($ids) {
    try {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $bs = $db->prepare("SELECT user_id, provider, external_id, external_name, last_login_at, logout_at
                              FROM user_identities WHERE user_id IN ($in) ORDER BY created_at ASC");
        $bs->execute($ids);
        foreach ($bs->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $bridgeBy[(int)$b['user_id']][] = [
                'provider' => (string)$b['provider'],
                'external_id' => $fullPii ? (string)$b['external_id'] : '',
                'external_name' => $fullPii ? $b['external_name'] : null, 'last_login_at' => $b['last_login_at'],
                'signed_out_there' => $b['logout_at'] !== null,
            ];
        }
    } catch (\Throwable $e) { $bridgeBy = []; }
}
$warned = $ids ? userWarningsSummary($db, $ids, 5) : [];
$staff = moderationStaffIds($db);
$twofa = [];
if ($ids && panelIsOwner($db)) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT user_id FROM user_twofa WHERE enabled = 1 AND user_id IN ($in)");
    $st->execute($ids);
    $twofa = $st->fetchAll(PDO::FETCH_COLUMN);
}
foreach ($rows as &$r) {
    $r['id'] = (int)$r['id'];
    $r['email_verified'] = (int)$r['email_verified'];
    $r['groups'] = $byUser[$r['id']] ?? [];
    $r['identities'] = $bridgeBy[$r['id']] ?? [];
    $r['warnings'] = (int)($warned[$r['id']]['count'] ?? 0);
    $r['latest_warnings'] = $warned[$r['id']]['latest'] ?? [];
    $r['muted_until'] = ($r['pm_muted_until'] !== null && strtotime((string)$r['pm_muted_until']) > time()) ? (string)$r['pm_muted_until'] : null;
    $r['banned_until'] = $r['banned_until'] !== null ? (string)$r['banned_until'] : null;
    unset($r['pm_muted_until']);
    $r['root_admin'] = userIsRootAdmin($r, $cfg);
    $r['staff'] = in_array($r['id'], $staff, true);
    $r['twofa'] = in_array($r['id'], array_map('intval', $twofa), true);
    $r['has_avatar'] = userMediaValidSha((string)($r['avatar_sha'] ?? ''));
    $r['has_cover'] = userMediaValidSha((string)($r['cover_sha'] ?? ''));
    $r['avatar'] = $r['has_avatar'] ? userMediaUrl((string)$r['avatar_sha'], 128, getBaseUrl()) : '';
    $r['name_avatar'] = userAvatarField($r, 24, getBaseUrl(), $cfg);
    $bioSrc = profileBioClean((string)($r['bio'] ?? ''));
    $r['has_bio'] = $bioSrc !== '';
    $r['bio_html'] = $bioSrc !== '' ? profileBioRender($bioSrc, $cfg, $db) : '';
    $r['bio_shown'] = $bioSrc !== '' && profileBioFor($db, $cfg, $r) !== '';
    unset($r['avatar_sha'], $r['cover_sha'], $r['bio']);
    if (!$fullPii) {
        $mail = trim((string)($r['email'] ?? ''));
        $r['email'] = $mail !== '' ? maskEmail($mail) : $r['email'];
        $r['created_ip'] = userIpShort($r['created_ip'] ?? '');
        $r['last_login_ip'] = userIpShort($r['last_login_ip'] ?? '');
    }
}
unset($r);

$counts = ['total' => 0, 'active' => 0, 'banned' => 0];
try {
    foreach ($db->query("SELECT status, COUNT(*) c FROM users GROUP BY status") as $c) {
        $counts['total'] += (int)$c['c'];
        if (isset($counts[$c['status']])) $counts[$c['status']] = (int)$c['c'];
    }
} catch (\Throwable $e) {
    error_log('[admin] fetch_users: the status counts failed: ' . $e->getMessage());
    jsonResponse(['error' => __('api.db_unavailable')], 503);
}

jsonResponse(['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages,
              'counts' => $counts, 'enabled' => usersEnabled($cfg),
              'can_moderate' => panelCan($db, $cfg, 'panel.moderation.handle'), 'can_edit' => $fullPii,
              'verify_required' => userEmailVerifyRequired($cfg)]);
