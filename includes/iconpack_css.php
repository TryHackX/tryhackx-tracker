<?php

function iconpackFontProblem(string $path, string $ext): ?string {
    $size = (int)@filesize($path);
    $fh = @fopen($path, 'rb');
    if (!$fh) return 'unreadable';
    $head = (string)fread($fh, 12);
    fclose($fh);
    if (strlen($head) < 12) return 'too short';
    $sig = substr($head, 0, 4);
    $want = ['woff2' => ['wOF2'], 'woff' => ['wOFF'], 'ttf' => ["\x00\x01\x00\x00", 'true'], 'otf' => ['OTTO']][$ext] ?? [];
    if (!in_array($sig, $want, true)) return 'not a ' . strtoupper($ext) . ' file';
    if ($ext === 'woff2' || $ext === 'woff') {
        $claimed = unpack('N', substr($head, 8, 4))[1];
        if ($claimed !== $size) return 'its header says ' . $claimed . ' bytes, the file has ' . $size;
    }
    return null;
}

function iconpackCssPlain(string $css, bool $strings): ?string {
    $plain = preg_replace_callback('~/\*[^*]*+(?:\*(?!/)[^*]*+)*+\*/|"(?:[^"\\\\\r\n\f]++|\\\\(?:\r\n|.))*+"|\'(?:[^\'\\\\\r\n\f]++|\\\\(?:\r\n|.))*+\'|["\']|/\*~s',
        fn($m) => strlen($m[0]) < 2 || $m[0] === '/*' ? "\0" : ($m[0][0] === '/' ? ' ' : ($strings ? $m[0] : '""')), $css);
    return $plain === null || str_contains($plain, "\0") ? null : $plain;
}

function iconpackCssProblem(string $css, array $fonts): ?array {
    $low = strtolower($css);
    foreach (['@import' => 'css_import', 'expression(' => 'css_forbidden', 'javascript:' => 'css_forbidden',
              'vbscript:' => 'css_forbidden', '-moz-binding' => 'css_forbidden', 'behavior' => 'css_forbidden',
              'behaviour' => 'css_forbidden', '@namespace' => 'css_forbidden', 'image-set(' => 'css_url_external'] as $needle => $code) {
        if (str_contains($low, $needle)) return [$code, $needle];
    }
    $plain = iconpackCssPlain($css, false);
    if ($plain === null) return ['css_forbidden', 'a comment or a string that does not end'];
    if (str_contains($plain, '\\')) return ['css_forbidden', 'an escape outside a string'];
    $n = substr_count($low, 'url(');
    preg_match_all('/url\(\s*(["\']?)([^"\')\s]*)\1\s*\)/i', $css, $m);
    if (count($m[2]) !== $n) return ['css_url_external', 'a url() this check cannot read'];
    foreach ($m[2] as $u) {
        if (!preg_match('#^\.\./webfonts/([A-Za-z0-9._-]+)$#', $u, $um)) return ['css_url_external', $u];
        if (!isset($fonts[$um[1]])) return ['css_url_missing', $u];
    }
    return null;
}

function iconpackCssRules(string $css): ?array {
    $css = iconpackCssPlain($css, true);
    if ($css === null) return null;
    $rules = []; $stack = []; $buf = '';
    $len = strlen($css);
    for ($i = 0; $i < $len; $i++) {
        $run = strcspn($css, "\"'{};", $i);
        if ($run > 0) { $buf .= substr($css, $i, $run); $i += $run; if ($i >= $len) break; }
        $c = $css[$i];
        if ($c === '"' || $c === "'") {
            $j = $i + 1;
            while ($j < $len && $css[$j] !== $c) { if ($css[$j] === '\\') $j++; $j++; }
            if ($j >= $len) return null;
            $buf .= substr($css, $i, $j - $i + 1);
            $i = $j;
            continue;
        }
        if ($c === '{') {
            if ($stack && end($stack)[0] === 'rule') return null;
            $prelude = trim($buf); $buf = '';
            $container = (bool)preg_match('/^@(media|supports|layer|container|-?[a-z-]*keyframes|document)\b/i', $prelude);
            $stack[] = [$container ? 'container' : 'rule', $prelude];
            continue;
        }
        if ($c === '}') {
            if (!$stack) return null;
            [$kind, $prelude] = array_pop($stack);
            if ($kind === 'rule') {
                $at = [];
                foreach ($stack as $s) $at[] = $s[1];
                $rules[] = ['prelude' => $prelude, 'body' => trim($buf), 'at' => $at];
            } elseif (trim($buf) !== '') {
                return null;
            }
            $buf = '';
            continue;
        }
        if ($c === ';' && (!$stack || end($stack)[0] === 'container')) {
            $at = [];
            foreach ($stack as $s) $at[] = $s[1];
            if (trim($buf) !== '') $rules[] = ['prelude' => trim($buf), 'body' => null, 'at' => $at];
            $buf = '';
            continue;
        }
        $buf .= $c;
    }
    if ($stack || trim($buf) !== '') return null;
    return $rules;
}

