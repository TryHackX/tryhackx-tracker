<?php

const USER_MEDIA_WEBP_Q      = 82;

function userMediaSniff(string $b): string
{
    if (strlen($b) < 12) return '';
    if (str_starts_with($b, "\xFF\xD8\xFF")) return 'jpeg';
    if (str_starts_with($b, "\x89PNG\r\n\x1a\n")) return 'png';
    if (str_starts_with($b, 'GIF87a') || str_starts_with($b, 'GIF89a')) return 'gif';
    if (str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP') return 'webp';
    if (str_starts_with($b, 'BM') && strlen($b) > 18
        && in_array(unpack('V', substr($b, 14, 4))[1], [12, 40, 52, 56, 64, 108, 124], true)) return 'bmp';
    if (substr($b, 4, 4) === 'ftyp') {
        $brand = substr($b, 8, 4);
        if (in_array($brand, ['avif', 'avis'], true)) return 'avif';
        if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'heim', 'heis'], true)) return 'heif';
        return '';
    }
    if (str_starts_with($b, "II*\x00") || str_starts_with($b, "MM\x00*")) return 'tiff';
    if (str_starts_with($b, "\x00\x00\x01\x00")) return 'ico';
    $head = strtolower(ltrim(substr($b, 0, 1024), "\xEF\xBB\xBF \t\r\n"));
    if (str_starts_with($head, '<svg') || ((str_starts_with($head, '<?xml') || str_starts_with($head, '<!'))
                                           && str_contains($head, '<svg'))) return 'svg';
    return '';
}

function userMediaMemoryFits(int $w, int $h): bool
{
    $limit = userMediaIniBytes((string)ini_get('memory_limit'));
    if ($limit <= 0) return true;
    $need = $w * $h * 5 + 24 * 1024 * 1024;
    return memory_get_usage(true) + $need <= $limit;
}

const USER_MEDIA_JPEG_SCANS = 64;

function userMediaPngEssence(string $b): ?string
{
    $out = [substr($b, 0, 8)];
    for ($p = 8, $n = strlen($b); $p + 12 <= $n; $p += $len + 12) {
        $len = unpack('N', $b, $p)[1];
        if ($len > $n - $p - 12) return null;
        $part = substr($b, $p + 4, 4);
        if (in_array($part, ['IHDR', 'PLTE', 'tRNS', 'IDAT'], true)) $out[] = substr($b, $p, $len + 12);
        elseif ($part === 'IEND') break;
    }
    $out[] = "\0\0\0\0IEND\xAE\x42\x60\x82";
    return implode('', $out);
}

function userMediaDecodeMax(array $cfg): int
{
    return max(1, min(16, (int)($cfg['media_decode_max'] ?? 3) ?: 3));
}

function userMediaTakePlace(array $cfg): bool
{
    static $mine = null;
    if ($mine !== null) return true;
    for ($i = 1; $i <= userMediaDecodeMax($cfg); $i++) {
        $h = @fopen(__DIR__ . '/../config/media_decode_' . $i . '.lock', 'c');
        if ($h === false) return true;
        if (flock($h, LOCK_EX | LOCK_NB)) {
            $mine = $h;
            return true;
        }
        fclose($h);
    }
    return false;
}

function userMediaExifOrientation(string $bytes): int
{
    if (!function_exists('exif_read_data')) return 1;
    $fp = @fopen('php://memory', 'r+b');
    if ($fp === false) return 1;
    fwrite($fp, $bytes);
    rewind($fp);
    $e = @exif_read_data($fp);
    fclose($fp);
    $o = is_array($e) ? (int)($e['Orientation'] ?? ($e['IFD0']['Orientation'] ?? 1)) : 1;
    return ($o >= 1 && $o <= 8) ? $o : 1;
}

function userMediaCanvas(int $w, int $h): \GdImage
{
    $im = imagecreatetruecolor(max(1, $w), max(1, $h));
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    return $im;
}

