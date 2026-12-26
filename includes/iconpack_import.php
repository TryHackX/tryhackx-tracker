<?php

const ICONPACK_ZIP_MAX_ENTRIES   = 250000;
const ICONPACK_MAX_KEPT_FILES    = 600;
const ICONPACK_MAX_CSS_BYTES     = 4194304;
const ICONPACK_MAX_FONT_BYTES    = 8388608;
const ICONPACK_MAX_META_BYTES    = 16777216;
const ICONPACK_MAX_LICENSE_BYTES = 262144;
const ICONPACK_MAX_TOTAL_BYTES   = 167772160;
const ICONPACK_MAX_RATIO         = 100;
const ICONPACK_RATIO_FLOOR       = 1048576;
const ICONPACK_MAX_DEPTH         = 16;
const ICONPACK_MAX_PACKAGES      = 20;

function iconpackUnsafeName(string $name): ?string {
    if ($name === '' || strlen($name) > 1024) return 'length';
    if (str_contains($name, "\0")) return 'nul';
    if (preg_match('/[\x00-\x1F\x7F]/', $name)) return 'control';
    if (str_contains($name, '\\')) return 'backslash';
    if ($name[0] === '/') return 'absolute';
    if (preg_match('/^[A-Za-z]:/', $name)) return 'drive';
    $trimmed = rtrim($name, '/');
    foreach (explode('/', $trimmed) as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..') return 'traversal';
    }
    return null;
}

function iconpackKeptKind(string $rel): ?string {
    if (preg_match('#^css/[A-Za-z0-9._-]+\.css$#', $rel)) return 'css';
    if (preg_match('#^webfonts/[A-Za-z0-9._-]+\.(woff2|woff|ttf|otf)$#i', $rel)) return 'font';
    if (preg_match('#^metadata/[A-Za-z0-9._-]+\.(json|ya?ml)$#i', $rel)) {
        if (preg_match('#^metadata/(sponsors|shims)\.#i', $rel)) return null;
        return 'metadata';
    }
    if (preg_match('#^(LICENSE|LICENSE\.txt|LICENSE\.md|license\.txt|License\.txt)$#', $rel)) return 'license';
    return null;
}

/** @return array{ok:bool, error?:string, detail?:string, entries?:array<int,array>, kind?:string} */
function iconpackListSource(string $source): array {
    if (is_dir($source)) return iconpackListDir($source);
    if (!is_file($source)) return ['ok' => false, 'error' => 'not_found', 'detail' => $source];
    $fh = @fopen($source, 'rb');
    $magic = $fh ? (string)fread($fh, 4) : '';
    if ($fh) fclose($fh);
    if ($magic !== "PK\x03\x04" && $magic !== "PK\x05\x06") return ['ok' => false, 'error' => 'not_zip'];
    if (!class_exists('ZipArchive')) return ['ok' => false, 'error' => 'no_zip_support'];
    $raw = iconpackZipRawNames($source);
    if (is_array($raw)) {
        foreach ($raw as $rn) {
            $why = iconpackUnsafeName($rn);
            if ($why !== null) return ['ok' => false, 'error' => 'unsafe_name', 'detail' => $why . ': ' . iconpackPrintable($rn)];
        }
    }
    $zip = new ZipArchive();
    if ($zip->open($source, ZipArchive::RDONLY) !== true) return ['ok' => false, 'error' => 'zip_open'];
    $n = $zip->numFiles;
    if ($n > ICONPACK_ZIP_MAX_ENTRIES) { $zip->close(); return ['ok' => false, 'error' => 'too_many_entries', 'detail' => (string)$n]; }
    if (is_array($raw) && count($raw) !== $n) { $zip->close(); return ['ok' => false, 'error' => 'zip_open']; }
    $entries = [];
    for ($i = 0; $i < $n; $i++) {
        $st = $zip->statIndex($i);
        if ($st === false) { $zip->close(); return ['ok' => false, 'error' => 'zip_open']; }
        $name = (string)$st['name'];
        $why = iconpackUnsafeName($name);
        if ($why !== null) { $zip->close(); return ['ok' => false, 'error' => 'unsafe_name', 'detail' => $why . ': ' . iconpackPrintable($name)]; }
        $opsys = 0; $attr = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX
            && ((($attr >> 16) & 0170000) === 0120000)) {
            $zip->close();
            return ['ok' => false, 'error' => 'symlink', 'detail' => iconpackPrintable($name)];
        }
        $isDir = str_ends_with($name, '/');
        $entries[] = ['path' => rtrim($name, '/'), 'size' => (int)$st['size'], 'comp' => (int)$st['comp_size'],
                      'dir' => $isDir, 'index' => $i, 'abs' => null,
                      'encrypted' => ((int)($st['encryption_method'] ?? 0)) !== 0];
    }
    $zip->close();
    return ['ok' => true, 'kind' => 'zip', 'entries' => $entries];
}

