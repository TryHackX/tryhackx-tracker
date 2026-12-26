<?php
require_once __DIR__ . '/antispam.php';

function repEnabled(array $cfg): bool { return ($cfg['rep_enabled'] ?? '0') === '1'; }

function repWhoCanVote(array $cfg): string {
    $v = (string)($cfg['rep_who_can_vote'] ?? 'users');
    return in_array($v, ['off', 'users', 'all'], true) ? $v : 'users';
}

function repShowInResults(array $cfg): bool { return ($cfg['rep_show_in_results'] ?? '0') === '1'; }

function repChipOn(array $cfg): bool { return repEnabled($cfg) && ($cfg['rep_chip'] ?? '1') === '1'; }

function repChipFrom(array $cfg, int $count, int $scoreX100): ?array {
    if ($count < repMinVotes($cfg)) return null;
    return repMode($cfg) === 'stars'
        ? ['mode' => 'stars', 'stars' => round($scoreX100 / 100, 1), 'total' => $count]
        : ['mode' => 'thumbs', 'pct' => (int)round($scoreX100 / 100), 'total' => $count];
}

function repChipsFor(PDO $db, array $cfg, array $hashes): array {
    $hashes = array_values(array_unique(array_filter(array_map('strtolower', array_map('strval', $hashes)), fn($h) => preg_match('/^[0-9a-f]{40}$/', $h) === 1)));
    if (!$hashes || !repChipOn($cfg)) return [];
    $out = [];
    foreach (array_chunk($hashes, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (['index_hashes', 'whitelist'] as $table) {
            $st = $db->prepare("SELECT info_hash, votes_count, score_x100 FROM $table WHERE info_hash IN ($in) AND votes_count > 0");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $chip = repChipFrom($cfg, (int)$r['votes_count'], (int)$r['score_x100']);
                if ($chip !== null) $out[strtolower((string)$r['info_hash'])] = $chip;
            }
        }
    }
    return $out;
}

function repMode(array $cfg): string {
    $m = (string)($cfg['rep_mode'] ?? 'thumbs');
    return in_array($m, ['thumbs', 'stars'], true) ? $m : 'thumbs';
}

function repAllowedValues(array $cfg): array {
    return repMode($cfg) === 'stars' ? range(1, 10) : [-1, 1];
}

function repMinVotes(array $cfg): int { return max(1, min(1000, (int)($cfg['rep_min_votes'] ?? 3) ?: 3)); }

function repAnonWeight(array $cfg): int { return max(0, min(100, (int)($cfg['rep_anon_weight'] ?? 25))); }

function repRatePerHour(array $cfg): int { return max(1, min(1000, (int)($cfg['rep_rate_per_hour'] ?? 30) ?: 30)); }

function repVoterKey(PDO $db, array $cfg, bool $takesBack = false): ?array {
    $u = currentUser($db);
    if ($u && !empty($u['id'])) return ['type' => 'user', 'key' => (string)(int)$u['id'], 'weight' => 100];
    if (repWhoCanVote($cfg) !== 'all' && !$takesBack) return null;
    $ip = ipBucket(getClientIp($cfg));
    if ($ip === '') return null;
    return ['type' => 'ip', 'key' => $ip, 'weight' => repAnonWeight($cfg)];
}

function repVoteRefusal(PDO $db, array $cfg, bool $spend = false, bool $takesBack = false): ?string {
    if (!repEnabled($cfg)) return __('api.rep.disabled');
    $who = repWhoCanVote($cfg);
    if ($who === 'off' && !$takesBack) return __('api.rep.read_only');
    $voter = repVoterKey($db, $cfg, $takesBack);
    if ($voter === null) {
        return $who === 'users' ? __('api.rep.sign_in') : __('api.rep.cannot_identify');
    }
    if ($who === 'users' && $voter['type'] !== 'user' && !$takesBack) return __('api.rep.sign_in');
    if (!$takesBack) {
        if (!userCan($db, $cfg, 'rating.vote')) return $voter['type'] === 'user' ? __('api.rep.no_access_account') : __('api.rep.no_access_anon');
        if (!userCan($db, $cfg, 'index.browse')) return __('api.rep.no_browse');
    }
    $bucket = $voter['type'] . ':' . $voter['key'];
    if ($spend ? (!rateLimitAllow('repvote', $bucket, repRatePerHour($cfg), 3600))
               : (!rateLimitPeek('repvote', $bucket, repRatePerHour($cfg), 3600))) {
        return __('api.rep.rate_limited');
    }
    return null;
}

