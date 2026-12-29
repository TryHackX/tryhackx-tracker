<?php

function commentImageCtx(PDO $db, array $cfg, bool $remote, int $max): array
{
    return ['remote' => $remote, 'max' => $max, 'base' => imagesBase($cfg), 'hosts' => imagesRemoteHosts($db),
            'w' => commentThumbW($cfg), 'h' => commentThumbH($cfg)];
}

function commentImageRules(PDO $db, array $cfg, ?array $writer): ?array
{
    return commentImagesMayUse($db, $cfg, $writer) ? commentImageCtx($db, $cfg, commentImagesLinksOn($cfg), commentImagesMax($cfg)) : null;
}

function commentImageView(PDO $db, array $cfg): array
{
    return commentImageCtx($db, $cfg, true, COMMENT_IMAGES_MAX_MAX);
}

function commentImageInfo(PDO $db, array $cfg, ?array $me): ?array
{
    $r = commentImageRules($db, $cfg, $me);
    if ($r === null) return null;
    return ['upload' => commentImagesMayUpload($db, $cfg, $me), 'links' => (bool)$r['remote'], 'max' => (int)$r['max'],
            'base' => (string)$r['base'], 'hosts' => array_values($r['hosts']), 'max_bytes' => commentImageMaxBytes($cfg)];
}

