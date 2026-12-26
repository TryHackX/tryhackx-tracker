<?php
require_once __DIR__ . '/whitelist.php';
require_once __DIR__ . '/index.php';

function favEnabled(array $cfg): bool {
    return usersEnabled($cfg) && (($cfg['fav_enabled'] ?? '0') === '1');
}

function favPublicEnabled(array $cfg): bool {
    return favEnabled($cfg) && (($cfg['fav_public_enabled'] ?? '0') === '1');
}

function favWhoEnabled(array $cfg): bool {
    return favPublicEnabled($cfg) && (($cfg['fav_who_enabled'] ?? '0') === '1');
}

function profilesEnabled(array $cfg): bool {
    return usersEnabled($cfg) && (($cfg['profiles_enabled'] ?? '0') === '1');
}

function profileOf(PDO $db, array $cfg, ?array $viewer, string $name): ?array {
    if ($viewer === null || !profilesEnabled($cfg) || !userValidUsername($name)) return null;
    $owner = userFindByLogin($db, $name);
    if (!$owner || !userIsActive($owner)) return null;
    return (int)$owner['id'] === (int)$viewer['id'] || profileReadable($db, $cfg, $owner, $viewer) ? $owner : null;
}

function profileReadable(PDO $db, array $cfg, array $owner, array $viewer): bool {
    $me = (int)($viewer['id'] ?? 0);
    return $me > 0 && profilesEnabled($cfg) && userIsActive($owner) && userIdHasPermission($db, $cfg, $me, 'favourites.view_others')
        && !profileHiddenFrom($db, (int)$owner['id'], $me);
}

function profileShares(PDO $db, array $cfg, array $owner, string $part, int $viewerId = 0): bool {
    if (!profilesEnabled($cfg) || !userIsActive($owner)) return false;
    $said = static fn(string $flag): bool => (int)($owner[$flag] ?? 0) === 1;
    $may = static fn(string $perm): bool => userIdHasGrantedPermission($db, $cfg, (int)$owner['id'], $perm);
    return match ($part) {
        'fav'     => favPublicEnabled($cfg) && $said('fav_public') && $may('favourites.public'),
        'votes'   => profileVotesEnabled($cfg) && $said('votes_public') && $may('rating.public'),
        'descs'   => profileDescsEnabled($cfg) && $said('descriptions_public') && contentCreditPublic($owner) && $may('content.public'),
        'images'  => profileImagesEnabled($cfg) && $said('images_public') && contentCreditPublic($owner) && $may('images.public'),
        'uploads' => uploadsPossible($cfg) && uploadsPublicEnabled($cfg) && $may('uploads.public'),
        'lists'   => listsVisibleFor($db, $cfg, $owner, $viewerId),
        default   => false,
    };
}

function profileRowsOf(PDO $db, array $cfg, ?array $me, string $part): array {
    $who = trim(strInput($_GET, 'user'));
    if ($who === '' && !$me) jsonResponse(['error' => 'login_required'], 401);
    $owner = $who === '' ? $me : profileOf($db, $cfg, $me, $who);
    $mine = $owner !== null && (int)$owner['id'] === (int)$me['id'];
    if ($owner === null || (!$mine && !profileShares($db, $cfg, $owner, $part, (int)$me['id']))) jsonResponse(['error' => 'not_found'], 404);
    return [$owner, $mine && strInput($_GET, 'public') !== '1'];
}

function favMaxPerUser(array $cfg): int {
    return max(10, min(5000, (int)($cfg['fav_max_per_user'] ?? 500) ?: 500));
}

function uploadsPublicEnabled(array $cfg): bool {
    return usersEnabled($cfg) && (($cfg['wl_submitter_public'] ?? '0') === '1');
}

function uploadsPossible(array $cfg): bool {
    return trackerMode($cfg) === 'whitelist'
        || scheduleEnabled($cfg);
}

function favHashesOf(PDO $db, int $userId, int $limit): array {
    $st = $db->prepare("SELECT info_hash FROM user_favourites WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT " . (int)$limit);
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
}

