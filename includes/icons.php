<?php
require_once __DIR__ . '/iconpack.php';
require_once __DIR__ . '/iconsmall.php';

const ICON_LIBRARIES = ['bootstrap', 'fontawesome'];

const ICON_FA_SOURCES = ['cdn6', 'cdn7', 'pack'];

const ICON_BOOTSTRAP_CSS = 'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css';
const ICON_BOOTSTRAP_SRI = 'sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+';
const ICON_FONTAWESOME_CSS = 'https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.7.2/css/all.min.css';
const ICON_FONTAWESOME_SRI = 'sha256-dABdfBfUoC8vJUBOwGVdm8L9qlMWaHTIfXt+7GnZCIo=';
const ICON_FONTAWESOME7_CSS = 'https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@7.3.1/css/all.min.css';
const ICON_FONTAWESOME7_SRI = 'sha256-4Lad8m4ZWW1Lgb9+sMVLYEfnIh7BjV1NQMEe79Pviks=';

function iconLibrary(array $cfg): string {
    return (string)($cfg['icon_library'] ?? '') === 'fontawesome' ? 'fontawesome' : 'bootstrap';
}

function iconFaSource(array $cfg): string {
    $s = (string)($cfg['fa_source'] ?? '');
    return in_array($s, ICON_FA_SOURCES, true) ? $s : 'cdn6';
}

function iconFaPackStyles(array $cfg): array {
    $j = json_decode((string)($cfg['fa_pack_styles'] ?? '[]'), true);
    if (!is_array($j)) return [];
    $out = [];
    foreach ($j as $k) if (is_string($k) && preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $k) && !in_array($k, $out, true)) $out[] = $k;
    return $out;
}

function iconCdnStyles(int $major): array {
    $fam = 'Font Awesome ' . $major . ' Free';
    return [
        'solid'   => ['key' => 'solid', 'label' => 'Solid', 'family' => 'classic', 'style' => 'solid', 'weight' => 900, 'font_family' => $fam, 'classes' => 'fa-solid', 'in_all' => true, 'layers' => 1],
        'regular' => ['key' => 'regular', 'label' => 'Regular', 'family' => 'classic', 'style' => 'regular', 'weight' => 400, 'font_family' => $fam, 'classes' => 'fa-regular', 'in_all' => true, 'layers' => 1],
        'brands'  => ['key' => 'brands', 'label' => 'Brands', 'family' => 'brands', 'style' => 'regular', 'weight' => 400, 'font_family' => 'Font Awesome ' . $major . ' Brands', 'classes' => 'fa-brands', 'in_all' => true, 'layers' => 1],
    ];
}

function iconFreeRegular(): array {
    return ['bell', 'calendar-days', 'calendar-xmark', 'circle', 'circle-check', 'circle-play', 'circle-stop', 'circle-up', 'circle-user',
            'circle-xmark', 'clipboard', 'clock', 'clone', 'comment-dots', 'copy', 'envelope', 'eye', 'eye-slash', 'face-smile', 'file',
            'file-audio', 'file-code', 'file-image', 'file-lines', 'flag', 'folder', 'folder-open', 'hard-drive', 'heart',
            'hourglass-half', 'id-badge', 'image', 'images', 'life-ring', 'lightbulb', 'message', 'paper-plane', 'pen-to-square', 'rectangle-list', 'square',
            'square-check', 'star', 'thumbs-down', 'thumbs-up', 'trash-can', 'user'];
}

