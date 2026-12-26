<?php
require_once __DIR__ . '/icons.php';

const EMOJI_FA_MODES = ['off', 'fa', 'mixed'];
const EMOJI_FA_SCOPES = ['faces', 'search', 'all'];
const EMOJI_FA_TOKEN_RE = '/:fa-([a-z0-9]+(?:-[a-z0-9]+){0,9})(?:\/([a-z0-9]+(?:-[a-z0-9]+){0,4}))?:/';
const EMOJI_FA_FULL_FAMILIES = ['classic', 'duotone', 'sharp', 'sharp-duotone'];

function emojiDataFile(string $lang): string {
    $lang = preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})?$/', $lang) ? $lang : 'en';
    return is_file(dirname(__DIR__) . '/assets/emoji/emoji-' . $lang . '.json') ? 'assets/emoji/emoji-' . $lang . '.json' : 'assets/emoji/emoji-en.json';
}

function emojiDataUrl(string $base, string $lang): string {
    $rel = emojiDataFile($lang);
    return $base . $rel . assetVer($rel);
}

function emojiDataFiles(string $base): array {
    $out = [];
    foreach (glob(dirname(__DIR__) . '/assets/emoji/emoji-*.json') ?: [] as $ef) {
        if (preg_match('/emoji-([a-z]{2,3}(?:-[a-z0-9]{2,8})?)\.json$/', $ef, $em)) $out[$em[1]] = emojiDataUrl($base, $em[1]);
    }
    return $out;
}

function emojiFaFaces(): array {
    static $d = null;
    if ($d !== null) return $d;
    $j = json_decode((string)@file_get_contents(dirname(__DIR__) . '/assets/emoji/fa-faces.json'), true);
    $d = ['pages' => [], 'tabs' => [], 'faces' => []];
    if (!is_array($j)) return $d;
    $d['pages'] = array_values(array_filter((array)($j['pages'] ?? []), 'is_string'));
    $d['tabs'] = array_filter((array)($j['tabs'] ?? []), 'is_string');
    foreach ((array)($j['faces'] ?? []) as $n => $f) {
        if (is_string($n) && is_array($f) && count($f) >= 5) $d['faces'][$n] = array_map('strval', array_slice($f, 0, 5));
    }
    return $d;
}

function emojiFaSetting(array $cfg): string {
    $v = (string)($cfg['shout_emoji_fa'] ?? 'off');
    return in_array($v, EMOJI_FA_MODES, true) ? $v : 'off';
}

function emojiFaScope(array $cfg): string {
    $v = (string)($cfg['shout_emoji_fa_scope'] ?? 'faces');
    return in_array($v, EMOJI_FA_SCOPES, true) ? $v : 'faces';
}

function emojiFaNameLabel(string $name): string {
    return ucfirst(str_replace('-', ' ', $name));
}

