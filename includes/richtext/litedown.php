<?php

const RICHTEXT_SPOILERS_MAX = 500;

function richtextFlarumAttrs(string $raw): array {
    $out = [];
    if (preg_match_all('/([a-z_]+)=(?:&quot;(.*?)&quot;|&#039;(.*?)&#039;|([^\s\]]*))/i', $raw, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $out[strtolower($m[1])] = ($m[2] ?? '') !== '' ? $m[2] : ((($m[3] ?? '') !== '') ? $m[3] : ($m[4] ?? ''));
        }
    }
    return $out;
}

function richtextFences(string $s, callable $keep): string {
    if (!preg_match('/^[ \t]{0,3}(?:`{3}|~{3})/m', $s)) return $s;
    $lines = explode("\n", $s);
    $closers = [];
    foreach ($lines as $i => $line) {
        if (preg_match('/^[ \t]{0,3}(`{3,}|~{3,})[ \t]*$/', $line, $m)) $closers[$m[1]][] = $i;
    }
    if (!$closers) return $s;
    $tildes = array_values(array_filter(array_keys($closers), fn($r) => $r[0] === '~'));
    usort($tildes, fn($a, $b) => strlen($b) <=> strlen($a));
    $next = [];
    $out = [];
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $line = $lines[$i];
        $j = null;
        if (preg_match('/^[ \t]{0,3}(`{3,}|~{3,})[^`]*$/', $line, $m)) {
            $runs = $m[1][0] === '~' ? array_filter($tildes, fn($r) => strlen($r) <= strlen($m[1])) : (isset($closers[$m[1]]) ? [$m[1]] : []);
            foreach ($runs as $run) {
                $list = $closers[$run];
                $k = $next[$run] ?? 0;
                while ($k < count($list) && $list[$k] < $i + 2) $k++;
                $next[$run] = $k;
                if ($k < count($list)) {
                    $j = $list[$k];
                    break;
                }
            }
        }
        if ($j !== null) {
            $out[] = $keep('<pre class="rt-code"><code>' . implode("\n", array_slice($lines, $i + 1, $j - $i - 1)) . '</code></pre>', implode("\n", array_slice($lines, $i, $j - $i + 1)));
            $i = $j;
            continue;
        }
        $out[] = $line;
    }
    return implode("\n", $out);
}

function richtextCode(string $s, string $format, callable $keep): string {
    $block = fn($m) => $keep('<pre class="rt-code"><code>' . trim($m[1], "\n") . '</code></pre>', $m[0]);
    if ($format !== 'markdown') {
        $s = richtextUpToLast($s, '[/code]', fn($h) => preg_replace_callback('/\[code(?:=[^\]\n]{0,32})?\](.*?)\[\/code\]/is', $block, $h) ?? $h);
    }
    if ($format === 'bbcode') return $s;
    $s = richtextFences($s, $keep);
    if ($format === 'markdown') $s = preg_replace_callback('/^[ \t]{0,3}```[a-z0-9+#-]*\n(.*?)```/ims', $block, $s) ?? $s;
    return preg_replace_callback('/(?<!`)(`+)(?!`)([^\n]+?)(?<!`)\1(?!`)/',
        fn($m) => $keep('<code class="rt-inline">' . trim($m[2], " \t") . '</code>', $m[0]), $s) ?? $s;
}

const RICHTEXT_ESCAPED = '/\x03(3[3-9]|[4-9]\d|1[01]\d|12[0-6])\x03/';

