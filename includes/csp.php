<?php
const CSP_MODES = ['off', 'report', 'enforce'];

const CSP_REPORT_MAX_BYTES = 8192;

const CSP_ROWS_MAX     = 5000;
const CSP_ROWS_DEFAULT = 500;

const CSP_EXTRA_HOSTS_MAX = 10;

const CSP_MAINTENANCE = "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

function cspNonce(): string {
    static $nonce = null;
    if ($nonce === null) {
        $nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }
    return $nonce;
}

function nonceAttr(): string {
    return ' nonce="' . cspNonce() . '"';
}

function cspMode(array $cfg): string {
    $m = strtolower(trim((string)($cfg['csp_mode'] ?? 'report')));
    return in_array($m, CSP_MODES, true) ? $m : 'report';
}

function cspReportingOn(array $cfg): bool {
    return cspMode($cfg) !== 'off' && (string)($cfg['csp_report_enabled'] ?? '0') === '1';
}

function cspReportKeepRows(array $cfg): int {
    $n = (int)($cfg['csp_report_keep_rows'] ?? CSP_ROWS_DEFAULT);
    return max(0, min(CSP_ROWS_MAX, $n));
}

function cspHostOk(string $host): bool {
    if ($host === '' || strlen($host) > 128) return false;
    return (bool)preg_match(
        '#^(https?://)?(\*\.)?[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)+(:\d{1,5})?\z#',
        $host
    );
}

function cspExtraHosts(array $cfg): array {
    $raw = trim((string)($cfg['csp_extra_hosts'] ?? ''));
    if ($raw === '') return [];
    $out = [];
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $h) {
        $h = trim($h);
        if ($h !== '' && cspHostOk($h) && !in_array($h, $out, true)) $out[] = $h;
        if (count($out) >= CSP_EXTRA_HOSTS_MAX) break;
    }
    return $out;
}

function cspExtraHostsRejected(array $cfg): array {
    $raw = trim((string)($cfg['csp_extra_hosts'] ?? ''));
    if ($raw === '') return [];
    $kept = cspExtraHosts($cfg);
    $bad  = [];
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $h) {
        $h = trim($h);
        if ($h === '' || in_array($h, $kept, true) || in_array($h, $bad, true)) continue;
        $bad[] = $h;
    }
    return $bad;
}

function cspReportUri(string $scope): string {
    $base = function_exists('getBaseUrl') ? getBaseUrl() : '/';
    return $base . 'csp-report.php?s=' . ($scope === 'panel' ? 'panel' : 'public');
}

function cspPolicy(array $cfg, string $scope, bool $mild = false): string {
    if ($scope === 'api') {
        return "default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";
    }

    $panel = $scope === 'panel' && !$mild;
    $cap   = captchaCspHosts($panel ? [] : $cfg);
    $extra = cspExtraHosts($cfg);

    $script  = $mild ? ["'self'", "'unsafe-inline'", "'unsafe-eval'"] : ["'self'", "'nonce-" . cspNonce() . "'"];
    $style   = ["'self'", "'unsafe-inline'", 'https://cdn.jsdelivr.net'];
    $connect = $mild ? ["'self'", 'https://cdn.jsdelivr.net'] : ["'self'"];
    $frame   = [];
    $font    = ["'self'", 'data:', 'https://cdn.jsdelivr.net'];

    if ($panel || $mild) $script[] = 'https://cdn.jsdelivr.net';
    if ($panel || $mild) $frame[]  = "'self'";

    foreach ($cap['script']  as $h) $script[]  = $h;
    foreach ($cap['style']   as $h) $style[]   = $h;
    foreach ($cap['connect'] as $h) $connect[] = $h;
    foreach ($cap['frame']   as $h) $frame[]   = $h;
    if ($cap['eval']) $script[] = "'unsafe-eval'";

    foreach ($extra as $h) { $script[] = $h; $style[] = $h; $connect[] = $h; $frame[] = $h; }

    if (in_array((string)($cfg['rt_youtube'] ?? 'link'), ['click', 'thumb'], true)) $frame[] = 'https://www.youtube-nocookie.com';

    if (!$frame) $frame[] = "'none'";

    $parts = [
        "default-src 'self'",
        'script-src ' . implode(' ', array_unique($script)),
        'style-src ' . implode(' ', array_unique($style)),
        "img-src 'self' data: https:",
        ...((string)($cfg['rt_video_files'] ?? '0') === '1' ? ["media-src 'self' https:"] : []),
        'font-src ' . implode(' ', array_unique($font)),
        'connect-src ' . implode(' ', array_unique($connect)),
        'frame-src ' . implode(' ', array_unique($frame)),
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self'",
        'frame-ancestors ' . ($panel ? "'none'" : "'self'"),
    ];
    if (!$mild && cspReportingOn($cfg)) $parts[] = 'report-uri ' . cspReportUri($scope);

    return preg_replace('/[\x00-\x1F\x7F]+/', '', implode('; ', $parts));
}

function cspMaskNonce(string $policy): string {
    return (string)preg_replace("#'nonce-[A-Za-z0-9+/=_-]+'#", "'nonce-…'", $policy);
}

function cspHeaders(array $cfg, string $scope): array {
    $mode = cspMode($cfg);
    if ($scope === 'api' || $mode === 'enforce') return ['Content-Security-Policy' => cspPolicy($cfg, $scope)];
    return ['Content-Security-Policy' => cspPolicy($cfg, $scope, true)]
        + ($mode === 'report' ? ['Content-Security-Policy-Report-Only' => cspPolicy($cfg, $scope)] : []);
}

