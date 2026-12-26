<?php
function fedEnabled(array $cfg): bool { return (($cfg['fed_enabled'] ?? '0') === '1'); }
function fedNodeName(array $cfg): string { return mb_substr(trim((string)($cfg['fed_node_name'] ?? '')), 0, 64); }
function fedExportEnabled(array $cfg): bool { return fedEnabled($cfg) && (($cfg['fed_export_enabled'] ?? '0') === '1'); }
function fedExportFiles(array $cfg): bool { return (($cfg['fed_export_files'] ?? '1') === '1'); }
function fedExportMaxBatch(array $cfg): int { return max(100, min(20000, (int)($cfg['fed_export_max_batch'] ?? 2000) ?: 2000)); }
function fedExportMaxBytes(array $cfg): int { return max(0, min(1073741824, (int)($cfg['fed_export_max_bytes'] ?? 8388608))); }
function fedExportMaxFiles(array $cfg): int { return max(0, min(50000000, (int)($cfg['fed_export_max_files'] ?? 200000))); }
const FED_STREAM_CHUNK = 500;
const FED_STREAM_FILES = 50000;
const FED_LINE_BYTES = 900000;

function fedPeerIdForClient(PDO $db, int $clientId): int {
    if ($clientId <= 0) return 0;
    $st = $db->prepare("SELECT id FROM fed_peers WHERE api_client_id = ? LIMIT 1");
    $st->execute([$clientId]);
    return (int)$st->fetchColumn();
}

function fedSource(int $peerId): string { return 'fed:#' . $peerId; }

function fedExportRows(PDO $db, array $cfg, int $since, string $afterHash, int $limit, bool $withFiles, int $forPeer = 0): array {
    $rows = [];
    $res = fedExportStream($db, $cfg, $since, $afterHash, $limit, $withFiles, static function (string $line) use (&$rows): int {
        $rows[] = json_decode($line, true);
        return strlen($line);
    }, $forPeer);
    return ['rows' => $rows] + $res;
}

