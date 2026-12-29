<?php

const USER_AVATAR_COLOURS = ['#1565c0', '#2e7d32', '#c62828', '#6a1b9a', '#d84315', '#00695c',
                             '#283593', '#ad1457', '#4e342e', '#37474f', '#558b2f', '#00838f'];

function userMediaUrl(string $sha, int $s, string $baseUrl): string
{
    return $baseUrl . 'api.php?endpoint=user_media&h=' . substr($sha, 0, 16) . '&s=' . $s;
}

function userAvatarVariantFor(int $cssPx): int
{
    foreach (USER_AVATAR_SIZES as $s) {
        if ($s >= $cssPx * 2) return $s;
    }
    return USER_AVATAR_SIZES[count(USER_AVATAR_SIZES) - 1];
}

function userAvatarLetter(string $username): string
{
    return preg_match('/[A-Za-z0-9]/', $username, $m) ? strtoupper($m[0]) : 'U';
}

function userAvatarColourIndex(string $username): int
{
    $h = 2166136261;
    $s = strtolower($username);
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $h ^= ord($s[$i]);
        $h = ($h * 16777619) & 0xFFFFFFFF;
    }
    return $h % count(USER_AVATAR_COLOURS);
}

function userAvatarGeneratedUrl(string $username, string $baseUrl): string
{
    return $baseUrl . 'api.php?endpoint=user_avatar_default&l=' . userAvatarLetter($username) . '&c=' . userAvatarColourIndex($username);
}

function userAvatarLetterSrc(string $letter, int $colour): string
{
    return 'data:image/svg+xml,' . rawurlencode(userAvatarDefaultSvg($letter, $colour));
}

function userAvatarDrawn(string $url, string $baseUrl): string
{
    $b = preg_quote($baseUrl, '~');
    if (preg_match('~^' . $b . 'api\.php\?endpoint=user_avatar_default&l=([A-Z0-9])&c=([0-9]|1[01])$~', $url, $m)) {
        return userAvatarLetterSrc($m[1], (int)$m[2]);
    }
    return $url;
}

function userAvatarLetterSrcParse(string $src): ?array
{
    if (!str_starts_with($src, 'data:image/svg+xml,')
        || !preg_match('~fill%3D%22%23([0-9a-f]{6})%22%2F%3E.*%3E([A-Z0-9])%3C%2Ftext%3E%3C%2Fsvg%3E$~', $src, $m)) {
        return null;
    }
    $colour = array_search('#' . $m[1], USER_AVATAR_COLOURS, true);
    if ($colour === false) return null;
    return userAvatarLetterSrc($m[2], (int)$colour) === $src ? [$m[2], (int)$colour] : null;
}

function userAvatarUrl(array $userish, int $size, string $baseUrl, ?array $cfg = null): string
{
    $cfg = $cfg ?? (is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : []);
    $name = (string)($userish['username'] ?? '');
    if (!userAvatarsEnabled($cfg)) return userAvatarGeneratedUrl($name, $baseUrl);
    $v = userAvatarVariantFor($size);
    $own = strtolower((string)($userish['avatar_sha'] ?? ''));
    if (userMediaValidSha($own)) return userMediaUrl($own, $v, $baseUrl);
    if (userAvatarDefaultMode($cfg) === 'image') return userMediaUrl(strtolower((string)$cfg['avatar_default_sha']), $v, $baseUrl);
    return userAvatarGeneratedUrl($name, $baseUrl);
}

