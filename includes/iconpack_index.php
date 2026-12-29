<?php

const ICONPACK_CATALOG_FORMAT = 1;

/** @return array{summary: array, index: ?array, emoji: ?array, catalog: ?array} */
function iconpackIndexBuild(array $meta, array $cssNames): array {
    $files = array_keys($meta);
    sort($files);
    $summary = ['files' => $files, 'describes' => $meta ? 'unknown' : 'none', 'icons' => 0, 'css_names_covered' => 0,
                'css_names' => count($cssNames), 'pro_styles' => false, 'pro_only_icons' => 0,
                'kind' => null, 'index' => null, 'families' => 0, 'emoji' => 0, 'categories' => 0];
    $none = ['summary' => $summary, 'index' => null, 'emoji' => null, 'catalog' => null];
    $src = iconpackIndexSource($meta);
    if ($src === null) return $none;
    $icons = iconpackIndexRead($src);
    if (!$icons) return $none;

    $covered = 0; $proOnly = 0; $proStyles = false; $families = [];
    $sets = []; $setOf = [];
    $styles = []; $emoji = []; $rows = [];
    $setIdx = function (array $fam) use (&$sets, &$setOf): int {
        $keys = [];
        foreach ($fam as $family => $sts) foreach ((array)$sts as $st) {
            if (is_string($family) && is_string($st) && preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $family . '-' . $st)) $keys[] = iconpackStyleKey($family, $st);
        }
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);
        $k = implode(',', $keys);
        if (!isset($setOf[$k])) { $setOf[$k] = count($sets); $sets[] = $keys; }
        return $setOf[$k];
    };
    foreach ($icons as $name => $e) {
        if (!$e['free']) $proOnly++;
        foreach ($e['f'] as $family => $sts) {
            $families[$family] = true;
            foreach ($sts as $st) if (!in_array($family . '/' . $st, ['classic/solid', 'classic/regular', 'classic/brands'], true)) $proStyles = true;
        }
        if (!isset($cssNames[$name])) continue;
        $covered++;
        $i = $setIdx($e['f']);
        $styles[$name] = $i;
        if (in_array('emoji', $e['c'], true)) $emoji[$name] = [$e['l'], $e['t'], $i];
        $rows[$name] = [$e, $i];
    }
    ksort($styles, SORT_STRING);
    ksort($emoji, SORT_STRING);
    $catalog = $rows ? iconpackCatalogBuild($rows, $sets, $src) : null;
    $summary['icons'] = count($icons);
    $summary['css_names_covered'] = $covered;
    $summary['pro_only_icons'] = $proOnly;
    $summary['pro_styles'] = $proStyles;
    $summary['describes'] = ($proOnly > 0 || $proStyles) ? 'pro' : 'free';
    $summary['kind'] = $src['kind'];
    $summary['index'] = $src['rel'];
    $summary['families'] = count($families);
    $summary['emoji'] = count($emoji);
    $summary['categories'] = $catalog !== null ? count($catalog['cats']) : 0;
    return ['summary' => $summary,
            'index' => ['format' => 1, 'kind' => $src['kind'], 'file' => $src['rel'], 'sets' => $sets, 'styles' => $styles],
            'emoji' => $emoji ? ['format' => 1, 'kind' => $src['kind'], 'sets' => $sets, 'faces' => $emoji] : null,
            'catalog' => $catalog];
}

function iconpackCatalogBuild(array $rows, array $sets, array $src): array {
    $ids = [];
    $synthetic = [];
    foreach ($rows as [$e, $si]) {
        $mine = array_values(array_filter($e['c'], fn($c) => is_string($c) && preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $c)));
        foreach ($mine as $c) $ids[$c] = true;
        if (!$mine) $synthetic[in_array('brands', (array)($sets[$si] ?? []), true) ? 'brands' : 'other'] = true;
    }
    $ids = array_map('strval', array_keys($ids));
    sort($ids, SORT_STRING);
    foreach (['brands', 'other'] as $x) if (isset($synthetic[$x]) && !in_array($x, $ids, true)) $ids[] = $x;
    $ci = array_flip($ids);
    $names = array_map('strval', array_keys($rows));
    sort($names, SORT_STRING);
    $icons = [];
    foreach ($names as $name) {
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+){0,9}$/', $name)) continue;
        [$e, $si] = $rows[$name];
        $c = [];
        foreach ($e['c'] as $x) if (is_string($x) && isset($ci[$x])) $c[] = $ci[$x];
        if (!$c) $c[] = $ci[in_array('brands', (array)($sets[$si] ?? []), true) ? 'brands' : 'other'];
        $label = (string)$e['l'];
        $icons[] = [$name, $label === iconpackCatalogLabel($name) ? 0 : $label, iconpackCatalogWords($name, $label, (array)$e['t']),
                    array_values(array_unique($c)), (int)$si];
    }
    return ['format' => ICONPACK_CATALOG_FORMAT, 'kind' => (string)$src['kind'], 'file' => (string)$src['rel'], 'count' => count($icons),
            'cats' => $ids, 'sets' => $sets, 'icons' => $icons];
}