function iconpackZipRawNames(string $path): ?array {
    $size = (int)@filesize($path);
    if ($size < 22) return null;
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    $tail = min($size, 65557);
    fseek($fh, $size - $tail);
    $buf = (string)fread($fh, $tail);
    $p = strrpos($buf, "PK\x05\x06");
    if ($p === false || strlen($buf) - $p < 22) { fclose($fh); return null; }
    $e = unpack('vdisk/vcddisk/ventries/vtotal/Vcdsize/Vcdoff', substr($buf, $p + 4, 16));
    if ($e['disk'] !== 0 || $e['total'] === 0xFFFF || $e['cdoff'] === 0xFFFFFFFF || $e['cdoff'] + $e['cdsize'] > $size) { fclose($fh); return null; }
    if ($e['cdsize'] === 0) { fclose($fh); return $e['total'] === 0 ? [] : null; }
    fseek($fh, $e['cdoff']);
    $cd = (string)fread($fh, $e['cdsize']);
    fclose($fh);
    $names = []; $o = 0; $len = strlen($cd);
    while ($o + 46 <= $len && substr($cd, $o, 4) === "PK\x01\x02") {
        $h = unpack('vname/vextra/vcomment', substr($cd, $o + 28, 6));
        $names[] = substr($cd, $o + 46, $h['name']);
        $o += 46 + $h['name'] + $h['extra'] + $h['comment'];
    }
    return count($names) === $e['total'] ? $names : null;
}

function iconpackListDir(string $dir): array {
    $real = realpath($dir);
    if ($real === false || !is_dir($real)) return ['ok' => false, 'error' => 'not_found', 'detail' => $dir];
    if (!is_readable($real)) return ['ok' => false, 'error' => 'not_readable', 'detail' => $dir];
    $store = realpath(iconpackDir());
    if ($store !== false && (str_starts_with($real . DIRECTORY_SEPARATOR, $store . DIRECTORY_SEPARATOR))) {
        return ['ok' => false, 'error' => 'inside_store'];
    }
    $entries = [];
    $base = strlen($real) + 1;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO),
            RecursiveIteratorIterator::SELF_FIRST);
        $it->setMaxDepth(ICONPACK_MAX_DEPTH + 4);
        foreach ($it as $f) {
            $rel = str_replace('\\', '/', substr($f->getPathname(), $base));
            if ($f->isLink()) return ['ok' => false, 'error' => 'symlink', 'detail' => iconpackPrintable($rel)];
            $why = iconpackUnsafeName($rel);
            if ($why !== null) return ['ok' => false, 'error' => 'unsafe_name', 'detail' => $why . ': ' . iconpackPrintable($rel)];
            if (count($entries) >= ICONPACK_ZIP_MAX_ENTRIES) return ['ok' => false, 'error' => 'too_many_entries', 'detail' => '>' . ICONPACK_ZIP_MAX_ENTRIES];
            $isDir = $f->isDir();
            $size = $isDir ? 0 : (int)$f->getSize();
            $entries[] = ['path' => $rel, 'size' => $size, 'comp' => $size, 'dir' => $isDir, 'index' => null,
                          'abs' => $f->getPathname(), 'encrypted' => false];
        }
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'not_readable', 'detail' => $dir];
    }
    return ['ok' => true, 'kind' => 'dir', 'entries' => $entries];
}

function iconpackPrintable(string $s): string {
    $out = (string)preg_replace_callback('/[^\x20-\x7E]/', fn($m) => sprintf('\\x%02X', ord($m[0])), $s);
    return strlen($out) > 200 ? substr($out, 0, 197) . '...' : $out;
}

