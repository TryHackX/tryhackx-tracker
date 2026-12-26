<?php
require_once __DIR__ . '/accesslist.php';
require_once __DIR__ . '/blocks.php';
require_once __DIR__ . '/magnet.php';

const WL_SCRAPE_TTL            = 60;
const WL_META_AUTO_SOURCES     = ['api', 'forum', 'admin'];
const WL_SQL_IN_CHUNK          = 5000;

function whitelistFormOpen(PDO $db, array $cfg): bool {
    if ((trackerMode($cfg) !== 'whitelist' && !scheduleEnabled($cfg)) || ($cfg['whitelist_public_enabled'] ?? '1') !== '1' || !userCan($db, $cfg, 'whitelist.view')) return false;
    if (($cfg['whitelist_submit_mode'] ?? 'public') === 'users' && usersEnabled($cfg)) return currentUser($db) !== null && userCan($db, $cfg, 'whitelist.add');
    return captchaConfigured($cfg);
}

function isHashWhitelisted(PDO $db, string $hash): ?array {
    $st = $db->prepare("SELECT id, info_hash, name, source, banned, created_at FROM whitelist WHERE info_hash = ? LIMIT 1");
    $st->execute([strtolower($hash)]);
    $r = $st->fetch();
    return $r ?: null;
}

const WL_SERVED_STATES = ['live', 'probing'];

function whitelistStateOf(array $row): string {
    if ((int)$row['banned'] === 1) return 'banned';
    return ['pending' => 'review', 'rejected' => 'rejected'][$row['review_status']] ?? ['failed' => 'failed', 'probing' => 'probing'][$row['probe_status']] ?? 'live';
}