function iconpackCatalogLabel(string $name): string {
    return ucwords(str_replace('-', ' ', $name));
}

function iconpackCatalogWords(string $name, string $label, array $terms): string {
    $split = fn(string $s) => (preg_match('/[\x80-\xFF]/', $s)
        ? preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY)
        : preg_split('/[^a-z0-9]+/', strtolower($s), -1, PREG_SPLIT_NO_EMPTY)) ?: [];
    $base = [];
    foreach (array_merge(explode('-', $name), $split($label)) as $w) $base[(string)$w] = true;
    $words = [];
    foreach ($split(implode(' ', array_filter($terms, 'is_string'))) as $w) $words[(string)$w] = true;
    $all = array_map('strval', array_keys($base + $words));
    sort($all, SORT_STRING);
    $prefixOfNext = [];
    for ($i = 0, $n = count($all) - 1; $i < $n; $i++) if (str_starts_with($all[$i + 1], $all[$i])) $prefixOfNext[$all[$i]] = true;
    $keep = [];
    foreach (array_map('strval', array_keys($words)) as $w) {
        if (!isset($base[$w]) && !isset($prefixOfNext[$w])) $keep[] = $w;
    }
    sort($keep, SORT_STRING);
    return implode(' ', $keep);
}

function iconpackIndexSource(array $meta): ?array {
    if (isset($meta['metadata/icon-families.json'])) {
        return ['kind' => 'icon-families', 'rel' => 'metadata/icon-families.json', 'path' => $meta['metadata/icon-families.json'],
                'categories' => $meta['metadata/categories.yml'] ?? ($meta['metadata/categories.yaml'] ?? null)];
    }
    $rels = array_keys($meta);
    sort($rels, SORT_STRING);
    usort($rels, fn($a, $b) => (int)!str_contains($a, 'icons-search') <=> (int)!str_contains($b, 'icons-search') ?: strcmp($a, $b));
    foreach ($rels as $rel) {
        if (!str_ends_with(strtolower($rel), '.json') || $rel === 'metadata/icons.json') continue;
        $head = (string)@file_get_contents($meta[$rel], false, null, 0, 4096);
        if (preg_match('/^\s*\{\s*"[a-z0-9-]+"\s*:\s*\{/', $head) && str_contains($head, '"search_terms"') && str_contains($head, '"families"')) {
            return ['kind' => 'icons-search', 'rel' => $rel, 'path' => $meta[$rel], 'categories' => null];
        }
    }
    if (isset($meta['metadata/icons.json'])) return ['kind' => 'icons', 'rel' => 'metadata/icons.json', 'path' => $meta['metadata/icons.json'], 'categories' => null];
    return null;
}