function userMediaResample(\GdImage $src, int $sx, int $sy, int $sw, int $sh, int $dw, int $dh): \GdImage
{
    $dst = userMediaCanvas($dw, $dh);
    imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $dw, $dh, $sw, $sh);
    return $dst;
}

function userMediaBound(\GdImage $im, int $edge): \GdImage
{
    $w = imagesx($im);
    $h = imagesy($im);
    if (max($w, $h) <= $edge) return $im;
    $f = $edge / max($w, $h);
    return userMediaResample($im, 0, 0, $w, $h, max(1, (int)round($w * $f)), max(1, (int)round($h * $f)));
}

function userMediaOrient(\GdImage $im, int $o): \GdImage
{
    $clear = imagecolorallocatealpha($im, 0, 0, 0, 127);
    $turn = function (\GdImage $img, int $deg) use ($clear): \GdImage {
        $r = imagerotate($img, $deg, $clear);
        return $r instanceof \GdImage ? $r : $img;
    };
    switch ($o) {
        case 2: imageflip($im, IMG_FLIP_HORIZONTAL); break;
        case 3: $im = $turn($im, 180); break;
        case 4: imageflip($im, IMG_FLIP_VERTICAL); break;
        case 5: imageflip($im, IMG_FLIP_HORIZONTAL); $im = $turn($im, 90); break;
        case 6: $im = $turn($im, -90); break;
        case 7: imageflip($im, IMG_FLIP_HORIZONTAL); $im = $turn($im, -90); break;
        case 8: $im = $turn($im, 90); break;
    }
    imagealphablending($im, false);
    imagesavealpha($im, true);
    return $im;
}

function userMediaEncode(\GdImage $im): string
{
    imagesavealpha($im, true);
    ob_start();
    $ok = @imagewebp($im, null, USER_MEDIA_WEBP_Q);
    $out = (string)ob_get_clean();
    return $ok ? $out : '';
}

function userMediaPrepare(string $bytes, array $cfg, int $maxEdge, ?int $maxBytes = null): array
{
    $len = strlen($bytes);
    if ($len < USER_MEDIA_MIN_BYTES) return ['ok' => false, 'status' => 400, 'error' => 'api.media.too_small'];
    $max = $maxBytes ?? userMediaMaxBytes($cfg);
    if ($len > $max) return ['ok' => false, 'status' => 413, 'error' => 'api.media.too_large', 'detail' => (string)$len];

    $kind = userMediaSniff($bytes);
    if (in_array($kind, ['svg', 'bmp', 'heif', 'avif', 'tiff', 'ico'], true)) {
        return ['ok' => false, 'status' => 415, 'error' => 'api.media.unsupported', 'detail' => $kind];
    }
    if ($kind === '') return ['ok' => false, 'status' => 400, 'error' => 'api.media.not_image'];

    $info = @getimagesizefromstring($bytes);
    if (!is_array($info) || (int)($info[0] ?? 0) <= 0 || (int)($info[1] ?? 0) <= 0) {
        return ['ok' => false, 'status' => 400, 'error' => 'api.media.not_image'];
    }
    $want = ['jpeg' => IMAGETYPE_JPEG, 'png' => IMAGETYPE_PNG, 'gif' => IMAGETYPE_GIF, 'webp' => IMAGETYPE_WEBP][$kind];
    if ((int)($info[2] ?? 0) !== $want) {
        return ['ok' => false, 'status' => 400, 'error' => 'api.media.mismatch', 'detail' => $kind . '/' . (int)($info[2] ?? 0)];
    }
    $w = (int)$info[0];
    $h = (int)$info[1];
    if ($w * $h > userMediaMaxMp($cfg) * 1000000) {
        return ['ok' => false, 'status' => 413, 'error' => 'api.media.too_many_px', 'detail' => $w . '×' . $h];
    }
    if (!userMediaMemoryFits($w, $h)) {
        return ['ok' => false, 'status' => 413, 'error' => 'api.media.too_big_to_process', 'detail' => $w . '×' . $h];
    }

    if ($kind === 'png' && ($bytes = userMediaPngEssence($bytes)) === null) return ['ok' => false, 'status' => 400, 'error' => 'api.media.unreadable'];
    if ($kind === 'jpeg' && substr_count($bytes, "\xFF\xDA") > USER_MEDIA_JPEG_SCANS) {
        return ['ok' => false, 'status' => 413, 'error' => 'api.media.too_big_to_process', 'detail' => $w . '×' . $h];
    }
    if (!userMediaTakePlace($cfg)) return ['ok' => false, 'status' => 503, 'error' => 'api.media.busy'];

    $orientation = $kind === 'jpeg' ? userMediaExifOrientation($bytes) : 1;
    $im = @imagecreatefromstring($bytes);
    if (!($im instanceof \GdImage)) return ['ok' => false, 'status' => 400, 'error' => 'api.media.unreadable'];
    if (!imageistruecolor($im)) imagepalettetotruecolor($im);
    imagealphablending($im, false);
    imagesavealpha($im, true);

    $im = userMediaBound($im, $maxEdge);
    if ($orientation !== 1) $im = userMediaOrient($im, $orientation);

    return ['ok' => true, 'im' => $im, 'w' => imagesx($im), 'h' => imagesy($im), 'from' => $kind, 'orientation' => $orientation];
}

