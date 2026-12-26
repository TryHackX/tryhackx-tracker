<?php
require_once __DIR__ . '/emotes.php';
require_once __DIR__ . '/richtext/limits.php';
require_once __DIR__ . '/richtext/url.php';
require_once __DIR__ . '/richtext/magnet.php';
require_once __DIR__ . '/richtext/media.php';
require_once __DIR__ . '/richtext/bbcode.php';
require_once __DIR__ . '/richtext/litedown.php';
require_once __DIR__ . '/richtext/blocks.php';
require_once __DIR__ . '/richtext/mail.php';
require_once __DIR__ . '/richtext/cache.php';

function richtextViewerSignedIn(?PDO $db = null): bool {
    if (isLoggedIn() && empty($_SESSION['admin_via_user'])) return true;
    if ($db instanceof PDO) {
        return currentUser($db) !== null;
    }
    return false;
}

function richtextRenderIn(string $for, ?PDO $db, ?string $text, string $format, array $cfg, bool $signedIn = false): string {
    $rcfg = in_array($for, ['description', 'message'], true) ? richtextVideoCfg($cfg) : $cfg;
    $html = $for === 'description' && $db !== null ? richtextRenderCached($db, $text, $format, $rcfg, $signedIn)
                                                   : richtextRender($text, $format, $rcfg, $signedIn);
    return richtextDress($for, $db, $html, $cfg);
}

function richtextDress(string $for, ?PDO $db, string $html, array $cfg): string {
    if ($for === 'message') $html = imagesPlaceHtml($cfg, $html);
    elseif ($for === 'description') $html = richtextForeignImages($html, $cfg);
    if ($html === '' || $db === null || !str_contains($html, ':')) return $html;
    return emoteRenderHtml($html, emoteMapFor($db, $cfg, $for));
}

function richtextSay(string $key, string $en): string {
    return langHas($key) ? __($key) : $en;
}