function favCountOf(PDO $db, int $userId): int {
    $st = $db->prepare("SELECT COUNT(*) FROM user_favourites WHERE user_id = ?");
    $st->execute([$userId]);
    return (int)$st->fetchColumn();
}

function favHas(PDO $db, int $userId, string $hash): bool {
    $st = $db->prepare("SELECT 1 FROM user_favourites WHERE user_id = ? AND info_hash = ? LIMIT 1");
    $st->execute([$userId, $hash]);
    return (bool)$st->fetchColumn();
}

function favToggle(PDO $db, array $cfg, int $userId, string $hash, ?bool $want = null): array {
    $has = favHas($db, $userId, $hash);
    $target = $want === null ? !$has : $want;
    if ($target === $has) return ['on' => $has, 'changed' => false];
    if ($target) {
        $tx = !$db->inTransaction();
        try {
            if ($tx) $db->beginTransaction();
            $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$userId]);
            if (favCountOf($db, $userId) >= favMaxPerUser($cfg)) {
                if ($tx) $db->rollBack();
                return ['on' => false, 'changed' => false, 'error' => 'fav_limit', 'limit' => favMaxPerUser($cfg)];
            }
            $db->prepare("INSERT IGNORE INTO user_favourites (user_id, info_hash) VALUES (?, ?)")->execute([$userId, $hash]);
            if ($tx) $db->commit();
        } catch (\Throwable $e) {
            if ($tx && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
        return ['on' => true, 'changed' => true];
    }
    $db->prepare("DELETE FROM user_favourites WHERE user_id = ? AND info_hash = ?")->execute([$userId, $hash]);
    return ['on' => false, 'changed' => true];
}

function favBellMax(array $cfg): int { return favEnabled($cfg) ? max(0, min(500, (int)($cfg['fav_bell_max'] ?? 50))) : 0; }

function favQuiet(array $cfg, array $r): int {
    if ($r['banned'] || $r['hidden']) return 0;
    if ($r['src'] === null) return $r['gone'] ? 2 : 0;
    if ($r['src'] === 'whitelist' && $r['seeders'] === null) return 0;
    if ((int)$r['seeders'] < 1) return 1;
    if ($r['src'] !== 'index') return 0;
    $asked = (int)(indexStateRead()['last_poll_at'] ?? 0) ?: time();
    return $asked - (int)dbInstant($r['last_seen']) > IDX_SEEN_WINDOW_SEC + 120 * indexPollMinutes($cfg) ? 2 : 0;
}

function favBells(PDO $db, int $userId, array $hashes): array {
    if (!$hashes) return [];
    $st = $db->prepare('SELECT info_hash FROM user_favourites WHERE user_id = ? AND bell > 0 AND info_hash IN (' . implode(',', array_fill(0, count($hashes), '?')) . ')');
    $st->execute(array_merge([$userId], array_values($hashes)));
    return array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
}

function favBellState(PDO $db, array $cfg, int $userId, array $row): ?bool {
    if (favBellMax($cfg) < 1) return null;
    if (favBells($db, $userId, [$row['info_hash']])) return true;
    return favQuiet($cfg, $row) > 0 ? false : null;
}

function favBellSet(PDO $db, array $cfg, int $userId, string $hash, bool $on, bool $whitelist): array {
    if (!$on) {
        $db->prepare('UPDATE user_favourites SET bell = 0 WHERE user_id = ? AND info_hash = ?')->execute([$userId, $hash]);
        return ['bell' => false];
    }
    $row = favRowsFor($db, [$hash], $whitelist)[0];
    $quiet = $row['src'] === null && !favHas($db, $userId, $hash) ? 0 : favQuiet($cfg, $row);
    if (!$quiet) return ['error' => 'alive'];
    $st = $db->prepare('SELECT COUNT(*) FROM user_favourites WHERE user_id = ? AND bell > 0 AND info_hash <> ?');
    $st->execute([$userId, $hash]);
    if ((int)$st->fetchColumn() >= favBellMax($cfg)) return ['error' => 'bell_limit', 'limit' => favBellMax($cfg)];
    $r = favToggle($db, $cfg, $userId, $hash, true);
    if (!empty($r['error'])) return $r;
    $db->prepare('UPDATE user_favourites SET bell = ?, bell_at = NOW() WHERE user_id = ? AND info_hash = ?')->execute([$quiet, $userId, $hash]);
    return ['bell' => true];
}