const IMAGES_PAGE_EDGE = 960;
const IMAGES_GIF_MAX_BYTES = 8388608;
const IMAGES_GIF_MAX_FRAMES = 1000;

function imagesEncode(\GdImage $im, int $quality): string
{
    imagesavealpha($im, true);
    ob_start();
    $ok = @imagewebp($im, null, $quality);
    $out = (string)ob_get_clean();
    return $ok ? $out : '';
}

function imagesGifStart(string $b): ?int
{
    if (strlen($b) < 14 || !in_array(substr($b, 0, 6), ['GIF89a', 'GIF87a'], true)) return null;
    $packed = ord($b[10]);
    $p = 13 + (($packed & 0x80) ? 3 * (1 << (($packed & 7) + 1)) : 0);
    return $p > strlen($b) ? null : $p;
}

function imagesGifFrames(string $b): int
{
    $n = 0;
    $p = imagesGifStart($b);
    while ($p !== null && $n <= IMAGES_GIF_MAX_FRAMES && isset($b[$p + 9])) {
        if ($b[$p] === "\x21") {
            $p = imagesGifBlocksEnd($b, $p + 2);
        } elseif ($b[$p] === "\x2C") {
            $n++;
            $local = ord($b[$p + 9]);
            $p = imagesGifBlocksEnd($b, $p + 11 + (($local & 0x80) ? 3 * (1 << (($local & 7) + 1)) : 0));
        } else {
            break;
        }
    }
    return $n;
}

function imagesGifStill(array $cfg, string $bytes, array $kept): ?string
{
    if (!empty($kept['animated']) || imagesGifStart($bytes) === null || ($n = imagesGifFrames($bytes)) < 2) return null;
    $info = @getimagesizefromstring($bytes);
    if (strlen($bytes) > IMAGES_GIF_MAX_BYTES) return __('api.images.still_bytes', ['mb' => IMAGES_GIF_MAX_BYTES >> 20]);
    if (max((int)($info[0] ?? 0), (int)($info[1] ?? 0)) > imagesMaxEdge($cfg)) return __('api.images.still_edge', ['px' => imagesMaxEdge($cfg)]);
    return $n > IMAGES_GIF_MAX_FRAMES ? __('api.images.still_frames', ['n' => IMAGES_GIF_MAX_FRAMES]) : __('api.images.still_broken');
}

function imagesGifBlocksEnd(string $b, int $p): ?int
{
    $n = strlen($b);
    while ($p < $n) {
        $size = ord($b[$p]);
        $p++;
        if ($size === 0) return $p;
        $p += $size;
    }
    return null;
}

