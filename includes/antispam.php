<?php
const ANTISPAM_CONTEXTS = ['shout', 'message', 'comment', 'description', 'report', 'list', 'bio', 'emote', 'vote'];
const ANTISPAM_DEFAULTS = [
    'shout'       => [3,  [5, 15, 30, 60],       120],
    'message'     => [3,  [30, 60, 120, 300],    600],
    'comment'     => [2,  [15, 30, 60, 120],     300],
    'description' => [2,  [60, 300, 900, 1800],  3600],
    'report'      => [3,  [30, 120, 300, 900],   1800],
    'list'        => [3,  [10, 30, 60, 120],     600],
    'bio'         => [3,  [30, 60, 120, 300],    900],
    'emote'       => [3,  [30, 60, 120, 300],    1800],
    'vote'        => [10, [2, 5, 10, 30],        120],
];
const ANTISPAM_DUP_CONTEXTS   = ['shout', 'message', 'comment', 'description'];
const ANTISPAM_GUEST_CONTEXTS = ['comment', 'description'];
const ANTISPAM_DUP_MIN_CHARS  = 8;
const ANTISPAM_DUP_MIN_PROSE  = 20;
const ANTISPAM_RECENT_MAX     = 12;
const ANTISPAM_STEPS_MAX      = 8;
const ANTISPAM_STEP_MAX       = 86400;
const ANTISPAM_BURST_MAX      = 50;
const ANTISPAM_RESET_MIN      = 10;
const ANTISPAM_RESET_MAX      = 604800;
const ANTISPAM_AUDIT_AFTER    = 3;
const ANTISPAM_AUDIT_EVERY    = 3600;
const ANTISPAM_KEEP_SECONDS   = 172800;
const ANTISPAM_EDIT_GAP       = 5;

function antispamOn(array $cfg): bool { return ($cfg['antispam_enabled'] ?? '1') === '1'; }

function antispamCaptchaAfter(array $cfg): int { return max(0, min(50, (int)($cfg['antispam_captcha_after'] ?? 3))); }

function antispamGuestCaptcha(array $cfg): bool { return ($cfg['antispam_guest_captcha'] ?? '1') === '1'; }

function antispamStaffExemptOn(array $cfg): bool { return ($cfg['antispam_staff_exempt'] ?? '1') === '1'; }

function antispamNewDays(array $cfg): int { return max(0, min(90, (int)($cfg['antispam_new_days'] ?? 3))); }

function antispamNewFactor(array $cfg): int { return max(1, min(10, (int)($cfg['antispam_new_factor'] ?? 2) ?: 2)); }

function antispamNewLinksOn(array $cfg): bool { return ($cfg['antispam_new_links'] ?? '1') === '1'; }

function antispamDupSeconds(array $cfg): int { return max(0, min(86400, (int)($cfg['antispam_dup_seconds'] ?? 600))); }

function antispamPmLimits(array $cfg, bool $newAccount): array
{
    $sfx = $newAccount ? '_new' : '';
    $d = $newAccount ? [2, 4] : [8, 20];
    return ['hour' => max(0, min(1000, (int)($cfg['antispam_pm_new_hour' . $sfx] ?? $d[0]))),
            'day'  => max(0, min(10000, (int)($cfg['antispam_pm_new_day' . $sfx] ?? $d[1])))];
}

function antispamPmSpread(array $cfg): int { return max(0, min(50, (int)($cfg['antispam_pm_spread'] ?? 2))); }

function antispamParseSteps(string $raw): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', trim($raw)) ?: [] as $p) {
        if ($p === '' || !ctype_digit($p)) continue;
        $out[] = max(1, min(ANTISPAM_STEP_MAX, (int)$p));
        if (count($out) >= ANTISPAM_STEPS_MAX) break;
    }
    return $out;
}

