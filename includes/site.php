<?php

function versionShown(array $cfg, bool $inPanel): bool {
    $mode = (string)($cfg['version_display'] ?? 'panel');
    if (!in_array($mode, ['none', 'public', 'panel', 'both'], true)) $mode = 'panel';
    if ($mode === 'none') return false;
    if ($mode === 'both') return true;
    return $mode === ($inPanel ? 'panel' : 'public');
}

function transparencyEnabled(array $cfg): bool { return (string)($cfg['transparency_enabled'] ?? '1') === '1'; }

function perPageOptions(array $cfg, string $words): string {
    $now = max(5, min(200, (int)($cfg['items_per_page'] ?? 25) ?: 25));
    $all = array_unique([15, 25, 50, 100, 200, $now]);
    sort($all);
    return implode('', array_map(static fn(int $n): string => '<option value="' . $n . '"' . ($n === $now ? ' selected' : '') . '>' . _h($words, ['n' => $n]) . '</option>', $all));
}

function listPage(int $total, int $page, int $perPage): array {
    $pages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($page, $pages));
    return [$page, $pages, ($page - 1) * $perPage];
}

function assetVer(string $relPath): string {
    $full = __DIR__ . '/../' . ltrim($relPath, '/');
    $mtime = @filemtime($full);
    return '?v=' . ($mtime !== false ? $mtime : date('Ymd'));
}

function formatUptime(int $seconds): string {
    if ($seconds <= 0) return '0 s';
    $days  = intdiv($seconds, 86400);
    $hours = intdiv($seconds % 86400, 3600);
    $mins  = intdiv($seconds % 3600, 60);
    $secs  = $seconds % 60;
    $parts = [];
    if ($days  > 0) $parts[] = $days . ' d';
    if ($hours > 0) $parts[] = $hours . ' h';
    if ($mins  > 0) $parts[] = $mins . ' min';
    if ($secs  > 0 || empty($parts)) $parts[] = $secs . ' s';
    return implode(', ', $parts);
}

function maskName(string $name): string {
    $words = preg_split('/\s+/', trim($name));
    $masked = [];
    foreach ($words as $w) {
        if (mb_strlen($w) <= 2) {
            $masked[] = mb_substr($w, 0, 1) . '...';
        } else {
            $masked[] = mb_substr($w, 0, 1) . '...' . mb_substr($w, -1);
        }
    }
    return implode(' ', $masked);
}

function maskEmail(string $email): string {
    $parts = explode('@', $email, 2);
    if (count($parts) !== 2) return '***';
    $user = $parts[0];
    $domain = $parts[1];
    $dotPos = strrpos($domain, '.');
    if ($dotPos === false) return mb_substr($user, 0, 1) . '...@***';
    $domName = substr($domain, 0, $dotPos);
    $domExt = substr($domain, $dotPos);
    $mUser = mb_strlen($user) <= 2 ? mb_substr($user, 0, 1) . '...' : mb_substr($user, 0, 1) . '...' . mb_substr($user, -1);
    $mDom = mb_strlen($domName) <= 2 ? mb_substr($domName, 0, 1) . '...' : mb_substr($domName, 0, 1) . '...' . mb_substr($domName, -1);
    return $mUser . '@' . $mDom . $domExt;
}

function generateUnsubscribeToken(string $email, string $secret): string {
    return hash_hmac('sha256', $email, $secret);
}

function verifyUnsubscribeToken(mixed $email, mixed $token, string $secret): bool {
    if (!is_string($email) || !is_string($token) || $email === '' || $token === '') return false;
    if (trim($secret) === '') return false;
    return hash_equals(generateUnsubscribeToken($email, $secret), $token);
}

function getUnsubscribeUrl(string $email, array $cfg): string {
    $token = generateUnsubscribeToken($email, $cfg['hmac_secret'] ?? '');
    return ($cfg['site_url'] ?? '') . '?action=unsubscribe&email=' . urlencode($email) . '&token=' . $token;
}

function siteRoutes(): array {
    return [
        'home'         => 'templates/pages/home.php',
        'info'         => 'templates/pages/info.php',
        'tos'          => 'templates/pages/tos.php',
        'report'       => 'templates/pages/report.php',
        'status'       => 'templates/pages/status.php',
        'transparency' => 'templates/pages/transparency.php',
        'unsubscribe'  => 'templates/pages/unsubscribe.php',
        'stats'        => 'templates/pages/stats.php',
        'whitelist'    => 'templates/pages/whitelist.php',
        'login'        => 'templates/pages/login.php',
        'register'     => 'templates/pages/register.php',
        'account'      => 'templates/pages/account.php',
        'reset'        => 'templates/pages/reset.php',
        'verify'       => 'templates/pages/verify.php',
        'emailchange'  => 'templates/pages/emailchange.php',
        'notme'        => 'templates/pages/notme.php',
        'deleteaccount' => 'templates/pages/deleteaccount.php',
        'search'       => 'templates/pages/search.php',
        'shoutbox'     => 'templates/pages/shoutbox.php',
        'emotes'       => 'templates/pages/emotes.php',
        'tags'         => 'templates/pages/tags.php',
        'u'            => 'templates/pages/profile.php',
        'apidocs'      => 'templates/pages/apidocs.php',
    ];
}

function obfuscateEmail(string $email): string {
    $codes = [];
    for ($i = 0; $i < strlen($email); $i++) {
        $codes[] = ord($email[$i]);
    }
    return json_encode($codes);
}