function richtextRender(?string $text, string $format, array $cfg, bool $signedIn = false, int $depth = 0): string {
    $text = (string)$text;
    if ($depth === 0) $text = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
    if (trim($text) === '') return '';

    $hidden = [];
    $locked = '<div class="rt-hide rt-hide-locked">' . richtextSay('rt.hide.broken', 'This text has a hidden part whose tags do not match, so none of it is shown. Sign in, or ask the author to correct it.') . '</div>';
    if ($depth < 4 && preg_match('/\[\/?(?:hide|postshide)\b/i', $text)) {
        $given = $text;
        $tag = '/\[(hide|postshide)(?:=[^\]]{0,200})?\]((?:[^\[]++|\[(?!(?:hide|postshide)[\]=]|\/\1\]))*+)\[\/\1\]/i';
        for ($pass = 0; $pass < 16; $pass++) {
            $before = $text;
            $text = preg_replace_callback($tag, function ($m) use (&$hidden, $format, $cfg, $signedIn, $depth) {
                $hidden[] = $signedIn
                    ? '<div class="rt-hide">' . richtextRender($m[2], $format, $cfg, true, $depth + 1) . '</div>'
                    : '<div class="rt-hide rt-hide-locked">' . richtextSay('rt.hide.locked', 'Hidden: sign in to read this part.') . '</div>';
                return "\x01HIDE" . (count($hidden) - 1) . "\x01";
            }, $text);
            if ($text === null) return $signedIn ? '<p>' . nl2br(htmlspecialchars($given, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false) . '</p>' : $locked;
            if ($text === $before) break;
        }
        if (!$signedIn && preg_match('/\[\/?(?:hide|postshide)\b/i', $text)) return $locked;
    }

    $s = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $s = str_replace(["\r\n", "\r"], "\n", $s);

    $stash = [];
    $typed = [];
    $back = function (string $x) use (&$typed): string {
        return str_contains($x, "\x00CODE") ? (preg_replace_callback('/\x00CODE(\d+)\x00/', function ($m) use (&$typed) { return $typed[(int)$m[1]] ?? ''; }, $x) ?? $x) : $x;
    };
    $keep = function (string $html, string $was) use (&$stash, &$typed, $back): string {
        $stash[] = $back($html);
        $typed[] = $back($was);
        return "\x00CODE" . (count($stash) - 1) . "\x00";
    };
    $s = richtextCode($s, $format, $keep);
    if (stripos($s, '[/magnet]') !== false) $s = richtextMagnets($s, $cfg, $keep);

    $s = preg_replace_callback('/:([a-z0-9_+-]{1,24}):/', function ($m) {
        $e = richtextEmoji();
        return $e[$m[1]] ?? $m[0];
    }, $s) ?? $s;

    $loose = $signedIn || !$hidden;
    if ($format === 'bbcode') $s = richtextBbcodeRules($s, $cfg);
    elseif ($format === 'flarum') $s = richtextFlarumRules($s, $cfg, $loose);
    else $s = richtextUnescape(richtextLitedownRules(richtextPipeTables(richtextEscapes($s)), $cfg, true, $loose), true);

    $parts = preg_split('/(<[^>]*>)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$s];
    $inLink = 0;
    foreach ($parts as $i => $part) {
        if ($i % 2 === 1) {
            if (preg_match('#^<a\b#i', $part)) $inLink++;
            elseif (preg_match('#^</a\b#i', $part)) $inLink = max(0, $inLink - 1);
            continue;
        }
        if ($inLink > 0 || stripos($part, 'http') === false) continue;
        $parts[$i] = preg_replace_callback(RICHTEXT_ADDRESS, function ($m) use ($cfg, $format) {
            [$url, $tail] = richtextUrlTail($m[0]);
            if ($format === 'flarum' && ($media = richtextFlarumMedia($url, $cfg)) !== null) return $media . $tail;
            if (($media = richtextMediaLink($url, $cfg)) !== null) return $media . $tail;
            $a = richtextLinkAttrs(html_entity_decode($url, ENT_QUOTES, 'UTF-8'), $cfg);
            return $a === '' ? $m[0] : '<a' . $a . '>' . $url . '</a>' . $tail;
        }, $part) ?? $part;
    }
    $s = richtextBlockGaps(implode('', $parts), $stash);

    $s = preg_replace('/\n{2,}/', "\x02PARA\x02", $s) ?? $s;
    $s = str_replace("\n", '<br>', $s);

    $s = emojiFaRenderHtml($s, $cfg);

    if ($stash) {
        $map = [];
        foreach ($stash as $i => $html) $map["\x00CODE" . $i . "\x00"] = $html;
        $s = strtr($s, $map);
    }
    if ($hidden) {
        $put = function (string $x) use (&$put, &$hidden): string {
            return preg_replace_callback('/\x01HIDE(\d+)\x01/', function ($m) use (&$put, &$hidden) {
                $html = $hidden[(int)$m[1]] ?? '';
                unset($hidden[(int)$m[1]]);
                return $put($html);
            }, $x) ?? $x;
        };
        $s = $put($s);
    }

    return richtextBalance(richtextOwnImages(richtextParagraphs($s), $cfg));
}

function richtextStripHidden(string $s, string $in = ' '): string {
    if (!preg_match('/\[\/?(?:hide|postshide)\b/i', $s)) return $s;
    foreach (['hide', 'postshide'] as $tag) $s = richtextNested($s, $tag . '(?:=[^\]]{0,200})?', $tag, fn() => $in, '', 16);
    return preg_match('/\[\/?(?:hide|postshide)\b/i', $s) ? '' : $s;
}

function richtextExcerpt(?string $text, int $len = 160): string {
    $s = richtextStripHidden((string)$text);
    $s = preg_replace('/\[magnet(?:=[^\]\n]*)?\][\s\S]*?\[\/magnet\]/i', " \x07 ", $s) ?? $s;
    $s = preg_replace('/@"([^"\n]{1,64})"#[pug]\d+/', '@$1', $s) ?? $s;
    $s = trim(preg_replace('/\s+/', ' ', strip_tags($s)) ?? '');
    $s = preg_replace('/\[\/?[a-z][^\]]*\]/i', '', $s) ?? $s;
    $s = preg_replace('/\\\\(?=[\\\\`*_{}\[\]()#+\-.!~^|:@=<>])/', '', $s) ?? $s;
    $s = preg_replace('/[*_`#>~]+/', '', $s) ?? $s;
    $s = trim(str_replace("\x07", '[magnet]', $s));
    return mb_strlen($s) > $len ? mb_substr($s, 0, $len - 1) . '…' : $s;
}