function antispamLadder(array $cfg, string $ctx, bool $newAccount = false): array
{
    $d = ANTISPAM_DEFAULTS[$ctx] ?? [3, [30, 60, 120, 300], 600];
    $burst = max(0, min(ANTISPAM_BURST_MAX, (int)($cfg['antispam_' . $ctx . '_burst'] ?? $d[0])));
    $raw = $cfg['antispam_' . $ctx . '_steps'] ?? null;
    $steps = $raw === null ? $d[1] : antispamParseSteps((string)$raw);
    $reset = max(ANTISPAM_RESET_MIN, min(ANTISPAM_RESET_MAX, (int)($cfg['antispam_' . $ctx . '_reset'] ?? $d[2]) ?: $d[2]));
    $floor = $ctx === 'shout' ? shoutFloodSeconds($cfg) : 0;
    if ($newAccount) {
        $f = antispamNewFactor($cfg);
        $steps = array_map(fn(int $s): int => min(ANTISPAM_STEP_MAX, $s * $f), $steps);
        $reset = min(ANTISPAM_RESET_MAX, $reset * $f);
    }
    return ['burst' => $burst, 'steps' => array_values($steps), 'reset' => $reset, 'floor' => $floor];
}

function antispamPauseBefore(array $lad, int $k): int
{
    if ($k <= $lad['burst'] || !$lad['steps']) return 0;
    $i = min($k - $lad['burst'] - 1, count($lad['steps']) - 1);
    return max((int)$lad['steps'][$i], (int)$lad['floor']);
}

function antispamAtTop(array $lad, int $k): bool
{
    return $lad['steps'] && $k >= $lad['burst'] + count($lad['steps']);
}

function antispamSubject(?array $me, string $ip = ''): array
{
    $uid = (int)($me['id'] ?? 0);
    if ($uid > 0) return ['key' => 'u:' . $uid, 'uid' => $uid, 'guest' => false, 'user' => $me, 'ip' => $ip];
    $bucket = $ip !== '' ? ipBucket($ip) : '0.0.0.0';
    return ['key' => mb_substr('g:' . $bucket, 0, 64), 'uid' => 0, 'guest' => true, 'user' => null, 'ip' => $ip];
}

function antispamIsStaff(PDO $db, array $cfg, int $uid): bool
{
    return $uid > 0 && antispamStaffExemptOn($cfg)
        && userIdHasPermission($db, $cfg, $uid, 'panel.access');
}

function antispamAccountAge(PDO $db, int $uid): ?int
{
    if ($uid <= 0) return null;
    $st = $db->prepare("SELECT TIMESTAMPDIFF(SECOND, created_at, NOW()) FROM users WHERE id = ?");
    $st->execute([$uid]);
    $v = $st->fetchColumn();
    return ($v === false || $v === null) ? null : (int)$v;
}

function antispamIsNew(PDO $db, array $cfg, array $subject): bool
{
    $days = antispamNewDays($cfg);
    if ($days <= 0 || !empty($subject['guest']) || (int)$subject['uid'] <= 0) return false;
    if (antispamIsStaff($db, $cfg, (int)$subject['uid'])) return false;
    $age = antispamAccountAge($db, (int)$subject['uid']);
    return $age !== null && $age < $days * 86400;
}

function antispamWrittenNew(PDO $db, array $cfg, int $authorId, $ageAtWrite): bool
{
    if (!antispamOn($cfg) || !antispamNewLinksOn($cfg) || $authorId <= 0) return false;
    $days = antispamNewDays($cfg);
    if ($days <= 0 || $ageAtWrite === null || $ageAtWrite === '' || !is_numeric($ageAtWrite)) return false;
    if ((int)$ageAtWrite >= $days * 86400) return false;
    return !antispamIsStaff($db, $cfg, $authorId);
}

function antispamLinksTextNow(PDO $db, array $cfg, ?array $me): bool
{
    if (!antispamOn($cfg) || !antispamNewLinksOn($cfg) || (int)($me['id'] ?? 0) <= 0) return false;
    return antispamIsNew($db, $cfg, antispamSubject($me));
}

function antispamAgeAt(?string $accountCreated, ?string $writtenAt): ?int
{
    if ($accountCreated === null || $accountCreated === '' || $writtenAt === null || $writtenAt === '') return null;
    $a = strtotime($accountCreated);
    $w = strtotime($writtenAt);
    return ($a === false || $w === false) ? null : $w - $a;
}

