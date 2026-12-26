<?php

function captchaProviders(): array {
    return ['recaptcha', 'recaptcha_v3', 'turnstile', 'hcaptcha'];
}

function captchaProvider(array $cfg): string {
    $p = (string)($cfg['captcha_provider'] ?? 'recaptcha');
    return in_array($p, captchaProviders(), true) ? $p : 'recaptcha';
}

function captchaSiteKey(array $cfg): string {
    return trim((string)($cfg[captchaProvider($cfg) . '_site_key'] ?? ''));
}

function captchaSecret(array $cfg): string {
    return trim((string)($cfg[captchaProvider($cfg) . '_secret'] ?? ''));
}

function recaptchaV3MinScore(array $cfg): float {
    $raw = trim((string)($cfg['recaptcha_v3_min_score'] ?? '0.5'));
    $score = is_numeric($raw) ? (float)$raw : 0.5;
    return max(0.0, min(1.0, $score));
}

function captchaConfigured(array $cfg): bool {
    if (($cfg['recaptcha_enabled'] ?? '0') !== '1') return false;
    return captchaSiteKey($cfg) !== '' && captchaSecret($cfg) !== '';
}

function captchaHttpPost(string $url, array $fields): ?array {
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $json = captchaHttpPostOnce($url, $fields, $err);
        if ($json !== null) {
            if ($attempt > 1) error_log('[captcha] verifier reachable on retry ' . $attempt);
            return $json;
        }
        error_log('[captcha] transport attempt ' . $attempt . ' failed: ' . ($err ?: 'unknown') . ' (' . parse_url($url, PHP_URL_HOST) . ')');
    }
    return null;
}

function captchaKeysMark(array $cfg): string { return substr(hash('sha256', captchaProvider($cfg) . '|' . captchaSiteKey($cfg) . '|' . captchaSecret($cfg)), 0, 16); }
function captchaProven(array $cfg): bool { return hash_equals(captchaKeysMark($cfg), (string)($cfg['captcha_proven'] ?? '')); }

function captchaSecretRefused(array $cfg): bool {
    $where = ['turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify', 'hcaptcha' => 'https://api.hcaptcha.com/siteverify'][captchaProvider($cfg)] ?? 'https://www.google.com/recaptcha/api/siteverify';
    $said = captchaHttpPostOnce($where, ['secret' => captchaSecret($cfg), 'response' => 'none'], $err, true);
    return in_array('invalid-input-secret', (array)($said['error-codes'] ?? []), true);
}

function captchaHttpPostOnce(string $url, array $fields, ?string &$err = null, bool $anyCode = false): ?array {
    $err = null;
    $url = getenv('CAPTCHA_VERIFY_URL') ?: $url;
    $body = http_build_query($fields);
    $result = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch === false) { $err = 'curl_init failed'; return null; }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        ]);
        $result = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlErr = curl_error($ch);
        if ($result === false) { $err = 'cURL: ' . $curlErr; return null; }
        if (!$anyCode && ($code < 200 || $code >= 300)) { $err = 'HTTP ' . $code; return null; }
    } else {
        $opts = ['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
            'content' => $body,
            'timeout' => 8,
            'ignore_errors' => $anyCode,
        ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]];
        $result = @file_get_contents($url, false, stream_context_create($opts));
        if ($result === false) { $err = 'stream request failed'; return null; }
    }
    $json = json_decode((string)$result, true);
    if (!is_array($json)) { $err = 'invalid JSON reply'; return null; }
    return $json;
}

function verifyRecaptcha(string $response, array $cfg): bool {
    $secret = trim((string)($cfg['recaptcha_secret'] ?? ''));
    if ($secret === '' || $response === '') return false;
    $json = captchaHttpPost('https://www.google.com/recaptcha/api/siteverify', [
        'secret'   => $secret,
        'response' => $response,
        'remoteip' => getClientIp($cfg),
    ]);
    return $json !== null && ($json['success'] ?? false) === true;
}

function verifyTurnstile(string $token, array $cfg): bool {
    $secret = trim((string)($cfg['turnstile_secret'] ?? ''));
    if ($secret === '' || $token === '') return false;
    $json = captchaHttpPost('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
        'secret'   => $secret,
        'response' => $token,
        'remoteip' => getClientIp($cfg),
    ]);
    return $json !== null && ($json['success'] ?? false) === true;
}

