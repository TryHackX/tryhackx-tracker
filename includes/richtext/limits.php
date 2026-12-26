<?php

function richtextRichFormats(): array {
    return ['bbcode', 'markdown', 'flarum'];
}

function richtextPlaces(): array {
    return ['message', 'list', 'shout', 'report', 'page', 'mail'];
}

function richtextFormats(array $cfg, string $place = 'description'): array {
    if ($place !== 'description' && isset($cfg['rt_formats_' . $place])) {
        $out = array_values(array_intersect(richtextRichFormats(), explode(',', (string)$cfg['rt_formats_' . $place])));
        return $out ?: ['bbcode'];
    }
    $out = [];
    if (($cfg['desc_allow_bbcode'] ?? '1') === '1') $out[] = 'bbcode';
    if (($cfg['desc_allow_markdown'] ?? '1') === '1') $out[] = 'markdown';
    if (!$out) $out[] = 'bbcode';
    if ($place === 'description' && ($cfg['desc_allow_flarum'] ?? '1') === '1') $out[] = 'flarum';
    return $out;
}

function richtextFormatLabel(string $format): string {
    return ['markdown' => 'Markdown', 'flarum' => 'Flarum'][$format] ?? 'BBCode';
}

const RICHTEXT_TOOLS = [
    'bold' => ['js.comments.tb_bold', 'bi-type-bold'], 'italic' => ['js.comments.tb_italic', 'bi-type-italic'],
    'underline' => ['js.comments.tb_underline', 'bi-type-underline'], 'strike' => ['js.comments.tb_strike', 'bi-type-strikethrough'],
    'color' => ['rt.color', 'bi-palette'], 'size' => ['rt.size', 'bi-fonts'], 'highlight' => ['rt.highlight', 'bi-highlighter'],
    'sub' => ['rt.sub', 'bi-subscript'], 'sup' => ['rt.sup', 'bi-superscript'],
    'link' => ['js.comments.tb_link', 'bi-link-45deg'], 'magnet' => ['js.comments.tb_magnet', 'bi-magnet'], 'image' => ['rt.image', 'bi-image'],
    'list' => ['rt.list', 'bi-list-ul'], 'olist' => ['rt.olist', 'bi-list-ol'],
    'quote' => ['js.comments.tb_quote', 'bi-quote'], 'code' => ['js.comments.tb_code', 'bi-code-slash'], 'table' => ['rt.table', 'bi-table'],
    'spoiler' => ['js.comments.tb_spoiler', 'bi-eye-slash'], 'center' => ['rt.center', 'bi-text-center'], 'hr' => ['rt.hr', 'bi-dash-lg'],
];

const RICHTEXT_TOOLBARS = [
    'full'  => [['bold', 'italic', 'underline', 'strike'], ['color', 'size', 'highlight', 'sub', 'sup'], ['link', 'image', 'list', 'olist'], ['quote', 'code', 'table', 'spoiler', 'center', 'hr']],
    'list'  => [['bold', 'italic', 'underline', 'strike'], ['color', 'size', 'highlight', 'sub', 'sup'], ['link', 'list', 'olist'], ['quote', 'code', 'table', 'spoiler', 'center', 'hr']],
    'shout' => [['bold', 'italic', 'underline', 'strike'], ['code', 'link', 'magnet', 'quote', 'spoiler']],
];

function richtextToolbar(string $field, string $set, string $end = ''): string {
    $out = '<div class="rt-tools' . ($set === 'shout' ? ' shout-tools"' : '" data-rt-menus="insert para"') . ' id="' . $field . '-tools" role="toolbar" aria-label="' . _h('js.comments.toolbar') . '">';
    foreach (RICHTEXT_TOOLBARS[$set] as $n => $tools) {
        $out .= '<span class="rt-tool-group" id="' . $field . '-tools-' . $n . '">';
        foreach ($tools as $tool) $out .= '<button type="button" data-md="' . $tool . '" title="' . _h(RICHTEXT_TOOLS[$tool][0]) . '"><i class="bi ' . RICHTEXT_TOOLS[$tool][1] . '" aria-hidden="true"></i></button>';
        $out .= '</span>';
    }
    return $out . $end . '</div>';
}

function richtextMaxChars(array $cfg): int {
    return max(0, min(500000, (int)($cfg['desc_max_chars'] ?? 4000) ?: 4000));
}

function richtextMaxImages(array $cfg): int {
    return max(0, min(100, (int)($cfg['desc_max_images'] ?? 3)));
}

function richtextMaxLinks(array $cfg): int {
    return max(0, min(100, (int)($cfg['desc_max_links'] ?? 10)));
}

const RICHTEXT_RECORD_CHARS_CAP = 1000000;

function richtextRecordLimits(array $cfg): array {
    $rec = is_array($cfg['rt_record_limits'] ?? null) ? $cfg['rt_record_limits'] : [];
    return [
        'chars'  => max(richtextMaxChars($cfg), min(RICHTEXT_RECORD_CHARS_CAP, (int)($rec['chars'] ?? 0))),
        'images' => max(richtextMaxImages($cfg), min(1000, (int)($rec['images'] ?? 0))),
        'links'  => max(richtextMaxLinks($cfg), min(1000, (int)($rec['links'] ?? 0))),
    ];
}

function richtextCount(string $text, string $format = 'bbcode', ?array $cfg = null): array {
    if ($cfg === null) {
        $cfg = ['desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1',
                'desc_max_chars' => '0', 'desc_max_images' => '999', 'desc_max_links' => '999'];
    }
    return richtextCountHtml(richtextRender($text, $format, ['rt_magnet_uri' => '1'] + $cfg, true));
}

function richtextCountHtml(string $html): array {
    return [
        'images' => (int)preg_match_all('/<img class="rt-img[ "]/', $html),
        'links'  => (int)preg_match_all('/<a (?!class="rt-magnet-)/', $html) + (int)preg_match_all('/<(?:div|span) class="rt-magnet[ "]/', $html),
    ];
}

function richtextValidate(string $text, string $format, array $cfg, string $place = 'description', ?array $counts = null): ?string {
    $text = trim($text);
    if ($text === '') return null;
    $lim = richtextRecordLimits($cfg);
    $max = $lim['chars'];
    if ($max > 0 && mb_strlen($text) > $max) {
        return __('api.richtext.too_long', ['n' => mb_strlen($text), 'max' => $max]);
    }
    if (!in_array($format, richtextFormats($cfg, $place), true)) return __('api.richtext.bad_format');
    $c = $counts ?? richtextCount($text, $format, $cfg);
    $maxImg = $lim['images'];
    if ($c['images'] > $maxImg) return $maxImg === 0 ? __('api.richtext.no_images') : __('api.richtext.images', ['n' => $c['images'], 'max' => $maxImg]);
    $maxLink = $lim['links'];
    if ($c['links'] > $maxLink) return __('api.richtext.links', ['n' => $c['links'], 'max' => $maxLink]);
    return null;
}
