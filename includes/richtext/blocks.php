<?php

function richtextBlockGaps(string $s, array $stash): string {
    $s = preg_replace('/\n{3,}/', "\n\n", $s) ?? $s;
    return preg_replace_callback('/\n*(<\/?(?:div|h[1-6]|ul|ol|li|pre|blockquote|table|details|summary)\b[^>]*>|<hr\b[^>]*>|\x00CODE(\d+)\x00|\x01HIDE\d+\x01)\n*/',
        function ($m) use ($stash) {
            if (($m[2] ?? '') !== '' && !preg_match('/^<(?:pre|div)\b/', $stash[(int)$m[2]] ?? '')) return $m[0];
            return $m[1];
        }, $s) ?? $s;
}

function richtextParagraphs(string $html): string {
    $blocks = ['ul', 'ol', 'blockquote', 'pre', 'div', 'table', 'details', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
    $isBlock = array_flip($blocks);
    $inlineTags = ['strong', 'em', 'u', 's', 'span', 'mark', 'sub', 'sup', 'a', 'code', 'kbd', 'ins', 'small', 'abbr'];
    $isInline = array_flip($inlineTags);

    $out = '';
    $buf = '';
    $depth = 0;
    $open = [];

    $closeList = function (array $stack): string {
        $t = '';
        foreach (array_reverse($stack) as $tag) $t .= '</' . $tag . '>';
        return $t;
    };
    $openList = function (array $stack): string {
        $t = '';
        foreach ($stack as $tag) { if ($tag !== 'a') $t .= '<' . $tag . '>'; }
        return $t;
    };
    $openers = function () use (&$open, $openList) { return $openList($open); };

    $flush = function () use (&$buf, &$out, $isInline, $closeList, $openList) {
        if ($buf === '') return;
        $carry = [];
        foreach (explode("\x02PARA\x02", $buf) as $chunk) {
            $before = $carry;
            $chunk = preg_replace_callback('#<(/?)([a-z][a-z0-9]*)\b[^>]*>#i', function ($m) use (&$carry, $isInline) {
                $tag = strtolower($m[2]);
                if (!isset($isInline[$tag])) return $m[0];
                if ($m[1] === '/') {
                    $k = array_search($tag, array_reverse($carry, true), true);
                    if ($k === false) return '';
                    unset($carry[$k]);
                    $carry = array_values($carry);
                } elseif (substr($m[0], -2) !== '/>') {
                    $carry[] = $tag;
                }
                return $m[0];
            }, $chunk) ?? $chunk;
            $plain = trim(str_replace(['<br>', '&nbsp;'], ' ', strip_tags($chunk)));
            if ($plain === '' && strpos($chunk, '<img') === false && strpos($chunk, '<i class="fae ') === false && strpos($chunk, '<i class="fai ') === false) continue;
            $out .= '<p>' . $openList($before) . trim($chunk, ' ') . $closeList($carry) . '</p>';
            $carry = array_values(array_filter($carry, fn ($t) => $t !== 'a'));
        }
        $buf = '';
    };

    $parts = preg_split('/(<\/?[a-z][a-z0-9]*\b[^>]*>)/i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            if ($depth !== 0) { $out .= $part; continue; }
            if (strpos($part, "\x01HIDE") !== false) {
                $bits = preg_split('/(\x01HIDE\d+\x01)/', $part, -1, PREG_SPLIT_DELIM_CAPTURE);
                foreach ($bits as $k => $bit) {
                    if ($k % 2 === 1) {
                        $keep = $open;
                        $flush();
                        $out .= $bit;
                        $open = $keep;
                        $buf .= $openers();
                    } else {
                        $buf .= $bit;
                    }
                }
                continue;
            }
            $buf .= $part;
            continue;
        }
        if (!preg_match('#^<(/?)([a-z][a-z0-9]*)#i', $part, $m)) {
            if ($depth === 0) $buf .= $part; else $out .= $part;
            continue;
        }
        $closing = $m[1] === '/';
        $name = strtolower($m[2]);

        if ($name === 'hr' && $depth === 0) {
            $keep = $open;
            $flush();
            $out .= $part;
            $open = $keep;
            $buf .= $openers();
            continue;
        }

        if (!isset($isBlock[$name])) {
            if ($depth === 0) {
                if (isset($isInline[$name])) {
                    if ($closing) {
                        $k = array_search($name, array_reverse($open, true), true);
                        if ($k === false) continue;
                        unset($open[$k]);
                        $open = array_values($open);
                    } elseif (substr($part, -2) !== '/>') {
                        $open[] = $name;
                    }
                }
                $buf .= $part;
            } else {
                $out .= $part;
            }
            continue;
        }
        if ($closing) {
            $depth = max(0, $depth - 1);
            $out .= $part;
            if ($depth === 0 && $open) {
                $open = array_values(array_filter($open, fn($t) => $t !== 'a'));
                $buf .= $openers();
            }
            continue;
        }
        if ($depth === 0) {
            $keep = $open;
            $flush();
            $open = $keep;
        }
        $out .= $part;
        $depth++;
    }
    $open = [];
    $flush();

    $out = preg_replace('#<p>\s*</p>#', '', $out);
    return str_replace("\x02PARA\x02", '', $out);
}