function verifyHcaptcha(string $token, array $cfg): bool {
    $secret = trim((string)($cfg['hcaptcha_secret'] ?? ''));
    if ($secret === '' || $token === '') return false;
    $json = captchaHttpPost('https://api.hcaptcha.com/siteverify', [
        'secret'   => $secret,
        'response' => $token,
        'remoteip' => getClientIp($cfg),
        'sitekey'  => trim((string)($cfg['hcaptcha_site_key'] ?? '')),
    ]);
    if ($json === null) return false;
    if (($json['success'] ?? false) !== true) {
        $codes = isset($json['error-codes']) && is_array($json['error-codes']) ? implode(',', $json['error-codes']) : '';
        if ($codes !== '') error_log('[captcha] hcaptcha rejected: ' . $codes);
        return false;
    }
    return true;
}

function verifyRecaptchaV3(string $token, array $cfg, ?string $expectedAction = null): bool {
    $secret = trim((string)($cfg['recaptcha_v3_secret'] ?? ''));
    if ($secret === '' || $token === '') return false;
    $json = captchaHttpPost('https://www.google.com/recaptcha/api/siteverify', [
        'secret'   => $secret,
        'response' => $token,
        'remoteip' => getClientIp($cfg),
    ]);
    if ($json === null || ($json['success'] ?? false) !== true) return false;
    if (!isset($json['score']) || !is_numeric($json['score'])) return false;
    if ((float)$json['score'] < recaptchaV3MinScore($cfg)) return false;
    if ($expectedAction !== null && isset($json['action']) && (string)$json['action'] !== $expectedAction) return false;
    return true;
}

function verifyCaptcha(string $token, array $cfg, ?string $expectedAction = null): bool {
    if (strlen($token) < 20 || strlen($token) > 8192) return false;
    $ok = match (captchaProvider($cfg)) {
        'turnstile'    => verifyTurnstile($token, $cfg),
        'hcaptcha'     => verifyHcaptcha($token, $cfg),
        'recaptcha_v3' => verifyRecaptchaV3($token, $cfg, $expectedAction),
        default        => verifyRecaptcha($token, $cfg),
    };
    if ($ok && !captchaProven($cfg)) setSetting(getDb(), 'captcha_proven', captchaKeysMark($cfg));
    return $ok;
}

function captchaTokenFromInput(array $input): string {
    foreach (['captcha_token', 'g-recaptcha-response', 'cf-turnstile-response', 'h-captcha-response'] as $k) {
        if (isset($input[$k]) && is_string($input[$k]) && $input[$k] !== '') return $input[$k];
    }
    return '';
}

function requireCaptcha(array $input, array $cfg): void {
    $token = captchaTokenFromInput($input);
    $ip = ipBucket(getClientIp($cfg));
    $max = (int)($cfg['rate_limit_captcha'] ?? 60);
    if ($token !== '' && !rateLimitAllow('captcha_try', $ip, $max, 3600)) rateLimitRefuse('captcha_try', $ip, $max);
    if (!verifyCaptcha($token, $cfg)) captchaRefuse();
    onCaptchaSolved();
}

function captchaRefuse(): never {
    jsonResponse(['error' => __('api.common.captcha_failed'), 'code' => 'captcha_failed', 'captcha_required' => true], 400);
}

function isCaptchaEnabled(array $cfg, string $context = 'report'): bool {
    if (!captchaConfigured($cfg)) return false;
    $key = 'recaptcha_on_' . $context;
    return !empty($cfg[$key]) && $cfg[$key] === '1';
}

