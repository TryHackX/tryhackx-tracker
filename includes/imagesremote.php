<?php

const IMAGES_RECHECK_MINUTES = 10;
const IMAGES_REMOTE_PER_RUN = 30;
const IMAGES_REMOTE_BUDGET = 40;
const IMAGES_REMOTE_TIMEOUT = 15;
const IMAGES_REMOTE_CONNECT = 5;
const IMAGES_REMOTE_TRIES = 5;
const IMAGES_REMOTE_ACCEPT = 'image/webp,image/png,image/jpeg,image/gif';
const IMAGES_REMOTE_SCAN_SECONDS = 600;
const IMAGES_REMOTE_URL_MAX = 500;
const IMAGES_RECHECK_PER_RUN = 20;
const IMAGES_RECHECK_DAYS = [1, 7, 30, 90];
const IMAGES_REMOTE_DOMAINS_MAX = 20;
const IMAGES_REMOTE_PER_PAGE = 50;

function imagesDomainsClean($raw): array
{
    $items = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string)$raw);
    $out = [];
    foreach ($items ?: [] as $d) {
        if (!is_string($d)) continue;
        $d = strtolower(trim($d));
        if ($d === '') continue;
        if (preg_match('#^[a-z][a-z0-9+.-]*://#', $d)) $d = (string)(parse_url($d, PHP_URL_HOST) ?? '');
        $d = trim(explode('/', $d)[0], " \t.");
        if (str_starts_with($d, '*.')) $d = substr($d, 2);
        if (function_exists('idn_to_ascii') && preg_match('/[^\x00-\x7F]/', $d)) {
            $d = strtolower((string)(idn_to_ascii($d, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: ''));
        }
        if (strlen($d) > 253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $d)) continue;
        $out[$d] = true;
        if (count($out) >= IMAGES_REMOTE_DOMAINS_MAX) break;
    }
    return array_keys($out);
}

function imagesRemoteHosts(PDO $db, bool $fresh = false): array
{
    static $hosts = null;
    if ($hosts !== null && !$fresh) return $hosts;
    $all = [];
    try {
        $st = $db->query("SELECT image_domains FROM api_clients WHERE enabled = 1 AND image_domains <> '' AND image_consent = 1");
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            foreach (imagesDomainsClean((string)$raw) as $d) $all[$d] = true;
        }
    } catch (\Throwable $e) {
        $all = [];
    }
    $hosts = array_keys($all);
    return $hosts;
}

function imagesConsentFrom($raw): ?int
{
    if ($raw === true || $raw === 1 || $raw === '1' || $raw === 'true') return 1;
    if ($raw === false || $raw === 0 || $raw === '0' || $raw === 'false') return 0;
    return null;
}

function imagesConsentNote(PDO $db, array $client, $raw): array
{
    $v = imagesConsentFrom($raw);
    $was = isset($client['image_consent']) ? (int)$client['image_consent'] : null;
    if ($v === null || $v === $was) return $client;
    $db->prepare("UPDATE api_clients SET image_consent = ?, image_consent_at = NOW() WHERE id = ?")->execute([$v, (int)$client['id']]);
    $client['image_consent'] = $v;
    return $client;
}

function imagesClientState(array $client): array
{
    $domains = imagesDomainsClean((string)($client['image_domains'] ?? ''));
    $state = !$domains ? 'off' : (isset($client['image_consent']) && (int)$client['image_consent'] === 1 ? 'copy' : 'no_consent');
    return ['images' => $state, 'image_domains' => $domains, 'copy_images' => isset($client['image_consent']) && (int)$client['image_consent'] === 1];
}

function imagesHostMatches(string $host, array $domains): bool
{
    $host = strtolower(rtrim($host, '.'));
    if ($host === '') return false;
    foreach ($domains as $d) {
        if ($host === $d || str_ends_with($host, '.' . $d)) return true;
    }
    return false;
}