function richtextBalance(string $html): string {
    if (!str_contains($html, '<')) return $html;
    $parts = preg_split('/(<\/?[a-z][a-z0-9]*(?:\s[^>]*)?>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false || count($parts) < 2) return $html;
    static $void = ['br' => true, 'hr' => true, 'img' => true, 'wbr' => true, 'input' => true];
    static $inline = ['a' => true, 'strong' => true, 'b' => true, 'em' => true, 'i' => true, 'u' => true, 's' => true, 'sub' => true,
        'sup' => true, 'span' => true, 'mark' => true, 'kbd' => true, 'code' => true, 'cite' => true, 'small' => true, 'abbr' => true,
        'ins' => true, 'button' => true];
    static $parent = ['li' => ['ul' => true, 'ol' => true], 'tr' => ['table' => true], 'td' => ['tr' => true], 'th' => ['tr' => true],
        'summary' => ['details' => true]];
    static $closesP = ['p' => true, 'div' => true, 'blockquote' => true, 'ul' => true, 'ol' => true, 'table' => true, 'details' => true,
        'pre' => true, 'hr' => true, 'h1' => true, 'h2' => true, 'h3' => true, 'h4' => true, 'h5' => true, 'h6' => true];
    $out = '';
    $stack = [];
    $closeTo = static function (int $k, bool $reopenInline) use (&$stack, &$out, $inline): array {
        $again = [];
        while (count($stack) - 1 > $k) {
            $e = array_pop($stack);
            if ($e[2]) continue;
            $out .= '</' . $e[0] . '>';
            if ($reopenInline && isset($inline[$e[0]])) array_unshift($again, $e);
        }
        return $again;
    };
    foreach ($parts as $i => $p) {
        if ($i % 2 === 0) {
            $out .= $p;
            continue;
        }
        preg_match('/^<(\/?)([a-z][a-z0-9]*)/', $p, $m);
        $name = $m[2];
        if ($m[1] === '') {
            if (isset($closesP[$name])) {
                for ($k = count($stack) - 1; $k >= 0; $k--) {
                    $n = $stack[$k][0];
                    if ($n === 'table' || $n === 'td' || $n === 'th') break;
                    if ($n === 'p' && !$stack[$k][2]) {
                        $closeTo($k, false);
                        array_pop($stack);
                        $out .= '</p>';
                        break;
                    }
                }
            }
            $top = $stack ? $stack[count($stack) - 1] : null;
            $orphan = isset($parent[$name]) && ($top === null || $top[2] || !isset($parent[$name][$top[0]]));
            if (!$orphan && $name === 'a') {
                foreach ($stack as $e) {
                    if ($e[0] === 'a' && !$e[2]) {
                        $orphan = true;
                        break;
                    }
                }
            }
            if ($orphan) {
                $stack[] = [$name, $p, true];
                continue;
            }
            $out .= $p;
            if (!isset($void[$name])) $stack[] = [$name, $p, false];
            continue;
        }
        $k = count($stack) - 1;
        for (; $k >= 0; $k--) {
            if ($stack[$k][0] === $name) break;
            if (isset($inline[$name]) && !isset($inline[$stack[$k][0]]) && !$stack[$k][2]) {
                $k = -1;
                break;
            }
        }
        if ($k < 0) continue;
        $again = $closeTo($k, isset($inline[$name]));
        $e = array_pop($stack);
        if (!$e[2]) $out .= $p;
        foreach ($again as $a) {
            $out .= $a[1];
            $stack[] = $a;
        }
    }
    while ($stack) {
        $e = array_pop($stack);
        if (!$e[2]) $out .= '</' . $e[0] . '>';
    }
    return $out;
}