function iconpackIndexRead(array $src): array {
    $j = json_decode((string)@file_get_contents((string)$src['path']), true);
    if (!is_array($j)) return [];
    $cats = $src['categories'] !== null ? iconpackCategoriesYml((string)@file_get_contents((string)$src['categories'])) : [];
    $clean = fn($v) => array_values(array_filter(array_map(fn($x) => is_string($x) ? mb_substr(trim($x), 0, 80) : '', (array)$v), fn($x) => $x !== ''));
    $out = [];
    foreach ($j as $name => $e) {
        $name = (string)$name;
        if (!is_array($e) || !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name)) continue;
        $fam = [];
        if ($src['kind'] === 'icons-search') {
            foreach ((array)($e['families'] ?? []) as $f => $sts) if (is_string($f)) $fam[$f] = $clean($sts);
            $terms = $clean($e['search_terms'] ?? []);
            $free = !empty($e['is_free']);
            $c = $clean($e['categories'] ?? []);
        } elseif ($src['kind'] === 'icon-families') {
            foreach (['free', 'pro'] as $lic) foreach ((array)($e['familyStylesByLicense'][$lic] ?? []) as $fs) {
                if (is_array($fs) && is_string($fs['family'] ?? null) && is_string($fs['style'] ?? null)) $fam[$fs['family']][] = $fs['style'];
            }
            $terms = $clean($e['search']['terms'] ?? []);
            $free = !empty($e['familyStylesByLicense']['free']);
            $c = $cats[$name] ?? [];
        } else {
            foreach ($clean($e['styles'] ?? []) as $st) $fam['classic'][] = $st;
            $terms = $clean($e['search']['terms'] ?? []);
            $free = !empty($e['free']);
            $c = $cats[$name] ?? [];
        }
        foreach ($fam as $f => $sts) $fam[$f] = array_values(array_unique($sts));
        $out[$name] = ['l' => mb_substr(is_string($e['label'] ?? null) ? trim($e['label']) : $name, 0, 80),
                       't' => array_slice($terms, 0, 40), 'free' => $free, 'c' => $c, 'f' => $fam];
    }
    return $out;
}

function iconpackCategoriesYml(string $yml): array {
    $out = []; $cat = null; $inIcons = false;
    foreach (preg_split('/\R/', $yml) ?: [] as $line) {
        if (preg_match('/^([a-z0-9-]+):\s*$/', $line, $m)) { $cat = $m[1]; $inIcons = false; continue; }
        if ($cat === null) continue;
        if (preg_match('/^\s+icons:\s*$/', $line)) { $inIcons = true; continue; }
        if ($inIcons && preg_match('/^\s+-\s+([a-z0-9]+(?:-[a-z0-9]+)*)\s*$/', $line, $m)) { $out[$m[1]][] = $cat; continue; }
        if (preg_match('/^\s+[a-z_]+:/', $line)) $inIcons = false;
    }
    return $out;
}

function iconpackPresence(array $names, ?array $index = null): array {
    $cands = function_exists('iconFaCandidateNames') ? iconFaCandidateNames() : [];
    $have = array_values(array_filter($cands, fn($n) => isset($names[$n])));
    $out = ['for' => hash('sha256', implode(',', $cands)), 'names' => $have];
    if ($index !== null) {
        $sets = []; $styles = []; $remap = [];
        foreach ($have as $n) {
            if (!isset($index['styles'][$n])) continue;
            $i = (int)$index['styles'][$n];
            if (!isset($remap[$i])) { $remap[$i] = count($sets); $sets[] = $index['sets'][$i]; }
            $styles[$n] = $remap[$i];
        }
        $out['sets'] = $sets;
        $out['styles'] = $styles;
    }
    return $out;
}

function iconpackIndexTrusted(string $edition, ?array $summary): bool {
    $d = (string)($summary['describes'] ?? 'none');
    return $edition === 'free' ? in_array($d, ['free', 'pro'], true) : $d === 'pro';
}

function iconpackIndexOf(string $id): ?array {
    static $cache = [];
    if (array_key_exists($id, $cache)) return $cache[$id];
    if (!iconpackValidId($id)) return $cache[$id] = null;
    $j = json_decode((string)@file_get_contents(iconpackDir() . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'index.json'), true);
    return $cache[$id] = (is_array($j) && is_array($j['sets'] ?? null) && is_array($j['styles'] ?? null)) ? $j : null;
}

function iconpackEmojiOf(string $id): ?array {
    static $cache = [];
    if (array_key_exists($id, $cache)) return $cache[$id];
    if (!iconpackValidId($id)) return $cache[$id] = null;
    $j = json_decode((string)@file_get_contents(iconpackDir() . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'emoji.json'), true);
    return $cache[$id] = (is_array($j) && is_array($j['sets'] ?? null) && is_array($j['faces'] ?? null)) ? $j : null;
}

function iconpackCatalogPath(string $id): string {
    return iconpackDir() . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'catalog.json';
}

function iconpackCatalogRead(string $id): ?array {
    if (!iconpackValidId($id)) return null;
    $raw = @file_get_contents(iconpackCatalogPath($id));
    $j = $raw !== false ? json_decode($raw, true) : null;
    return (is_array($j) && ($j['format'] ?? 0) === ICONPACK_CATALOG_FORMAT && is_array($j['icons'] ?? null)
            && is_array($j['sets'] ?? null) && is_array($j['cats'] ?? null)) ? $j : null;
}