function antispamFingerprint(?string $text): string
{
    if ($text === null) return '';
    if (class_exists('Normalizer')) {
        $n = Normalizer::normalize($text, Normalizer::FORM_KC);
        if (is_string($n)) $text = $n;
    }
    $text = (string)preg_replace('/[\p{Cf}\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u', '', $text);
    $t = mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $text)), 'UTF-8');
    if (mb_strlen($t, 'UTF-8') < ANTISPAM_DUP_MIN_CHARS) return '';
    return substr(hash('sha256', $t), 0, 16);
}

function antispamTimeText(int $s): string
{
    $s = max(1, $s);
    $u = fn(string $k): string => __('api.antispam.u_' . $k);
    if ($s < 60) return $s . ' ' . $u('s');
    if ($s < 3600) {
        $m = intdiv($s, 60); $r = $s % 60;
        return $m . ' ' . $u('min') . ($r ? ' ' . $r . ' ' . $u('s') : '');
    }
    $h = intdiv($s, 3600); $m = (int)ceil(($s % 3600) / 60);
    if ($m === 60) { $h++; $m = 0; }
    return $h . ' ' . $u('h') . ($m ? ' ' . $m . ' ' . $u('min') : '');
}

function antispamRefusal(array $cfg, string $kind, string $ctx, array $vars = []): array
{
    $seconds = max(0, (int)($vars['seconds'] ?? 0));
    $time = $seconds > 0 ? antispamTimeText($seconds) : '';
    $t = fn(string $key, array $v = []): string => __($key, $v);
    $status = 429;
    $error = 'antispam_' . $kind;
    $key = 'api.antispam.' . $kind;
    $v = $vars + ['time' => $time];
    switch ($kind) {
        case 'wait':
            $key = 'api.antispam.wait_' . (($vars['mode'] ?? 'write') === 'edit' ? 'edit' : $ctx);
            break;
        case 'captcha':
            $status = 428;
            $error = !empty($vars['failed']) ? 'captcha_failed' : 'captcha_required';
            $key = !empty($vars['failed']) ? 'api.antispam.captcha_failed' : (!empty($vars['guest']) ? 'api.antispam.captcha_guest' : 'api.antispam.captcha');
            break;
        case 'duplicate':
            $status = 409;
            break;
        case 'spread':
            $status = 429;
            break;
        case 'conversations':
            $key = 'api.antispam.conversations_' . (($vars['per'] ?? 'hour') === 'day' ? 'day' : 'hour') . (!empty($vars['new']) ? '_new' : '');
            break;
        case 'unavailable':
            $status = 503;
            break;
    }
    $plain = array_filter($vars, fn($x) => is_scalar($x));
    $body = [
        'success'     => false,
        'error'       => $error,
        'message'     => $t($key, $v),
        'antispam'    => ['kind' => $kind, 'context' => $ctx, 'seconds' => $seconds,
                          'tpl' => $seconds > 0 ? $t($key, ['time' => '{time}'] + $vars) : '',
                          'key' => $key, 'vars' => (object)$plain],
    ];
    if ($seconds > 0) $body['retry_after'] = $seconds;
    if ($kind === 'captcha') {
        $body['captcha_required'] = true;
        if (captchaConfigured($cfg)) {
            $body['captcha'] = ['provider' => captchaProvider($cfg), 'site_key' => captchaSiteKey($cfg)];
        }
    }
    if ($seconds > 0 && PHP_SAPI !== 'cli' && !headers_sent()) header('Retry-After: ' . $seconds);
    return ['ok' => false, 'kind' => $kind, 'status' => $status, 'seconds' => $seconds, 'body' => $body];
}

function antispamCheck(PDO $db, array $cfg, string $ctx, array $subject, ?string $text = null, array $opts = []): array
{
    try {
        return antispamCheckAsked($db, $cfg, $ctx, $subject, $text, $opts);
    } catch (\Throwable $e) {
        error_log('[antispam] ' . $ctx . ' ' . ($subject['key'] ?? '?') . ': ' . $e->getMessage());
        return antispamRefusal($cfg, 'unavailable', $ctx);
    }
}