function favBellTick(PDO $db, array $cfg): int {
    if (favBellMax($cfg) < 1) return 0;
    $rows = $db->query("SELECT f.id, f.user_id, f.info_hash, COALESCE(w.name, i.name) AS name, COALESCE(w.scrape_seeders, i.last_seeders) AS seeders, w.id AS listed
                          FROM user_favourites f LEFT JOIN whitelist w ON w.info_hash = f.info_hash LEFT JOIN index_hashes i ON i.info_hash = f.info_hash
                         WHERE f.bell > 0 AND NOT EXISTS (SELECT 1 FROM banned_hashes b WHERE b.info_hash = f.info_hash)
                           AND IF(w.id IS NULL, i.last_seeders >= 1 AND (f.bell = 1 OR i.last_seen > f.bell_at),
                                  " . WL_SERVED_SQL . " AND w.scrape_seeders >= 1 AND w.scraped_at > f.bell_at)
                         ORDER BY f.id LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC);
    $hidden = indexHiddenRows($db, $cfg, array_filter($rows, static fn(array $r): bool => $r['listed'] === null));
    $told = 0;
    foreach ($rows as $r) {
        $uid = (int)$r['user_id'];
        if (isset($hidden[$r['info_hash']]) || !userIdHasPermission($db, $cfg, $uid, 'favourites.use') || !userIdHasPermission($db, $cfg, $uid, 'index.browse')) continue;
        if ($r['listed'] !== null && (!userIdHasPermission($db, $cfg, $uid, 'whitelist.view') || ($cfg['index_search_include_whitelist'] ?? '1') !== '1')) continue;
        $st = $db->prepare('UPDATE user_favourites SET bell = 0 WHERE id = ? AND bell > 0');
        $st->execute([$r['id']]);
        if ($st->rowCount() < 1) continue;
        $lang = recipientLangOf($db, $cfg, $uid);
        userNotify($db, $uid, 'fav_back', langFor($lang, 'fav.back_title', ['name' => (string)($r['name'] ?? $r['info_hash'])]), plural((int)$r['seeders'], 'fav.back_body', [], $lang), '?action=search&hash=' . $r['info_hash']);
        $told++;
    }
    return $told;
}

function favMarkFor(PDO $db, int $userId, array $hashes): array {
    $hashes = array_values(array_filter(array_unique($hashes), static fn($h) => is_string($h) && preg_match('/^[0-9a-f]{40}$/i', $h)));
    if (!$hashes || $userId <= 0) return [];
    $out = [];
    foreach (array_chunk($hashes, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT info_hash FROM user_favourites WHERE user_id = ? AND info_hash IN ($in)");
        $st->execute(array_merge([$userId], array_map('strtolower', $chunk)));
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $h) $out[$h] = true;
    }
    return $out;
}

function favStarShown(PDO $db, array $cfg): bool {
    return favEnabled($cfg) && currentUser($db) !== null
        && userCan($db, $cfg, 'favourites.use') && userCan($db, $cfg, 'index.browse');
}

function favMarkRows(PDO $db, array $cfg, array $rows): array {
    if (!$rows || !favStarShown($db, $cfg)) return $rows;
    $me = currentUser($db);
    $shown = static fn($r): ?string => is_array($r) && is_string($r['info_hash'] ?? null) && $r['info_hash'] !== '' ? strtolower($r['info_hash']) : null;
    $mark = favMarkFor($db, (int)$me['id'], array_values(array_filter(array_map($shown, $rows))));
    foreach ($rows as $i => $r) {
        $h = $shown($r);
        if ($h !== null) $rows[$i]['fav'] = isset($mark[$h]);
    }
    return $rows;
}

