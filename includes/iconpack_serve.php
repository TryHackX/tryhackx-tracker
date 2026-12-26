<?php

const ICONPACK_FORMAT = 1;
const ICONPACK_SERVE_REV = '1';
const ICONPACK_ID_RE             = '/^fa-(free|pro)-\d{1,3}\.\d{1,3}\.\d{1,4}-[0-9a-f]{8}$/';

function iconpackDir(): string {
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'iconpacks';
}

function iconpackValidId(string $id): bool {
    return (bool)preg_match(ICONPACK_ID_RE, $id);
}

function iconpackManifest(string $id, bool $refresh = false): ?array {
    static $cache = [];
    if ($refresh) { unset($cache[$id]); return null; }
    if (array_key_exists($id, $cache)) return $cache[$id];
    if (!iconpackValidId($id)) return $cache[$id] = null;
    $raw = @file_get_contents(iconpackDir() . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'manifest.json');
    $m = $raw !== false ? json_decode($raw, true) : null;
    if (!is_array($m) || ($m['format'] ?? 0) !== ICONPACK_FORMAT || ($m['id'] ?? '') !== $id || !is_array($m['styles'] ?? null) || !is_array($m['files'] ?? null)) {
        return $cache[$id] = null;
    }
    return $cache[$id] = $m;
}

function iconpackAssetVersion(array $m): string {
    return substr((string)$m['hash'], 0, 16) . '-' . ICONPACK_SERVE_REV;
}

const ICONPACK_BUNDLE_MAX = 64;

function iconpackSmallDir(string $id): string {
    return iconpackDir() . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'small';
}

function iconpackRequestEtags(string $inm): array {
    $out = [];
    foreach (explode(',', $inm) as $t) {
        $t = trim($t);
        if ($t === '') continue;
        if (str_starts_with($t, 'W/')) $t = substr($t, 2);
        $out[] = (string)preg_replace('/-(?:gzip|br)"$/', '"', $t);
    }
    return $out;
}

function iconpackNotModified(string $etag, int $lastMod, array $server): bool {
    $inm = (string)($server['HTTP_IF_NONE_MATCH'] ?? '');
    $ims = (string)($server['HTTP_IF_MODIFIED_SINCE'] ?? '');
    if ($inm !== '') {
        $tags = iconpackRequestEtags($inm);
        return in_array('*', $tags, true) || in_array($etag, $tags, true);
    }
    return $ims !== '' && ($t = strtotime($ims)) !== false && $t >= $lastMod;
}

function iconpackRewriteCss(string $css, string $id, string $v): string {
    $prefix = 'iconpack.php?p=' . rawurlencode($id) . '&v=' . $v . '&f=webfonts/';
    return (string)preg_replace_callback('/url\(\s*(["\']?)\.\.\/webfonts\/([A-Za-z0-9._-]+)\1\s*\)/i',
        fn($mm) => 'url("' . $prefix . $mm[2] . '")', $css);
}

