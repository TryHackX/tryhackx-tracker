<?php
require_once __DIR__ . '/twofa.php';

const USER2FA_SETUP_TTL = 900;

function user2faFeatureEnabled(array $cfg): bool { return (($cfg['user_2fa_enabled'] ?? '0') === '1'); }

function user2faRequirement(array $cfg): string
{
    if (!user2faFeatureEnabled($cfg)) return 'off';
    $v = (string)($cfg['user_2fa_required'] ?? 'off');
    return in_array($v, ['off', 'panel', 'all'], true) ? $v : 'off';
}

function user2faRow(PDO $db, int $userId): ?array
{
    try {
        $st = $db->prepare("SELECT * FROM user_twofa WHERE user_id = ?");
        $st->execute([$userId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (\Throwable $e) { return null; }
}

function user2faEnabled(PDO $db, int $userId): bool
{
    $r = user2faRow($db, $userId);
    return $r !== null && (int)$r['enabled'] === 1 && (string)$r['secret'] !== '';
}

function user2faRecoveryLeft(PDO $db, int $userId): int
{
    $r = user2faRow($db, $userId);
    if (!$r || (int)$r['enabled'] !== 1) return 0;
    $codes = json_decode((string)($r['recovery'] ?? '[]'), true);
    return is_array($codes) ? count($codes) : 0;
}

function user2faBeginSetup(PDO $db, array $cfg, array $user): array
{
    $secret = twofaBase32Encode(random_bytes(20));
    $db->prepare("DELETE FROM user_twofa WHERE user_id = ? AND enabled = 0")->execute([(int)$user['id']]);
    $st = $db->prepare("INSERT IGNORE INTO user_twofa (user_id, secret) VALUES (?, ?)");
    $st->execute([(int)$user['id'], $secret]);
    if ($st->rowCount() !== 1) return ['error' => 'already_on'];
    return [
        'secret' => $secret,
        'uri'    => user2faOtpauthUri($cfg, (string)$user['username'], $secret),
        'expires_in' => USER2FA_SETUP_TTL,
    ];
}

function user2faOtpauthUri(array $cfg, string $username, string $secretB32): string
{
    $issuer = trim((string)($cfg['site_name'] ?? 'Tracker'));
    if ($issuer === '') $issuer = 'Tracker';
    $label = rawurlencode($issuer) . ':' . rawurlencode($username);
    return 'otpauth://totp/' . $label . '?secret=' . $secretB32
         . '&issuer=' . rawurlencode($issuer)
         . '&algorithm=SHA1&digits=' . TWOFA_DIGITS . '&period=' . TWOFA_PERIOD;
}

function user2faConfirmSetup(PDO $db, int $userId, string $code): array
{
    $r = user2faRow($db, $userId);
    if (!$r || (string)$r['secret'] === '') return ['ok' => false, 'error' => 'no_setup'];
    if ((int)$r['enabled'] === 1)           return ['ok' => false, 'error' => 'already_on'];
    if (strtotime((string)$r['created_at']) < time() - USER2FA_SETUP_TTL - 3600) {
        return ['ok' => false, 'error' => 'setup_expired'];
    }
    $step = twofaVerifyCode((string)$r['secret'], $code);
    if ($step === null) return ['ok' => false, 'error' => 'bad_code'];

    $rec = twofaMakeRecovery();
    $db->prepare("UPDATE user_twofa SET enabled = 1, recovery = ?, last_step = ?, confirmed_at = NOW() WHERE user_id = ?")
       ->execute([json_encode($rec['hashes']), $step, $userId]);
    return ['ok' => true, 'error' => null, 'recovery' => $rec['plain']];
}

function user2faVerify(PDO $db, int $userId, string $code): bool
{
    $r = user2faRow($db, $userId);
    if (!$r || (int)$r['enabled'] !== 1) return false;
    $code = trim($code);
    if ($code === '') return false;

    $app = twofaAppCode($code);
    if ($app !== null) {
        $step = twofaVerifyCode((string)$r['secret'], $app);
        if ($step === null || ($r['last_step'] !== null && $step <= (int)$r['last_step'])) return false;
        $st = $db->prepare("UPDATE user_twofa SET last_step = ?, last_used_at = NOW()
                             WHERE user_id = ? AND enabled = 1 AND (last_step IS NULL OR last_step < ?)");
        $st->execute([$step, $userId, $step]);
        return $st->rowCount() === 1;
    }

    $codes = json_decode((string)($r['recovery'] ?? '[]'), true);
    if (!is_array($codes) || !$codes) return false;
    $want = hash('sha256', twofaNormalizeRecovery($code));
    $left = [];
    $found = false;
    foreach ($codes as $c) {
        if (!$found && is_string($c) && hash_equals($c, $want)) { $found = true; continue; }
        $left[] = $c;
    }
    if (!$found) return false;
    $st = $db->prepare("UPDATE user_twofa SET recovery = ?, last_used_at = NOW() WHERE user_id = ? AND enabled = 1 AND recovery = ?");
    $st->execute([json_encode($left), $userId, (string)$r['recovery']]);
    return $st->rowCount() === 1;
}

function user2faTry(PDO $db, array $cfg, array $user, string $code): string
{
    $id = (int)$user['id'];
    $app = twofaAppCode($code) !== null;
    if (!$app || rateLimitAllow('twofa_code', 'u' . $id, twofaCodeTries($cfg), 900)) {
        return !user2faVerify($db, $id, $code) ? 'wrong' : ($app ? 'app' : 'recovery');
    }
    register_shutdown_function(static function () use ($db, $cfg, $user, $id): void {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        $st = $db->prepare("UPDATE user_twofa SET warned_at = NOW() WHERE user_id = ? AND (warned_at IS NULL OR warned_at < NOW() - INTERVAL 1 DAY)");
        $st->execute([$id]);
        if ($st->rowCount() !== 1) return;
        auditLog($db, 'login.2fa_fail', ['ok' => false, 'target_type' => 'user', 'target_id' => $user['username'], 'say' => 'login.2fa_fail.account', 'with' => ['n' => twofaCodeTries($cfg)]]);
        twofaTellGuessed($db, $cfg, $user, 'account');
    });
    return 'locked';
}

function user2faDisable(PDO $db, int $userId): bool
{
    try {
        $db->prepare("DELETE FROM user_twofa WHERE user_id = ?")->execute([$userId]);
        return true;
    } catch (\Throwable $e) { return false; }
}

function user2faRegenerateRecovery(PDO $db, int $userId): array
{
    $rec = twofaMakeRecovery();
    $db->prepare("UPDATE user_twofa SET recovery = ? WHERE user_id = ? AND enabled = 1")
       ->execute([json_encode($rec['hashes']), $userId]);
    return $rec['plain'];
}

function user2faRequiredFor(PDO $db, array $cfg, array $user): array
{
    $mode = user2faRequirement($cfg);
    if ($mode === 'off') return ['required' => false, 'why' => null];
    if ($mode === 'all') return ['required' => true, 'why' => 'all'];
    $panel = userIdHasPermission($db, $cfg, (int)$user['id'], 'panel.access');
    return ['required' => (bool)$panel, 'why' => $panel ? 'panel' : null];
}