function antispamCaptchaAhead(PDO $db, array $cfg, string $ctx, array $subject, array $input): ?bool
{
    $token = captchaTokenFromInput($input);
    if ($token === '' || !captchaConfigured($cfg)) return null;
    $st = $db->prepare("SELECT captcha FROM antispam_state WHERE context = ? AND subject = ?");
    $st->execute([$ctx, (string)$subject['key']]);
    return (int)$st->fetchColumn() === 1 ? verifyCaptcha($token, $cfg) : null;
}

function antispamCheckAsked(PDO $db, array $cfg, string $ctx, array $subject, ?string $text, array $opts): array
{
    if (!in_array($ctx, ANTISPAM_CONTEXTS, true)) return antispamRefusal($cfg, 'unavailable', $ctx);
    $mode = ($opts['mode'] ?? 'write') === 'edit' ? 'edit' : 'write';
    $on = antispamOn($cfg);
    $guest = !empty($subject['guest']);
    $uid = (int)($subject['uid'] ?? 0);
    $captchaOn = captchaConfigured($cfg);
    $exempt = $on && !$guest && antispamIsStaff($db, $cfg, $uid);
    $isNew = $on && !$exempt && antispamIsNew($db, $cfg, $subject);
    $lad = antispamLadder($cfg, $ctx, $isNew);
    $counts = $ctx !== 'message' || !empty($opts['new']);
    if (!$on) $lad = ['burst' => 0, 'steps' => $lad['floor'] > 0 ? [$lad['floor']] : [], 'reset' => ANTISPAM_RESET_MAX, 'floor' => $lad['floor']];
    $pacing = $mode === 'write' && $counts && (($on && !$exempt) || (!$on && $lad['floor'] > 0));
    $keepLast = $mode === 'write' && $ctx === 'shout' && !$pacing;
    $keepEdit = $mode === 'edit' && $ctx === 'shout';
    $guestCaptcha = $mode === 'write' && $guest && antispamGuestCaptcha($cfg) && $captchaOn && in_array($ctx, ANTISPAM_GUEST_CONTEXTS, true);
    $escalate = $pacing && $on && !$exempt && $captchaOn && antispamCaptchaAfter($cfg) > 0;
    $dupOn = $mode === 'write' && $on && in_array($ctx, ANTISPAM_DUP_CONTEXTS, true) && antispamDupSeconds($cfg) > 0;
    $fp = $dupOn ? antispamFingerprint($text) : '';
    $target = mb_substr((string)($opts['target'] ?? ''), 0, 24);
    $convLimits = $ctx === 'message' && $mode === 'write' && $on && !$exempt && !empty($opts['new']) && $uid > 0;
    $editGap = $mode === 'edit' ? max(0, (int)($opts['edit_gap'] ?? ANTISPAM_EDIT_GAP)) : 0;
    if ($mode === 'edit' && (!$on || $exempt)) $editGap = (!$on && $ctx === 'shout') ? $lad['floor'] : 0;

    if (!$pacing && !$keepLast && !$keepEdit && !$guestCaptcha && !$escalate && $fp === '' && $editGap <= 0 && !$convLimits) {
        return ['ok' => true, 'ticket' => null];
    }

    $verified = !empty($opts['captcha_ok']) || ($opts['captcha'] ?? null) === true;
    $tokenBad = ($opts['captcha'] ?? null) === false;
    if (!$verified && !array_key_exists('captcha', $opts) && ($guestCaptcha || $escalate) && $mode === 'write') {
        $input = (array)($opts['input'] ?? []);
        $token = captchaTokenFromInput($input);
        if ($token !== '') {
            $verify = $opts['verify'] ?? null;
            $verified = is_callable($verify) ? (bool)$verify($token) : verifyCaptcha($token, $cfg);
            $tokenBad = !$verified;
        }
    }

    $own = !$db->inTransaction();
    try {
        if ($own) $db->beginTransaction();
        $now = (int)$db->query("SELECT UNIX_TIMESTAMP()")->fetchColumn();
        antispamLockRow($db, $ctx, (string)$subject['key'], $now);
        $st = $db->prepare("SELECT * FROM antispam_state WHERE context = ? AND subject = ? FOR UPDATE");
        $st->execute([$ctx, $subject['key']]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('antispam: no state row');
        $prev = $row;
        $s = [
            'level'    => (int)$row['level'],    'last_at' => (int)$row['last_at'],
            'top_hits' => (int)$row['top_hits'], 'captcha' => (int)$row['captcha'], 'refused' => (int)$row['refused'],
            'edit_at'  => (int)$row['edit_at'],  'recent'  => antispamRecentDecode((string)$row['recent']),
        ];
        if ($s['last_at'] > 0 && $now - $s['last_at'] >= $lad['reset']) {
            $s['level'] = 0; $s['top_hits'] = 0; $s['captcha'] = 0;
        }
        $win = antispamDupSeconds($cfg);
        $s['recent'] = array_values(array_filter($s['recent'], fn(array $e): bool => $now - (int)$e[1] < max($win, 1)));

        $refuse = function (array $refusal) use ($db, $cfg, $ctx, $subject, &$s, $now, $own): array {
            $s['refused']++;
            antispamSave($db, $ctx, (string)$subject['key'], $s, $now);
            if ($s['refused'] >= ANTISPAM_AUDIT_AFTER) antispamAuditMaybe($db, $cfg, $ctx, $subject, $s, $now, (string)$refusal['kind']);
            if ($own) $db->commit();
            return $refusal;
        };

        if ($mode === 'edit') {
            if ($editGap > 0 && $s['edit_at'] > 0 && $now - $s['edit_at'] < $editGap) {
                return $refuse(antispamRefusal($cfg, 'wait', $ctx, ['seconds' => $editGap - ($now - $s['edit_at']), 'mode' => 'edit']));
            }
            $s['edit_at'] = $now;
            $rev = antispamSave($db, $ctx, (string)$subject['key'], $s, $now);
            if ($own) $db->commit();
            return ['ok' => true, 'ticket' => antispamTicket($ctx, $subject, $prev, $rev, !$own)];
        }

        if ($pacing && $s['last_at'] > 0) {
            $until = $s['last_at'] + antispamPauseBefore($lad, $s['level'] + 1);
            if ($until > $now) {
                if ($on && antispamAtTop($lad, $s['level'] + 1)) {
                    $s['top_hits']++;
                    if ($escalate && $s['top_hits'] >= antispamCaptchaAfter($cfg)) $s['captcha'] = 1;
                }
                return $refuse(antispamRefusal($cfg, 'wait', $ctx, ['seconds' => $until - $now]));
            }
        }
        if ($convLimits) {
            $lim = antispamPmLimits($cfg, $isNew);
            foreach (['hour' => 3600, 'day' => 86400] as $per => $span) {
                if ($lim[$per] <= 0) continue;
                $started = antispamConversationsStarted($db, $uid, $span);
                if (count($started) >= $lim[$per]) {
                    $oldest = (int)$started[count($started) - $lim[$per]];
                    return $refuse(antispamRefusal($cfg, 'conversations', $ctx, ['seconds' => max(1, $oldest + $span - $now),
                        'per' => $per, 'n' => $lim[$per], 'new' => $isNew, 'days' => antispamNewDays($cfg)]));
                }
            }
        }
        if ($fp !== '') {
            $said = count(array_filter($s['recent'], fn(array $e): bool => (string)$e[0] === $fp && ($ctx !== 'message' || (string)($e[2] ?? '') === $target)));
            $long = $ctx === 'shout' || mb_strlen(trim((string)$text)) >= ANTISPAM_DUP_MIN_PROSE;
            if ($long && $said > ($ctx === 'message' && empty($opts['new']) ? 1 : 0)) return $refuse(antispamRefusal($cfg, 'duplicate', $ctx));
            if ($ctx === 'message' && !$exempt && ($spread = antispamPmSpread($cfg)) > 0) {
                $others = [];
                foreach ($s['recent'] as $e) if ((string)$e[0] === $fp && (string)($e[2] ?? '') !== $target) $others[(string)($e[2] ?? '')] = true;
                if (count($others) >= $spread) return $refuse(antispamRefusal($cfg, 'spread', $ctx));
            }
        }
        $need = $guestCaptcha || ($escalate && $s['captcha'] === 1);
        $solved = false;
        if ($need) {
            if (!$verified) {
                return $refuse(antispamRefusal($cfg, 'captcha', $ctx, ['failed' => $tokenBad, 'guest' => $guestCaptcha]));
            }
            $solved = true;
            if ($s['captcha'] === 1) {
                $s['level'] = max(0, min($s['level'], $lad['burst'] - 1));
                $s['top_hits'] = 0;
                $s['captcha'] = 0;
            }
        }
        if ($pacing) {
            if ($on) {
                $s['level']++;
                if (antispamAtTop($lad, $s['level'])) {
                    $s['top_hits']++;
                    if ($escalate && $s['top_hits'] >= antispamCaptchaAfter($cfg)) $s['captcha'] = 1;
                }
            } else {
                $s['level'] = 0;
            }
            $s['last_at'] = $now;
        } elseif ($keepLast) {
            $s['level'] = 0;
            $s['last_at'] = $now;
        }
        $s['refused'] = 0;
        if ($fp !== '') {
            $s['recent'][] = [$fp, $now, $target];
            $s['recent'] = array_slice($s['recent'], -ANTISPAM_RECENT_MAX);
        }
        $rev = antispamSave($db, $ctx, (string)$subject['key'], $s, $now);
        if ($own) $db->commit();
        if (($solved || $verified) && session_status() === PHP_SESSION_ACTIVE && empty($opts['captcha_ok'])) {
            onCaptchaSolved();
        }
        return ['ok' => true, 'ticket' => antispamTicket($ctx, $subject, $prev, $rev, !$own) + ['solved' => $solved, 'new_account' => $isNew]];
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) { try { $db->rollBack(); } catch (\Throwable $e2) {} }
        error_log('[antispam] ' . $ctx . ' ' . $subject['key'] . ': ' . $e->getMessage());
        return antispamRefusal($cfg, 'unavailable', $ctx);
    }
}

