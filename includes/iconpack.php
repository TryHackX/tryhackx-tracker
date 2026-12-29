<?php
require_once __DIR__ . '/iconpack_serve.php';
require_once __DIR__ . '/iconpack_import.php';
require_once __DIR__ . '/iconpack_css.php';
require_once __DIR__ . '/iconpack_index.php';

const ICONPACK_CHECK_REV = 2;

function iconpackStyleWeights(): array {
    return ['solid' => 900, 'semibold' => 600, 'regular' => 400, 'light' => 300, 'thin' => 100];
}

function iconpackInstalledIds(): array {
    $dir = iconpackDir();
    if (!is_dir($dir)) return [];
    $out = [];
    foreach (scandir($dir) ?: [] as $e) {
        if ($e !== '.' && $e !== '..' && iconpackValidId($e) && is_dir($dir . DIRECTORY_SEPARATOR . $e)) $out[] = $e;
    }
    sort($out, SORT_STRING);
    return $out;
}

function iconpackList(): array {
    $out = [];
    foreach (iconpackInstalledIds() as $id) {
        $m = iconpackManifest($id);
        if ($m === null) { $out[] = ['id' => $id, 'broken' => true]; continue; }
        $outside = count(array_filter($m['styles'], fn($s) => empty($s['in_all']) && $s['file'] !== null));
        $out[] = ['id' => $id, 'broken' => false, 'edition' => $m['edition'], 'version' => $m['version'], 'major' => (int)$m['major'],
                  'styles' => count($m['styles']), 'outside_all' => $outside, 'core' => $m['core']['kind'] ?? 'all',
                  'bytes' => (int)$m['bytes'], 'files' => count($m['files']), 'installed_at' => $m['installed_at'],
                  'installed_by' => $m['installed_by'], 'source' => $m['source'], 'root' => $m['root'],
                  'icons' => (int)($m['icons']['names'] ?? 0), 'metadata' => $m['metadata']['describes'] ?? 'none',
                  'index' => !empty($m['metadata']['index']), 'catalog' => iconpackCatalogSummary($id),
                  'problem' => iconpackChecked($id)];
    }
    usort($out, fn($a, $b) => (empty($a['broken']) <=> empty($b['broken'])) * -1
        ?: version_compare((string)($b['version'] ?? '0'), (string)($a['version'] ?? '0'))
        ?: strcmp($a['id'], $b['id']));
    return $out;
}

function iconpackTitle(?array $m, string $fallback = ''): string {
    return $m ? 'Font Awesome ' . ucfirst((string)$m['edition']) . ' ' . $m['version'] : $fallback;
}

function iconpackForcedStyles(array $m): array {
    return (($m['core']['kind'] ?? 'all') === 'fontawesome') ? ['solid', 'regular', 'brands'] : [];
}

function iconpackStyleFixed(array $m, array $style): bool {
    if (($m['core']['kind'] ?? 'all') === 'all') return !empty($style['in_all']);
    return in_array((string)$style['key'], iconpackForcedStyles($m), true) && $style['file'] !== null;
}

function iconpackIsActive(string $id, array $cfg): bool {
    return (string)($cfg['fa_source'] ?? '') === 'pack' && (string)($cfg['fa_pack'] ?? '') === $id;
}

function iconpackDelete(string $id, array $cfg): array {
    if (!iconpackValidId($id) || !is_dir(iconpackDir() . DIRECTORY_SEPARATOR . $id)) return ['ok' => false, 'error' => 'unknown_package'];
    if (iconpackIsActive($id, $cfg)) return ['ok' => false, 'error' => 'active_package'];
    $from = iconpackDir() . DIRECTORY_SEPARATOR . $id;
    $trash = iconpackDir() . DIRECTORY_SEPARATOR . '.trash-' . bin2hex(random_bytes(6));
    if (!@rename($from, $trash)) return ['ok' => false, 'error' => 'write_failed'];
    iconpackRemoveTree($trash);
    iconpackManifest($id, true);
    return ['ok' => true];
}

