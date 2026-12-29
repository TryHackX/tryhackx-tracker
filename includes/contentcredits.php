<?php

const CONTENT_CREDITS_MAX    = 100;
const CONTENT_SHARE_BUDGET   = 200000;

function contentCreditsDecode(?string $json, ?int $authorId = null): array {
    $out = [];
    $raw = ($json !== null && $json !== '') ? json_decode($json, true) : null;
    if (is_array($raw)) {
        foreach ($raw as $e) {
            if (!is_array($e) || !isset($e['u'], $e['k']) || !is_int($e['u']) || $e['u'] < 0) continue;
            $k = $e['k'] === 'f' ? 'f' : ($e['k'] === 'e' ? 'e' : null);
            if ($k === null) continue;
            $one = ['u' => $e['u'], 'k' => $k];
            if ($k === 'e') {
                $p = isset($e['p']) && is_int($e['p']) ? $e['p'] : 0;
                if ($p < 1) continue;
                $one['p'] = min(100, $p);
            }
            $one['t'] = isset($e['t']) && is_int($e['t']) && $e['t'] > 0 ? $e['t'] : 0;
            $out[] = $one;
        }
    }
    if (!$out && $authorId !== null && $authorId > 0) $out[] = ['u' => $authorId, 'k' => 'f', 't' => 0];
    return $out;
}

function contentCreditsEncode(array $chain): ?string {
    $rows = [];
    foreach ($chain as $e) {
        $one = ['u' => max(0, (int)$e['u']), 'k' => ($e['k'] ?? '') === 'e' ? 'e' : 'f'];
        if ($one['k'] === 'e') $one['p'] = max(1, min(100, (int)($e['p'] ?? 1)));
        $one['t'] = max(0, (int)($e['t'] ?? 0));
        $rows[] = $one;
    }
    return $rows ? (string)json_encode($rows, JSON_UNESCAPED_SLASHES) : null;
}

function contentCreditsStart(?int $userId, ?int $at = null): ?string {
    return ($userId !== null && $userId > 0) ? contentCreditsEncode([['u' => $userId, 'k' => 'f', 't' => $at ?? time()]]) : null;
}

function contentCreditsAppend(array $chain, ?int $userId, int $pct, int $at): array {
    if ($userId === null || $userId <= 0 || $pct <= 0) return $chain;
    $pct = min(100, $pct);
    $n = count($chain);
    if ($n > 0 && (int)$chain[$n - 1]['u'] === $userId) {
        if ($chain[$n - 1]['k'] === 'f') return $chain;
        $chain[$n - 1]['p'] = min(100, (int)$chain[$n - 1]['p'] + $pct);
        $chain[$n - 1]['t'] = $at;
        return $chain;
    }
    $chain[] = ['u' => $userId, 'k' => 'e', 'p' => $pct, 't' => $at];
    if (count($chain) > CONTENT_CREDITS_MAX) {
        $chain = array_merge([$chain[0]], array_slice($chain, count($chain) - (CONTENT_CREDITS_MAX - 1)));
    }
    return $chain;
}

function contentCreditsLikeFor(int $userId): string {
    return '%{"u":' . max(0, $userId) . ',%';
}

function contentCreditsFor(array $chain, int $userId): ?array {
    if ($userId <= 0) return null;
    $out = null;
    foreach ($chain as $i => $e) {
        if ((int)$e['u'] !== $userId) continue;
        $out = $out ?? ['author' => false, 'share' => 0, 'at' => 0];
        if ($i === 0 && $e['k'] === 'f') $out['author'] = true;
        if ($e['k'] === 'e') $out['share'] = min(100, $out['share'] + (int)$e['p']);
        $out['at'] = max($out['at'], (int)$e['t']);
    }
    return $out;
}

function contentCreditsForDisplay(PDO $db, array $cfg, array $chain, ?int $viewerId = null): array {
    if (!$chain) return [];
    $ids = [];
    foreach ($chain as $e) if ((int)$e['u'] > 0) $ids[(int)$e['u']] = true;
    $users = [];
    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id, username, avatar_sha, status, banned_until, content_credit_public FROM users WHERE id IN ($ph)");
        $st->execute(array_keys($ids));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) $users[(int)$u['id']] = $u;
    }
    $profiles = profilesEnabled($cfg);
    $base = getBaseUrl();
    $out = [];
    foreach ($chain as $e) {
        $uid = (int)$e['u'];
        $u = $users[$uid] ?? null;
        $row = ['kind' => $e['k'] === 'e' ? 'edit' : 'first', 'pct' => $e['k'] === 'e' ? (int)$e['p'] : null,
                'state' => 'deleted', 'name' => null, 'avatar' => '', 'profile' => false,
                'you' => $viewerId !== null && $viewerId > 0 && $uid === $viewerId];
        if ($u !== null && is_string($u['username'] ?? null) && $u['username'] !== '') {
            if ((int)($u['content_credit_public'] ?? 1) !== 1) {
                $row['state'] = 'hidden';
            } else {
                $row['state'] = 'shown';
                $row['name'] = (string)$u['username'];
                $row['profile'] = $profiles && userIsActive($u);
                $row['avatar'] = userAvatarField(['username' => (string)$u['username'], 'avatar_sha' => $u['avatar_sha'] ?? null], 20, $base, $cfg);
            }
        }
        $out[] = $row;
    }
    return $out;
}

