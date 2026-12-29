<?php
require_once __DIR__ . '/imagepipe.php';
require_once __DIR__ . '/avatars.php';

const USER_MEDIA_MIN_BYTES   = 64;
const USER_MEDIA_KB_MIN      = 256;
const USER_MEDIA_KB_MAX      = 20480;
const USER_MEDIA_KB_DEFAULT  = 8192;
const USER_MEDIA_MP_MIN      = 4;
const USER_MEDIA_MP_MAX      = 40;
const USER_MEDIA_MP_DEFAULT  = 24;
const USER_COVER_H_MIN       = 96;
const USER_COVER_H_MAX       = 600;
const USER_AVATAR_SIZES      = [64, 128, 256];
const USER_AVATAR_SRC_EDGE   = 1600;
const USER_COVER_EDGE        = 2400;
const USER_COVER_THUMB_EDGE  = 1000;
const USER_COVER_DESKTOP_W   = 976;
const USER_COVER_PHONE_W     = 342;
const USER_MEDIA_ZOOM_MIN    = 0.5;
const USER_MEDIA_ZOOM_MAX    = 4.0;
const USER_MEDIA_RATE_UPLOADS = 6;
const USER_MEDIA_RATE_RECROPS = 20;
const USER_MEDIA_KINDS_AVATAR = ['avatar_src', 'avatar'];
const USER_MEDIA_KINDS_COVER  = ['cover', 'cover_thumb'];

function userAvatarsEnabled(array $cfg): bool
{
    return usersEnabled($cfg) && (($cfg['avatars_enabled'] ?? '1') === '1');
}

function userCoversEnabled(array $cfg): bool
{
    return usersEnabled($cfg) && (($cfg['covers_enabled'] ?? '1') === '1');
}

function userMediaMaxKb(array $cfg): int
{
    $v = (int)($cfg['avatar_max_kb'] ?? USER_MEDIA_KB_DEFAULT);
    return max(USER_MEDIA_KB_MIN, min(USER_MEDIA_KB_MAX, $v ?: USER_MEDIA_KB_DEFAULT));
}

function userMediaMaxMp(array $cfg): int
{
    $v = (int)($cfg['avatar_max_mp'] ?? USER_MEDIA_MP_DEFAULT);
    return max(USER_MEDIA_MP_MIN, min(USER_MEDIA_MP_MAX, $v ?: USER_MEDIA_MP_DEFAULT));
}

function userMediaIniBytes(string $v): int
{
    $v = trim($v);
    if ($v === '' || $v === '-1') return -1;
    $n = (int)$v;
    switch (strtolower(substr($v, -1))) {
        case 'g': $n *= 1024;
        case 'm': $n *= 1024;
        case 'k': $n *= 1024;
    }
    return $n;
}

function userMediaMaxBytes(array $cfg): int
{
    $max = userMediaMaxKb($cfg) * 1024;
    $up = userMediaIniBytes((string)ini_get('upload_max_filesize'));
    if ($up > 0) $max = min($max, $up);
    $post = userMediaIniBytes((string)ini_get('post_max_size'));
    if ($post > 0) $max = min($max, max(USER_MEDIA_MIN_BYTES, $post - 16384));
    return $max;
}

function userCoverHeight(array $cfg): int
{
    return max(USER_COVER_H_MIN, min(USER_COVER_H_MAX, (int)($cfg['cover_height'] ?? 220) ?: 220));
}

function userCoverHeightMobile(array $cfg): int
{
    return max(USER_COVER_H_MIN, min(USER_COVER_H_MAX, (int)($cfg['cover_height_mobile'] ?? 160) ?: 160));
}

function userCoverOverlay(array $cfg): string
{
    $v = (string)($cfg['cover_overlay'] ?? 'gradient');
    return in_array($v, ['gradient', 'darken', 'none'], true) ? $v : 'gradient';
}

function accountPictureSide(array $cfg): string
{
    return (string)($cfg['account_picture_side'] ?? 'left') === 'right' ? 'right' : 'left';
}

function accountCoverSide(array $cfg): string
{
    return (string)($cfg['account_cover_side'] ?? 'right') === 'left' ? 'left' : 'right';
}

function userAvatarDefaultMode(array $cfg): string
{
    return (($cfg['avatar_default'] ?? 'generated') === 'image' && userMediaValidSha((string)($cfg['avatar_default_sha'] ?? '')))
        ? 'image' : 'generated';
}

