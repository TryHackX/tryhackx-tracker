<?php

const IDX_FETCH_MAX_BYTES = 268435456;
const IDX_PARTIAL_MIN_BYTES = 1048576;
const IDX_BATCH = 2000;
const IDX_ENTRY_RE = '/20:(.{20})d8:completei(\d+)e10:downloadedi(\d+)e10:incompletei(\d+)ee/s';

const IDX_POLL_RETRY_SEC = 300;
const IDX_SEEN_WINDOW_SEC = 21600;

function indexFetchFullScrape(string $url, int $timeout, string $tmpDir): array {
    $t0 = microtime(true);
    $out = ['file' => null, 'gzip' => false, 'bytes' => 0, 'ms' => 0, 'error' => null, 'partial' => null];
    if ($url === '' || !preg_match('#^https?://#i', $url)) { $out['error'] = __('api.index.invalid_source_url'); return $out; }
    if (!function_exists('curl_init')) { $out['error'] = __('api.index.curl_required'); return $out; }
    $tmp = rtrim($tmpDir, '/\\') . '/index_scrape_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.bin';
    $fh = @fopen($tmp, 'wb');
    if (!$fh) { $out['error'] = __('api.index.temp_file'); return $out; }
    $ch = curl_init();
    $tooBig = false;
    curl_setopt_array($ch, [
        CURLOPT_URL => $url, CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => max(5, $timeout), CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => TRACKER_AGENT . ' index', CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept-Encoding: gzip'],
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => function ($ch, $dltotal, $dlnow) use (&$tooBig) {
            if ($dlnow > IDX_FETCH_MAX_BYTES) { $tooBig = true; return 1; }
            return 0;
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    $errno = curl_errno($ch);
    fclose($fh);
    $out['ms'] = (int)round((microtime(true) - $t0) * 1000);
    if ($tooBig) { @unlink($tmp); $out['error'] = __('api.index.scrape_too_big', ['n' => IDX_FETCH_MAX_BYTES]); return $out; }
    if ($ok === false) {
        $have = (int)@filesize($tmp);
        $head = '';
        if ($have > 0 && ($hf = @fopen($tmp, 'rb'))) { $head = (string)fread($hf, 8); fclose($hf); }
        $looksReal = (strncmp($head, "\x1f\x8b", 2) === 0) || (strncmp($head, 'd5:files', 8) === 0);
        if ($have >= IDX_PARTIAL_MIN_BYTES && $looksReal && $code === 200) {
            $out['bytes'] = $have;
            $out['gzip'] = strncmp($head, "\x1f\x8b", 2) === 0;
            $out['file'] = $tmp;
            $out['partial'] = $err !== '' ? $err : __('api.index.transfer_ended_early');
            return $out;
        }
        @unlink($tmp);
        $out['error'] = ($errno === 56 && stripos($err, 'chunk') !== false)
            ? __('api.index.chunked_framing_lost', ['err' => $err])
            : __('api.index.curl_error', ['err' => $err]);
        return $out;
    }
    if ($code !== 200) {
        @unlink($tmp);
        $out['too_soon'] = $code === 402;
        $out['error'] = $code === 402
            ? __('api.index.http_402')
            : __('api.index.http_code', ['code' => $code]);
        return $out;
    }
    $out['bytes'] = (int)@filesize($tmp);
    if ($out['bytes'] < 9) { @unlink($tmp); $out['error'] = __('api.index.empty_reply'); return $out; }
    $magic = '';
    if ($m = @fopen($tmp, 'rb')) { $magic = fread($m, 2); fclose($m); }
    $out['gzip'] = (substr($magic, 0, 2) === "\x1f\x8b");
    $out['file'] = $tmp;
    return $out;
}

function indexParseScrapeFile(string $file, bool $gzip, int $minSeeders, callable $onBatch, float $deadline, int $skip = 0): array {
    $out = ['entries' => 0, 'kept' => 0, 'truncated' => false];
    $fh = $gzip ? @gzopen($file, 'rb') : @fopen($file, 'rb');
    if (!$fh) { $out['error'] = __('api.index.open_scrape_file'); return $out; }
    $read = $gzip ? 'gzread' : 'fread';
    $eof = $gzip ? 'gzeof' : 'feof';
    $close = $gzip ? 'gzclose' : 'fclose';
    $carry = '';
    $batch = [];
    $first = true;
    try {
        while (!$eof($fh)) {
            $chunk = @$read($fh, 1 << 20);
            if ($chunk === false || $chunk === '') break;
            $buf = $carry . $chunk;
            if ($first) {
                $first = false;
                if (strncmp($buf, 'd5:files', 8) !== 0) { $out['error'] = __('api.index.not_scrape_reply'); break; }
            }
            $last = 0;
            if (preg_match_all(IDX_ENTRY_RE, $buf, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($mm as $e) {
                    $out['entries']++;
                    $last = $e[0][1] + strlen($e[0][0]);
                    if ($out['entries'] <= $skip) continue;
                    $c = (int)$e[2][0];
                    if ($c >= $minSeeders) {
                        $batch[] = [bin2hex($e[1][0]), $c, (int)$e[4][0], (int)$e[3][0]];
                        if (count($batch) >= IDX_BATCH) { $onBatch($batch); $out['kept'] += count($batch); $batch = []; }
                    }
                }
            }
            $carry = substr($buf, $last);
            if (strlen($carry) > 4096) $carry = substr($carry, -128);
            if (microtime(true) >= $deadline) { $out['truncated'] = true; break; }
        }
        if ($batch) { $onBatch($batch); $out['kept'] += count($batch); }
    } finally {
        $close($fh);
    }
    return $out;
}

function indexPollDue(array $state, array $cfg, int $now): bool {
    $every = indexPollMinutes($cfg) * 60;
    $fails = (int)($state['fail_count'] ?? 0);
    if ($fails > 0 && $now - (int)($state['last_try_at'] ?? 0) < min($every, IDX_POLL_RETRY_SEC * 2 ** min(10, $fails - 1))) return false;
    return $now - (int)$state['last_poll_at'] >= $every;
}

function indexUpsertBatch(PDO $db, array $rows, int $graceDays, int $protectDays): void {
    if (!$rows) return;
    $w = (int)IDX_SEEN_WINDOW_SEC;
    $ph = rtrim(str_repeat('(?, NOW(), NOW(), 1, ?, ?, ?, ?, NOW() + INTERVAL ' . $graceDays . ' DAY),', count($rows)), ',');
    $sql = "INSERT INTO index_hashes (info_hash, first_seen, last_seen, seen_count, last_seeders, last_leechers, last_completed, peak_seeders, grace_until)
            VALUES $ph
            ON DUPLICATE KEY UPDATE
                seen_count = IF(last_seen <= NOW() - INTERVAL $w SECOND, seen_count + 1, seen_count),
                last_seen  = IF(last_seen <= NOW() - INTERVAL $w SECOND, NOW(), last_seen),
                protected_until = IF(meta_status = 'done' AND VALUES(last_seeders) >= 1
                                     AND (protected_until IS NULL OR protected_until < NOW() + INTERVAL " . max(0, $protectDays - 1) . " DAY),
                                     GREATEST(COALESCE(protected_until, NOW()), NOW() + INTERVAL " . $protectDays . " DAY),
                                     protected_until),
                last_seeders = VALUES(last_seeders), last_leechers = VALUES(last_leechers), last_completed = VALUES(last_completed),
                peak_seeders = GREATEST(peak_seeders, VALUES(last_seeders))";
    $args = [];
    foreach ($rows as $r) { $args[] = $r[0]; $args[] = $r[1]; $args[] = $r[2]; $args[] = $r[3]; $args[] = $r[1]; }
    $db->prepare($sql)->execute($args);
}

function indexPoll(PDO $db, array $cfg, ?callable $fetcher = null, ?int $now = null, ?string $tmpDir = null): array {
    $now = $now ?? time();
    $out = ['ok' => false, 'entries' => 0, 'kept' => 0, 'truncated' => false, 'removed_wl' => 0,
            'removed_ban' => 0, 'bytes' => 0, 'ms' => 0, 'error' => null, 'partial' => null];
    $lockH = @fopen(indexPollLockFile(), 'c');
    if (!$lockH || !@flock($lockH, LOCK_EX | LOCK_NB)) {
        if ($lockH) @fclose($lockH);
        $out['error'] = __('api.index.poll_running');
        return $out;
    }
    try {
        $tmpDir = $tmpDir ?? sys_get_temp_dir();
        $graceDays = indexGraceDays($cfg); $protectDays = indexProtectDays($cfg); $minSeeders = indexMinSeeders($cfg);
        $stateSkip = max(0, (int)indexStateRead()['poll_skip']);
        $skip = $stateSkip;
        $ownFile = false;
        $tooSoon = false;
        if ($fetcher !== null) {
            $f = $fetcher();
            $file = $f['file'] ?? null; $gzip = (bool)($f['gzip'] ?? false); $out['bytes'] = (int)($f['bytes'] ?? (($file && is_file($file)) ? filesize($file) : 0));
            if (!$file || !is_file($file)) { $out['error'] = $f['error'] ?? __('api.index.tracker_no_answer_2'); }
            $tooSoon = !empty($f['too_soon']);
            $out['partial'] = $f['partial'] ?? null;
        } else {
            $fetched = indexFetchFullScrape(indexSourceUrl($cfg), min(90, max(5, indexPollBudget($cfg))), $tmpDir);
            $file = $fetched['file']; $gzip = $fetched['gzip']; $out['bytes'] = $fetched['bytes']; $out['ms'] = $fetched['ms'];
            $ownFile = $file !== null;
            $out['partial'] = $fetched['partial'] ?? null;
            if ($ownFile) register_shutdown_function(static function () use ($file) { @unlink($file); });
            if ($fetched['error']) $out['error'] = $fetched['error'];
            $tooSoon = !empty($fetched['too_soon']);
        }
        if ($out['partial'] !== null) {
            $skip = 0;
        }
        if ($out['error'] !== null || !$file) {
            indexPollRecord($db, $cfg, $now, $out, $skip, null);
            indexStateUpdate(function (array &$s) use ($out, $now, $tooSoon) {
                $s['last_try_at'] = $now;
                $s['fail_count'] = (int)$s['fail_count'] + 1;
                if ($tooSoon && $s['last_error'] !== null && $now - (int)$s['last_error_at'] < 600) return true;
                $s['last_error'] = $out['error'];
                $s['last_error_at'] = $now;
                return true;
            });
            return $out;
        }
        $t0 = microtime(true);
        $deadline = $t0 + indexPollBudget($cfg);
        try {
            $onBatch = function (array $rows) use ($db, $graceDays, $protectDays) {
                $db->beginTransaction();
                try {
                    indexUpsertBatch($db, $rows, $graceDays, $protectDays);
                    indexCatalogSync($db, array_column($rows, 0), false);
                    $db->commit();
                }
                catch (\Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
            };
            $p = indexParseScrapeFile($file, $gzip, $minSeeders, $onBatch, $deadline, $skip);
            $out['entries'] = $p['entries']; $out['kept'] = $p['kept'];
            $out['truncated'] = $p['truncated'] || $out['partial'] !== null;
            if (isset($p['error'])) $out['error'] = $p['error'];
            $served = ' JOIN (SELECT info_hash FROM whitelist WHERE ' . WL_SERVED_SQL . ') w ON w.info_hash = ';
            $out['removed_wl'] = (int)$db->exec("DELETE i FROM index_hashes i" . $served . "i.info_hash");
            $out['removed_ban'] = (int)$db->exec("DELETE i FROM index_hashes i JOIN banned_hashes b ON b.info_hash = i.info_hash");
            if (indexCatalogExists($db)) {
                $db->exec("DELETE c FROM index_catalog c" . $served . "c.info_hash");
                $db->exec("DELETE c FROM index_catalog c JOIN banned_hashes b ON b.info_hash = c.info_hash");
            }
            $out['ok'] = $out['error'] === null;
        } catch (\Throwable $e) {
            $out['error'] = __('api.index.poll_exception', ['msg' => $e->getMessage()]);
            error_log('[index poll] ' . $e->getMessage());
        } finally {
            if ($ownFile) @unlink($file);
        }
        $out['ms'] = $out['ms'] + (int)round((microtime(true) - $t0) * 1000);
        $skipNext = 0;
        if ($out['ok'] && $out['truncated']) {
            $skipNext = $out['partial'] !== null ? max($stateSkip, $out['entries']) : $out['entries'];
        }
        indexPollRecord($db, $cfg, $now, $out, $skip, indexRowsCount($db));

        indexStateUpdate(function (array &$s) use ($out, $now, $skipNext) {
            $s['last_poll_at'] = $now;
            $s['poll_skip'] = $skipNext;
            $s['last_poll'] = ['at' => $now, 'entries' => $out['entries'], 'kept' => $out['kept'], 'truncated' => $out['truncated'],
                               'removed_wl' => $out['removed_wl'], 'removed_ban' => $out['removed_ban'], 'bytes' => $out['bytes'], 'ms' => $out['ms']];
            $s['last_partial'] = $out['partial'] === null ? null
                : ['at' => $now, 'bytes' => $out['bytes'], 'entries' => $out['entries'], 'reason' => $out['partial']];
            if ($out['error'] !== null) { $s['last_error'] = $out['error']; $s['last_error_at'] = $now; }
            elseif ($out['ok']) { $s['last_error'] = null; $s['fail_count'] = 0; }
            return true;
        });
        indexTotalCacheDrop();
        indexStatusCacheDrop();
        return $out;
    } finally {
        @flock($lockH, LOCK_UN); @fclose($lockH);
    }
}

function indexPollRecord(PDO $db, array $cfg, int $now, array $out, int $skip, ?int $rows): void {
    try {
        $rowsTotal = null;
        $ls = statsTimelineStateRead()['last_sample'] ?? null;
        if (is_array($ls) && !empty($ls['torrents'])) $rowsTotal = (int)$ls['torrents'];
        $db->prepare("INSERT INTO index_polls
                      (ts, entries, skip_from, kept, bytes, ms, truncated, partial,
                       removed_wl, removed_ban, rows_total, index_rows, error)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)
                      ON DUPLICATE KEY UPDATE entries = VALUES(entries), kept = VALUES(kept)")
           ->execute([$now, $out['entries'], $skip, $out['kept'], $out['bytes'], $out['ms'],
                      $out['truncated'] ? 1 : 0, $out['partial'] !== null ? mb_substr((string)$out['partial'], 0, 64) : null,
                      $out['removed_wl'], $out['removed_ban'], $rowsTotal, $rows,
                      $out['error'] !== null ? mb_substr((string)$out['error'], 0, 190) : null]);
        $keep = max(1, min(3650, (int)($cfg['index_poll_keep_days'] ?? 90)));
        $db->prepare("DELETE FROM index_polls WHERE ts < ?")->execute([$now - $keep * 86400]);
    } catch (\Throwable $e) {
        error_log('[index poll history] ' . $e->getMessage());
    }
}
