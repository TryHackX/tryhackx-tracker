<?php

function indexFilesCountForStatus(PDO $db): array {
    $est = (int)$db->query("SELECT COALESCE(TABLE_ROWS, 0) FROM information_schema.TABLES
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'index_files'")->fetchColumn();
    if ($est < 200000) return [(int)$db->query("SELECT COUNT(*) FROM index_files")->fetchColumn(), false];
    return [$est, true];
}

function indexCountsCompute(PDO $db): array {
    $c = ['total' => 0, 'in_grace' => 0, 'protected' => 0, 'promoted' => 0, 'meta_none' => 0,
          'meta_pending' => 0, 'meta_fetching' => 0, 'meta_done' => 0, 'meta_failed' => 0, 'files' => 0,
          'files_approx' => false, 'expiring_24h' => 0];
    try {
        foreach ($db->query("SELECT meta_status, COUNT(*) AS c,
                                    SUM(grace_until >= NOW()) AS in_grace,
                                    SUM(grace_until < NOW() + INTERVAL 1 DAY AND NOT (" . IDX_ALIVE_SQL . ")) AS expiring
                               FROM index_hashes GROUP BY meta_status") as $r) {
            $c['total'] += (int)$r['c'];
            $k = 'meta_' . $r['meta_status']; if (isset($c[$k])) $c[$k] = (int)$r['c'];
            if ($r['meta_status'] !== 'done') {
                $c['in_grace'] += (int)$r['in_grace'];
                $c['expiring_24h'] += (int)$r['expiring'];
            }
        }
        $c['protected'] = (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE protected_until IS NOT NULL AND protected_until >= NOW()")->fetchColumn();
        $c['promoted'] = (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE promoted_at IS NOT NULL")->fetchColumn();
        [$c['files'], $c['files_approx']] = indexFilesCountForStatus($db);
    } catch (\Throwable $e) {
        error_log('[index] the status counts failed: ' . $e->getMessage());
        throw $e;
    }
    return $c;
}

function indexFlowCompute(PDO $db): array {
    try {
        return ['resolved_24h' => (int)$db->query(
            "SELECT COUNT(*) FROM index_hashes
              WHERE meta_status = 'done' AND meta_fetched_at > NOW() - INTERVAL 1 DAY")->fetchColumn()];
    } catch (\Throwable $e) {
        return ['resolved_24h' => 0];
    }
}

function indexStatus(PDO $db, array $cfg): array {
    [$counts, $countsStale, $countsAt] = indexSharedCounts($db, 'counts', 'indexCountsCompute');
    try {
        $resolved = indexSharedCounts($db, 'flow', 'indexFlowCompute')[0];
    } catch (\Throwable $e) {
        $resolved = ['resolved_24h' => 0];
    }
    $flow = ['expiring_24h' => (int)($counts['expiring_24h'] ?? 0), 'resolved_24h' => (int)($resolved['resolved_24h'] ?? 0),
             'days_to_cover' => null];
    unset($counts['expiring_24h']);
    $queued = (int)($counts['meta_pending'] ?? 0) + (int)($counts['meta_fetching'] ?? 0);
    if ($flow['resolved_24h'] > 0 && $queued > 0) {
        $flow['days_to_cover'] = (int)ceil($queued / $flow['resolved_24h']);
    }

    $askFiles = indexMetaMaxFiles($cfg);
    $worker = ['heartbeat_age' => null, 'max_files' => null, 'max_files_config' => null,
               'max_files_max' => null, 'max_files_asked' => $askFiles, 'max_files_state' => 'ok'];
    $hbw = whitelistWorkerHeartbeat($cfg);
    $worker['heartbeat_age'] = $hbw['age'];
    $wi = is_array($hbw['info']) ? $hbw['info'] : null;
    if ($wi !== null) {
        foreach (['max_files', 'max_files_config', 'max_files_max'] as $k) {
            if (isset($wi[$k]) && is_numeric($wi[$k])) $worker[$k] = (int)$wi[$k];
        }
        if ($askFiles !== null) {
            if ($worker['max_files'] === null) {
                $worker['max_files_state'] = 'unsupported';
            } elseif ($worker['max_files'] !== $askFiles) {
                $worker['max_files_state'] = ($worker['max_files_max'] !== null && $askFiles > $worker['max_files_max'])
                    ? 'over_max' : 'mismatch';
            }
        }
    }

    return [
        'flow' => $flow, 'worker' => $worker,
        'enabled' => indexEnabled($cfg), 'source_url' => indexSourceUrl($cfg), 'poll_minutes' => indexPollMinutes($cfg),
        'min_seeders' => indexMinSeeders($cfg), 'max_rows' => indexMaxRows($cfg), 'grace_days' => indexGraceDays($cfg),
        'protect_days' => indexProtectDays($cfg), 'meta_daily_budget' => indexMetaDailyBudget($cfg), 'meta_auto_queue' => indexMetaAutoQueue($cfg), 'poll_budget' => indexPollBudget($cfg),
        'counts' => $counts, 'counts_stale' => $countsStale, 'counts_at' => $countsAt, 'state' => indexStateRead(),
    ];
}
