<?php
require_once __DIR__ . '/usermedia.php';
require_once __DIR__ . '/imagerefs.php';
require_once __DIR__ . '/imageplaces.php';
require_once __DIR__ . '/imagesremote.php';
require_once __DIR__ . '/imagespanel.php';

const IMAGES_TILE_EDGE = 240;
const IMAGES_PER_PAGE = 40;
const IMAGES_RATE_PER_MINUTE = 30;
const IMAGES_SWEEP_SECONDS = 3600;
const IMAGES_SWEEP_BATCH = 200;
const IMAGES_BASES_PAST = 10;
const IMAGES_SWEEP_ALWAYS = 20;
const IMAGES_MISSES_PER_MINUTE = 120;

function imagesMaxMb(array $cfg): int
{
    return max(1, min(20, (int)($cfg['images_max_mb'] ?? 8) ?: 8));
}

function imagesMaxEdge(array $cfg): int
{
    return max(640, min(4096, (int)($cfg['images_max_edge'] ?? 2048) ?: 2048));
}

function imagesMaxMpx(array $cfg): int
{
    return max(4, min(40, (int)($cfg['images_max_mpx'] ?? 24) ?: 24));
}

function imagesQuality(array $cfg): int
{
    return max(50, min(95, (int)($cfg['images_webp_quality'] ?? 82) ?: 82));
}

function imagesPerDay(array $cfg): int
{
    return max(0, min(1000, (int)($cfg['images_per_day'] ?? 60)));
}

function imagesQuotaMb(array $cfg): int
{
    return max(0, min(100000, (int)($cfg['images_quota_mb'] ?? 250)));
}

function imagesPerDayMb(array $cfg): int
{
    return max(0, min(100000, (int)($cfg['images_per_day_mb'] ?? 100)));
}

function imagesUnusedHours(array $cfg): int
{
    return max(1, min(720, (int)($cfg['images_unused_hours'] ?? 48) ?: 48));
}

function imagesMediaCfg(array $cfg): array
{
    return array_merge($cfg, ['avatar_max_kb' => (string)(imagesMaxMb($cfg) * 1024), 'avatar_max_mp' => (string)imagesMaxMpx($cfg)]);
}

function imagesMaxBytes(array $cfg): int
{
    return userMediaMaxBytes(imagesMediaCfg($cfg));
}

function imagesMayUpload(PDO $db, array $cfg, ?array $user): bool
{
    static $known = [];
    $id = (int)($user['id'] ?? 0);
    if ($id <= 0 || !usersEnabled($cfg)) return false;
    return $known[$id] ??= userIdHasPermission($db, $cfg, $id, 'content.images');
}

function imagesBase(array $cfg): string
{
    $base = rtrim(trim((string)($cfg['site_url'] ?? '')), '/');
    if (preg_match('#^https?://#i', $base)) return $base . '/';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || !preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host)) return '';
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    return ($https ? 'https' : 'http') . '://' . $host . getBaseUrl();
}

function imagesUrl(array $cfg, int $id, int $w, int $h, string $ext): string
{
    return imagesBase($cfg) . 'i/' . $id . '-' . $w . 'x' . $h . '.' . ($ext === 'gif' ? 'gif' : 'webp');
}

function imagesOwnUrlAt(string $base, string $url): ?array
{
    if ($base === '' || strlen($url) <= strlen($base) || strncasecmp($url, $base, strlen($base)) !== 0) return null;
    if (!preg_match('#^i/(\d{1,10})-(\d{1,5})x(\d{1,5})\.(webp|gif)$#', substr($url, strlen($base)), $m)) return null;
    if ((int)$m[2] < 1 || (int)$m[3] < 1) return null;
    return ['id' => (int)$m[1], 'w' => (int)$m[2], 'h' => (int)$m[3], 'ext' => $m[4]];
}

function imagesOwnAt(string $base, string $url): bool
{
    $b = parse_url($base);
    $u = parse_url($url);
    if (!is_array($b) || !is_array($u) || empty($b['host']) || empty($u['host'])) return false;
    if (strtolower(rtrim((string)$u['host'], '.')) !== strtolower(rtrim((string)$b['host'], '.'))) return false;
    $path = (string)($b['path'] ?? '/');
    return strncmp((string)($u['path'] ?? '/'), $path, strlen($path)) === 0;
}