function iconpackRulesReach(array $rules): ?string {
    $say = fn(string $what) => iconpackPrintable(mb_substr($what, 0, 60));
    $name = '\.(?:sr-only(?:-focusable)?|fa(?:-[a-z0-9]+)*|fa(?:b|d|[a-z]{0,4}(?:sb|[srlt])))(?![a-z0-9_-])';
    $part = '(?:(?:' . $name . ')+|:is\(' . $name . '(?:\s*,\s*' . $name . ')*\))(?:::?(?:before|after)|:not\(:focus\))*';
    $own = '/^' . $part . '(?:(?:\s+|\s*>\s*)' . $part . ')*(?:\s*>\s*li)?$/';
    foreach ($rules as $r) {
        $pre = (string)$r['prelude'];
        if ($r['body'] === null) {
            if (!$r['at'] && preg_match('/^@charset\s+"utf-8"$/i', $pre)) continue;
            return $say($pre);
        }
        $frames = false;
        foreach ($r['at'] as $at) {
            $here = (bool)preg_match('/^@(?:-webkit-)?keyframes\s+fa-[a-z0-9-]+$/i', $at);
            if (!$here && !preg_match('/^@(?:media|supports)\b/i', $at)) return $say($at);
            $frames = $frames || $here;
        }
        if ($frames) {
            foreach (iconpackCssSplit($pre, ',') as $step) if (!preg_match('/^(?:from|to|\d+(?:\.\d+)?%)$/i', $step)) return $say($pre);
            continue;
        }
        if (strtolower($pre) === '@font-face') continue;
        $sels = iconpackCssSplit($pre, ',');
        if ($sels && !array_diff($sels, [':root', ':host'])) {
            foreach (iconpackCssDecls($r['body']) as [$p]) if (!str_starts_with($p, '--fa-')) return $say($pre . '{' . $p . '}');
            continue;
        }
        foreach ($sels ?: [''] as $sel) if (!preg_match($own, $sel)) return $say($sel);
    }
    return null;
}

function iconpackCssSplit(string $s, string $sep): array {
    $out = []; $buf = ''; $depth = 0; $q = null;
    $len = strlen($s);
    for ($i = 0; $i < $len; $i++) {
        $c = $s[$i];
        if ($q !== null) {
            $buf .= $c;
            if ($c === '\\' && $i + 1 < $len) { $buf .= $s[++$i]; continue; }
            if ($c === $q) $q = null;
            continue;
        }
        if ($c === '"' || $c === "'") { $q = $c; $buf .= $c; continue; }
        if ($c === '(' || $c === '[') $depth++;
        if ($c === ')' || $c === ']') $depth = max(0, $depth - 1);
        if ($c === $sep && $depth === 0) { $out[] = trim($buf); $buf = ''; continue; }
        $buf .= $c;
    }
    if (trim($buf) !== '') $out[] = trim($buf);
    return $out;
}

function iconpackCssDecls(?string $body): array {
    $out = [];
    foreach (iconpackCssSplit((string)$body, ';') as $d) {
        $p = strpos($d, ':');
        if ($p === false) continue;
        $out[] = [strtolower(trim(substr($d, 0, $p))), trim(substr($d, $p + 1))];
    }
    return $out;
}

function iconpackCssString(string $v): ?string {
    $v = trim($v);
    if (strlen($v) < 2 || ($v[0] !== '"' && $v[0] !== "'") || substr($v, -1) !== $v[0]) return null;
    $inner = substr($v, 1, -1);
    return (string)preg_replace_callback('/\\\\([0-9a-fA-F]{1,6})\s?|\\\\(.)/s', function ($m) {
        if (($m[1] ?? '') !== '') {
            $ch = mb_chr((int)hexdec($m[1]), 'UTF-8');
            return $ch === false ? '' : $ch;
        }
        return $m[2];
    }, $inner);
}

