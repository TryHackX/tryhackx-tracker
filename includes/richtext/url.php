<?php

const RICHTEXT_URL_MAX = 2000;
const RICHTEXT_ADDRESS = '#(https?://(?:[^&\s\x00-\x02\x04-\x1F]++|&(?!(?:lt|gt|quot);))++)#i';

function richtextSafeUrl(string $url): ?string {
    $url = trim(richtextUnescape($url));
    if ($url === '' || strlen($url) > RICHTEXT_URL_MAX) return null;
    $url = preg_replace('/[\x00-\x20\x7F]/', '', $url);
    if (!preg_match('#^https?://#i', $url) || strpbrk($url, '<>') !== false || richtextUrlTwoWays($url)) return null;
    return richtextHostOk(parse_url($url, PHP_URL_HOST)) ? $url : null;
}

function richtextAddress(string $typed): string {
    $u = trim(html_entity_decode($typed, ENT_QUOTES, 'UTF-8'));
    if (preg_match('/^(["\'])(.*)\1$/s', $u, $m)) $u = trim($m[2]);
    return preg_match('/^www\.\S/i', $u) ? 'https://' . $u : $u;
}

function richtextLost(array $cfg): string {
    if (isset($cfg['rt_lost'])) $cfg['rt_lost']->n++;
    return '';
}

function richtextLostNote(object $lost): string {
    return $lost->n > 0 ? __('api.richtext.lost', ['n' => $lost->n, 'max' => RICHTEXT_URL_MAX]) : '';
}

function richtextUrlTail(string $url): array {
    $n = strlen($url);
    $spare = [')' => substr_count($url, ')') - substr_count($url, '('), ']' => substr_count($url, ']') - substr_count($url, '[')];
    $ends = '/(?:&#039;|(?<!&amp);|[.,:!?*)\]]|' . "\u{201D}|\u{201C}|\u{201E}|\u{2019}|\u{2018}|\u{BB}|\u{AB}|\u{2026}" . ')$/D';
    while ($n > 0 && preg_match($ends, substr($url, max(0, $n - 6), min(6, $n)), $m)) {
        if (isset($spare[$m[0]]) && $spare[$m[0]]-- <= 0) break;
        $n -= strlen($m[0]);
    }
    return [substr($url, 0, $n), substr($url, $n)];
}

function richtextUrlTwoWays(string $url): bool {
    return str_contains($url, '\\') || preg_match('~^[a-z]+://[^/?#]*@~i', $url) === 1;
}

function richtextHostOk($host): bool {
    return is_string($host) && preg_match('/^(?:\[[0-9a-f:.]+\]|[\p{L}\p{M}\p{N}._-]+)$/iu', $host) === 1;
}

function richtextHost(string $url): string {
    $h = strtolower(rtrim((string)(parse_url($url, PHP_URL_HOST) ?? ''), '.'));
    if (preg_match('/[^\x00-\x7F]/', $h) && function_exists('idn_to_ascii')) $h = strtolower((string)(@idn_to_ascii($h) ?: $h));
    return $h;
}

function richtextAttr(string $v): string {
    return str_replace(['[', ']'], ['&#91;', '&#93;'], htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
}

function richtextValidateSourceUrl(string $url, array $cfg): ?string {
    $url = trim($url);
    if ($url === '') return null;
    if (strlen($url) > 500) return __('api.source.too_long', ['max' => 500]);
    if (!preg_match('#^https://#i', $url)) return __('api.source.not_https');
    if (preg_match('~^https://[^/?#\\\\]*@~i', $url)) return __('api.source.password');
    if (richtextUrlTwoWays($url) || !richtextHostOk(parse_url($url, PHP_URL_HOST))) return __('api.source.broken');
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
        return __('api.source.local');
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return __('api.source.private');
        }
    }
    if (!str_contains($host, '.')) return __('api.source.no_domain');
    return null;
}

function richtextTrustedDomains(array $cfg): array {
    return richtextDomains((string)($cfg['link_trusted_domains'] ?? ''));
}

function richtextDomains(string $raw): array {
    $out = [];
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $d) {
        $d = trim(richtextHost(preg_match('#^[a-z]+://#i', $d) ? $d : 'https://' . $d), '.');
        if ($d !== '') $out[$d] = true;
    }
    return array_keys($out);
}

