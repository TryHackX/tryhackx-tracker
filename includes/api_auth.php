<?php
const API_MAX_ITEMS          = 500;
const API_MAX_BODY_BYTES     = 524288;
const API_SNAPSHOT_MAX_BODY  = 262144;
const API_BAN_INSERTS_PER_MIN = 30;

const API_RATE_WINDOW = 60;

function apiParseIpList(string $list): array {
    return ipParseList($list);
}

function apiIpExempt(string $ip, array $cfg): bool {
    $list = apiParseIpList((string)($cfg['api_ban_exempt_ips'] ?? ''));
    if (!$list) return false;
    if (ipInCidrList($ip, $list)) return true;
    $self = $_SERVER['SERVER_ADDR'] ?? '';
    return $self !== '' && $self === $ip;
}

function apiIsBanned(PDO $db, array $cfg, string $ip): bool {
    if (apiIpExempt($ip, $cfg)) return false;
    $st = $db->prepare("SELECT 1 FROM api_bans WHERE ip_bucket = ? AND lifted_at IS NULL AND expires_at > NOW() LIMIT 1");
    $st->execute([ipBucket($ip)]);
    return (bool)$st->fetchColumn();
}

function apiRequestSnapshot(string $rawBody, string $endpoint): array {
    $keep = ['HTTP_USER_AGENT' => 'User-Agent', 'CONTENT_TYPE' => 'Content-Type', 'CONTENT_LENGTH' => 'Content-Length',
             'HTTP_X_FORWARDED_FOR' => 'X-Forwarded-For', 'HTTP_X_REAL_IP' => 'X-Real-IP', 'HTTP_ACCEPT' => 'Accept',
             'HTTP_AUTHORIZATION' => 'Authorization', 'HTTP_X_TRACKER_KEY' => 'X-Tracker-Key'];
    $headers = [];
    foreach ($keep as $k => $name) {
        if (!isset($_SERVER[$k])) continue;
        $v = (string)$_SERVER[$k];
        if ($k === 'HTTP_AUTHORIZATION' || $k === 'HTTP_X_TRACKER_KEY') {
            if (preg_match('/^\s*(Bearer)\s+([a-f0-9]{16})\./i', $v, $mm)) {
                $v = $mm[1] . ' ' . strtolower($mm[2]) . '.***';
            } elseif (preg_match('/^\s*([A-Za-z][A-Za-z0-9_-]{0,20})\s+\S/', $v, $mm)) {
                $v = $mm[1] . ' ***';
            } else {
                $v = '***';
            }
        }
        $headers[$name] = mb_substr($v, 0, 512);
    }
    $bodyLen = strlen($rawBody);
    $body = $bodyLen > API_SNAPSHOT_MAX_BODY ? substr($rawBody, 0, API_SNAPSHOT_MAX_BODY) : $rawBody;
    $body = apiRedactBody($body);
    return [
        'ts' => date('c'), 'ip' => getClientIp(), 'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? null,
        'method' => $_SERVER['REQUEST_METHOD'] ?? '', 'endpoint' => $endpoint, 'uri' => mb_substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 512),
        'headers' => $headers, 'body' => $body, 'body_len' => $bodyLen, 'body_truncated' => $bodyLen > API_SNAPSHOT_MAX_BODY,
    ];
}