function richtextEscapes(string $s): string {
    return preg_replace_callback('/\\\\(&(?:gt|lt|amp|quot|#039);|[\\\\`*_{}\[\]()#+\-.!~^|:@=])/',
        static fn($m) => "\x03" . ord(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')) . "\x03", $s) ?? $s;
}

function richtextUnescape(string $s, bool $html = false): string {
    if (!str_contains($s, "\x03")) return $s;
    return preg_replace_callback(RICHTEXT_ESCAPED, static fn($m) => $html ? htmlspecialchars(chr((int)$m[1]), ENT_QUOTES, 'UTF-8') : chr((int)$m[1]), $s) ?? $s;
}

function richtextFlarumRules(string $s, array $cfg, bool $loose): string {
    $s = richtextEscapes($s);
    $s = preg_replace('/@&quot;((?:(?!&quot;)[^\n]){1,64})&quot;#[pug]\d+/', '@$1', $s) ?? $s;
    $s = preg_replace_callback('/\[upl-image-preview\b([^\[\]<]*+)\]/i', function ($m) use ($cfg) {
        $a = richtextFlarumAttrs($m[1]);
        return richtextImgTag($a['url'] ?? '', $a['alt'] ?? '', $cfg);
    }, $s) ?? $s;
    $s = richtextNested($s, 'upl-image\b(?<v>[^\[\]<]*+)', 'upl-image',
        fn($b, $v) => richtextImgTag(richtextFlarumAttrs($v)['url'] ?? '', $b, $cfg), '<', 1);
    $s = richtextNested($s, 'upl-text-preview\b(?<v>[^\[\]<]*+)', 'upl-text-preview', function ($b, $v) use ($cfg) {
        $a = richtextLinkAttrs(richtextAddress(richtextFlarumAttrs($v)['url'] ?? ''), $cfg);
        return $a === '' ? $b : '<a' . $a . '>' . $b . '</a>';
    }, '', 1);
    $s = richtextNested($s, 'upl-file\b[^\[\]<]*+', 'upl-file',
        fn($b) => '<span class="rt-file"><i class="bi bi-paperclip" aria-hidden="true"></i> ' . $b . '</span>', '', 1);
    $s = richtextNested($s, 'img(?<v>(?:=[^\[\]\s<]*+)?(?:\s++[a-z_]++=[^\[\]<]*+)?+)', 'img', function ($b, $v) use ($cfg) {
        $src = trim($b) !== '' ? trim($b) : (preg_match('/^=(\S+)/', $v, $m) ? $m[1] : '');
        $a = richtextFlarumAttrs((string)preg_replace('/^=\S*/', '', $v));
        return richtextImgTag($src, $a['alt'] ?? ($a['title'] ?? ''), $cfg);
    }, '<', 1);
    $s = preg_replace('/\[quote\s+author=(?:&quot;|&#039;)?([^\]\n]{1,64}?)(?:&quot;|&#039;)?\]/i', '[quote=$1]', $s) ?? $s;
    $s = preg_replace('/\[spoiler\s+title=(?:&quot;|&#039;)?([^\]\n]{1,80}?)(?:&quot;|&#039;)?\]/i', '[spoiler=$1]', $s) ?? $s;
    $s = richtextNested($s, 'del', 'del', fn($b) => '<s>' . $b . '</s>');
    $s = richtextPipeTables($s);
    $s = richtextBbcodeRules($s, $cfg);
    return richtextUnescape(richtextLitedownRules($s, $cfg, false, $loose), true);
}

function richtextLitedownRules(string $s, array $cfg, bool $md, bool $loose): string {
    $held = [];
    $hold = function (string $html) use (&$held): string {
        $held[] = $html;
        return "\x05" . (count($held) - 1) . "\x05";
    };
    $s = preg_replace_callback('/<[^<>]*>/', fn($m) => $hold($m[0]), $s) ?? $s;
    $spoilers = 0;
    $spoiler = function ($m) use ($hold, &$spoilers) {
        if (++$spoilers > RICHTEXT_SPOILERS_MAX) return $m[0];
        return $hold('<span class="rt-ispoiler" tabindex="0">') . $m[1] . $hold('</span>');
    };
    if ($md) {
        $s = preg_replace_callback('/^\|\|((?:[^|]++|\|(?!\|))++)\|\|[ \t]*$/m', function ($m) use ($hold, &$spoilers) {
            if (++$spoilers > RICHTEXT_SPOILERS_MAX) return $m[0];
            return $hold(richtextSpoilerOpen('Spoiler')) . "\n" . $m[1] . "\n" . $hold('</div></details>');
        }, $s) ?? $s;
    }
    $s = richtextMarks($s, "\n", '\S!&lt;', '/&gt;!(?=\S)(.*?\S)!&lt;/', $spoiler);
    $s = richtextMarks($s, "\n", '\S\|\|', '/\|\|(?=\S)(.*?\S)\|\|/', $spoiler);

    $refs = $used = [];
    $def = '/^[ \t]{0,3}\[' . ($md ? '(?!\^)' : '') . '([^\]\n]{1,100})\]:[ \t]*(https?:\/\/\S+)(?:[ \t]+(?:&quot;[^\n]*&quot;|&#039;[^\n]*&#039;|\([^\n]*\)))?[ \t]*$/mi';
    if (preg_match_all($def, $s, $m)) {
        foreach ($m[1] as $i => $name) $refs[mb_strtolower($name)] ??= $m[2][$i];
    }
    $ref = function (string $name) use ($refs, &$used): ?string {
        $name = mb_strtolower($name);
        if (isset($refs[$name])) $used[$name] = true;
        return $refs[$name] ?? null;
    };

    $title = '(?:[ \t]+(?:&quot;(?:[^&\n]++|&(?!quot;))*+&quot;|&#039;(?:[^&\n]++|&(?!#039;))*+&#039;))?';
    $address = '((?:[^\s()]++|\([^\s()]*+\))++)';
    $s = preg_replace_callback('/!\[([^\[\]\n]*+)\]\([ \t]*' . $address . $title . '[ \t]*\)/', function ($m) use ($hold, $cfg) {
        $img = richtextImgTag($m[2], $m[1], $cfg);
        return $img === '' ? $m[0] : $hold($img);
    }, $s) ?? $s;
    $s = preg_replace_callback('/!\[([^\[\]\n]*+)\]\[([^\[\]\n]*+)\]/', function ($m) use ($hold, $ref, $cfg) {
        $url = $ref($m[2] !== '' ? $m[2] : $m[1]);
        $img = $url === null ? '' : richtextImgTag($url, $m[1], $cfg);
        return $img === '' ? $m[0] : $hold($img);
    }, $s) ?? $s;
    $link = function (string $label, string $url, string $whole) use ($cfg, $hold): string {
        $raw = richtextAddress($url);
        if (richtextSafeUrl($raw) === null) {
            if (preg_match('#[./:]#', $raw)) richtextLost($cfg);
            return $whole;
        }
        $a = richtextLinkAttrs($raw, $cfg);
        return $a === '' ? $label : $hold('<a' . $a . '>') . $label . $hold('</a>');
    };
    $s = preg_replace_callback('/(?<!!)\[((?:[^\[\]\n]++|\[[^\[\]\n]*+\])*+)\]\([ \t]*' . $address . $title . '[ \t]*\)/',
        fn($m) => $link($m[1], $m[2], $m[0]), $s) ?? $s;
    if ($refs) {
        $s = preg_replace_callback('/(?<!!)\[([^\[\]\n]+)\](?:\[([^\[\]\n]*)\])?(?!:[ \t]*https?:\/\/)/', function ($m) use ($link, $ref) {
            $url = $ref(($m[2] ?? '') !== '' ? $m[2] : $m[1]);
            return $url === null ? $m[0] : $link($m[1], $url, $m[0]);
        }, $s) ?? $s;
        $s = preg_replace_callback($def, fn($m) => $loose && !isset($used[mb_strtolower($m[1])]) ? $m[0] : '', $s) ?? $s;
    }
    $s = preg_replace_callback('/&lt;(https?:\/\/(?:[^&\s]++|&(?![gl]t;))++)&gt;/i', fn($m) => $link($m[1], $m[1], $m[0]), $s) ?? $s;
    if ($md) $s = richtextNotes($s, $hold, $loose);

    $urls = [];
    $s = richtextAddressesOut($s, $urls);
    $s = richtextLitedownBlocks($s, $hold, 0, $md);

    $s = richtextMarks($s, "\n\n", '\S\*\*', '/\*\*(?=\S)(.*?\S)\*\*/s', '<strong>$1</strong>');
    $s = richtextMarks($s, "\n\n", '\S__(?!\w)', '/(?<!\w)__(?=\S)(.*?\S)__(?!\w)/su', '<strong>$1</strong>');
    $s = preg_replace('/(?<![\w*])\*(?=[^\s*])([^*\n]*?[^\s*])\*(?![\w*])/u', '<em>$1</em>', $s) ?? $s;
    $s = preg_replace('/(?<![\w_])_(?=[^\s_])([^_\n]*?[^\s_])_(?![\w_])/u', '<em>$1</em>', $s) ?? $s;
    $s = richtextMarks($s, "\n", '\S~~', '/~~(?=\S)(.*?\S)~~/', '<s>$1</s>');
    if ($md) {
        $s = richtextMarks($s, "\n\n", '\S==', '/==(?=\S)(.*?\S)==/s', '<mark class="rt-mark">$1</mark>');
        $s = preg_replace('/(?<!~)~(?=[^\s~])([^~\n]*[^\s~])~(?!~)/', '<sub>$1</sub>', $s) ?? $s;
        $s = preg_replace('/(?<!\[)\^(?=[^\s^])([^^\n]*[^\s^\[])\^/', '<sup>$1</sup>', $s) ?? $s;
        foreach (['kbd', 'mark', 'ins', 'sub', 'sup', 'small', 'abbr'] as $tag) {
            $s = richtextUpToLast($s, '&lt;/' . $tag . '&gt;', fn($h) => preg_replace('/&lt;' . $tag . '&gt;(.*?)&lt;\/' . $tag . '&gt;/is', '<' . $tag . '>$1</' . $tag . '>', $h) ?? $h);
        }
    } else {
        $s = preg_replace('/\^\(([^()\n]+)\)/', '<sup>$1</sup>', $s) ?? $s;
        $s = preg_replace('/\^([^\s^()<]+)/', '<sup>$1</sup>', $s) ?? $s;
        $s = preg_replace('/(?<!~)~\(([^()\n]+)\)/', '<sub>$1</sub>', $s) ?? $s;
        $s = preg_replace('/(?<!~)~([^\s~()<]+)/u', '<sub>$1</sub>', $s) ?? $s;
    }

    $s = preg_replace_callback('/\x06(\d+)\x06/', fn($m) => $urls[(int)$m[1]] ?? '', $s) ?? $s;
    return preg_replace_callback('/\x05(\d+)\x05/', fn($m) => $held[(int)$m[1]] ?? '', $s) ?? $s;
}

function richtextNotes(string $s, callable $hold, bool $loose): string {
    $def = '/^[ \t]{0,3}\[\^([^\]\n]{1,32})\]:[ \t]*(\S[^\n]*)$/m';
    if (!preg_match_all($def, $s, $m)) return $s;
    $notes = $order = $gone = [];
    foreach ($m[1] as $i => $name) $notes[$name] ??= $m[2][$i];
    $id = static fn($name): string => 'fn-' . preg_replace('/[^a-z0-9]+/i', '-', (string)$name);
    $s = preg_replace_callback('/^[ \t]{0,3}\[\^[^\]\n]{1,32}\]:[^\n]*$|\[\^([^\]\n]{1,32})\]/m', function ($m) use ($notes, &$order, $hold, $id) {
        if (!isset($m[1], $notes[$m[1]])) return $m[0];
        $order[$m[1]] ??= count($order) + 1;
        return $hold('<sup class="rt-fn"><a href="#' . $id($m[1]) . '">' . $order[$m[1]] . '</a></sup>');
    }, $s) ?? $s;
    $s = preg_replace_callback($def, function ($m) use ($order, &$gone, $loose) {
        $first = isset($order[$m[1]]) && !isset($gone[$m[1]]);
        $gone[$m[1]] = true;
        return $first || !$loose ? '' : $m[0];
    }, $s) ?? $s;
    if (!$order) return $s;
    $list = '';
    foreach (array_keys($order) as $name) $list .= $hold('<li id="' . $id($name) . '">') . $notes[$name] . $hold('</li>');
    return rtrim($s, " \t\n") . "\n\n" . $hold('<ol class="rt-list rt-footnotes">') . $list . $hold('</ol>');
}

function richtextMarks(string $s, string $between, string $end, string $re, string|callable $to): string {
    if (!preg_match('/' . $end . '/', $s)) return $s;
    $parts = explode($between, $s);
    foreach ($parts as $i => $part) {
        if (!preg_match('/^.*' . $end . '/s', $part, $m)) continue;
        $done = is_string($to) ? preg_replace($re, $to, $m[0]) : preg_replace_callback($re, $to, $m[0]);
        if ($done !== null) $parts[$i] = $done . substr($part, strlen($m[0]));
    }
    return implode($between, $parts);
}

const RICHTEXT_RULE_LINE = '/^[ \t]{0,3}(?:(?:-[ \t]*+){3,}+|(?:\*[ \t]*+){3,}+|(?:_[ \t]*+){3,}+)$/m';

function richtextListLines(string $s, callable $hold, bool $md): string {
    return preg_replace_callback('/(?:^[ \t]*+(?:[-*+]|\d{1,' . ($md ? 3 : 9) . '}[.)])[ \t]++[^\n]*+(?:\n|$))++/m', function ($m) use ($hold, $md) {
        $items = [];
        foreach (explode("\n", rtrim($m[0], "\n")) as $line) {
            preg_match('/^([ \t]*+)([-*+]|\d++[.)])[ \t]++(.*)$/s', $line, $p);
            $items[] = [strlen(str_replace("\t", '    ', $p[1])), strlen($p[2]) > 1, $p[3]];
        }
        return richtextListTree($items, $hold, $md, 1) . "\n";
    }, $s) ?? $s;
}

function richtextListTree(array $items, callable $hold, bool $tasks, int $level): string {
    $out = '';
    for ($i = 0, $n = count($items); $i < $n;) {
        [$indent, $ordered] = $items[$i];
        $li = '';
        $task = false;
        while ($i < $n && $items[$i][1] === $ordered) {
            $words = $items[$i++][2];
            $under = [];
            while ($i < $n && $level < RICHTEXT_NEST_MAX && $items[$i][0] >= $indent + 2) $under[] = $items[$i++];
            $class = '';
            if ($tasks && !$ordered && preg_match('/^\[( |x|X)\]\s*(.*)$/s', $words, $t)) {
                $task = true;
                $class = ' class="rt-task' . ($t[1] === ' ' ? '' : ' rt-task-done') . '"';
                $words = $hold('<span class="rt-task-box" aria-hidden="true">' . ($t[1] === ' ' ? '<i class="bi bi-square"></i>' : '<i class="bi bi-check-square"></i>') . '</span>') . ' ' . $t[2];
            }
            $li .= $hold('<li' . $class . '>') . $words . ($under ? richtextListTree($under, $hold, $tasks, $level + 1) : '') . $hold('</li>');
        }
        $out .= $ordered ? $hold('<ol class="rt-list rt-list-num">') . $li . $hold('</ol>')
                         : $hold('<ul class="rt-list' . ($task ? ' rt-list-task' : '') . '">') . $li . $hold('</ul>');
    }
    return $out;
}

function richtextLitedownBlocks(string $s, callable $hold, int $depth, bool $md): string {
    $s = preg_replace_callback('/(?:^[ \t]{0,3}&gt;[^\n]*+(?:\n|$))++/m', function ($m) use ($hold, $depth, $md) {
        $lines = explode("\n", rtrim($m[0], "\n"));
        $spoiler = true;
        foreach ($lines as $l) {
            if (!preg_match('/^[ \t]{0,3}&gt;!/', $l)) { $spoiler = false; break; }
        }
        $strip = $spoiler ? '/^[ \t]{0,3}&gt;![ \t]?/' : '/^[ \t]{0,3}&gt;[ \t]?/';
        $inner = implode("\n", array_map(fn($l) => (string)preg_replace($strip, '', $l), $lines));
        $kind = $md && preg_match('/^\[!(note|tip|important|warning|caution)\][ \t]*\n?/i', $inner, $k) ? strtolower($k[1]) : '';
        if ($kind !== '') $inner = substr($inner, strlen($k[0]));
        if ($depth < 4) $inner = richtextLitedownBlocks($inner, $hold, $depth + 1, $md);
        if ($kind !== '') {
            return $hold('<div class="rt-callout rt-callout-' . $kind . '"><div class="rt-callout-k">' . richtextSay('rt.callout.' . $kind, ucfirst($kind)) . '</div>') . $inner . $hold('</div>') . "\n";
        }
        return ($spoiler
            ? $hold(richtextSpoilerOpen('Spoiler')) . $inner . $hold('</div></details>')
            : $hold('<blockquote class="rt-quote">') . $inner . $hold('</blockquote>')) . "\n";
    }, $s) ?? $s;
    $s = preg_replace_callback('/^[ \t]{0,3}(#{1,6})[ \t]+([^\n]*?)(?:[ \t]+#+)?[ \t]*$/m', function ($m) use ($hold) {
        $tag = strlen($m[1]) <= 2 ? 'h4' : (strlen($m[1]) <= 5 ? 'h5' : 'h6');
        return $hold('<' . $tag . ' class="rt-h rt-h' . strlen($m[1]) . '">') . $m[2] . $hold('</' . $tag . '>');
    }, $s) ?? $s;
    $s = preg_replace_callback('/^([^\x00\x01\x05\n][^\n]*)\n[ \t]{0,3}(=+|-+)[ \t]*$/m', function ($m) use ($hold) {
        if (trim($m[1], " \t") === '') return $m[0];
        $tag = $m[2][0] === '=' ? 'h4' : 'h5';
        return $hold('<' . $tag . ' class="rt-h rt-h' . ($m[2][0] === '=' ? '1' : '2') . '">') . trim($m[1], " \t") . $hold('</' . $tag . '>');
    }, $s) ?? $s;
    $s = preg_replace_callback(RICHTEXT_RULE_LINE, fn() => $hold('<hr class="rt-hr">'), $s) ?? $s;
    return richtextListLines($s, $hold, $md);
}
