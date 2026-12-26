<?php
if (!listsEnabled($cfg)) jsonResponse(['error' => 'lists_disabled'], 404);

$me = currentUser($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    if (!$me) jsonResponse(['error' => 'login_required'], 401);
    $op = $input['op'] ?? null;
    if (!in_array($op, ['create', 'rename', 'edit', 'describe', 'visibility', 'delete'], true)) jsonResponse(['error' => 'unknown_op', 'message' => __('api.common.unknown_op')], 400);
    $takesDown = $op === 'delete' || ($op === 'visibility' && listVisibilityFromInput($input['value'] ?? null) === 'private');
    if (!$takesDown && !userCan($db, $cfg, 'lists.use')) jsonResponse(['error' => 'no_permission', 'message' => __('api.lists.may_not_use')], 403);
    $uid = (int)$me['id'];
    userRateSpend('listedit', $uid);

    $id  = (int)($input['id'] ?? 0);

    $own = null;
    if ($op !== 'create') {
        $none = ['error' => 'not_found', 'message' => __('api.lists.not_found')];
        if ($id < 1) jsonResponse($none, 404);
        $st = $db->prepare("SELECT * FROM user_lists WHERE id = ? AND user_id = ? LIMIT 1");
        $st->execute([$id, $uid]);
        $own = $st->fetch(PDO::FETCH_ASSOC);
        if (!$own) jsonResponse($none, 404);
    }

    $lticket = null;
    $writes = in_array($op, ['create', 'rename'], true)
           || (in_array($op, ['edit', 'describe'], true) && listEditChangesWords($own, $input, $op === 'edit'));
    if (in_array($op, ['create', 'rename'], true) && ($no = mutedRefusal($me, $cfg)) !== null) jsonResponse($no, 403);
    if ($writes) {
        $as = antispamCheck($db, $cfg, 'list', antispamSubject($me, getClientIp($cfg)), null, ['input' => $input]);
        if (!$as['ok']) jsonResponse($as['body'], (int)$as['status']);
        $lticket = $as['ticket'];
    }
    $listAnswer = function (array $body, int $status) use ($db, &$lticket): void {
        if ($status !== 200 || empty($body['success'])) antispamRelease($db, $lticket);
        jsonResponse($body, $status);
    };

    if ($op === 'create' || $op === 'rename') {
        $name = listNameClean($input['name'] ?? '');
        if (($why = listNameProblem($name)) !== null) $listAnswer(['error' => $why, 'message' => __('api.lists.' . $why, ['max' => LIST_NAME_MAX])], 400);
    }

    if ($op === 'create') {
        $max = listsMaxPerUser($cfg);
        $slug = '';
        $newId = 0;
        try {
            $db->beginTransaction();
            $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$uid]);
            $cnt = $db->prepare("SELECT COUNT(*) FROM user_lists WHERE user_id = ?");
            $cnt->execute([$uid]);
            if ((int)$cnt->fetchColumn() >= $max) {
                $db->rollBack();
                $listAnswer(['error' => 'too_many_lists', 'limit' => $max, 'message' => __('api.lists.too_many_lists', ['n' => $max])], 409);
            }
            $slug = listUniqueSlug($db, $uid, $name);
            $db->prepare("INSERT INTO user_lists (user_id, name, slug, description, visibility) VALUES (?, ?, ?, '', 'private')")
               ->execute([$uid, $name, $slug]);
            $newId = (int)$db->lastInsertId();
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ((string)$e->getCode() === '23000') $listAnswer(['error' => 'duplicate_name', 'message' => __('api.lists.duplicate_name')], 409);
            throw $e;
        }
        $listAnswer(['success' => true, 'id' => $newId, 'name' => $name, 'slug' => $slug, 'visibility' => 'private', 'items' => 0], 200);
    }

    if ($op === 'rename') {
        $db->prepare("UPDATE user_lists SET name = ?, desc_updated_at = NOW() WHERE id = ? AND user_id = ?")->execute([$name, $id, $uid]);
        $listAnswer(['success' => true, 'name' => $name, 'slug' => (string)$own['slug']], 200);
    }

    if ($op === 'edit' || $op === 'describe') {
        $r = listEditRequest($db, $cfg, $me, $own, $input, $op === 'edit');
        $listAnswer($r['body'], (int)$r['status']);
    }

    if ($op === 'visibility') {
        $want = listVisibilityFromInput($input['value'] ?? null);
        if ($want === null) jsonResponse(['error' => 'bad_visibility', 'message' => __('api.lists.bad_visibility')], 400);
        if (!listVisibilityAllowed($db, $cfg, $uid, $want)) {
            jsonResponse(['error' => 'no_permission', 'message' => __('api.lists.no_permission')], 403);
        }
        if ($want !== 'private' && ($no = mutedRefusal($me, $cfg)) !== null) jsonResponse($no, 403);
        $db->prepare("UPDATE user_lists SET visibility = ? WHERE id = ? AND user_id = ?")->execute([$want, $id, $uid]);
        jsonResponse(['success' => true, 'visibility' => $want]);
    }

    if ($op === 'delete') {
        $db->prepare("DELETE FROM user_list_items WHERE list_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM user_lists WHERE id = ? AND user_id = ?")->execute([$id, $uid]);
        jsonResponse(['success' => true, 'deleted' => $id]);
    }
}

