<?php
const HOME_HEADING_MAX = 80;
const HOME_CUSTOM_MAX = 6;

function homeSectionCatalog(): array {
    $cat = [
        'header' => [
            'heading' => null,
            'tagline' => 'home.tagline',
            'fixed' => true,
        ],
        'stats' => ['heading' => null],
        'shoutbox' => ['heading' => 'shout.h1'],
        'announce' => ['heading' => 'home.announce_head'],
        'about' => ['heading' => 'home.about_head'],
        'features' => ['heading' => 'home.features_head'],
        'donations' => ['heading' => 'home.donate_head'],
        'contact' => ['heading' => 'home.contact_head'],
    ];
    foreach ($cat as $key => &$meta) $meta += ['label' => __('a.home.sec_name_' . $key), 'about' => __('a.home.sec_line_' . $key)];
    unset($meta);
    return $cat;
}

function homeSectionKeys(): array {
    return array_keys(homeSectionCatalog());
}

function homeLayout(array $cfg): array {
    $cat = homeSectionCatalog();
    $raw = json_decode((string)($cfg['home_layout'] ?? ''), true);
    if (!is_array($raw)) $raw = [];

    $custom = [];
    foreach (is_array($raw['custom'] ?? null) ? $raw['custom'] : [] as $c) {
        if (!is_array($c) || !isset($c['key']) || !is_string($c['key'])) continue;
        if (!preg_match('/^custom_[1-9][0-9]?$/', $c['key']) || isset($custom[$c['key']])) continue;
        $label = trim((string)preg_replace('/\s+/u', ' ', (string)($c['label'] ?? '')));
        if ($label === '') $label = 'Section';
        $custom[$c['key']] = ['key' => $c['key'], 'label' => mb_substr($label, 0, HOME_HEADING_MAX)];
        if (count($custom) >= HOME_CUSTOM_MAX) break;
    }
    $known = $cat + $custom;

    $order = [];
    foreach (is_array($raw['order'] ?? null) ? $raw['order'] : [] as $k) {
        if (is_string($k) && isset($known[$k]) && !in_array($k, $order, true)) $order[] = $k;
    }
    foreach (array_keys($cat) as $i => $k) {
        if (in_array($k, $order, true)) continue;
        array_splice($order, min($i, count($order)), 0, [$k]);
    }
    foreach (array_keys($custom) as $k) {
        if (!in_array($k, $order, true)) $order[] = $k;
    }

    $hidden = [];
    foreach (is_array($raw['hidden'] ?? null) ? $raw['hidden'] : [] as $k) {
        if (is_string($k) && isset($known[$k]) && empty($cat[$k]['fixed'])) $hidden[] = $k;
    }

    $headings = [];
    foreach (is_array($raw['headings'] ?? null) ? $raw['headings'] : [] as $k => $v) {
        if (!is_string($k) || !isset($known[$k]) || !is_string($v)) continue;
        $v = trim((string)preg_replace('/\s+/u', ' ', $v));
        if ($v === '') continue;
        $headings[$k] = mb_substr($v, 0, HOME_HEADING_MAX);
    }

    $tagline = null;
    if (isset($raw['tagline']) && is_string($raw['tagline'])) {
        $t = trim((string)preg_replace('/\s+/u', ' ', $raw['tagline']));
        if ($t !== '') $tagline = mb_substr($t, 0, HOME_HEADING_MAX);
    }

    return ['order' => $order, 'hidden' => array_values(array_unique($hidden)),
            'headings' => $headings, 'tagline' => $tagline, 'custom' => array_values($custom)];
}

function homeLayoutMark(array $cfg): string {
    return hash('crc32b', (string)($cfg['home_layout'] ?? ''));
}

function homeSectionIsCustom(string $key): bool {
    return (bool)preg_match('/^custom_[1-9][0-9]?$/', $key);
}

function homeSectionLabel(array $cfg, string $key): string {
    $cat = homeSectionCatalog();
    if (isset($cat[$key])) return $cat[$key]['label'];
    foreach (homeLayout($cfg)['custom'] as $c) if ($c['key'] === $key) return $c['label'];
    return $key;
}

function homeLayoutOrder(array $cfg): array {
    return homeLayout($cfg)['order'];
}

function homeSectionHidden(array $cfg, string $key): bool {
    return in_array($key, homeLayout($cfg)['hidden'], true);
}