/** @return array<string,array{css:string[], fonts:int}> */
function iconpackRootCandidates(array $entries): array {
    $css = []; $fonts = [];
    foreach ($entries as $e) {
        if ($e['dir']) continue;
        $p = $e['path'];
        if (preg_match('#(^|/)(__MACOSX|\.[^/]*)(/|$)#', $p)) continue;
        if (preg_match('#^(?:(.*)/)?css/([A-Za-z0-9._-]+\.css)$#', $p, $m)) {
            $root = $m[1];
            if (substr_count($root, '/') + ($root === '' ? 0 : 1) <= ICONPACK_MAX_DEPTH) $css[$root][] = $p;
        } elseif (preg_match('#^(?:(.*)/)?webfonts/[A-Za-z0-9._-]+\.(woff2|woff|ttf|otf)$#i', $p, $m)) {
            $fonts[$m[1]] = ($fonts[$m[1]] ?? 0) + 1;
        }
    }
    $out = [];
    foreach ($css as $root => $files) {
        if (!empty($fonts[$root])) $out[$root] = ['css' => $files, 'fonts' => $fonts[$root]];
    }
    return $out;
}

function iconpackPeek(string $source, array $entry, int $bytes = 512): string {
    if ($entry['abs'] !== null) {
        $fh = @fopen($entry['abs'], 'rb');
        if (!$fh) return '';
        $s = (string)fread($fh, $bytes);
        fclose($fh);
        return $s;
    }
    $zip = new ZipArchive();
    if ($zip->open($source, ZipArchive::RDONLY) !== true) return '';
    $fh = $zip->getStreamIndex((int)$entry['index']);
    $s = $fh ? (string)fread($fh, $bytes) : '';
    if ($fh) fclose($fh);
    $zip->close();
    return $s;
}

function iconpackCssHeader(string $head): ?array {
    if (!preg_match('#\A\xEF?\xBB?\xBF?\s*/\*!?[\s*]*Font Awesome (Free|Pro) (\d{1,3})\.(\d{1,3})\.(\d{1,4}) by @fontawesome#', $head, $m)) return null;
    return ['edition' => strtolower($m[1]), 'version' => $m[2] . '.' . $m[3] . '.' . $m[4], 'major' => (int)$m[2]];
}