function iconpackRootVars(array $rules): array {
    $out = [];
    foreach ($rules as $r) {
        if ($r['body'] === null || $r['at']) continue;
        $sels = iconpackCssSplit($r['prelude'], ',');
        if (!$sels || array_diff($sels, [':root', ':host'])) continue;
        foreach (iconpackCssDecls($r['body']) as [$p, $v]) if (str_starts_with($p, '--')) $out[$p] = $v;
    }
    return $out;
}

function iconpackFamiliesFrom(array $rules): array {
    $vars = iconpackRootVars($rules);
    $out = [];
    foreach ($vars as $name => $value) {
        if (!preg_match('/^--fa-(?:style-)?family-([a-z0-9-]+)$/', $name, $m)) continue;
        $str = iconpackCssString($value);
        if ($str === null && preg_match('/^var\(\s*(--[a-z0-9-]+)\s*\)$/', $value, $vm) && isset($vars[$vm[1]])) $str = iconpackCssString($vars[$vm[1]]);
        if ($str !== null && $str !== '') $out[$str] = $m[1];
    }
    return $out;
}

function iconpackFaces(array $rules): array {
    $out = [];
    foreach ($rules as $r) {
        if ($r['body'] === null || strtolower($r['prelude']) !== '@font-face') continue;
        $family = ''; $weight = 400; $srcs = [];
        foreach (iconpackCssDecls($r['body']) as [$p, $v]) {
            if ($p === 'font-family') $family = (string)(iconpackCssString($v) ?? trim($v));
            elseif ($p === 'font-weight') $weight = (int)(is_numeric($v) ? $v : ($v === 'bold' ? 700 : 400));
            elseif ($p === 'src') {
                preg_match_all('/url\(\s*(["\']?)\.\.\/webfonts\/([A-Za-z0-9._-]+)\1\s*\)/i', $v, $m);
                $srcs = $m[2];
            }
        }
        $out[] = ['family' => $family, 'weight' => $weight, 'srcs' => $srcs];
    }
    return $out;
}

function iconpackClassSet(array $rules): array {
    $out = [];
    foreach ($rules as $r) {
        if ($r['body'] === null || str_starts_with($r['prelude'], '@')) continue;
        if (preg_match_all('/\.(-?[_a-zA-Z][_a-zA-Z0-9-]*)/', $r['prelude'], $m)) foreach ($m[1] as $c) $out[$c] = true;
    }
    return $out;
}

function iconpackNames(array $rules): array {
    $out = [];
    foreach ($rules as $r) {
        if ($r['body'] === null || $r['at'] || !str_contains($r['body'], '--fa')) continue;
        $cp = null;
        foreach (iconpackCssDecls($r['body']) as [$p, $v]) {
            if ($p !== '--fa') continue;
            $s = iconpackCssString($v);
            if ($s !== null && $s !== '' && mb_strlen($s, 'UTF-8') === 1) $cp = dechex(mb_ord($s, 'UTF-8'));
        }
        if ($cp === null) continue;
        $names = [];
        foreach (iconpackCssSplit($r['prelude'], ',') as $sel) {
            if (!preg_match('/^\.fa-([a-z0-9]+(?:-[a-z0-9]+)*)$/', $sel, $m)) { $names = []; break; }
            $names[] = $m[1];
        }
        foreach ($names as $n) $out[$n] = $cp;
    }
    return $out;
}

function iconpackStyleKey(string $family, string $style): string {
    if ($family === 'classic') return $style;
    if ($family === 'brands') return 'brands';
    if ($family === 'duotone' && $style === 'solid') return 'duotone';
    return $family . '-' . $style;
}

function iconpackStyleFromKey(string $key): ?array {
    if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $key)) return null;
    $weights = iconpackStyleWeights();
    if ($key === 'brands') {
        return ['family' => 'brands', 'style' => 'regular', 'weight' => 400, 'label' => 'Brands', 'classes' => 'fa-brands'];
    }
    if ($key === 'duotone') { $family = 'duotone'; $style = 'solid'; }
    elseif (isset($weights[$key])) { $family = 'classic'; $style = $key; }
    else {
        $p = strrpos($key, '-');
        if ($p === false) return null;
        $family = substr($key, 0, $p);
        $style = substr($key, $p + 1);
        if (!isset($weights[$style])) return null;
    }
    $label = ucwords(str_replace('-', ' ', $family === 'classic' ? $style : ($key === 'duotone' ? 'duotone' : $key)));
    $classes = $family === 'classic' ? 'fa-' . $style : 'fa-' . $family . ' fa-' . $style;
    return ['family' => $family, 'style' => $style, 'weight' => $weights[$style], 'label' => $label, 'classes' => $classes];
}

