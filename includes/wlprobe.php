<?php
function wlProbeEnabled(array $cfg): bool { return ($cfg['wl_probe_required'] ?? '0') === '1'; }

function wlProbeTimeoutMinutes(array $cfg): int {
    return max(1, min(1440, (int)($cfg['wl_probe_timeout_minutes'] ?? 10) ?: 10));
}

function wlProbeOnFail(array $cfg): string {
    $v = (string)($cfg['wl_probe_on_fail'] ?? 'delete');
    return in_array($v, ['keep', 'delete'], true) ? $v : 'delete';
}

const WL_PROBE_WORKER_DEFAULT_CONCURRENCY = 3;

function wlProbeWorkerConcurrency(array $cfg): int {
    $set = (int)($cfg['meta_worker_concurrency'] ?? 0);
    if ($set > 0) return max(1, min(64, $set));
    $hb = whitelistWorkerHeartbeat($cfg);
    $info = $hb['info'] ?? null;
    if (is_array($info) && $hb['age'] !== null && $hb['age'] <= 600) {
        $c = (int)($info['concurrency'] ?? 0);
        if ($c > 0) return max(1, min(64, $c));
    }
    return WL_PROBE_WORKER_DEFAULT_CONCURRENCY;
}

function wlProbeMaxPerSubmit(array $cfg): int {
    $worker = wlProbeWorkerConcurrency($cfg);
    return max(1, min($worker, (int)($cfg['wl_probe_max_batch'] ?? $worker) ?: $worker));
}

const WL_PROBE_WHY = ['no_peers', 'no_scrape', 'meta_failed', 'meta_timeout'];

function wlProbeWhy(?string $why): ?string {
    if ($why === null || $why === '') return null;
    return in_array($why, WL_PROBE_WHY, true) ? __('api.wl.probe_' . $why) : $why;
}

function wlProbeStart(PDO $db, array $cfg, array $hashes): int {
    $hashes = array_values(array_filter(array_map('strtolower', $hashes), 'isValidInfoHash'));
    if (!$hashes) return 0;
    $n = 0;
    foreach (array_chunk($hashes, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare(
            "UPDATE whitelist
                SET probe_status = 'probing', probe_started_at = NOW(), probe_error = NULL,
                    meta_status = CASE WHEN meta_status = 'done' THEN 'done' ELSE 'pending' END,
                    meta_priority = 10, meta_requested_at = NOW(), meta_error = NULL, meta_claim = NULL
              WHERE info_hash IN ($ph) AND banned = 0");
        $st->execute($chunk);
        $n += $st->rowCount();
    }
    return $n;
}

function wlProbeTick(PDO $db, array $cfg): array {
    $out = ['checked' => 0, 'passed' => 0, 'failed' => 0, 'deleted' => 0];
    if (PHP_SAPI !== 'cli') return $out;
    if (wlProbeOnFail($cfg) === 'delete') {
        $old = $db->query("SELECT id FROM whitelist WHERE probe_status = 'failed'
                              AND probe_started_at < DATE_SUB(NOW(), INTERVAL " . (wlProbeTimeoutMinutes($cfg) + 60) . " MINUTE) LIMIT 2000");
        $out['deleted'] = whitelistDeleteRows($db, $old->fetchAll(PDO::FETCH_COLUMN));
    }
    if (!wlProbeEnabled($cfg)) {
        $db->exec("UPDATE whitelist SET probe_status = 'none' WHERE probe_status = 'probing'");
        return $out;
    }

    $rows = $db->query(
        "SELECT id, info_hash, meta_status, files_count, scrape_seeders, scrape_leechers,
                scrape_completed, scraped_at, probe_started_at
           FROM whitelist WHERE probe_status = 'probing' ORDER BY probe_started_at ASC LIMIT 200")
        ->fetchAll();
    if (!$rows) return $out;
    $out['checked'] = count($rows);

    $timeout = wlProbeTimeoutMinutes($cfg) * 60;
    $now = time();
    $pass = [];
    $fail = [];
    $again = [];

    $deadline = microtime(true) + 20.0;
    $quiet = 0;

    foreach ($rows as $r) {
        if (microtime(true) >= $deadline || $quiet >= 5) { $out['deferred'] = ($out['deferred'] ?? 0) + 1; continue; }
        $age = $now - strtotime((string)$r['probe_started_at']);
        $haveMeta = ($r['meta_status'] === 'done');

        if ($haveMeta) {
            $sl = scrapeOpenTracker($db, $cfg, $r, true);
            $quiet = is_array($sl) ? 0 : $quiet + 1;
            $peers = is_array($sl) ? ((int)$sl['seeders'] + (int)$sl['leechers']) : -1;
            if ($peers > 0) { $pass[] = (int)$r['id']; continue; }
            if ($age >= $timeout) {
                $fail[(int)$r['id']] = $peers === 0 ? 'no_peers' : 'no_scrape';
            }
            continue;
        }

        if ($age >= $timeout) $fail[(int)$r['id']] = $r['meta_status'] === 'failed' ? 'meta_failed' : 'meta_timeout';
        elseif ($r['meta_status'] === 'failed') $again[] = (int)$r['id'];
    }
    foreach (array_chunk($again, 200) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $db->prepare("UPDATE whitelist SET meta_status = 'pending', meta_priority = 10, meta_requested_at = NOW(), meta_error = NULL, meta_claim = NULL
                       WHERE id IN ($ph) AND meta_status = 'failed'")->execute($chunk);
    }

    foreach (array_chunk($pass, 200) as $chunk) {
        if (!$chunk) continue;
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $db->prepare("UPDATE whitelist SET probe_status = 'passed', probe_error = NULL WHERE id IN ($ph)")
           ->execute($chunk);
        $out['passed'] += count($chunk);
    }

    foreach ($fail as $id => $why) {
        $db->prepare("UPDATE whitelist SET probe_status = 'failed', probe_error = ? WHERE id = ?")
           ->execute([$why, $id]);
        $out['failed']++;
    }

    if ($out['passed'] > 0 || $out['failed'] > 0) whitelistRewrite($db, $cfg);
    return $out;
}

function wlProbeStatus(PDO $db, array $hashes): array {
    $hashes = array_values(array_filter(array_map('strtolower', $hashes), 'isValidInfoHash'));
    if (!$hashes) return [];
    $out = [];
    foreach (array_chunk($hashes, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare(
            "SELECT info_hash, name, files_count, total_size, meta_status, probe_status, probe_error,
                    scrape_seeders, scrape_leechers
               FROM whitelist WHERE info_hash IN ($ph)");
        $st->execute($chunk);
        foreach ($st as $r) {
            $out[$r['info_hash']] = [
                'state'    => (string)($r['probe_status'] ?: 'none'),
                'name'     => $r['name'],
                'files'    => $r['files_count'] === null ? null : (int)$r['files_count'],
                'size'     => $r['total_size'] === null ? null : (int)$r['total_size'],
                'seeders'  => $r['scrape_seeders'] === null ? null : (int)$r['scrape_seeders'],
                'leechers' => $r['scrape_leechers'] === null ? null : (int)$r['scrape_leechers'],
                'meta'     => (string)$r['meta_status'],
                'error'    => wlProbeWhy($r['probe_error']),
            ];
        }
    }
    foreach ($hashes as $h) {
        if (!isset($out[$h])) $out[$h] = ['state' => 'unknown', 'error' => __('api.wl.probe_unknown')];
    }
    return $out;
}