function iconpackImport(string $source, array $opts = []): array {
    $report = ['ok' => false, 'error' => null, 'detail' => '', 'id' => null, 'already' => false, 'repaired' => false, 'root' => null,
               'edition' => null, 'version' => null, 'styles' => 0, 'bytes' => 0,
               'kept' => [], 'skipped' => [], 'skipped_notes' => [], 'refused' => []];
    $fail = function (string $code, string $detail = '', ?string $path = null) use (&$report): array {
        $report['ok'] = false;
        $report['error'] = $code;
        $report['detail'] = $detail;
        if ($path !== null) $report['refused'][] = ['path' => $path, 'why' => $code, 'detail' => $detail];
        return $report;
    };

    $store = iconpackDir();
    if (!is_dir($store) && !@mkdir($store, 0775, true) && !is_dir($store)) return $fail('store_not_writable', $store);
    if (!is_writable($store)) return $fail('store_not_writable', $store);
    iconpackSweepTemp();
    if (count(iconpackInstalledIds()) >= ICONPACK_MAX_PACKAGES) return $fail('too_many_packages', (string)ICONPACK_MAX_PACKAGES);

    $list = iconpackListSource($source);
    if (!$list['ok']) return $fail((string)$list['error'], (string)($list['detail'] ?? ''));
    $entries = $list['entries'];

    $cands = iconpackRootCandidates($entries);
    $byPath = [];
    foreach ($entries as $e) $byPath[$e['path']] = $e;
    $roots = [];
    foreach ($cands as $root => $c) {
        foreach ($c['css'] as $cssPath) {
            if (iconpackCssHeader(iconpackPeek($source, $byPath[$cssPath])) !== null) { $roots[] = $root; break; }
        }
    }
    if (!$roots) return $fail('no_root');
    if (count($roots) > 1) return $fail('two_roots', implode(' | ', array_map(fn($r) => $r === '' ? '/' : $r, $roots)));
    $root = $roots[0];
    $report['root'] = $root;
    $prefix = $root === '' ? '' : $root . '/';

    $kept = [];
    $seen = [];
    $skippedCount = [];
    $total = 0;
    foreach ($entries as $e) {
        if ($e['dir']) continue;
        $p = $e['path'];
        if ($prefix !== '' && !str_starts_with($p, $prefix)) { iconpackCountSkip($skippedCount, $p, $root, 'outside'); continue; }
        $rel = substr($p, strlen($prefix));
        $kind = iconpackKeptKind($rel);
        if ($kind === null) { iconpackCountSkip($skippedCount, $rel, '', 'not_kept'); continue; }
        if (isset($seen['x' . $rel])) return $fail('duplicate', $rel, $rel);
        if (isset($seen['i' . strtolower($rel)])) return $fail('case_collision', $rel, $rel);
        $seen['x' . $rel] = true; $seen['i' . strtolower($rel)] = true;
        if (!empty($e['encrypted'])) return $fail('encrypted', $rel, $rel);
        $cap = ['css' => ICONPACK_MAX_CSS_BYTES, 'font' => ICONPACK_MAX_FONT_BYTES,
                'metadata' => ICONPACK_MAX_META_BYTES, 'license' => ICONPACK_MAX_LICENSE_BYTES][$kind];
        if ($e['size'] > $cap) {
            if ($kind === 'metadata' || $kind === 'license') {
                $report['skipped_notes'][] = ['path' => $rel, 'why' => 'too_large', 'bytes' => $e['size']];
                iconpackCountSkip($skippedCount, $rel, '', 'too_large');
                continue;
            }
            return $fail('file_too_large', $rel . ' (' . $e['size'] . ' B)', $rel);
        }
        if ($e['size'] > ICONPACK_RATIO_FLOOR && $e['comp'] > 0 && $e['size'] / $e['comp'] > ICONPACK_MAX_RATIO) {
            return $fail('ratio', $rel . ' (' . round($e['size'] / $e['comp']) . ':1)', $rel);
        }
        $total += $e['size'];
        $kept[$rel] = $e + ['kind' => $kind, 'rel' => $rel];
    }
    $lic = array_values(array_filter(array_keys($kept), fn($r) => $kept[$r]['kind'] === 'license'));
    foreach (array_slice($lic, 1) as $extra) { unset($kept[$extra]); iconpackCountSkip($skippedCount, $extra, '', 'not_kept'); }
    if (count($kept) > ICONPACK_MAX_KEPT_FILES) return $fail('too_many_files', (string)count($kept));
    if ($total > ICONPACK_MAX_TOTAL_BYTES) return $fail('total_too_large', (string)$total);
    $free = @disk_free_space($store);
    if ($free !== false && $free < $total + 52428800) return $fail('disk_full', (string)(int)$free);
    ksort($skippedCount);
    $report['skipped'] = $skippedCount;

    $tmp = $store . DIRECTORY_SEPARATOR . '.tmp-' . bin2hex(random_bytes(6));
    if (!@mkdir($tmp, 0775) || !@mkdir($tmp . '/css', 0775) || !@mkdir($tmp . '/webfonts', 0775) || !@mkdir($tmp . '/metadata', 0775)) {
        iconpackRemoveTree($tmp);
        return $fail('store_not_writable', $store);
    }
    $zip = null;
    if ($list['kind'] === 'zip') {
        $zip = new ZipArchive();
        if ($zip->open($source, ZipArchive::RDONLY) !== true) { iconpackRemoveTree($tmp); return $fail('zip_open'); }
    }
    try {
        foreach ($kept as $rel => $e) {
            $dest = $tmp . '/' . ($e['kind'] === 'license' ? 'LICENSE.txt' : $rel);
            $in = $zip ? $zip->getStreamIndex((int)$e['index']) : @fopen((string)$e['abs'], 'rb');
            $out = @fopen($dest, 'xb');
            if (!$in || !$out) { if ($in) fclose($in); if ($out) fclose($out); throw new RuntimeException('write_failed|' . $rel); }
            $limit = (int)$e['size']; $got = 0;
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) break;
                $got += strlen($chunk);
                if ($got > $limit) { fclose($in); fclose($out); throw new RuntimeException('size_mismatch|' . $rel); }
                fwrite($out, $chunk);
            }
            fclose($in); fclose($out);
            if ($got !== $limit) throw new RuntimeException('size_mismatch|' . $rel);
            $kept[$rel]['dest'] = $dest;
        }
    } catch (RuntimeException $x) {
        if ($zip) $zip->close();
        iconpackRemoveTree($tmp);
        [$code, $path] = explode('|', $x->getMessage(), 2) + [1 => ''];
        return $fail($code, $path, $path);
    }
    if ($zip) $zip->close();

    $a = iconpackAnalyse($tmp, $kept);
    if (!$a['ok']) {
        iconpackRemoveTree($tmp);
        return $fail((string)$a['error'], (string)($a['detail'] ?? ''), $a['path'] ?? null);
    }
    foreach ($a['notes'] as $nt) $report['skipped_notes'][] = $nt;

    $files = [];
    $hashCtx = hash_init('sha256');
    $keptRels = array_keys($kept);
    sort($keptRels, SORT_STRING);
    foreach ($keptRels as $rel) {
        $e = $kept[$rel];
        if (!empty($a['drop'][$rel])) { @unlink($e['dest']); continue; }
        $stored = $e['kind'] === 'license' ? 'LICENSE.txt' : $rel;
        $sha = hash_file('sha256', $e['dest']);
        $files[$stored] = ['bytes' => (int)filesize($e['dest']), 'sha256' => $sha, 'kind' => $e['kind']];
        hash_update($hashCtx, $stored . "\0" . $sha . "\n");
    }
    $hash = hash_final($hashCtx);
    $id = 'fa-' . $a['edition'] . '-' . $a['version'] . '-' . substr($hash, 0, 8);
    $final = $store . DIRECTORY_SEPARATOR . $id;
    $report['edition'] = $a['edition'];
    $report['version'] = $a['version'];
    $report['styles'] = count($a['styles']);
    $report['id'] = $id;
    foreach ($files as $rel => $f) { $report['kept'][] = ['path' => $rel, 'bytes' => $f['bytes']]; $report['bytes'] += $f['bytes']; }
    $stands = is_dir($final);
    if ($stands && iconpackVerify($id)['ok']) {
        iconpackRemoveTree($tmp);
        $report['ok'] = true;
        $report['already'] = true;
        return $report;
    }
    $names = $a['names'];
    $manifest = [
        'format'       => ICONPACK_FORMAT,
        'id'           => $id,
        'vendor'       => 'fontawesome',
        'edition'      => $a['edition'],
        'version'      => $a['version'],
        'major'        => $a['major'],
        'hash'         => $hash,
        'root'         => $root,
        'source'       => ['kind' => (string)($opts['kind'] ?? 'cli'), 'name' => mb_substr((string)($opts['name'] ?? basename($source)), 0, 200)],
        'installed_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'installed_by' => mb_substr((string)($opts['by'] ?? 'cli'), 0, 64),
        'core'         => $a['core'],
        'families'     => $a['families'],
        'styles'       => $a['styles'],
        'aux'          => $a['aux'],
        'files'        => $files,
        'bytes'        => $report['bytes'],
        'icons'        => ['names' => count($names), 'glyphs' => count(array_unique($names)), 'file' => 'names.json'],
        'present'      => iconpackPresence($names, iconpackIndexTrusted($a['edition'], $a['metadata']) ? $a['index'] : null),
        'metadata'     => $a['metadata'],
        'license'      => isset($files['LICENSE.txt']) ? 'LICENSE.txt' : null,
        'report'       => ['skipped' => $skippedCount, 'notes' => $report['skipped_notes']],
    ];
    $report['metadata'] = $a['metadata'];
    $okNames = @file_put_contents($tmp . '/names.json', json_encode(['format' => ICONPACK_FORMAT, 'names' => $names], JSON_UNESCAPED_SLASHES)) !== false;
    $flagsJ = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $okIdx = $a['index'] === null || @file_put_contents($tmp . '/index.json', json_encode($a['index'], $flagsJ)) !== false;
    $okEmo = $a['emoji'] === null || @file_put_contents($tmp . '/emoji.json', json_encode($a['emoji'], $flagsJ)) !== false;
    $okCat = $a['catalog'] === null || @file_put_contents($tmp . '/catalog.json', json_encode($a['catalog'], $flagsJ)) !== false;
    $okMan = @file_put_contents($tmp . '/manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) !== false;
    $whole = $okNames && $okIdx && $okEmo && $okCat && $okMan;
    $trash = $whole && $stands ? $store . DIRECTORY_SEPARATOR . '.trash-' . bin2hex(random_bytes(6)) : null;
    if ($trash !== null && !@rename($final, $trash)) $whole = false;
    if (!$whole || !@rename($tmp, $final)) {
        iconpackRemoveTree($tmp);
        if ($trash !== null && !is_dir($final)) @rename($trash, $final);
        if (is_dir($final) && !$stands) { $report['ok'] = true; $report['already'] = true; return $report; }
        return $fail('write_failed', $id);
    }
    if ($trash !== null) iconpackRemoveTree($trash);
    iconpackManifest($id, true);
    $report['ok'] = true;
    $report['repaired'] = $stands;
    return $report;
}

