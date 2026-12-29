<?php

function pageRedirect(string $url): void {
    if (!headers_sent()) { header('Location: ' . $url); exit; }
    $u = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    echo '<meta http-equiv="refresh" content="0;url=' . $u . '"><script' . nonceAttr() . '>location.replace(' . json_encode($url) . ');</script>';
}

function sanitize(mixed $input): string {
    if (!is_string($input)) $input = (is_int($input) || is_float($input)) ? (string)$input : '';
    return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
}

function withoutHiddenMarks(string $s): string {
    return preg_replace('/[\x{061C}\x{180E}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{FFF9}-\x{FFFB}]+/u', '', $s) ?? $s;
}

function typedText(string $text, bool $lines = false): string {
    return trim((string)($lines ? preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) : preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text)));
}

function writtenText(string $raw): string {
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = (string)mb_convert_encoding($raw, 'UTF-8', 'UTF-8');
    $s = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}", "\t"], ["\n", "\n", "\n", "\n", '    '], $raw);
    $s = (string)preg_replace('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{180E}\x{200B}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{FFF9}-\x{FFFB}]/u', '', $s);
    return trim((string)preg_replace(['/ +\n/', '/\n{3,}/'], ["\n", "\n\n"], $s), " \n");
}

function strInput(array $src, string $key, string $default = ''): string {
    $v = $src[$key] ?? null;
    if (is_string($v)) return $v;
    if (is_int($v) || is_float($v)) return (string)$v;
    return $default;
}

function inputNotText(array $src, string ...$keys): string {
    foreach ($keys as $key) if (isset($src[$key]) && !is_string($src[$key]) && !is_int($src[$key]) && !is_float($src[$key])) return $key;
    return '';
}

function safeHttpUrl(mixed $url, int $maxLen = 500): string {
    if (!is_string($url)) return '';
    $url = trim($url);
    if ($url === '' || strlen($url) > $maxLen) return '';
    if (!preg_match('#^https?://#i', $url) || preg_match('/[\x00-\x20\x7F]/', $url)) return '';
    $p = parse_url($url);
    if (!is_array($p) || empty($p['host'])) return '';
    return $url;
}

function generateCsrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(mixed $token): bool {
    return is_string($token) && $token !== '' && isset($_SESSION['csrf_token']) && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function csrfRefusal(): array {
    $said = __('api.csrf.invalid');
    return ['success' => false, 'error' => $said, 'message' => $said, 'code' => 'csrf', 'csrf_token' => generateCsrfToken()];
}

function requireCsrf(mixed $token): void {
    if (verifyCsrfToken($token)) return;
    if (function_exists('auditSuppress')) auditSuppress();
    jsonResponse(csrfRefusal(), 403);
}

function jsonResponse(array $data, int $code = 200): void {
    if (function_exists('auditFinish')) auditFinish($data, $code);
    if (str_starts_with((string)($GLOBALS['__audit_endpoint'] ?? ''), 'admin/')) $data = panelInstants($data);

    while (ob_get_level()) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function requirePost(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        jsonResponse(['error' => __('api.common.method_not_allowed')], 405);
    }
}

function readJsonBody(bool $fallbackToPost = true): array {
    $raw  = file_get_contents('php://input');
    $data = ($raw !== false && $raw !== '') ? json_decode($raw, true) : null;
    if (!is_array($data) || $data === []) {
        $data = $fallbackToPost ? $_POST : [];
    }
    $GLOBALS['__body'] = is_array($data) ? $data : [];
    return $GLOBALS['__body'];
}

function parseDateRangeInput(array $input): ?array {
    $since = (int)($input['since_hours'] ?? 0);
    if ($since > 0) return [dbDatetime(time() - min($since, 24 * 366) * 3600), dbDatetime(time())];
    $from = timeInput($input['from'] ?? '');
    $to = timeInput($input['to'] ?? '', true) ?? time();
    return $from && $to && $to >= $from ? [dbDatetime($from), dbDatetime($to)] : null;
}

function isValidInfoHash(string $hash): bool {
    return preg_match('/^[a-fA-F0-9]{40}$/', $hash) === 1;
}

function base32ToHex(string $base32): ?string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $base32 = strtoupper($base32);
    $bits = '';
    for ($i = 0; $i < strlen($base32); $i++) {
        $val = strpos($alphabet, $base32[$i]);
        if ($val === false) return null;
        $bits .= str_pad(decbin($val), 5, '0', STR_PAD_LEFT);
    }
    $hex = '';
    for ($i = 0; $i + 4 <= strlen($bits); $i += 4) {
        $hex .= dechex(bindec(substr($bits, $i, 4)));
    }
    return $hex;
}

function getBaseUrl(): string {
    $script = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
    return rtrim($script, '/') . '/';
}