function imagesOwnStoreUrl(string $base, string $url): ?array
{
    if (!imagesOwnAt($base, $url)) return null;
    return imagesOwnUrlAt($base, (string)preg_replace('#^https?://#i', (string)parse_url($base, PHP_URL_SCHEME) . '://', $url));
}

function imagesBasesPast(array $cfg): array
{
    return array_slice(preg_split('/\s+/', trim((string)($cfg['images_bases_past'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, IMAGES_BASES_PAST);
}

function imagesBaseSame(string $a, string $b): bool
{
    $key = static function (string $base): string {
        $p = parse_url($base) ?: [];
        return strtolower(rtrim((string)($p['host'] ?? ''), '.')) . ':' . ($p['port'] ?? '') . '/' . trim((string)($p['path'] ?? ''), '/');
    };
    return $key($a) === $key($b);
}

function imagesBaseMoved(PDO $db, array $cfg, string $from, string $to): void
{
    if ($from === '' || $to === '' || imagesBaseSame($from, $to)) return;
    $past = array_filter(imagesBasesPast($cfg), static fn(string $b): bool => !imagesBaseSame($b, $from) && !imagesBaseSame($b, $to));
    setSettings($db, ['images_bases_past' => implode("\n", array_slice([$from, ...$past], 0, IMAGES_BASES_PAST)), 'images_readdress' => '1']);
}

function imagesOwn(array $cfg, string $url): ?array
{
    foreach ([imagesBase($cfg), ...imagesBasesPast($cfg)] as $base) {
        $own = $base === '' ? null : imagesOwnStoreUrl($base, $url);
        if ($own !== null) return $own['id'] > 0 ? $own : null;
    }
    return null;
}

function imagesRefusal(array $cfg, string $key, int $status, string $detail = '', array $vars = []): array
{
    $codes = ['api.media.too_large' => 'too_big', 'api.media.too_many_px' => 'too_many_pixels',
              'api.media.too_big_to_process' => 'too_many_pixels', 'api.media.store_failed' => 'upload_failed', 'api.media.busy' => 'busy',
              'api.images.daily_limit' => 'daily_limit', 'api.images.daily_mb' => 'daily_mb', 'api.images.quota' => 'quota',
              'api.images.shape' => 'bad_shape', 'api.images.blocked' => 'blocked'];
    $vars += ['kb' => (int)floor(imagesMaxBytes($cfg) / 1024), 'mp' => imagesMaxMpx($cfg), 'px' => $detail,
              'kind' => strtoupper($detail), 'n' => imagesPerDay($cfg), 'max' => imagesQuotaMb($cfg), 'mb' => imagesPerDayMb($cfg)];
    return ['ok' => false, 'status' => $status, 'code' => $codes[$key] ?? 'bad_type', 'message' => __($key, $vars)];
}

function imagesUsage(PDO $db, int $userId): array
{
    $st = $db->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(bytes), 0) AS b FROM image_uploads WHERE user_id = ? AND created_at > NOW() - INTERVAL 1 DAY");
    $st->execute([$userId]);
    $t = $st->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'b' => 0];
    $st = $db->prepare("SELECT COALESCE(SUM(b.bytes), 0) FROM images i JOIN image_blobs b ON b.sha256 = i.blob_sha WHERE i.user_id = ?");
    $st->execute([$userId]);
    return ['today' => (int)$t['n'], 'today_bytes' => (int)$t['b'], 'bytes' => (int)$st->fetchColumn()];
}

function imagesCleanName(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = (string)preg_replace('/[\x00-\x1F\x7F]+/u', '', $name);
    return mb_substr(trim($name), 0, 120);
}

function imagesShapeOk(int $w, int $h, float $maxRatio): bool
{
    if ($maxRatio <= 0) return true;
    return $w > 0 && $h > 0 && max($w / $h, $h / $w) <= $maxRatio;
}

function imagesLimitHit(PDO $db, array $cfg, int $userId, int $sent, int $kept): ?array
{
    $use = imagesUsage($db, $userId);
    if (imagesPerDay($cfg) > 0 && $use['today'] >= imagesPerDay($cfg)) return imagesRefusal($cfg, 'api.images.daily_limit', 429);
    if (imagesPerDayMb($cfg) > 0 && $use['today_bytes'] + $sent > imagesPerDayMb($cfg) * 1048576) return imagesRefusal($cfg, 'api.images.daily_mb', 429);
    $quota = imagesQuotaMb($cfg) * 1048576;
    if ($quota > 0 && ($use['bytes'] >= $quota || $use['bytes'] + $kept > $quota)) {
        return imagesRefusal($cfg, 'api.images.quota', 403, '', ['used' => (int)ceil($use['bytes'] / 1048576)]);
    }
    return null;
}

function imagesStore(PDO $db, array $cfg, ?int $userId, string $bytes, string $name, string $source = 'upload', ?string $sourceUrl = null, array $opts = []): array
{
    $sha = hash('sha256', $bytes);
    $blocked = imagesBlockedSha($db, $sha);
    if ($blocked !== null) {
        if ($source === 'copy') return ['ok' => false, 'code' => 'blocked', 'removal' => (int)$blocked['image_id']];
        return imagesRefusal($cfg, 'api.images.blocked', 403);
    }
    $ratio = (float)($opts['max_ratio'] ?? 0);
    $mine = static function () use ($db, $userId, $sha): int {
        $st = $db->prepare("SELECT id FROM images WHERE user_id <=> ? AND blob_sha = ? AND removal_at IS NULL ORDER BY id LIMIT 1");
        $st->execute([$userId, $sha]);
        return (int)($st->fetchColumn() ?: 0);
    };
    $row = ($have = $mine()) > 0 ? imagesRow($db, $have) : null;
    if ($row !== null) {
        if (!imagesShapeOk((int)$row['full_w'], (int)$row['full_h'], $ratio)) return imagesRefusal($cfg, 'api.images.shape', 400);
        return ['ok' => true, 'row' => $row, 'existing' => true];
    }
    if ($userId !== null && ($hit = imagesLimitHit($db, $cfg, $userId, strlen($bytes), 0)) !== null) return $hit;
    $kept = $db->prepare("SELECT bytes, full_w, full_h FROM image_blobs WHERE sha256 = ?");
    $kept->execute([$sha]);
    $known = $kept->fetch(PDO::FETCH_ASSOC) ?: null;
    $p = null;
    $draw = static function () use (&$p, $bytes, $cfg, $source): ?array {
        $p = imagesProcess($bytes, $cfg, $source === 'copy' ? imagesMaxMb($cfg) * 1048576 : null);
        return !empty($p['ok']) ? null
             : imagesRefusal($cfg, (string)($p['error'] ?? 'api.media.store_failed'), (int)($p['status'] ?? 400), (string)($p['detail'] ?? ''));
    };
    if ($known === null && ($bad = $draw()) !== null) return $bad;
    $shape = $known ?? $p;
    if (!imagesShapeOk((int)$shape['full_w'], (int)$shape['full_h'], $ratio)) return imagesRefusal($cfg, 'api.images.shape', 400);

    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        if ($userId !== null) $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$userId]);
        if ($p === null) {
            $lock = $db->prepare("SELECT 1 FROM image_blobs WHERE sha256 = ? FOR UPDATE");
            $lock->execute([$sha]);
            if ($lock->fetchColumn() === false && ($bad = $draw()) !== null) {
                if ($own) $db->rollBack();
                return $bad;
            }
        }
        $size = $p !== null ? strlen($p['page']) + strlen((string)$p['full']) : (int)$known['bytes'];
        $have = $mine();
        if ($userId !== null && $have === 0 && ($hit = imagesLimitHit($db, $cfg, $userId, strlen($bytes), $size)) !== null) {
            if ($own) $db->rollBack();
            return $hit;
        }
        if ($p !== null) {
            $ins = $db->prepare("INSERT IGNORE INTO image_blobs (sha256, mime, animated, w, h, full_w, full_h, bytes, data_page, data_full, data_thumb)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ([$sha, $p['mime'], (int)$p['animated'], (int)$p['w'], (int)$p['h'], (int)$p['full_w'], (int)$p['full_h'], (int)$size] as $i => $v) {
                $ins->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $ins->bindValue(9, $p['page'], PDO::PARAM_LOB);
            $ins->bindValue(10, $p['full'], $p['full'] === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
            $ins->bindValue(11, $p['thumb'], PDO::PARAM_LOB);
            $ins->execute();
        }
        $id = $have;
        if ($have === 0) {
            $db->prepare("INSERT INTO images (user_id, blob_sha, name, source, source_url) VALUES (?, ?, ?, ?, ?)")
               ->execute([$userId, $sha, imagesCleanName($name), $source === 'copy' ? 'copy' : 'upload', $sourceUrl === null ? null : mb_substr($sourceUrl, 0, 500)]);
            $id = (int)$db->lastInsertId();
            if ($userId !== null) $db->prepare("INSERT INTO image_uploads (user_id, bytes) VALUES (?, ?)")->execute([$userId, strlen($bytes)]);
        }
        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return ['ok' => true, 'row' => imagesRow($db, $id), 'existing' => $have > 0];
}

function imagesRow(PDO $db, int $id): ?array
{
    $st = $db->prepare("SELECT i.id, i.user_id, i.blob_sha, i.name, i.source, i.source_url, i.created_at, i.public_at, i.checked_at,
                               i.removal_at, i.dead_since,
                               (i.checked_at IS NOT NULL AND i.checked_at > NOW() - INTERVAL " . IMAGES_PUBLIC_RECHECK_MINUTES . " MINUTE) AS fresh,
                               b.mime, b.animated, b.w, b.h, b.full_w, b.full_h, b.bytes
                          FROM images i JOIN image_blobs b ON b.sha256 = i.blob_sha WHERE i.id = ?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function imagesExt(array $r): string
{
    return ($r['mime'] ?? '') === 'image/gif' ? 'gif' : 'webp';
}

function imagesRowOut(array $cfg, array $r): array
{
    $id = (int)$r['id'];
    $url = imagesUrl($cfg, $id, (int)$r['w'], (int)$r['h'], imagesExt($r));
    return [
        'id' => $id,
        'url' => $url,
        'thumb_url' => !$r['animated'] && max((int)$r['w'], (int)$r['h']) <= IMAGES_TILE_EDGE ? $url
            : imagesBase($cfg) . 'api.php?endpoint=image&id=' . $id . '&w=' . (int)$r['w'] . '&h=' . (int)$r['h'] . '&ext=' . imagesExt($r) . '&small=1',
        'full_url' => imagesUrl($cfg, $id, (int)$r['full_w'], (int)$r['full_h'], imagesExt($r)),
        'w' => (int)$r['w'], 'h' => (int)$r['h'], 'full_w' => (int)$r['full_w'], 'full_h' => (int)$r['full_h'],
        'bytes' => (int)$r['bytes'], 'name' => (string)$r['name'], 'created_at' => (string)$r['created_at'], 'created_ts' => dbInstant($r['created_at']),
        'used' => array_key_exists('used', $r) ? (bool)$r['used'] : $r['public_at'] !== null, 'animated' => (bool)$r['animated'],
        'public' => $r['public_at'] !== null, 'removal' => ($r['removal_at'] ?? null) !== null,
    ];
}

function imagesLimits(PDO $db, array $cfg, int $userId, ?int $maxBytes = null): array
{
    $u = imagesUsage($db, $userId);
    return ['max_bytes' => $maxBytes ?? imagesMaxBytes($cfg), 'max_edge' => imagesMaxEdge($cfg), 'max_mpx' => imagesMaxMpx($cfg),
            'per_day' => imagesPerDay($cfg), 'today' => $u['today'],
            'per_day_bytes' => imagesPerDayMb($cfg) * 1048576, 'today_bytes' => $u['today_bytes'],
            'quota_bytes' => imagesQuotaMb($cfg) * 1048576, 'used_bytes' => $u['bytes']];
}

function imagesList(PDO $db, array $cfg, int $userId, int $page, ?int $maxBytes = null): array
{
    imagesRefsEnsure($db, $cfg);
    $st = $db->prepare("SELECT COUNT(*) FROM images WHERE user_id = ? AND removal_at IS NULL");
    $st->execute([$userId]);
    $total = (int)$st->fetchColumn();
    $page = max(1, min($page, max(1, (int)ceil($total / IMAGES_PER_PAGE))));
    $st = $db->prepare("SELECT i.id, i.user_id, i.blob_sha, i.name, i.source, i.source_url, i.created_at, i.public_at, i.checked_at, i.removal_at,
                               (SELECT COUNT(*) FROM image_refs r WHERE r.image_id = i.id) AS used,
                               b.mime, b.animated, b.w, b.h, b.full_w, b.full_h, b.bytes
                          FROM images i JOIN image_blobs b ON b.sha256 = i.blob_sha
                         WHERE i.user_id = ? AND i.removal_at IS NULL ORDER BY used DESC, i.id DESC LIMIT ? OFFSET ?");
    $st->bindValue(1, $userId, PDO::PARAM_INT);
    $st->bindValue(2, IMAGES_PER_PAGE, PDO::PARAM_INT);
    $st->bindValue(3, ($page - 1) * IMAGES_PER_PAGE, PDO::PARAM_INT);
    $st->execute();
    $rows = array_map(fn($r) => imagesRowOut($cfg, $r), $st->fetchAll(PDO::FETCH_ASSOC));
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => IMAGES_PER_PAGE, 'limits' => imagesLimits($db, $cfg, $userId, $maxBytes)];
}

function imagesReferenced(PDO $db, int $id, bool $publishedOnly): bool
{
    imagesRefsEnsure($db);
    $st = $db->prepare("SELECT user_id, public_at FROM images WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    foreach (imagesRefsWhere($db, $id) as $r) {
        $s = imagesRefState($db, (string)$r['src'], (string)$r['src_key']);
        if ($s['state'] === 'dead' || !imagesRefCounts($s, $row)) continue;
        if (!$publishedOnly || $s['state'] === 'published') return true;
    }
    return false;
}

function imagesIsPublic(PDO $db, array $row): bool
{
    if ((string)($row['source'] ?? '') === 'copy') return true;
    if (!imagesRefsReady($db)) return $row['public_at'] !== null;
    if ($row['public_at'] !== null && !empty($row['fresh'])) return true;
    return imagesVisibilitySync($db, [(int)$row['id']])['public'] > 0;
}

function imagesHave(): string { return trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')); }

function imagesServe(PDO $db, int $id, int $w, int $h, string $ext, bool $wantFull, ?int $viewerId, bool $moderator, bool $small = false, string $have = ''): ?array
{
    $row = imagesRow($db, $id);
    if ($row === null || $ext !== imagesExt($row)) return null;
    $isPage = $w === (int)$row['w'] && $h === (int)$row['h'];
    $isFull = $w === (int)$row['full_w'] && $h === (int)$row['full_h'];
    if (!$isPage && !$isFull) return null;
    $owner = $viewerId !== null && $row['user_id'] !== null && $viewerId === (int)$row['user_id'];
    $public = ($owner || $moderator) ? $row['public_at'] !== null : imagesIsPublic($db, $row);
    if (!$public && !$owner && !$moderator && !($viewerId !== null && imagesPlaceViewerMay($db, $row, $viewerId))) return null;
    $read = static function (string $column) use ($db, $row): string {
        $st = $db->prepare("SELECT $column FROM image_blobs WHERE sha256 = ?");
        $st->execute([$row['blob_sha']]);
        return (string)$st->fetchColumn();
    };
    $data = $small ? $read('data_thumb') : '';
    $variant = $data !== '' ? 'small' : (($wantFull || !$isPage) && !$small ? 'full' : 'page');
    $img = ['data' => $data, 'mime' => $variant === 'small' ? 'image/webp' : (string)$row['mime'], 'public' => $public,
            'etag' => '"' . substr((string)$row['blob_sha'], 0, 16) . '-' . $variant . '"',
            'name' => 'image-' . $id . '.' . ($variant === 'small' ? 'webp' : imagesExt($row))];
    if ($have === $img['etag']) return ['data' => null] + $img;
    if ($data === '') $img['data'] = $read($variant === 'full' ? 'COALESCE(data_full, data_page)' : 'data_page');
    if ($img['data'] === '') return null;
    if ($public && !$owner && !$moderator && !$wantFull && !$small) pictureFileKeep($db, getSettings($db), $id, "$id-{$w}x$h.$ext", $img['data']);
    return $img;
}

function imagesSend(array $img): void
{
    header('ETag: ' . $img['etag']);
    header('Cache-Control: ' . ($img['public'] ? 'public, max-age=86400' : 'private, no-cache'));
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-site');
    header_remove('Expires');
    header_remove('Pragma');
    header_remove('Content-Security-Policy');
    header_remove('Content-Security-Policy-Report-Only');
    header("Content-Security-Policy: default-src 'none'");
    if ($img['data'] === null || imagesHave() === $img['etag']) {
        http_response_code(304);
        exit;
    }
    header('Content-Type: ' . $img['mime']);
    header('Content-Length: ' . strlen($img['data']));
    header('Content-Disposition: inline; filename="' . $img['name'] . '"');
    header('Accept-Ranges: none');
    echo $img['data'];
    exit;
}

function imagesTilesTick(PDO $db, array $cfg, float $seconds = 10.0): int
{
    $after = (string)($cfg['images_tiles_at'] ?? '');
    if ($after === 'done') return 0;
    $until = microtime(true) + $seconds;
    $next = $db->prepare("SELECT sha256, data_page FROM image_blobs WHERE sha256 > ? AND data_thumb IS NULL AND (animated = 1 OR GREATEST(w, h) > " . IMAGES_TILE_EDGE . ") ORDER BY sha256 LIMIT 1");
    $put = $db->prepare("UPDATE image_blobs SET data_thumb = ? WHERE sha256 = ?");
    $made = 0;
    do {
        $next->execute([$after]);
        $r = $next->fetch(PDO::FETCH_ASSOC);
        if (!$r) { $after = 'done'; break; }
        $p = userMediaPrepare((string)$r['data_page'], imagesMediaCfg($cfg), IMAGES_TILE_EDGE, PHP_INT_MAX);
        if (($p['error'] ?? '') === 'api.media.busy') break;
        $put->execute([empty($p['ok']) ? '' : imagesTile($p['im'], true), $r['sha256']]);
        $after = (string)$r['sha256'];
        $made++;
    } while (microtime(true) < $until);
    setSettings($db, ['images_tiles_at' => $after]);
    return $made;
}

function imagesDelete(PDO $db, int $id): bool
{
    $st = $db->prepare("SELECT blob_sha FROM images WHERE id = ?");
    $st->execute([$id]);
    $sha = $st->fetchColumn();
    if ($sha === false) return false;
    thumbsForget($db, $id);
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $db->prepare("SELECT sha256 FROM image_blobs WHERE sha256 = ? FOR UPDATE")->execute([$sha]);
        $db->prepare("DELETE FROM images WHERE id = ?")->execute([$id]);
        $db->prepare("DELETE FROM image_refs WHERE image_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM image_remote WHERE image_id = ? AND status = 'done'")->execute([$id]);
        $db->prepare("DELETE FROM image_blobs WHERE sha256 = ? AND NOT EXISTS (SELECT 1 FROM images WHERE blob_sha = ?)")->execute([$sha, $sha]);
        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return true;
}

function imagesSweepPct(array $cfg): int
{
    return max(0, min(100, (int)($cfg['images_sweep_max_pct'] ?? 10)));
}

function imagesSweepHeld(array $cfg): ?array
{
    $h = json_decode((string)($cfg['images_sweep_held'] ?? ''), true);
    return is_array($h) && (int)($h['n'] ?? 0) > 0 ? ['n' => (int)$h['n'], 'of' => (int)($h['of'] ?? 0), 'at' => (int)($h['at'] ?? 0)] : null;
}

function imagesSweep(PDO $db, array $cfg, bool $force = false, bool $agreed = false): int
{
    if (!$force && imagesRefsReady($db, $cfg) && time() - (int)($cfg['images_swept_at'] ?? 0) < IMAGES_SWEEP_SECONDS) return 0;
    setSettings($db, ['images_swept_at' => (string)time()]);
    $db->exec("DELETE FROM image_uploads WHERE created_at < NOW() - INTERVAL 2 DAY");
    $base = imagesBase($cfg);
    if ($base === '') return 0;
    imagesBaseMoved($db, $cfg, (string)($cfg['images_refs_base'] ?? ''), $base);
    $cfg = array_merge($cfg, array_intersect_key(getSettings($db, true), ['images_bases_past' => 1]));
    imagesRefsRebuild($db, $cfg);
    $db->exec("DELETE q FROM image_remote q WHERE q.status IN ('pending', 'failed') AND q.created_at < NOW() - INTERVAL 1 DAY
                 AND NOT EXISTS (SELECT 1 FROM image_remote_refs r WHERE r.url_sha = q.url_sha)");
    $ids = array_map('intval', $db->query("SELECT DISTINCT image_id FROM image_refs")->fetchAll(PDO::FETCH_COLUMN));
    foreach (array_chunk($ids, 500) as $chunk) imagesCoversTouch($db, imagesVisibilitySync($db, $chunk)['shown']);
    $alone = $db->query("SELECT i.id FROM images i WHERE i.source = 'upload' AND i.public_at IS NOT NULL
                 AND NOT EXISTS (SELECT 1 FROM image_refs r WHERE r.image_id = i.id)")->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_chunk($alone, 500) as $ids) $db->exec("UPDATE images SET public_at = NULL, dead_since = NULL WHERE id IN (" . implode(',', array_map('intval', $ids)) . ")");
    foreach ($alone as $id) pictureFilesForget((int)$id);
    $hours = imagesUnusedHours($cfg);
    $st = $db->prepare("SELECT i.id FROM images i
                         WHERE ((i.created_at < NOW() - INTERVAL ? HOUR AND NOT EXISTS (SELECT 1 FROM image_refs r WHERE r.image_id = i.id))
                             OR (i.dead_since IS NOT NULL AND i.dead_since < NOW() - INTERVAL ? HOUR)
                             OR (i.removal_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM image_refs r WHERE r.image_id = i.id)))
                           AND NOT EXISTS (SELECT 1 FROM content_reports c WHERE c.kind = 'image' AND c.target_id = i.id AND c.status = 'open')
                         ORDER BY i.id");
    $st->execute([$hours, $hours]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $of = (int)$db->query("SELECT COUNT(*) FROM images")->fetchColumn();
    $pct = imagesSweepPct($cfg);
    if (!$agreed && $pct > 0 && count($ids) > IMAGES_SWEEP_ALWAYS && count($ids) * 100 > $pct * $of) {
        if (imagesSweepHeld($cfg) === null) error_log('[images] the clean-up would delete ' . count($ids) . ' of ' . $of . ' pictures and waits for the owner (panel, Images)');
        setSettings($db, ['images_sweep_held' => (string)json_encode(['n' => count($ids), 'of' => $of, 'at' => time()])]);
        return 0;
    }
    if (imagesSweepHeld($cfg) !== null) setSettings($db, ['images_sweep_held' => '']);
    $gone = 0;
    foreach (array_slice($ids, 0, $agreed ? null : IMAGES_SWEEP_BATCH) as $id) {
        if (imagesDelete($db, $id)) $gone++;
    }
    $db->exec("DELETE FROM image_blobs WHERE created_at < NOW() - INTERVAL 1 HOUR AND NOT EXISTS (SELECT 1 FROM images i WHERE i.blob_sha = image_blobs.sha256)");
    return $gone;
}

function imagesOwnCopiesRepair(PDO $db, array $cfg): array
{
    $out = ['queue' => 0, 'texts' => 0, 'images' => 0];
    $base = imagesBase($cfg);
    $host = strtolower((string)(parse_url($base, PHP_URL_HOST) ?? ''));
    if ($host === '') return $out;
    $st = $db->prepare("SELECT url_sha, url FROM image_remote WHERE host = ?");
    $st->execute([$host]);
    $queued = [];
    foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $sha => $url) {
        if (imagesOwnAt($base, (string)$url)) $queued[] = (string)$sha;
    }
    if (!$queued) return $out;
    $parent = [];
    foreach ($db->query("SELECT id, source_url FROM images WHERE source = 'copy' AND source_url LIKE '%/i/%'")->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $url) {
        $o = imagesOwnStoreUrl($base, (string)$url);
        if ($o !== null && $o['id'] < (int)$id) $parent[(int)$id] = $o['id'];
    }
    $rows = [];
    foreach (array_chunk(array_values(array_unique(array_merge(array_keys($parent), array_values($parent)))), 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT i.id, b.mime, b.w, b.h, b.full_w, b.full_h FROM images i JOIN image_blobs b ON b.sha256 = i.blob_sha WHERE i.id IN ($in)");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int)$r['id']] = $r;
    }
    $target = [];
    foreach (array_keys($parent) as $id) {
        $root = null;
        for ($cur = $id, $hops = 0; isset($parent[$cur]) && $hops < 10000; $hops++) {
            $cur = $parent[$cur];
            if (isset($rows[$cur])) $root = $cur;
        }
        if ($root !== null && isset($rows[$id])) $target[$id] = $root;
    }
    $fix = static function (string $text) use ($cfg, $base, $target, $rows): string {
        return (string)(preg_replace_callback('~https?://[^\s\[\]"\'<>()]+~i', static function (array $m) use ($cfg, $base, $target, $rows): string {
            $url = rtrim($m[0], '.,;:!?');
            $o = imagesOwnStoreUrl($base, $url);
            if ($o === null || !isset($target[$o['id']])) return $m[0];
            $from = $rows[$o['id']];
            $to = $rows[$target[$o['id']]];
            $full = $o['w'] !== (int)$from['w'] || $o['h'] !== (int)$from['h'];
            return imagesUrl($cfg, (int)$to['id'], (int)$to[$full ? 'full_w' : 'w'], (int)$to[$full ? 'full_h' : 'h'], imagesExt($to)) . substr($m[0], strlen($url));
        }, $text) ?? $text);
    };
    if ($target) {
        foreach (imagesRewriteTargets() as $t) {
            [$sel, $sql] = $t;
            $st = $db->prepare($sel);
            $st->execute(['%/i/%']);
            $up = $db->prepare($sql);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $old = (string)$r['t'];
                $new = $fix($old);
                if ($new === $old) continue;
                $up->execute([$new, $r['k'], $old]);
                if ($up->rowCount() < 1) continue;
                $out['texts']++;
                if ($t[2] === 'wl') forumDescRewritten($db, (int)$r['k'], $old, $new);
                imagesRefsTouch($db, $cfg, $t[2], (string)$r['k']);
            }
        }
    }
    foreach (array_chunk($queued, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("DELETE FROM image_remote WHERE url_sha IN ($in)");
        $st->execute($chunk);
        $out['queue'] += $st->rowCount();
    }
    foreach (array_keys($target) as $id) {
        if (!imagesReferenced($db, $id, false) && imagesDelete($db, $id)) $out['images']++;
    }
    return $out;
}

function imagesRemoval(PDO $db, int $id): ?array
{
    try {
        $st = $db->prepare("SELECT * FROM image_removals WHERE image_id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

function imagesBlockedSha(PDO $db, string $sha): ?array
{
    try {
        $st = $db->prepare("SELECT * FROM image_removals WHERE blob_sha = ? AND blocked = 1 ORDER BY image_id LIMIT 1");
        $st->execute([$sha]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

function imagesRemovedExt(array $r): string
{
    return ($r['mime'] ?? '') === 'image/gif' ? 'webp' : 'gif';
}

function imagesRemovedSvg(int $w, int $h, string $text): string
{
    $w = max(16, min(8192, $w));
    $h = max(16, min(8192, $h));
    $size = (int)max(9, min(32, $h / 8, $w / max(8, mb_strlen($text, 'UTF-8') * 0.6)));
    $text = htmlspecialchars($text, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '">'
         . '<rect width="' . $w . '" height="' . $h . '" fill="#24282e"/>'
         . '<text x="50%" y="50%" fill="#9aa3ad" font-family="system-ui, sans-serif" font-size="' . $size . '" text-anchor="middle" dominant-baseline="middle">' . $text . '</text>'
         . '</svg>';
}

function imagesServeRemoved(PDO $db, int $id, int $w, int $h, string $ext, string $text): ?array
{
    $r = imagesRemoval($db, $id);
    if ($r === null || !in_array($ext, ['webp', 'gif'], true)) return null;
    if (!($w === (int)$r['w'] && $h === (int)$r['h']) && !($w === (int)$r['full_w'] && $h === (int)$r['full_h'])) return null;
    return ['data' => imagesRemovedSvg($w, $h, $text), 'mime' => 'image/svg+xml', 'public' => false,
            'etag' => '"removed-' . $id . '-' . $w . 'x' . $h . '"', 'name' => 'image-' . $id . '.svg'];
}