function emojiFaContext(array $cfg): array {
    static $memo = [];
    $key = implode("\0", [emojiFaSetting($cfg), emojiFaScope($cfg), (string)($cfg['shout_emoji_fa_style'] ?? ''), iconLibrary($cfg), iconFaSource($cfg),
                          (string)($cfg['fa_pack'] ?? ''), (string)($cfg['fa_pack_styles'] ?? ''), (string)($cfg['fa_style'] ?? '')]);
    if (isset($memo[$key])) return $memo[$key];
    $ctx = ['available' => false, 'mode' => 'off', 'scope' => 'faces', 'setup' => null, 'loaded' => [], 'style' => null, 'classic' => null,
            'faces' => [], 'known' => false, 'catalog' => false, 'id' => null, 'names' => emojiFaNamesPack($cfg)];
    if (iconLibrary($cfg) !== 'fontawesome') return $memo[$key] = $ctx;
    $setup = iconSetup($cfg);
    $m = $setup['pack'] ?? null;
    if ($setup['source'] !== 'pack' || !is_array($m) || $setup['edition'] !== 'pro') return $memo[$key] = $ctx;
    $ctx['available'] = true;
    $ctx['setup'] = $setup;
    $ctx['id'] = (string)$m['id'];
    $ctx['mode'] = emojiFaSetting($cfg);
    $loaded = array_values(array_map('strval', array_keys($setup['styles'])));
    $ctx['loaded'] = $loaded;
    $want = (string)($cfg['shout_emoji_fa_style'] ?? '');
    $ctx['style'] = ($want !== 'brands' && in_array($want, $loaded, true)) ? $want : (string)$setup['style'];
    $defStyle = (string)($setup['styles'][$ctx['style']]['style'] ?? 'solid');
    $ctx['classic'] = iconpackStyleKey('classic', $defStyle);

    $trusted = iconpackIndexTrusted((string)$m['edition'], $m['metadata'] ?? null);
    $ctx['catalog'] = $trusted && !empty($m['metadata']['index']);
    $ctx['scope'] = $ctx['catalog'] ? emojiFaScope($cfg) : 'faces';
    $idx = $trusted ? iconpackEmojiOf((string)$m['id']) : null;
    $mine = emojiFaFaces()['faces'];
    $faces = [];
    if ($idx !== null) {
        $ctx['known'] = true;
        foreach ($idx['faces'] as $n => $f) {
            if (!is_string($n) || !is_array($f)) continue;
            $has = (array)($idx['sets'][(int)($f[2] ?? -1)] ?? []);
            $faces[$n] = [(string)($f[0] ?? emojiFaNameLabel($n)), array_values(array_filter((array)($f[1] ?? []), 'is_string')),
                          emojiFaVariants($has, $ctx)];
        }
    } else {
        $names = iconpackNamesOf((string)$m['id']);
        $full = array_values(array_filter($loaded, fn($k) => in_array((string)($setup['styles'][$k]['family'] ?? ''), EMOJI_FA_FULL_FAMILIES, true)));
        foreach ($mine as $n => $f) if (isset($names[$n])) $faces[$n] = [emojiFaNameLabel($n), [], emojiFaVariants($full, $ctx)];
    }
    $ctx['faces'] = array_filter($faces, fn($f) => (bool)$f[2]);
    return $memo[$key] = $ctx;
}

function emojiFaVariants(array $has, array $ctx): array {
    $v = array_values(array_intersect((array)$ctx['loaded'], $has));
    if (!$v) return [];
    $first = in_array($ctx['style'], $v, true) ? $ctx['style'] : (in_array($ctx['classic'], $v, true) ? $ctx['classic'] : $v[0]);
    return array_values(array_unique(array_merge([$first], $v)));
}

function emojiFaNamesPack(array $cfg): ?string {
    $id = (string)($cfg['fa_pack'] ?? '');
    if ($id === '' || !iconpackValidId($id)) return null;
    $m = iconpackManifest($id);
    if ($m === null || (string)$m['edition'] !== 'pro' || empty($m['metadata']['index']) || !iconpackIndexTrusted('pro', $m['metadata'] ?? null)) return null;
    return $id;
}

function emojiFaCatalogMap(?string $id): array {
    static $memo = [];
    if ($id === null) return ['icons' => [], 'sets' => []];
    if (isset($memo[$id])) return $memo[$id];
    $c = iconpackCatalogOf($id);
    $out = ['icons' => [], 'sets' => (array)($c['sets'] ?? [])];
    foreach ((array)($c['icons'] ?? []) as $r) {
        if (!is_array($r) || !isset($r[0], $r[4])) continue;
        $n = (string)$r[0];
        $out['icons'][$n] = [is_string($r[1]) && $r[1] !== '' ? $r[1] : iconpackCatalogLabel($n), (int)$r[4]];
    }
    return $memo[$id] = $out;
}

function emojiFaIconOf(string $name, array $ctx): ?array {
    $map = emojiFaCatalogMap($ctx['names'] ?? null);
    if (!isset($map['icons'][$name])) return null;
    [$label, $si] = $map['icons'][$name];
    $drawn = $ctx['available'] && $ctx['id'] === $ctx['names'];
    return ['l' => (string)$label, 'v' => $drawn ? emojiFaVariants((array)($map['sets'][$si] ?? []), $ctx) : []];
}

function emojiFaLabel(string $name, string $lang, array $ctx): string {
    $mine = emojiFaFaces()['faces'][$name] ?? null;
    if ($lang === 'pl' && $mine !== null && $mine[2] !== '') return $mine[2];
    return isset($ctx['faces'][$name]) ? (string)$ctx['faces'][$name][0] : emojiFaNameLabel($name);
}