function apiRedactBody(string $body): string {
    if (trim($body) === '') return $body;
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        return '[not JSON — ' . strlen($body) . ' bytes, dropped rather than stored]';
    }
    $walk = function ($node) use (&$walk) {
        if (!is_array($node)) return $node;
        $out = [];
        foreach ($node as $k => $v) {
            if (is_string($k) && auditIsSecretKey($k)) {
                $out[$k] = '***';
                continue;
            }
            $out[$k] = is_array($v) ? $walk($v) : $v;
        }
        return $out;
    };
    $clean = json_encode($walk($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return $clean === false ? '[unencodable — dropped]' : $clean;
}

function apiBan(PDO $db, array $cfg, string $ip, string $reason, string $detail, ?array $snapshot, ?string $keyId, string $endpoint): void {
    try {
        if (apiIpExempt($ip, $cfg)) return;
        $bucket = ipBucket($ip);
        $st = $db->prepare("SELECT 1 FROM api_bans WHERE ip_bucket = ? AND lifted_at IS NULL AND expires_at > NOW() LIMIT 1");
        $st->execute([$bucket]);
        if ($st->fetchColumn()) return;
        $days = max(1, min(3650, (int)($cfg['api_ban_days'] ?? 30)));
        $recent = (int)$db->query("SELECT COUNT(*) FROM api_bans WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE)")->fetchColumn();
        $snapJson = null;
        if ($snapshot !== null && $recent < API_BAN_INSERTS_PER_MIN) {
            $snapJson = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($snapJson === false) $snapJson = null;
        }
        $ins = $db->prepare("INSERT INTO api_bans (ip, ip_bucket, reason, detail, key_id, endpoint, request_snapshot, expires_at)
                             VALUES (?, ?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))");
        try {
            $ins->execute([$ip, $bucket, mb_substr($reason, 0, 32), mb_substr($detail, 0, 255), $keyId !== null ? mb_substr($keyId, 0, 64) : null, mb_substr($endpoint, 0, 64), $snapJson, $days]);
        } catch (\Throwable $e) {
            $ins->execute([$ip, $bucket, mb_substr($reason, 0, 32), mb_substr($detail, 0, 255), $keyId !== null ? mb_substr($keyId, 0, 64) : null, mb_substr($endpoint, 0, 64), null, $days]);
        }
    } catch (\Throwable $e) {
        error_log('[api ban] ' . $e->getMessage());
    }
}

const API_BAN_KEEP_DAYS = 90;

function apiBansPrune(PDO $db, ?int $now = null, int $limit = 500): int {
    try {
        $st = $db->prepare("DELETE FROM api_bans
                             WHERE expires_at < DATE_SUB(COALESCE(FROM_UNIXTIME(?), NOW()), INTERVAL " . API_BAN_KEEP_DAYS . " DAY)
                             LIMIT " . max(1, $limit));
        $st->execute([$now]);
        return $st->rowCount();
    } catch (\Throwable $e) {
        return 0;
    }
}

function apiReadRawBody(int $max = API_MAX_BODY_BYTES): ?string {
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > $max) return null;
    $body = file_get_contents('php://input', false, null, 0, $max + 1);
    if ($body === false) $body = '';
    if (strlen($body) > $max) return null;
    return $body;
}

function apiAuthorizationHeader(): ?string {
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_TRACKER_KEY'] as $k) {
        if (!empty($_SERVER[$k])) return (string)$_SERVER[$k];
    }
    if (function_exists('apache_request_headers')) {
        $h = apache_request_headers();
        foreach ($h as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0 || strcasecmp($k, 'X-Tracker-Key') === 0) return (string)$v;
        }
    }
    return null;
}

function apiRateLimitPerMin(array $cfg): int { return max(0, min(100000, (int)($cfg['api_rate_limit_per_min'] ?? 60))); }
function apiRateLimitBytesDay(array $cfg): int { return max(0, (int)($cfg['api_rate_limit_bytes_day'] ?? 5368709120)); }

