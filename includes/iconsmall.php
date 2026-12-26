<?php

const ICONSMALL_REV = 1;
const ICONSMALL_RETRY = 3600;
const ICONSMALL_KEEP = 172800;

function iconSmallKey(array $setup): ?string {
    if (($setup['source'] ?? '') !== 'pack' || ($setup['library'] ?? '') !== 'fontawesome' || !is_array($setup['pack'] ?? null)) return null;
    return substr(hash('sha256', ICONSMALL_REV . "\0" . iconpackAssetVersion($setup['pack']) . "\0" . json_encode(iconFaMap($setup))), 0, 16);
}

function iconSmallReady(array $cfg, array $setup): ?string {
    if ((string)($cfg['fa_small'] ?? '1') === '0') return null;
    $key = iconSmallKey($setup);
    return $key !== null && is_file(iconpackSmallDir((string)$setup['id']) . DIRECTORY_SEPARATOR . $key . '.css') ? $key : null;
}

function iconSmallPlan(array $setup): array {
    $byClass = [];
    foreach ($setup['styles'] as $st) $byClass[(string)$st['classes']] = $st;
    $names = iconpackNamesOf((string)$setup['id']);
    $fonts = [];
    foreach (iconFaMap($setup) as $classes) {
        $at = (int)strrpos($classes, ' fa-');
        $st = $byClass[substr($classes, 0, $at)] ?? null;
        $code = hexdec((string)($names[substr($classes, $at + 4)] ?? '0'));
        if ($st === null || $code < 1) continue;
        $file = array_values(array_filter((array)$st['fonts'], static fn($f): bool => str_ends_with((string)$f, '.woff2')))[0] ?? null;
        if ($file === null) continue;
        $fonts[$file] ??= ['family' => (string)$st['font_family'], 'weight' => (int)$st['weight'], 'label' => (string)$st['label'], 'codes' => []];
        $fonts[$file]['codes'][$code] = $code;
    }
    return $fonts;
}

function iconSmallMake(array $setup): ?string {
    $key = iconSmallKey($setup);
    if ($key === null) return 'nothing to cut';
    $id = (string)$setup['id'];
    $dir = iconpackSmallDir($id);
    if (!is_dir($dir) && !@mkdir($dir, 0775)) return 'cannot write ' . $dir;
    $job = [];
    $rows = [];
    foreach (iconSmallPlan($setup) as $rel => $f) {
        $rows[] = $f + ['name' => $key . '-' . count($rows) . '.woff2'];
        $job[] = ['src' => iconpackDir() . '/' . $id . '/' . $rel, 'dst' => $dir . '/' . $rows[count($rows) - 1]['name'], 'codes' => array_values($f['codes'])];
    }
    if ($job === []) return 'nothing to cut';
    $said = iconSmallRun(['fonts' => $job]);
    if (!isset($said['fonts']) || count((array)$said['fonts']) !== count($rows)) return (string)($said['error'] ?? 'python3');
    $css = '';
    $about = ['files' => 0, 'bytes' => 0, 'instead_of' => 0, 'whole' => []];
    foreach ($rows as $n => $f) {
        if (isset($said['fonts'][$n]['error']) || iconpackFontProblem($dir . '/' . $f['name'], 'woff2') !== null) { $about['whole'][] = $f['label']; continue; }
        $about['files']++;
        $about['bytes'] += (int)$said['fonts'][$n]['bytes'];
        $about['instead_of'] += (int)@filesize($job[$n]['src']);
        $css .= '@font-face{font-family:"' . $f['family'] . '";font-style:normal;font-weight:' . $f['weight'] . ';font-display:block;src:url("'
            . 'iconpack.php?p=' . rawurlencode($id) . '&v=' . iconpackAssetVersion($setup['pack']) . '&f=small/' . $f['name'] . '") format("woff2");unicode-range:'
            . iconSmallRanges((array)$said['fonts'][$n]['codes']) . "}\n";
    }
    if ($css === '') return (string)($said['fonts'][0]['error'] ?? 'a damaged font');
    return iconpackWriteSidecar($dir, $key . '.json', (string)json_encode($about, JSON_UNESCAPED_UNICODE)) && iconpackWriteSidecar($dir, $key . '.css', $css) ? null : 'cannot write ' . $dir;
}

function iconSmallRanges(array $codes): string {
    $codes = array_map('intval', $codes);
    sort($codes);
    $out = [];
    foreach ($codes as $c) {
        if ($out && $out[count($out) - 1][1] === $c - 1) $out[count($out) - 1][1] = $c;
        else $out[] = [$c, $c];
    }
    return implode(',', array_map(static fn(array $r): string => sprintf($r[0] === $r[1] ? 'U+%X' : 'U+%X-%X', $r[0], $r[1]), $out));
}

function iconSmallRun(array $job): array {
    if (!function_exists('proc_open')) return ['error' => 'proc_open'];
    $windows = DIRECTORY_SEPARATOR === '\\';
    $pipes = [];
    $p = @proc_open([$windows ? 'python' : '/usr/bin/python3', '-I', '-B', dirname(__DIR__) . '/tools/iconcut.py'],
        [['pipe', 'r'], ['pipe', 'w'], ['file', $windows ? 'NUL' : '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) return ['error' => 'python3'];
    @fwrite($pipes[0], (string)json_encode($job));
    fclose($pipes[0]);
    $said = json_decode((string)stream_get_contents($pipes[1]), true);
    fclose($pipes[1]);
    proc_close($p);
    return is_array($said) ? $said : ['error' => 'python3'];
}

function iconSmallFailure(): array {
    $s = json_decode((string)@file_get_contents(dirname(__DIR__) . '/config/icon_small.json'), true);
    return is_array($s) ? $s : [];
}

function iconSmallTick(array $cfg, ?int $now = null): ?array {
    $now ??= time();
    if ((string)($cfg['fa_small'] ?? '1') === '0' || iconLibrary($cfg) !== 'fontawesome') return null;
    $setup = iconSetup($cfg);
    $key = iconSmallKey($setup);
    if ($key === null) return null;
    $dir = iconpackSmallDir((string)$setup['id']);
    if (is_file($dir . '/' . $key . '.css')) {
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (!str_starts_with(basename($f), $key) && (int)@filemtime($f) < $now - ICONSMALL_KEEP) @unlink($f);
        }
        return null;
    }
    $was = iconSmallFailure();
    if (($was['key'] ?? '') === $key && (int)($was['at'] ?? 0) > $now - ICONSMALL_RETRY) return null;
    $error = iconSmallMake($setup);
    if ($error !== null) {
        @file_put_contents(dirname(__DIR__) . '/config/icon_small.json', (string)json_encode(['key' => $key, 'at' => $now, 'error' => $error]));
        return ['error' => $error];
    }
    @unlink(dirname(__DIR__) . '/config/icon_small.json');
    return (array)json_decode((string)@file_get_contents($dir . '/' . $key . '.json'), true);
}

function iconSmallState(array $cfg, array $setup): array {
    $key = iconSmallKey($setup);
    if ($key === null) return ['is' => 'none'];
    if ((string)($cfg['fa_small'] ?? '1') === '0') return ['is' => 'off'];
    $about = json_decode((string)@file_get_contents(iconpackSmallDir((string)$setup['id']) . '/' . $key . '.json'), true);
    if (is_array($about) && iconSmallReady($cfg, $setup) !== null) return ['is' => 'ready'] + $about;
    $was = iconSmallFailure();
    return ($was['key'] ?? '') === $key ? ['is' => 'failed', 'error' => (string)$was['error']] : ['is' => 'wait'];
}
