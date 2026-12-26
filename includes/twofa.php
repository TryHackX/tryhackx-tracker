<?php
const TWOFA_DIGITS   = 6;
const TWOFA_PERIOD   = 30;
const TWOFA_WINDOW   = 1;
const TWOFA_RECOVERY_COUNT = 10;
const TWOFA_SETUP_TTL = 900;

function twofaFile(): string { return __DIR__ . '/../config/admin_2fa.json'; }

function twofaState(): array {
    $f = twofaFile();
    $d = [];
    $broken = false;
    if (file_exists($f)) {
        $raw = is_file($f) ? @file_get_contents($f) : false;
        $d = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($d) || !array_key_exists('enabled', $d)
            || (!empty($d['enabled']) && (!is_string($d['secret'] ?? null) || $d['secret'] === ''))) {
            $broken = true;
            $d = [];
            static $said = false;
            if (!$said) {
                $said = true;
                error_log('[2fa] ' . basename($f) . ' is not a two-factor state this panel wrote — treated as ON (fail-closed) until it is repaired or deleted');
            }
        }
    }
    return array_replace([
        'enabled' => false, 'secret' => '', 'recovery' => [], 'last_step' => 0,
        'confirmed_at' => 0, 'pending' => null,
    ], $d, ['broken' => $broken]);
}

function twofaStateWrite(array $s): bool {
    if (!empty($s['broken'])) return false;
    unset($s['broken']);
    $f = twofaFile();
    $tmp = $f . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) return false;
    @chmod($tmp, 0600);
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        foreach ([$f, dirname($f) . '/hash.txt', dirname($f)] as $like) {
            if ((int)@fileowner($like) > 0) { @chown($tmp, (int)fileowner($like)); @chgrp($tmp, (int)filegroup($like)); break; }
        }
    }
    return @rename($tmp, $f);
}

function twofaLocked(callable $fn): mixed {
    $h = @fopen(twofaFile() . '.lock', 'c');
    if ($h) @flock($h, LOCK_EX);
    try {
        return $fn();
    } finally {
        if ($h) { @flock($h, LOCK_UN); @fclose($h); }
    }
}

function twofaEnabled(): bool {
    $s = twofaState();
    return !empty($s['broken']) || (!empty($s['enabled']) && $s['secret'] !== '');
}

function twofaBase32Encode(string $bin): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $out = '';
    $bits = '';
    for ($i = 0, $n = strlen($bin); $i < $n; $i++) $bits .= str_pad(decbin(ord($bin[$i])), 8, '0', STR_PAD_LEFT);
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) < 5) $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        $out .= $alphabet[bindec($chunk)];
    }
    return $out;
}

function twofaBase32Decode(string $b32): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
    $bits = '';
    for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
        $p = strpos($alphabet, $b32[$i]);
        if ($p === false) continue;
        $bits .= str_pad(decbin($p), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) < 8) break;
        $out .= chr(bindec($byte));
    }
    return $out;
}