function cspSend(array $cfg, string $scope): void {
    if (headers_sent()) return;
    foreach (cspHeaders($cfg, $scope) as $name => $policy) header($name . ': ' . $policy);
}

function cspReportNormalise(array $body): ?array {
    if (isset($body[0]) && is_array($body[0])) {
        foreach ($body as $item) {
            if (!is_array($item)) continue;
            $type = (string)($item['type'] ?? '');
            if ($type !== '' && $type !== 'csp-violation') continue;
            $b = $item['body'] ?? null;
            if (is_array($b)) return cspReportFields($b);
        }
        return null;
    }
    if (isset($body['csp-report']) && is_array($body['csp-report'])) return cspReportFields($body['csp-report']);
    if (isset($body['body']) && is_array($body['body']))             return cspReportFields($body['body']);
    return cspReportFields($body);
}

function cspReportFields(array $r): ?array {
    $directive = (string)($r['effective-directive'] ?? $r['effectiveDirective'] ?? $r['violated-directive'] ?? $r['violatedDirective'] ?? '');
    $directive = strtolower(trim(explode(' ', trim($directive))[0]));
    if ($directive === '' || !preg_match('/^[a-z-]{1,48}$/', $directive)) $directive = 'other';

    $blocked = (string)($r['blocked-uri'] ?? $r['blockedURL'] ?? $r['blockedUri'] ?? '');
    $doc     = (string)($r['document-uri'] ?? $r['documentURL'] ?? $r['documentUri'] ?? '');

    $origin = cspBlockedOrigin($blocked);
    if ($origin === null) return null;

    return ['directive' => $directive, 'blocked' => $origin, 'doc' => $doc];
}

function cspBlockedOrigin(string $blocked): ?string {
    $b = trim($blocked);
    if ($b === '') return null;
    if (strlen($b) > 2048) $b = substr($b, 0, 2048);
    $lower = strtolower($b);
    foreach (['chrome-extension:', 'moz-extension:', 'safari-extension:', 'safari-web-extension:',
              'webkit-masked-url:', 'resource:', 'about:', 'data:', 'blob:', 'filesystem:'] as $bad) {
        if (str_starts_with($lower, $bad)) return null;
    }
    if (!str_contains($b, '://')) {
        return preg_match('/^[a-z-]{1,32}$/', $lower) ? $lower : null;
    }
    $scheme = parse_url($b, PHP_URL_SCHEME);
    $host   = parse_url($b, PHP_URL_HOST);
    $port   = parse_url($b, PHP_URL_PORT);
    if (!$scheme || !$host) return null;
    $scheme = strtolower((string)$scheme);
    if (!in_array($scheme, ['http', 'https', 'ws', 'wss'], true)) return null;
    $origin = $scheme . '://' . strtolower((string)$host) . ($port ? ':' . (int)$port : '');
    return strlen($origin) <= 255 ? $origin : substr($origin, 0, 255);
}

function cspDocAction(string $docUri): string {
    $q = parse_url($docUri, PHP_URL_QUERY);
    if (!$q) return 'home';
    parse_str((string)$q, $qs);
    $a = strtolower(trim((string)($qs['action'] ?? '')));
    $a = preg_replace('/[^a-z0-9_-]/', '', $a);
    if ($a === '' || $a === null) return 'home';
    return substr($a, 0, 64);
}

function cspDocIsOurs(string $docUri, string $host): bool {
    if ($host === '') return true;
    $h = parse_url($docUri, PHP_URL_HOST);
    if (!$h) return false;
    $host = strtolower(explode(':', $host)[0]);
    return strtolower((string)$h) === $host;
}

function cspReportStore(PDO $db, array $cfg, array $rep, string $scope): bool {
    $keep = cspReportKeepRows($cfg);
    if ($keep <= 0) return false;
    $scope = ($scope === 'panel') ? 'panel' : 'public';
    $sig = sha1($scope . '|' . $rep['directive'] . '|' . $rep['blocked']);

    $up = $db->prepare("UPDATE csp_reports SET hits = hits + 1, last_seen = NOW() WHERE sig = ?");
    $up->execute([$sig]);
    if ($up->rowCount() > 0) return true;

    $n = (int)$db->query("SELECT COUNT(*) FROM csp_reports")->fetchColumn();
    if ($n >= $keep) return false;

    $in = $db->prepare("INSERT INTO csp_reports (sig, scope, directive, blocked, sample_doc, hits, first_seen, last_seen)
                        VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())
                        ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = NOW()");
    $in->execute([$sig, $scope, $rep['directive'], $rep['blocked'], cspDocAction($rep['doc'])]);
    return true;
}

function cspPrune(PDO $db, array $cfg): int {
    try {
        $keep = cspReportKeepRows($cfg);
        if ($keep <= 0) return (int)$db->exec("DELETE FROM csp_reports");
        $st = $db->query("SELECT sig FROM csp_reports ORDER BY last_seen DESC, sig ASC LIMIT 10000 OFFSET " . $keep);
        $doomed = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$doomed) return 0;
        $del = $db->prepare("DELETE FROM csp_reports WHERE sig IN (" . implode(',', array_fill(0, count($doomed), '?')) . ")");
        $del->execute($doomed);
        return $del->rowCount();
    } catch (\Throwable $e) {
        return 0;
    }
}