function imagesRemoteUrls(string $text, array $domains, string $base = ''): array
{
    if ($text === '' || !$domains || !preg_match_all('~https?://[^\s\[\]"\'<>()]+~i', $text, $m, PREG_OFFSET_CAPTURE)) return [];
    $out = [];
    foreach ($m[0] as [$url, $at]) {
        $url = rtrim((string)$url, '.,;:!?');
        if (strlen($url) > IMAGES_REMOTE_URL_MAX) continue;
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) continue;
        if (!imagesHostMatches((string)$p['host'], $domains) || ($base !== '' && imagesOwnAt($base, $url))) continue;
        $tagged = $at >= 5 && strcasecmp(substr($text, $at - 5, 5), '[img]') === 0;
        if (!$tagged && !preg_match('/\.(?:jpe?g|png|gif|webp|avif|bmp)$/i', (string)($p['path'] ?? ''))) continue;
        $out[$url] = true;
    }
    return array_keys($out);
}

function imagesReplaceUrl(string $text, string $from, string $to): string
{
    if ($from === '' || $from === $to || !str_contains($text, $from)) return $text;
    $re = '~' . preg_quote($from, '~') . '(?=[.,;:!?]*(?:[\s\[\]"\'<>()]|$))~';
    return preg_replace_callback($re, static fn() => $to, $text) ?? $text;
}

function imagesRewriteTargets(): array
{
    return [
        ["SELECT id AS k, description AS t FROM whitelist WHERE description LIKE ?",
         "UPDATE whitelist SET description = ? WHERE id = ? AND description = ?", 'wl'],
        ["SELECT id AS k, description AS t FROM hash_content WHERE description LIKE ?",
         "UPDATE hash_content SET description = ? WHERE id = ? AND description = ?", 'idx'],
        ["SELECT id AS k, description AS t FROM wl_content_edits WHERE description LIKE ?",
         "UPDATE wl_content_edits SET description = ? WHERE id = ? AND description = ?", 'edit'],
        ["SELECT id AS k, body AS t FROM hash_comments WHERE body LIKE ?",
         "UPDATE hash_comments SET body = ? WHERE id = ? AND body = ?", 'cm'],
        ["SELECT CONCAT(page, CHAR(9), lang) AS k, body AS t FROM page_content WHERE body LIKE ?",
         "UPDATE page_content SET body = ? WHERE CONCAT(page, CHAR(9), lang) = ? AND body = ?", 'page'],
        ["SELECT CONCAT(page, CHAR(9), lang, CHAR(9), 'draft') AS k, draft_body AS t FROM page_content WHERE draft_body LIKE ?",
         "UPDATE page_content SET draft_body = ? WHERE CONCAT(page, CHAR(9), lang, CHAR(9), 'draft') = ? AND draft_body = ?", 'page'],
    ];
}

function imagesRewrite(PDO $db, string $from, string $to): int
{
    if ($from === '' || $from === $to) return 0;
    $n = 0;
    foreach (imagesRewriteTargets() as [$sel, $sql, $src]) {
        try {
            $st = $db->prepare($sel);
            $st->execute(['%' . likeEscape($from) . '%']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) continue;
            $up = $db->prepare($sql);
            foreach ($rows as $r) {
                $old = (string)$r['t'];
                $new = imagesReplaceUrl($old, $from, $to);
                if ($new === $old) continue;
                $up->execute([$new, $r['k'], $old]);
                $hit = $up->rowCount();
                $n += $hit;
                if ($hit < 1) continue;
                if ($src === 'wl') forumDescRewritten($db, (int)$r['k'], $old, $new);
                imagesRefsTouch($db, null, $src, (string)$r['k']);
            }
        } catch (\Throwable $e) {
            continue;
        }
    }
    return $n;
}

function imagesRemoteEnqueue(PDO $db, array $urls): int
{
    $n = 0;
    $st = $db->prepare("INSERT IGNORE INTO image_remote (url_sha, url, host) VALUES (?, ?, ?)");
    foreach ($urls as $u) {
        $u = (string)$u;
        if ($u === '' || strlen($u) > IMAGES_REMOTE_URL_MAX) continue;
        $st->execute([hash('sha256', $u), $u, mb_substr(strtolower((string)parse_url($u, PHP_URL_HOST)), 0, 255)]);
        $n += $st->rowCount();
    }
    return $n;
}