function iconFaEntries(): array {
    return [
        'activity'                   => ['heart-pulse', 's', 'approx' => 1, 'pro' => 'wave-pulse'],
        'archive'                    => ['box-archive', 's', 'prorole' => 'r'],
        'arrow-clockwise'            => ['arrow-rotate-right', 's'],
        'arrow-counterclockwise'     => ['arrow-rotate-left', 's'],
        'arrow-down'                 => ['arrow-down', 's'],
        'arrow-down-up'              => ['arrows-up-down', 's', 'approx' => 1, 'pro' => 'arrow-down-arrow-up'],
        'arrow-left'                 => ['arrow-left', 's'],
        'arrow-left-right'           => ['arrow-right-arrow-left', 's'],
        'arrow-repeat'               => ['arrows-rotate', 's'],
        'cursor'                     => ['arrow-pointer', 's'],
        'arrow-right'                => ['arrow-right', 's'],
        'arrow-up'                   => ['arrow-up', 's'],
        'arrow-up-circle'            => ['circle-up', 'r'],
        'arrows-angle-contract'      => ['down-left-and-up-right-to-center', 's'],
        'arrows-move'                => ['arrows-up-down-left-right', 's'],
        'asterisk'                   => ['asterisk', 's'],
        'award'                      => ['award', 's'],
        'bar-chart-steps'            => ['chart-gantt', 's'],
        'bell'                       => ['bell', 'r'],
        'bell-fill'                  => ['bell', 'f'],
        'book'                       => ['book-open', 's'],
        'bootstrap-reboot'           => ['power-off', 's', 'approx' => 1],
        'box-arrow-in-down'          => ['file-import', 's'],
        'box-arrow-in-right'         => ['right-to-bracket', 's'],
        'box-arrow-right'            => ['right-from-bracket', 's'],
        'box-arrow-up-right'         => ['arrow-up-right-from-square', 's'],
        'bug'                        => ['bug', 's'],
        'calendar-event'             => ['calendar-day', 's'],
        'calendar-range'             => ['calendar-days', 's', 'pro' => 'calendar-range'],
        'calendar-week'              => ['calendar-week', 's'],
        'calendar-x'                 => ['calendar-xmark', 'r'],
        'car-front'                  => ['car', 's'],
        'card-text'                  => ['rectangle-list', 'r'],
        'chat-left-dots'             => ['comment-dots', 'r', 'pro' => 'message-dots'],
        'chat-left-text'             => ['message', 'r', 'pro' => 'message-lines'],
        'chat-square-text'           => ['message', 's'],
        'check-circle'               => ['circle-check', 'r'],
        'check-circle-fill'          => ['circle-check', 'f'],
        'check-lg'                   => ['check', 's'],
        'check-square'               => ['square-check', 'r'],
        'check2'                     => ['check', 's'],
        'check2-all'                 => ['check-double', 's'],
        'check2-circle'              => ['circle-check', 'r'],
        'chevron-double-left'        => ['angles-left', 's'],
        'chevron-double-right'       => ['angles-right', 's'],
        'chevron-down'               => ['chevron-down', 's'],
        'chevron-left'               => ['chevron-left', 's'],
        'chevron-right'              => ['chevron-right', 's'],
        'chevron-up'                 => ['chevron-up', 's'],
        'circle'                     => ['circle', 'r'],
        'clipboard'                  => ['clipboard', 'r'],
        'clipboard-check'            => ['clipboard-check', 's'],
        'clock'                      => ['clock', 'r'],
        'clock-history'              => ['clock-rotate-left', 's'],
        'cloud-arrow-up'             => ['cloud-arrow-up', 's'],
        'cloud-download'             => ['cloud-arrow-down', 's'],
        'code-slash'                 => ['code', 's'],
        'collection'                 => ['layer-group', 's', 'approx' => 1, 'pro' => 'rectangle-history', 'prorole' => 'r'],
        'copy'                       => ['clone', 'r'],
        'cpu'                        => ['microchip', 's'],
        'crosshair'                  => ['crosshairs', 's'],
        'cup-hot'                    => ['mug-hot', 's'],
        'dash-circle'                => ['circle-minus', 's'],
        'dash-lg'                    => ['minus', 's'],
        'database-check'             => ['database', 's', 'approx' => 1],
        'database-down'              => ['database', 's', 'approx' => 1],
        'database-gear'              => ['database', 's', 'approx' => 1],
        'diagram-3'                  => ['sitemap', 's'],
        'display'                    => ['display', 's'],
        'dot'                        => ['circle', 'f', 'approx' => 1, 'pro7' => 'dot'],
        'download'                   => ['download', 's'],
        'emoji-smile'                => ['face-smile', 'r'],
        'envelope'                   => ['envelope', 'r'],
        'envelope-paper'             => ['envelope-open-text', 's', 'approx' => 1, 'prorole' => 'r'],
        'eraser'                     => ['eraser', 's'],
        'exclamation-circle'         => ['circle-exclamation', 's'],
        'exclamation-circle-fill'    => ['circle-exclamation', 'f'],
        'exclamation-octagon'        => ['circle-exclamation', 's', 'approx' => 1, 'pro' => 'octagon-exclamation', 'prorole' => 'r'],
        'exclamation-octagon-fill'   => ['circle-exclamation', 'f', 'approx' => 1, 'pro' => 'octagon-exclamation'],
        'exclamation-triangle'       => ['triangle-exclamation', 's'],
        'exclamation-triangle-fill'  => ['triangle-exclamation', 'f'],
        'eye'                        => ['eye', 'r'],
        'eye-slash'                  => ['eye-slash', 'r'],
        'file-earmark'               => ['file', 'r'],
        'file-earmark-arrow-down'    => ['file-arrow-down', 's'],
        'file-earmark-arrow-up'      => ['file-arrow-up', 's'],
        'file-earmark-code'          => ['file-code', 'r'],
        'file-earmark-image'         => ['file-image', 'r'],
        'file-earmark-music'         => ['file-audio', 'r'],
        'file-earmark-text'          => ['file-lines', 'r'],
        'files'                      => ['copy', 'r'],
        'flag'                       => ['flag', 'r'],
        'flag-fill'                  => ['flag', 'f'],
        'folder2'                    => ['folder', 'r'],
        'folder2-open'               => ['folder-open', 'r'],
        'fonts'                      => ['font', 's'],
        'gear'                       => ['gear', 's'],
        'globe2'                     => ['globe', 's'],
        'graph-up'                   => ['chart-line', 's'],
        'grid-1x2'                   => ['table-columns', 's', 'approx' => 1, 'pro' => 'rectangles-mixed', 'prorole' => 'r', 'proapprox' => 1],
        'grip-vertical'              => ['grip-vertical', 's'],
        'hand-thumbs-down'           => ['thumbs-down', 'r'],
        'hand-thumbs-down-fill'      => ['thumbs-down', 'f'],
        'hand-thumbs-up'             => ['thumbs-up', 'r'],
        'hand-thumbs-up-fill'        => ['thumbs-up', 'f'],
        'hdd'                        => ['hard-drive', 'r'],
        'hdd-network'                => ['network-wired', 's', 'approx' => 1],
        'hdd-stack'                  => ['server', 's', 'approx' => 1, 'pro' => 'server', 'prorole' => 'r'],
        'heart'                      => ['heart', 'r'],
        'heart-pulse'                => ['heart-pulse', 's'],
        'highlighter'                => ['highlighter', 's'],
        'hourglass-split'            => ['hourglass-half', 'r'],
        'image'                      => ['image', 'r'],
        'images'                     => ['images', 's'],
        'inbox'                      => ['inbox', 's'],
        'info-circle'                => ['circle-info', 's', 'prorole' => 'r'],
        'info-circle-fill'           => ['circle-info', 'f'],
        'journal-text'               => ['book', 's'],
        'key'                        => ['key', 's'],
        'lightbulb'                  => ['lightbulb', 'r'],
        'life-preserver'             => ['life-ring', 'r'],
        'link-45deg'                 => ['link', 's'],
        'list-check'                 => ['list-check', 's'],
        'list-ol'                    => ['list-ol', 's'],
        'list-ul'                    => ['list-ul', 's'],
        'lock'                       => ['lock', 's'],
        'lock-fill'                  => ['lock', 'f'],
        'magic'                      => ['wand-magic-sparkles', 's'],
        'magnet'                     => ['magnet', 's', 'prorole' => 'r', 'prostyle' => ['duotone', 'duotone-regular', 'duotone-light', 'duotone-thin']],
        'megaphone'                  => ['bullhorn', 's', 'pro' => 'megaphone', 'prorole' => 'r'],
        'mic-mute'                   => ['microphone-slash', 's'],
        'palette'                    => ['palette', 's'],
        'paperclip'                  => ['paperclip', 's'],
        'patch-check'                => ['circle-check', 'r', 'approx' => 1, 'pro' => 'badge-check'],
        'patch-check-fill'           => ['circle-check', 'f', 'approx' => 1, 'pro' => 'badge-check'],
        'pen'                        => ['pen', 's', 'prorole' => 'r'],
        'pencil'                     => ['pencil', 's'],
        'pencil-square'              => ['pen-to-square', 'r'],
        'people'                     => ['user-group', 's', 'prorole' => 'r'],
        'people-fill'                => ['users', 'f'],
        'person'                     => ['user', 'r'],
        'person-badge'               => ['id-badge', 'r'],
        'person-exclamation'         => ['person-circle-exclamation', 's'],
        'person-gear'                => ['user-gear', 's'],
        'person-lock'                => ['user-lock', 's'],
        'person-plus'                => ['user-plus', 's'],
        'person-square'              => ['circle-user', 'r', 'approx' => 1, 'pro' => 'square-user'],
        'person-x'                   => ['user-xmark', 's'],
        'phone'                      => ['mobile-screen-button', 's'],
        'pin-angle'                  => ['thumbtack', 's', 'approx' => 1, 'pro7' => 'thumbtack-angle', 'prorole' => 'r'],
        'pin-angle-fill'             => ['thumbtack', 'f', 'pro7' => 'thumbtack-angle'],
        'play-circle'                => ['circle-play', 'r'],
        'play-fill'                  => ['play', 'f'],
        'plug'                       => ['plug', 's'],
        'plus-circle'                => ['circle-plus', 's'],
        'plus-lg'                    => ['plus', 's'],
        'plus-slash-minus'           => ['plus-minus', 's'],
        'quote'                      => ['quote-left', 's'],
        'reply'                      => ['reply', 's'],
        'robot'                      => ['robot', 's'],
        'scissors'                   => ['scissors', 's'],
        'search'                     => ['magnifying-glass', 's'],
        'send'                       => ['paper-plane', 'r'],
        'send-check'                 => ['envelope-circle-check', 's', 'approx' => 1],
        'share'                      => ['share-nodes', 's', 'prorole' => 'r'],
        'shield-check'               => ['shield-halved', 's', 'approx' => 1, 'pro' => 'shield-check', 'prorole' => 'r'],
        'shield-exclamation'         => ['shield-halved', 's', 'approx' => 1, 'pro' => 'shield-exclamation', 'prorole' => 'r'],
        'shield-fill'                => ['shield', 'f'],
        'shield-lock'                => ['shield-halved', 's', 'approx' => 1, 'pro' => 'shield-keyhole', 'prorole' => 'r'],
        'shield-lock-fill'           => ['user-shield', 'f', 'approx' => 1, 'pro' => 'shield-keyhole'],
        'shield-plus'                => ['shield-halved', 's', 'approx' => 1, 'pro' => 'shield-plus', 'prorole' => 'r'],
        'shield-slash'               => ['ban', 's', 'approx' => 1, 'pro' => 'shield-slash', 'prorole' => 'r'],
        'shield-x'                   => ['ban', 's', 'approx' => 1, 'pro' => 'shield-xmark', 'prorole' => 'r'],
        'shuffle'                    => ['shuffle', 's'],
        'slash-circle'               => ['ban', 's'],
        'sliders'                    => ['sliders', 's'],
        'sliders2'                   => ['sliders', 's'],
        'speedometer2'               => ['gauge-high', 's'],
        'square'                     => ['square', 'r'],
        'star'                       => ['star', 'r'],
        'star-fill'                  => ['star', 'f'],
        'stop-circle'                => ['circle-stop', 'r'],
        'stopwatch'                  => ['stopwatch', 's'],
        'subscript'                  => ['subscript', 's'],
        'superscript'                => ['superscript', 's'],
        'table'                      => ['table', 's'],
        'tags'                       => ['tags', 's'],
        'text-center'                => ['align-center', 's'],
        'text-left'                  => ['align-left', 's'],
        'text-right'                 => ['align-right', 's'],
        'text-paragraph'             => ['paragraph', 's'],
        'three-dots'                 => ['ellipsis', 's'],
        'translate'                  => ['language', 's'],
        'trash'                      => ['trash-can', 'r'],
        'trash-fill'                 => ['trash-can', 'f'],
        'tree'                       => ['tree', 's'],
        'trophy'                     => ['trophy', 's'],
        'type-bold'                  => ['bold', 's'],
        'type-h1'                    => ['heading', 's'],
        'type-h2'                    => ['heading', 's'],
        'type-h3'                    => ['heading', 's'],
        'type-italic'                => ['italic', 's'],
        'type-strikethrough'         => ['strikethrough', 's'],
        'type-underline'             => ['underline', 's'],
        'ui-checks-grid'             => ['table-cells-large', 's', 'approx' => 1, 'pro' => 'grid-2', 'prorole' => 'r', 'proapprox' => 1],
        'unlock'                     => ['lock-open', 's'],
        'upload'                     => ['upload', 's'],
        'vector-pen'                 => ['pen-nib', 's', 'prorole' => 'r'],
        'volume-mute'                => ['volume-xmark', 's'],
        'volume-up'                  => ['volume-high', 's'],
        'x'                          => ['xmark', 's'],
        'x-circle'                   => ['circle-xmark', 'r'],
        'x-lg'                       => ['xmark', 's'],
        'x-octagon-fill'             => ['circle-xmark', 'f', 'approx' => 1, 'pro' => 'octagon-xmark'],
        'x-octagon'                  => ['circle-xmark', 's', 'approx' => 1, 'pro' => 'octagon-xmark', 'prorole' => 'r'],
        'youtube'                    => ['youtube', 'b'],
        'vimeo'                      => ['vimeo-v', 'b'],
        'twitch'                     => ['twitch', 'b'],
        'soundwave'                  => ['wave-square', 's'],
        'film'                       => ['film', 's'],
    ];
}