function iconpackCountSkip(array &$count, string $rel, string $root, string $why): void {
    $first = str_contains($rel, '/') ? substr($rel, 0, (int)strpos($rel, '/') + 1) : $rel;
    $key = ($why === 'outside' ? 'outside:' : ($why === 'too_large' ? 'too_large:' : '')) . $first;
    $count[$key] = ($count[$key] ?? 0) + 1;
}

function iconpackAnalyse(string $dir, array $kept): array {
    $bad = fn(string $code, string $detail, ?string $path = null) => ['ok' => false, 'error' => $code, 'detail' => $detail, 'path' => $path];
    $fonts = []; $cssFiles = []; $meta = []; $notes = []; $drop = [];
    foreach ($kept as $rel => $e) {
        if ($e['kind'] === 'font') $fonts[basename($rel)] = $rel;
        elseif ($e['kind'] === 'css') $cssFiles[$rel] = $e['dest'];
        elseif ($e['kind'] === 'metadata') $meta[$rel] = $e['dest'];
    }
    foreach ($fonts as $base => $rel) {
        $why = iconpackFontProblem($kept[$rel]['dest'], strtolower(pathinfo($base, PATHINFO_EXTENSION)));
        if ($why !== null) return $bad('font_magic', $rel . ': ' . $why, $rel);
    }
    foreach ($kept as $rel => $e) {
        if ($e['kind'] !== 'license') continue;
        $t = (string)@file_get_contents($e['dest']);
        if ($t === '' || str_contains($t, "\0") || !mb_check_encoding($t, 'UTF-8')) {
            $drop[$rel] = true;
            $notes[] = ['path' => $rel, 'why' => 'not_text'];
        }
    }
    $headers = []; $parsed = [];
    foreach ($cssFiles as $rel => $path) {
        $css = (string)@file_get_contents($path);
        if (!mb_check_encoding($css, 'UTF-8')) return $bad('css_encoding', $rel, $rel);
        $h = iconpackCssHeader(substr($css, 0, 600));
        if ($h === null) return $bad('css_not_fa', $rel, $rel);
        $headers[$rel] = $h;
        $why = iconpackCssProblem($css, $fonts);
        if ($why !== null) return $bad($why[0], $rel . ': ' . $why[1], $rel);
        $rules = iconpackCssRules($css);
        if ($rules === null) return $bad('css_unparsable', $rel, $rel);
        $parsed[$rel] = ['rules' => $rules, 'bytes' => strlen($css)];
    }
    if (!$headers) return $bad('no_root', '');
    $editions = array_unique(array_map(fn($h) => $h['edition'] . ' ' . $h['version'], $headers));
    if (count($editions) > 1) {
        $firstEd = reset($editions);
        $odd = (string)array_key_first(array_filter($headers, fn($h) => $h['edition'] . ' ' . $h['version'] !== $firstEd));
        return $bad('css_mixed_versions', implode(', ', $editions), $odd);
    }
    $h0 = reset($headers);
    if (!in_array($h0['major'], [6, 7], true)) return $bad('major_unsupported', $h0['version']);

    $byKey = [];
    $aux = [];
    $core = null;
    foreach (array_keys($parsed) as $rel) {
        $key = (string)preg_replace('/(\.min)?\.css$/', '', basename($rel));
        if ($key === 'fontawesome' || $key === 'all') { $byKey['@' . $key][] = $rel; continue; }
        if (preg_match('/^(v4-shims|v4-font-face|v5-font-face|svg|svg-with-js|conflict-detection|custom-icons)$/', $key)) {
            $aux[] = $rel;
            $drop[$rel] = true;
            $notes[] = ['path' => $rel, 'why' => str_starts_with($key, 'svg') ? 'svg_build' : 'compat'];
            continue;
        }
        $byKey[$key][] = $rel;
    }
    $pick = fn(array $rels) => array_values(array_filter($rels, fn($r) => str_ends_with($r, '.min.css')))[0] ?? $rels[0];
    if (isset($byKey['@fontawesome'])) $core = ['kind' => 'fontawesome', 'file' => $pick($byKey['@fontawesome'])];
    elseif (isset($byKey['@all'])) $core = ['kind' => 'all', 'file' => $pick($byKey['@all'])];
    else return $bad('no_core', '');
    $allRel = isset($byKey['@all']) ? $pick($byKey['@all']) : null;
    $coreRules = $parsed[$core['file']]['rules'];
    $allRules = $allRel !== null ? $parsed[$allRel]['rules'] : [];

    foreach (['@fontawesome', '@all'] as $k) foreach ($byKey[$k] ?? [] as $rel) {
        $problem = iconpackRulesReach($parsed[$rel]['rules']);
        if ($problem !== null) return $bad('css_not_icons', $rel . ': ' . $problem, $rel);
    }

    $families = iconpackFamiliesFrom(array_merge($coreRules, $allRules));
    $coreVars = iconpackRootVars(array_merge($coreRules, $allRules));
    $coreFaces = iconpackFaces(array_merge($coreRules, $allRules));
    $coreClasses = iconpackClassSet(array_merge($coreRules, $allRules));
    $coreNames = iconpackNames(array_merge($coreRules, $allRules));

    $styles = [];
    $facesSeen = [];
    foreach ($coreFaces as $f) $facesSeen[$f['family'] . '|' . $f['weight']] = $f['srcs'];
    $allFamilies = $families;
    foreach ($byKey as $key => $rels) {
        if ($key[0] !== '@') foreach ($rels as $oneRel) $allFamilies += iconpackFamiliesFrom($parsed[$oneRel]['rules']);
    }
    $leaveOut = function (array $rels, string $why) use (&$aux, &$drop, &$notes): void {
        foreach ($rels as $r) { $aux[] = $r; $drop[$r] = true; $notes[] = ['path' => $r, 'why' => $why]; }
    };
    foreach ($byKey as $key => $rels) {
        if ($key[0] === '@') continue;
        $rel = $pick($rels);
        $info = iconpackStyleFromKey((string)$key);
        if ($info === null) { $leaveOut($rels, 'not_a_style'); continue; }
        foreach ($rels as $oneRel) {
            $problem = iconpackRulesReach($parsed[$oneRel]['rules']);
            if ($problem !== null) return $bad('css_not_icons', $oneRel . ': ' . $problem, $oneRel);
            $problem = iconpackStyleRulesProblem($parsed[$oneRel]['rules'], $info, $coreVars, $coreNames);
            if ($problem !== null) return $bad('css_global_rule', $oneRel . ': ' . $problem, $oneRel);
        }
        $rules = $parsed[$rel]['rules'];
        $faces = iconpackFaces($rules);
        if (count($faces) !== 1) { $leaveOut($rels, 'not_a_style'); continue; }
        $face = $faces[0];
        if ($face['weight'] !== $info['weight']) return $bad('css_face_conflict', $rel . ': weight ' . $face['weight'] . ' for ' . $info['style'], $rel);
        $claimed = $allFamilies[$face['family']] ?? null;
        if ($claimed !== null && $claimed !== $info['family']) {
            return $bad('css_face_conflict', $rel . ': "' . $face['family'] . '" is the ' . $claimed . ' family', $rel);
        }
        $fk = $face['family'] . '|' . $face['weight'];
        if (isset($facesSeen[$fk]) && $facesSeen[$fk] !== $face['srcs']) {
            return $bad('css_face_conflict', $rel . ': "' . $face['family'] . '" ' . $face['weight'] . ' is already drawn by other font files', $rel);
        }
        $facesSeen[$fk] = $face['srcs'];
        $own = iconpackClassSet($rules);
        $classesAll = $own + $coreClasses;
        if (($info['family'] !== 'classic' && $info['family'] !== 'brands' && !isset($classesAll['fa-' . $info['family']]))
            || ($info['family'] !== 'brands' && !isset($classesAll['fa-' . $info['style']]))) {
            $leaveOut($rels, 'no_family_class'); continue;
        }
        $fontBytes = 0; $fontList = [];
        foreach ($face['srcs'] as $src) {
            $fr = 'webfonts/' . $src;
            $fontList[] = $fr;
            if ($fontBytes === 0 && isset($kept[$fr])) $fontBytes = (int)filesize($kept[$fr]['dest']);
        }
        $inAll = false;
        foreach (iconpackFaces($allRules) as $af) {
            if ($af['family'] === $face['family'] && $af['weight'] === $face['weight'] && $af['srcs'] === $face['srcs']) { $inAll = true; break; }
        }
        $styles[$key] = [
            'key' => $key, 'label' => $info['label'], 'family' => $info['family'], 'style' => $info['style'],
            'weight' => $info['weight'], 'font_family' => $face['family'], 'classes' => $info['classes'],
            'file' => $rel, 'files' => array_values($rels), 'fonts' => $fontList,
            'css_bytes' => $parsed[$rel]['bytes'], 'font_bytes' => $fontBytes,
            'in_all' => $inAll, 'layers' => iconpackLayers(array_merge($rules, $coreRules), $info, $own) ? 2 : 1,
        ];
    }
    foreach (iconpackFaces($allRules) as $af) {
        $fam = $families[$af['family']] ?? null;
        if ($fam === null) continue;
        $style = array_search($af['weight'], iconpackStyleWeights(), true);
        if ($style === false) continue;
        $key = iconpackStyleKey($fam, $fam === 'brands' ? 'regular' : (string)$style);
        if (isset($styles[$key])) continue;
        $info = iconpackStyleFromKey($key);
        if ($info === null) continue;
        $styles[$key] = ['key' => $key, 'label' => $info['label'], 'family' => $info['family'], 'style' => $info['style'],
                         'weight' => $info['weight'], 'font_family' => $af['family'], 'classes' => $info['classes'],
                         'file' => null, 'files' => [], 'fonts' => array_map(fn($s) => 'webfonts/' . $s, $af['srcs']),
                         'css_bytes' => 0, 'font_bytes' => isset($kept['webfonts/' . ($af['srcs'][0] ?? '')]) ? (int)filesize($kept['webfonts/' . $af['srcs'][0]]['dest']) : 0,
                         'in_all' => true, 'layers' => iconpackLayers($allRules, $info, []) ? 2 : 1];
    }
    if ($core['kind'] === 'all' && !isset($styles['solid'])) return $bad('no_core', 'solid');
    if ($core['kind'] === 'fontawesome' && (!isset($styles['solid']) || $styles['solid']['file'] === null)) return $bad('no_core', 'solid.css');
    uasort($styles, 'iconpackStyleOrder');

    $names = iconpackNames($coreRules);
    if (isset($styles['brands']['file'])) $names += iconpackNames($parsed[$styles['brands']['file']]['rules']);
    if ($allRel !== null && $allRel !== $core['file']) $names += iconpackNames($allRules);
    if (count($names) < 10) return $bad('css_no_icons', $core['file'], $core['file']);
    ksort($names, SORT_STRING);

    $famOut = [];
    foreach ($styles as $s) $famOut[$s['family']] = $s['font_family'];
    ksort($famOut);
    $index = iconpackIndexBuild($meta, $names);
    return ['ok' => true, 'edition' => $h0['edition'], 'version' => $h0['version'], 'major' => $h0['major'],
            'core' => $core, 'families' => $famOut, 'styles' => array_values($styles),
            'aux' => array_values(array_unique($aux)), 'names' => $names,
            'metadata' => $index['summary'], 'index' => $index['index'], 'emoji' => $index['emoji'], 'catalog' => $index['catalog'],
            'notes' => $notes, 'drop' => $drop];
}

function iconpackStyleOrder(array $a, array $b): int {
    $rank = fn(array $s) => $s['family'] === 'classic' ? 0 : ($s['family'] === 'brands' ? 1 : 2);
    return [$rank($a), $rank($a) === 2 ? $a['family'] : '', -$a['weight']] <=> [$rank($b), $rank($b) === 2 ? $b['family'] : '', -$b['weight']];
}