function homeHeadingDefault(string $key): string {
    $k = homeSectionCatalog()[$key]['heading'] ?? null;
    return $k === null ? '' : __($k);
}

function homeTaglineDefault(): string {
    $k = (string)(homeSectionCatalog()['header']['tagline'] ?? '');
    return $k === '' ? '' : __($k);
}

function homeHeading(array $cfg, string $key): string {
    $l = homeLayout($cfg);
    if (isset($l['headings'][$key])) return $l['headings'][$key];
    if (homeSectionIsCustom($key)) return homeSectionLabel($cfg, $key);
    return homeHeadingDefault($key);
}

function homeTagline(array $cfg): string {
    $l = homeLayout($cfg);
    return $l['tagline'] ?? homeTaglineDefault();
}

function homeLayoutIsDefault(array $cfg): bool {
    $l = homeLayout($cfg);
    return $l['order'] === homeSectionKeys() && $l['hidden'] === []
        && $l['headings'] === [] && $l['tagline'] === null && $l['custom'] === [];
}

function homeLayoutValidate(array $order, array $hidden, array $headings, string $tagline, array $custom = []): array {
    $cat = homeSectionCatalog();

    $cleanCustom = [];
    foreach ($custom as $c) {
        if (!is_array($c)) continue;
        $k = (string)($c['key'] ?? '');
        if (!preg_match('/^custom_[1-9][0-9]?$/', $k)) return ['error' => __('api.pages.custom_key_malformed')];
        if (isset($cleanCustom[$k])) return ['error' => __('api.pages.custom_listed_twice')];
        $label = trim((string)preg_replace('/\s+/u', ' ', (string)($c['label'] ?? '')));
        if ($label === '') return ['error' => __('api.pages.custom_label_missing')];
        if (mb_strlen($label) > HOME_HEADING_MAX) return ['error' => __('api.pages.custom_label_too_long', ['max' => HOME_HEADING_MAX])];
        $cleanCustom[$k] = ['key' => $k, 'label' => $label];
    }
    if (count($cleanCustom) > HOME_CUSTOM_MAX) return ['error' => __('api.pages.custom_too_many', ['max' => HOME_CUSTOM_MAX])];
    $known = $cat + $cleanCustom;
    $keys = array_keys($known);

    $order = array_values(array_filter($order, 'is_string'));
    if (count($order) !== count($keys) || array_diff($order, $keys) || array_diff($keys, $order)
        || count(array_unique($order)) !== count($order)) {
        return ['error' => __('api.pages.order_not_permutation')];
    }

    $cleanHidden = [];
    foreach ($hidden as $k) {
        if (!is_string($k) || !isset($known[$k])) continue;
        if (!empty($cat[$k]['fixed'])) {
            return ['error' => __('api.pages.section_fixed', ['label' => $cat[$k]['label']])];
        }
        $cleanHidden[] = $k;
    }
    $cleanHidden = array_values(array_unique($cleanHidden));

    $cleanHeadings = [];
    foreach ($headings as $k => $v) {
        if (!is_string($k) || !isset($known[$k]) || !is_string($v)) continue;
        if (isset($cat[$k]) && $cat[$k]['heading'] === null) continue;
        $v = trim((string)preg_replace('/\s+/u', ' ', $v));
        $default = isset($cat[$k]) ? homeHeadingDefault($k) : $cleanCustom[$k]['label'];
        if ($v === '' || $v === $default) continue;
        if (mb_strlen($v) > HOME_HEADING_MAX) {
            return ['error' => __('api.pages.heading_too_long', ['max' => HOME_HEADING_MAX])];
        }
        $cleanHeadings[$k] = $v;
    }

    $tagline = trim((string)preg_replace('/\s+/u', ' ', $tagline));
    if (mb_strlen($tagline) > HOME_HEADING_MAX) {
        return ['error' => __('api.pages.tagline_too_long', ['max' => HOME_HEADING_MAX])];
    }
    $store = ['order' => $order, 'hidden' => $cleanHidden, 'headings' => $cleanHeadings];
    if ($cleanCustom) $store['custom'] = array_values($cleanCustom);
    if ($tagline !== '' && $tagline !== homeTaglineDefault()) $store['tagline'] = $tagline;

    return ['ok' => true, 'json' => json_encode($store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
}