function iconFaCandidateNames(): array {
    $out = [];
    foreach (iconFaEntries() as $e) {
        foreach ([$e[0], $e['v7'] ?? null, $e['pro'] ?? null, $e['pro6'] ?? null, $e['pro7'] ?? null] as $n) if ($n !== null) $out[$n] = true;
    }
    $out = array_keys($out);
    sort($out, SORT_STRING);
    return $out;
}

function iconFaCandidatesHash(): string {
    static $hash = null;
    return $hash ??= hash('sha256', implode(',', iconFaCandidateNames()));
}

function iconSetup(array $cfg): array {
    static $memo = [];
    $key = implode("\0", [iconLibrary($cfg), iconFaSource($cfg), (string)($cfg['fa_pack'] ?? ''),
                          (string)($cfg['fa_pack_styles'] ?? ''), (string)($cfg['fa_style'] ?? '')]);
    if (isset($memo[$key])) return $memo[$key];
    $base = getBaseUrl();
    $source = iconFaSource($cfg);
    $fallback = null;
    $m = null;
    if ($source === 'pack') {
        $id = (string)($cfg['fa_pack'] ?? '');
        $m = iconpackValidId($id) ? iconpackManifest($id) : null;
        if ($m === null) { $fallback = $id === '' ? 'pack_unset' : 'pack_missing'; $source = 'cdn6'; }
    }
    $s = ['library' => iconLibrary($cfg), 'source' => $source, 'fallback' => $fallback, 'pack' => null, 'id' => null];
    if ($source === 'pack') {
        $s += ['major' => (int)$m['major'], 'edition' => (string)$m['edition'], 'version' => (string)$m['version']];
        $s['pack'] = $m;
        $s['id'] = (string)$m['id'];
        $want = iconFaPackStyles($cfg);
        $styles = []; $css = [];
        $coreKind = (string)($m['core']['kind'] ?? 'all');
        $css[] = ['href' => iconpackAssetUrl($base, $m, (string)$m['core']['file']), 'integrity' => '', 'file' => (string)$m['core']['file']];
        foreach ($m['styles'] as $st) {
            $k = (string)$st['key'];
            $inCore = $coreKind === 'all' && !empty($st['in_all']);
            $forced = !$inCore && iconpackStyleFixed($m, $st);
            if (!$inCore && !$forced && !in_array($k, $want, true)) continue;
            if (!$inCore && $st['file'] === null) continue;
            $styles[$k] = $st;
            if (!$inCore) $css[] = ['href' => iconpackAssetUrl($base, $m, (string)$st['file']), 'integrity' => '', 'file' => (string)$st['file']];
        }
        $s['styles'] = $styles;
        $s['css'] = $css;
    } else {
        $major = $source === 'cdn7' ? 7 : 6;
        $s += ['major' => $major, 'edition' => 'free', 'version' => $major === 7 ? '7.3.1' : '6.7.2'];
        $s['styles'] = iconCdnStyles($major);
        $s['css'] = [['href' => $major === 7 ? ICON_FONTAWESOME7_CSS : ICON_FONTAWESOME_CSS,
                      'integrity' => $major === 7 ? ICON_FONTAWESOME7_SRI : ICON_FONTAWESOME_SRI]];
    }
    $want = (string)($cfg['fa_style'] ?? 'solid');
    $s['style'] = (isset($s['styles'][$want]) && $want !== 'brands') ? $want : 'solid';
    return $memo[$key] = $s;
}