/** @return array{status:int, headers:string[], path?:string, body?:string} */
function iconpackServeRequest(array $get, array $server): array {
    $nf = ['status' => 404, 'headers' => ['Content-Type: text/plain; charset=utf-8', 'X-Content-Type-Options: nosniff',
           'Cache-Control: no-store', "Content-Security-Policy: default-src 'none'"], 'body' => "Not found\n"];
    $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return ['status' => 405, 'headers' => array_merge($nf['headers'], ['Allow: GET, HEAD']), 'body' => "Method not allowed\n"];
    }
    [$id, $v, $f, $s, $small] = array_map(fn(string $k): string => is_string($get[$k] ?? null) ? $get[$k] : '', ['p', 'v', 'f', 's', 'k']);
    if ($f === 'bundle.css') return iconpackServeBundle($id, $v, $s, $small, $server, $nf);
    if (!iconpackValidId($id) || !preg_match('#^(css|webfonts|small)/[A-Za-z0-9._-]+$#', $f) || !preg_match('/^[0-9a-f]{16}-[0-9a-z]+$/', $v)) return $nf;
    $m = iconpackManifest($id);
    if ($m === null || $v !== iconpackAssetVersion($m)) return $nf;
    $entry = preg_match('#^small/([0-9a-f]{16}-[0-9]{1,2})\.woff2$#', $f, $mm) ? ['kind' => 'font', 'sha256' => hash('sha256', $mm[1])] : ($m['files'][$f] ?? null);
    if (!is_array($entry) || !in_array($entry['kind'] ?? '', ['css', 'font'], true)) return $nf;
    $path = iconpackDir() . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $f);
    if (!is_file($path)) return $nf;

    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    $type = ['css' => 'text/css; charset=utf-8', 'woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'otf' => 'font/otf'][$ext] ?? null;
    if ($type === null) return $nf;
    $etag = '"' . $v . '-' . substr((string)$entry['sha256'], 0, 16) . '"';
    $lastMod = strtotime((string)$m['installed_at']) ?: 0;
    $headers = [
        'Content-Type: ' . $type,
        'X-Content-Type-Options: nosniff',
        'Cache-Control: public, max-age=31536000, immutable',
        'ETag: ' . $etag,
        'Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastMod) . ' GMT',
        'Cross-Origin-Resource-Policy: same-origin',
        "Content-Security-Policy: default-src 'none'",
    ];
    if (iconpackNotModified($etag, $lastMod, $server)) {
        return ['status' => 304, 'headers' => array_values(array_filter($headers, fn($h) => !str_starts_with($h, 'Content-Type')))];
    }
    if ($ext === 'css') {
        $body = iconpackRewriteCss((string)@file_get_contents($path), $id, $v);
        $headers[] = 'Content-Length: ' . strlen($body);
        return ['status' => 200, 'headers' => $headers, 'body' => $body];
    }
    $headers[] = 'Content-Length: ' . (int)filesize($path);
    return ['status' => 200, 'headers' => $headers, 'path' => $path];
}

function iconpackServeBundle(string $id, string $v, string $list, string $small, array $server, array $nf): array {
    if (!iconpackValidId($id) || !preg_match('/^[0-9a-f]{16}-[0-9a-z]+$/', $v) || !preg_match('/^(?:[0-9a-f]{16})?$/D', $small)) return $nf;
    $names = $list === '' ? [] : explode(',', $list);
    if (!$names || count($names) > ICONPACK_BUNDLE_MAX || count(array_unique($names)) !== count($names)) return $nf;
    $m = iconpackManifest($id);
    if ($m === null || $v !== iconpackAssetVersion($m)) return $nf;
    $paths = []; $shas = [];
    foreach ($names as $n) {
        if (!preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/', $n)) return $nf;
        $rel = 'css/' . $n . '.css';
        $entry = $m['files'][$rel] ?? null;
        if (!is_array($entry) || ($entry['kind'] ?? '') !== 'css') return $nf;
        $path = iconpackDir() . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'css' . DIRECTORY_SEPARATOR . $n . '.css';
        if (!is_file($path)) return $nf;
        $paths[] = $path;
        $shas[] = (string)($entry['sha256'] ?? '');
    }
    $faces = $small !== '' ? @file_get_contents(iconpackSmallDir($id) . DIRECTORY_SEPARATOR . $small . '.css') : '';
    $etag = '"' . $v . '-b' . substr(hash('sha256', implode(',', $names) . '|' . implode(',', $shas) . '|' . ($faces === false ? '' : $small)), 0, 16) . '"';
    $lastMod = strtotime((string)$m['installed_at']) ?: 0;
    $headers = [
        'Content-Type: text/css; charset=utf-8',
        'X-Content-Type-Options: nosniff',
        $faces === false ? 'Cache-Control: no-store' : 'Cache-Control: public, max-age=31536000, immutable',
        'ETag: ' . $etag,
        'Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastMod) . ' GMT',
        'Cross-Origin-Resource-Policy: same-origin',
        "Content-Security-Policy: default-src 'none'",
    ];
    if (iconpackNotModified($etag, $lastMod, $server)) {
        return ['status' => 304, 'headers' => array_values(array_filter($headers, fn($h) => !str_starts_with($h, 'Content-Type')))];
    }
    $parts = [];
    foreach ($paths as $p) $parts[] = iconpackRewriteCss((string)@file_get_contents($p), $id, $v);
    $body = implode("\n", $parts) . ((string)$faces !== '' ? "\n" . $faces : '');
    $headers[] = 'Content-Length: ' . strlen($body);
    return ['status' => 200, 'headers' => $headers, 'body' => $body];
}
