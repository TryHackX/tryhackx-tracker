<?php

const REPORT_TEXT_MAX = 2000;
const REPORT_TEXT_MAX_LINKS = 5;
const REPORT_TEXT_MAX_IMAGES = 0;

function reportTextClean($s, int $max = REPORT_TEXT_MAX): string
{
    if (!is_string($s)) return '';
    if (!mb_check_encoding($s, 'UTF-8')) $s = (string)mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    $s = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $s);
    $s = (string)preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]+/u', ' ', $s);
    $s = (string)preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $s);
    $s = implode("\n", array_map('rtrim', explode("\n", $s)));
    $s = trim((string)preg_replace('/\n{3,}/', "\n\n", $s));
    return mb_substr($s, 0, $max, 'UTF-8');
}

function reportTextFormat($f, array $cfg): string
{
    $f = is_string($f) ? $f : 'plain';
    return in_array($f, richtextFormats($cfg, 'report'), true) ? $f : 'plain';
}

function reportTextValidate(string $text, string $format, array $cfg, int $max = REPORT_TEXT_MAX, bool $pictures = false): ?string
{
    $text = trim($text);
    if ($text === '') return null;
    $len = mb_strlen($text, 'UTF-8');
    if ($len > $max) return __('api.report_text.too_long', ['n' => $len, 'max' => $max]);
    if ($format === 'plain') return null;
    if (!in_array($format, richtextFormats($cfg, 'report'), true)) return __('api.report_text.bad_format');
    $c = richtextCount($text, $format, $cfg);
    $maxImages = $pictures ? imagesPlaceMax($cfg, 'mod') : REPORT_TEXT_MAX_IMAGES;
    if ($c['images'] > 0 && (!$pictures || imagesPlaceModProblem($cfg, richtextRender($text, $format, $cfg, true)) !== null)) return __('api.report_text.no_images');
    if ($c['links'] > REPORT_TEXT_MAX_LINKS) return __('api.report_text.too_many_links', ['n' => $c['links'], 'max' => REPORT_TEXT_MAX_LINKS]);
    $msg = richtextValidate($text, $format, array_merge($cfg, ['desc_max_chars' => (string)$max,
        'desc_max_images' => (string)$maxImages, 'desc_max_links' => (string)REPORT_TEXT_MAX_LINKS]), 'report');
    return $msg !== null ? __('api.report_text.refused', ['why' => $msg]) : null;
}

function reportTextHtml(string $text, string $format, array $cfg): string
{
    if (trim($text) === '') return '';
    if (in_array($format, richtextRichFormats(), true)) {
        $html = richtextRender($text, $format, $cfg, true);
        if ($html !== '') return imagesPlaceHtml($cfg, $html);
    }
    return nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
}

function reportTextAudit(string $text, int $len = 120): ?array
{
    $text = trim($text);
    if ($text === '') return null;
    $one = (string)preg_replace('/\s+/u', ' ', $text);
    return ['len' => mb_strlen($text, 'UTF-8'), 'excerpt' => mb_substr($one, 0, $len, 'UTF-8')];
}