function iconpackVerify(string $id): array {
    $m = iconpackManifest($id);
    if ($m === null) return ['ok' => false, 'error' => is_dir(iconpackDir() . DIRECTORY_SEPARATOR . $id) ? 'broken_manifest' : 'unknown_package'];
    $dir = iconpackDir() . DIRECTORY_SEPARATOR . $id;
    $missing = []; $changed = []; $extra = [];
    $h = hash_init('sha256');
    $rels = array_keys($m['files']);
    sort($rels, SORT_STRING);
    foreach ($rels as $rel) {
        $f = $m['files'][$rel];
        $p = $dir . '/' . $rel;
        if (!is_file($p)) { $missing[] = $rel; continue; }
        $sha = hash_file('sha256', $p);
        if ((int)filesize($p) !== (int)$f['bytes'] || $sha !== $f['sha256']) $changed[] = $rel;
        hash_update($h, $rel . "\0" . $f['sha256'] . "\n");
    }
    foreach (['css', 'webfonts', 'metadata'] as $sub) {
        foreach (glob($dir . '/' . $sub . '/*') ?: [] as $p) {
            $rel = $sub . '/' . basename($p);
            if (!isset($m['files'][$rel])) $extra[] = $rel;
        }
    }
    $hashOk = hash_final($h) === $m['hash'];
    $problem = !$missing && !$changed ? iconpackProblem($id) : null;
    return ['ok' => !$missing && !$changed && $hashOk && $problem === null, 'missing' => $missing, 'changed' => $changed, 'extra' => $extra,
            'files' => count($m['files']), 'hash_ok' => $hashOk, 'problem' => $problem];
}

function iconpackProblem(string $id): ?array {
    $m = iconpackManifest($id);
    if ($m === null) return null;
    $dir = iconpackDir() . DIRECTORY_SEPARATOR . $id;
    $kept = [];
    foreach ($m['files'] as $rel => $f) {
        if (in_array($f['kind'] ?? '', ['css', 'font'], true)) $kept[$rel] = ['kind' => $f['kind'], 'dest' => $dir . '/' . $rel];
    }
    $a = iconpackAnalyse($dir, $kept);
    return $a['ok'] ? null : [(string)$a['error'], (string)$a['detail']];
}

function iconpackChecked(string $id): ?array {
    $dir = iconpackDir() . DIRECTORY_SEPARATOR . $id;
    $was = json_decode((string)@file_get_contents($dir . '/checked.json'), true);
    if (is_array($was) && ($was['rev'] ?? 0) === ICONPACK_CHECK_REV) return is_array($was['problem'] ?? null) ? $was['problem'] : null;
    $problem = iconpackProblem($id);
    iconpackWriteSidecar($dir, 'checked.json', (string)json_encode(['rev' => ICONPACK_CHECK_REV, 'problem' => $problem], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $problem;
}

function iconpackRemoveTree(string $dir): void {
    if (!is_dir($dir) || is_link($dir)) { if (is_file($dir) || is_link($dir)) @unlink($dir); return; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { if ($f->isDir() && !$f->isLink()) @rmdir($f->getPathname()); else @unlink($f->getPathname()); }
    @rmdir($dir);
}

function iconpackSweepTemp(): void {
    foreach (['.tmp-*', '.trash-*'] as $pat) {
        foreach (glob(iconpackDir() . DIRECTORY_SEPARATOR . $pat) ?: [] as $d) {
            if (is_dir($d) && @filemtime($d) < time() - 3600) iconpackRemoveTree($d);
        }
    }
}

function iconpackAssetUrl(string $base, array $m, string $rel): string {
    return $base . 'iconpack.php?p=' . rawurlencode((string)$m['id']) . '&v=' . iconpackAssetVersion($m) . '&f=' . str_replace('%2F', '/', rawurlencode($rel));
}

function iconpackBundleUrl(string $base, array $m, array $rels, ?string $small = null): ?string {
    $names = [];
    foreach ($rels as $rel) {
        if (!preg_match('#^css/([A-Za-z0-9_-][A-Za-z0-9._-]*)\.css$#', (string)$rel, $mm)) return null;
        $names[] = $mm[1];
    }
    if (!$names || count($names) > ICONPACK_BUNDLE_MAX) return null;
    return $base . 'iconpack.php?p=' . rawurlencode((string)$m['id']) . '&v=' . iconpackAssetVersion($m)
         . '&f=bundle.css&s=' . implode(',', $names) . ($small !== null ? '&k=' . $small : '');
}