function antispamLockRow(PDO $db, string $ctx, string $key, int $now): void
{
    $db->prepare("INSERT INTO antispam_state (context, subject, updated_at) VALUES (?, ?, ?)
                  ON DUPLICATE KEY UPDATE rev = rev")
       ->execute([$ctx, $key, $now]);
}

function antispamRecentDecode(string $raw): array
{
    if ($raw === '') return [];
    $j = json_decode($raw, true);
    if (!is_array($j)) return [];
    $out = [];
    foreach ($j as $e) if (is_array($e) && isset($e[0], $e[1]) && is_string($e[0])) $out[] = [(string)$e[0], (int)$e[1], (string)($e[2] ?? '')];
    return $out;
}

function antispamSave(PDO $db, string $ctx, string $key, array $s, int $now): int
{
    $recent = $s['recent'] ? json_encode(array_values($s['recent']), JSON_UNESCAPED_SLASHES) : '';
    if (strlen($recent) > 1000) $recent = json_encode(array_slice(array_values($s['recent']), -6), JSON_UNESCAPED_SLASHES);
    $db->prepare("UPDATE antispam_state SET level = ?, last_at = ?, top_hits = ?, captcha = ?, refused = ?,
                         edit_at = ?, recent = ?, rev = rev + 1, updated_at = ? WHERE context = ? AND subject = ?")
       ->execute([min(65535, max(0, $s['level'])), max(0, $s['last_at']), min(65535, max(0, $s['top_hits'])),
                  $s['captcha'] ? 1 : 0, min(65535, max(0, $s['refused'])), max(0, $s['edit_at']), $recent, $now, $ctx, $key]);
    $st = $db->prepare("SELECT rev FROM antispam_state WHERE context = ? AND subject = ?");
    $st->execute([$ctx, $key]);
    return (int)$st->fetchColumn();
}

function antispamTicket(string $ctx, array $subject, array $prev, int $rev, bool $inTx): array
{
    return ['context' => $ctx, 'subject' => (string)$subject['key'], 'rev' => $rev, 'in_tx' => $inTx, 'prev' => $prev];
}

function antispamRelease(PDO $db, ?array $ticket): void
{
    if (!$ticket || !empty($ticket['in_tx'])) return;
    $p = (array)$ticket['prev'];
    try {
        $db->beginTransaction();
        $st = $db->prepare("SELECT rev FROM antispam_state WHERE context = ? AND subject = ? FOR UPDATE");
        $st->execute([$ticket['context'], $ticket['subject']]);
        if ((int)$st->fetchColumn() === (int)$ticket['rev']) {
            $db->prepare("UPDATE antispam_state SET level = ?, last_at = ?, top_hits = ?, captcha = ?, refused = ?,
                                 edit_at = ?, recent = ?, rev = rev + 1 WHERE context = ? AND subject = ?")
               ->execute([(int)$p['level'], (int)$p['last_at'], (int)$p['top_hits'], (int)$p['captcha'],
                          (int)$p['refused'], (int)$p['edit_at'], (string)$p['recent'], $ticket['context'], $ticket['subject']]);
        }
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) { try { $db->rollBack(); } catch (\Throwable $e2) {} }
        error_log('[antispam] release: ' . $e->getMessage());
    }
}

function antispamConversationsStarted(PDO $db, int $uid, int $seconds): array
{
    $st = $db->prepare("SELECT UNIX_TIMESTAMP(m.created_at) FROM user_messages m
                         WHERE m.sender_id = ? AND m.created_at >= NOW() - INTERVAL ? SECOND
                           AND NOT EXISTS (SELECT 1 FROM user_messages p WHERE p.thread_id = m.thread_id AND p.id < m.id)
                         ORDER BY m.id ASC");
    $st->execute([$uid, max(1, $seconds)]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
}

function antispamAuditMaybe(PDO $db, array $cfg, string $ctx, array $subject, array $s, int $now, string $kind): void
{
    antispamLockRow($db, '*', (string)$subject['key'], $now);
    $st = $db->prepare("SELECT last_at FROM antispam_state WHERE context = '*' AND subject = ? FOR UPDATE");
    $st->execute([$subject['key']]);
    $last = (int)$st->fetchColumn();
    if ($last > 0 && $now - $last < ANTISPAM_AUDIT_EVERY) return;
    $db->prepare("UPDATE antispam_state SET last_at = ?, updated_at = ? WHERE context = '*' AND subject = ?")->execute([$now, $now, $subject['key']]);
    $name = !empty($subject['guest']) ? substr((string)$subject['key'], 2) : (string)($subject['user']['username'] ?? ('#' . (int)$subject['uid']));
    auditLog($db, 'antispam.refuse', [
        'actor'       => !empty($subject['guest']) ? ['type' => 'user', 'id' => null, 'name' => 'guest']
                                                   : ['type' => 'user', 'id' => (int)$subject['uid'], 'name' => (string)($subject['user']['username'] ?? '')],
        'target_type' => 'antispam',
        'target_id'   => (string)$subject['key'],
        'with'        => ['name' => $name, 'n' => (int)$s['refused']],
        'detail'      => ['context' => $ctx, 'subject' => (string)$subject['key'], 'refused' => $s['refused'], 'kind' => $kind,
                          'level' => $s['level'], 'top_hits' => $s['top_hits'], 'captcha' => (bool)$s['captcha']],
    ]);
}

function antispamPrune(PDO $db, array $cfg): int
{
    $keep = max(ANTISPAM_KEEP_SECONDS, ...array_map(fn(string $ctx): int => antispamLadder($cfg, $ctx, true)['reset'], ANTISPAM_CONTEXTS));
    try {
        $st = $db->prepare("DELETE FROM antispam_state WHERE updated_at < UNIX_TIMESTAMP() - ? LIMIT 5000");
        $st->execute([$keep]);
        return $st->rowCount();
    } catch (\Throwable $e) {
        return 0;
    }
}

function antispamCaptchaAvailable(array $cfg): bool
{
    return captchaConfigured($cfg);
}