function imagesGifClean(string $b): ?string
{
    $n = strlen($b);
    $p = imagesGifStart($b);
    if ($p === null) return null;
    $out = substr($b, 0, $p);
    $frames = 0;
    while ($p < $n) {
        $c = ord($b[$p]);
        if ($c === 0x3B) return $frames > 0 ? $out . "\x3B" : null;
        if ($c === 0x21) {
            if ($p + 2 >= $n) return null;
            $label = ord($b[$p + 1]);
            $end = imagesGifBlocksEnd($b, $p + 2);
            if ($end === null) return null;
            $keep = $label === 0xF9 || ($label === 0xFF && ord($b[$p + 2]) === 11 && substr($b, $p + 3, 11) === 'NETSCAPE2.0');
            if ($keep) $out .= substr($b, $p, $end - $p);
            $p = $end;
            continue;
        }
        if ($c !== 0x2C || $p + 10 > $n || ++$frames > IMAGES_GIF_MAX_FRAMES) return null;
        $local = ord($b[$p + 9]);
        $q = $p + 10 + (($local & 0x80) ? 3 * (1 << (($local & 7) + 1)) : 0);
        if ($q >= $n) return null;
        $end = imagesGifBlocksEnd($b, $q + 1);
        if ($end === null) return null;
        $out .= substr($b, $p, $end - $p);
        $p = $end;
    }
    return null;
}

function imagesTile(\GdImage $im, bool $animated): string
{
    if (!$animated && max(imagesx($im), imagesy($im)) <= IMAGES_TILE_EDGE) return '';
    $out = imagesEncode(userMediaBound($im, IMAGES_TILE_EDGE), 72);
    return strlen($out) < 65536 ? $out : '';
}

function imagesProcess(string $bytes, array $cfg, ?int $maxBytes = null): array
{
    $edge = imagesMaxEdge($cfg);
    $p = userMediaPrepare($bytes, imagesMediaCfg($cfg), $edge, $maxBytes);
    if (empty($p['ok'])) return $p;
    $gif = $p['from'] === 'gif' && strlen($bytes) <= IMAGES_GIF_MAX_BYTES && imagesGifFrames($bytes) > 1 ? imagesGifClean($bytes) : null;
    if ($gif !== null && imagesGifFrames($gif) > 1) {
        $info = @getimagesizefromstring($gif);
        $ow = (int)($info[0] ?? 0);
        $oh = (int)($info[1] ?? 0);
        if ($ow > 0 && $oh > 0 && max($ow, $oh) <= $edge) {
            return ['ok' => true, 'mime' => 'image/gif', 'animated' => 1, 'w' => $ow, 'h' => $oh, 'full_w' => $ow, 'full_h' => $oh,
                    'page' => $gif, 'full' => null, 'thumb' => imagesTile($p['im'], true)];
        }
    }
    $q = imagesQuality($cfg);
    $full = imagesEncode($p['im'], $q);
    if ($full === '') return ['ok' => false, 'status' => 500, 'error' => 'api.media.store_failed'];
    $fw = (int)$p['w'];
    $fh = (int)$p['h'];
    if (max($fw, $fh) <= IMAGES_PAGE_EDGE) {
        return ['ok' => true, 'mime' => 'image/webp', 'animated' => 0, 'w' => $fw, 'h' => $fh, 'full_w' => $fw, 'full_h' => $fh,
                'page' => $full, 'full' => null, 'thumb' => imagesTile($p['im'], false)];
    }
    $small = userMediaBound($p['im'], IMAGES_PAGE_EDGE);
    $page = imagesEncode($small, $q);
    if ($page === '') return ['ok' => false, 'status' => 500, 'error' => 'api.media.store_failed'];
    return ['ok' => true, 'mime' => 'image/webp', 'animated' => 0, 'w' => imagesx($small), 'h' => imagesy($small),
            'full_w' => $fw, 'full_h' => $fh, 'page' => $page, 'full' => $full, 'thumb' => imagesTile($small, false)];
}