function contentCreditPublic(?array $user): bool {
    return $user !== null && (int)($user['content_credit_public'] ?? 1) === 1;
}

function contentPublicLine(?array $viewer, string $baseUrl): string {
    if ($viewer === null) return __('descs.public_anon');
    $url = sanitize($baseUrl . '?action=account#acc-privacy');
    return contentCreditPublic($viewer)
        ? __('descs.public_named', ['name' => sanitize((string)($viewer['username'] ?? '')), 'url' => $url])
        : __('descs.public_hidden', ['url' => $url]);
}

function contentShareTokens(?string $text): array {
    $s = str_replace(["\r\n", "\r"], "\n", (string)$text);
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($s, Normalizer::FORM_C);
        if (is_string($n)) $s = $n;
    }
    $s = mb_strtolower($s, 'UTF-8');
    $s = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $s) ?? $s;
    $t = preg_split('/\s+/u', $s, -1, PREG_SPLIT_NO_EMPTY);
    return is_array($t) ? $t : [];
}

function contentEditDistance(array $a, array $b, int $budget): ?int {
    $n = count($a); $m = count($b);
    $v = [1 => 0];
    $steps = 0;
    for ($d = 0, $max = $n + $m; $d <= $max; $d++) {
        for ($k = -$d; $k <= $d; $k += 2) {
            if (++$steps > $budget) return null;
            $x = ($k === -$d || ($k !== $d && $v[$k - 1] < $v[$k + 1])) ? $v[$k + 1] : $v[$k - 1] + 1;
            $y = $x - $k;
            while ($x < $n && $y < $m && $a[$x] === $b[$y]) { $x++; $y++; }
            $v[$k] = $x;
            if ($x >= $n && $y >= $m) return $d;
        }
    }
    return $n + $m;
}

function contentShareKept(array $A, array $B): int {
    $na = count($A); $nb = count($B);
    $pre = 0;
    while ($pre < $na && $pre < $nb && $A[$pre] === $B[$pre]) $pre++;
    $suf = 0;
    while ($suf < $na - $pre && $suf < $nb - $pre && $A[$na - 1 - $suf] === $B[$nb - 1 - $suf]) $suf++;
    $midA = array_slice($A, $pre, $na - $pre - $suf);
    $midB = array_slice($B, $pre, $nb - $pre - $suf);
    $n = count($midA); $m = count($midB);
    if ($n === 0 || $m === 0) return $pre + $suf;
    $ids = [];
    $toId = static function (array $l) use (&$ids): array {
        $o = [];
        foreach ($l as $t) $o[] = $ids[$t] ??= count($ids);
        return $o;
    };
    $d = contentEditDistance($toId($midA), $toId($midB), CONTENT_SHARE_BUDGET);
    if ($d !== null) return $pre + $suf + intdiv($n + $m - $d, 2);
    $ca = array_count_values($midA); $cb = array_count_values($midB);
    $both = 0;
    foreach ($ca as $t => $c) $both += min($c, $cb[$t] ?? 0);
    $proven = (int)floor((sqrt(8 * CONTENT_SHARE_BUDGET + 1) - 1) / 2);
    return $pre + $suf + max(0, min($both, intdiv($n + $m - $proven, 2)));
}

function contentEditShare(array $now, array $new): int {
    $ta = (string)($now['description'] ?? '');
    $tb = (string)($new['description'] ?? '');
    $same = $ta === $tb
        && (string)($now['description_format'] ?? 'bbcode') === (string)($new['description_format'] ?? 'bbcode')
        && (string)($now['source_url'] ?? '') === (string)($new['source_url'] ?? '');
    if ($same) return 0;
    $A = contentShareTokens($ta);
    $B = contentShareTokens($tb);
    $max = max(count($A), count($B));
    if ($max === 0) return 1;
    $kept = contentShareKept($A, $B);
    $changed = max(count($A) - $kept, count($B) - $kept);
    return max(1, min(100, (int)round(100 * $changed / $max)));
}