function iconpackStyleRulesProblem(array $rules, array $info, array $coreVars, array $coreNames): ?string {
    $weights = iconpackStyleWeights();
    $own = $info['family'] === 'classic' ? 'fa-classic' : 'fa-' . $info['family'];
    $famToken = $info['family'] === 'classic' ? '(classic|' . implode('|', array_keys($weights)) . ')' : preg_quote($info['family'], '/');
    foreach (iconpackNames($rules) as $name => $cp) {
        if (isset($coreNames[$name]) && $coreNames[$name] !== $cp) return '.fa-' . $name . ' is given another code point';
    }
    foreach ($rules as $r) {
        if ($r['body'] === null) return 'a statement (' . iconpackPrintable(mb_substr($r['prelude'], 0, 40)) . ')';
        $pre = $r['prelude'];
        if (strtolower($pre) === '@font-face') continue;
        $decls = iconpackCssDecls($r['body']);
        if ($decls && !$r['at'] && !array_filter($decls, fn($d) => !in_array($d[0], ['--fa', '--fa--fa'], true))
            && !array_filter(iconpackCssSplit($pre, ','), fn($s) => !preg_match('/^\.fa-[a-z0-9]+(-[a-z0-9]+)*$/', $s))) {
            continue;
        }
        if ($r['at'] && !preg_match('/^@supports\b/i', $r['at'][0])) return 'a rule inside ' . iconpackPrintable(mb_substr($r['at'][0], 0, 40));
        $sels = iconpackCssSplit($pre, ',');
        if ($sels && !array_diff($sels, [':root', ':host'])) {
            foreach (iconpackCssDecls($r['body']) as [$p, $v]) {
                if (!str_starts_with($p, '--')) return ':root sets ' . $p;
                if (isset($coreVars[$p])) {
                    if (trim($coreVars[$p]) !== trim($v)) return ':root changes ' . $p;
                } elseif (!preg_match('/^--fa-(?:style-)?(?:family|font)-' . $famToken . '(?:-|$)/', $p)) {
                    return ':root sets ' . $p;
                }
            }
            continue;
        }
        foreach ($sels as $sel) {
            preg_match_all('/\.(-?[_a-zA-Z][_a-zA-Z0-9-]*)/', $sel, $cm);
            $mine = false;
            foreach ($cm[1] as $c) {
                if ($c === $own || ($c !== 'fa' && preg_match('/^fa[a-z]+$/', $c))) { $mine = true; break; }
            }
            if ($mine) continue;
            if (!preg_match('/^\.fa-(solid|semibold|regular|light|thin)$/', $sel, $sm)) return 'sets ' . iconpackPrintable(mb_substr($sel, 0, 60)) . ' for every icon';
            foreach (iconpackCssDecls($r['body']) as [$p, $v]) {
                if (!in_array($p, ['--fa-style', 'font-weight'], true) || (int)$v !== $weights[$sm[1]] || !ctype_digit(trim($v))) {
                    return 'sets ' . $sel . '{' . $p . ':' . iconpackPrintable(mb_substr($v, 0, 30)) . '} for every icon';
                }
            }
        }
    }
    return null;
}

function iconpackLayers(array $rules, array $info, array $ownClasses): bool {
    $own = 'fa-' . $info['family'];
    foreach ($rules as $r) {
        if ($r['body'] === null || !preg_match('/:{1,2}after/', $r['prelude'])) continue;
        foreach (iconpackCssSplit($r['prelude'], ',') as $sel) {
            if (!preg_match('/:{1,2}after/', $sel)) continue;
            if (preg_match('/\.' . preg_quote($own, '/') . '(?![a-z0-9-])/', $sel)) return true;
            if ($info['family'] !== 'classic' && $info['family'] !== 'brands') {
                foreach (array_keys($ownClasses) as $c) {
                    if (preg_match('/^fa[a-z]+$/', $c) && $c !== 'fa' && preg_match('/\.' . $c . '(?![a-z0-9-])/', $sel)) return true;
                }
            }
        }
    }
    return false;
}