function fedFilesThatFit(array $files, int $room): array {
    foreach ($files as $i => $f) {
        $room -= strlen((string)json_encode($f, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) + 1;
        if ($room < 0) return array_slice($files, 0, $i);
    }
    return $files;
}

function fedExportStream(PDO $db, array $cfg, int $since, string $afterHash, int $limit, bool $withFiles, callable $emit, int $forPeer = 0): array {
    $limit    = max(1, min(fedExportMaxBatch($cfg), $limit));
    $maxBytes = fedExportMaxBytes($cfg);
    $maxFiles = fedExportMaxFiles($cfg);
    $afterHash = preg_match('/^[a-f0-9]{40}$/', $afterHash) ? $afterHash : '';

    $sql =
        "SELECT info_hash, name, total_size, files_count, piece_length, last_seeders, last_leechers,
                UNIX_TIMESTAMP(first_seen) AS first_seen, UNIX_TIMESTAMP(last_seen) AS last_seen, seen_count, UNIX_TIMESTAMP(meta_fetched_at) AS mf,
                UNIX_TIMESTAMP(COALESCE(meta_origin_at, meta_fetched_at)) AS mo
         FROM index_hashes i
         WHERE meta_status = 'done' AND meta_fetched_at IS NOT NULL
           AND meta_fetched_at < FROM_UNIXTIME(UNIX_TIMESTAMP())
           AND (meta_fetched_at > FROM_UNIXTIME(GREATEST(1, ?))
                OR (meta_fetched_at = FROM_UNIXTIME(GREATEST(1, ?)) AND info_hash > ?))
           AND NOT EXISTS (SELECT 1 FROM banned_hashes b WHERE b.info_hash = i.info_hash)
           AND NOT EXISTS (SELECT 1 FROM whitelist w WHERE w.info_hash = i.info_hash)
           AND (? = '' OR meta_source IS NULL OR meta_source <> ?)
         ORDER BY meta_fetched_at, info_hash
         LIMIT ";
    $st = $db->prepare($sql . (FED_STREAM_CHUNK + 1));

    $ex = $forPeer > 0 ? fedSource($forPeer) : '';
    $curSince = $since; $curAfter = $afterHash;
    $rowsOut = 0; $filesOut = 0; $bytesOut = 0;
    $next = null; $hasMore = false; $stoppedBy = 'end';

    while (true) {
        $st->execute([$curSince, $curSince, $curAfter, $ex, $ex]);
        $chunk = $st->fetchAll(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!$chunk) break;
        $moreAfterChunk = count($chunk) > FED_STREAM_CHUNK;
        if ($moreAfterChunk) array_pop($chunk);

        $hidden = indexHiddenRows($db, $cfg, $chunk);
        $files = $loaded = [];
        foreach ($chunk as $i => $r) {
            $h = $r['info_hash'];
            $curSince = (int)$r['mf']; $curAfter = $h;
            $next = ['since' => $curSince, 'after' => $curAfter];
            if (isset($hidden[$h])) continue;
            if ($withFiles && !isset($loaded[$h])) {
                [$loaded, $files, $sum] = [[], [], 0];
                for ($k = $i; $k < count($chunk) && ($sum += (int)$chunk[$k]['files_count']) <= FED_STREAM_FILES || $k === $i; $k++) $loaded[$chunk[$k]['info_hash']] = true;
                $in = implode(',', array_fill(0, count($loaded), '?'));
                $fs = $db->prepare("SELECT info_hash, path, size FROM index_files WHERE info_hash IN ($in) ORDER BY info_hash, id");
                $fs->execute(array_keys($loaded));
                while ($f = $fs->fetch(PDO::FETCH_ASSOC)) $files[$f['info_hash']][] = [$f['path'], (int)$f['size']];
                $fs->closeCursor();
            }
            $row = [
                'h' => $h, 'n' => $r['name'],
                's'  => $r['total_size']   !== null ? (int)$r['total_size']   : null,
                'fc' => $r['files_count']  !== null ? (int)$r['files_count']  : null,
                'pl' => $r['piece_length'] !== null ? (int)$r['piece_length'] : null,
                'sl' => [(int)$r['last_seeders'], (int)$r['last_leechers']],
                'seen' => ['f' => (int)$r['first_seen'], 'l' => (int)$r['last_seen'], 'c' => (int)$r['seen_count']],
                'mf' => (int)$r['mf'],
                'mo' => (int)($r['mo'] ?: $r['mf']),
            ];
            $rowFiles = $files[$h] ?? [];
            if ($rowFiles) $row['files'] = $rowFiles;

            $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($line !== false && strlen($line) > FED_LINE_BYTES) {
                $rowFiles = fedFilesThatFit($rowFiles, FED_LINE_BYTES - 4096);
                $line = json_encode(['files' => $rowFiles, 'ft' => 1] + $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            if ($line === false) continue;
            $bytesOut += $emit($line . "\n");
            $rowsOut++;
            $filesOut += count($rowFiles);

            if ($rowsOut >= $limit)                      { $stoppedBy = 'rows';  break 2; }
            if ($maxBytes > 0 && $bytesOut >= $maxBytes) { $stoppedBy = 'bytes'; break 2; }
            if ($maxFiles > 0 && $filesOut >= $maxFiles) { $stoppedBy = 'files'; break 2; }
        }
        if (!$moreAfterChunk) break;
    }

    if ($stoppedBy !== 'end') {
        $probe = $db->prepare($sql . '1');
        $probe->execute([$curSince, $curSince, $curAfter, $ex, $ex]);
        $hasMore = $probe->fetchColumn(0) !== false;
        $probe->closeCursor();
    }
    return ['rows' => $rowsOut, 'files' => $filesOut, 'bytes' => $bytesOut,
            'next' => $next, 'has_more' => $hasMore, 'stopped_by' => $stoppedBy];
}

function fedPeersList(PDO $db): array {
    $st = $db->query(
        "SELECT p.*, c.label AS client_label, c.key_id AS client_key_id, c.enabled AS client_enabled,
                c.last_used_at AS client_last_used_at, c.requests_count AS client_requests
         FROM fed_peers p LEFT JOIN api_clients c ON c.id = p.api_client_id
         ORDER BY p.name");
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        foreach (['id', 'api_client_id', 'pull_enabled', 'pull_files', 'rows_imported'] as $k) {
            if ($p[$k] !== null) $p[$k] = (int)$p[$k];
        }
        $p['client_enabled'] = $p['client_enabled'] !== null ? (int)$p['client_enabled'] : null;
        $p['has_bearer'] = trim((string)$p['bearer']) !== '';
        unset($p['bearer']);
        $rows[] = $p;
    }
    return $rows;
}

function fedPeerValidName(string $name): bool { return (bool)preg_match('/^[A-Za-z0-9 _.\-]{2,64}$/', $name); }

function fedPeerSave(PDO $db, ?int $id, array $data): array {
    $name = trim((string)($data['name'] ?? ''));
    $url = trim((string)($data['base_url'] ?? ''));
    if (!fedPeerValidName($name)) return ['error' => __('api.federation.peer_name_invalid')];
    if (!preg_match('#^https?://[^\s]+$#i', $url)) return ['error' => __('api.federation.base_url_invalid')];
    if (!preg_match('#^https://#i', $url)) {
        return ['error' => __('api.federation.base_url_not_https')];
    }
    $url = rtrim($url, '/');
    $bearer = trim((string)($data['bearer'] ?? ''));
    if ($bearer !== '' && $bearer !== 'CLEAR' && !preg_match('/^[a-f0-9]{16}\.[a-f0-9]{64}$/i', $bearer)) {
        return ['error' => __('api.federation.bearer_invalid')];
    }
    $pull = !empty($data['pull_enabled']) ? 1 : 0;
    $pullFiles = !empty($data['pull_files']) ? 1 : 0;
    try {
        if ($id === null) {
            $db->prepare("INSERT INTO fed_peers (name, base_url, bearer, pull_enabled, pull_files) VALUES (?, ?, ?, ?, ?)")
               ->execute([$name, $url, $bearer === 'CLEAR' ? '' : strtolower($bearer), $pull, $pullFiles]);
            return ['id' => (int)$db->lastInsertId()];
        }
        $st = $db->prepare("SELECT base_url FROM fed_peers WHERE id = ?");
        $st->execute([$id]);
        $was = $st->fetchColumn();
        if ($was === false) return ['error' => __('api.federation.peer_not_found'), 'code' => 404];
        $sets = "name = ?, base_url = ?, pull_enabled = ?, pull_files = ?" . ($was !== $url || !empty($data['from_start']) ? ", last_pull_cursor = ''" : '');
        $args = [$name, $url, $pull, $pullFiles];
        if ($bearer === 'CLEAR') { $sets .= ", bearer = ''"; }
        elseif ($bearer !== '') { $sets .= ", bearer = ?"; $args[] = strtolower($bearer); }
        $args[] = $id;
        $st = $db->prepare("UPDATE fed_peers SET $sets WHERE id = ?");
        $st->execute($args);
        return ['id' => $id];
    } catch (PDOException $e) {
        if ((int)$e->errorInfo[1] === 1062) return ['error' => __('api.federation.peer_name_taken')];
        throw $e;
    }
}

function fedPeerGrant(PDO $db, int $id): ?array {
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT name FROM fed_peers WHERE id = ? AND COALESCE(api_client_id, 0) = 0 FOR UPDATE");
        $st->execute([$id]);
        $name = $st->fetchColumn();
        $c = $name === false ? null : apiClientCreate($db, 'federation: ' . $name, 'federation');
        if ($c) $db->prepare("UPDATE fed_peers SET api_client_id = ? WHERE id = ?")->execute([(int)$c['id'], $id]);
        $db->commit();
        return $c;
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function fedPeerDelete(PDO $db, int $id): bool {
    $st = $db->prepare("SELECT name, api_client_id FROM fed_peers WHERE id = ?");
    $st->execute([$id]);
    $peer = $st->fetch(PDO::FETCH_ASSOC);
    if (!$peer) return false;
    $db->prepare("DELETE FROM fed_peers WHERE id = ?")->execute([$id]);
    if ((int)$peer['api_client_id'] > 0) $db->prepare("DELETE FROM api_clients WHERE id = ? AND scope = 'federation'")->execute([(int)$peer['api_client_id']]);
    fedReviewForget($db, $id, (string)$peer['name']);
    return true;
}

function fedReviewCounts(PDO $db): array {
    $out = ['pending' => 0, 'rejected' => 0, 'peers' => []];
    foreach ($db->query("SELECT peer_name, state, COUNT(*) c FROM fed_review GROUP BY peer_name, state")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $n = (int)$r['c'];
        $out[$r['state']] += $n;
        $out['peers'][(string)$r['peer_name']] = [$r['state'] => $n] + ($out['peers'][(string)$r['peer_name']] ?? ['pending' => 0, 'rejected' => 0]);
    }
    $out['bytes'] = (int)$db->query("SELECT DATA_LENGTH + INDEX_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fed_review'")->fetchColumn();
    return $out;
}

function fedReviewList(PDO $db, string $peer = '', string $state = 'pending', int $limit = 50, int $offset = 0): array {
    $limit = max(1, min(500, $limit));
    $offset = max(0, $offset);
    $where = ["state = ?"];
    $args = [$state === 'rejected' ? 'rejected' : 'pending'];
    if ($peer !== '') { $where[] = "peer_name = ?"; $args[] = $peer; }
    $sql = "SELECT id, info_hash, peer_name, name, total_size, files_count, piece_length, origin_at,
                   files_truncated, state, created_at
            FROM fed_review WHERE " . implode(' AND ', $where) . "
            ORDER BY id DESC LIMIT $limit OFFSET $offset";
    $st = $db->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        foreach (['id', 'total_size', 'files_count', 'piece_length', 'files_truncated'] as $k) {
            if ($r[$k] !== null) $r[$k] = (int)$r[$k];
        }
    }
    return $rows;
}

function fedReviewRows(PDO $db, array $ids, string $peer, int $after, int $limit): array {
    $st = $db->prepare("SELECT * FROM fed_review WHERE id > ? AND state = 'pending' AND " . ($ids ? 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : 'peer_name = ?')
        . " ORDER BY id LIMIT " . $limit);
    $st->execute(array_merge([$after], $ids ?: [$peer]));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function fedReviewAccept(PDO $db, array $cfg, array $ids = [], string $peer = '', float $seconds = 8.0): array {
    $tally = ['accepted' => 0, 'added' => 0, 'known' => 0, 'gone' => 0, 'full' => 0, 'files' => 0];
    $ids = array_values(array_filter(array_map('intval', $ids), fn($i) => $i > 0));
    $room = ($cfg['fed_import_new'] ?? '0') === '1' ? fedRoom($db, $cfg) : null;
    $until = microtime(true) + $seconds;
    $after = 0;
    $rows = [];
    if ($ids || $peer !== '') {
        do {
            $rows = fedReviewRows($db, $ids, $peer, $after, 200);
            if (!$rows) break;
            $after = (int)$rows[count($rows) - 1]['id'];
            foreach (fedAcceptRows($db, $cfg, $rows, $room) as $k => $n) $tally[$k] += $n;
        } while (microtime(true) < $until && !$tally['full']);
    }
    $left = $rows ? count(array_filter($ids, fn($i) => $i > $after)) : 0;
    if ($rows && !$ids) {
        $st = $db->prepare("SELECT COUNT(*) FROM fed_review WHERE id > ? AND state = 'pending' AND peer_name = ?");
        $st->execute([$after, $peer]);
        $left = (int)$st->fetchColumn();
    }
    return $tally + ['remaining' => $left + $tally['full']];
}

function fedRoom(PDO $db, array $cfg): int { return max(0, intdiv(indexMaxRows($cfg) * 9, 10) - indexTotalCached($db, 300)); }

function fedAcceptRows(PDO $db, array $cfg, array $rows, ?int &$room): array {
    $n = ['accepted' => 0, 'added' => 0, 'known' => 0, 'gone' => 0, 'full' => 0, 'files' => 0];
    $hashes = array_values(array_unique(array_column($rows, 'info_hash')));
    $in = implode(',', array_fill(0, count($hashes), '?'));
    $st = $db->prepare("SELECT info_hash, meta_status FROM index_hashes WHERE info_hash IN ($in)");
    $st->execute($hashes);
    $here = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $st = $db->prepare("SELECT info_hash FROM whitelist WHERE info_hash IN ($in) UNION SELECT info_hash FROM banned_hashes WHERE info_hash IN ($in)");
    $st->execute(array_merge($hashes, $hashes));
    $off = array_flip($st->fetchAll(PDO::FETCH_COLUMN));

    $take = $done = [];
    foreach ($rows as $r) {
        $h = (string)$r['info_hash'];
        $name = cleanTorrentName($r['name']);
        if (isset($off[$h]) || $name === null || (!isset($here[$h]) && $room === null)) $n['gone']++;
        elseif (isset($take[$h]) || in_array($here[$h] ?? '', ['done', 'fetching'], true)) $n['known']++;
        elseif (!isset($here[$h]) && $room < 1) { $n['full']++; continue; }
        else {
            $take[$h] = ['name' => $name] + $r;
            $n['accepted']++;
            if (!isset($here[$h])) { $n['added']++; $room--; }
        }
        $done[] = (int)$r['id'];
    }
    $keep = max(1, min(3650, (int)($cfg['fed_new_keep_days'] ?? 180) ?: 180));
    $db->beginTransaction();
    try {
        if ($take) {
            $args = [];
            foreach ($take as $h => $r) array_push($args, $h, $r['name'], $r['origin_at'], fedSource((int)$r['peer_id']), $r['total_size'], $r['files_count'], $r['piece_length']);
            $ours = "meta_status IN ('done', 'fetching')";
            $set = array_map(fn($c) => "$c = IF($ours, $c, VALUES($c))", ['name', 'total_size', 'files_count', 'piece_length', 'meta_source', 'meta_fetched_at', 'meta_origin_at', 'grace_until']);
            $db->prepare("INSERT INTO index_hashes (info_hash, name, first_seen, last_seen, seen_count, grace_until, protected_until, meta_status, meta_fetched_at, meta_origin_at,
                                                    meta_source, total_size, files_count, piece_length)
                          VALUES " . implode(',', array_fill(0, count($take), "(?, ?, NOW(), NOW(), 1, NULL, NOW() + INTERVAL $keep DAY, 'done', NOW(), COALESCE(?, NOW()), ?, ?, ?, ?)"))
                        . " ON DUPLICATE KEY UPDATE " . implode(', ', $set)
                        . ", meta_error = IF($ours, meta_error, NULL), meta_claim = IF($ours, meta_claim, NULL), meta_priority = -1, meta_status = IF($ours, meta_status, 'done')")->execute($args);
            indexDeleteFilesFor($db, array_keys(array_filter($take, fn($r) => (string)$r['files_json'] !== '')));
            $part = [];
            $put = static function () use ($db, &$part, &$n): void {
                if ($part) $db->prepare("INSERT INTO index_files (info_hash, path, size) VALUES " . implode(',', array_fill(0, count($part), '(?, ?, ?)')))->execute(array_merge(...$part));
                $n['files'] += count($part);
                $part = [];
            };
            foreach ($take as $h => $r) {
                foreach ((array)json_decode((string)$r['files_json'], true) as $f) {
                    if (!is_array($f) || count($f) < 2) continue;
                    $part[] = [$h, mb_substr(withoutHiddenMarks((string)$f[0]), 0, 1000), max(0, (int)$f[1])];
                    if (count($part) === 500) $put();
                }
            }
            $put();
        }
        if ($done) $db->prepare("DELETE FROM fed_review WHERE id IN (" . implode(',', array_fill(0, count($done), '?')) . ")")->execute($done);
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    indexCatalogSync($db, array_keys($take));
    return $n;
}

function fedReviewMark(PDO $db, bool $reject, array $ids = [], string $peer = ''): int {
    $ids = array_values(array_filter(array_map('intval', $ids), fn($i) => $i > 0));
    if (!$ids && $peer === '') return 0;
    $set = $reject ? "state = 'rejected', decided_at = NOW(), files_truncated = IF(files_json IS NULL, files_truncated, 2), files_json = NULL" : "state = 'pending', decided_at = NULL";
    $n = 0;
    foreach ($ids ? array_chunk($ids, 500) : [[]] as $part) {
        $st = $db->prepare("UPDATE fed_review SET $set WHERE state = '" . ($reject ? 'pending' : 'rejected') . "' AND "
            . ($part ? 'id IN (' . implode(',', array_fill(0, count($part), '?')) . ')' : 'peer_name = ?') . ' LIMIT 2000');
        do {
            $st->execute($part ?: [$peer]);
            $n += $k = $st->rowCount();
        } while ($k === 2000);
    }
    return $n;
}

function fedReviewForget(PDO $db, int $peerId, string $name): void {
    $st = $db->prepare("DELETE FROM fed_review WHERE peer_id = ? OR peer_name = ? LIMIT 2000");
    do { $st->execute([$peerId, $name]); } while ($st->rowCount() === 2000);
}

function fedReviewPrune(PDO $db, array $cfg): int {
    return (int)$db->exec("DELETE FROM fed_review WHERE state = 'rejected' AND decided_at < NOW() - INTERVAL " . max(1, min(3650, (int)($cfg['fed_review_keep_days'] ?? 180) ?: 180)) . " DAY LIMIT 2000");
}

function fedPurgeStep(PDO $db, array $cfg, int $peerId, string $after = '', float $seconds = 5.0): array {
    $done = 0;
    $until = microtime(true) + $seconds;
    $read = $db->prepare("SELECT info_hash, meta_source FROM index_hashes WHERE info_hash > ? ORDER BY info_hash LIMIT 20000");
    do {
        $read->execute([$after]);
        $rows = $read->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!$rows) return ['done' => $done, 'next' => null, 'pct' => 100];
        $after = (string)array_key_last($rows);
        foreach (array_chunk(array_keys($rows, fedSource($peerId), true), 500) as $hashes) {
            $in = implode(',', array_fill(0, count($hashes), '?'));
            $db->beginTransaction();
            try {
                indexDeleteFilesFor($db, $hashes);
                $st = $db->prepare(
                    "UPDATE index_hashes
                        SET name = NULL, total_size = NULL, files_count = NULL, piece_length = NULL,
                            meta_status = 'none', meta_source = NULL, meta_fetched_at = NULL,
                            meta_origin_at = NULL, meta_error = NULL, meta_claim = NULL,
                            meta_priority = -1, meta_requested_at = NULL, meta_claimed_at = NULL,
                            protected_until = NULL, grace_until = NOW() + INTERVAL " . indexGraceDays($cfg) . " DAY
                      WHERE info_hash IN ($in)");
                $st->execute($hashes);
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
            $done += $st->rowCount();
            indexCatalogForget($db, $hashes);
        }
    } while (microtime(true) < $until);
    return ['done' => $done, 'next' => $after, 'pct' => indexKeyPct($after)];
}

function fedPurgeEnd(PDO $db, int $peerId, string $name): void {
    fedReviewForget($db, $peerId, $name);
    $db->prepare("UPDATE fed_peers SET last_pull_cursor = '', rows_imported = 0 WHERE id = ?")->execute([$peerId]);
}