function emojiFaClasses(array $ctx, string $style): string {
    $cls = (string)($ctx['setup']['styles'][$style]['classes'] ?? '');
    return ($cls !== '' && preg_match('/^fa-[a-z0-9-]+( fa-[a-z0-9-]+)*$/', $cls)) ? $cls : '';
}

function emojiFaTokenHtml(string $token, string $name, ?string $style, array $ctx, string $lang): string {
    $mine = emojiFaFaces()['faces'][$name] ?? null;
    if ($mine !== null || isset($ctx['faces'][$name])) {
        $face = $ctx['mode'] !== 'off' ? ($ctx['faces'][$name] ?? null) : null;
        if ($face !== null) {
            $use = ($style === null || $style === '') ? $face[2][0] : $style;
            $cls = in_array($use, $face[2], true) ? emojiFaClasses($ctx, $use) : '';
            if ($cls !== '') {
                $label = htmlspecialchars(emojiFaLabel($name, $lang, $ctx), ENT_QUOTES, 'UTF-8');
                return '<i class="fae ' . $cls . ' fa-' . $name . '" role="img" aria-label="' . $label . '" title="' . $label . '"></i>';
            }
        }
        if ($mine !== null && $mine[1] !== '') return htmlspecialchars($mine[1], ENT_QUOTES, 'UTF-8');
        return htmlspecialchars('[' . emojiFaLabel($name, $lang, $ctx) . ']', ENT_QUOTES, 'UTF-8');
    }
    $icon = emojiFaIconOf($name, $ctx);
    if ($icon === null) return $token;
    if ($ctx['mode'] !== 'off' && $icon['v']) {
        $use = ($style === null || $style === '') ? $icon['v'][0] : $style;
        $cls = in_array($use, $icon['v'], true) ? emojiFaClasses($ctx, $use) : '';
        if ($cls !== '') {
            $label = htmlspecialchars($icon['l'], ENT_QUOTES, 'UTF-8');
            return '<i class="fai ' . $cls . ' fa-' . $name . '" role="img" aria-label="' . $label . '" title="' . $label . '"></i>';
        }
    }
    return htmlspecialchars('[' . $icon['l'] . ']', ENT_QUOTES, 'UTF-8');
}

function htmlWords(string $html, callable $change, bool $links = true): string {
    $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return $html;
    $literal = $link = 0;
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            if ($part !== '' && $literal === 0 && ($links || $link === 0)) $parts[$i] = $change($part);
        } elseif (preg_match('#^<(/?)(a|code|pre|kbd|textarea|script|style)\b#i', $part, $t)) {
            $step = $t[1] === '/' ? -1 : 1;
            if (strtolower($t[2]) === 'a') $link = max(0, $link + $step);
            else $literal = max(0, $literal + $step);
        }
    }
    return implode('', $parts);
}

function emojiFaRenderHtml(string $html, array $cfg, ?string $lang = null): string {
    if ($html === '' || !str_contains($html, ':fa-')) return $html;
    $ctx = emojiFaContext($cfg);
    $lang ??= langCurrent();
    return htmlWords($html, fn (string $words): string => preg_replace_callback(EMOJI_FA_TOKEN_RE,
        fn ($m) => emojiFaTokenHtml($m[0], $m[1], isset($m[2]) && $m[2] !== '' ? $m[2] : null, $ctx, $lang), $words) ?? $words);
}