function favRowsFor(PDO $db, array $hashes, bool $canWl = true, bool $isOwner = true, array $names = []): array {
    $out = [];
    $kept = [];
    foreach ($hashes as $h) $out[$h] = ['info_hash' => $h, 'name' => $names[$h] ?? null, 'total_size' => null,
                                        'files_count' => null, 'seeders' => null, 'leechers' => null,
                                        'last_seen' => null, 'src' => null, 'banned' => false, 'hidden' => false, 'gone' => true];
    $put = static function (array $r, string $src, bool $banned) use (&$out): void {
        $r['name'] ??= $out[$r['info_hash']]['name'];
        $out[$r['info_hash']] = ['src' => $src, 'banned' => $banned, 'gone' => false] + $r + $out[$r['info_hash']];
    };
    foreach (array_chunk($hashes, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT info_hash, name, total_size, files_count,
                                   last_seeders AS seeders, last_leechers AS leechers, last_seen
                              FROM index_hashes WHERE info_hash IN ($in)");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $put($r, 'index', false);
        $st = $db->prepare("SELECT info_hash, name, total_size, files_count,
                                   IF(scraped_at IS NULL, scrape_seeders, COALESCE(scrape_seeders, 0)) AS seeders,
                                   IF(scraped_at IS NULL, scrape_leechers, COALESCE(scrape_leechers, 0)) AS leechers,
                                   COALESCE(scraped_at, updated_at, created_at) AS last_seen, banned, (" . WL_SERVED_SQL . ") AS served
                              FROM whitelist WHERE info_hash IN ($in)");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            ['banned' => $banned, 'served' => $served] = $r;
            unset($r['banned'], $r['served']);
            if ($canWl && ($isOwner || $served || $banned)) $put($r, 'whitelist', (bool)$banned);
            elseif ($out[$r['info_hash']]['src'] === null) $kept[$r['info_hash']] = true;
        }
        $st = $db->prepare("SELECT info_hash, name FROM banned_hashes WHERE info_hash IN ($in)");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $h => $name) {
            $out[(string)$h] = ['banned' => true, 'name' => $out[(string)$h]['name'] ?? ($canWl ? $name : null)] + $out[(string)$h];
        }
    }
    $hidden = indexHiddenRows($db, $GLOBALS['cfg'] ?? [], array_filter($out, static fn(array $r): bool => $r['src'] !== 'whitelist' && $r['name'] !== null));
    if (!$isOwner) return array_values(array_filter($out, static fn(array $r): bool => !$r['banned'] && !isset($hidden[$r['info_hash']]) && !isset($kept[$r['info_hash']])));
    foreach ($hidden as $h => $yes) $out[$h] = ['name' => null, 'hidden' => true] + $out[$h];
    foreach ($kept as $h => $yes) $out[$h]['gone'] = false;
    return array_values($out);
}

function nameFold(string $s): string {
    static $plain = null;
    $plain ??= class_exists('Transliterator') ? (Transliterator::create('Any-Latin; Latin-ASCII; Lower()') ?: false) : false;
    $s = mb_strtolower($s, 'UTF-8');
    return $plain ? (string)$plain->transliterate($s) : $s;
}