function imagesRemoteDone(PDO $db, array $cfg, array $urls): array
{
    $out = [];
    if (!$urls || imagesBase($cfg) === '') return $out;
    $st = $db->prepare("SELECT i.id, b.mime, b.w, b.h FROM image_remote r
                          JOIN images i ON i.id = r.image_id JOIN image_blobs b ON b.sha256 = i.blob_sha
                         WHERE r.url_sha = ? AND r.status = 'done'");
    $gone = null;
    try {
        $gone = $db->prepare("SELECT x.image_id AS id, x.mime, x.w, x.h, 1 AS removed FROM image_remote r JOIN image_removals x ON x.image_id = r.image_id
                               WHERE r.url_sha = ? AND r.status = 'ignored' AND r.error = 'moderation'");
    } catch (\Throwable $e) {
        $gone = null;
    }
    foreach ($urls as $u) {
        $st->execute([hash('sha256', (string)$u)]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r && $gone !== null) {
            $gone->execute([hash('sha256', (string)$u)]);
            $r = $gone->fetch(PDO::FETCH_ASSOC);
        }
        if ($r) $out[(string)$u] = imagesUrl($cfg, (int)$r['id'], (int)$r['w'], (int)$r['h'], !empty($r['removed']) ? imagesRemovedExt($r) : imagesExt($r));
    }
    return $out;
}

function imagesRemoteSettle(PDO $db, array $cfg, string $text, bool $queue = true): string
{
    try {
        $hosts = imagesRemoteHosts($db);
        if (!$hosts) return $text;
        $urls = imagesRemoteUrls($text, $hosts, imagesBase($cfg));
        if (!$urls) return $text;
        if ($queue) imagesRemoteEnqueue($db, $urls);
        foreach (imagesRemoteDone($db, $cfg, $urls) as $from => $to) $text = imagesReplaceUrl($text, (string)$from, $to);
    } catch (\Throwable $e) {
        if ($e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true)) throw $e;
        return $text;
    }
    return $text;
}

function imagesPublicIp(string $ip): bool
{
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | (defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : 0);
    return filter_var($ip, FILTER_VALIDATE_IP, $flags) !== false;
}

function imagesRemoteResolve(string $host): array
{
    $ips = [];
    foreach ((array)@gethostbynamel($host) as $ip) if (is_string($ip) && $ip !== '') $ips[] = $ip;
    if (function_exists('dns_get_record')) {
        foreach ((array)@dns_get_record($host, DNS_AAAA) as $r) {
            if (is_array($r) && !empty($r['ipv6'])) $ips[] = (string)$r['ipv6'];
        }
    }
    return array_values(array_unique($ips));
}

function imagesRemoteFetch(string $url, array $domains, int $maxBytes, array $io = [], array $cond = []): array
{
    $p = parse_url($url);
    if (!is_array($p)) return ['ok' => false, 'error' => 'bad_url'];
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    $host = strtolower((string)($p['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($p['user']) || isset($p['pass'])) return ['ok' => false, 'error' => 'bad_url'];
    $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
    if ($port !== ($scheme === 'https' ? 443 : 80)) return ['ok' => false, 'error' => 'bad_port'];
    if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false || !imagesHostMatches($host, $domains)) return ['ok' => false, 'error' => 'not_allowed'];
    $resolve = $io['resolve'] ?? 'imagesRemoteResolve';
    $ips = array_values(array_filter(array_map('strval', (array)$resolve($host)), static fn($ip) => $ip !== ''));
    $public = array_values(array_filter($ips, 'imagesPublicIp'));
    if (!$ips || count($public) !== count($ips)) return ['ok' => false, 'error' => 'private_address'];
    $get = $io['get'] ?? 'imagesRemoteGet';
    $r = $get($url, $host, $port, $public[0], $maxBytes, $cond);
    if (!is_array($r)) return ['ok' => false, 'error' => 'network'];
    if (!empty($r['ok']) && strlen((string)($r['bytes'] ?? '')) > $maxBytes) return ['ok' => false, 'error' => 'too_big'];
    foreach (['etag' => 255, 'last_modified' => 64] as $k => $max) {
        if (isset($r[$k]) && !preg_match('/^[\x20-\x7E]{0,' . $max . '}$/D', (string)$r[$k])) $r[$k] = '';
    }
    return $r;
}

function imagesRemoteGet(string $url, string $host, int $port, string $ip, int $maxBytes, array $cond = []): array
{
    if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'no_curl'];
    $buf = '';
    $over = false;
    $seen = ['etag' => '', 'last_modified' => ''];
    $headers = ['Accept: ' . IMAGES_REMOTE_ACCEPT];
    if (($cond['etag'] ?? '') !== '') $headers[] = 'If-None-Match: ' . preg_replace('/[\r\n]+/', '', (string)$cond['etag']);
    if (($cond['last_modified'] ?? '') !== '') $headers[] = 'If-Modified-Since: ' . preg_replace('/[\r\n]+/', '', (string)$cond['last_modified']);
    $ch = curl_init($url);
    if ($ch === false) return ['ok' => false, 'error' => 'network'];
    curl_setopt_array($ch, [
        CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_PROXY => '',
        CURLOPT_NOPROXY => '*',
        CURLOPT_CONNECTTIMEOUT => IMAGES_REMOTE_CONNECT,
        CURLOPT_TIMEOUT => IMAGES_REMOTE_TIMEOUT,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_USERAGENT => TRACKER_AGENT . ' (image copy)',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$seen): int {
            if (preg_match('/^(ETag|Last-Modified):\s*(.+?)\s*$/i', $line, $m)) {
                $seen[strtolower($m[1]) === 'etag' ? 'etag' : 'last_modified'] = mb_substr($m[2], 0, strtolower($m[1]) === 'etag' ? 255 : 64);
            }
            return strlen($line);
        },
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$buf, &$over, $maxBytes): int {
            if (strlen($buf) + strlen($chunk) > $maxBytes) {
                $over = true;
                return 0;
            }
            $buf .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $errno = curl_errno($ch);
    if ($over) return ['ok' => false, 'error' => 'too_big'];
    if ($ok === false || $errno !== 0) return ['ok' => false, 'error' => $errno === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network'];
    if ($code === 304 && $cond) return ['ok' => true, 'not_modified' => true] + $seen;
    if ($code >= 300 && $code < 400) return ['ok' => false, 'error' => 'redirect'];
    if ($code !== 200) return ['ok' => false, 'error' => 'http_' . $code];
    if ($buf === '') return ['ok' => false, 'error' => 'empty'];
    return ['ok' => true, 'bytes' => $buf] + $seen;
}

function imagesRemoteFailed(PDO $db, string $sha, int $tries, string $error): array
{
    $error = mb_substr($error, 0, 64);
    $tries++;
    $final = $tries >= IMAGES_REMOTE_TRIES
          || in_array($error, ['not_allowed', 'own_site', 'bad_url', 'bad_port', 'bad_type', 'too_big', 'too_many_pixels'], true);
    $up = $db->prepare("UPDATE image_remote SET tries = ?, error = ?, status = ?, next_at = NOW() + INTERVAL ? MINUTE WHERE url_sha = ?");
    $up->bindValue(1, min(255, $tries), PDO::PARAM_INT);
    $up->bindValue(2, $error);
    $up->bindValue(3, $final ? 'failed' : 'pending');
    $up->bindValue(4, [5, 30, 120, 720][$tries - 1] ?? 1440, PDO::PARAM_INT);
    $up->bindValue(5, $sha);
    $up->execute();
    return ['ok' => false, 'error' => $error, 'final' => $final];
}

function imagesRemoteCopy(PDO $db, array $cfg, string $sha, string $url, int $tries, array $hosts, array $io = []): array
{
    $f = imagesOwnAt(imagesBase($cfg), $url) ? ['ok' => false, 'error' => 'own_site'] : imagesRemoteFetch($url, $hosts, imagesMaxMb($cfg) * 1048576, $io);
    $stored = null;
    if (!empty($f['ok'])) {
        $name = basename((string)parse_url($url, PHP_URL_PATH));
        $stored = imagesStore($db, $cfg, null, (string)$f['bytes'], $name !== '' ? $name : 'image', 'copy', $url);
        if (empty($stored['ok']) && ($stored['code'] ?? '') === 'blocked') {
            $db->prepare("UPDATE image_remote SET status = 'ignored', error = 'moderation', image_id = ?, done_at = NOW() WHERE url_sha = ?")
               ->execute([(int)$stored['removal'], $sha]);
            return ['ok' => false, 'error' => 'blocked', 'final' => true, 'rewritten' => imagesRemoteSettleRows($db, $cfg, [$sha])];
        }
        if (empty($stored['ok']) && ($stored['code'] ?? '') === 'busy') return ['ok' => false, 'error' => 'busy', 'final' => false];
        if (empty($stored['ok'])) $f = ['ok' => false, 'error' => (string)($stored['code'] ?? 'bad_type')];
    }
    if (empty($f['ok'])) return imagesRemoteFailed($db, $sha, $tries, (string)($f['error'] ?? 'network'));
    $row = $stored['row'];
    $id = (int)$row['id'];
    $db->prepare("UPDATE images SET public_at = COALESCE(public_at, NOW()) WHERE id = ?")->execute([$id]);
    $db->prepare("UPDATE image_remote SET status = 'done', image_id = ?, error = '', done_at = NOW(), etag = ?, last_modified = ?, bytes_sha = ?,
                         checked_at = NOW(), check_after = NOW() + INTERVAL 1 DAY, checks = 0 WHERE url_sha = ?")
       ->execute([$id, (string)($f['etag'] ?? ''), (string)($f['last_modified'] ?? ''), hash('sha256', (string)$f['bytes']), $sha]);
    $to = imagesUrl($cfg, $id, (int)$row['w'], (int)$row['h'], imagesExt($row));
    return ['ok' => true, 'image' => $id, 'url' => $to, 'rewritten' => imagesRemoteSettleRows($db, $cfg, [$sha])];
}

function imagesRemoteRepoint(PDO $db, array $cfg, array $old, array $new): int
{
    imagesRefsEnsure($db, $cfg);
    $oldId = (int)$old['id'];
    $map = [];
    foreach ([['w', 'h'], ['full_w', 'full_h']] as [$w, $h]) {
        $from = imagesUrl($cfg, $oldId, (int)$old[$w], (int)$old[$h], imagesExt($old));
        $to = imagesUrl($cfg, (int)$new['id'], (int)$new[$w], (int)$new[$h], imagesExt($new));
        $map[$from . '?full=1'] = $to . '?full=1';
        $map[$from] = $to;
    }
    $st = $db->prepare("SELECT src, src_key FROM image_refs WHERE image_id = ?");
    $st->execute([$oldId]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $text = imagesRefsTextOf($db, (string)$r['src'], (string)$r['src_key']);
        if ($text === null) continue;
        $next = $text;
        foreach ($map as $from => $to) $next = imagesReplaceUrl($next, $from, $to);
        if ($next !== $text && imagesRefsWrite($db, (string)$r['src'], (string)$r['src_key'], $text, $next, $cfg)) $n++;
    }
    return $n;
}

function imagesRemoteRevalidate(PDO $db, array $cfg, array $r, array $hosts, array $io = []): string
{
    $sha = (string)$r['url_sha'];
    $checks = (int)$r['checks'];
    $later = static function (int $checks) use ($db, $sha): void {
        $days = IMAGES_RECHECK_DAYS[min(max(0, $checks), count(IMAGES_RECHECK_DAYS) - 1)];
        $up = $db->prepare("UPDATE image_remote SET checks = ?, checked_at = NOW(), check_after = NOW() + INTERVAL ? DAY WHERE url_sha = ?");
        $up->bindValue(1, min(65535, $checks), PDO::PARAM_INT);
        $up->bindValue(2, $days, PDO::PARAM_INT);
        $up->bindValue(3, $sha);
        $up->execute();
    };
    $old = $r['image_id'] !== null ? imagesRow($db, (int)$r['image_id']) : null;
    if ($old === null) {
        $db->prepare("UPDATE image_remote SET check_after = NULL WHERE url_sha = ?")->execute([$sha]);
        return 'gone';
    }
    $cond = ['etag' => (string)$r['etag'], 'last_modified' => (string)$r['last_modified']];
    $f = imagesRemoteFetch((string)$r['url'], $hosts, imagesMaxMb($cfg) * 1048576, $io, array_filter($cond, static fn($v) => $v !== ''));
    if (empty($f['ok'])) {
        $later(0);
        return 'failed';
    }
    $etag = (string)($f['etag'] ?? '') !== '' ? (string)$f['etag'] : (string)$r['etag'];
    $lm = (string)($f['last_modified'] ?? '') !== '' ? (string)$f['last_modified'] : (string)$r['last_modified'];
    $db->prepare("UPDATE image_remote SET etag = ?, last_modified = ? WHERE url_sha = ?")->execute([$etag, $lm, $sha]);
    if (!empty($f['not_modified']) || hash('sha256', (string)($f['bytes'] ?? '')) === (string)$r['bytes_sha']) {
        $later($checks + 1);
        return 'same';
    }
    $name = basename((string)parse_url((string)$r['url'], PHP_URL_PATH));
    $stored = imagesStore($db, $cfg, null, (string)$f['bytes'], $name !== '' ? $name : 'image', 'copy', (string)$r['url']);
    if (empty($stored['ok'])) {
        $later(0);
        return 'failed';
    }
    $new = $stored['row'];
    if ((int)$new['id'] === (int)$old['id']) {
        $later($checks + 1);
        return 'same';
    }
    $db->prepare("UPDATE images SET public_at = COALESCE(public_at, NOW()) WHERE id = ?")->execute([(int)$new['id']]);
    $db->prepare("UPDATE image_remote SET image_id = ?, bytes_sha = ?, done_at = NOW(), checks = 0, checked_at = NOW(), check_after = NOW() + INTERVAL 1 DAY
                   WHERE url_sha = ?")->execute([(int)$new['id'], hash('sha256', (string)$f['bytes']), $sha]);
    imagesRemoteRepoint($db, $cfg, $old, $new);
    if (!imagesReferenced($db, (int)$old['id'], false)) imagesDelete($db, (int)$old['id']);
    return 'changed';
}

function imagesRemoteRecheckSoon(PDO $db, array $cfg, string $text): int
{
    $hosts = imagesRemoteHosts($db);
    if (!$hosts) return 0;
    $shas = array_map(static fn($u) => hash('sha256', (string)$u), imagesRemoteUrls($text, $hosts, imagesBase($cfg)));
    if (!$shas) return 0;
    $in = implode(',', array_fill(0, count($shas), '?'));
    $st = $db->prepare("UPDATE image_remote SET check_after = NOW() WHERE status = 'done' AND url_sha IN ($in) AND (check_after IS NULL OR check_after > NOW())");
    $st->execute($shas);
    return $st->rowCount();
}

function imagesRemoteTick(PDO $db, array $cfg, array $io = []): array
{
    $out = ['hosts' => 0, 'queued' => 0, 'copied' => 0, 'failed' => 0, 'rewritten' => 0, 'repaired' => 0, 'rechecked' => 0, 'changed' => 0, 'error' => null];
    try {
        $out['repaired'] = imagesOwnCopiesRepair($db, $cfg)['images'];
    } catch (\Throwable $e) {
        $out['error'] = $e->getMessage();
    }
    $hosts = imagesRemoteHosts($db, true);
    $out['hosts'] = count($hosts);
    if (!$hosts) return $out;
    if (imagesBase($cfg) === '') {
        $out['error'] = 'site_url';
        return $out;
    }
    try {
        if (!empty($io['force_scan'])) $out['queued'] = imagesRefsRebuild($db, $cfg)['queued'];
        $start = microtime(true);
        $budget = (float)($io['budget'] ?? IMAGES_REMOTE_BUDGET);
        $where = [];
        $args = [];
        foreach ($hosts as $h) {
            $where[] = 'host = ? OR host LIKE ?';
            array_push($args, $h, '%.' . likeEscape($h));
        }
        $limit = IMAGES_REMOTE_PER_RUN;
        $st = $db->prepare("SELECT url_sha, url, tries FROM image_remote WHERE status = 'pending' AND next_at <= NOW() AND ("
                           . implode(' OR ', $where) . ") ORDER BY next_at, created_at LIMIT " . $limit);
        $st->execute($args);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (microtime(true) - $start > $budget) break;
            try {
                $c = imagesRemoteCopy($db, $cfg, (string)$r['url_sha'], (string)$r['url'], (int)$r['tries'], $hosts, $io);
            } catch (\Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                error_log('[images] the copy of ' . $r['url'] . ': ' . $e->getMessage());
                $c = imagesRemoteFailed($db, (string)$r['url_sha'], (int)$r['tries'], 'internal');
            }
            if (!empty($c['ok'])) {
                $out['copied']++;
                $out['rewritten'] += (int)$c['rewritten'];
            } else {
                $out['failed']++;
            }
        }
        $st = $db->prepare("SELECT url_sha, url, image_id, etag, last_modified, bytes_sha, checks FROM image_remote
                             WHERE status = 'done' AND check_after IS NOT NULL AND check_after <= NOW() AND (" . implode(' OR ', $where) . ")
                             ORDER BY check_after LIMIT " . IMAGES_RECHECK_PER_RUN);
        $st->execute($args);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (microtime(true) - $start > $budget) break;
            try {
                $res = imagesRemoteRevalidate($db, $cfg, $r, $hosts, $io);
            } catch (\Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                error_log('[images] the check of ' . $r['url'] . ': ' . $e->getMessage());
                $db->prepare("UPDATE image_remote SET checked_at = NOW(), check_after = NOW() + INTERVAL 1 DAY WHERE url_sha = ?")->execute([$r['url_sha']]);
                $res = 'failed';
            }
            $out['rechecked']++;
            if ($res === 'changed') $out['changed']++;
        }
    } catch (\Throwable $e) {
        $out['error'] = $e->getMessage();
    }
    return $out;
}

function imagesRemoteList(PDO $db, string $status, int $page): array
{
    $status = in_array($status, ['pending', 'failed', 'done', 'ignored'], true) ? $status : 'pending';
    $st = $db->prepare("SELECT COUNT(*) FROM image_remote WHERE status = ?");
    $st->execute([$status]);
    $total = (int)$st->fetchColumn();
    $pages = max(1, (int)ceil($total / IMAGES_REMOTE_PER_PAGE));
    $page = max(1, min($page, $pages));
    $st = $db->prepare("SELECT url_sha, url, host, status, tries, error, image_id, created_at, next_at, done_at
                          FROM image_remote WHERE status = ? ORDER BY created_at DESC, url_sha LIMIT ? OFFSET ?");
    $st->bindValue(1, $status);
    $st->bindValue(2, IMAGES_REMOTE_PER_PAGE, PDO::PARAM_INT);
    $st->bindValue(3, ($page - 1) * IMAGES_REMOTE_PER_PAGE, PDO::PARAM_INT);
    $st->execute();
    $rows = array_map(static fn($r) => [
        'id' => (string)$r['url_sha'], 'url' => (string)$r['url'], 'host' => (string)$r['host'], 'status' => (string)$r['status'],
        'tries' => (int)$r['tries'], 'error' => (string)$r['error'], 'image_id' => $r['image_id'] === null ? null : (int)$r['image_id'],
        'created_at' => (string)$r['created_at'], 'next_at' => (string)$r['next_at'], 'done_at' => (string)($r['done_at'] ?? ''),
    ], $st->fetchAll(PDO::FETCH_ASSOC));
    return ['status' => $status, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => IMAGES_REMOTE_PER_PAGE];
}

function imagesRemoteRetry(PDO $db, string $sha): bool
{
    $st = $db->prepare("UPDATE image_remote SET status = 'pending', tries = 0, error = '', next_at = NOW() WHERE url_sha = ? AND status IN ('failed', 'ignored')");
    $st->execute([$sha]);
    return $st->rowCount() === 1;
}

function imagesRemoteForget(PDO $db, string $sha): bool
{
    $st = $db->prepare("UPDATE image_remote SET status = 'ignored', error = 'removed', next_at = NOW() WHERE url_sha = ? AND status IN ('pending', 'failed')");
    $st->execute([$sha]);
    return $st->rowCount() === 1;
}

function imagesRemoteAll(PDO $db, bool $retry): int
{
    return (int)$db->exec($retry ? "UPDATE image_remote SET status = 'pending', tries = 0, error = '', next_at = NOW() WHERE status = 'failed'"
                                 : "UPDATE image_remote SET status = 'ignored', error = 'removed', next_at = NOW() WHERE status = 'failed'");
}