function iconSetupDefault(): array {
    return iconSetup(['icon_library' => 'fontawesome', 'fa_source' => 'cdn6', 'fa_style' => 'solid']);
}

function iconSetupHas(array $setup, string $name): bool {
    if ($setup['source'] !== 'pack') {
        static $free = null;
        if ($free === null) {
            $free = [];
            foreach (iconFaEntries() as $e) { $free[$e[0]] = true; if (isset($e['v7'])) $free[$e['v7']] = true; }
        }
        return isset($free[$name]);
    }
    $m = $setup['pack'];
    $p = $m['present'] ?? null;
    if (is_array($p) && ($p['for'] ?? '') === iconFaCandidatesHash()) {
        static $sets = [];
        $sets[$m['id']] ??= array_flip((array)$p['names']);
        return isset($sets[$m['id']][$name]);
    }
    return isset(iconpackNamesOf((string)$m['id'])[$name]);
}

function iconStyleHas(array $setup, string $styleKey, string $name): bool {
    if ($styleKey === 'regular' && $setup['edition'] === 'free') return in_array($name, iconFreeRegular(), true);
    $k = $setup['pack'] !== null ? iconPackStyleKnowledge($setup['pack']) : null;
    if ($k === null || !isset($k['styles'][$name])) return true;
    return in_array($styleKey, (array)($k['sets'][(int)$k['styles'][$name]] ?? []), true);
}