function apiRateLimit(PDO $db, array $cfg, array $client, int $requestBytes): void {
    $perMin   = apiRateLimitPerMin($cfg);
    $bytesDay = apiRateLimitBytesDay($cfg);
    if ($perMin <= 0 && $bytesDay <= 0) return;
    if (apiIpExempt(getClientIp($cfg), $cfg)) return;

    $id = (int)($client['id'] ?? 0);
    if ($id <= 0) return;
    try {
        $db->prepare(
            "UPDATE api_clients SET
                rl_min_count = IF(rl_min_start IS NULL OR rl_min_start <= NOW() - INTERVAL " . API_RATE_WINDOW . " SECOND, 1, rl_min_count + 1),
                rl_min_start = IF(rl_min_start IS NULL OR rl_min_start <= NOW() - INTERVAL " . API_RATE_WINDOW . " SECOND, NOW(), rl_min_start),
                rl_day_bytes = IF(rl_day IS NULL OR rl_day <> CURDATE(), ?, rl_day_bytes + ?),
                rl_day = CURDATE()
             WHERE id = ?")
           ->execute([$requestBytes, $requestBytes, $id]);
        $st = $db->prepare("SELECT rl_min_count, UNIX_TIMESTAMP(rl_min_start) AS rl_start, rl_day_bytes FROM api_clients WHERE id = ?");
        $st->execute([$id]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return;
    }
    if (!$c) return;

    $retry = null;
    $why = '';
    if ($perMin > 0 && (int)$c['rl_min_count'] > $perMin) {
        $retry = max(1, API_RATE_WINDOW - (time() - (int)$c['rl_start']));
        $why = 'rate';
    } elseif ($bytesDay > 0 && (int)$c['rl_day_bytes'] > $bytesDay) {
        $retry = max(1, strtotime('tomorrow midnight') - time());
        $why = 'bytes';
    }
    if ($retry === null) return;

    try { $db->prepare("UPDATE api_clients SET rl_blocked_count = rl_blocked_count + 1 WHERE id = ?")->execute([$id]); }
    catch (\Throwable $e) {
        error_log('[api] the blocked-request count of client #' . $id . ' could not be written: ' . $e->getMessage());
    }
    header('Retry-After: ' . (int)$retry);
    jsonResponse([
        'error' => 'rate_limited',
        'detail' => $why === 'rate'
            ? 'more than ' . $perMin . ' requests in a minute for this key'
            : 'the daily byte budget for this key is spent',
        'retry_after' => (int)$retry,
    ], 429);
}

function apiChargeBytes(PDO $db, array $client, int $bytes): void {
    $id = (int)($client['id'] ?? 0);
    if ($id <= 0 || $bytes <= 0) return;
    try {
        $db->prepare("UPDATE api_clients SET rl_day_bytes = IF(rl_day IS NULL OR rl_day <> CURDATE(), ?, rl_day_bytes + ?), rl_day = CURDATE() WHERE id = ?")
           ->execute([$bytes, $bytes, $id]);
    } catch (\Throwable $e) {
        error_log('[api] ' . $bytes . ' bytes could not be charged to client #' . $id . ': ' . $e->getMessage());
    }
}

function apiAuthenticate(PDO $db, array $cfg, string $endpoint, ?string $rawBody, int $maxBytes = API_MAX_BODY_BYTES): array {
    $ip = getClientIp($cfg);
    if (($cfg['api_enabled'] ?? '0') !== '1') jsonResponse(['error' => 'api_disabled'], 503);
    if (apiIsBanned($db, $cfg, $ip)) jsonResponse(['error' => 'forbidden'], 403);

    $auth = apiAuthorizationHeader();
    if ($auth === null || trim($auth) === '') {
        header('WWW-Authenticate: Bearer realm="tracker-api"');
        jsonResponse(['error' => 'unauthorized'], 401);
    }
    $fail = function (string $reason, string $detail, ?string $keyId = null) use ($db, $cfg, $ip, $endpoint, $rawBody) {
        apiBan($db, $cfg, $ip, $reason, $detail, apiRequestSnapshot((string)$rawBody, $endpoint), $keyId, $endpoint);
        jsonResponse(['error' => 'forbidden'], 403);
    };
    if (!preg_match('/^\s*Bearer\s+([a-f0-9]{16})\.([a-f0-9]{64})\s*$/i', $auth, $m)) {
        $fail('malformed', 'Authorization header is not "Bearer <key_id>.<secret>"');
    }
    $keyId = strtolower($m[1]); $secret = strtolower($m[2]);
    $st = $db->prepare("SELECT id, label, key_id, secret_hash, scope, enabled, auto_approve,
                               abuse_auto_block, required_fields, describe_mode, describe_accounts, image_domains, image_consent
                          FROM api_clients WHERE key_id = ? LIMIT 1");
    $st->execute([$keyId]);
    $client = $st->fetch();
    if (!$client) {
        $old = $db->prepare("SELECT 1 FROM api_clients WHERE old_key_id = ?");
        $old->execute([$keyId]);
        if ($old->fetchColumn()) jsonResponse(['error' => 'key_replaced'], 403);
        $fail('unknown_key', 'no client with this key id', $keyId);
    }
    if (!hash_equals((string)$client['secret_hash'], hash('sha256', $secret))) $fail('bad_secret', 'secret does not match', $keyId);
    if ((int)$client['enabled'] !== 1) jsonResponse(['error' => 'forbidden'], 403);
    if ($rawBody === null) jsonResponse(['error' => 'payload_too_large', 'max_bytes' => $maxBytes], 413);
    try {
        $db->prepare("UPDATE api_clients SET last_used_at = NOW(), last_used_ip = ?, requests_count = requests_count + 1 WHERE id = ?")
           ->execute([$ip, (int)$client['id']]);
    } catch (\Throwable $e) {
        error_log('[api] the last use of client #' . (int)$client['id'] . ' could not be recorded: ' . $e->getMessage());
    }
    unset($client['secret_hash']);
    apiRateLimit($db, $cfg, $client, strlen((string)$rawBody));
    $GLOBALS['apiClient'] = ['id' => (int)$client['id'], 'name' => (string)($client['label'] ?? ('key ' . ($client['key_id'] ?? '')))];
    return $client;
}

function apiClientScopes(): array { return ['whitelist', 'abuse', 'users', 'shop', 'federation', 'all']; }

function apiRequireScope(array $client, string ...$scopes): void {
    $s = (string)($client['scope'] ?? 'whitelist');
    if ($s === 'all' || in_array($s, $scopes, true)) return;
    jsonResponse(['error' => 'forbidden',
                  'detail' => 'this key does not have the "' . implode('" or "', $scopes) . '" scope'], 403);
}

const API_REQUIRED_FIELDS = ['name', 'url', 'source_id'];

const API_ABUSE_FIELDS = ['title', 'evidence_url', 'reason', 'reporter', 'statement'];

function apiScopeFields(?string $scope): array {
    if ($scope === 'abuse') return API_ABUSE_FIELDS;
    if ($scope === 'whitelist') return API_REQUIRED_FIELDS;
    if ($scope === 'shop') return [];
    return array_merge(API_REQUIRED_FIELDS, API_ABUSE_FIELDS);
}

function apiClientCleanFields($raw, ?string $scope = null): array {
    if (is_string($raw)) $raw = explode(',', $raw);
    if (!is_array($raw)) return [];
    $allowed = apiScopeFields($scope);
    $out = [];
    foreach (array_filter($raw, 'is_string') as $f) {
        $f = strtolower(trim($f));
        if (in_array($f, $allowed, true) && !in_array($f, $out, true)) $out[] = $f;
    }
    return $out;
}

function apiAbsoluteBase(array $cfg): string {
    $base = rtrim(trim((string)($cfg['site_url'] ?? '')), '/');
    if ($base !== '') return $base;
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host !== '' && preg_match('/^[A-Za-z0-9._:\[\]-]{1,255}$/', $host)) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
              || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');
        return ($https ? 'https://' : 'http://') . $host . rtrim(getBaseUrl(), '/');
    }
    return rtrim(getBaseUrl(), '/');
}

function apiClientDocsUrl(string $scope, bool $autoApprove, array $fields, bool $autoBlock = false, string $describe = 'off'): string {
    $submits = in_array($scope, ['whitelist', 'all'], true);
    $reports = in_array($scope, ['abuse', 'all'], true);
    return apiAbsoluteBase($GLOBALS['cfg'] ?? []) . '/?action=apidocs&scope=' . urlencode($scope)
         . ($submits ? '&approve=' . ($autoApprove ? 'auto' : 'review') : '')
         . ($reports ? '&block=' . ($autoBlock ? 'auto' : 'review') : '')
         . ($submits && in_array($describe, ['queue', 'publish'], true) ? '&describe=' . $describe : '')
         . ($fields && ($submits || $reports) ? '&fields=' . urlencode(implode(',', $fields)) : '');
}

function apiTextFields(array $payload, string ...$names): array {
    $bad = inputNotText($payload, ...$names);
    if ($bad !== '') jsonResponse(['ok' => false, 'error' => 'invalid_' . $bad], 422);
    $out = [];
    foreach ($names as $name) $out[$name] = trim(strInput($payload, $name));
    return $out;
}

function apiClientRotate(PDO $db, int $id): array {
    $keyId = bin2hex(random_bytes(8));
    $secret = bin2hex(random_bytes(32));
    $db->prepare("UPDATE api_clients SET old_key_id = key_id, key_id = ?, secret_hash = ?, secret_hint = ? WHERE id = ?")
       ->execute([$keyId, hash('sha256', $secret), substr($secret, -4), $id]);
    return ['key_id' => $keyId, 'secret' => $secret];
}

const API_CLIENT_LINKS = ['user_identities' => 'client_id', 'user_group_orders' => 'client_id', 'auth_handoffs' => 'client_id', 'whitelist' => 'api_client_id',
    'forum_descs' => 'client_id', 'hash_forum_tags' => 'client_id', 'tag_forum_map' => 'client_id', 'reports' => 'api_client_id', 'archives' => 'api_client_id',
    'wl_requests' => 'client_id', 'fed_peers' => 'api_client_id', 'api_clients' => 'describe_accounts'];

function apiClientUses(PDO $db, int $id): array {
    $uses = [];
    foreach (['accounts' => 'user_identities', 'torrents' => 'whitelist', 'descriptions' => 'forum_descs', 'orders' => 'user_group_orders'] as $kind => $table) {
        $st = $db->prepare("SELECT COUNT(*) FROM $table WHERE " . API_CLIENT_LINKS[$table] . " = ?");
        $st->execute([$id]);
        if ($n = (int)$st->fetchColumn()) $uses[$kind] = $n;
    }
    return $uses;
}

function apiClientHeirs(PDO $db, int $id, string $scope): array {
    $st = $db->prepare("SELECT id, label FROM api_clients WHERE id <> ? AND scope IN (?, 'all') ORDER BY label, id");
    $st->execute([$id, $scope]);
    return array_map(fn($c) => ['id' => (int)$c['id'], 'label' => (string)$c['label']], $st->fetchAll(PDO::FETCH_ASSOC));
}

function apiClientMove(PDO $db, int $from, int $to): int {
    foreach (API_CLIENT_LINKS as $table => $column) {
        $asIs = in_array($table, ['whitelist', 'forum_descs'], true) ? ', updated_at = updated_at' : '';
        $db->prepare("UPDATE IGNORE $table SET $column = ?$asIs WHERE $column = ?")->execute([$to, $from]);
    }
    return apiClientUses($db, $from)['accounts'] ?? 0;
}

function apiClientCreate(PDO $db, string $label, string $scope = 'whitelist'): array {
    $label = mb_substr(trim($label), 0, 100) ?: 'client';
    if (!in_array($scope, apiClientScopes(), true)) $scope = 'whitelist';
    $keyId = bin2hex(random_bytes(8));
    $secret = bin2hex(random_bytes(32));
    $db->prepare("INSERT INTO api_clients (label, key_id, secret_hash, secret_hint, scope) VALUES (?, ?, ?, ?, ?)")
       ->execute([$label, $keyId, hash('sha256', $secret), substr($secret, -4), $scope]);
    return ['id' => (int)$db->lastInsertId(), 'key_id' => $keyId, 'secret' => $secret, 'label' => $label, 'scope' => $scope];
}
