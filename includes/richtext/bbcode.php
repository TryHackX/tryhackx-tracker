<?php

function richtextSafeColor(string $c): ?string {
    $c = strtolower(trim(html_entity_decode($c, ENT_QUOTES, 'UTF-8')));
    if (preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/', $c)) return $c;
    static $named = [
        'black', 'silver', 'gray', 'grey', 'white', 'maroon', 'red', 'purple', 'fuchsia', 'green',
        'lime', 'olive', 'yellow', 'navy', 'blue', 'teal', 'aqua', 'cyan', 'magenta', 'orange',
        'pink', 'brown', 'gold', 'violet', 'indigo', 'coral', 'salmon', 'crimson', 'khaki',
        'lavender', 'turquoise', 'tan', 'beige', 'ivory', 'plum', 'orchid', 'tomato', 'skyblue',
        'lightblue', 'lightgreen', 'darkblue', 'darkgreen', 'darkred', 'transparent',
    ];
    return in_array($c, $named, true) ? $c : null;
}

function richtextSafeSize(string $v): ?int {
    $v = trim(html_entity_decode($v, ENT_QUOTES, 'UTF-8'));
    if (preg_match('/^0+\s*%?$/', $v)) return null;
    if (preg_match('/^(\d{1,3})\s*%$/', $v, $m)) {
        $px = (int)round(16 * ((int)$m[1] / 100));
    } elseif (preg_match('/^(\d{1,4})$/', $v, $m)) {
        $n = (int)$m[1];
        $px = $n <= 7 ? [1 => 10, 2 => 12, 3 => 14, 4 => 16, 5 => 20, 6 => 24, 7 => 30][$n] : $n;
    } else {
        return null;
    }
    return max(9, min(32, $px));
}

function richtextSafeFont(string $name): ?string {
    $n = strtolower(trim(html_entity_decode($name, ENT_QUOTES, 'UTF-8')));
    static $map = [
        'courier' => 'mono', 'courier new' => 'mono', 'consolas' => 'mono', 'monaco' => 'mono',
        'menlo' => 'mono', 'monospace' => 'mono', 'lucida console' => 'mono',
        'times' => 'serif', 'times new roman' => 'serif', 'georgia' => 'serif', 'garamond' => 'serif',
        'serif' => 'serif', 'palatino' => 'serif', 'book antiqua' => 'serif',
        'arial' => 'sans', 'helvetica' => 'sans', 'verdana' => 'sans', 'tahoma' => 'sans',
        'segoe ui' => 'sans', 'sans-serif' => 'sans', 'trebuchet ms' => 'sans', 'calibri' => 'sans',
    ];
    return $map[$n] ?? null;
}

function richtextEmoji(): array {
    return [
        'rocket' => '🚀', 'thumbsup' => '👍', 'thumbsdown' => '👎', 'warning' => '⚠️',
        'check' => '✅', 'x' => '❌', 'fire' => '🔥', 'star' => '⭐', 'bulb' => '💡',
        'lock' => '🔒', 'unlock' => '🔓', 'eyes' => '👀', 'tada' => '🎉', 'zap' => '⚡',
        'bug' => '🐛', 'wrench' => '🔧', 'package' => '📦', 'book' => '📖', 'link' => '🔗',
        'question' => '❓', 'exclamation' => '❗', 'heart' => '❤️', 'smile' => '🙂',
        'cry' => '😢', 'thinking' => '🤔', 'clap' => '👏', 'ok' => '👌', 'point_right' => '👉',
    ];
}

function richtextPipeTables(string $s): string {
    return preg_replace_callback('/^(\|.+\|)\n(\|[ \t:|-]+\|)\n((?:\|.*\|\n?)*+)/m', function ($m) {
        $cells = function (string $line): array {
            $line = trim($line, " \t");
            $line = preg_replace('/^\||\|$/', '', $line);
            return array_map(static fn(string $c): string => trim($c, " \t"), explode('|', $line));
        };
        $align = [];
        foreach ($cells($m[2]) as $spec) {
            $l = str_starts_with($spec, ':');
            $r = str_ends_with($spec, ':');
            $align[] = $l && $r ? 'center' : ($r ? 'right' : ($l ? 'left' : ''));
        }
        $td = function (array $vals, string $tag) use ($align): string {
            $out = '';
            foreach ($vals as $i => $v) {
                $a = $align[$i] ?? '';
                $out .= '<' . $tag . ($a !== '' ? ' class="rt-t-' . $a . '"' : '') . '>' . $v . '</' . $tag . '>';
            }
            return '<tr>' . $out . '</tr>';
        };
        $html = $td($cells($m[1]), 'th');
        foreach (preg_split('/\n/', trim($m[3], " \t\n")) as $row) {
            if (trim($row, " \t") === '') continue;
            $html .= $td($cells($row), 'td');
        }
        return '<div class="rt-table-wrap"><table class="rt-table">' . $html . '</table></div>' . "\n";
    }, $s) ?? $s;
}

const RICHTEXT_NEST_MAX = 8;

function richtextNested(string $s, string $open, string $close, callable $fn, string $not = '', int $levels = RICHTEXT_NEST_MAX): string {
    if (!preg_match('/\[\/(?:' . $close . ')\]/i', $s)) return $s;
    $re = '/\[(?<o>(?:' . $open . ')\])(?<b>(?:[^\[' . $not . ']++|\[(?!(?&o)|\/(?:' . $close . ')\]))*+)\[\/(?:' . $close . ')\]/i';
    for ($i = 0; $i < $levels; $i++) {
        $next = preg_replace_callback($re, fn($m) => $fn($m['b'], $m['v'] ?? '') ?? strtr($m[0], '[', "\x04"), $s, -1, $n);
        if ($next === null || $n === 0) break;
        $s = $next;
    }
    return str_replace("\x04", '[', $s);
}

function richtextBbcodeRules(string $s, array $cfg): string {
    foreach (['b' => 'strong', 'i' => 'em', 'u' => 'u', 's' => 's', 'sub' => 'sub', 'sup' => 'sup'] as $tag => $html) {
        $s = richtextNested($s, $tag, $tag, fn($b) => '<' . $html . '>' . $b . '</' . $html . '>');
    }

    $s = richtextNested($s, 'color=(?<v>[^\]<]{1,32})', 'color', function ($b, $v) {
        $c = richtextSafeColor($v);
        return $c === null ? $b : '<span class="rt-color" style="color:' . $c . '">' . $b . '</span>';
    });
    $s = richtextNested($s, 'size=(?<v>[^\]<]{1,12})', 'size', function ($b, $v) {
        $px = richtextSafeSize($v);
        return $px === null ? $b : '<span class="rt-size" style="font-size:' . $px . 'px">' . $b . '</span>';
    });
    $s = richtextNested($s, 'font=(?<v>[^\]<]{1,40})', 'font', function ($b, $v) {
        $f = richtextSafeFont($v);
        return $f === null ? $b : '<span class="rt-font-' . $f . '">' . $b . '</span>';
    });
    $s = richtextNested($s, '(?:highlight|mark)(?:=(?<v>[^\]<]{1,32}))?', 'highlight|mark', function ($b, $v) {
        $c = $v !== '' ? richtextSafeColor($v) : null;
        return '<mark class="rt-mark"' . ($c !== null ? ' style="background:' . $c . '"' : '') . '>' . $b . '</mark>';
    });

    foreach (['center', 'right', 'left'] as $al) {
        $s = richtextNested($s, $al, $al, fn($b) => '<div class="rt-' . $al . '">' . $b . '</div>');
    }
    $s = preg_replace('/\[hr\]|\[hr\s*\/\]/i', '<hr class="rt-hr">', $s) ?? $s;

    $s = richtextNested($s, 'quote(?:=(?:&quot;|&#039;)?(?<v>[^\]\n]{1,64}?)(?:&quot;|&#039;)?)?', 'quote',
        fn($b, $v) => '<blockquote class="rt-quote">' . ($v !== '' ? '<cite class="rt-cite">' . trim($v, " \t") . '</cite>' : '') . $b . '</blockquote>');
    $s = richtextNested($s, 'spoiler(?:=(?:&quot;|&#039;)?(?<v>[^\]\n]{1,80}?)(?:&quot;|&#039;)?)?', 'spoiler',
        fn($b, $v) => richtextSpoilerOpen($v !== '' ? trim($v, " \t") : 'Spoiler') . $b . '</div></details>');

    $s = richtextNested($s, 'img(?:=[^\[\]<]*+)?', 'img', fn($b) => richtextImgTag($b, '', $cfg), '<', 1);
    $s = richtextNested($s, 'youtube|yt', 'youtube|yt', function ($b) use ($cfg) {
        $id = richtextYoutubeId($b);
        if ($id === null) return $b;
        $url = 'https://www.youtube.com/watch?v=' . $id;
        $a = richtextLinkAttrs($url, $cfg);
        return $a === '' ? $url : '<a class="rt-video"' . $a . richtextYoutubeData($id, richtextYoutubeStart($b), $cfg)
                                . '><i class="bi bi-youtube" aria-hidden="true"></i> YouTube: ' . $id . '</a>';
    }, '', 1);
    $mailText = ($cfg['rt_links_text'] ?? '') === '1';
    $s = richtextNested($s, 'email(?:=(?<v>[^\]<]{1,190}))?', 'email', function ($b, $v) use ($mailText) {
        $e = $mailText ? null : richtextSafeEmail($v !== '' ? $v : $b);
        return $e === null ? $b : '<a href="mailto:' . richtextAttr($e) . '" rel="nofollow noopener">'
                                . ($v !== '' ? $b : htmlspecialchars($e, ENT_QUOTES, 'UTF-8')) . '</a>';
    }, '', 1);
    $s = richtextNested($s, 'url(?:=(?<v>[^\[\]<]++))?', 'url', function ($b, $v) use ($cfg) {
        $a = richtextLinkAttrs(richtextAddress($v !== '' ? $v : $b), $cfg);
        if ($a === '' && ($cfg['rt_links_text'] ?? '') !== '1') richtextLost($cfg);
        return $a === '' ? $b : '<a' . $a . '>' . $b . '</a>';
    }, '', 1);

    $s = richtextNested($s, 'thxrow', 'thxrow', fn($b) => richtextLabelRow($b), '', 1);
    $s = richtextNested($s, 'thxlabels(?:=(?<v>\d{1,2}))?', 'thxlabels', function ($b, $v) {
        $rowRe = '/<div class="rt-labels-row">(?:<img\b[^>]*>)*+<\/div>/';
        $body = preg_match_all($rowRe, $b, $rows) && richtextBare($rowRe, $b) ? implode('', $rows[0]) : richtextLabelRow($b);
        if ($body === null || $body === '') return $body;
        return '<div class="rt-labels rt-labels-c' . max(1, min(4, (int)($v ?: 1))) . '">' . $body . '</div>';
    }, '', 1);

    $s = richtextNested($s, 'list(?:=(?<v>[^\]<]{1,3}))?', 'list', function ($b, $v) {
        $items = richtextListItems($b);
        if ($items === null) return trim($b, " \t\n") === '' ? '' : null;
        $li = '<li>' . implode('</li><li>', $items) . '</li>';
        if ($v === '') return '<ul class="rt-list">' . $li . '</ul>';
        $kind = preg_match('/^[aA]$/', trim($v)) ? 'alpha' : (preg_match('/^[iI]$/', trim($v)) ? 'roman' : 'num');
        return '<ol class="rt-list rt-list-' . $kind . '">' . $li . '</ol>';
    });

    $s = richtextNested($s, 'table(?:=[^\[\]<]*+)?', 'table', function ($b) {
        $rowRe = '/\[tr\]((?:[^\[]++|\[(?!\/?tr\]))*+)\[\/tr\]/i';
        $cellRe = '/\[(th|td)\]((?:[^\[]++|\[(?!t[hd]\]|\/\1\]))*+)\[\/\1\]/i';
        if (!preg_match_all($rowRe, $b, $rm) || !richtextBare($rowRe, $b)) return trim($b, " \t\n") === '' ? '' : null;
        $rows = '';
        foreach ($rm[1] as $rowSrc) {
            if (trim($rowSrc, " \t\n") === '') continue;
            if (!preg_match_all($cellRe, $rowSrc, $cm, PREG_SET_ORDER) || !richtextBare($cellRe, $rowSrc)) return null;
            $cells = '';
            foreach ($cm as $c) {
                $tag = strtolower($c[1]) === 'th' ? 'th' : 'td';
                $cells .= '<' . $tag . '>' . trim($c[2], " \t\n") . '</' . $tag . '>';
            }
            $rows .= '<tr>' . $cells . '</tr>';
        }
        return $rows === '' ? null : '<div class="rt-table-wrap"><table class="rt-table">' . $rows . '</table></div>';
    });

    return $s;
}

function richtextSpoilerOpen(string $title): string {
    return '<details class="rt-spoiler"><summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i>' . $title
         . '</summary><div class="rt-spoiler-body">';
}

function richtextLabelRow(string $html): ?string {
    if (!richtextBare('/<img\b[^>]*>/', $html)) return null;
    if (!preg_match_all('/<img\b[^>]*>/', $html, $im)) return '';
    $imgs = array_map(static fn(string $t): string => preg_replace('/^<img class="rt-img"/', '<img class="rt-img rt-label"', $t) ?? $t, $im[0]);
    return '<div class="rt-labels-row">' . implode('', $imgs) . '</div>';
}

function richtextBare(string $re, string $s): bool {
    $rest = preg_replace($re, '', $s);
    return $rest !== null && trim($rest, " \t\n") === '';
}

function richtextListItems(string $body): ?array {
    $items = preg_split('/\[\*\]/', $body);
    if ($items === false || count($items) < 2 || trim((string)array_shift($items), " \t\n") !== '') return null;
    return array_map(static fn(string $i): string => trim($i, " \t\n"), $items);
}

function richtextUpToLast(string $s, string $close, callable $fn): string {
    $at = strripos($s, $close);
    if ($at === false) return $s;
    $cut = $at + strlen($close);
    return $fn(substr($s, 0, $cut)) . substr($s, $cut);
}