function iconPackStyleKnowledge(array $m): ?array {
    static $memo = [];
    $id = (string)($m['id'] ?? '');
    if (array_key_exists($id, $memo)) return $memo[$id];
    if (!iconpackIndexTrusted((string)($m['edition'] ?? ''), $m['metadata'] ?? null)) return $memo[$id] = null;
    $p = $m['present'] ?? null;
    if (is_array($p) && isset($p['sets'], $p['styles']) && ($p['for'] ?? '') === iconFaCandidatesHash()) {
        return $memo[$id] = ['sets' => (array)$p['sets'], 'styles' => (array)$p['styles']];
    }
    $ix = iconpackIndexOf($id);
    return $memo[$id] = $ix !== null ? ['sets' => (array)$ix['sets'], 'styles' => (array)$ix['styles']] : null;
}

function iconRoleCandidates(string $role, array $chosen): array {
    $fam = (string)$chosen['family'];
    $w = (int)$chosen['weight'];
    $style = (string)$chosen['style'];
    $key = (string)$chosen['key'];
    $same = iconpackStyleKey('classic', $style);
    if ($role === 'r') $c = $w < 900 ? [$key, $same, 'regular'] : [iconpackStyleKey($fam, 'regular'), 'regular'];
    elseif ($role === 'f') $c = $w >= 900 ? [$key, 'solid'] : [iconpackStyleKey($fam . '-fill', $style), iconpackStyleKey($fam, 'solid'), 'solid'];
    else $c = [$key, $same, 'solid'];
    return array_values(array_unique($c));
}

function iconFaMap(?array $setup = null, bool $explain = false): array {
    $setup ??= iconSetupDefault();
    static $made = [];
    $id = $explain ? '' : implode('|', [$setup['source'], $setup['edition'], $setup['major'], $setup['style'], $setup['pack']['id'] ?? '', $setup['pack']['hash'] ?? '', implode(',', array_keys($setup['styles']))]);
    if (isset($made[$id])) return $made[$id];
    $chosenKey = $setup['style'];
    $chosen = $setup['styles'][$chosenKey] ?? $setup['styles']['solid'];
    $pro = $setup['edition'] === 'pro';
    $v = (int)$setup['major'];
    $out = []; $why = [];
    foreach (iconFaEntries() as $bi => $e) {
        $free = ($v === 7 && isset($e['v7'])) ? $e['v7'] : $e[0];
        $name = $free; $role = $e[1]; $kind = !empty($e['approx']) ? 'approx' : 'exact'; $note = null;
        $twin = $pro ? ($e['pro' . $v] ?? $e['pro'] ?? null) : null;
        if ($twin !== null) {
            if (iconSetupHas($setup, $twin)) { $name = $twin; $role = $e['prorole'] ?? $role; $kind = !empty($e['proapprox']) ? 'approx' : 'twin'; }
            else $note = ['why' => 'twin_missing', 'wanted' => $twin];
        } elseif ($pro && isset($e['prorole'])) {
            $role = $e['prorole'];
        }
        if (!iconSetupHas($setup, $name)) $note = ['why' => 'name_missing', 'wanted' => $name];
        $own = false;
        if ($role === 'b') { $cls = 'fa-brands'; $drawn = 'brands'; }
        else {
            $cands = iconRoleCandidates($role, $chosen);
            $drawn = null;
            if ($pro) foreach ((array)($e['prostyle'] ?? []) as $c) {
                if (isset($setup['styles'][$c]) && iconStyleHas($setup, $c, $name)) { $drawn = $c; $own = true; break; }
            }
            if (!$own) foreach ($cands as $c) {
                if (isset($setup['styles'][$c]) && iconStyleHas($setup, $c, $name)) { $drawn = $c; break; }
            }
            $drawn ??= 'solid';
            if ($note === null && !$own && $drawn !== $cands[0]) {
                if ($role === 's') {
                    $note = ['why' => 'style_lacks', 'wanted' => $cands[0], 'drawn' => $drawn];
                } elseif (!isset($setup['styles'][$cands[0]]) && $setup['pack'] !== null
                          && in_array($cands[0], array_column($setup['pack']['styles'], 'key'), true)) {
                    $note = ['why' => 'style_not_loaded', 'wanted' => $cands[0], 'drawn' => $drawn];
                } elseif ($setup['pack'] !== null && isset($setup['styles'][$cands[0]])) {
                    $note = ['why' => 'style_lacks', 'wanted' => $cands[0], 'drawn' => $drawn];
                }
            }
            $cls = (string)($setup['styles'][$drawn]['classes'] ?? 'fa-solid');
        }
        $out[$bi] = $cls . ' fa-' . $name;
        if ($explain) $why[$bi] = ['name' => $name, 'free' => $free, 'kind' => $kind, 'role' => $role, 'style' => $drawn, 'own' => $own, 'note' => $note];
    }
    return $explain ? ['map' => $out, 'why' => $why] : ($made[$id] = $out);
}