function repCastVote(PDO $db, array $cfg, string $hash, int $vote): array {
    $hash = strtolower(trim($hash));
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return ['error' => __('api.common.invalid_hash')];
    if (!in_array($vote, repAllowedValues($cfg), true)) {
        return ['error' => repMode($cfg) === 'stars'
            ? __('api.rep.value_stars')
            : __('api.rep.value_thumbs')];
    }
    $refusal = repVoteRefusal($db, $cfg, true);
    if ($refusal !== null) return ['error' => $refusal];
    $voter = repVoterKey($db, $cfg);

    $db->prepare(
        "INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale, weight, created_at, updated_at)
              VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
         ON DUPLICATE KEY UPDATE vote = VALUES(vote), scale = VALUES(scale), weight = VALUES(weight), updated_at = NOW()")
       ->execute([$hash, $voter['type'], $voter['key'], $vote, repMode($cfg), (int)$voter['weight']]);

    repRecount($db, $hash, $cfg);
    return ['success' => true] + repFor($db, $cfg, $hash);
}

function repRemoveVote(PDO $db, array $cfg, string $hash): array {
    $hash = strtolower(trim($hash));
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return ['error' => __('api.common.invalid_hash')];
    $refusal = repVoteRefusal($db, $cfg, true, true);
    if ($refusal !== null) return ['error' => $refusal];
    $voter = repVoterKey($db, $cfg, true);

    $st = $db->prepare("DELETE FROM hash_votes WHERE info_hash = ? AND voter_type = ? AND voter_key = ?");
    $st->execute([$hash, $voter['type'], $voter['key']]);
    $removed = $st->rowCount() > 0;
    if ($removed) repRecount($db, $hash, $cfg);
    return ['success' => true, 'removed' => $removed] + repFor($db, $cfg, $hash);
}

const REP_COUNTED = "v.weight > 0 AND NOT EXISTS (SELECT 1 FROM users u WHERE u.id = IF(v.voter_type = 'user', CAST(v.voter_key AS UNSIGNED), 0) AND u.status = 'banned'
                     AND (u.banned_until IS NULL OR u.banned_until >= '2099-01-01'))";

function repTallySql(string $mode): string {
    $score = $mode === 'stars' ? 'SUM(v.vote * CAST(v.weight AS SIGNED)) * 50 / SUM(v.weight)' : 'SUM(IF(v.vote = 1, v.weight, 0)) * 10000 / SUM(v.weight)';
    return "COUNT(*) AS n, COALESCE(SUM(v.vote = 1), 0) AS up, COALESCE(SUM(v.vote = -1), 0) AS down, COALESCE(ROUND($score), 0) AS score";
}

function repRecount(PDO $db, string $hash, ?array $cfg = null): void { repRecountMany($db, $cfg, [$hash]); }

function repRecountMany(PDO $db, ?array $cfg, array $hashes): void {
    $mode = repMode($cfg ?? []);
    $tally = repTallySql($mode);
    $sets = $mode === 'stars' ? 't.votes_up = COALESCE(x.n, 0), t.votes_down = 0' : 't.votes_up = COALESCE(x.up, 0), t.votes_down = COALESCE(x.down, 0)';
    foreach (array_chunk(array_values(array_unique(array_map('strtolower', array_map('strval', $hashes)))), 200) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (['index_hashes', 'whitelist'] as $table) {
            for ($try = 1; ; $try++) {
                $own = !$db->inTransaction();
                try {
                    if ($own) $db->beginTransaction();
                    $lock = $db->prepare("SELECT info_hash FROM $table WHERE info_hash IN ($in) ORDER BY info_hash FOR UPDATE");
                    $lock->execute($chunk);
                    if ($lock->fetchAll()) {
                        $db->prepare("UPDATE $table t LEFT JOIN (SELECT v.info_hash, $tally FROM hash_votes v WHERE v.info_hash IN ($in) AND v.scale = ? AND " . REP_COUNTED . " GROUP BY v.info_hash) x
                                          ON x.info_hash = t.info_hash SET $sets, t.votes_count = COALESCE(x.n, 0), t.score_x100 = COALESCE(x.score, 0) WHERE t.info_hash IN ($in)")
                           ->execute([...$chunk, $mode, ...$chunk]);
                    }
                    if ($own) $db->commit();
                    break;
                } catch (PDOException $e) {
                    if ($own && $db->inTransaction()) $db->rollBack();
                    if (!$own || $try > 2 || !in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true)) throw $e;
                }
            }
        }
    }
}

function repRecountUser(PDO $db, array $cfg, int $userId): void {
    $st = $db->prepare("SELECT DISTINCT info_hash FROM hash_votes WHERE voter_type = 'user' AND voter_key = ?");
    $st->execute([(string)$userId]);
    repRecountMany($db, $cfg, $st->fetchAll(PDO::FETCH_COLUMN));
}