function captchaHeadTags(array $cfg): string {
    if (!captchaConfigured($cfg)) return '';
    $provider = captchaProvider($cfg);
    $siteKey = captchaSiteKey($cfg);
    switch ($provider) {
        case 'turnstile':
            $src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?onload=onCaptchaApiLoad&render=explicit';
            break;
        case 'hcaptcha':
            $src = 'https://js.hcaptcha.com/1/api.js?onload=onCaptchaApiLoad&render=explicit';
            break;
        case 'recaptcha_v3':
            $src = 'https://www.google.com/recaptcha/api.js?render=' . rawurlencode($siteKey);
            break;
        default:
            $src = 'https://www.google.com/recaptcha/api.js?onload=onCaptchaApiLoad&render=explicit';
    }
    $keyJs = json_encode($siteKey, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $html  = '<script' . nonceAttr() . ">\n";
    $html .= "    const CAPTCHA_PROVIDER = '" . $provider . "';\n";
    $html .= "    const CAPTCHA_SITEKEY = " . $keyJs . ";\n";
    if ($provider !== 'recaptcha_v3') {
        $html .= "    window.captchaApiReady = false;\n";
        $html .= "    window.onCaptchaApiLoad = function () { window.captchaApiReady = true; };\n";
    }
    $html .= "    </script>\n";
    $html .= '    <script src="' . $src . '" async defer></script>' . "\n";
    return $html;
}

function captchaCspHosts(array $cfg): array {
    $empty = ['script' => [], 'style' => [], 'connect' => [], 'frame' => [], 'eval' => false];
    if (!captchaConfigured($cfg)) return $empty;
    switch (captchaProvider($cfg)) {
        case 'turnstile':
            $h = ['https://challenges.cloudflare.com'];
            return ['script' => $h, 'style' => [], 'connect' => $h, 'frame' => $h, 'eval' => false];
        case 'hcaptcha':
            $h = ['https://hcaptcha.com', 'https://*.hcaptcha.com'];
            return ['script' => array_merge(['https://js.hcaptcha.com'], $h), 'style' => $h,
                    'connect' => $h, 'frame' => $h, 'eval' => false];
        case 'recaptcha_v3':
            return ['script' => ['https://www.google.com', 'https://www.gstatic.com', 'https://www.recaptcha.net'],
                    'style' => ['https://www.gstatic.com'],
                    'connect' => ['https://www.google.com', 'https://www.recaptcha.net'], 'frame' => [], 'eval' => true];
        default:
            return ['script' => ['https://www.google.com', 'https://www.gstatic.com', 'https://www.recaptcha.net'],
                    'style' => ['https://www.gstatic.com'],
                    'connect' => ['https://www.google.com', 'https://www.recaptcha.net'],
                    'frame' => ['https://www.google.com', 'https://www.recaptcha.net'], 'eval' => true];
    }
}

function captchaNoticeHtml(array $cfg, string $class = 'captcha-notice'): string {
    if (!captchaConfigured($cfg) || captchaProvider($cfg) !== 'recaptcha_v3') return '';
    $links = [
        "\u{E000}" => '<a href="https://policies.google.com/privacy" target="_blank" rel="noopener">' . _h('captcha.v3_privacy') . '</a>',
        "\u{E001}" => '<a href="https://policies.google.com/terms" target="_blank" rel="noopener">' . _h('captcha.v3_terms') . '</a>',
    ];
    return '<p class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '">'
        . strtr(_h('captcha.v3_notice', ['privacy' => "\u{E000}", 'terms' => "\u{E001}"]), $links) . '</p>';
}

function isCaptchaRequired(array $cfg, string $context = 'report'): bool {
    if (!isCaptchaEnabled($cfg, $context)) return false;
    if (!isset($_SESSION['captcha_solved_at'])) return true;
    $grace = (int)($cfg['captcha_grace_minutes'] ?? 5);
    if ((time() - $_SESSION['captcha_solved_at']) < $grace * 60) {
        return false;
    }
    $threshold = (int)($cfg['captcha_threshold'] ?? 6);
    $points = (int)($_SESSION['captcha_points'] ?? 0);
    return $points >= $threshold;
}

function addCaptchaPoints(array $cfg, string $context): void {
    $key = 'captcha_pts_' . $context;
    $pts = (int)($cfg[$key] ?? 0);
    if ($pts > 0) {
        $_SESSION['captcha_points'] = ($_SESSION['captcha_points'] ?? 0) + $pts;
    }
}

function onCaptchaSolved(): void {
    $_SESSION['captcha_solved_at'] = time();
    $_SESSION['captcha_points'] = 0;
    $GLOBALS['captcha_just_solved'] = true;
}

function wasCaptchaJustSolved(): bool {
    return !empty($GLOBALS['captcha_just_solved']);
}

function resetCaptchaGrace(array $cfg): void {
    unset($_SESSION['captcha_solved_at']);
    $_SESSION['captcha_points'] = (int)($cfg['captcha_threshold'] ?? 6);
}