function iconpackCatalogOf(string $id): ?array {
    static $cache = [];
    if (array_key_exists($id, $cache)) return $cache[$id];
    if (!iconpackValidId($id)) return $cache[$id] = null;
    $j = iconpackCatalogRead($id);
    if ($j === null) {
        $m = iconpackManifest($id);
        if ($m === null || empty($m['metadata']['index'])) return $cache[$id] = null;
        $r = iconpackReindex($id);
        $j = $r['catalog'] ?? null;
        if (!empty($r['ok']) && empty($r['written'])) error_log('[tracker iconpack] ' . $id . ': the catalogue could not be written to ' . iconpackCatalogPath($id) . ' — built in memory; run php tools/iconpack.php reindex as the web user');
    }
    return $cache[$id] = $j;
}

function iconpackCatalogVersion(array $m): string {
    return substr((string)$m['hash'], 0, 16) . '-c' . ICONPACK_CATALOG_FORMAT;
}

/** @return array{ok:bool, error?:string, written?:bool, catalog?:?array, summary?:array, bytes?:int} */
function iconpackReindex(string $id): array {
    if (!iconpackValidId($id)) return ['ok' => false, 'error' => 'unknown_package'];
    $m = iconpackManifest($id);
    $dir = iconpackDir() . DIRECTORY_SEPARATOR . $id;
    if ($m === null) return ['ok' => false, 'error' => is_dir($dir) ? 'broken_manifest' : 'unknown_package'];
    $meta = [];
    foreach ($m['files'] as $rel => $f) {
        if (($f['kind'] ?? '') === 'metadata' && preg_match('#^metadata/[A-Za-z0-9._-]+$#', (string)$rel) && is_file($dir . '/' . $rel)) $meta[(string)$rel] = $dir . '/' . $rel;
    }
    $names = iconpackNamesOf($id);
    if (!$meta || !$names) return ['ok' => false, 'error' => 'no_index'];
    $b = iconpackIndexBuild($meta, $names);
    if ($b['index'] === null || $b['catalog'] === null) return ['ok' => false, 'error' => 'no_index'];
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $cat = (string)json_encode($b['catalog'], $flags);
    $written = iconpackWriteSidecar($dir, 'index.json', (string)json_encode($b['index'], $flags))
             & ($b['emoji'] === null || iconpackWriteSidecar($dir, 'emoji.json', (string)json_encode($b['emoji'], $flags)))
             & iconpackWriteSidecar($dir, 'catalog.json', $cat);
    return ['ok' => true, 'written' => (bool)$written, 'catalog' => $b['catalog'], 'summary' => $b['summary'], 'bytes' => strlen($cat)];
}

function iconpackWriteSidecar(string $dir, string $name, string $bytes): bool {
    $path = $dir . DIRECTORY_SEPARATOR . $name;
    if (is_file($path) && (string)@file_get_contents($path) === $bytes) return true;
    $tmp = $dir . DIRECTORY_SEPARATOR . '.' . $name . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $bytes) !== strlen($bytes)) { @unlink($tmp); return false; }
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}

function iconpackCatalogSummary(string $id): ?array {
    $p = iconpackCatalogPath($id);
    if (!iconpackValidId($id) || !is_file($p)) return null;
    $head = (string)@file_get_contents($p, false, null, 0, 4096);
    if (!preg_match('/^\{"format":' . ICONPACK_CATALOG_FORMAT . ',.*?"count":(\d+),"cats":\[([^\]]*)\]/s', $head, $mm)) return null;
    $ids = $mm[2] === '' ? [] : array_map(fn($s) => trim($s, '"'), explode(',', $mm[2]));
    if (array_filter($ids, fn($s) => !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $s))) return null;
    return ['icons' => (int)$mm[1], 'categories' => count($ids), 'ids' => $ids, 'bytes' => (int)filesize($p)];
}

function iconpackNamesOf(string $id): array {
    static $cache = [];
    if (isset($cache[$id])) return $cache[$id];
    $raw = @file_get_contents(iconpackDir() . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'names.json');
    $j = $raw !== false ? json_decode($raw, true) : null;
    return $cache[$id] = (is_array($j) && is_array($j['names'] ?? null)) ? $j['names'] : [];
}