function emojiFaClientData(array $cfg, string $lang): array {
    $ctx = emojiFaContext($cfg);
    $out = ['mode' => $ctx['mode'], 'scope' => $ctx['scope'], 'style' => $ctx['style'], 'classic' => $ctx['classic'], 'known' => $ctx['known'],
            'styles' => [], 'pages' => [], 'faces' => []];
    if ($ctx['mode'] === 'off' || !$ctx['faces']) { $out['mode'] = 'off'; return $out; }
    $data = emojiFaFaces();
    foreach ($ctx['setup']['styles'] as $k => $st) {
        if ($k === 'brands' && $ctx['scope'] === 'faces') continue;
        $out['styles'][$k] = ['label' => (string)$st['label'], 'classes' => (string)$st['classes'], 'layers' => (int)($st['layers'] ?? 1)];
    }
    $pageOf = [];
    foreach ($ctx['faces'] as $n => $f) {
        $mine = $data['faces'][$n] ?? null;
        $page = ($mine !== null && in_array($mine[0], $data['pages'], true)) ? $mine[0] : ($data['pages'][count($data['pages']) - 1] ?? 'fa-more');
        $pageOf[$page] = true;
        $en = array_merge([(string)$f[0]], $f[1], $mine !== null ? explode('|', $mine[4]) : []);
        $kw = $lang === 'pl' && $mine !== null ? array_merge([$mine[2]], explode('|', $mine[3]), $en) : $en;
        $kw = array_values(array_unique(array_filter(array_map(fn($w) => trim(mb_strtolower((string)$w, 'UTF-8')), $kw), fn($w) => $w !== '')));
        $out['faces'][] = ['n' => $n, 'p' => $page, 'l' => emojiFaLabel($n, $lang, $ctx), 'k' => implode('|', $kw),
                           'v' => $f[2], 'e' => $mine[1] ?? ''];
    }
    $order = array_flip(array_keys($data['faces']));
    usort($out['faces'], fn($a, $b) => ($order[$a['n']] ?? PHP_INT_MAX) <=> ($order[$b['n']] ?? PHP_INT_MAX) ?: strcmp($a['n'], $b['n']));
    foreach ($data['pages'] as $p) {
        if (!isset($pageOf[$p])) continue;
        $tab = (string)($data['tabs'][$p] ?? '');
        $out['pages'][] = ['id' => $p, 'tab' => isset($ctx['faces'][$tab]) ? $tab : (string)array_key_first(array_filter($out['faces'], fn($x) => $x['p'] === $p))];
    }
    if ($ctx['scope'] !== 'faces') {
        $cat = emojiFaCatalogInfo($ctx);
        $icons = emojiFaCategoryIcons();
        if ($cat === null) $out['scope'] = 'faces';
        else $out['catalog'] = ['v' => $cat['v'], 'n' => $cat['icons'],
                                'cats' => array_map(fn($id) => [$id, emojiFaCategoryLabel($id, $lang), $icons['cats'][$id] ?? []], $cat['ids']),
                                'fallback' => $icons['fallback']];
    }
    return $out;
}

function emojiFaCatalogInfo(array $ctx): ?array {
    if (!$ctx['available'] || !$ctx['catalog'] || $ctx['id'] === null) return null;
    $m = $ctx['setup']['pack'];
    $sum = iconpackCatalogSummary($ctx['id']);
    if ($sum === null) {
        $c = iconpackCatalogOf($ctx['id']);
        if ($c === null) return null;
        $sum = iconpackCatalogSummary($ctx['id']) ?? ['icons' => count($c['icons']), 'categories' => count($c['cats']), 'ids' => $c['cats'], 'bytes' => 0];
    }
    return $sum + ['v' => iconpackCatalogVersion($m)];
}

function emojiFaCategoryLabel(string $id, string $lang): string {
    $key = 'emoji.facat.' . str_replace('-', '_', $id);
    $s = langFor($lang, $key);
    return $s !== $key ? $s : ucfirst(str_replace('-', ' ', $id));
}

const EMOJI_FA_CAT_RUN_MAX = 3;

function emojiFaCategoryIcons(): array {
    static $d = null;
    if ($d !== null) return $d;
    $d = ['cats' => [], 'fallback' => ''];
    $j = json_decode((string)@file_get_contents(dirname(__DIR__) . '/assets/emoji/fa-categories.json'), true);
    if (!is_array($j)) return $d;
    $name = fn($n) => is_string($n) && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+){0,9}$/', $n);
    if ($name($j['fallback'] ?? null)) $d['fallback'] = (string)$j['fallback'];
    foreach ((array)($j['cats'] ?? []) as $id => $run) {
        if (!is_string($id) || !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $id) || !is_array($run)) continue;
        $run = array_values(array_filter($run, $name));
        if ($run && count($run) <= EMOJI_FA_CAT_RUN_MAX) $d['cats'][$id] = array_map('strval', $run);
    }
    return $d;
}

function emojiFaVersion(array $cfg): string {
    $ctx = emojiFaContext($cfg);
    if ($ctx['mode'] === 'off') return 'off';
    $st = array_keys((array)($ctx['setup']['styles'] ?? []));
    return substr(hash('sha256', implode('|', [$ctx['mode'], $ctx['scope'], $ctx['style'], $ctx['id'], implode(',', $st), ICONPACK_CATALOG_FORMAT,
                                             (string)@filemtime(dirname(__DIR__) . '/assets/emoji/fa-faces.json'),
                                             (string)@filemtime(dirname(__DIR__) . '/assets/emoji/fa-categories.json')])), 0, 12);
}