function twofaHotp(string $secretBin, int $counter, int $digits = TWOFA_DIGITS): string {
    $bin = pack('J', $counter);
    $hash = hash_hmac('sha1', $bin, $secretBin, true);
    $offset = ord($hash[19]) & 0x0F;
    $part = ((ord($hash[$offset]) & 0x7F) << 24)
          | ((ord($hash[$offset + 1]) & 0xFF) << 16)
          | ((ord($hash[$offset + 2]) & 0xFF) << 8)
          | (ord($hash[$offset + 3]) & 0xFF);
    return str_pad((string)($part % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

function twofaVerifyCode(string $secretB32, string $code, ?int $now = null, int $window = TWOFA_WINDOW): ?int {
    $code = preg_replace('/\D/', '', (string)$code);
    if (strlen($code) !== TWOFA_DIGITS) return null;
    $now = $now ?? time();
    $step = intdiv($now, TWOFA_PERIOD);
    $bin = twofaBase32Decode($secretB32);
    if ($bin === '') return null;
    for ($d = -$window; $d <= $window; $d++) {
        if (hash_equals(twofaHotp($bin, $step + $d), $code)) return $step + $d;
    }
    return null;
}

function twofaAppCode(string $code): ?string {
    $code = preg_replace('/[\s-]/', '', $code);
    return preg_match('/^\d{6}$/', $code) ? $code : null;
}

function twofaCodeTries(array $cfg): int { return max(3, min(100, (int)($cfg['twofa_code_tries'] ?? 10))); }

function twofaTry(PDO $db, array $cfg, string $code): string {
    $app = twofaAppCode($code);
    if ($app === null) return twofaUseRecovery($code) !== null ? 'recovery' : 'wrong';
    if (rateLimitAllow('twofa_code', 'panel', twofaCodeTries($cfg), 900)) return twofaCheck($app) ? 'app' : 'wrong';
    register_shutdown_function(static function () use ($db, $cfg): void {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        $first = twofaLocked(static function (): bool {
            $s = twofaState();
            if (time() - (int)($s['warned_at'] ?? 0) < 86400) return false;
            return twofaStateWrite(['warned_at' => time()] + $s);
        });
        if (!$first) return;
        auditLog($db, 'login.2fa_fail', ['ok' => false, 'say' => 'login.2fa_fail.panel', 'with' => ['n' => twofaCodeTries($cfg)]]);
        twofaTellGuessed($db, $cfg, ownerToTell($db, $cfg), 'panel');
    });
    return 'locked';
}

function twofaTellGuessed(PDO $db, array $cfg, array $user, string $where): void {
    $lang = recipientLang($cfg, $user);
    $title = langFor($lang, 'notify.twofa_guessed_' . $where);
    $body = langFor($lang, 'notify.twofa_guessed_body', ['n' => twofaCodeTries($cfg)]);
    if (!empty($user['id'])) userNotify($db, (int)$user['id'], 'account', $title, $body);
    userNotifyMail($db, $cfg, $user, ($cfg['site_name'] ?? 'Tracker') . ' — ' . $title, $body, ['title' => $title, 'transactional' => true, 'lang' => $lang]);
}

function twofaCheck(string $code, ?int $now = null): bool {
    return (bool)twofaLocked(function () use ($code, $now): bool {
        $s = twofaState();
        if (!empty($s['broken']) || empty($s['enabled']) || $s['secret'] === '') return false;
        $step = twofaVerifyCode((string)$s['secret'], $code, $now);
        if ($step === null) return false;
        if ($step <= (int)$s['last_step']) return false;
        $s['last_step'] = $step;
        twofaStateWrite($s);
        return true;
    });
}

function twofaMakeRecovery(): array {
    $plain = [];
    $hashes = [];
    for ($i = 0; $i < TWOFA_RECOVERY_COUNT; $i++) {
        $alphabet = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
        $c = '';
        for ($j = 0; $j < 10; $j++) $c .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        $c = substr($c, 0, 5) . '-' . substr($c, 5);
        $plain[] = $c;
        $hashes[] = hash('sha256', twofaNormalizeRecovery($c));
    }
    return ['plain' => $plain, 'hashes' => $hashes];
}

function twofaNormalizeRecovery(string $c): string {
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c));
}

function twofaUseRecovery(string $code): ?int {
    return twofaLocked(function () use ($code): ?int {
        $s = twofaState();
        if (!empty($s['broken']) || empty($s['enabled'])) return null;
        $want = hash('sha256', twofaNormalizeRecovery($code));
        $left = [];
        $found = false;
        foreach ((array)$s['recovery'] as $h) {
            if (!$found && hash_equals((string)$h, $want)) { $found = true; continue; }
            $left[] = $h;
        }
        if (!$found) return null;
        $s['recovery'] = $left;
        twofaStateWrite($s);
        return count($left);
    });
}

function twofaRecoveryLeft(): int { return count((array)twofaState()['recovery']); }

function twofaOtpauthUri(array $cfg, string $secretB32): string {
    $issuer = trim((string)($cfg['site_name'] ?? 'Tracker'));
    if ($issuer === '') $issuer = 'Tracker';
    $account = trim((string)($cfg['admin_username'] ?? 'admin'));
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
         . '?secret=' . $secretB32
         . '&issuer=' . rawurlencode($issuer)
         . '&algorithm=SHA1&digits=' . TWOFA_DIGITS . '&period=' . TWOFA_PERIOD;
}

function twofaBeginSetup(array $cfg): array {
    $secret = twofaBase32Encode(random_bytes(20));
    $rec = twofaMakeRecovery();
    $s = twofaState();
    $s['pending'] = ['secret' => $secret, 'recovery' => $rec['hashes'], 'at' => time()];
    if (!twofaStateWrite($s)) return ['error' => __('api.twofa.state_write_failed', ['file' => basename(twofaFile())])];
    return [
        'secret' => $secret,
        'secret_grouped' => trim(chunk_split($secret, 4, ' ')),
        'uri' => twofaOtpauthUri($cfg, $secret),
        'recovery' => $rec['plain'],
    ];
}

function twofaConfirmSetup(string $code): array {
    $s = twofaState();
    $p = is_array($s['pending'] ?? null) ? $s['pending'] : null;
    if (!$p) return ['error' => __('api.twofa.nothing_pending')];
    if (time() - (int)($p['at'] ?? 0) > TWOFA_SETUP_TTL) {
        $s['pending'] = null;
        twofaStateWrite($s);
        return ['error' => __('api.twofa.setup_expired')];
    }
    $step = twofaVerifyCode((string)$p['secret'], $code);
    if ($step === null) {
        return ['error' => __('api.twofa.confirm_code_wrong')];
    }
    $s['enabled'] = true;
    $s['secret'] = (string)$p['secret'];
    $s['recovery'] = (array)$p['recovery'];
    $s['last_step'] = $step;
    $s['confirmed_at'] = time();
    $s['pending'] = null;
    if (!twofaStateWrite($s)) return ['error' => __('api.twofa.setup_save_failed')];
    return ['ok' => true];
}

function twofaDisable(): bool {
    return twofaStateWrite(['enabled' => false, 'secret' => '', 'recovery' => [], 'last_step' => 0,
                            'confirmed_at' => 0, 'pending' => null]);
}

function twofaRegenerateRecovery(): array {
    $s = twofaState();
    if (empty($s['enabled'])) return ['error' => __('api.twofa.not_on')];
    $rec = twofaMakeRecovery();
    $s['recovery'] = $rec['hashes'];
    if (!twofaStateWrite($s)) return ['error' => __('api.twofa.recovery_save_failed')];
    return ['recovery' => $rec['plain']];
}

function twofaSyncSetting(PDO $db, array &$cfg): void {
    if (!empty(twofaState()['broken'])) return;
    $want = twofaEnabled() ? '1' : '0';
    if ((string)($cfg['admin_2fa_enabled'] ?? '0') === $want) return;
    try {
        setSettings($db, ['admin_2fa_enabled' => $want]);
        $cfg['admin_2fa_enabled'] = $want;
    } catch (\Throwable $e) {}
}