function iconMapCoverage(array $setup): array {
    $x = iconFaMap($setup, true);
    $c = ['total' => count($x['map']), 'exact' => 0, 'twins' => 0, 'approx' => 0, 'fallbacks' => []];
    foreach ($x['why'] as $bi => $w) {
        if ($w['kind'] === 'twin') { $c['twins']++; $c['exact']++; }
        elseif ($w['kind'] === 'exact') $c['exact']++;
        else $c['approx']++;
        if ($w['note'] !== null) $c['fallbacks'][] = ['bi' => $bi, 'name' => $w['name'], 'style' => $w['style'], 'why' => $w['note']['why'], 'wanted' => $w['note']['wanted']];
    }
    return $c;
}

function iconFaStyleChoices(array $setup): array {
    $out = [];
    foreach ($setup['styles'] as $k => $st) if ($k !== 'brands') $out[$k] = (string)$st['label'];
    return $out;
}

function iconSettingsNormalise(array $data, array $cfg): array {
    $keys = ['fa_source', 'fa_pack', 'fa_pack_styles', 'fa_style'];
    if (!array_intersect($keys, array_keys($data))) return ['data' => $data, 'error' => null, 'vars' => []];
    $eff = $data + $cfg;
    $source = in_array((string)($eff['fa_source'] ?? 'cdn6'), ICON_FA_SOURCES, true) ? (string)$eff['fa_source'] : 'cdn6';
    $pack = (string)($eff['fa_pack'] ?? '');
    $m = ($pack !== '' && iconpackValidId($pack)) ? iconpackManifest($pack) : null;
    if ($source === 'pack' && $m === null) {
        if ($source === (string)($cfg['fa_source'] ?? '') && $pack === (string)($cfg['fa_pack'] ?? '')) {
            return ['data' => $data, 'error' => null, 'vars' => []];
        }
        return ['data' => $data, 'error' => $pack === '' ? 'api.settings.fa_pack_none' : 'api.settings.fa_pack_missing', 'vars' => ['id' => $pack]];
    }
    if ($m === null) $pack = '';
    $styles = [];
    if ($m !== null) {
        $allowed = [];
        foreach ($m['styles'] as $st) {
            if (!iconpackStyleFixed($m, $st) && $st['file'] !== null) $allowed[] = (string)$st['key'];
        }
        $asked = iconFaPackStyles(['fa_pack_styles' => (string)($eff['fa_pack_styles'] ?? '[]')]);
        foreach ($allowed as $k) if (in_array($k, $asked, true)) $styles[] = $k;
    }
    $out = $data;
    $out['fa_source'] = $source;
    $out['fa_pack'] = $pack;
    $out['fa_pack_styles'] = json_encode($styles);
    $setup = iconSetup(['icon_library' => 'fontawesome', 'fa_source' => $source, 'fa_pack' => $pack,
                        'fa_pack_styles' => $out['fa_pack_styles'], 'fa_style' => (string)($eff['fa_style'] ?? 'solid')]);
    $out['fa_style'] = $setup['style'];
    return ['data' => $out, 'error' => null, 'vars' => []];
}

function iconStylesMoved(array $before, array $after): string {
    $had = iconFaPackStyles($before);
    $m = iconpackManifest((string)($after['fa_pack'] ?? ''));
    if (!$had || $m === null || ($before['fa_pack'] ?? '') === ($after['fa_pack'] ?? '')) return '';
    $gone = array_values(array_diff($had, array_column($m['styles'], 'key')));
    return ' ' . __('api.iconpack.styles_kept', ['n' => count(array_intersect($had, iconFaPackStyles($after)))])
        . ($gone ? ' ' . __('api.iconpack.styles_gone', ['names' => implode(', ', array_slice($gone, 0, 8)) . (count($gone) > 8 ? '…' : '')]) : '');
}