function richtextIsTrusted(string $url, array $cfg): bool {
    return !richtextUrlTwoWays($url) && richtextHostIn(richtextHost($url), richtextTrustedDomains($cfg));
}

function richtextHostIn(string $host, array $domains): bool {
    if ($host === '') return false;
    foreach ($domains as $d) {
        if ($host === $d || str_ends_with($host, '.' . $d)) return true;
    }
    return false;
}

function richtextLinkAttrs(string $url, array $cfg): string {
    if (($cfg['rt_links_text'] ?? '') === '1') return '';
    $safe = richtextSafeUrl($url);
    if ($safe === null) return '';
    $attrs = ' href="' . richtextAttr($safe) . '"'
           . ' rel="nofollow noopener noreferrer ugc" target="_blank"';
    if (!richtextIsTrusted($safe, $cfg)) $attrs .= ' data-external="1"';
    return $attrs;
}

function richtextAutoSourceUrl(?string $sourceRefJson, array $cfg): ?string {
    if ($sourceRefJson === null || trim($sourceRefJson) === '') return null;
    $ref = json_decode($sourceRefJson, true);
    if (!is_array($ref)) return null;
    $url = isset($ref['url']) && is_string($ref['url']) ? trim($ref['url']) : '';
    if ($url === '') return null;
    if (richtextValidateSourceUrl($url, $cfg) !== null) return null;
    return richtextIsTrusted($url, $cfg) ? $url : null;
}

const RICHTEXT_FOREIGN_IMAGES = ['click', 'show', 'link'];

function richtextForeignMode(array $cfg): string {
    $mode = (string)($cfg['rt_foreign_images'] ?? '');
    return in_array($mode, RICHTEXT_FOREIGN_IMAGES, true) ? $mode : RICHTEXT_FOREIGN_IMAGES[0];
}

function richtextForeignImages(string $html, array $cfg): string {
    $mode = richtextForeignMode($cfg);
    if ($mode === 'show' || !str_contains($html, '<img class="rt-img')) return $html;
    $home = richtextHost(imagesBase($cfg));
    $shown = richtextDomains((string)($cfg['rt_image_hosts'] ?? ''));
    return richtextBalance(preg_replace_callback('#<img class="(rt-img[^"]*)"[^>]*? alt="([^"]*)"[^>]*? src="([^"]*)"[^>]*>#', function ($m) use ($mode, $home, $shown, $cfg) {
        $url = html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $host = richtextHost($url);
        if ($host === $home || richtextHostIn($host, $shown)) return $m[0];
        if ($mode === 'link') return imagesForeignLink($url, $cfg);
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<button type="button" class="rt-img-ask' . substr($m[1], strlen('rt-img')) . '" data-src="' . $m[3] . '" data-alt="' . $m[2] . '" data-host="' . $e($host)
             . '" title="' . $e(richtextSay('rt.img.show_tip', 'The server that holds it will see your address.')) . '"><i class="bi bi-image" aria-hidden="true"></i> <span>'
             . $e(str_replace(':host', $host, richtextSay('rt.img.show', 'Show the picture from :host'))) . '</span></button>';
    }, $html) ?? $html);
}

function richtextSafeEmail(string $v): ?string {
    $v = trim(html_entity_decode(richtextUnescape($v), ENT_QUOTES, 'UTF-8'));
    if (strlen($v) > 190) return null;
    return filter_var($v, FILTER_VALIDATE_EMAIL) !== false ? $v : null;
}

function richtextAddressesOut(string $s, array &$urls): string {
    if (stripos($s, 'http') === false) return $s;
    $lines = explode("\n", $s);
    foreach ($lines as $i => $line) {
        $parts = preg_split(RICHTEXT_ADDRESS, $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$line];
        $open = ['==' => 0, '~~' => 0, '__' => 0];
        foreach ($parts as $k => $part) {
            $url = '';
            if ($k % 2 === 1) {
                [$url, $part] = richtextUrlTail($part);
                foreach ($open as $mark => $n) {
                    if ($n % 2 === 1 && str_ends_with($url, $mark)) [$url, $part] = [substr($url, 0, -2), $mark . $part];
                }
                $urls[] = $url;
                $url = "\x06" . (count($urls) - 1) . "\x06";
            }
            foreach ($open as $mark => $n) $open[$mark] = $n + substr_count($part, $mark);
            $parts[$k] = $url . $part;
        }
        $lines[$i] = implode('', $parts);
    }
    return implode("\n", $lines);
}