function userMediaValidSha(string $sha): bool
{
    return (bool)preg_match('/^[0-9a-f]{40}$/', $sha);
}

function userMediaFocusValue($v, float $fallback): ?float
{
    if ($v === null || $v === '') return $fallback;
    if (!is_numeric($v)) return null;
    $f = (float)$v;
    if (!is_finite($f)) return null;
    return round(max(0.0, min(100.0, $f)), 2);
}

function userMediaZoomValue($v, float $fallback): ?float
{
    if ($v === null || $v === '') return $fallback;
    if (!is_numeric($v)) return null;
    $f = (float)$v;
    if (!is_finite($f)) return null;
    return round(max(USER_MEDIA_ZOOM_MIN, min(USER_MEDIA_ZOOM_MAX, $f)), 2);
}

function userMediaFmt(float $v): string
{
    return number_format($v, 2, '.', '');
}

function userAvatarWindow(int $w, int $h, float $x, float $y, float $zoom): array
{
    $side = (int)round(min($w, $h) / max(0.01, $zoom));
    $side = max(1, $side);
    $left = (int)round($x / 100 * ($w - $side));
    $top  = (int)round($y / 100 * ($h - $side));
    return [$left, $top, $side];
}

function userAvatarSizesFor(int $side): array
{
    $out = [];
    foreach (USER_AVATAR_SIZES as $s) {
        if ($s === USER_AVATAR_SIZES[0] || $side >= $s) $out[] = $s;
    }
    return $out;
}

function userAvatarCut(\GdImage $src, float $x, float $y, float $zoom): array
{
    $w = imagesx($src);
    $h = imagesy($src);
    [$left, $top, $side] = userAvatarWindow($w, $h, $x, $y, $zoom);
    $sizes = userAvatarSizesFor($side);
    $out = [];
    if ($side <= $w && $side <= $h) {
        foreach ($sizes as $s) $out[$s] = userMediaResample($src, $left, $top, $side, $side, $s, $s);
        return $out;
    }
    $m = min($w, $h);
    $bl = (int)round($x / 100 * ($w - $m));
    $bt = (int)round($y / 100 * ($h - $m));
    $blur = userMediaResample($src, $bl, $bt, $m, $m, 32, 32);
    for ($i = 0; $i < 3; $i++) imagefilter($blur, IMG_FILTER_GAUSSIAN_BLUR);
    $ix0 = max(0, $left);
    $iy0 = max(0, $top);
    $ix1 = min($w, $left + $side);
    $iy1 = min($h, $top + $side);
    foreach ($sizes as $s) {
        $dst = userMediaCanvas($s, $s);
        imagecopyresampled($dst, $blur, 0, 0, 0, 0, $s, $s, 32, 32);
        imagealphablending($dst, true);
        imagefilledrectangle($dst, 0, 0, $s - 1, $s - 1, imagecolorallocatealpha($dst, 0, 0, 0, (int)round(127 * 0.85)));
        if ($ix1 > $ix0 && $iy1 > $iy0) {
            $f = $s / $side;
            imagecopyresampled($dst, $src,
                (int)round(($ix0 - $left) * $f), (int)round(($iy0 - $top) * $f), $ix0, $iy0,
                max(1, (int)round(($ix1 - $ix0) * $f)), max(1, (int)round(($iy1 - $iy0) * $f)),
                $ix1 - $ix0, $iy1 - $iy0);
        }
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $out[$s] = $dst;
    }
    return $out;
}

function userAvatarCropId(string $srcSha, float $x, float $y, float $zoom): string
{
    return sha1('avatar-v1|' . $srcSha . '|' . userMediaFmt($x) . '|' . userMediaFmt($y) . '|' . userMediaFmt($zoom));
}

