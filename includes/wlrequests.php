<?php

function wlReqOn(array $cfg): bool
{
    return ($cfg['wl_req_enabled'] ?? '1') === '1';
}

function wlReqDays(array $cfg): int
{
    return max(0, min(365, (int)($cfg['wl_req_days'] ?? 7)));
}

function wlReqPerDay(array $cfg): int
{
    return max(1, min(100, (int)($cfg['wl_req_per_day'] ?? 5)));
}

function wlRemovalPerDay(array $cfg): int
{
    return max(0, min(10000, (int)($cfg['wl_removal_per_day'] ?? 100)));
}

function wlReqClean(string $text): string
{
    return trim(mb_substr((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[\x00-\x1F\x7F<>]/u', ' ', $text)), 0, 300));
}

function wlReqBanned(PDO $db, string $hash): bool
{
    try {
        $st = $db->prepare("SELECT 1 FROM banned_hashes WHERE info_hash = ? LIMIT 1");
        $st->execute([$hash]);
        if ($st->fetchColumn()) return true;
    } catch (\Throwable $e) {
        error_log('[wl requests] banned_hashes: ' . $e->getMessage());
    }
    $st = $db->prepare("SELECT 1 FROM whitelist WHERE info_hash = ? AND banned = 1 LIMIT 1");
    $st->execute([$hash]);
    return (bool)$st->fetchColumn();
}

function wlReqListed(PDO $db, string $hash): bool
{
    $st = $db->prepare("SELECT 1 FROM whitelist WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    return (bool)$st->fetchColumn();
}

function wlReqServed(PDO $db, string $hash): bool
{
    $st = $db->prepare("SELECT 1 FROM whitelist WHERE info_hash = ? AND " . WL_SERVED_SQL . " LIMIT 1");
    $st->execute([$hash]);
    return (bool)$st->fetchColumn();
}

function wlReqState(PDO $db, array $cfg, string $hash, ?array $me): ?array
{
    if (!$me || !wlReqOn($cfg) || !schemaReady($db) || !userCan($db, $cfg, 'whitelist.request') || wlReqListed($db, $hash)) return null;
    $st = $db->prepare("SELECT 1 FROM index_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    if (!$st->fetchColumn() || wlReqBanned($db, $hash)) return null;
    $out = ['state' => 'none', 'n' => 0, 'mine' => false, 'again' => null, 'note' => ($cfg['wl_req_note'] ?? '1') === '1'];
    $st = $db->prepare("SELECT r.supporters, EXISTS(SELECT 1 FROM wl_request_votes v WHERE v.request_id = r.id AND v.user_id = ?) AS mine
                          FROM wl_requests r WHERE r.info_hash = ? AND r.kind = 'add' AND r.open_slot = 1");
    $st->execute([(int)$me['id'], $hash]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if ($r) return ['state' => 'open', 'n' => (int)$r['supporters'], 'mine' => (bool)$r['mine']] + $out;
    $days = wlReqDays($cfg);
    if ($days > 0) {
        $st = $db->prepare("SELECT decided_at + INTERVAL $days DAY FROM wl_requests
                             WHERE info_hash = ? AND kind = 'add' AND status = 'rejected' AND decided_at > NOW() - INTERVAL $days DAY ORDER BY decided_at DESC LIMIT 1");
        $st->execute([$hash]);
        $again = $st->fetchColumn();
        if ($again) return ['state' => 'rejected', 'again' => (string)$again] + $out;
    }
    return $out;
}

function wlReqSubmit(PDO $db, array $cfg, string $hash, int $userId, string $note): array
{
    if (!wlReqOn($cfg) || !schemaReady($db)) return ['ok' => false, 'error' => 'off'];
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return ['ok' => false, 'error' => 'invalid'];
    if (wlReqListed($db, $hash)) return ['ok' => false, 'error' => 'listed'];
    $st = $db->prepare("SELECT name FROM index_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    $name = $st->fetchColumn();
    if ($name === false || wlReqBanned($db, $hash) || indexHiddenRows($db, $cfg, [['info_hash' => $hash, 'name' => $name]])) return ['ok' => false, 'error' => 'not_found'];
    $days = wlReqDays($cfg);
    if ($days > 0) {
        $st = $db->prepare("SELECT 1 FROM wl_requests WHERE info_hash = ? AND kind = 'add' AND status = 'rejected' AND decided_at > NOW() - INTERVAL $days DAY LIMIT 1");
        $st->execute([$hash]);
        if ($st->fetchColumn()) return ['ok' => false, 'error' => 'cooldown'];
    }
    $find = $db->prepare("SELECT id FROM wl_requests WHERE info_hash = ? AND kind = 'add' AND open_slot = 1");
    $find->execute([$hash]);
    $id = (int)$find->fetchColumn();
    if ($id) {
        $st = $db->prepare("SELECT 1 FROM wl_request_votes WHERE request_id = ? AND user_id = ?");
        $st->execute([$id, $userId]);
        if ($st->fetchColumn()) return ['ok' => true, 'id' => $id, 'already' => true];
    }
    $st = $db->prepare("SELECT COUNT(*) FROM wl_request_votes WHERE user_id = ? AND created_at >= NOW() - INTERVAL 1 DAY");
    $st->execute([$userId]);
    if ((int)$st->fetchColumn() >= wlReqPerDay($cfg)) return ['ok' => false, 'error' => 'limit'];
    $note = ($cfg['wl_req_note'] ?? '1') === '1' ? wlReqClean($note) : '';
    if (!$id) {
        try {
            $db->prepare("INSERT INTO wl_requests (info_hash, name, status, open_slot, user_id, note, supporters, created_at) VALUES (?, ?, 'open', 1, ?, ?, 0, NOW())")
               ->execute([$hash, mb_substr((string)$name, 0, 500), $userId, $note !== '' ? $note : null]);
            $id = (int)$db->lastInsertId();
        } catch (\PDOException $e) {
            $find->execute([$hash]);
            $id = (int)$find->fetchColumn();
            if (!$id) throw $e;
        }
    }
    $db->prepare("INSERT IGNORE INTO wl_request_votes (request_id, user_id, note, created_at) VALUES (?, ?, ?, NOW())")
       ->execute([$id, $userId, $note !== '' ? $note : null]);
    $db->prepare("UPDATE wl_requests SET supporters = (SELECT COUNT(*) FROM wl_request_votes WHERE request_id = ?) WHERE id = ?")->execute([$id, $id]);
    return ['ok' => true, 'id' => $id];
}

function wlRemovalAsk(PDO $db, array $cfg, int $clientId, string $hash, string $reason): string
{
    if (wlRemovalPerDay($cfg) < 1) return 'removal_off';
    $st = $db->prepare("SELECT name FROM whitelist WHERE info_hash = ? AND api_client_id = ? AND banned = 0");
    $st->execute([$hash, $clientId]);
    $name = $st->fetchColumn();
    if ($name === false) return 'not_found';
    $last = wlRemovalStates($db, $clientId, [$hash])[$hash] ?? null;
    if ($last && ($last['state'] === 'open' || strtotime($last['at']) > time() - wlReqDays($cfg) * 86400)) return $last['state'] === 'open' ? 'already' : 'kept';
    $st = $db->prepare("SELECT COUNT(*) FROM wl_requests WHERE client_id = ? AND created_at >= NOW() - INTERVAL 1 DAY");
    $st->execute([$clientId]);
    if ((int)$st->fetchColumn() >= wlRemovalPerDay($cfg)) return 'removal_limit';
    $reason = wlReqClean($reason);
    $st = $db->prepare("INSERT IGNORE INTO wl_requests (info_hash, name, kind, status, open_slot, user_id, client_id, note, supporters, created_at) VALUES (?, ?, 'remove', 'open', 1, 0, ?, ?, 0, NOW())");
    $st->execute([$hash, mb_substr((string)$name, 0, 500), $clientId, $reason !== '' ? $reason : null]);
    return $st->rowCount() > 0 ? 'asked' : 'already';
}

/** @return array<string, array{state: string, reply: ?string, at: string}> */
function wlRemovalStates(PDO $db, int $clientId, array $hashes): array
{
    $out = [];
    foreach (array_chunk($hashes, WL_SQL_IN_CHUNK) as $chunk) {
        $st = $db->prepare("SELECT info_hash, status, reply, created_at, decided_at FROM wl_requests
                             WHERE kind = 'remove' AND client_id = ? AND status <> 'approved' AND info_hash IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") ORDER BY id");
        $st->execute([$clientId, ...$chunk]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $open = $r['status'] === 'open';
            $out[$r['info_hash']] = ['state' => $open ? 'open' : 'kept', 'reply' => $r['reply'], 'at' => $open ? $r['created_at'] : $r['decided_at']];
        }
    }
    return $out;
}

function wlReqOpenCount(PDO $db): int
{
    if (!schemaReady($db)) return 0;
    return (int)$db->query("SELECT COUNT(*) FROM wl_requests WHERE status = 'open'")->fetchColumn();
}

function wlReqList(PDO $db, string $status, int $page): array
{
    if (!schemaReady($db)) return ['rows' => [], 'total' => 0, 'open' => 0, 'page' => 1, 'pages' => 1];
    $status = in_array($status, ['open', 'approved', 'rejected'], true) ? $status : 'open';
    $per = 50;
    $st = $db->prepare("SELECT COUNT(*) FROM wl_requests WHERE status = ?");
    $st->execute([$status]);
    $total = (int)$st->fetchColumn();
    $pages = max(1, (int)ceil($total / $per));
    $page = max(1, min($pages, $page));
    $order = $status === 'open' ? 'r.kind DESC, r.supporters DESC, r.created_at, r.id' : 'r.decided_at DESC, r.id DESC';
    $st = $db->prepare("SELECT r.id, r.info_hash, r.name, r.kind, r.status, r.supporters, r.note, r.created_at, r.decided_at, r.reply, c.label AS client,
                               u.username AS who, d.username AS decided_name, h.last_seen, COALESCE(h.last_seeders, w.scrape_seeders) AS seeders, COALESCE(h.total_size, w.total_size) AS total_size
                          FROM wl_requests r LEFT JOIN users u ON u.id = r.user_id LEFT JOIN users d ON d.id = r.decided_by
                          LEFT JOIN index_hashes h ON h.info_hash = r.info_hash LEFT JOIN whitelist w ON w.info_hash = r.info_hash LEFT JOIN api_clients c ON c.id = r.client_id
                         WHERE r.status = ? ORDER BY $order LIMIT $per OFFSET " . (($page - 1) * $per));
    $st->execute([$status]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {
        $ids = array_map('intval', array_column($rows, 'id'));
        $vs = $db->prepare("SELECT v.request_id, u.username, v.note FROM wl_request_votes v LEFT JOIN users u ON u.id = v.user_id
                             WHERE v.request_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY v.created_at");
        $vs->execute($ids);
        $by = [];
        foreach ($vs->fetchAll(PDO::FETCH_ASSOC) as $v) $by[(int)$v['request_id']][] = ['who' => $v['username'], 'note' => $v['note']];
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['supporters'] = (int)$r['supporters'];
            $r['seeders'] = $r['seeders'] !== null ? (int)$r['seeders'] : null;
            $r['total_size'] = $r['total_size'] !== null ? (int)$r['total_size'] : null;
            $r['votes'] = array_slice($by[$r['id']] ?? [], 0, 20);
        }
        unset($r);
    }
    return ['rows' => $rows, 'total' => $total, 'open' => wlReqOpenCount($db), 'page' => $page, 'pages' => $pages];
}

function wlReqDecide(PDO $db, array $cfg, int $id, string $op, string $reply, ?int $actorId): array
{
    if (!schemaReady($db) || !in_array($op, ['approve', 'reject'], true)) return ['ok' => false, 'error' => 'invalid'];
    $st = $db->prepare("SELECT * FROM wl_requests WHERE id = ? AND status = 'open'");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return ['ok' => false, 'error' => 'not_found'];
    $hash = (string)$r['info_hash'];
    if ($op === 'approve' && $r['kind'] === 'remove') {
        $st = $db->prepare("SELECT id FROM whitelist WHERE info_hash = ? AND banned = 0");
        $st->execute([$hash]);
        whitelistRemove($db, $cfg, $st->fetchAll(PDO::FETCH_COLUMN));
    } elseif ($op === 'approve' && !wlReqServed($db, $hash)) {
        if (wlReqBanned($db, $hash)) return ['ok' => false, 'error' => 'banned'];
        $st = $db->prepare("SELECT name FROM index_hashes WHERE info_hash = ? LIMIT 1");
        $st->execute([$hash]);
        $name = (string)($st->fetchColumn() ?: '');
        whitelistAddHashes($db, $cfg, [['hash' => $hash, 'name' => $name !== '' ? $name : (string)$r['name'], 'input' => $hash]],
                           ['source' => 'admin', 'ip' => '', 'auto_meta' => true, 'submitter_id' => (int)$r['user_id'], 'submitter_public' => false]);
        if (!wlReqServed($db, $hash)) return ['ok' => false, 'error' => 'add_failed'];
        $db->prepare("UPDATE index_hashes SET promoted_at = NOW() WHERE info_hash = ?")->execute([$hash]);
        indexStatusCacheDrop();
    }
    $reply = wlReqClean($reply);
    $db->prepare("UPDATE wl_requests SET status = ?, open_slot = NULL, decided_by = ?, decided_at = NOW(), reply = ? WHERE id = ?")
       ->execute([$op === 'approve' ? 'approved' : 'rejected', $actorId, $reply !== '' ? $reply : null, $id]);
    wlReqNotify($db, $cfg, $r, $op, $reply);
    return ['ok' => true];
}

function wlReqNotify(PDO $db, array $cfg, array $r, string $op, string $reply): void
{
    $st = $db->prepare("SELECT user_id FROM wl_request_votes WHERE request_id = ?");
    $st->execute([(int)$r['id']]);
    $name = mb_substr((string)$r['name'], 0, 120);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        $lang = recipientLangOf($db, $cfg, (int)$uid);
        try {
            userNotify($db, (int)$uid, 'wl_request', langFor($lang, $op === 'approve' ? 'wlreq.n_approved' : 'wlreq.n_rejected', ['name' => $name]),
                       $reply, '?action=search&hash=' . $r['info_hash']);
        } catch (\Throwable $e) {
            error_log('[wl requests] notify ' . (int)$uid . ': ' . $e->getMessage());
        }
    }
}

function wlReqTick(PDO $db, array $cfg): void
{
    if (!schemaReady($db)) return;
    foreach (['approve' => ['approved', 'SELECT info_hash FROM whitelist WHERE ' . WL_SERVED_SQL], 'reject' => ['rejected', 'SELECT info_hash FROM banned_hashes']] as $op => [$status, $which]) {
        $rows = $db->query("SELECT * FROM wl_requests WHERE kind = 'add' AND open_slot = 1 AND info_hash IN ($which)")->fetchAll(PDO::FETCH_ASSOC);
        $close = $db->prepare("UPDATE wl_requests SET status = ?, open_slot = NULL, decided_at = NOW() WHERE id = ? AND open_slot = 1");
        foreach ($rows as $r) {
            $close->execute([$status, (int)$r['id']]);
            if ($close->rowCount() > 0) wlReqNotify($db, $cfg, $r, $op, '');
        }
    }
    $db->exec("UPDATE wl_requests r LEFT JOIN whitelist w ON w.info_hash = r.info_hash AND w.banned = 0
                  SET r.status = 'approved', r.open_slot = NULL, r.decided_at = NOW() WHERE r.kind = 'remove' AND r.open_slot = 1 AND w.id IS NULL");
    $db->exec("DELETE v FROM wl_request_votes v JOIN wl_requests r ON r.id = v.request_id
                WHERE r.status <> 'open' AND r.decided_at < NOW() - INTERVAL 365 DAY");
    $db->exec("DELETE FROM wl_requests WHERE status <> 'open' AND decided_at < NOW() - INTERVAL 365 DAY");
}
