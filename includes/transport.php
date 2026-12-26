<?php

function requestHttpsSignal(?array $cfg = null): string {
    $cfg = $cfg ?? ($GLOBALS['cfg'] ?? []);
    if (!is_array($cfg)) $cfg = [];

    $h = strtolower(trim((string)($_SERVER['HTTPS'] ?? '')));
    if ($h !== '' && $h !== 'off' && $h !== '0') return 'https';
    if (strtolower(trim((string)($_SERVER['REQUEST_SCHEME'] ?? ''))) === 'https') return 'request_scheme';

    $name = array_key_exists('client_proto_header', $cfg)
        ? trim((string)$cfg['client_proto_header'])
        : 'X-Forwarded-Proto';
    if ($name === '') return 'none';
    $trusted = trustedProxyList($cfg);
    if (!$trusted) return 'none';
    $remote = unmapIpv4((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remote === '' || !ipInCidrList($remote, $trusted)) return 'none';

    $v = strtolower(trim((string)($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? '')));
    if ($v !== '') {
        if (str_contains($v, ',')) $v = trim(explode(',', $v, 2)[0]);
        if ($v === 'https' || $v === 'on') return 'proxy_header';
    }
    $ssl = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')));
    if ($ssl === 'on' || $ssl === '1') return 'proxy_header';
    $fwd = (string)($_SERVER['HTTP_FORWARDED'] ?? '');
    if ($fwd !== '' && preg_match('/(?:^|;)\s*proto\s*=\s*"?https"?\s*(?:;|$)/i', trim(explode(',', $fwd, 2)[0]))) {
        return 'proxy_header';
    }
    return 'none';
}

function requestIsHttps(?array $cfg = null): bool {
    return requestHttpsSignal($cfg) !== 'none';
}

const COOKIE_SECURE_MODES = ['auto', 'always', 'never'];

function cookieSecureMode(?array $cfg = null): string {
    $cfg = $cfg ?? ($GLOBALS['cfg'] ?? []);
    if (!is_array($cfg)) $cfg = [];
    $m = strtolower(trim((string)($cfg['cookie_secure_mode'] ?? 'auto')));
    return in_array($m, COOKIE_SECURE_MODES, true) ? $m : 'auto';
}

function cookieSecureFlag(?array $cfg = null): bool {
    $cfg = $cfg ?? ($GLOBALS['cfg'] ?? []);
    if (!is_array($cfg)) $cfg = [];
    return match (cookieSecureMode($cfg)) {
        'always' => true,
        'never'  => false,
        default  => requestIsHttps($cfg),
    };
}

function cookieBaseParams(?array $cfg = null, array $overrides = []): array {
    return $overrides + [
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => cookieSecureFlag($cfg),
    ];
}

function sessionCookieParams(?array $cfg = null): array {
    return [
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure'   => cookieSecureFlag($cfg),
        'use_strict_mode' => true,
    ];
}

function sessionCookieOnlyWhenUsed(): void {
    header_register_callback(static function (): void {
        if (!empty($_SESSION) || session_id() === '') return;
        $new = 'Set-Cookie: ' . session_name() . '=' . session_id();
        $others = array_filter(headers_list(), static fn(string $h): bool => stripos($h, 'Set-Cookie:') === 0 && stripos($h, $new) !== 0);
        header_remove('Set-Cookie');
        foreach ($others as $h) header($h, false);
    });
}

const HSTS_MAX_AGE_DEFAULT = 86400;
const HSTS_MAX_AGE_CEILING = 63072000;
const HSTS_PRELOAD_MIN_AGE = 31536000;

function hstsHeaderValue(array $cfg): string {
    if ((string)($cfg['hsts_enabled'] ?? '0') !== '1') return '';
    if (!requestIsHttps($cfg)) return '';
    $rawAge = $cfg['hsts_max_age'] ?? HSTS_MAX_AGE_DEFAULT;
    $age = is_numeric($rawAge) ? (int)$rawAge : HSTS_MAX_AGE_DEFAULT;
    if ($age < 0 || $age > HSTS_MAX_AGE_CEILING) $age = HSTS_MAX_AGE_DEFAULT;
    $v = 'max-age=' . $age;
    $sub = (string)($cfg['hsts_include_subdomains'] ?? '0') === '1';
    if ($sub) $v .= '; includeSubDomains';
    if ((string)($cfg['hsts_preload'] ?? '0') === '1' && $sub && $age >= HSTS_PRELOAD_MIN_AGE) $v .= '; preload';
    return $v;
}

function sendSecurityHeaders(array $cfg, string $scope = 'public'): void {
    if (headers_sent()) return;
    $hsts = hstsHeaderValue($cfg);
    if ($hsts !== '') header('Strict-Transport-Security: ' . $hsts);
    cspSend($cfg, $scope);
}