function commentImageTag(string $url, array $own, array $img): string
{
    $e = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $w = max(1, (int)$own['w']);
    $h = max(1, (int)$own['h']);
    if (max($w / $h, $h / $w) > COMMENT_IMAGE_RATIO_MAX) {
        return '<a class="cm-img-odd" href="' . $e . '?full=1" target="_blank" rel="noopener"><i class="bi bi-image" aria-hidden="true"></i> '
             . htmlspecialchars(__('comment.image_odd', ['w' => $w, 'h' => $h]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>';
    }
    $scale = min(1, max(1, (int)$img['w']) / $w, max(1, (int)$img['h']) / $h);
    $tw = max(1, (int)round($w * $scale));
    $th = max(1, (int)round($h * $scale));
    return '<img class="rt-img cm-img" alt="" loading="lazy" decoding="async" width="' . $tw . '" height="' . $th
         . '" data-src="' . $e . '" data-full="' . $e . '?full=1">';
}

function commentImageLabel(string $url): string
{
    $p = parse_url($url);
    $host = (string)($p['host'] ?? '');
    $file = basename((string)($p['path'] ?? ''));
    if (mb_strlen($file, 'UTF-8') > 40) $file = mb_substr($file, 0, 39, 'UTF-8') . '…';
    return $file !== '' ? $host . ' · ' . $file : $host;
}

function commentLines(string $clean): int
{
    return $clean === '' ? 0 : substr_count($clean, "\n") + 1;
}

function commentUrl(string $raw): ?string
{
    $u = trim($raw);
    if (strlen($u) >= 2 && ($u[0] === '"' || $u[0] === "'") && substr($u, -1) === $u[0]) $u = trim(substr($u, 1, -1));
    if ($u === '' || preg_match('/[\s\x00-\x1F\x7F]/u', $u)) return null;
    return richtextSafeUrl($u);
}

function commentTitle(string $raw, int $max = 64): string
{
    $t = trim($raw);
    if (strlen($t) >= 2 && ($t[0] === '"' || $t[0] === "'") && substr($t, -1) === $t[0]) $t = trim(substr($t, 1, -1));
    return mb_substr($t, 0, $max, 'UTF-8');
}

/** @return array{0: string, 1: string, 2: int}|null the HTML, the words after it and where to go on; null when the tag stays as it was typed */
function commentMagnetAt(string $s, int $pos, ?string $label, array $cfg, bool $links, bool $inLink, array &$n): ?array {
    if (!preg_match('~\[/magnet\]~i', $s, $end, PREG_OFFSET_CAPTURE, $pos)) return null;
    if (!$links) { $n['url_tags']++; return null; }
    if ($inLink) return null;
    $mag = richtextMagnetParse(substr($s, $pos, (int)$end[0][1] - $pos));
    if ($mag === null) { $n['bad_links']++; return null; }
    if (++$n['links'] > COMMENT_MAX_LINKS) return null;
    $label = $label !== null ? commentTitle($label, 300) : '';
    $n['chars'] += mb_strlen(richtextMagnetName($label !== '' ? $label : (string)$mag['dn'], $label === ''), 'UTF-8');
    return [richtextMagnetCard($mag, $cfg, $label), '', (int)$end[0][1] + strlen($end[0][0])];
}

/** @return array{0: string, 1: string, 2: int}|null as commentMagnetAt() */
function commentImageAt(string $s, int $pos, array $cfg, bool $links, ?array $img, bool $inLink, array &$n): ?array {
    if ($img === null) { $n['img_tags']++; return null; }
    if ($inLink || !preg_match('~\[/img\]~i', $s, $end, PREG_OFFSET_CAPTURE, $pos)) return null;
    $url = commentUrl(substr($s, $pos, (int)$end[0][1] - $pos));
    if ($url === null) { $n['img_bad']++; return null; }
    $own = imagesOwn($cfg, $url);
    if ($own === null && empty($img['remote'])) { $n['img_remote_off']++; return null; }
    $after = (int)$end[0][1] + strlen($end[0][0]);
    $n['images']++;
    if ($own !== null) return [commentImageTag(imagesUrl($cfg, $own['id'], $own['w'], $own['h'], $own['ext']), $own, $img), '', $after];
    $partner = imagesHostMatches((string)parse_url($url, PHP_URL_HOST), (array)($img['hosts'] ?? []));
    if (!$links && !$partner) $n['img_foreign_text']++;
    if (!$links || !$partner && ++$n['links'] > COMMENT_MAX_LINKS) return ['', $url, $after];
    return ['<a' . richtextLinkAttrs($url, $cfg) . ' class="cm-img-link" title="' . htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '"><i class="bi bi-image" aria-hidden="true"></i> ' . htmlspecialchars(commentImageLabel($url), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a>', '', $after];
}

function commentParse(string $s, array $cfg, bool $links = true, ?array $img = null): array
{
    static $inl = ['b' => 'strong', 'i' => 'em', 'u' => 'u', 's' => 's'];
    $out = '';
    $n = array_fill_keys(['chars', 'links', 'bad_links', 'url_tags', 'images', 'img_tags', 'img_bad', 'img_remote_off', 'img_foreign_text'], 0);
    $stack = [];
    $literal = ['quote' => 0, 'spoiler' => 0];
    $text = function (string $t, bool $pre = false) use (&$out, &$n): void {
        if ($t === '') return;
        $n['chars'] += mb_strlen($t, 'UTF-8');
        $e = htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $out .= $pre ? $e : str_replace("\n", '<br>', $e);
    };
    $has = function (string $tag) use (&$stack): bool {
        foreach ($stack as $f) if ($f['tag'] === $tag) return true;
        return false;
    };
    $openInline = function (string $tag) use (&$out, &$stack, &$n, $inl): void {
        $stack[] = ['tag' => $tag, 'mark' => $n['chars']];
        $out .= '<' . $inl[$tag] . '>';
    };
    $close = function (array $f) use (&$out, &$n, $text, $inl): void {
        switch ($f['tag']) {
            case 'url':
                if ($n['chars'] === $f['mark']) $text((string)$f['url']);
                $out .= '</a>';
                return;
            case 'quote':   $out .= '</blockquote>'; return;
            case 'spoiler': $out .= '</div></details>'; return;
            default:        $out .= '</' . $inl[$f['tag']] . '>';
        }
    };

    $re = '~\[(?:(b|i|u|s)|/(b|i|u|s|url|quote|spoiler|code)|(quote|spoiler)(?:=([^\]\n]{0,80}))?|(code)|url(?:(=)([^\]\n]*))?|(img)|(magnet)(?:=([^\]\n]{0,300}))?)\]~i';
    $pos = 0;
    $nextUrlCloser = -1;
    while (preg_match($re, $s, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $pos)) {
        $tok = $m[0][0];
        $at = $m[0][1];
        $text(substr($s, $pos, $at - $pos));
        $pos = $at + strlen($tok);

        if ($m[1][0] !== null) {
            if (count($stack) >= COMMENT_MAX_DEPTH) { $text($tok); continue; }
            $openInline(strtolower($m[1][0]));
            continue;
        }
        if ($m[2][0] !== null) {
            $name = strtolower($m[2][0]);
            if ($name === 'code') { $text($tok); continue; }
            if (($name === 'quote' || $name === 'spoiler') && $literal[$name] > 0) {
                $literal[$name]--;
                $text($tok);
                continue;
            }
            $idx = null;
            for ($k = count($stack) - 1; $k >= 0; $k--) {
                if ($stack[$k]['tag'] === $name) { $idx = $k; break; }
            }
            if ($idx === null) { $text($tok); continue; }
            $reopen = [];
            while (count($stack) - 1 > $idx) {
                $f = array_pop($stack);
                $close($f);
                if (isset($inl[$f['tag']])) array_unshift($reopen, $f['tag']);
            }
            $close(array_pop($stack));
            foreach ($reopen as $t) $openInline($t);
            continue;
        }
        if ($m[3][0] !== null) {
            $kind = strtolower($m[3][0]);
            if ($has($kind)) { $literal[$kind]++; $text($tok); continue; }
            if ($has('url') || count($stack) >= COMMENT_MAX_DEPTH) { $text($tok); continue; }
            $title = $m[4][0] !== null ? commentTitle((string)$m[4][0], $kind === 'quote' ? 64 : 80) : '';
            $stack[] = ['tag' => $kind, 'mark' => $n['chars']];
            if ($kind === 'quote') {
                $out .= '<blockquote class="rt-quote">';
                if ($title !== '') {
                    $out .= '<cite class="rt-cite">';
                    $text($title);
                    $out .= '</cite>';
                }
            } else {
                $out .= '<details class="rt-spoiler"><summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i>';
                if ($title !== '') $text($title);
                else $out .= htmlspecialchars(__('comment.spoiler'), ENT_QUOTES, 'UTF-8');
                $out .= '</summary><div class="rt-spoiler-body">';
            }
            continue;
        }
        if ($m[5][0] !== null) {
            if (!preg_match('~\[/code\]~i', $s, $cm, PREG_OFFSET_CAPTURE, $pos)) { $text($tok); continue; }
            $inner = substr($s, $pos, (int)$cm[0][1] - $pos);
            $pos = (int)$cm[0][1] + strlen($cm[0][0]);
            $inner = trim($inner, "\n");
            if (str_contains($inner, "\n")) {
                $out .= '<pre class="rt-code"><code>';
                $text($inner, true);
                $out .= '</code></pre>';
            } else {
                $out .= '<code class="rt-inline">';
                $text($inner);
                $out .= '</code>';
            }
            continue;
        }

        if ($m[8][0] !== null || $m[9][0] !== null) {
            $made = $m[9][0] !== null ? commentMagnetAt($s, $pos, $m[10][0], $cfg, $links, $has('url'), $n) : commentImageAt($s, $pos, $cfg, $links, $img, $has('url'), $n);
            if ($made === null) { $text($tok); continue; }
            [$html, $words, $pos] = $made;
            $out .= $html;
            $text($words);
            continue;
        }

        if (!$links) { $n['url_tags']++; $text($tok); continue; }
        if ($has('url') || count($stack) >= COMMENT_MAX_DEPTH) { $text($tok); continue; }
        if ($m[6][0] !== null) {
            $url = commentUrl((string)$m[7][0]);
            if ($url === null) { $n['bad_links']++; $text($tok); continue; }
            if (++$n['links'] > COMMENT_MAX_LINKS) { $text($tok); continue; }
            $stack[] = ['tag' => 'url', 'mark' => $n['chars'], 'url' => $url];
            $out .= '<a' . richtextLinkAttrs($url, $cfg) . '>';
            continue;
        }
        if ($nextUrlCloser < $pos) {
            $nextUrlCloser = preg_match('~\[/url\]~i', $s, $um, PREG_OFFSET_CAPTURE, $pos) ? (int)$um[0][1] : PHP_INT_MAX;
        }
        if ($nextUrlCloser === PHP_INT_MAX) { $text($tok); continue; }
        $url = commentUrl(substr($s, $pos, $nextUrlCloser - $pos));
        if ($url === null) { $n['bad_links']++; $text($tok); continue; }
        if (++$n['links'] > COMMENT_MAX_LINKS) { $text($tok); continue; }
        $out .= '<a' . richtextLinkAttrs($url, $cfg) . '>';
        $text($url);
        $out .= '</a>';
        $pos = $nextUrlCloser + strlen('[/url]');
    }
    $text(substr($s, $pos));
    while ($stack) $close(array_pop($stack));
    return ['html' => $out, 'lines' => commentLines($s)] + $n;
}

function commentProblem(string $clean, array $cfg, bool $links, ?array $img = null): ?array
{
    if ($clean === '') return ['code' => 'empty', 'vars' => []];
    $cap = commentSourceCap($cfg);
    if (mb_strlen($clean, 'UTF-8') > $cap || strlen($clean) > COMMENT_SOURCE_BYTES) {
        return ['code' => 'too_long_source', 'vars' => ['max' => $cap]];
    }
    if (commentLines($clean) > COMMENT_MAX_LINES) return ['code' => 'too_many_lines', 'vars' => ['max' => COMMENT_MAX_LINES]];
    $p = commentParse($clean, $cfg, $links, $img);
    $max = commentMax($cfg);
    if ($p['chars'] > $max) return ['code' => 'too_long', 'vars' => ['n' => $p['chars'], 'max' => $max]];
    if ($p['url_tags'] > 0) return ['code' => 'no_links', 'vars' => []];
    if ($p['bad_links'] > 0) return ['code' => 'bad_link', 'vars' => []];
    if ($p['links'] > COMMENT_MAX_LINKS) return ['code' => 'too_many_links', 'vars' => ['max' => COMMENT_MAX_LINKS]];
    if ($p['img_tags'] > 0) return ['code' => 'no_images', 'vars' => []];
    if ($p['img_bad'] > 0) return ['code' => 'bad_image', 'vars' => []];
    if ($p['img_remote_off'] > 0) return ['code' => 'no_image_links', 'vars' => []];
    if ($p['img_foreign_text'] > 0) return ['code' => 'foreign_image', 'vars' => []];
    if ($img !== null && $p['images'] > (int)$img['max']) return ['code' => 'too_many_images', 'vars' => ['max' => (int)$img['max']]];
    return null;
}

function commentRenderHtml(string $body, string $format, array $cfg, array $ctx = []): string
{
    $c = writtenText($body);
    if ($c === '') return '';
    if (strlen($c) > COMMENT_SOURCE_BYTES) $c = rtrim(mb_strcut($c, 0, COMMENT_SOURCE_BYTES, 'UTF-8'));
    $lines = explode("\n", $c);
    if (count($lines) > COMMENT_MAX_LINES) {
        $c = implode("\n", array_slice($lines, 0, COMMENT_MAX_LINES - 1)) . "\n"
           . implode(' ', array_filter(array_slice($lines, COMMENT_MAX_LINES - 1), fn($l) => $l !== ''));
    }
    $html = $format === 'bbcode'
        ? commentParse($c, $cfg, !empty($ctx['links']), isset($ctx['images']) && is_array($ctx['images']) ? $ctx['images'] : null)['html']
        : str_replace("\n", '<br>', htmlspecialchars($c, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    return commentTokens($html, $cfg, $ctx);
}

function commentTokens(string $html, array $cfg, array $ctx = []): string
{
    if ($html === '') return $html;
    if (!empty($ctx['known'])) {
        $html = shoutLinkMentions($html, (array)$ctx['known'], (string)($ctx['base'] ?? ''), (string)($ctx['me_name'] ?? ''));
    }
    if (!str_contains($html, ':')) return $html;
    $html = emojiFaRenderHtml($html, $cfg);
    $db = $ctx['db'] ?? null;
    if ($db instanceof PDO) {
        $html = emoteRenderHtml($html, emoteMapFor($db, $cfg, 'comment'));
    }
    return $html;
}

function commentExcerpt(string $body, int $len = COMMENT_EXCERPT, string $imageWord = ''): string
{
    $t = writtenText($body);
    $word = $imageWord !== '' ? $imageWord : __('comment.image_word');
    $t = (string)preg_replace_callback('~\[img\][^\[\]]*\[/img\]~i', static fn() => ' ' . $word . ' ', $t);
    $t = (string)preg_replace('~\[magnet(?:=[^\]\n]*)?\][^\[\]]*\[/magnet\]~i', ' [magnet] ', $t);
    $t = (string)preg_replace('~\[/?(?:b|i|u|s|code|url(?:=[^\]\n]*)?|quote(?:=[^\]\n]*)?|spoiler(?:=[^\]\n]*)?)\]~i', '', $t);
    $t = trim((string)preg_replace('/\s+/u', ' ', $t));
    return mb_strlen($t, 'UTF-8') > $len ? rtrim(mb_substr($t, 0, $len - 1, 'UTF-8')) . '…' : $t;
}

function commentMentionIds(PDO $db, string $body, int $authorId): array
{
    if ($authorId <= 0) return [];
    $plain = (string)preg_replace('~\[code\].*?\[/code\]~is', ' ', $body);
    return array_values(array_map('intval', shoutParseMentions($db, $plain, $authorId)));
}