function iconFontTag(array $cfg): string {
    if (iconLibrary($cfg) === 'bootstrap') {
        return '<link href="' . ICON_BOOTSTRAP_CSS . '" rel="stylesheet" integrity="' . ICON_BOOTSTRAP_SRI . '" crossorigin="anonymous">';
    }
    $setup = iconSetup($cfg);
    $base = getBaseUrl();
    $links = [];
    $css = $setup['css'];
    $small = iconSmallReady($cfg, $setup);
    if (($setup['source'] ?? '') === 'pack' && (count($css) > 1 || $small !== null)) {
        $bundle = iconpackBundleUrl($base, (array)$setup['pack'], array_column($css, 'file'), $small);
        if ($bundle !== null) $css = [['href' => $bundle, 'integrity' => '']];
    }
    foreach ($css as $c) {
        $links[] = '<link href="' . htmlspecialchars($c['href'], ENT_QUOTES, 'UTF-8') . '" rel="stylesheet"'
            . ($c['integrity'] !== '' ? ' integrity="' . $c['integrity'] . '" crossorigin="anonymous"' : '') . '>';
    }
    return implode("\n    ", $links)
        . "\n    " . '<script type="application/json" id="icon-map"' . nonceAttr() . '>' . iconFaMapJson($setup) . '</script>'
        . "\n    " . '<script src="' . $base . 'assets/js/icons.js' . assetVer('assets/js/icons.js') . '"></script>';
}

/** @return array{href:string, integrity:string} */
function iconFontCss(array $cfg): array {
    if (iconLibrary($cfg) !== 'fontawesome') return ['href' => ICON_BOOTSTRAP_CSS, 'integrity' => ICON_BOOTSTRAP_SRI];
    $css = iconSetup($cfg)['css'];
    if (count($css) === 1) return ['href' => $css[0]['href'], 'integrity' => $css[0]['integrity']];
    return ['href' => implode(' ', array_column($css, 'href')), 'integrity' => ''];
}

function iconFilterHtml(string $html, ?array $map = null): string {
    if (!str_contains($html, 'class="bi bi-')) return $html;
    $map ??= iconActiveMap();
    $html = (string)preg_replace_callback('/class="bi bi-([a-z0-9]+(?:-[a-z0-9]+)*)((?: [^"<>]*)?)"/',
        static function (array $m) use ($map): string {
            $fa = $map[$m[1]] ?? null;
            if ($fa === null) return $m[0];
            $have = preg_split('/\s+/', trim($m[2])) ?: [];
            $add = array_values(array_diff(explode(' ', $fa), $have));
            return $add ? 'class="bi bi-' . $m[1] . $m[2] . ' ' . implode(' ', $add) . '"' : $m[0];
        }, $html);
    return iconMarkLabels($html, $map);
}

function iconMarkLabels(string $html, array $map): string {
    return (string)preg_replace_callback('~<i class="bi bi-([a-z0-9]+(?:-[a-z0-9]+)*)[^"]*"([^>]*)></i>~',
        static function (array $m) use ($html, $map): string {
            [$tag, $at] = $m[0];
            if (!isset($map[$m[1][0]]) || str_contains($m[2][0], 'data-label')) return $tag;
            $win = substr($html, max(0, $at - 400), $at - max(0, $at - 400));
            $gt = strrpos($win, '>');
            $before = $gt === false ? $win : substr($win, $gt + 1);
            $end = $at + strlen($tag);
            $lt = strpos($html, '<', $end);
            $after = substr($html, $end, ($lt === false ? strlen($html) : $lt) - $end);
            if (trim($before) === '' && trim($after) === '') return $tag;
            return substr($tag, 0, -5) . ' data-label></i>';
        }, $html, -1, $count, PREG_OFFSET_CAPTURE);
}

function iconActiveMap(?array $set = null): array {
    static $active = null;
    if ($set !== null) $active = $set;
    return $active ??= iconFaMap();
}

function iconOutputFilter(string $buffer, int $phase = 0, ?array $headers = null): string {
    foreach ($headers ?? headers_list() as $h) {
        if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return $buffer;
    }
    return iconFilterHtml($buffer);
}

function iconOutputFilterStart(array $cfg): bool {
    if (iconLibrary($cfg) !== 'fontawesome') return false;
    iconActiveMap(iconFaMap(iconSetup($cfg)));
    return ob_start('iconOutputFilter');
}