const EMOJI_PICKER_CONTEXTS = ['shout', 'message', 'description', 'bio', 'list', 'comment'];

function emojiPickerFor($raw): ?string {
    if ($raw === null || $raw === '') return 'shout';
    return is_string($raw) && in_array($raw, EMOJI_PICKER_CONTEXTS, true) ? $raw : null;
}

function emojiPickerGate(PDO $db, array $cfg, string $for): ?array {
    $on = static fn(string $fn): bool => function_exists($fn) && $fn($cfg);
    $me = $on('usersEnabled') ? currentUser($db) : null;
    $can = static fn(string $p): bool => userCan($db, $cfg, $p);
    $who = $me ? ['status' => 403, 'error' => 'no_permission'] : ['status' => 401, 'error' => 'login_required'];
    $off = ['status' => 403, 'error' => 'disabled'];
    switch ($for) {
        case 'shout':
            if (!$on('shoutEnabled')) return $off;
            return shoutMayView($db, $cfg) ? null : $who;
        case 'message':
            if (!$on('pmEnabled')) return $off;
            return $me && $can('pm.send') ? null : $who;
        case 'description':
            if (($cfg['wl_allow_description'] ?? '0') !== '1') return $off;
            return $can('content.submit') || $can('content.propose') ? null : $who;
        case 'bio':
            if (!$on('profileBioEnabled')) return $off;
            return $me && $can('profile.bio') ? null : $who;
        case 'list':
            if (!$on('listsEnabled')) return $off;
            return $me && $can('lists.use') ? null : $who;
        case 'comment':
            if (!$on('commentsEnabled')) return $off;
            return commentMayPost($db, $cfg, $me)['ok'] ? null : $who;
    }
    return ['status' => 400, 'error' => 'bad_for'];
}

function emojiPickerData(PDO $db, array $cfg, string $base, string $for): array {
    $ok = emojiPickerGate($db, $cfg, $for) === null;
    $emotes = $ok && emoteContextOn($for, $cfg);
    $mode = $emotes ? emoteStickerMode($for, $cfg) : 'emote';
    $fa = $ok ? emojiFaContext($cfg)['mode'] : 'off';
    return ['for' => $for, 'files' => emojiDataFiles($base), 'fa' => $fa, 'fa_v' => $fa !== 'off' ? emojiFaVersion($cfg) : '',
            'emotes' => $emotes, 'stickers' => $emotes && $mode !== 'emote',
            'emotes_page' => $emotes && shoutEmotesEnabled($cfg) && shoutMayView($db, $cfg)];
}

function emojiPickerAttrs(array $d): string {
    $h = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    return ' data-emoji-for="' . $h($d['for'] ?? 'description') . '"'
         . ' data-emoji-files="' . $h((string)json_encode((array)($d['files'] ?? []), JSON_UNESCAPED_SLASHES)) . '"'
         . ' data-emoji-fa="' . $h($d['fa'] ?? 'off') . '" data-emoji-fa-v="' . $h($d['fa_v'] ?? '') . '"'
         . ' data-emotes="' . (!empty($d['emotes']) ? '1' : '0') . '" data-stickers="' . (!empty($d['stickers']) ? '1' : '0') . '"'
         . ' data-emotes-page="' . (!empty($d['emotes_page']) ? '1' : '0') . '"';
}

function emojiPickerButton(PDO $db, array $cfg, string $base, string $for, string $id): string {
    $d = emojiPickerData($db, $cfg, $base, $for);
    $title = htmlspecialchars(__($d['stickers'] ? 'rt.emoji_stickers' : ($d['emotes'] ? 'js.comments.emoji_emotes' : 'js.comments.emoji')), ENT_QUOTES, 'UTF-8');
    return '<span class="rt-tool-group rt-tool-emoji"><button type="button" class="rt-emoji-btn" id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"'
         . ' title="' . $title . '" aria-label="' . $title . '" aria-haspopup="dialog" aria-expanded="false"' . emojiPickerAttrs($d) . '>'
         . '<i class="bi bi-emoji-smile" aria-hidden="true"></i></button></span>';
}