function userAvatarHtml(array $userish, int $size, string $baseUrl, string $class = 'avatar', ?array $cfg = null): string
{
    $cfg = $cfg ?? (is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : []);
    if (!userAvatarsEnabled($cfg)) return '';
    $size = max(8, min(512, $size));
    $fallback = userAvatarGeneratedUrl((string)($userish['username'] ?? ''), $baseUrl);
    if (array_key_exists('avatar', $userish) && is_string($userish['avatar'])) {
        if ($userish['avatar'] === '') return '';
        $url = userAvatarSized($userish['avatar'], $size, $baseUrl) ?? $fallback;
    } else {
        $url = userAvatarUrl($userish, $size, $baseUrl, $cfg);
    }
    $srcset = userAvatarSrcset($url, $size, $baseUrl);
    $src = userAvatarDrawn($url, $baseUrl);
    $fallback = userAvatarDrawn($fallback, $baseUrl);
    return '<img class="' . htmlspecialchars(trim($class . ' js-avatar'), ENT_QUOTES, 'UTF-8') . '"'
         . ' src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '"'
         . ($srcset !== '' ? ' srcset="' . htmlspecialchars($srcset, ENT_QUOTES, 'UTF-8') . '"' : '')
         . ($fallback !== $src ? ' data-fallback="' . htmlspecialchars($fallback, ENT_QUOTES, 'UTF-8') . '"' : '')
         . ' width="' . $size . '" height="' . $size . '" alt="" loading="lazy" decoding="async">';
}

function userAvatarSiteUrl(string $baseUrl): string
{
    return $baseUrl . 'assets/img/favicon.svg';
}

function userAvatarUrlKind(string $url, string $baseUrl): ?array
{
    $b = preg_quote($baseUrl, '~');
    if (preg_match('~^(' . $b . 'api\.php\?endpoint=user_media&h=[0-9a-f]{16}&s=)[0-9]{1,3}$~', $url, $m)) {
        return ['kind' => 'media', 'prefix' => $m[1]];
    }
    if (preg_match('~^' . $b . 'api\.php\?endpoint=user_avatar_default&l=[A-Z0-9]&c=(?:[0-9]|1[01])$~', $url)
        || userAvatarLetterSrcParse($url) !== null) {
        return ['kind' => 'letter'];
    }
    return $url === userAvatarSiteUrl($baseUrl) ? ['kind' => 'site'] : null;
}

function userAvatarSquareAtLeast(int $px): int
{
    foreach (USER_AVATAR_SIZES as $s) {
        if ($s >= $px) return $s;
    }
    return USER_AVATAR_SIZES[count(USER_AVATAR_SIZES) - 1];
}

function userAvatarSized(string $url, int $size, string $baseUrl): ?string
{
    $k = userAvatarUrlKind($url, $baseUrl);
    if ($k === null) return null;
    return $k['kind'] === 'media' ? $k['prefix'] . userAvatarVariantFor($size) : $url;
}

function userAvatarSrcset(string $url, int $size, string $baseUrl): string
{
    $k = userAvatarUrlKind($url, $baseUrl);
    if ($k === null || $k['kind'] !== 'media') return '';
    $pairs = [];
    foreach ([1, 2, 3] as $d) {
        $v = userAvatarSquareAtLeast($size * $d);
        $last = count($pairs) - 1;
        if ($last >= 0 && $pairs[$last][0] === $v) $pairs[$last][1] = $d;
        else $pairs[] = [$v, $d];
    }
    if (count($pairs) < 2) return '';
    return implode(', ', array_map(static fn(array $p): string => $k['prefix'] . $p[0] . ' ' . $p[1] . 'x', $pairs));
}

function userAvatarField(array $userish, int $size, string $baseUrl, ?array $cfg = null): string
{
    $cfg = $cfg ?? (is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : []);
    return userAvatarsEnabled($cfg) ? userAvatarUrl($userish, $size, $baseUrl, $cfg) : '';
}

function userAvatarSiteField(string $baseUrl, ?array $cfg = null): string
{
    $cfg = $cfg ?? (is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : []);
    return userAvatarsEnabled($cfg) ? userAvatarSiteUrl($baseUrl) : '';
}