function nameWords(string $search): array {
    $words = preg_split('/[\s._\-+()\[\]{},]+/u', mb_strtolower($search, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_map(static fn(string $w): array => [$w, nameFold($w)], array_slice(array_values(array_unique($words)), 0, 12));
}

function nameHasWords(?string $name, array $words): bool {
    if ($name === null || $name === '' || !$words) return false;
    $typed = mb_strtolower($name, 'UTF-8');
    $folded = nameFold($name);
    foreach ($words as [$w, $f]) if (!str_contains($typed, $w) && !str_contains($folded, $f)) return false;
    return true;
}

function nameWordsSql(string $column, array $words, array &$args): string {
    if (!$words) return '0 = 1';
    $sql = [];
    foreach ($words as [$w, $f]) {
        $sql[] = "($column LIKE ? OR REPLACE(REPLACE(REPLACE(LOWER($column), 'ł', 'l'), 'ø', 'o'), 'đ', 'd') LIKE ?)";
        array_push($args, '%' . likeEscape($w) . '%', '%' . likeEscape($f) . '%');
    }
    return '(' . implode(' AND ', $sql) . ')';
}

function torrentRowsFind(PDO $db, array $cfg, array $rows, string $search, bool $files, bool $canWl, callable $hashShown): array {
    if ($search === '') return $rows;
    $inFiles = [];
    if ($files && mb_strlen($search) >= 2) {
        $perHour = (int)($cfg['rate_limit_index_search'] ?? 120);
        if (!rateLimitAllow('idxsearch', ipBucket(getClientIp($cfg)), $perHour, 3600)) rateLimitRefuse('idxsearch', ipBucket(getClientIp($cfg)), $perHour);
        $inFiles = favHashesMatchingFiles($db, array_column($rows, 'info_hash'), $search, $canWl);
    }
    $words = nameWords($search);
    $hash = preg_match('/^[0-9a-f]{1,40}$/i', $search) ? strtolower($search) : null;
    return array_values(array_filter($rows, static fn(array $r): bool => nameHasWords($r['name'], $words)
        || ($hash !== null && in_array(strpos((string)$r['info_hash'], $hash), strlen($hash) < 6 ? [0] : range(0, 34), true) && $hashShown($r)) || isset($inFiles[strtolower((string)$r['info_hash'])])));
}

function torrentRowsSort(array $rows, string $sort): array {
    [$by, $dir] = array_pad(explode(':', $sort, 2), 2, 'desc');
    $desc = strtolower($dir) !== 'asc';
    $key = ['name' => 'name', 'size' => 'total_size', 'seeders' => 'seeders'][$by] ?? null;
    if ($key === null) return $by === 'added' && !$desc ? array_reverse($rows) : $rows;
    usort($rows, static function (array $a, array $b) use ($key, $desc): int {
        [$x, $y] = [$a[$key] ?? null, $b[$key] ?? null];
        if ($key === 'name') return torrentNameOrder($x, $y, $desc);
        return ($x === null) <=> ($y === null) ?: ($desc ? $y <=> $x : $x <=> $y);
    });
    return $rows;
}

function torrentNameOrder(?string $a, ?string $b, bool $desc = false): int {
    static $letters = null;
    $letters ??= class_exists('Collator') ? new Collator('root') : false;
    $a ??= '';
    $b ??= '';
    if ($a === '' || $b === '') return ($a === '') <=> ($b === '');
    $c = $letters ? (int)$letters->compare($a, $b) : strcmp(mb_strtolower($a), mb_strtolower($b));
    return $desc ? -$c : $c;
}

function favHashesMatchingFiles(PDO $db, array $hashes, string $needle, bool $canWl): array {
    $words = nameWords($needle);
    if (!$hashes || !$words || mb_strlen(trim($needle)) < 2) return [];
    $args = [];
    $has = nameWordsSql('path', $words, $args);
    $hit = [];
    foreach (array_chunk($hashes, 300) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $ask = ["SELECT DISTINCT info_hash FROM index_files WHERE info_hash IN ($in) AND $has LIMIT 500"];
        if ($canWl) $ask[] = "SELECT DISTINCT w.info_hash FROM whitelist_files f JOIN whitelist w ON w.id = f.whitelist_id
                               WHERE w.info_hash IN ($in) AND $has LIMIT 500";
        foreach ($ask as $sql) {
            try {
                $st = $db->prepare($sql);
                $st->execute(array_merge($chunk, $args));
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $h) $hit[strtolower((string)$h)] = true;
            } catch (\Throwable $e) {}
        }
    }
    return $hit;
}

function userGroupIdsWithPermission(PDO $db, string $perm): array {
    $known = &userKnownRef();
    try {
        $known['groups'] ??= array_map(fn($p) => json_decode((string)$p, true), $db->query("SELECT id, permissions FROM user_groups")->fetchAll(PDO::FETCH_KEY_PAIR));
    } catch (\Throwable $e) { return []; }
    return array_keys(array_filter($known['groups'], fn($p) => is_array($p) && !empty($p[$perm])));
}

function userMembershipSql(array $groupIds, string $userCol): string {
    $in = implode(',', array_map('intval', $groupIds)) ?: '0';
    return "EXISTS (SELECT 1 FROM user_group_members m WHERE m.user_id = $userCol AND m.group_id IN ($in)
                     AND m.granted_at <= NOW() AND (m.expires_at IS NULL OR m.expires_at >= NOW()))";
}