[$owner, $isOwn] = profileRowsOf($db, $cfg, $me, 'lists');
if (strInput($_GET, 'user') === '' && !userCan($db, $cfg, 'lists.use')) jsonResponse(['error' => 'no_permission'], 403);
$shown = $isOwn ? [] : listsVisibilitiesFor($db, $cfg, $owner, (int)$me['id']);
if (!$isOwn && !$shown) jsonResponse(['error' => 'not_found'], 404);

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$search = trim(strInput($_GET, 'search'));
$canWl = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
$wantItems = strInput($_GET, 'items') === '1';
$wantFiles = strInput($_GET, 'files') === '1' && userCan($db, $cfg, 'index.files');
$where  = ['l.user_id = ?'];
$params = [(int)$owner['id']];
if (!$isOwn) {
    $where[] = 'l.visibility IN (' . implode(',', array_fill(0, count($shown), '?')) . ')';
    foreach ($shown as $v) $params[] = $v;
}
$deepIds = null;
if ($search !== '') {
    $words = nameWords($search);
    if ($wantItems || $wantFiles) {
        $rowsQ = $db->prepare("SELECT i.list_id, i.info_hash, i.name FROM user_list_items i
                                 JOIN user_lists l2 ON l2.id = i.list_id
                                WHERE l2.user_id = ? LIMIT 20000");
        $rowsQ->execute([(int)$owner['id']]);
        $items = $rowsQ->fetchAll(PDO::FETCH_ASSOC);
        $ask = $isOwn ? array_filter($items, static fn(array $it): bool => ($it['name'] ?? '') === '') : $items;
        $seen = array_column(listItemsWithMeta($db, $ask, $canWl, $isOwn), 'name', 'info_hash');
        if (!$isOwn) $items = array_filter($items, static fn(array $it): bool => array_key_exists(strtolower((string)$it['info_hash']), $seen));
        $deepIds = [];
        $hashes = [];
        foreach ($items as $it) {
            if ($wantItems && nameHasWords($it['name'] ?? $seen[strtolower((string)$it['info_hash'])] ?? null, $words)) {
                $deepIds[(int)$it['list_id']] = true;
                continue;
            }
            if ($wantFiles) $hashes[strtolower((string)$it['info_hash'])] = true;
        }
        if ($wantFiles && $hashes && mb_strlen($search) >= 2) {
            if (!rateLimitAllow('idxsearch', ipBucket(getClientIp($cfg)), (int)($cfg['rate_limit_index_search'] ?? 120), 3600)) {
                rateLimitRefuse('idxsearch', ipBucket(getClientIp($cfg)), (int)($cfg['rate_limit_index_search'] ?? 120));
            }
            $inFiles = favHashesMatchingFiles($db, array_slice(array_keys($hashes), 0, 5000), $search, $canWl);
            if ($inFiles) {
                foreach ($items as $it) {
                    if (isset($inFiles[strtolower((string)$it['info_hash'])])) $deepIds[(int)$it['list_id']] = true;
                }
            }
        }
    }
    $or = [nameWordsSql('l.name', $words, $params), nameWordsSql('l.description', $words, $params)];
    if ($deepIds) {
        $or[] = 'l.id IN (' . implode(',', array_fill(0, count($deepIds), '?')) . ')';
        array_push($params, ...array_keys($deepIds));
    }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
$w = 'WHERE ' . implode(' AND ', $where);

$st = $db->prepare("SELECT l.id, l.name, l.slug, l.description, l.description_format, l.visibility, l.created_at, l.updated_at,
                           (SELECT COUNT(*) FROM user_list_items i WHERE i.list_id = l.id) AS items
                      FROM user_lists l $w ORDER BY l.updated_at DESC, l.id DESC LIMIT 200");
$st->execute($params);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);
if (!$isOwn) foreach ($rows as &$r) $r['items'] = listSeenCount($db, $cfg, (int)$r['id'], $canWl);
unset($r);

$hash = strtolower(trim(strInput($_GET, 'hash')));
$inLists = [];
if ($isOwn && preg_match('/^[0-9a-f]{40}$/', $hash) && $rows) {
    $ids = array_map(static fn($r) => (int)$r['id'], $rows);
    $in = implode(',', $ids);
    $q = $db->prepare("SELECT list_id FROM user_list_items WHERE info_hash = ? AND list_id IN ($in)");
    $q->execute([$hash]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $lid) $inLists[(int)$lid] = true;
}

$ownId = $isOwn ? (int)$me['id'] : 0;
jsonResponse([
    'success'   => true,
    'owner'     => (string)$owner['username'],
    'own'       => $isOwn,
    'may_publish' => $isOwn && listsMayPublish($db, $cfg, $ownId),
    'may_friends' => $isOwn && listsMayShareFriends($db, $cfg, $ownId),
    'section_shown' => $isOwn && listsPublicEnabled($cfg) && (int)($owner['lists_public'] ?? 0) === 1,
    'sharing'   => listsPublicEnabled($cfg),
    'desc_max'  => listsDescMax($cfg),
    'lists'     => array_map(static fn($r) => [
        'id'          => (int)$r['id'],
        'name'        => (string)$r['name'],
        'slug'        => (string)$r['slug'],
        'items'       => (int)$r['items'],
        'updated_at'  => (string)$r['updated_at'],
        'has'         => isset($inLists[(int)$r['id']]),
    ] + ($isOwn ? ['visibility' => listVisibilityOf($r['visibility'] ?? null), 'base' => listWordsMark($r)] : []) + listDescForClient($r, $cfg, $isOwn), $rows),
]);