function userAvatarScriptTag(string $baseUrl, array $cfg): string
{
    $def = userAvatarDefaultMode($cfg) === 'image' ? substr(strtolower((string)$cfg['avatar_default_sha']), 0, 16) : '';
    $ver = assetVer('assets/js/avatar.js');
    return '<script src="' . htmlspecialchars($baseUrl . 'assets/js/avatar.js' . $ver, ENT_QUOTES, 'UTF-8') . '"'
         . ' data-base="' . htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') . '"'
         . ' data-avatars="' . (userAvatarsEnabled($cfg) ? '1' : '0') . '" data-def="' . $def . '"></script>';
}

function userCoverFor(array $userish, string $baseUrl, ?array $cfg = null, ?PDO $db = null): ?array
{
    $cfg = $cfg ?? (is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : []);
    if (!userCoversEnabled($cfg)) return null;
    $own = strtolower((string)($userish['cover_sha'] ?? ''));
    $uid = (int)($userish['id'] ?? 0);
    $db = $db ?? (($GLOBALS['db'] ?? null) instanceof PDO ? $GLOBALS['db'] : null);
    if ($own !== '' && $uid > 0 && $db instanceof PDO
        && usersEnabled($cfg)
        && !userIdHasPermission($db, $cfg, $uid, 'profile.cover')) {
        $own = '';
    }
    if (userMediaValidSha($own)) {
        return ['url' => userMediaUrl($own, 0, $baseUrl), 'thumb' => userMediaUrl($own, USER_COVER_THUMB_EDGE, $baseUrl),
                'x' => (float)($userish['cover_x'] ?? 50), 'y' => (float)($userish['cover_y'] ?? 50),
                'zoom' => (float)($userish['cover_zoom'] ?? 1), 'default' => false];
    }
    $def = strtolower((string)($cfg['cover_default_sha'] ?? ''));
    if (userMediaValidSha($def)) {
        return ['url' => userMediaUrl($def, 0, $baseUrl), 'thumb' => userMediaUrl($def, USER_COVER_THUMB_EDGE, $baseUrl),
                'x' => (float)($cfg['cover_default_x'] ?? 50), 'y' => (float)($cfg['cover_default_y'] ?? 50),
                'zoom' => (float)($cfg['cover_default_zoom'] ?? 1), 'default' => true];
    }
    return null;
}

function userCoverCssVars(array $cover): string
{
    $url = str_replace(['\\', '"'], ['%5C', '%22'], (string)$cover['url']);
    return '--cv-img:url("' . $url . '");--cv-x:' . userMediaFmt((float)$cover['x']) . '%;--cv-y:'
         . userMediaFmt((float)$cover['y']) . '%;--cv-z:' . userMediaFmt((float)$cover['zoom']) . ';';
}

function userCoverStyleBlock(string $selector, ?array $cover, array $cfg): string
{
    if (!preg_match('/^[#.][A-Za-z0-9_-]+$/', $selector)) return '';
    return '<style' . nonceAttr() . '>' . $selector . '{' . ($cover !== null ? userCoverCssVars($cover) : '')
         . '--cv-h:' . userCoverHeight($cfg) . 'px;--cv-hm:' . userCoverHeightMobile($cfg) . 'px;'
         . '--cv-ar:' . USER_COVER_DESKTOP_W . '/' . userCoverHeight($cfg) . '}</style>';
}

function userAvatarDefaultSvg(string $letter, int $colour): string
{
    $letter = preg_match('/^[A-Z0-9]$/', $letter) ? $letter : 'U';
    $bg = USER_AVATAR_COLOURS[max(0, min(count(USER_AVATAR_COLOURS) - 1, $colour))];
    return '<svg xmlns="http://www.w3.org/2000/svg" width="128" height="128" viewBox="0 0 128 128">'
         . '<rect width="128" height="128" fill="' . $bg . '"/>'
         . '<text x="64" y="64" dy="0.35em" text-anchor="middle" fill="#ffffff" '
         . 'font-family="Segoe UI, Helvetica Neue, Arial, sans-serif" font-size="62" font-weight="600">'
         . $letter . '</text></svg>';
}