function userEmailGateSql(array $cfg, string $u = 'u'): string {
    if (!userEmailVerifyRequired($cfg)) return '';
    return "((TRIM(COALESCE($u.email, '')) <> '' AND $u.email_verified = 1)"
         . " OR EXISTS (SELECT 1 FROM user_group_members am JOIN user_groups ag ON ag.id = am.group_id"
         . " WHERE am.user_id = $u.id AND ag.slug = 'admin' AND am.granted_at <= NOW() AND (am.expires_at IS NULL OR am.expires_at >= NOW())))";
}

function userGrantSql(array $cfg, array $groupIds, string $u = 'u'): ?string {
    if (!$groupIds) return null;
    $gate = userEmailGateSql($cfg, $u);
    return userMembershipSql($groupIds, "$u.id") . ($gate !== '' ? " AND $gate" : '');
}

function userIdHasGrantedPermission(PDO $db, array $cfg, int $userId, string $perm): bool {
    if (!usersEnabled($cfg)) return userLegacyDefault($perm);
    if ($userId <= 0) return false;
    $sql = userGrantSql($cfg, userGroupIdsWithPermission($db, $perm), 'u');
    if ($sql === null) return false;
    $known = &userKnownRef();
    if (isset($known['grants'][$userId][$sql])) return $known['grants'][$userId][$sql];
    $st = $db->prepare("SELECT 1 FROM users u WHERE u.id = ? AND $sql LIMIT 1");
    $st->execute([$userId]);
    return $known['grants'][$userId][$sql] = (bool)$st->fetchColumn();
}

function whitelistDisplayStatus(array $row, array $cfg): string {
    if ((int)($row['banned'] ?? 0) === 1) return 'blocked';
    $probe = (string)($row['probe_status'] ?? '');
    if ($probe === 'failed') return 'refused';
    if ($probe === 'probing') return 'waiting';
    return 'live';
}

function favContext(PDO $db, array $cfg, ?array $viewer): array {
    $on = favEnabled($cfg);
    $uid = $viewer !== null ? (int)$viewer['id'] : 0;
    $favGrant = $uid > 0 && userIdHasGrantedPermission($db, $cfg, $uid, 'favourites.public');
    $upGrant  = $uid > 0 && userIdHasGrantedPermission($db, $cfg, $uid, 'uploads.public');
    return [
        'enabled'      => $on,
        'may_use'      => $on && $viewer !== null && userCan($db, $cfg, 'favourites.use'),
        'public_ok'    => favPublicEnabled($cfg),
        'may_publish'  => favPublicEnabled($cfg) && $favGrant,
        'publish_blocked' => favPublicEnabled($cfg) && $uid > 0 && !$favGrant,
        'who_ok'       => favWhoEnabled($cfg),
        'may_view'     => $uid > 0 && userIdHasPermission($db, $cfg, $uid, 'favourites.view_others'),
        'profiles'     => profilesEnabled($cfg),
        'uploads'      => uploadsPossible($cfg),
        'uploads_pub'  => uploadsPublicEnabled($cfg) && $upGrant,
        'uploads_blocked' => uploadsPublicEnabled($cfg) && $uid > 0 && !$upGrant,
        'max'          => favMaxPerUser($cfg),
    ];
}