function iconFaMapJson(?array $setup = null): string {
    return (string)json_encode(iconFaMap($setup), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
}

function iconpackMessage(string $code, string $detail = ''): string {
    if ($code === 'unsafe_name' && str_starts_with($detail, 'backslash')) $code = 'backslash';
    $key = 'api.iconpack.err_' . $code;
    if (langHas($key)) return __($key, ['detail' => $detail]);
    return $code . ($detail !== '' ? ': ' . $detail : '');
}

function iconpackReportLines(array $r): array {
    $mb = fn(int $n) => $n >= 1048576 ? sprintf('%.1f MB', $n / 1048576) : sprintf('%.1f KB', $n / 1024);
    if (!$r['ok']) {
        $lines = [__('api.iconpack.refused') . ' ' . iconpackMessage((string)$r['error'], (string)$r['detail'])];
        if ($r['root'] !== null) $lines[] = '  ' . __('api.iconpack.found_in') . ' ' . ($r['root'] === '' ? '/' : $r['root']);
        return $lines;
    }
    $lines = [__('api.iconpack.' . ($r['already'] ? 'already' : (!empty($r['repaired']) ? 'repaired' : 'installed'))) . ' ' . $r['id']
              . ' — Font Awesome ' . ucfirst((string)$r['edition']) . ' ' . $r['version']
              . ', ' . __('api.iconpack.n_styles', ['n' => $r['styles']]) . ', ' . __('api.iconpack.n_files', ['n' => count($r['kept'])]) . ' (' . $mb((int)$r['bytes']) . ')'];
    $lines[] = '  ' . __('api.iconpack.found_in') . ' ' . ($r['root'] === '' ? '/' : $r['root']);
    if ($r['skipped']) {
        $parts = [];
        foreach ($r['skipped'] as $k => $n) $parts[] = $k . ' ' . $n;
        $lines[] = '  ' . __('api.iconpack.skipped') . ' ' . implode(', ', $parts);
    }
    foreach ($r['skipped_notes'] as $nt) $lines[] = '  ' . __('api.iconpack.note') . ' ' . $nt['path'] . ' — ' . iconpackMessage('note_' . $nt['why']);
    $md = $r['metadata'] ?? null;
    if (is_array($md) && !empty($md['index'])) {
        $lines[] = '  ' . __('api.iconpack.index_line', ['file' => (string)$md['index'], 'icons' => (int)$md['icons'],
                                                         'families' => (int)$md['families'], 'emoji' => (int)$md['emoji'],
                                                         'cats' => (int)($md['categories'] ?? 0)])
                 . ' (' . (string)$md['describes'] . ')';
    }
    return $lines;
}

function iconpackReindexLine(string $id, array $r): string {
    if (empty($r['ok'])) return iconpackMessage((string)($r['error'] ?? 'no_index'));
    $c = (array)($r['catalog'] ?? []);
    return __('api.iconpack.reindexed', ['id' => $id, 'icons' => count((array)($c['icons'] ?? [])), 'cats' => count((array)($c['cats'] ?? [])),
                                         'kb' => (string)round((int)($r['bytes'] ?? 0) / 1024)]);
}

function iconSettingsApply(PDO $db, array $cfg, array $data): array {
    $n = iconSettingsNormalise($data, $cfg);
    if ($n['error'] !== null) return ['error' => $n['error'], 'vars' => $n['vars'], 'diff' => []];
    $keep = array_intersect_key($n['data'], array_flip(['fa_source', 'fa_pack', 'fa_pack_styles', 'fa_style']));
    $diff = function_exists('auditSettingsDiff') ? auditSettingsDiff($cfg, $keep) : [];
    setSettings($db, $keep);
    return ['error' => null, 'vars' => [], 'diff' => $diff];
}

function iconPreviewNames(): array {
    return ['search', 'magnet', 'star', 'star-fill', 'heart', 'bell', 'envelope', 'person', 'people', 'gear',
            'trash', 'pencil', 'eye', 'eye-slash', 'lock', 'unlock', 'flag', 'flag-fill', 'pin-angle', 'pin-angle-fill',
            'patch-check', 'patch-check-fill', 'shield-check', 'check-circle', 'x-circle', 'exclamation-triangle',
            'info-circle', 'hand-thumbs-up', 'hand-thumbs-down-fill', 'download', 'upload', 'clipboard', 'link-45deg',
            'chat-left-text', 'calendar-event', 'youtube'];
}

function iconSetupSummary(array $setup): array {
    $packStyles = [];
    if ($setup['pack'] !== null) {
        foreach ($setup['pack']['styles'] as $st) {
            $fixed = iconpackStyleFixed($setup['pack'], $st);
            $packStyles[] = ['key' => $st['key'], 'label' => $st['label'], 'family' => $st['family'], 'weight' => (int)$st['weight'],
                             'file' => $st['file'], 'css_bytes' => (int)$st['css_bytes'], 'font_bytes' => (int)$st['font_bytes'],
                             'in_all' => !empty($st['in_all']), 'layers' => (int)$st['layers'], 'fixed' => $fixed,
                             'choosable' => !$fixed && $st['file'] !== null, 'loaded' => isset($setup['styles'][$st['key']])];
        }
    }
    $styles = [];
    foreach ($setup['styles'] as $k => $st) $styles[$k] = ['label' => (string)$st['label'], 'family' => (string)$st['family'], 'weight' => (int)$st['weight'],
                                                           'font_family' => (string)$st['font_family'], 'layers' => (int)($st['layers'] ?? 1)];
    return [
        'library' => $setup['library'], 'source' => $setup['source'], 'fallback' => $setup['fallback'], 'id' => $setup['id'],
        'major' => $setup['major'], 'edition' => $setup['edition'], 'version' => $setup['version'],
        'core' => $setup['pack'] !== null ? (string)($setup['pack']['core']['kind'] ?? 'all') : null,
        'style' => $setup['style'], 'styles' => $styles, 'choices' => iconFaStyleChoices($setup),
        'pack_styles' => $packStyles, 'css' => $setup['css'], 'coverage' => iconMapCoverage($setup),
    ];
}