function repFor(PDO $db, array $cfg, string $hash): array {
    $mode = repMode($cfg);
    $tally = repTallySql($mode);
    $st = $db->prepare("SELECT $tally FROM hash_votes v WHERE v.info_hash = ? AND v.scale = ? AND " . REP_COUNTED);
    $st->execute([strtolower($hash), $mode]);
    $r = array_map('intval', $st->fetch(PDO::FETCH_ASSOC));
    $min = repMinVotes($cfg);
    $enough = $r['n'] >= $min;
    return [
        'mode'      => $mode,
        'total'     => $r['n'],
        'enough'    => $enough,
        'min_votes' => $min,
        'up'        => $enough ? $r['up'] : null,
        'down'      => $enough ? $r['down'] : null,
        'percent'   => $enough && $mode === 'thumbs' ? (int)round($r['score'] / 100) : null,
        'stars'     => $enough && $mode === 'stars' ? round($r['score'] / 100, 1) : null,
    ];
}

function repMyVote(PDO $db, array $cfg, string $hash): int {
    $voter = repVoterKey($db, $cfg);
    if ($voter === null) return 0;
    $st = $db->prepare("SELECT vote FROM hash_votes WHERE info_hash = ? AND voter_type = ? AND voter_key = ? AND scale = ? LIMIT 1");
    $st->execute([strtolower($hash), $voter['type'], $voter['key'], repMode($cfg)]);
    return (int)($st->fetchColumn() ?: 0);
}

function repRecountAll(PDO $db, array $cfg): int {
    $hashes = $db->query("SELECT DISTINCT info_hash FROM hash_votes")->fetchAll(PDO::FETCH_COLUMN);
    repRecountMany($db, $cfg, $hashes);
    return count($hashes);
}

function repBanKeepDays(array $cfg): int { return max(0, min(3650, (int)($cfg['rep_ban_keep_days'] ?? 90))); }

function repUpkeepTick(PDO $db, array $cfg): array {
    $old = $db->prepare("SELECT DISTINCT v.info_hash FROM hash_votes v JOIN banned_hashes b ON b.info_hash = v.info_hash
                          WHERE b.created_at <= NOW() - INTERVAL ? DAY LIMIT 500");
    $old->execute([repBanKeepDays($cfg)]);
    $old = $old->fetchAll(PDO::FETCH_COLUMN);
    foreach ($old as $h) repClear($db, $cfg, (string)$h);
    if (time() - (int)($cfg['rep_recounted_at'] ?? 0) >= 86400) {
        setSettings($db, ['rep_recounted_at' => (string)time()]);
        return [count($old), repRecountAll($db, $cfg)];
    }
    $back = $db->prepare("(SELECT DISTINCT v.info_hash FROM hash_votes v JOIN index_hashes h ON h.info_hash = v.info_hash WHERE v.scale = ? AND h.votes_count = 0 LIMIT 500)
                          UNION (SELECT DISTINCT v.info_hash FROM hash_votes v JOIN whitelist w ON w.info_hash = v.info_hash WHERE v.scale = ? AND w.votes_count = 0 LIMIT 500)");
    $back->execute([repMode($cfg), repMode($cfg)]);
    $back = $back->fetchAll(PDO::FETCH_COLUMN);
    repRecountMany($db, $cfg, $back);
    return [count($old), count($back)];
}

function repClear(PDO $db, array $cfg, string $hash): int {
    $hash = strtolower($hash);
    $st = $db->prepare("DELETE FROM hash_votes WHERE info_hash = ?");
    $st->execute([$hash]);
    $n = $st->rowCount();
    if ($n) repRecount($db, $hash, $cfg);
    return $n;
}

function repPanel(PDO $db, array $cfg, string $hash): array
{
    $refusal = repVoteRefusal($db, $cfg);
    $rating = repFor($db, $cfg, $hash);
    return ['rating' => $rating, 'rating_hist' => $rating['mode'] === 'stars' && $rating['enough'] ? repHistogram($db, $hash) : null,
            'rated_at' => repLastRated($db, $hash), 'my_vote' => repMyVote($db, $cfg, $hash), 'can_vote' => $refusal === null, 'vote_refusal' => $refusal];
}

function repHistogram(PDO $db, string $hash): array
{
    $out = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
    $st = $db->prepare("SELECT v.vote, COUNT(*) FROM hash_votes v WHERE v.info_hash = ? AND v.scale = 'stars' AND " . REP_COUNTED . " GROUP BY v.vote");
    $st->execute([strtolower($hash)]);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$v, $c]) $out[max(1, min(5, (int)ceil((int)$v / 2)))] += (int)$c;
    return $out;
}

function repLastRated(PDO $db, string $hash): ?string
{
    $st = $db->prepare("SELECT MAX(COALESCE(updated_at, created_at)) FROM hash_votes WHERE info_hash = ?");
    $st->execute([strtolower($hash)]);
    $v = $st->fetchColumn();
    return is_string($v) && $v !== '' ? substr($v, 0, 10) : null;
}