function userMediaInsert(PDO $db, ?int $userId, string $kind, ?int $size, string $sha, string $bytes, int $w, int $h): int
{
    $st = $db->prepare("INSERT INTO user_media (user_id, kind, size, sha1, mime, bytes, width, height, data)
                        VALUES (?, ?, ?, ?, 'image/webp', ?, ?, ?, ?)");
    $st->bindValue(1, $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $st->bindValue(2, $kind);
    $st->bindValue(3, $size, $size === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $st->bindValue(4, $sha);
    $st->bindValue(5, strlen($bytes), PDO::PARAM_INT);
    $st->bindValue(6, $w, PDO::PARAM_INT);
    $st->bindValue(7, $h, PDO::PARAM_INT);
    $st->bindValue(8, $bytes, PDO::PARAM_LOB);
    $st->execute();
    return (int)$db->lastInsertId();
}

function userMediaDeleteExcept(PDO $db, ?int $userId, array $kinds, array $keepIds): int
{
    $kinds = array_values(array_intersect($kinds, array_merge(USER_MEDIA_KINDS_AVATAR, USER_MEDIA_KINDS_COVER)));
    if (!$kinds) return 0;
    $in = implode(',', array_fill(0, count($kinds), '?'));
    $args = array_merge([$userId], $kinds);
    $sql = "DELETE FROM user_media WHERE user_id <=> ? AND kind IN ($in)";
    if ($keepIds) {
        $ph = implode(',', array_fill(0, count($keepIds), '?'));
        $sql .= " AND id NOT IN ($ph)";
        $args = array_merge($args, array_map('intval', $keepIds));
    }
    $st = $db->prepare($sql);
    $st->execute($args);
    return $st->rowCount();
}

function userMediaRecordAvatar(PDO $db, ?int $userId, ?string $cropId, float $x, float $y, float $zoom): void
{
    if ($userId === null) {
        setSettings($db, ['avatar_default_sha' => (string)$cropId, 'avatar_default_x' => userMediaFmt($x),
                          'avatar_default_y' => userMediaFmt($y), 'avatar_default_zoom' => userMediaFmt($zoom)]);
        return;
    }
    $db->prepare("UPDATE users SET avatar_sha = ?, avatar_x = ?, avatar_y = ?, avatar_zoom = ? WHERE id = ?")
       ->execute([$cropId, userMediaFmt($x), userMediaFmt($y), userMediaFmt($zoom), $userId]);
}

function userMediaRecordCover(PDO $db, ?int $userId, ?string $sha, float $x, float $y, float $zoom): void
{
    if ($userId === null) {
        setSettings($db, ['cover_default_sha' => (string)$sha, 'cover_default_x' => userMediaFmt($x),
                          'cover_default_y' => userMediaFmt($y), 'cover_default_zoom' => userMediaFmt($zoom)]);
        return;
    }
    $db->prepare("UPDATE users SET cover_sha = ?, cover_x = ?, cover_y = ?, cover_zoom = ? WHERE id = ?")
       ->execute([$sha, userMediaFmt($x), userMediaFmt($y), userMediaFmt($zoom), $userId]);
}

function userAvatarWrite(PDO $db, ?int $userId, \GdImage $src, string $srcSha, ?string $srcBytes, float $x, float $y, float $zoom): array
{
    $cropId = userAvatarCropId($srcSha, $x, $y, $zoom);
    $encoded = [];
    foreach (userAvatarCut($src, $x, $y, $zoom) as $s => $im) {
        $b = userMediaEncode($im);
        if ($b === '') return ['ok' => false, 'status' => 500, 'error' => 'api.media.store_failed', 'detail' => 'encode'];
        $encoded[$s] = $b;
    }
    $w = imagesx($src);
    $h = imagesy($src);
    try {
        $db->beginTransaction();
        $keep = [];
        if ($srcBytes !== null) $keep[] = userMediaInsert($db, $userId, 'avatar_src', null, $srcSha, $srcBytes, $w, $h);
        foreach ($encoded as $s => $b) $keep[] = userMediaInsert($db, $userId, 'avatar', (int)$s, $cropId, $b, (int)$s, (int)$s);
        userMediaDeleteExcept($db, $userId, $srcBytes !== null ? USER_MEDIA_KINDS_AVATAR : ['avatar'], $keep);
        userMediaRecordAvatar($db, $userId, $cropId, $x, $y, $zoom);
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('[usermedia] avatar write: ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'error' => 'api.media.store_failed'];
    }
    return ['ok' => true, 'status' => 200, 'crop' => $cropId, 'src_sha' => $srcSha, 'sizes' => array_keys($encoded),
            'x' => $x, 'y' => $y, 'zoom' => $zoom, 'w' => $w, 'h' => $h];
}

function userAvatarStore(PDO $db, array $cfg, ?int $userId, string $bytes, float $x, float $y, float $zoom): array
{
    $p = userMediaPrepare($bytes, $cfg, USER_AVATAR_SRC_EDGE);
    if (empty($p['ok'])) return $p;
    $srcBytes = userMediaEncode($p['im']);
    unset($p['im']);
    if ($srcBytes === '') return ['ok' => false, 'status' => 500, 'error' => 'api.media.store_failed', 'detail' => 'encode'];
    $src = @imagecreatefromstring($srcBytes);
    if (!($src instanceof \GdImage)) return ['ok' => false, 'status' => 500, 'error' => 'api.media.store_failed', 'detail' => 'reread'];
    $r = userAvatarWrite($db, $userId, $src, sha1($srcBytes), $srcBytes, $x, $y, $zoom);
    if (!empty($r['ok'])) $r['from'] = $p['from'];
    return $r;
}

function userAvatarSourceRow(PDO $db, ?int $userId, bool $withData = false): ?array
{
    $cols = $withData ? 'id, user_id, sha1, width, height, bytes, data' : 'id, user_id, sha1, width, height, bytes';
    try {
        $st = $db->prepare("SELECT $cols FROM user_media WHERE user_id <=> ? AND kind = 'avatar_src' ORDER BY id DESC LIMIT 1");
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return null;
    }
    return $row ?: null;
}

function userAvatarReposition(PDO $db, array $cfg, ?int $userId, float $x, float $y, float $zoom): array
{
    $row = userAvatarSourceRow($db, $userId, true);
    if ($row === null) return ['ok' => false, 'status' => 404, 'error' => 'api.media.no_picture'];
    $src = @imagecreatefromstring((string)$row['data']);
    if (!($src instanceof \GdImage)) return ['ok' => false, 'status' => 500, 'error' => 'api.media.unreadable'];
    return userAvatarWrite($db, $userId, $src, (string)$row['sha1'], null, $x, $y, $zoom);
}

function userCoverStore(PDO $db, array $cfg, ?int $userId, string $bytes, float $x, float $y, float $zoom): array
{
    $p = userMediaPrepare($bytes, $cfg, USER_COVER_EDGE);
    if (empty($p['ok'])) return $p;
    $im = $p['im'];
    unset($p['im']);
    $coverBytes = userMediaEncode($im);
    if ($coverBytes === '') return ['ok' => false, 'status' => 500, 'error' => 'api.media.store_failed', 'detail' => 'encode'];
    $w = imagesx($im);
    $h = imagesy($im);
    $sha = sha1($coverBytes);
    $thumb = null;
    if (max($w, $h) > USER_COVER_THUMB_EDGE) {
        $t = userMediaBound($im, USER_COVER_THUMB_EDGE);
        $thumb = ['bytes' => userMediaEncode($t), 'w' => imagesx($t), 'h' => imagesy($t)];
        if ($thumb['bytes'] === '') $thumb = null;
    }
    try {
        $db->beginTransaction();
        $keep = [userMediaInsert($db, $userId, 'cover', null, $sha, $coverBytes, $w, $h)];
        if ($thumb !== null) $keep[] = userMediaInsert($db, $userId, 'cover_thumb', null, $sha, $thumb['bytes'], $thumb['w'], $thumb['h']);
        userMediaDeleteExcept($db, $userId, USER_MEDIA_KINDS_COVER, $keep);
        userMediaRecordCover($db, $userId, $sha, $x, $y, $zoom);
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('[usermedia] cover write: ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'error' => 'api.media.store_failed'];
    }
    return ['ok' => true, 'status' => 200, 'sha' => $sha, 'thumb' => $thumb !== null, 'w' => $w, 'h' => $h,
            'x' => $x, 'y' => $y, 'zoom' => $zoom, 'from' => $p['from']];
}

function userCoverReposition(PDO $db, array $cfg, ?int $userId, float $x, float $y, float $zoom): array
{
    try {
        $st = $db->prepare("SELECT sha1 FROM user_media WHERE user_id <=> ? AND kind = 'cover' ORDER BY id DESC LIMIT 1");
        $st->execute([$userId]);
        $sha = $st->fetchColumn();
    } catch (\Throwable $e) {
        $sha = false;
    }
    if (!$sha) return ['ok' => false, 'status' => 404, 'error' => 'api.media.no_cover'];
    userMediaRecordCover($db, $userId, (string)$sha, $x, $y, $zoom);
    return ['ok' => true, 'status' => 200, 'sha' => (string)$sha, 'x' => $x, 'y' => $y, 'zoom' => $zoom];
}

function userMediaRemove(PDO $db, ?int $userId, string $what): array
{
    $kinds = $what === 'cover' ? USER_MEDIA_KINDS_COVER : USER_MEDIA_KINDS_AVATAR;
    try {
        $db->beginTransaction();
        $n = userMediaDeleteExcept($db, $userId, $kinds, []);
        if ($what === 'cover') userMediaRecordCover($db, $userId, null, 50.0, 50.0, 1.0);
        else                   userMediaRecordAvatar($db, $userId, null, 50.0, 50.0, 1.0);
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('[usermedia] remove: ' . $e->getMessage());
        return ['ok' => false, 'status' => 500, 'error' => 'api.media.store_failed'];
    }
    return ['ok' => true, 'status' => 200, 'removed' => $n];
}

function userMediaRateAllow(string $what, int $userId, string $ip): bool
{
    $max = $what === 'upload' ? USER_MEDIA_RATE_UPLOADS : USER_MEDIA_RATE_RECROPS;
    $action = 'media_' . ($what === 'upload' ? 'up' : 'crop');
    $bucket = ipBucket($ip);
    return rateLimitAllow($action . '_u', 'u' . $userId, $max, 60)
        && rateLimitAllow($action . '_ip', $bucket, $max, 60);
}

function userMediaFind(PDO $db, array $cfg, string $h, int $s, ?int $viewerId, bool $panel): ?array
{
    if (!preg_match('/^[0-9a-f]{16}$/', $h)) return null;
    try {
        $st = $db->prepare("SELECT id, user_id, kind, size, sha1, mime, bytes, width, height FROM user_media
                             WHERE sha1 LIKE ? LIMIT 60");
        $st->execute([$h . '%']);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (\Throwable $e) {
        return null;
    }
    if (!$rows) return null;
    $pick = null;
    $squares = array_values(array_filter($rows, fn($r) => $r['kind'] === 'avatar'));
    if ($squares) {
        if (!$panel && !userAvatarsEnabled($cfg)) return null;
        $want = max(USER_AVATAR_SIZES[0], $s);
        usort($squares, fn($a, $b) => (int)$b['size'] <=> (int)$a['size']);
        foreach ($squares as $r) { if ((int)$r['size'] <= $want) { $pick = $r; break; } }
        if ($pick === null) $pick = end($squares);
    } else {
        $covers = array_values(array_filter($rows, fn($r) => $r['kind'] === 'cover' || $r['kind'] === 'cover_thumb'));
        if ($covers) {
            if (!$panel && !userCoversEnabled($cfg)) return null;
            $wantThumb = $s > 0;
            foreach ($covers as $r) { if (($r['kind'] === 'cover_thumb') === $wantThumb) { $pick = $r; break; } }
            if ($pick === null) {
                foreach ($covers as $r) { if ($r['kind'] === 'cover') { $pick = $r; break; } }
            }
        } else {
            foreach ($rows as $r) {
                if ($r['kind'] !== 'avatar_src') continue;
                $owner = $r['user_id'] === null ? null : (int)$r['user_id'];
                if ($panel || ($viewerId !== null && $owner === $viewerId)) { $pick = $r; break; }
            }
        }
    }
    return $pick;
}

function userMediaData(PDO $db, int $id): string
{
    $st = $db->prepare("SELECT data FROM user_media WHERE id = ?");
    $st->execute([$id]);
    return (string)$st->fetchColumn();
}

function userMediaEditorState(PDO $db, array $cfg, array $user, string $baseUrl): array
{
    $sha = strtolower((string)($user['avatar_sha'] ?? ''));
    $src = userMediaValidSha($sha) ? userAvatarSourceRow($db, (int)$user['id']) : null;
    $cover = strtolower((string)($user['cover_sha'] ?? ''));
    $hasCover = userMediaValidSha($cover);
    return [
        'avatar' => [
            'has' => $src !== null,
            'src' => $src !== null ? userMediaUrl((string)$src['sha1'], 0, $baseUrl) : '',
            'x' => (float)($user['avatar_x'] ?? 50), 'y' => (float)($user['avatar_y'] ?? 50), 'zoom' => (float)($user['avatar_zoom'] ?? 1),
        ],
        'cover' => [
            'has' => $hasCover,
            'src' => $hasCover ? userMediaUrl($cover, 0, $baseUrl) : '',
            'thumb' => $hasCover ? userMediaUrl($cover, USER_COVER_THUMB_EDGE, $baseUrl) : '',
            'x' => (float)($user['cover_x'] ?? 50), 'y' => (float)($user['cover_y'] ?? 50), 'zoom' => (float)($user['cover_zoom'] ?? 1),
        ],
    ];
}