function whitelistRowState(PDO $db, string $hash): ?string {
    $st = $db->prepare("SELECT banned, review_status, probe_status FROM whitelist WHERE info_hash = ?");
    $st->execute([strtolower($hash)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ? whitelistStateOf($row) : null;
}

function whitelistAddHashes(PDO $db, array $cfg, array $items, array $ctx): array {
    $source = in_array($ctx['source'] ?? '', ['web', 'api', 'admin', 'forum'], true) ? $ctx['source'] : 'web';
    $ip = (string)($ctx['ip'] ?? '');
    $bucket = $ip !== '' ? ipBucket($ip) : '';
    $apiClientId = isset($ctx['api_client_id']) ? (int)$ctx['api_client_id'] : null;
    $ref = isset($ctx['ref']) && is_array($ctx['ref']) ? json_encode($ctx['ref'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null;
    if ($ref !== null && strlen($ref) > 512) $ref = mb_strcut($ref, 0, 512);
    $autoMeta = $ctx['auto_meta'] ?? in_array($source, WL_META_AUTO_SOURCES, true);
    $submitterId = isset($ctx['submitter_id']) && (int)$ctx['submitter_id'] > 0 ? (int)$ctx['submitter_id'] : null;
    $submitterPublic = ($submitterId !== null && !empty($ctx['submitter_public'])) ? 1 : 0;
    $review = ($ctx['review'] ?? '') === 'pending' ? 'pending' : 'none';

    $results = []; $summary = ['added' => 0, 'exists' => 0, 'banned' => 0, 'invalid' => 0];
    $valid = [];
    foreach ($items as $i => $it) {
        if (empty($it['hash'])) {
            $results[$i] = ['index' => $i, 'input' => $it['input'] ?? '', 'hash' => null, 'status' => 'invalid', 'error' => $it['error'] ?? 'invalid'];
            $summary['invalid']++;
        } else {
            $valid[$i] = $it;
        }
    }
    $addedHashes = [];
    if ($valid) {
        $hashes = array_values(array_unique(array_map(fn($it) => $it['hash'], $valid)));
        $banned = []; $existing = [];
        foreach (array_chunk($hashes, WL_SQL_IN_CHUNK) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT info_hash FROM banned_hashes WHERE info_hash IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $h) $banned[$h] = true;
            $st = $db->prepare("SELECT info_hash, banned, review_status, probe_status FROM whitelist WHERE info_hash IN ($ph)");
            $st->execute($chunk);
            foreach ($st->fetchAll() as $row) {
                $state = whitelistStateOf($row);
                $existing[$row['info_hash']] = $state === 'review' ? 'waiting' : (in_array($state, WL_SERVED_STATES, true) ? 'exists' : $state);
            }
        }

        $ins = $db->prepare("INSERT IGNORE INTO whitelist (info_hash, name, magnet_link, source, source_ref, api_client_id, ip, ip_bucket, meta_status, meta_requested_at, submitter_id, submitter_public, review_status)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $again = $db->prepare("UPDATE whitelist SET name = COALESCE(?, name), magnet_link = COALESCE(?, magnet_link), source = ?, source_ref = ?, api_client_id = ?,
                                      ip = ?, ip_bucket = ?, submitter_id = ?, submitter_public = ?, review_status = ?, probe_status = 'none', probe_error = NULL,
                                      meta_status = IF(meta_status = 'done', 'done', ?), meta_requested_at = ?, created_at = NOW()
                                WHERE info_hash = ? AND probe_status = 'failed'");
        $storedMagnet = static function (array $it) use ($source, $cfg): ?string {
            $m = $it['magnet'] ?? null;
            if (!is_string($m) || $m === '') return null;
            return $source === 'admin' ? $m : buildMagnet((string)$it['hash'], $it['name'] ?? null, $cfg);
        };
        foreach ($valid as $i => $it) {
            $h = $it['hash'];
            $state = isset($banned[$h]) ? 'banned' : ($existing[$h] ?? null);
            $queue = [$autoMeta ? 'pending' : 'none', $autoMeta ? date('Y-m-d H:i:s') : null];
            if ($state === null) {
                $ins->execute([$h, $it['name'] ?? null, $storedMagnet($it), $source, $ref, $apiClientId, $ip, $bucket, ...$queue,
                               $submitterId, $submitterPublic, $review]);
                $state = $ins->rowCount() > 0 ? 'added' : 'exists';
            } elseif ($state === 'failed') {
                $again->execute([$it['name'] ?? null, $storedMagnet($it), $source, $ref, $apiClientId, $ip, $bucket, $submitterId, $submitterPublic, $review, ...$queue, $h]);
                $state = $again->rowCount() > 0 ? 'added' : 'exists';
            }
            $results[$i] = ['index' => $i, 'input' => $it['input'], 'hash' => $h, 'status' => $state, 'error' => $state === 'banned' ? __('api.wl.hash_banned') : null];
            $summary[['waiting' => 'exists', 'rejected' => 'invalid'][$state] ?? $state]++;
            if ($state === 'added') {
                $addedHashes[] = $h;
                $existing[$h] = 'exists';
            }
        }
    }
    ksort($results);
    if ($addedHashes) whitelistTakeOver($db, $cfg, $addedHashes);
    $file = ['ok' => true, 'mode' => 'skipped', 'error' => null];
    $reload = null;
    $wlLive = trackerMode($cfg) === 'whitelist';
    $serveNow = $review === 'pending' ? [] : $addedHashes;
    if ($serveNow && ($wlLive || scheduleEnabled($cfg))) {
        $file = whitelistAppendHashes($db, $cfg, $serveNow);
        if ($wlLive) {
            whitelistMarkDirty(false);
            $reload = whitelistMaybeReload($cfg);
        }
    }
    if ($addedHashes && empty($ctx['quiet'])) {
        shoutSystemWhitelistAdded($db, $cfg, count($addedHashes), $submitterPublic === 1 ? $submitterId : null);
    }
    return [
        'results' => array_values($results),
        'summary' => $summary,
        'added_hashes' => $addedHashes,
        'file' => $file,
        'reload' => $reload,
        'active_in_seconds' => !$wlLive || !empty($reload['ok']) ? 0 : ($reload === null && whitelistReloadsItself($cfg) ? whitelistSecondsToNextReload($cfg) : null),
    ];
}

function whitelistTakeOver(PDO $db, array $cfg, array $hashes): void {
    require_once __DIR__ . '/content.php';
    require_once __DIR__ . '/reputation.php';
    try {
        whitelistAdoptFromIndex($db, $cfg, $hashes);
        contentMoveToWhitelist($db, $cfg, $hashes);
    } catch (\Throwable $e) {
        error_log('[whitelist] taking over from the index: ' . $e->getMessage());
    }
}

function whitelistAdoptFromIndex(PDO $db, array $cfg, array $hashes): void {
    foreach (array_chunk(array_values($hashes), 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $db->prepare("INSERT INTO whitelist_files (whitelist_id, path, size)
                      SELECT w.id, f.path, f.size FROM whitelist w JOIN index_hashes i ON i.info_hash = w.info_hash AND i.meta_status = 'done'
                        JOIN index_files f ON f.info_hash = w.info_hash
                       WHERE w.info_hash IN ($in) AND NOT EXISTS (SELECT 1 FROM whitelist_files x WHERE x.whitelist_id = w.id) ORDER BY f.id")->execute($chunk);
        $db->prepare("UPDATE whitelist w JOIN index_hashes i ON i.info_hash = w.info_hash
                         SET w.name = IF(COALESCE(w.name, '') = '' OR (i.meta_status = 'done' AND i.name <> ''), COALESCE(i.name, w.name), w.name),
                             w.total_size = COALESCE(w.total_size, i.total_size), w.files_count = COALESCE(w.files_count, i.files_count),
                             w.piece_length = COALESCE(w.piece_length, i.piece_length)
                       WHERE w.info_hash IN ($in) AND w.meta_status <> 'done'")->execute($chunk);
        $db->prepare("UPDATE whitelist w JOIN index_hashes i ON i.info_hash = w.info_hash AND i.meta_status = 'done'
                         SET w.meta_status = 'done', w.meta_fetched_at = i.meta_fetched_at, w.meta_requested_at = NULL, w.meta_error = NULL, w.meta_claim = NULL
                       WHERE w.info_hash IN ($in) AND w.meta_status <> 'done' AND EXISTS (SELECT 1 FROM whitelist_files x WHERE x.whitelist_id = w.id)")->execute($chunk);
        $db->prepare("UPDATE whitelist SET meta_status = 'pending', meta_priority = -1, meta_requested_at = NOW()
                       WHERE info_hash IN ($in) AND meta_status = 'none' AND COALESCE(name, '') = ''")->execute($chunk);
        $rated = $db->prepare("SELECT DISTINCT info_hash FROM hash_votes WHERE info_hash IN ($in)");
        $rated->execute($chunk);
        foreach ($rated->fetchAll(PDO::FETCH_COLUMN) as $h) repRecount($db, (string)$h, $cfg);
    }
}

function whitelistNamelessTick(PDO $db, array $cfg, int $limit = 200): int {
    require_once __DIR__ . '/reputation.php';
    $hashes = $db->query("SELECT info_hash FROM whitelist WHERE meta_status = 'none' AND COALESCE(name, '') = '' AND banned = 0 LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
    if ($hashes) whitelistAdoptFromIndex($db, $cfg, $hashes);
    return count($hashes);
}

function whitelistGiveBack(PDO $db, array $cfg, array $ids): void {
    require_once __DIR__ . '/index.php';
    if (trackerMode($cfg) === 'whitelist' || !indexEnabled($cfg)) return;
    foreach (array_chunk(array_values($ids), 500) as $chunk) {
        $st = $db->prepare("SELECT w.info_hash FROM whitelist w LEFT JOIN banned_hashes b ON b.info_hash = w.info_hash
                             WHERE w.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") AND b.info_hash IS NULL AND " . WL_SERVED_SQL . "
                               AND w.meta_status = 'done' AND w.scrape_seeders >= " . max(1, indexMinSeeders($cfg)));
        $st->execute($chunk);
        $hashes = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$hashes) continue;
        $in = implode(',', array_fill(0, count($hashes), '?'));
        $db->prepare("INSERT INTO index_hashes (info_hash, name, first_seen, last_seen, last_seeders, last_leechers, last_completed, peak_seeders, meta_status,
                                                meta_fetched_at, protected_until, total_size, files_count, piece_length, votes_up, votes_down, votes_count, score_x100)
                      SELECT info_hash, name, created_at, NOW(), scrape_seeders, COALESCE(scrape_leechers, 0), COALESCE(scrape_completed, 0), scrape_seeders, 'done',
                             meta_fetched_at, NOW() + INTERVAL " . indexProtectDays($cfg) . " DAY, total_size, files_count, piece_length, votes_up, votes_down, votes_count, score_x100
                        FROM whitelist WHERE info_hash IN ($in)
                      ON DUPLICATE KEY UPDATE name = COALESCE(VALUES(name), index_hashes.name), total_size = VALUES(total_size), files_count = VALUES(files_count),
                             piece_length = VALUES(piece_length), meta_fetched_at = VALUES(meta_fetched_at), protected_until = VALUES(protected_until), meta_status = 'done'")->execute($hashes);
        $db->prepare("INSERT INTO index_files (info_hash, path, size)
                      SELECT w.info_hash, f.path, f.size FROM whitelist w JOIN whitelist_files f ON f.whitelist_id = w.id
                       WHERE w.info_hash IN ($in) AND NOT EXISTS (SELECT 1 FROM index_files x WHERE x.info_hash = w.info_hash) ORDER BY f.id")->execute($hashes);
        indexCatalogSync($db, $hashes);
    }
}

function whitelistRemove(PDO $db, array $cfg, array $ids): int {
    $n = whitelistDeleteRows($db, $ids);
    if ($n > 0) whitelistRewrite($db, $cfg);
    return $n;
}

function whitelistDeleteRows(PDO $db, array $ids): int {
    require_once __DIR__ . '/content.php';
    $cfg = getSettings($db);
    $n = 0;
    foreach (array_chunk(array_values(array_filter(array_map('intval', $ids), fn($v) => $v > 0)), 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        whitelistGiveBack($db, $cfg, $chunk);
        contentMoveToIndex($db, $chunk, $cfg);
        $db->prepare("DELETE FROM whitelist_files WHERE whitelist_id IN ($ph)")->execute($chunk);
        $db->prepare("DELETE f FROM forum_descs f JOIN whitelist w ON w.info_hash = f.info_hash WHERE w.id IN ($ph)")->execute($chunk);
        $st = $db->prepare("DELETE FROM whitelist WHERE id IN ($ph)");
        $st->execute($chunk);
        $n += $st->rowCount();
    }
    return $n;
}

function whitelistRewrite(PDO $db, array $cfg): void {
    if (trackerMode($cfg) !== 'whitelist') return;
    whitelistRegenerate($db, $cfg);
    whitelistMarkDirty(true);
    whitelistMaybeReload($cfg);
}

function whitelistRequestMeta(PDO $db, array $ids, int $priority = 5, bool $refresh = false): int {
    $ids = array_values(array_filter(array_map('intval', $ids), fn($v) => $v > 0));
    if (!$ids) return 0;
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $cond = $refresh ? "meta_status NOT IN ('pending','fetching')" : "meta_status IN ('none','failed')";
    $st = $db->prepare("UPDATE whitelist SET meta_status = 'pending', meta_priority = ?, meta_requested_at = NOW(), meta_error = NULL WHERE id IN ($ph) AND $cond");
    $st->execute(array_merge([$priority], $ids));
    return $st->rowCount();
}

function scrapeOpenTracker(PDO $db, array $cfg, array $row, bool $force = false): ?array {
    $hash = strtolower((string)($row['info_hash'] ?? ''));
    if (!isValidInfoHash($hash)) return null;
    if (!$force && !empty($row['scraped_at']) && (time() - strtotime($row['scraped_at'])) < WL_SCRAPE_TTL) {
        return ['seeders' => (int)$row['scrape_seeders'], 'leechers' => (int)$row['scrape_leechers'], 'completed' => (int)$row['scrape_completed'], 'scraped_at' => $row['scraped_at'], 'cached' => true];
    }
    $base = trim((string)($cfg['whitelist_scrape_url'] ?? ''));
    if ($base === '' || !preg_match('#^https?://#i', $base)) return null;
    $body = whitelistHttpGet($base . (str_contains($base, '?') ? '&' : '?') . 'info_hash=' . rawurlencode(hex2bin($hash)), 2);
    $files = $body !== null ? parseScrapeReply($body) : null;
    if ($files === null) return null;
    $res = ($files[$hash] ?? ['seeders' => 0, 'leechers' => 0, 'completed' => 0]) + ['scraped_at' => date('Y-m-d H:i:s'), 'cached' => false];
    if (!empty($row['id'])) whitelistSwarmStore($db, (int)$row['id'], $res);
    return $res;
}

function whitelistSwarmStore(PDO $db, int $id, array $n): void {
    $empty = $n['seeders'] + $n['leechers'] === 0 ? 1 : 0;
    $db->prepare("UPDATE whitelist SET scrape_seeders = ?, scrape_leechers = ?, scrape_completed = ?, scraped_at = NOW(),
                         empty_since = IF(? = 1, COALESCE(empty_since, NOW()), NULL), dead_since = IF(? = 1, dead_since, NULL) WHERE id = ?")
       ->execute([$n['seeders'], $n['leechers'], $n['completed'], $empty, $empty, $id]);
}

const WL_SCRAPE_BATCH         = 50;
const WL_SCRAPE_BULK_MAX_ROWS = 2000;
const WL_SCRAPE_BULK_BUDGET   = 20.0;
const WL_SCRAPE_STALE_AFTER   = 600;

function bdecode(string $s, int &$pos = 0, int $depth = 0) {
    $len = strlen($s);
    if ($depth > 32 || $pos >= $len) return null;
    $c = $s[$pos];
    if ($c === 'i') {
        $end = strpos($s, 'e', $pos + 1);
        if ($end === false) return null;
        $num = substr($s, $pos + 1, $end - $pos - 1);
        if (!preg_match('/^-?\d+$/', $num)) return null;
        $pos = $end + 1;
        return (int)$num;
    }
    if ($c === 'l' || $c === 'd') {
        $isDict = ($c === 'd');
        $pos++;
        $out = [];
        while (true) {
            if ($pos >= $len) return null;
            if ($s[$pos] === 'e') { $pos++; return $out; }
            if ($isDict) {
                $k = bdecode($s, $pos, $depth + 1);
                if (!is_string($k)) return null;
                $v = bdecode($s, $pos, $depth + 1);
                if ($v === null) return null;
                $out[$k] = $v;
            } else {
                $v = bdecode($s, $pos, $depth + 1);
                if ($v === null) return null;
                $out[] = $v;
            }
        }
    }
    if (ctype_digit($c)) {
        $colon = strpos($s, ':', $pos);
        if ($colon === false) return null;
        $n = substr($s, $pos, $colon - $pos);
        if (!ctype_digit($n) || strlen($n) > 12) return null;
        $n = (int)$n;
        if ($colon + 1 + $n > $len) return null;
        $pos = $colon + 1 + $n;
        return substr($s, $colon + 1, $n);
    }
    return null;
}

function parseScrapeReply(string $body): ?array {
    $pos = 0;
    $dec = bdecode($body, $pos);
    if (!is_array($dec) || !array_key_exists('files', $dec) || !is_array($dec['files'])) return null;
    $out = [];
    foreach ($dec['files'] as $key => $stats) {
        $key = (string)$key;
        if (strlen($key) !== 20 || !is_array($stats)) continue;
        $out[bin2hex($key)] = [
            'seeders'   => max(0, (int)($stats['complete'] ?? 0)),
            'leechers'  => max(0, (int)($stats['incomplete'] ?? 0)),
            'completed' => max(0, (int)($stats['downloaded'] ?? 0)),
        ];
    }
    return $out;
}

function whitelistHttpGet(string $url, int $timeout = 4): ?string {
    $body = null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(2, $timeout), CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => TRACKER_AGENT . ' scrape']);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false || $code !== 200) $body = null;
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false || $body === '') $body = null;
    }
    return is_string($body) ? $body : null;
}

function scrapeOpenTrackerMany(PDO $db, array $cfg, array $rows, float $budget = WL_SCRAPE_BULK_BUDGET): array {
    $out = ['scraped' => 0, 'requests' => 0, 'failed' => 0, 'processed' => 0, 'truncated' => false, 'last_id' => null, 'error' => null];
    $base = trim((string)($cfg['whitelist_scrape_url'] ?? ''));
    if ($base === '' || !preg_match('#^https?://#i', $base)) { $out['error'] = __('api.wl.scrape_url_missing'); return $out; }
    $items = [];
    foreach ($rows as $r) {
        $h = strtolower((string)($r['info_hash'] ?? ''));
        $id = (int)($r['id'] ?? 0);
        if ($id < 1 || !isValidInfoHash($h)) continue;
        $items[] = ['id' => $id, 'hash' => $h];
    }
    if (!$items) return $out;
    $deadline = microtime(true) + max(1.0, $budget);
    $sep = str_contains($base, '?') ? '&' : '?';
    $batches = array_chunk($items, WL_SCRAPE_BATCH);
    foreach ($batches as $i => $batch) {
        if (microtime(true) >= $deadline) { $out['truncated'] = true; break; }
        $qs = [];
        foreach ($batch as $it) $qs[] = 'info_hash=' . rawurlencode(hex2bin($it['hash']));
        $out['requests']++;
        $out['processed'] += count($batch);
        $out['last_id'] = $batch[count($batch) - 1]['id'];
        $body = whitelistHttpGet($base . $sep . implode('&', $qs), 4);
        $files = $body !== null ? parseScrapeReply($body) : null;
        if ($files === null) {
            $out['failed']++;
            if ($out['scraped'] === 0 && $out['failed'] >= 2) { $out['error'] = __('api.wl.tracker_no_answer'); break; }
            continue;
        }
        $db->beginTransaction();
        try {
            foreach ($batch as $it) {
                whitelistSwarmStore($db, $it['id'], $files[$it['hash']] ?? ['seeders' => 0, 'leechers' => 0, 'completed' => 0]);
                $out['scraped']++;
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
    if ($out['error'] === null && $out['requests'] > 0 && $out['scraped'] === 0 && $out['failed'] === $out['requests']) $out['error'] = __('api.wl.tracker_no_answer');
    return $out;
}

const WHITELIST_META_SCOPES = ['missing' => "meta_status = 'none'", 'failed' => "meta_status = 'failed'", 'missing_failed' => "meta_status IN ('none','failed')",
                               'all' => "meta_status NOT IN ('pending','fetching')"];

function whitelistQueueMetaByScope(PDO $db, string $scope): int {
    $st = $db->prepare("UPDATE whitelist SET meta_status = 'pending', meta_priority = 0, meta_requested_at = NOW(), meta_error = NULL, meta_claim = NULL WHERE banned = 0 AND " . WHITELIST_META_SCOPES[$scope]);
    $st->execute();
    return $st->rowCount();
}

function whitelistQueueMetaByDate(PDO $db, string $from, string $to): int {
    $st = $db->prepare("UPDATE whitelist SET meta_status = 'pending', meta_priority = 0, meta_requested_at = NOW(), meta_error = NULL, meta_claim = NULL
                        WHERE banned = 0 AND meta_status IN ('none','failed') AND created_at >= ? AND created_at <= ?");
    $st->execute([$from, $to]);
    return $st->rowCount();
}

function whitelistMetaCancel(PDO $db): array {
    $restore = $db->prepare("UPDATE whitelist SET meta_status = 'done', meta_requested_at = NULL, meta_priority = 0
                             WHERE meta_status = 'pending' AND name IS NOT NULL AND total_size IS NOT NULL");
    $restore->execute();
    $restored = $restore->rowCount();
    $st = $db->prepare("UPDATE whitelist SET meta_status = 'none', meta_requested_at = NULL, meta_priority = 0 WHERE meta_status = 'pending'");
    $st->execute();
    return ['cancelled' => $restored + $st->rowCount(), 'restored' => $restored];
}

function whitelistMetaRetry(PDO $db, array $cfg): int {
    $db->exec("UPDATE whitelist SET meta_status = 'done' WHERE meta_status = 'failed' AND meta_fetched_at >= NOW() - INTERVAL 1 DAY AND name IS NOT NULL AND total_size IS NOT NULL");
    $days = max(0, min(90, (int)($cfg['wl_meta_retry_days'] ?? 14)));
    if ($days === 0) return 0;
    return (int)$db->exec("UPDATE whitelist SET meta_status = 'pending', meta_priority = -1, meta_requested_at = NOW(), meta_error = NULL, meta_claim = NULL
                           WHERE meta_status = 'failed' AND total_size IS NULL AND banned = 0 AND review_status <> 'rejected' AND probe_status NOT IN ('probing', 'failed')
                             AND created_at > NOW() - INTERVAL $days DAY
                             AND COALESCE(meta_fetched_at, created_at) < NOW() - INTERVAL GREATEST(300, TIMESTAMPDIFF(SECOND, created_at, NOW()) DIV 4) SECOND LIMIT 500");
}

function whitelistMetaRestore(PDO $db): int {
    $st = $db->prepare("UPDATE whitelist SET meta_status = 'done', meta_requested_at = NULL, meta_priority = 0, meta_error = NULL
                        WHERE meta_status IN ('none', 'pending', 'failed') AND name IS NOT NULL AND total_size IS NOT NULL");
    $st->execute();
    return $st->rowCount();
}

function whitelistWorkerHeartbeat(array $cfg): array {
    $candidates = [(string)($cfg['worker_heartbeat_file'] ?? ''), '/home/tracker/metadata_worker/heartbeat'];
    foreach ($candidates as $f) {
        if ($f === '' || !is_file($f)) continue;
        $m = @filemtime($f);
        if (!$m) continue;
        $info = null;
        $raw = @file_get_contents($f, false, null, 0, 4096);
        if (is_string($raw) && $raw !== '') {
            $d = json_decode(trim($raw), true);
            if (is_array($d)) $info = $d;
        }
        return ['age' => max(0, time() - $m), 'info' => $info, 'file' => $f];
    }
    return ['age' => null, 'info' => null, 'file' => null];
}

function whitelistWorkerHeartbeatAge(array $cfg): ?int {
    return whitelistWorkerHeartbeat($cfg)['age'];
}

function whitelistStatus(PDO $db, array $cfg): array {
    $mode = trackerMode($cfg);
    $path = whitelistPath($cfg);
    $state = whitelistStateRead();
    $perm = listFileCheck($path, true);
    $file = ['exists' => false, 'size' => 0, 'mtime' => null, 'readable' => false, 'lines_estimate' => (int)$state['count']];
    if ($path !== '' && is_file($path)) {
        $file['exists'] = true; $file['size'] = (int)@filesize($path); $file['mtime'] = @filemtime($path) ?: null; $file['readable'] = is_readable($path);
        $file['lines_estimate'] = (int)floor($file['size'] / 41);
    }
    $counts = ['active' => 0, 'banned_rows' => 0, 'banned_hashes' => 0, 'pending_meta' => 0, 'fetching_meta' => 0];
    try {
        $counts['active'] = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE " . WL_SERVED_SQL)->fetchColumn();
        $counts['banned_rows'] = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE banned = 1")->fetchColumn();
        $counts['banned_hashes'] = (int)$db->query("SELECT COUNT(*) FROM banned_hashes")->fetchColumn();
        $counts['pending_meta'] = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE meta_status = 'pending'")->fetchColumn();
        $counts['fetching_meta'] = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE meta_status = 'fetching'")->fetchColumn();
        $countsFailed = false;
    } catch (\Throwable $e) {
        error_log('[whitelist] the status counts failed: ' . $e->getMessage());
        $countsFailed = true;
    }
    $workerHb = whitelistWorkerHeartbeat($cfg);
    $hb = $workerHb['age'];
    $warnings = [];
    if ($countsFailed) $warnings[] = ['level' => 'warn', 'text' => __('api.wl.warn_counts_failed')];
    if ($mode === 'whitelist') {
        if (!$perm['ok']) $warnings[] = ['level' => 'danger', 'code' => 'file_problem', 'text' => __('api.wl.warn_file_problem', ['errors' => implode(' ', $perm['errors'])])];
        elseif (!$file['exists'] || $file['size'] === 0) $warnings[] = ['level' => 'danger', 'text' => __('api.wl.warn_file_empty')];
        if (!empty($state['last_error'])) $warnings[] = ['level' => 'danger', 'text' => __('api.wl.warn_last_write_failed', ['error' => $state['last_error']])];
        if (!empty($state['regen_needed'])) $warnings[] = ['level' => 'warn', 'text' => __('api.wl.warn_regen_pending')];
        $min = max(10, (int)($cfg['whitelist_reload_min_interval'] ?? 45));
        if (!empty($state['pending_reload']) && $state['dirty_since'] && (time() - (int)$state['dirty_since']) > 2 * $min) {
            $warnings[] = ['level' => 'warn', 'text' => __('api.wl.warn_reload_pending', ['age' => formatUptime(time() - (int)$state['dirty_since'])])];
        }
        if ((int)$state['fail_count'] >= 2) $warnings[] = ['level' => 'danger', 'text' => __('api.wl.warn_reloads_failed', ['n' => (int)$state['fail_count'], 'output' => ($state['last_reload_output'] ?: __('api.common.unknown_error'))])];
        if ($counts['pending_meta'] > 0 && ($hb === null || $hb > 300)) $warnings[] = ['level' => 'warn', 'about' => 'names', 'text' => __('api.wl.warn_meta_heartbeat', ['age' => ($hb === null ? __('api.wl.hb_missing') : __('api.wl.hb_old', ['age' => formatUptime($hb)])), 'n' => $counts['pending_meta']])];
        $asked = trim((string)($cfg['meta_worker_concurrency'] ?? ''));
        $wi = $workerHb['info'];
        if ($asked !== '' && is_array($wi) && isset($wi['concurrency'])) {
            $running = (int)$wi['concurrency'];
            if ($running !== (int)$asked) {
                $warnings[] = ['level' => 'warn', 'about' => 'names', 'text' => (isset($wi['concurrency_max']) && (int)$asked > (int)$wi['concurrency_max']
                        ? __('api.wl.warn_meta_concurrency_max', ['running' => $running, 'asked' => (int)$asked, 'max' => (int)$wi['concurrency_max']])
                        : __('api.wl.warn_meta_concurrency', ['running' => $running, 'asked' => (int)$asked]))];
            }
        }
        $wantOrder = strtolower(trim((string)($cfg['meta_order_mode'] ?? 'oldest')));
        if (is_array($wi) && $wantOrder !== '' && $wantOrder !== 'oldest') {
            $runOrder = isset($wi['order']) ? strtolower((string)$wi['order']) : null;
            if ($runOrder === null) {
                $warnings[] = ['level' => 'warn', 'about' => 'names', 'text' => __('api.wl.warn_meta_order_unsupported', ['want' => htmlspecialchars($wantOrder, ENT_QUOTES)])];
            } elseif ($runOrder !== $wantOrder) {
                $warnings[] = ['level' => 'warn', 'about' => 'names', 'text' => __('api.wl.warn_meta_order_mismatch', ['run' => htmlspecialchars($runOrder, ENT_QUOTES), 'want' => htmlspecialchars($wantOrder, ENT_QUOTES)])];
            }
        }
    }
    $schedule = null;
    $schedule = scheduleStatus($cfg);
    if ($schedule['enabled']) {
        if (!$schedule['valid']) $warnings[] = ['level' => 'danger', 'text' => __('api.wl.warn_schedule_invalid')];
        elseif ($schedule['desired'] !== null && $schedule['desired'] !== $mode) {
            if ($schedule['last_result'] === 'failed') {
                $warnings[] = ['level' => 'danger', 'text' => __('api.wl.warn_schedule_switch_failed', ['desired' => strtoupper($schedule['desired']), 'mode' => strtoupper($mode), 'error' => ($schedule['last_error'] ?: __('api.common.unknown_error'))])];
            } elseif ((time() - (int)$schedule['last_check_at']) > 180) {
                $warnings[] = ['level' => 'warn', 'text' => __('api.wl.warn_schedule_overdue', ['desired' => strtoupper($schedule['desired']), 'mode' => strtoupper($mode)])];
            }
        }
    }
    return [
        'mode' => $mode, 'path' => $path, 'permissions' => $perm, 'file' => $file, 'state' => $state, 'counts' => $counts,
        'worker_heartbeat_age' => $hb, 'worker' => $workerHb['info'],
        'reload_min_interval' => max(10, (int)($cfg['whitelist_reload_min_interval'] ?? 45)),
        'next_reload_in' => whitelistSecondsToNextReload($cfg), 'warnings' => $warnings,
        'service' => ['name' => (string)($cfg['opentracker_service_name'] ?? ''), 'auto_reload' => (($cfg['opentracker_auto_reload'] ?? '1') === '1'), 'exec' => trackerExecAvailable()],
        'schedule' => $schedule,
    ];
}
