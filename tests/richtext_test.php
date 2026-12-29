<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$cfg = [
    'desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1',
    'desc_max_chars' => '4000', 'desc_max_images' => '3', 'desc_max_links' => '10',
    'link_trusted_domains' => 'tryhackx.org',
];

$attacks = [
    '<script>alert(1)</script>',
    '<img src=x onerror=alert(1)>',
    '<svg/onload=alert(1)>',
    '<iframe src="https://evil.example"></iframe>',
    '<a href="javascript:alert(1)">x</a>',
    '<style>body{display:none}</style>',
    '"><script>alert(1)</script>',
    "<img src='x' onerror='alert(1)'>",
    '<body onload=alert(1)>',
    '<meta http-equiv="refresh" content="0;url=https://evil.example">',
    '<object data="https://evil.example"></object>',
    '<form action="https://evil.example"><input name=p></form>',
    '<!--[if IE]><script>alert(1)</script><![endif]-->',
    '<math><mtext><script>alert(1)</script></mtext></math>',
];
$leaked = [];
foreach (['bbcode', 'markdown'] as $fmt) {
    foreach ($attacks as $a) {
        $out = richtextRender($a, $fmt, $cfg);
        if (preg_match_all('/<\s*\/?\s*([a-zA-Z][a-zA-Z0-9]*)/', $out, $m)) {
            foreach ($m[1] as $tag) {
                if (!in_array(strtolower($tag), ['p', 'br', 'strong', 'em', 'u', 's', 'a', 'img',
                                                 'ul', 'li', 'blockquote', 'pre', 'code',
                                                 'h4', 'h5', 'h6'], true)) {
                    $leaked[] = $fmt . ': <' . $tag . '> from ' . mb_substr($a, 0, 40);
                }
            }
        }
        if (preg_match_all('/<[^>]*>/', $out, $tags)) {
            foreach ($tags[0] as $tag) {
                if (preg_match('/\son[a-z]+\s*=/i', $tag)) {
                    $leaked[] = $fmt . ': event handler in a real tag from ' . mb_substr($a, 0, 40);
                }
            }
        }
    }
}
check('not one of fourteen injection attempts produces a tag this file did not write',
      $leaked === [], implode(' | ', array_slice($leaked, 0, 4)));

$badUrls = [
    'javascript:alert(1)',
    'JaVaScRiPt:alert(1)',
    "java\tscript:alert(1)",
    "java\nscript:alert(1)",
    'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
    'vbscript:msgbox(1)',
    'file:///etc/passwd',
    ' javascript:alert(1)',
];
$bad = [];
foreach ($badUrls as $u) {
    if (richtextSafeUrl($u) !== null) $bad[] = 'safeUrl accepted ' . $u;
    foreach ([
        ['bbcode', '[url=' . $u . ']click[/url]'],
        ['bbcode', '[img]' . $u . '[/img]'],
        ['markdown', '[click](' . $u . ')'],
        ['markdown', '![x](' . $u . ')'],
    ] as [$fmt, $src]) {
        $out = richtextRender($src, $fmt, $cfg);
        if (preg_match('/(?:href|src)\s*=\s*"([^"]*)"/i', $out, $m)) {
            if (!preg_match('#^https?://#i', $m[1])) $bad[] = $fmt . ' emitted ' . $m[1];
        }
    }
}
check('a javascript:, data: or file: URL never becomes an href or a src',
      $bad === [], implode(' | ', array_slice($bad, 0, 4)));

check('an ordinary https link is accepted', richtextSafeUrl('https://example.org/a?b=1#c') !== null);
check('http is accepted for rendering (only the SOURCE field demands TLS)',
      richtextSafeUrl('http://example.org/a') !== null);

$out = richtextRender('[code][b]not bold[/b] <b>nor this</b>[/code]', 'bbcode', $cfg);
check('BBCode inside [code] is shown, not interpreted',
      str_contains($out, '[b]not bold[/b]') && !str_contains($out, '<strong>'), $out);
check('… and HTML inside [code] is still escaped', str_contains($out, '&lt;b&gt;'), $out);

$out = richtextRender("```\n**not bold** <i>nor this</i>\n```", 'markdown', $cfg);
check('Markdown inside a fenced block is shown, not interpreted',
      str_contains($out, '**not bold**') && !str_contains($out, '<strong>'), $out);

$out = richtextRender('`[b]x[/b]`', 'markdown', $cfg);
check('an inline code span is left alone too', str_contains($out, '[b]x[/b]'), $out);

$b = richtextRender('[b]a[/b] [i]b[/i] [u]c[/u] [s]d[/s]', 'bbcode', $cfg);
check('BBCode emphasis renders',
      str_contains($b, '<strong>a</strong>') && str_contains($b, '<em>b</em>')
      && str_contains($b, '<u>c</u>') && str_contains($b, '<s>d</s>'), $b);

$m = richtextRender('**a** *b* ~~c~~', 'markdown', $cfg);
check('Markdown emphasis renders',
      str_contains($m, '<strong>a</strong>') && str_contains($m, '<em>b</em>')
      && str_contains($m, '<s>c</s>'), $m);

$l = richtextRender("[list][*]one[*]two[/list]", 'bbcode', $cfg);
check('a BBCode list becomes a list', substr_count($l, '<li>') === 2, $l);

$l = richtextRender("- one\n- two\n- three", 'markdown', $cfg);
check('a Markdown list becomes a list', substr_count($l, '<li>') === 3, $l);

$q = richtextRender('[quote]said[/quote]', 'bbcode', $cfg);
check('a quote becomes a blockquote', str_contains($q, '<blockquote'), $q);

$out = richtextRender("text\n\n[code]x[/code]\n\nmore", 'bbcode', $cfg);
check('a code block is never nested inside a paragraph',
      !preg_match('#<p>\s*<pre#', $out), $out);
check('… and the text either side of it stays in paragraphs',
      substr_count($out, '<p>') === 2, $out);
$out = richtextRender("> quoted\n- a\n- b", 'markdown', $cfg);
check('a block never picks up a stray <br> from the line it ended on',
      !preg_match('#</blockquote>\s*<br>#', $out), $out);

$ext = richtextRender('[url=https://evil.example/x]go[/url]', 'bbcode', $cfg);
check('an off-site link is marked so the page can warn before following it',
      str_contains($ext, 'data-external="1"'), $ext);
$int = richtextRender('[url=https://tryhackx.org/x]go[/url]', 'bbcode', $cfg);
check('a trusted domain is not marked', !str_contains($int, 'data-external'), $int);
$sub = richtextRender('[url=https://files.tryhackx.org/x]go[/url]', 'bbcode', $cfg);
check('… and a subdomain of a trusted domain counts as trusted',
      !str_contains($sub, 'data-external'), $sub);
check('every rendered link carries rel="nofollow noopener noreferrer ugc"',
      str_contains($ext, 'nofollow') && str_contains($ext, 'noopener')
      && str_contains($ext, 'noreferrer') && str_contains($ext, 'ugc'), $ext);
check('an image never leaks the referrer to the host serving it',
      str_contains(richtextRender('[img]https://x.example/a.png[/img]', 'bbcode', $cfg),
                   'referrerpolicy="no-referrer"'));

check('an empty source link is allowed — the field is optional',
      richtextValidateSourceUrl('', $cfg) === null);
check('plain HTTP is refused, and the message says why',
      str_contains((string)richtextValidateSourceUrl('http://example.org/a', $cfg), 'https://'));
check('a javascript: link is refused', richtextValidateSourceUrl('javascript:alert(1)', $cfg) !== null);
check('credentials in the URL are refused',
      richtextValidateSourceUrl('https://user:pw@example.org/a', $cfg) !== null);
check('localhost is refused', richtextValidateSourceUrl('https://localhost/a', $cfg) !== null);
check('a private address is refused', richtextValidateSourceUrl('https://192.168.1.10/a', $cfg) !== null);
check('a host with no domain is refused', richtextValidateSourceUrl('https://intranet/a', $cfg) !== null);
check('an ordinary https link is accepted',
      richtextValidateSourceUrl('https://example.org/torrent/123', $cfg) === null);

check('a description over the character limit is refused',
      richtextValidate(str_repeat('a', 4001), 'bbcode', $cfg) !== null);
check('one at the limit is accepted',
      richtextValidate(str_repeat('a', 4000), 'bbcode', $cfg) === null);
check('too many images are refused, counting both syntaxes',
      richtextValidate(str_repeat('[img]https://a.example/x.png[/img]', 4), 'bbcode', $cfg) !== null
      && richtextValidate(str_repeat('![x](https://a.example/x.png)', 4), 'markdown', $cfg) !== null);
check('a format the operator has switched off is refused',
      richtextValidate('x', 'markdown', ['desc_allow_markdown' => '0', 'desc_allow_bbcode' => '1']) !== null);
check('with both formats off, bbcode is still offered rather than nothing',
      richtextFormats(['desc_allow_bbcode' => '0', 'desc_allow_markdown' => '0', 'desc_allow_flarum' => '0']) === ['bbcode']);

$ex = richtextExcerpt('[b]bold[/b] <script>x</script> and **more**');
check('an excerpt carries no markup and no HTML',
      !str_contains($ex, '<') && !str_contains($ex, '[b]') && !str_contains($ex, '**'), $ex);
check('a long excerpt is cut and marked', mb_strlen(richtextExcerpt(str_repeat('word ', 100), 60)) <= 60);

$auto = fn(?string $json) => richtextAutoSourceUrl($json, $cfg);

check('auto source: a link on a trusted domain is published',
      $auto('{"url":"https://tryhackx.org/d/12-thread","post_id":3}') === 'https://tryhackx.org/d/12-thread');
check('auto source: a subdomain of a trusted domain counts as trusted',
      $auto('{"url":"https://forum.tryhackx.org/d/12"}') === 'https://forum.tryhackx.org/d/12');
check("auto source: somebody else's domain is NOT published",
      $auto('{"url":"https://elsewhere.example/post/1"}') === null);
check('auto source: a javascript: URL is refused before the trust check',
      $auto('{"url":"javascript:alert(1)"}') === null);
check('auto source: plain http is refused like a typed link',
      $auto('{"url":"http://tryhackx.org/d/12"}') === null);
check('auto source: a ref with no url yields nothing',
      $auto('{"post_id":3,"discussion_id":9}') === null);
check('auto source: broken JSON yields nothing rather than an error',
      $auto('{not json') === null);
check('auto source: an empty ref yields nothing', $auto('') === null && $auto(null) === null);
check('auto source: credentials in the URL are refused',
      $auto('{"url":"https://user:pw@tryhackx.org/x"}') === null);

$hideCases = [
    'nested hide'                  => '[hide]a[hide]b[/hide] SECRET-TOKEN[/hide]',
    'hide closed by postshide'     => '[hide]a[postshide]b[/postshide] SECRET-TOKEN[/hide]',
    'stray closing tag'            => '[hide]a[/hide] SECRET-TOKEN[/hide]',
    'closer swallowed by [code]'   => '[hide]password SECRET-TOKEN[code]x[/hide][/code]',
    'opened and never closed'      => '[hide]a SECRET-TOKEN',
    'closer with no opener'        => 'SECRET-TOKEN [/hide]',
    'mixed case tags'              => '[HIDE]a[/HIDE] SECRET-TOKEN[/hide]',
    'hide with a title'            => '[hide=Title]SECRET-TOKEN[/hide]',
    'hide inside a quote'          => '[quote][hide]a[/hide] SECRET-TOKEN[/hide][/quote]',
];
foreach ($hideCases as $name => $src) {
    $out = richtextRender($src, 'bbcode', $cfg, false);
    check("guest never sees the secret: $name", strpos($out, 'SECRET-TOKEN') === false, $out);
}

$ok = richtextRender('before [hide]members only[/hide] after', 'bbcode', $cfg, false);
check('a well-formed hide keeps the surrounding text visible',
      strpos($ok, 'before') !== false && strpos($ok, 'after') !== false
      && strpos($ok, 'members only') === false, $ok);
$in = richtextRender('[hide]a[hide]b[/hide]c[/hide]', 'bbcode', $cfg, true);
check('a signed-in reader sees nested hidden content, with no tag text left over',
      strpos($in, 'a') !== false && strpos($in, 'b') !== false && strpos($in, 'c') !== false
      && strpos($in, '[hide') === false, $in);

$bb = fn(string $t) => richtextRender($t, 'bbcode', $cfg, false);

check('[color] accepts a hex value', strpos($bb('[color=#e74c3c]x[/color]'), 'color:#e74c3c') !== false);
check('[color] accepts a named colour', strpos($bb('[color=blue]x[/color]'), 'color:blue') !== false);
check('[color] drops anything that is not a colour, keeping the text',
      strpos($bb('[color=expression(alert(1))]x[/color]'), 'expression') === false
      && strpos($bb('[color=expression(alert(1))]x[/color]'), 'x') !== false);
check('[color] cannot smuggle a second CSS property',
      strpos($bb('[color=red;background:url(//evil)]x[/color]'), 'background') === false);
check('[size] clamps rather than trusting the number',
      strpos($bb('[size=9999]x[/size]'), 'font-size:32px') !== false);
check('[size] understands percentages', strpos($bb('[size=150%]x[/size]'), 'font-size:24px') !== false);
check('[font] maps to a class and never echoes the name',
      strpos($bb('[font=Courier New]x[/font]'), 'rt-font-mono') !== false
      && strpos($bb('[font=evil;x:1]y[/font]'), 'evil') === false);
check('[table] builds only well-formed rows',
      strpos($bb('[table][tr][td]A[/td][/tr][/table]'), '<td>A</td>') !== false
      && strpos($bb('[table][tr][td]A[/tr][/table]'), '<td>') === false);
check('[quote=name] renders the author, without a leftover quote entity',
      strpos($bb('[quote="Jan"]x[/quote]'), '<cite class="rt-cite">Jan</cite>') !== false);
check('[youtube] emits a link and never an iframe',
      strpos($bb('[youtube]dQw4w9WgXcQ[/youtube]'), '<iframe') === false
      && strpos($bb('[youtube]dQw4w9WgXcQ[/youtube]'), 'youtube.com/watch?v=dQw4w9WgXcQ') !== false);
check('[youtube] refuses anything that is not a video id',
      strpos($bb('[youtube]../../etc/passwd[/youtube]'), 'youtube.com') === false);
check('[email] only accepts an address',
      strpos($bb('[email]a@b.pl[/email]'), 'mailto:a@b.pl') !== false
      && strpos($bb('[email]javascript:alert(1)[/email]'), 'mailto:') === false);
check('[img] renders an image again', strpos($bb('[img]https://e.org/x.png[/img]'), '<img') !== false);

$md = fn(string $t) => richtextRender($t, 'markdown', $cfg, false);
check('markdown tables need a separator row, so a line of pipes stays a line of pipes',
      strpos($md("| A | B |\n|---|---|\n| 1 | 2 |"), '<table') !== false
      && strpos($md('a | b | c'), '<table') === false);
check('task lists render as marks, not as form controls',
      strpos($md("- [x] done"), '<input') === false && strpos($md("- [x] done"), 'rt-task-done') !== false);
check('a callout keeps its kind', strpos($md("> [!WARNING]\n> careful"), 'rt-callout-warning') !== false);
check('emoji come from the fixed map only',
      strpos($md(':rocket:'), "\u{1F680}") !== false && strpos($md(':definitely_not_an_emoji:'), ':definitely_not_an_emoji:') !== false);
check('only the listed literal HTML tags survive, and only as a matched pair',
      strpos($md('<kbd>Ctrl</kbd>'), '<kbd>Ctrl</kbd>') !== false
      && strpos($md('<script>alert(1)</script>'), '<script') === false
      && strpos($md('<kbd onclick="x">y</kbd>'), '<kbd onclick') === false
      && strpos($md('<kbd onclick="x">y</kbd>'), '</kbd>') === false);
$midBlock = richtextRender('before [center]middle[/center] after [hr] end', 'bbcode', $cfg, false);
check('a block in mid-paragraph splits the paragraph instead of sitting inside it',
      preg_match('#<p>[^<]*<div#', $midBlock) === 0 && strpos($midBlock, '<p></p>') === false, $midBlock);

check('paragraph tags come out balanced',
      substr_count($md("| A |\n|---|\n| 1 |\n\ntext\n\nmore"), '<p>')
      === substr_count($md("| A |\n|---|\n| 1 |\n\ntext\n\nmore"), '</p>'));

$broken = ['[center]a', '[center]a[/right]', '[/center]a', '[spoiler]a', '[spoiler=T]a', '[/spoiler]',
           '[table][tr][td]a', '[table]junk[/table]', '[quote]a', '[/quote]a', '[list][*]a',
           '[hide]a', '[hide]a[/hide]', '[center][spoiler][quote][table][tr][td]x',
           "> [!NOTE]
> a", "| a |
|---|", '[color=red]a', str_repeat('[center]', 30) . 'x'];
$blockTags = ['div', 'details', 'blockquote', 'table', 'ul', 'ol', 'p', 'summary', 'span', 'mark'];
$unbalanced = [];
foreach ([false, true] as $signedIn) {
    foreach (['bbcode', 'markdown'] as $fmt) {
        foreach ($broken as $src) {
            $h = richtextRender($src, $fmt, $cfg, $signedIn);
            foreach ($blockTags as $t) {
                $opens  = preg_match_all('#<' . $t . '(?=[ >/])#i', $h);
                $closes = preg_match_all('#</' . $t . '>#i', $h);
                if ($opens !== $closes) {
                    $unbalanced[] = "$t $opens/$closes [$fmt] " . substr($src, 0, 24) . ' -> ' . substr($h, 0, 70);
                }
            }
        }
    }
}
check('no malformed input produces an unbalanced block tag',
      $unbalanced === [], implode(' | ', array_slice($unbalanced, 0, 4)));

$slow = [];
foreach ([['[b]', 4000], ['|', 4000], ['~', 4000], ['[hide]', 500], ['[center]', 2000]] as [$tok, $rep]) {
    $t0 = microtime(true);
    richtextRender(str_repeat($tok, $rep), 'bbcode', $cfg, false);
    $ms = (microtime(true) - $t0) * 1000;
    if ($ms > 2000) $slow[] = $tok . ' x' . $rep . ' = ' . round($ms) . 'ms';
}
check('pathological input does not hang the renderer', $slow === [], implode(', ', $slow));

$mixed = 'https://a.org https://b.org [email]x@y.pl[/email] [youtube]dQw4w9WgXcQ[/youtube] [url=https://c.org]c[/url]';
$cnt = richtextCount($mixed, 'bbcode', $cfg);
check('every link the renderer makes is counted, whatever syntax made it', $cnt['links'] === 5, json_encode($cnt));
check('the link limit actually refuses a description that exceeds it',
      richtextValidate(str_repeat('https://x.org ', 20), 'bbcode', $cfg) !== null);
check('hidden content still counts against the limits',
      richtextCount('[hide]' . str_repeat('https://x.org ', 5) . '[/hide]', 'bbcode', $cfg)['links'] === 5);

check('an excerpt drops hidden blocks entirely',
      strpos(richtextExcerpt('visible [hide]SECRET-TOKEN[/hide] end'), 'SECRET-TOKEN') === false);
check('an unbalanced hide truncates the excerpt rather than exposing it',
      strpos(richtextExcerpt('visible [hide]SECRET-TOKEN'), 'SECRET-TOKEN') === false);
check('an ordinary excerpt still reads normally',
      richtextExcerpt('visible [hide]x[/hide] end') === 'visible end');

$leakCases = [
    'footnote lifted out of the block' => ['markdown', "[hide]see[^a][/hide]\n\n[^a]: SECRET-TOKEN"],
    'footnote defined inside it'       => ['markdown', "[hide]see[^a]\n\n[^a]: SECRET-TOKEN\n[/hide]"],
    'greedy value-tag eats the opener' => ['bbcode',   '[color=x[hide]y]SECRET-TOKEN[/color]'],
    'code fence hides the tokens'      => ['bbcode',   '[code][hide]SECRET-TOKEN[/hide][/code]'],
    'img swallows the marker'          => ['bbcode',   '[img][hide]SECRET-TOKEN[/hide][/img]'],
    'table swallows the marker'        => ['bbcode',   '[table][hide]SECRET-TOKEN[/hide][/table]'],
    'link label eats both tokens'      => ['markdown', '[[hide]SECRET-TOKEN[/hide]](https://e.org)'],
    'lone closing tag'                 => ['bbcode',   'SECRET-TOKEN [/hide]'],
    'closer inside a code fence'       => ['bbcode',   '[hide]SECRET-TOKEN[code]x[/hide][/code]'],
];
foreach ($leakCases as $name => [$fmt, $src]) {
    $out = richtextRender($src, $fmt, $cfg, false);
    check("guest never sees the secret: $name", strpos($out, 'SECRET-TOKEN') === false, $out);
}
check('an excerpt of an unbalanced hide is empty, not truncated around the secret',
      richtextExcerpt('[hide]a[/hide] SECRET-TOKEN[/hide]') === ''
      && richtextExcerpt('SECRET-TOKEN [/hide]') === '');

$inner = richtextRender('[hide][b]bold[/b] and [url=https://e.org]a link[/url][/hide]', 'bbcode', $cfg, true);
check('a member sees hidden content with its markup rendered',
      strpos($inner, '<strong>bold</strong>') !== false && strpos($inner, 'href="https://e.org"') !== false, $inner);
$nested = richtextRender('[hide]a[hide]b[/hide]c[/hide]', 'bbcode', $cfg, true);
check('nested hidden blocks nest as elements, not as text',
      substr_count($nested, 'class="rt-hide"') === 2 && strpos($nested, 'HIDE') === false
      && preg_match('#<p>[^<]*<div#', $nested) === 0, $nested);

$altCases = [
    '![<kbd>x</kbd>](https://e.org/a.png)',
    '![||spoiler||](https://e.org/a.png)',
    '![**b**](https://e.org/a.png)',
    '![`code`](https://e.org/a.png)',
];
foreach ($altCases as $src) {
    $out = richtextRender($src, 'markdown', $cfg, false);
    check('the image alt cannot break out of its attribute: ' . substr($src, 0, 22),
          preg_match('#alt="[^"]*<#', $out) === 0 && substr_count($out, '<img') === 1
          && strpos($out, '<a href="<') === false, $out);
}
check('an allowed HTML tag still works in prose',
      strpos(richtextRender('press <kbd>Ctrl</kbd>', 'markdown', $cfg, false), '<kbd>Ctrl</kbd>') !== false);

$nestCases = [
    ['bbcode', '[spoiler=T][quote]q[/quote][list][*]a[/list][/spoiler]'],
    ['bbcode', '[center][spoiler]x[/spoiler][/center]'],
    ['bbcode', 'a[hide]b[/hide]c'],
    ['bbcode', '[b]before[center]mid[/center]after[/b]'],
    ['bbcode', '[url=https://e.org]l[center]x[/center]d[/url]'],
    ['markdown', "> [!NOTE]\n> a\n\n| A |\n|---|\n| 1 |"],
];
$bad = [];
foreach ($nestCases as [$fmt, $src]) {
    foreach ([false, true] as $who) {
        $h = richtextRender($src, $fmt, $cfg, $who);
        foreach (['p', 'div', 'details', 'blockquote', 'table', 'ul', 'ol', 'strong', 'em', 'a', 'span'] as $t) {
            if (preg_match_all('#<' . $t . '(?=[ >/])#i', $h) !== preg_match_all('#</' . $t . '>#i', $h)) {
                $bad[] = "$t in " . substr($src, 0, 26);
            }
        }
        if (preg_match('#<p>[^<]*<(?:div|table|details|blockquote|ul|ol|hr)#', $h)) {
            $bad[] = 'block inside <p> in ' . substr($src, 0, 26);
        }
    }
}
check('nesting stays valid and balanced for every shape', $bad === [], implode(' | ', array_slice($bad, 0, 4)));
check('an inline run interrupted by a block is closed and resumed, and a link is not duplicated',
      substr_count(richtextRender('[url=https://e.org]l[center]x[/center]d[/url]', 'bbcode', $cfg, false), '<a ') === 1);

$emap = [
    'wave'   => ['id' => 7, 'code' => 'wave', 'name' => 'Wave', 'url' => '/api.php?endpoint=shout_emote&id=7&v=0a1b2c3d', 'w' => 64, 'h' => 64, 'sticker' => false, 'draw' => 'emote'],
    'party'  => ['id' => 8, 'code' => 'party', 'name' => 'Party', 'url' => '/api.php?endpoint=shout_emote&id=8&v=0a1b2c3e', 'w' => 128, 'h' => 128, 'sticker' => true, 'draw' => 'sticker'],
    'cake'   => ['id' => 9, 'code' => 'cake', 'name' => 'Cake', 'url' => 'https://t.example/sub/api.php?endpoint=shout_emote&id=9&v=ff', 'w' => 0, 'h' => 0, 'sticker' => true, 'draw' => 'small'],
    'evil'   => ['id' => 10, 'code' => 'evil', 'name' => '"><script>alert(1)</script>', 'url' => '/api.php?endpoint=shout_emote&id=10&v=aa', 'w' => 16, 'h' => 16, 'sticker' => false, 'draw' => 'emote'],
    'away'   => ['id' => 11, 'code' => 'away', 'name' => 'Away', 'url' => 'https://evil.example/x.svg', 'w' => 16, 'h' => 16, 'sticker' => false, 'draw' => 'emote'],
    'quote'  => ['id' => 12, 'code' => 'quote', 'name' => 'Q', 'url' => '/api.php?endpoint=shout_emote&id=12&v=aa" onerror="alert(1)', 'w' => 16, 'h' => 16, 'sticker' => false, 'draw' => 'emote'],
];
$er = fn(string $src, string $fmt = 'bbcode') => emoteRenderHtml(richtextRender($src, $fmt, $cfg, true), $emap);
$h1 = $er('hello :wave: world');
check('an emote in a sentence is an image of the room\'s endpoint, the sentence kept round it',
      str_contains($h1, 'hello <img class="rt-emote" src="/api.php?endpoint=shout_emote&amp;id=7&amp;v=0a1b2c3d" alt=":wave:" title="Wave" loading="lazy" decoding="async" width="64" height="64"> world'), $h1);
$h2 = $er(':party: and :cake:');
check('a sticker at the size its context gives it: .rt-sticker, and .rt-sticker-small where it is bounded',
      str_contains($h2, '<img class="rt-sticker" src="/api.php?endpoint=shout_emote&amp;id=8&amp;v=0a1b2c3e"')
      && str_contains($h2, '<img class="rt-sticker rt-sticker-small" src="https://t.example/sub/api.php?endpoint=shout_emote&amp;id=9&amp;v=ff"')
      && !preg_match('/id=9[^>]*width=/', $h2), $h2);
check('a code the map does not name, an upper-case one and a one-letter one stay the text they are',
      $er(':nobody: :WAVE: :w:') === richtextRender(':nobody: :WAVE: :w:', 'bbcode', $cfg, true));
$h3 = $er(':evil:');
check('every attribute escaped: a hostile name stays inside title, no tag of its own',
      str_contains($h3, 'title="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"') && !str_contains($h3, '<script'), $h3);
check('an address that is not the room\'s image endpoint — or would leave its attribute — is no picture: the token stays text',
      !str_contains($er(':away:'), '<img') && str_contains($er(':away:'), ':away:')
      && !str_contains($er(':quote:'), '<img') && !str_contains($er(':quote:'), 'onerror="'));
$hLink = $er('[url=https://e.org/x/:wave:/y]see[/url] [img]https://e.org/:wave:.png[/img]');
check('never inside an address: a link\'s href and a picture\'s src keep their bytes',
      str_contains($hLink, 'href="https://e.org/x/:wave:/y"') && str_contains($hLink, 'src="https://e.org/:wave:.png"') && substr_count($hLink, 'rt-emote') === 0, $hLink);
check('… while an emote as a link\'s words is a picture inside the link, as it is in a shout',
      preg_match('#<a [^>]*>\s*<img class="rt-emote"[^>]*>\s*</a>#', $er('[url=https://e.org]:wave:[/url]')) === 1, $er('[url=https://e.org]:wave:[/url]'));
$hCode = $er("[code]:wave:[/code] and [b]:wave:[/b]");
check('a code block keeps the token as typed; the words after it are drawn',
      str_contains($hCode, '<code>:wave:</code>') && substr_count($hCode, 'rt-emote') === 1, $hCode);
$hMd = $er("`:wave:` and <kbd>:wave:</kbd> and **:wave:**", 'markdown');
check('in Markdown too: inline code and <kbd> keep it, bold draws it',
      str_contains($hMd, '<code class="rt-inline">:wave:</code>') && str_contains($hMd, '<kbd>:wave:</kbd>') && substr_count($hMd, 'rt-emote') === 1, $hMd);
check('a line of nothing but an emote is still a paragraph with its picture in it',
      preg_match('#^<p><img class="rt-emote"[^>]*></p>$#', $er(':wave:')) === 1, $er(':wave:'));
check('the fixed :shortcode: emoji run first and stay characters: :fire: is the flame, never looked up',
      str_contains(emoteRenderHtml(richtextRender(':fire:', 'bbcode', $cfg), ['fire' => $emap['wave']]), "\u{1F525}")
      && !str_contains(emoteRenderHtml(richtextRender(':fire:', 'bbcode', $cfg), ['fire' => $emap['wave']]), '<img'));
check('a Font Awesome face and an emote side by side: each its own stage, neither eats the other',
      str_contains($er(':fa-face-grin: :wave:'), 'rt-emote') && !str_contains($er(':fa-face-grin: :wave:'), ':fa-face-grin:'));
check('an empty map, or no colon at all, is the renderer\'s HTML untouched (the cheap path)',
      emoteRenderHtml('<p>a :wave: b</p>', []) === '<p>a :wave: b</p>' && emoteRenderHtml('<p>no tokens</p>', $emap) === '<p>no tokens</p>');
check('the stage is outside the renderer: richtextRenderIn() without a database is richtextRender(), and the picture limit counts none of them',
      richtextRenderIn('message', null, 'x :wave: y', 'bbcode', $cfg) === richtextRender('x :wave: y', 'bbcode', $cfg)
      && richtextCount(':wave: :wave: :wave: :wave:', 'bbcode', $cfg)['images'] === 0
      && richtextValidate(':wave: :wave: :wave: :wave: :wave:', 'bbcode', $cfg) === null);
check('in an e-mail an emote is always its code (the mail renderer never draws them)',
      str_contains(richtextRenderForEmail('hi :wave:', 'bbcode', $cfg), ':wave:') && !str_contains(richtextRenderForEmail('hi :wave:', 'bbcode', $cfg), '<img'));
check('the token grammar: two to thirty-two of [a-z0-9_] between colons, nothing looser',
      EMOTE_TOKEN_RE === '/:([a-z0-9_]{2,32}):/' && preg_match(EMOTE_TOKEN_RE, ':fa-face-grin:') === 0 && preg_match(EMOTE_TOKEN_RE, ':a-b:') === 0);
check('the address rule: the room\'s endpoint under any base, and nothing else',
      emoteSafeUrl('api.php?endpoint=shout_emote&id=1&v=abc') && emoteSafeUrl('/t/api.php?endpoint=shout_emote&id=12&v=') && emoteSafeUrl('https://h.example/api.php?endpoint=shout_emote&id=3&v=0f')
      && !emoteSafeUrl('api.php?endpoint=shout_emote&id=0&v=a') && !emoteSafeUrl('api.php?endpoint=user_media&id=1&v=a') && !emoteSafeUrl('javascript:alert(1)//api.php?endpoint=shout_emote&id=1&v=a b')
      && !emoteSafeUrl("/api.php?endpoint=shout_emote&id=1&v=a'") && !emoteSafeUrl('/api.php?endpoint=shout_emote&id=1&v=a&x=1'));
$hostileAll = implode("\n", [':evil: :quote: :away:', '<img src=x onerror=alert(1)> :wave:', '[url=https://e.org/":wave:"]x[/url]',
                             '[color=red]:wave:[/color] [quote=":party:"]:cake:[/quote]', '[spoiler=:wave:]:wave:[/spoiler]']);
$hd = emoteRenderHtml(richtextRender($hostileAll, 'bbcode', $cfg, true), $emap);
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="UTF-8"><div id="root">' . $hd . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
$imgBad = [];
$xp = new DOMXPath($dom);
foreach ($xp->query('//img') as $im) {
    foreach ($im->attributes as $at) if (!in_array($at->name, ['class', 'src', 'alt', 'title', 'loading', 'decoding', 'width', 'height', 'referrerpolicy'], true)) $imgBad[] = $at->name;
    if (!preg_match('#^(rt-img|rt-emote|rt-sticker( rt-sticker-small)?)$#', $im->getAttribute('class'))) $imgBad[] = 'class:' . $im->getAttribute('class');
}
foreach ($xp->query('//*') as $any) {
    if ($any->nodeName === 'script') $imgBad[] = 'script';
    foreach ($any->attributes as $at) if (str_starts_with(strtolower($at->name), 'on')) $imgBad[] = $any->nodeName . '@' . $at->name;
}
check('read through a DOM, hostile input yields pictures with only their own attributes and classes, and no element anywhere a script or a handler',
      $imgBad === [] && $xp->query('//img[@class="rt-emote"]')->length >= 3, implode(', ', $imgBad) . ' | ' . substr($hd, 0, 300));

$cfgF = array_merge($cfg, ['desc_allow_flarum' => '1', 'desc_max_images' => '20', 'desc_max_links' => '20']);
check('flarum: offered for descriptions only when switched on, and not where a place has no setting of its own',
      !in_array('flarum', richtextFormats(array_merge($cfg, ['desc_allow_flarum' => '0'])), true) && in_array('flarum', richtextFormats($cfgF), true)
      && in_array('flarum', richtextFormats($cfg), true)
      && !in_array('flarum', richtextFormats($cfgF, 'list'), true) && !in_array('flarum', richtextFormats($cfgF, 'report'), true)
      && !in_array('flarum', richtextFormats($cfgF, 'mail'), true) && !in_array('flarum', richtextFormats($cfgF, 'page'), true));
check('flarum: with BBCode and Markdown both off, BBCode is still offered beside it',
      richtextFormats(array_merge($cfgF, ['desc_allow_bbcode' => '0', 'desc_allow_markdown' => '0'])) === ['bbcode', 'flarum']);
check('flarum: the format has its own name for the editor', richtextFormatLabel('flarum') === 'Flarum' && richtextFormatLabel('x') === 'BBCode');
check('formats per place: each place reads its own setting, in one fixed order, and a place left with nothing it knows offers BBCode',
      richtextFormats(['rt_formats_message' => 'flarum'], 'message') === ['flarum']
      && richtextFormats(['rt_formats_page' => 'flarum,bbcode'], 'page') === ['bbcode', 'flarum']
      && richtextFormats(['rt_formats_list' => 'markdown', 'rt_formats_report' => 'flarum'], 'list') === ['markdown']
      && richtextFormats(['rt_formats_shout' => ''], 'shout') === ['bbcode']
      && richtextFormats(['rt_formats_mail' => 'html,plain,<b>'], 'mail') === ['bbcode']);
check('formats per place: a description keeps its three switches and reads no place\'s setting',
      richtextFormats(array_merge($cfgF, ['rt_formats_description' => 'markdown', 'rt_formats_message' => 'markdown'])) === ['bbcode', 'markdown', 'flarum']
      && richtextFormats(array_merge($cfgF, ['desc_allow_flarum' => '0', 'rt_formats_message' => 'flarum'])) === ['bbcode', 'markdown']);
check('formats per place: the validator asks the place it is given',
      richtextValidate('x', 'flarum', array_merge($cfg, ['rt_formats_message' => 'bbcode']), 'message') !== null
      && richtextValidate('x', 'flarum', array_merge($cfg, ['rt_formats_message' => 'bbcode,flarum']), 'message') === null
      && richtextValidate('x', 'flarum', array_merge($cfg, ['desc_allow_flarum' => '0', 'rt_formats_message' => 'flarum']), 'message') === null
      && richtextValidate('x', 'flarum', array_merge($cfg, ['desc_allow_flarum' => '0', 'rt_formats_message' => 'flarum'])) !== null);

$post = "[center]\n## Big Buck Bunny (2008) [1.2 GiB] [AVC] [Full]\n[/center]\n\n### Quick look:\n"
      . "[b]Title:[/b] Big Buck Bunny\n[b]Runtime:[/b] \\~10 min, [b]Type:[/b] WEB-DL\n"
      . "[magnet]magnet:?xt=urn:btih:0123456789abcdef0123456789abcdef01234567&dn=bbb&tr=udp%3A%2F%2Fx[/magnet]\n___\n\n"
      . "### Labels:\n[thxlabels=3][thxrow][img]https://example.org/a.jpg[/img][img]https://example.org/b.jpg[/img]"
      . "[img]https://example.org/c.jpg[/img][/thxrow][thxrow][img]https://example.org/d.jpg[/img][img]https://example.org/e.jpg[/img]"
      . "[/thxrow][/thxlabels]\n\n### Cast:\n[code]\nBunny as himself\n[/code]\n\n* [b]Files:[/b] 1\n* [b]Years:[/b] 2008\n\n---\n\n"
      . "### Preview:\n[center]https://www.youtube.com/watch?v=aqz-KE-bpKQ[/center]\nhttps://example.org/poster.png\n\n"
      . "### More labels:\n[thxlabels=1][thxrow][img]https://example.org/f.jpg[/img][/thxrow][/thxlabels]\n";
$h = richtextRender($post, 'flarum', $cfgF, true);
check('flarum: a heading inside [center] is a centred heading, its literal [brackets] kept as words',
      str_contains($h, '<div class="rt-center"><h4 class="rt-h rt-h2">Big Buck Bunny (2008) [1.2 GiB] [AVC] [Full]</h4></div>'), substr($h, 0, 300));
check('flarum: ### is a heading and [b] is bold, side by side as on the forum',
      str_contains($h, '<h5 class="rt-h rt-h3">Quick look:</h5>') && str_contains($h, '<strong>Title:</strong> Big Buck Bunny'));
check('flarum: \\~ is a plain tilde — no backslash and no subscript',
      str_contains($h, '~10 min') && !str_contains($h, '\\~') && !str_contains($h, '<sub>10'));
check('flarum: the magnet is a card with its name — no raw tag, no empty line where it stood',
      str_contains($h, '<div class="rt-magnet') && str_contains($h, '>bbb<') && !str_contains($h, '[magnet]') && !str_contains($h, 'WEB-DL<br><br>'), $h);
check('flarum: ___ and a --- after a blank line are rules', substr_count($h, '<hr class="rt-hr">') === 2, (string)substr_count($h, '<hr'));
check('flarum: label grids in two places, each its own block — three and two, then one',
      preg_match_all('/<div class="rt-labels rt-labels-c(\d)">/', $h, $lm) === 2 && $lm[1] === ['3', '1']
      && substr_count($h, '<div class="rt-labels-row">') === 3 && substr_count($h, 'class="rt-img rt-label"') === 6);
check('flarum: [code] keeps its lines, and lines of * [b]…[/b] are a list',
      str_contains($h, '<pre class="rt-code"><code>Bunny as himself</code></pre>')
      && str_contains($h, '<ul class="rt-list"><li><strong>Files:</strong> 1</li><li><strong>Years:</strong> 2008</li></ul>'));
check('flarum: a bare YouTube address is the YouTube link, a bare picture address is the picture',
      str_contains($h, 'class="rt-video"') && str_contains($h, 'watch?v=aqz-KE-bpKQ') && str_contains($h, 'src="https://example.org/poster.png"'));
$cnt = richtextCount($post, 'flarum', $cfgF);
check('flarum: the counters see seven pictures and two links (the magnet card is one)', $cnt === ['images' => 7, 'links' => 2], json_encode($cnt));
check('flarum: no line break is left hanging beside a block', !preg_match('#<div class="rt-center"><br>|</h[45]><br>|<br></div>#', $h), $h);
check('flarum: sixty such posts in one description render in one go',
      str_contains(richtextRender(str_repeat($post, 60), 'flarum', $cfgF, true), 'Quick look:'));

$md = "**b1** __b2__ *i1* _i2_ ~~gone~~ x^2 H~2O snake_case_word\n"
    . ">!secret!< and ||hush||\n\n>! block spoiler\n\n> quote\n> > nested\n\nSetext\n===\n\n"
    . "[site](https://example.org \"t\") ![pic](https://example.org/p.png) <https://example.org/x> [ref][1] [Full]\n\n"
    . "[1]: https://example.org/r\n\n@\"Some One\"#p12 said\n"
    . "[upl-image-preview uuid=1 url=https://example.org/u.png alt=up] [upl-file uuid=2 size=10KB]notes.txt[/upl-file]\n"
    . "[quote author=Ann]hi[/quote] [spoiler title=Plot]twist[/spoiler] [del]old[/del] [code=php]echo 1;[/code]\n"
    . "```js\nlet a = 1;\n```\n";
$m = richtextRender($md, 'flarum', $cfgF, true);
check('flarum: ** and __ are bold, * and _ italic, ~~ struck — and an underscore inside a word is part of it',
      str_contains($m, '<strong>b1</strong>') && str_contains($m, '<strong>b2</strong>') && str_contains($m, '<em>i1</em>')
      && str_contains($m, '<em>i2</em>') && str_contains($m, '<s>gone</s>') && str_contains($m, 'snake_case_word'), $m);
check('flarum: ^ and ~ raise and lower what follows, as the forum does', str_contains($m, 'x<sup>2</sup>') && str_contains($m, 'H<sub>2O</sub>'), $m);
check('flarum: >!…!< and ||…|| hide words inside a line, >! hides a block',
      substr_count($m, '<span class="rt-ispoiler" tabindex="0">') === 2 && str_contains($m, '<details class="rt-spoiler">'), $m);
check('flarum: > quotes, one inside another',
      str_contains($m, '<blockquote class="rt-quote">quote<blockquote class="rt-quote">nested</blockquote></blockquote>'), $m);
check('flarum: === under a line makes it a heading', str_contains($m, '<h4 class="rt-h rt-h1">Setext</h4>'), $m);
check('flarum: links with a title, pictures, <address> and a reference resolve; a bracketed word with no reference stays words',
      str_contains($m, '>site</a>') && str_contains($m, 'src="https://example.org/p.png"') && str_contains($m, 'href="https://example.org/x"')
      && str_contains($m, 'href="https://example.org/r"') && str_contains($m, '[Full]') && !str_contains($m, '[1]: https'), $m);
check('flarum: a mention reads as the name', str_contains($m, '@Some One said') && !str_contains($m, '#p12'), $m);
check('flarum: an uploaded picture shows, an uploaded file is named',
      str_contains($m, 'src="https://example.org/u.png"') && str_contains($m, '<span class="rt-file">') && str_contains($m, 'notes.txt'), $m);
check('flarum: [quote author=], [spoiler title=], [del], [code=…] and a fenced block',
      str_contains($m, '<cite class="rt-cite">Ann</cite>') && str_contains($m, 'Plot</summary>') && str_contains($m, '<s>old</s>')
      && str_contains($m, '<code>echo 1;</code>') && str_contains($m, '<code>let a = 1;</code>'), $m);

$fAttacks = [
    '[img]javascript:alert(1)[/img]', '[img alt="x&quot; onerror=&quot;alert(1)"]https://e.org/a.png[/img]',
    '![x" onerror="alert(1)](https://e.org/a.png)', '[x](javascript:alert(1))', '<script>alert(1)</script>',
    '[upl-image-preview url=javascript:alert(1)]', '[upl-image-preview url="https://e.org/a.png" alt="\" onerror=\"alert(1)"]',
    '[upl-text-preview url=javascript:alert(1)]x[/upl-text-preview]',
    '[thxlabels=3"><script>alert(1)</script>][thxrow][img]https://e.org/a.png[/img][/thxrow][/thxlabels]',
    '[thxlabels=9][thxrow]<img src=x onerror=alert(1)>[/thxrow][/thxlabels]', '@"<img src=x onerror=alert(1)>"#p1',
    '[url=https://e.org/" onmouseover="alert(1)]x[/url]', '<https://e.org/"onmouseover="alert(1)>',
    "[r]: javascript:alert(1)\n[x][r]", '||<script>alert(1)</script>||', '>!<b onclick=alert(1)>x</b>!<',
    '\\<script\\>alert(1)\\</script\\>', 'https://e.org/x.png" onerror="alert(1)', '[img=javascript:alert(1)][/img]',
    '[quote author="<script>"]x[/quote]', '[spoiler title="<img src=x onerror=alert(1)>"]x[/spoiler]',
    "```\n<script>alert(1)</script>\n```", '`<img src=x onerror=alert(1)>`', '![a](https://e.org/a.png "<script>")',
];
$fAll = richtextRender(implode("\n\n", $fAttacks), 'flarum', $cfgF, true);
$fDom = new DOMDocument();
@$fDom->loadHTML('<?xml encoding="UTF-8"><div id="root">' . $fAll . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
$fBad = [];
foreach ((new DOMXPath($fDom))->query('//*') as $node) {
    if (in_array($node->nodeName, ['script', 'iframe', 'object', 'embed', 'svg', 'style', 'form'], true)) $fBad[] = $node->nodeName;
    foreach ($node->attributes as $at) {
        $an = strtolower($at->name);
        if (str_starts_with($an, 'on') || $an === 'style') $fBad[] = $node->nodeName . '@' . $an;
        if (in_array($an, ['href', 'src'], true) && !preg_match('#^(https?://|mailto:|\#)#i', $at->value)) $fBad[] = $node->nodeName . '@' . $an . '=' . $at->value;
    }
}
check('flarum: read through a DOM, every attack is words — no script, no handler, no style, no address but http(s)', $fBad === [], implode(', ', $fBad));

$fSlow = [];
foreach ([['**', 4000], ['__', 4000], ['~', 4000], ['^', 4000], ['||', 4000], ['&gt;!', 2000], ['[thxlabels=3][thxrow]', 1000],
          ['[magnet]', 2000], ['`', 4000], ["___\n", 2000], ["> ", 2000], ['[x](', 2000], ['![', 2000], ['\\', 4000]] as [$tok, $rep]) {
    $t0 = microtime(true);
    $out = richtextRender(str_repeat($tok, $rep), 'flarum', $cfgF, false);
    $ms = (microtime(true) - $t0) * 1000;
    if ($ms > 2000 || $out === '') $fSlow[] = $tok . ' x' . $rep . ' = ' . round($ms) . 'ms' . ($out === '' ? ' (empty)' : '');
}
check('flarum: pathological input neither hangs the renderer nor empties the description', $fSlow === [], implode(', ', $fSlow));

$bb = richtextRender("[thxlabels=2][thxrow][img]https://example.org/a.jpg[/img][img]https://example.org/b.jpg[/img][/thxrow][/thxlabels]\n"
                   . "[magnet]magnet:?xt=urn:btih:abc[/magnet]", 'bbcode', $cfg, true);
check('bbcode: [thxlabels] is a label grid there too, and a [magnet] with no valid hash stays the words it is',
      str_contains($bb, '<div class="rt-labels rt-labels-c2"><div class="rt-labels-row">') && str_contains($bb, '[magnet]magnet:?xt=urn:btih:abc[/magnet]'), $bb);
check('excerpt: a forum post loses its magnet and its backslashes',
      !str_contains(richtextExcerpt($post, 400), 'magnet:') && !str_contains(richtextExcerpt($post, 400), '\\'), richtextExcerpt($post, 400));
$fMail = richtextRenderForEmail($post, 'flarum', $cfgF);
check('mail: the label grid keeps its shape as inline styles', str_contains($fMail, 'max-width:31%') && !str_contains($fMail, 'rt-labels'));

$fStmts = implode("\n", array_map(fn($x) => is_array($x) ? implode("\n", $x) : (string)$x, trackerSchemaStatements()));
check('schema: every home of a description can store the flarum format',
      substr_count($fStmts, "`description_format` ENUM('markdown','bbcode','flarum')") >= 3
      && !str_contains($fStmts, "`description_format` ENUM('markdown','bbcode') "));
check('schema: the switch has a default, and it is on', (settingsFresh()['desc_allow_flarum'] ?? null) === '1');
$places = array_map(static fn(string $p): string => 'rt_formats_' . $p, richtextPlaces());
check('formats per place: every place ships with all three on', array_diff_key(array_flip($places), array_filter(settingsFresh(), static fn($v) => $v === 'bbcode,markdown,flarum')) === []);
$rtDb = getDb();
$keeps = static function (string $given) use ($rtDb, $places): array {
    $r = testRoute('admin/save_settings', ['panel' => true, 'body' => array_fill_keys($places, $given)]);
    return [$r['code'], array_values(array_unique(array_intersect_key(getSettings($rtDb, true), array_flip($places))))];
};
$kept = [$keeps('flarum, nonsense,BBCODE'), $keeps('')];
check('formats per place: a saved place keeps only the formats the renderer knows, in its order, and never nothing', $kept === [[200, ['bbcode,flarum']], [200, ['bbcode']]], json_encode($kept));
$formats = testSettingsPage('section-formats');
$hidden = array_merge($places, array_map(static fn(string $f): string => 'desc_allow_' . $f, richtextRichFormats()));
check('formats per place: one table, a row per place, the three switches of the description in it and nowhere else',
      substr_count($formats, 'class="rtf-row"') === count($places) + 1 && array_filter($hidden, static fn(string $k): bool => substr_count($formats, 'name="' . $k . '"') !== 1 || substr_count(testSettingsPage(), 'name="' . $k . '"') !== 1) === []);

$cfgYt = fn(string $mode) => array_merge($cfgF, ['rt_youtube' => $mode]);
$ytBare = 'https://youtu.be/aqz-KE-bpKQ?t=1m30s';
$ytThumb = richtextRenderIn('description', null, $ytBare, 'flarum', $cfgYt('thumb'));
$ytClick = richtextRenderIn('message', null, '[youtube]https://www.youtube.com/watch?v=aqz-KE-bpKQ&t=45[/youtube]', 'bbcode', $cfgYt('click'));
check('youtube: in a description or a message the link carries the video for the player, its start, and the thumbnail only when asked for',
      str_contains($ytThumb, 'class="rt-video"') && str_contains($ytThumb, 'data-yt="aqz-KE-bpKQ" data-yt-start="90" data-yt-thumb="1"')
      && str_contains($ytClick, 'data-yt="aqz-KE-bpKQ" data-yt-start="45"') && !str_contains($ytClick, 'data-yt-thumb'), $ytThumb . ' | ' . $ytClick);
check('youtube: "link", the other places, a render with no place, mail and a new account\'s words keep the plain link',
      !str_contains(richtextRenderIn('description', null, $ytBare, 'flarum', $cfgYt('link')), 'data-yt')
      && !str_contains(richtextRenderIn('description', null, $ytBare, 'flarum', $cfgF), 'data-yt')
      && !str_contains(richtextRenderIn('shout', null, $ytBare, 'flarum', $cfgYt('thumb')), 'data-yt')
      && !str_contains(richtextRenderIn('list', null, $ytBare, 'flarum', $cfgYt('thumb')), 'data-yt')
      && !str_contains(richtextRender($ytBare, 'flarum', $cfgYt('thumb')), 'data-yt')
      && !str_contains(richtextRenderForEmail($ytBare, 'flarum', richtextVideoCfg($cfgYt('thumb'))), 'data-yt')
      && !str_contains(richtextRenderIn('description', null, $ytBare, 'flarum', $cfgYt('thumb') + ['rt_links_text' => '1']), 'data-yt'));
check('youtube: the start time reads seconds, 1h2m3s and start=, and nothing else',
      richtextYoutubeStart('https://youtu.be/x?t=90') === 90 && richtextYoutubeStart('https://youtu.be/x?t=90s') === 90
      && richtextYoutubeStart('https://www.youtube.com/watch?v=x&t=1h2m3s') === 3723 && richtextYoutubeStart('https://www.youtube.com/embed/x?start=15') === 15
      && richtextYoutubeStart('https://youtu.be/x?t=abc') === 0 && richtextYoutubeStart('https://youtu.be/x') === 0
      && richtextYoutubeStart('https://youtu.be/x?t=999999') === 86400 && richtextYoutubeStart('https://youtu.be/x?tt=5') === 0);
check('youtube: the pages a moderator writes (Terms, Info, the home sections) get the player too',
      str_contains((string)file_get_contents($root . '/templates/pages/_custom.php'), 'richtextRender($__pcBody, $__pcFormat, richtextVideoCfg($cfg), ')
      && str_contains((string)file_get_contents($root . '/templates/pages/home.php'), "homeTextHtml(\$text, (string)\$custom['format'], richtextVideoCfg(\$cfg),"));
check('youtube: a new site only links to the videos', (settingsFresh()['rt_youtube'] ?? null) === 'link');
$ytJs = (string)file_get_contents($root . '/assets/js/ytplayer.js');
$ytFrom = strpos($ytJs, '    function embedUrl(id, start) {');
$ytTo = $ytFrom === false ? false : strpos($ytJs, "\n    }\n", $ytFrom);
$ytFn = ($ytFrom !== false && $ytTo !== false) ? substr($ytJs, $ytFrom, $ytTo - $ytFrom + 6) : '';
$ytTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'yt_embed_' . bin2hex(random_bytes(4)) . '.js';
file_put_contents($ytTmp, $ytFn . "\nprocess.stdout.write(JSON.stringify([embedUrl('aqz-KE-bpKQ', 90), embedUrl('aqz-KE-bpKQ', 0)]));\n");
$ytOut = json_decode(trim((string)@shell_exec('node ' . escapeshellarg($ytTmp) . ' 2>&1')), true);
@unlink($ytTmp);
check('youtube: the player is the privacy-enhanced embed, playing once pressed, from the start time when there is one',
      $ytOut === ['https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ?autoplay=1&rel=0&start=90', 'https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ?autoplay=1&rel=0'],
      json_encode($ytOut));
check('youtube: the frame sends the page\'s origin (the embed refuses to play without one), the thumbnail sends nothing, and every page with texts loads the script',
      str_contains($ytJs, "referrerpolicy: 'strict-origin-when-cross-origin'") && str_contains($ytJs, "src: 'https://i.ytimg.com/vi/' + id + '/hqdefault.jpg'")
      && str_contains($ytJs, "referrerpolicy: 'no-referrer'") && str_contains((string)file_get_contents($root . '/includes/pagescripts.php'), "'ytplayer'         => \$texts"));
check('youtube: the words of the player reach the public pages (their prefix is in the public bundle)',
      (bool)preg_match("/const LANG_JS_PUBLIC = \\[[^\\]]*'js\\.video\\.'/s", (string)file_get_contents($root . '/includes/lang.php')));

$cfgBig = array_merge($cfg, ['desc_allow_flarum' => '1', 'desc_max_chars' => '500000', 'desc_max_images' => '100', 'desc_max_links' => '100']);
$smuggle = "a \x00LINK0\x00 b \x00CODE0\x00 c \x01HIDE0\x01 d \x03 e \x05 f \x06 g [url=https://tryhackx.org/x]x[/url] `k`";
$leaks = [];
foreach (['bbcode', 'markdown', 'flarum'] as $f) {
    $out = richtextRender($smuggle, $f, $cfgBig, true);
    if (preg_match('/[\x00-\x06]/', $out) || !str_contains($out, 'LINK0') || !str_contains($out, 'CODE0') || !str_contains($out, 'HIDE0')) $leaks[] = $f;
}
check('the renderer\'s own placeholder bytes, typed by an author, are dropped and never turn into a link, code or a hidden part', !$leaks, implode(', ', $leaks));
$alt = richtextAlt("x\x00LINK3\x00 <b>y</b> \" onerror=alert(1) \x07");
check('a picture\'s description is plain text: no placeholder, no tag, no quote that ends the attribute',
      !preg_match('/[\x00-\x1F"<>]/', $alt) && str_contains($alt, '&quot; onerror=alert(1)') && str_starts_with($alt, 'x'), $alt);
$shapes = ['fence-open' => str_repeat("```x\n", 20000), 'tilde-open' => str_repeat("~~~x\n", 20000), 'md-link-open' => str_repeat('[a](', 25000),
           'quote-open' => str_repeat('[quote=a]', 11000), 'hide-open' => str_repeat('[hide=', 16000), 'brackets' => str_repeat('[', 100000),
           'gt-lines' => str_repeat("> a\n", 25000), 'backticks' => str_repeat('`a', 50000), 'spoiler-pipes' => str_repeat('||a', 33000),
           'url-many' => str_repeat('https://a.example/x ', 5000)];
$slow = [];
foreach ($shapes as $k => $text) {
    foreach (['bbcode', 'markdown', 'flarum'] as $f) {
        $t0 = microtime(true);
        richtextRender($text, $f, $cfgBig, true);
        $dt = microtime(true) - $t0;
        if ($dt > 3.0) $slow[] = $k . '/' . $f . ' ' . round($dt, 2) . 's';
    }
}
check('a hostile text of 100,000 characters renders in well under a few seconds, whatever its shape', !$slow, implode(', ', $slow));

$rtCfg = array_merge($cfgBig, ['rt_magnet_uri' => '1']);
$rtTags = ['p', 'br', 'strong', 'em', 'u', 's', 'sub', 'sup', 'span', 'mark', 'div', 'hr', 'blockquote', 'cite', 'details', 'summary', 'i',
    'img', 'a', 'ul', 'ol', 'li', 'table', 'tr', 'th', 'td', 'pre', 'code', 'kbd', 'ins', 'small', 'abbr', 'h4', 'h5', 'h6', 'button'];
$rtAttrs = ['class', 'style', 'href', 'rel', 'target', 'data-external', 'src', 'alt', 'loading', 'referrerpolicy', 'width', 'height',
    'data-full', 'aria-hidden', 'aria-label', 'title', 'id', 'tabindex', 'data-yt', 'data-yt-start', 'data-yt-thumb', 'data-vfile', 'data-h',
    'data-mh', 'data-magnet', 'hidden', 'type'];
$rtForeign = static function (string $html) use ($rtTags, $rtAttrs): array {
    $bad = [];
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $html)) $bad[] = 'a control character';
    preg_match_all('/<[^>]*>?/', $html, $tm);
    foreach ($tm[0] as $tag) {
        if (!preg_match('/^<\/?([a-z][a-z0-9]*)((?:\s[a-z][a-z0-9-]*(?:="[^"<>]*")?)*)>$/D', $tag, $t)) { $bad[] = 'not a strict tag: ' . $tag; continue; }
        if (!in_array($t[1], $rtTags, true)) $bad[] = 'tag ' . $t[1];
    }
    if (!class_exists('Dom\HTMLDocument')) return $bad;
    $doc = Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body><div id="rtbody">' . $html . '</div></body></html>', LIBXML_NOERROR);
    foreach ($doc->getElementById('rtbody')->querySelectorAll('*') as $el) {
        $tag = strtolower($el->localName);
        foreach ($el->attributes as $a) {
            $an = strtolower($a->name);
            if (!preg_match('/^[a-z][a-z0-9-]*$/D', $an) || !in_array($an, $rtAttrs, true)) $bad[] = $tag . '[' . $an . ']';
            elseif ($an === 'style' && !in_array($tag, ['span', 'mark'], true)) $bad[] = $tag . '[style]';
            elseif (in_array($an, ['href', 'src'], true) && !preg_match('~^(?:https?://[^\s<>]+|mailto:[^\s<>]+|magnet:\?[^\s<>]+|#fn-[a-z0-9-]+)$~iD', $a->value)) {
                $bad[] = $tag . '[' . $an . '=' . $a->value . ']';
            }
        }
    }
    return $bad;
};
$rtFrame = static function (string $body): ?string {
    if (!class_exists('Dom\HTMLDocument')) {
        $stack = [];
        preg_match_all('/<(\/?)([a-z][a-z0-9]*)\b[^>]*>/', $body, $m, PREG_SET_ORDER);
        foreach ($m as [, $close, $name]) {
            if (in_array($name, ['br', 'hr', 'img'], true)) continue;
            if ($close === '') $stack[] = $name;
            elseif (array_pop($stack) !== $name) return 'crossed </' . $name . '>';
        }
        return $stack ? 'left open: ' . implode(' ', $stack) : null;
    }
    $page = '<!DOCTYPE html><html><body><main id="main"><ul id="thread"><li id="cmt"><div id="cbody">' . $body
        . '</div><div id="acts">acts</div></li><li id="next">next</li></ul><footer id="foot">foot</footer></main></body></html>';
    $doc = Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);
    $acts = $doc->getElementById('acts');
    if (!$acts || $acts->parentNode->getAttribute('id') !== 'cmt') return 'the parts after the text left the entry';
    if ($acts->firstElementChild !== null) return 'the page after the text is wrapped';
    if ($doc->getElementById('next')?->parentNode->getAttribute('id') !== 'thread') return 'the next entry left the list';
    if ($doc->getElementById('foot')?->parentNode->getAttribute('id') !== 'main') return 'the foot moved';
    preg_match_all('/<([a-z][a-z0-9]*)\b/', $body, $m);
    $built = [];
    $walk = static function ($node) use (&$walk, &$built): void {
        foreach ($node->childNodes as $c) {
            if (!$c instanceof Dom\Element) continue;
            if (strtolower($c->localName) !== 'tbody') $built[] = strtolower($c->localName);
            $walk($c);
        }
    };
    $walk($doc->getElementById('cbody'));
    return $m[1] === $built ? null : 'the parser built another tree';
};

$rtInject = [
    ['bbcode', '[url=https://a.com/x/onmouseover=alert(1)//]a[table][tr][/url][td]b[/td][/tr][/table]'],
    ['bbcode', '[url=https://a.com/x/onfocus=alert(1)/autofocus/tabindex=0/]a[table][tr][/url][td]b[/td][/tr][/table]'],
    ['bbcode', '[url=https://a.com/x/style=position:fixed;inset:0;z-index:99999;background:red//]a[table][tr][/url][td]b[/td][/tr][/table]'],
    ['bbcode', '[url=https://a.com/?q=1&onmouseover=alert(1)]a[table][tr][/url][td]b[/td][/tr][/table]'],
    ['bbcode', 'https://a.com/x/onmouseover=alert(1)// [url=https://b.com]a[table][tr][/url][td]b[/td][/tr][/table]'],
    ['bbcode', '[img]https://f.com/a.png[/img]"[url]https://c.com/z/onfocus=alert(2)//https://e.com/v/onmouseover=alert(4)// [/code][tr][/list][/code][list][/center][/th][tr][i][/url][/code][/list][/i][code]'],
    ['bbcode', '[url=https://a.com/x/onmouseover=alert(1)//]a[list][*][/url]b[/list]'],
    ['bbcode', '[url]https://x.com/[list][*]onmouseover=alert(1)//[/url]b[/list]'],
    ['bbcode', '[img]https://a.com/[url]https://b.com/x/onerror=alert(1)//[/url].png[/img]'],
    ['flarum', '[img]https://a.com/[url]https://b.com/x/onerror=alert(1)//[/url].png[/img]'],
    ['flarum', '[url=https://a.com/x/onmouseover=alert(1)//]a[table][tr][/url][td]b[/td][/tr][/table]'],
    ['markdown', "[x](https://a.com/[^1])\n\n[^1]: note"],
    ['markdown', "![p](https://a.com/[^1].png)\n\n[^1]: note"],
];
$rtBad = [];
foreach ($rtInject as [$f, $text]) {
    $out = richtextRender($text, $f, $rtCfg, true);
    $why = $rtForeign($out);
    if ($why) $rtBad[] = $f . ' ' . $text . ' -> ' . implode(' ', array_slice($why, 0, 3));
}
check('1.96.1: an address can never become an attribute — a block rebuilt from its parts, a rule run after a link, a bare address inside an href, a footnote inside one',
      $rtBad === [], implode(' | ', array_slice($rtBad, 0, 3)));
$out = richtextRender('[url=https://a.com/x/onmouseover=alert(1)//]a[table][tr][/url][td]b[/td][/tr][/table]', 'bbcode', $rtCfg, true);
check('1.96.1: the link keeps its own address and its end; the table around its end stays words',
      substr_count($out, '<a ') === 1 && str_contains($out, 'href="https://a.com/x/onmouseover=alert(1)//"') && substr_count($out, '</a>') === 1
      && !str_contains($out, '<table') && str_contains($out, '[td]b[/td]'), $out);
$out = richtextRender('[img]https://a.com/[url]https://b.com/x/onerror=alert(1)//[/url].png[/img]', 'bbcode', $rtCfg, true);
check('1.96.1: a later rule never reaches into an attribute: a [url] in a picture\'s address stays part of the address',
      $out === '<p><img class="rt-img" loading="lazy" referrerpolicy="no-referrer" alt="" src="https://a.com/&#91;url&#93;https://b.com/x/onerror=alert(1)//&#91;/url&#93;.png"></p>', $out);
$out = richtextRender('[url]https://a.com/?a[]=1[/url] and [email]a@b.co[/email]', 'bbcode', $rtCfg, true);
check('1.96.1: brackets in an address are written as entities, the address the browser reads is the same',
      str_contains($out, 'href="https://a.com/?a&#91;&#93;=1"') && !preg_match('/<[^>]*\[/', $out), $out);

$rtCrossed = [
    ['bbcode', '[quote][list][*]a[/quote][*]b[/list]'], ['bbcode', '[quote]a[center]b[/quote]c[/center]'],
    ['bbcode', '[list][*]a[quote][*]b[/list][/quote]'], ['bbcode', '[table][tr][td]a[quote]b[/td][/tr][/table]c[/quote]'],
    ['bbcode', '[b]a[center]b[/b]c[/center]'], ['bbcode', '[b]unclosed [i]tags and [/b] stray [/i] [/quote]'],
    ['bbcode', '[spoiler=x]a[quote]b[/spoiler]c[/quote][/spoiler]'], ['bbcode', '[url=https://a.com]x[quote]y[/url]z[/quote]'],
    ['bbcode', '[url=https://evil.example]x[table][tr][td]y[/url]z[/td][/tr][/table]'], ['bbcode', "[color=red]a\n\nb[/color]"],
    ['bbcode', str_repeat('[table][center][tr][td]x[/td][/tr][/table][/center]', 19) . '[size=5][color=red]out[/color][/size]'],
    ['bbcode', '[url=https://a.com]a[table][tr][/url][td]b[/td][/tr][/table]'], ['bbcode', '[table]words[tr][td]x[/td][/tr][/table]'],
    ['bbcode', '[hide]a[quote]b[/hide]c[/quote]'], ['bbcode', '[url=https://a.com][magnet]magnet:?xt=urn:btih:0123456789abcdef0123456789abcdef01234567[/magnet][/url]'],
    ['markdown', "> a **b\nc** d"], ['markdown', '||a **b|| c**'], ['markdown', "[x](https://evil.example) **a\n\n| A |\n|---|\n| b** |"],
    ['flarum', "> a **b\n\nc** d"], ['flarum', '[quote][list][*]a[/quote][*]b[/list]'],
];
$rtBad = [];
foreach ($rtCrossed as [$f, $text]) {
    $why = $rtFrame('<div class="rt-body">' . richtextRender($text, $f, $rtCfg, true) . '</div>');
    if ($why !== null) $rtBad[] = $f . ' ' . json_encode($text) . ': ' . $why;
}
check('1.96.1: crossed tags never leave their frame: the browser builds exactly the tree written, nothing after the text moves or is wrapped',
      $rtBad === [], implode(' | ', array_slice($rtBad, 0, 3)));
$out = richtextRender("> a **b\nc** d", 'markdown', $rtCfg, true);
check('1.96.1: bold cut by the end of a quote is closed inside it, the rest of the page is not bold', str_contains($out, '<strong>b</strong></blockquote>'), $out);
$out = richtextRender(str_repeat('[table][center][tr][td]x[/td][/tr][/table][/center]', 19), 'bbcode', $rtCfg, true);
check('1.96.1: a table around the start of a centred block stays words, and no </div> closes the page',
      !str_contains($out, '<table') && substr_count($out, '<div') === substr_count($out, '</div>') && substr_count($out, '<div') === 19, $out);
$out = richtextRender('[table]words[tr][td]x[/td][/tr][/table]', 'bbcode', $rtCfg, true);
check('1.96.1: the words of a table outside its rows are kept, as the table they were written in', !str_contains($out, '<table') && str_contains($out, 'words'), $out);
$out = richtextRender("[table]\n[tr]\n[th]A[/th] [th]B[/th]\n[/tr]\n[tr][/tr]\n[tr][td]1[/td][td]2[/td][/tr]\n[/table]", 'bbcode', $rtCfg, true);
check('1.96.1: blank space between rows and cells still makes a table',
      str_contains($out, '<table class="rt-table"><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2</td></tr></table>'), $out);
$out = richtextRender('[list]intro[*]a[/list] [list=1]x[*]y[/list]', 'bbcode', $rtCfg, true);
check('1.96.1: words before the first item of a list are kept, as the list they were written in',
      !str_contains($out, '<ul') && !str_contains($out, '<ol') && str_contains($out, 'intro') && str_contains($out, '[list=1]x'), $out);
$out = richtextRender("[list]\n[*]a\n[*][code]x[/code]\n[/list]", 'bbcode', $rtCfg, true);
check('1.96.1: a list with only blank space before its first item is a list, and a code block in an item stays a code block',
      str_contains($out, '<ul class="rt-list"><li>a</li><li><pre class="rt-code"><code>x</code></pre></li></ul>'), $out);
$out = richtextRender('[thxlabels=2][thxrow][b]x[/b][img]https://e.org/a.png[/img][/thxrow][/thxlabels]', 'bbcode', $rtCfg, true);
check('1.96.1: a row of labels with anything but pictures in it stays words', !str_contains($out, 'rt-labels') && str_contains($out, '<strong>x</strong>'), $out);
$out = richtextRender('[b]a [img][center]x[/img] b[/center][/b]', 'bbcode', $rtCfg, true);
check('1.96.1: a picture never swallows a tag another rule wrote', !str_contains($out, '<img') && substr_count($out, '<div') === substr_count($out, '</div>'), $out);

check('1.96.1: a host must be a name or an address in brackets — no quote, no angle bracket, no other character; no address holds < or >',
      richtextSafeUrl('https://a.com"onmouseover=x') === null && richtextSafeUrl('https://exa<mple.com/') === null
      && richtextSafeUrl('https://a.com/x<em>y') === null && richtextSafeUrl('https://a.com/x"y') !== null
      && richtextSafeUrl('https://a.com&quot;x/') === null && richtextSafeUrl('https://a.com\'x/') === null
      && richtextSafeUrl('https://zażółć.example/x') !== null && richtextSafeUrl('https://[2001:db8::1]/x') !== null
      && richtextSafeUrl('https://a_b.example.org:8080/') !== null && richtextSafeUrl('https://xn--zcj-ona.example/') !== null);
$out = richtextRender('[url=https://a.com"onmouseover=x]y[/url] see "https://example.com" here', 'bbcode', $rtCfg, true);
check('1.96.1: a [url] whose host holds a quote is words; a bare address ends before the quote that follows it',
      !str_contains($out, 'href="https://a.com&quot;') && str_contains($out, 'href="https://example.com"') && str_contains($out, '>https://example.com</a>&quot;'), $out);

$rtTokens = ['[b]', '[/b]', '[i]', '[/i]', '[u]', '[/u]', '[s]', '[/s]', '[quote]', '[/quote]', '[quote=Bob]', '[center]', '[/center]', '[right]', '[/right]',
    '[list]', '[list=1]', '[*]', '[/list]', '[table]', '[tr]', '[td]', '[th]', '[/td]', '[/th]', '[/tr]', '[/table]', '[url=https://a.com/x]',
    '[url]https://b.org[/url]', '[url]', '[/url]', '[spoiler]', '[spoiler=T]', '[/spoiler]', '[color=red]', '[/color]', '[size=5]', '[/size]',
    '[font=arial]', '[/font]', '[mark]', '[/mark]', '[code]', '[/code]', '[hr]', '[sub]', '[/sub]', '[img]', '[/img]', '[img]https://f.com/a.png[/img]',
    '[email]a@b.co[/email]', '[youtube]aqz-KE-bpKQ[/youtube]', '[hide]', '[/hide]', '[thxlabels=2]', '[/thxlabels]', '[thxrow]', '[/thxrow]',
    '[magnet]magnet:?xt=urn:btih:0123456789abcdef0123456789abcdef01234567&dn=x[/magnet]', '**', '*', '__', '_', '~~', '==', '||', '^', '~', '`',
    '```', '> ', '>! ', '- ', '1. ', '| ', '|---|', '# ', '[!NOTE]', '- [x] ', '[link](https://c.net)', '![p](https://c.net/p.png)',
    '<https://d.io>', '[^1]', "\n[^1]: note\n", '<kbd>', '</kbd>', ':fire:', 'https://e.com/a_b', 'word ', 'słowo ', "\n", "\n\n", '\\*', '&', '<b>',
    '"', "'", '[url=https://a.com/x/onmouseover=alert(1)//]', '[url=https://b.com/y/style=color:red//]', '[url]https://c.com/z/onfocus=alert(2)//',
    '[x](https://d.com/w/onclick=alert(3)//)', 'https://e.com/v/onmouseover=alert(4)// ', '[img]https://g.com/[url]https://h.com/v/onerror=alert(5)//[/url].png[/img]',
    '[url]https://i.com/[list][*]onmouseover=alert(6)//[/url]'];
$rtSeed = (int)(getenv('RICHTEXT_SEED') ?: random_int(1, 2000000000));
mt_srand($rtSeed);
$rtBadAttr = [];
$rtBadFrame = [];
$rtRuns = 0;
for ($i = 0; $i < 1200; $i++) {
    $text = '';
    for ($j = mt_rand(3, 40); $j > 0; $j--) $text .= $rtTokens[mt_rand(0, count($rtTokens) - 1)];
    foreach (['bbcode', 'markdown', 'flarum'] as $f) {
        $rtRuns++;
        $out = richtextRender($text, $f, $rtCfg, $i % 4 !== 0);
        $why = $rtForeign($out);
        if ($why && count($rtBadAttr) < 5) $rtBadAttr[] = $f . ' ' . json_encode($text, JSON_UNESCAPED_UNICODE) . ' -> ' . implode(' ', array_slice($why, 0, 3));
        $why = $rtFrame('<div class="rt-body">' . $out . '</div>');
        if ($why !== null && count($rtBadFrame) < 5) $rtBadFrame[] = $f . ' ' . json_encode($text, JSON_UNESCAPED_UNICODE) . ': ' . $why;
    }
}
check("1.96.1: $rtRuns random texts of all three formats, others every time: no element gets an attribute the renderer does not write, every tag is written strictly",
      $rtBadAttr === [], "RICHTEXT_SEED=$rtSeed " . implode(' | ', $rtBadAttr));
check("1.96.1: the same $rtRuns texts in a page: the browser builds exactly the tree written, and the page after the text stays where it was",
      $rtBadFrame === [], "RICHTEXT_SEED=$rtSeed " . implode(' | ', $rtBadFrame));
$draw = static fn(string $t, string $f = 'bbcode', bool $in = true): string => str_replace(' rel="nofollow noopener noreferrer ugc" target="_blank"', '',
    richtextRender($t, $f, $rtCfg + ['site_url' => 'https://tracker.example/'], $in));

$out = '';
foreach (['bbcode', 'markdown', 'flarum'] as $f) {
    foreach ([5, 6, 7, 40] as $size) {
        $h = $draw('[hide]https://x.co/' . str_repeat('%01HIDE0%01', $size) . '.mp4[/hide]', $f);
        if (strlen($h) > 3000 + 40 * $size || preg_match('/[\x00-\x08]/', $h) || !str_contains($h, '</i> HIDE0HIDE0')) $out .= " $f/$size: " . strlen($h);
    }
}
check('a hidden block whose link spells the renderer\'s own mark stays a line, with its letters as words', $out === '', $out);
$h = $draw('[hide]a[hide]b[hide]c[/hide]d[/hide]e[/hide]');
check('… and a block in a block in a block is still three blocks', substr_count($h, '<div class="rt-hide">') === 3 && !str_contains($h, 'HIDE')
      && strip_tags($h) === 'abcde', $h);

$lost = [];
foreach (['bbcode', 'markdown', 'flarum'] as $f) {
    foreach ([30000, 500000] as $size) {
        if (substr_count($draw('[hide]' . str_repeat('a ', $size >> 1) . '[/hide] koniec', $f), 'a') < $size >> 1) $lost[] = "$f/$size";
        $guest = $draw('[hide]' . str_repeat('a ', $size >> 1) . '[/hide] koniec', $f, false);
        if (str_contains($guest, 'a a') || !str_contains($guest, 'koniec')) $lost[] = "$f/$size guest";
    }
}
foreach (["- a\n" => '<li>', "1. a\n" => '<li>', "> a\n" => 'a', "- [x] a\n" => 'rt-task-done', '**b** ' => '<strong>', "***\n" => '<hr', "| a |\n" => 'a'] as $line => $want) {
    foreach (['markdown', 'flarum'] as $f) {
        if ($f === 'flarum' && $line === "- [x] a\n") continue;
        $h = $draw(str_repeat($line, 20000), $f);
        if (substr_count($h, $want) < 15000) $lost[] = $f . ' ' . trim($line) . ' ' . substr_count($h, $want);
    }
}
if (substr_count($draw("> [!NOTE]\n" . str_repeat("> a\n", 20000), 'markdown'), 'a') < 20000) $lost[] = 'callout';
check('a long hidden block, a list, a quote and a callout of twenty thousand lines are drawn, not lost', $lost === [], implode(', ', $lost));

check('a quote in a quote is two quotes, each with its author, and a [list] in a [list] is a list in an item',
      $draw('[quote=a][quote=b]in[/quote]out[/quote]') === '<blockquote class="rt-quote"><cite class="rt-cite">a</cite><blockquote class="rt-quote"><cite class="rt-cite">b</cite>in</blockquote>out</blockquote>'
      && $draw('[list][*]a[list=1][*]b[*]c[/list][*]d[/list]') === '<ul class="rt-list"><li>a<ol class="rt-list rt-list-num"><li>b</li><li>c</li></ol></li><li>d</li></ul>',
      $draw('[list][*]a[list=1][*]b[*]c[/list][*]d[/list]'));
$h = $draw('[spoiler=A]x[spoiler]y[/spoiler]z[/spoiler] [size=20]a[size=10]b[/size]c[/size] [color=red]a[color=blue]b[/color]c[/color]');
check('… and so are a spoiler, a size and a colour', substr_count($h, '<details') === 2 && substr_count($h, '</details>') === 2 && !str_contains($h, '[')
      && str_contains($h, 'font-size:20px">a<span class="rt-size" style="font-size:10px">b</span>c</span>') && str_contains($h, 'color:red">a<span class="rt-color" style="color:blue">b</span>c</span>'), $h);
$h = $draw('[quote]open [quote]closed[/quote] [quote]two[/quote][quote]three[/quote]');
check('an opener nothing closes is words, and the pairs after it are pairs', str_contains($h, '[quote]open') && substr_count($h, '<blockquote') === 3 && substr_count($h, '</blockquote>') === 3, $h);
$h = $draw('[list][*]a[list]words first[*]b[/list]c[*]d[/list]');
check('a list the renderer cannot read stays as typed inside the one it can', substr_count($h, '<li>') === 2 && str_contains($h, 'a[list]words first[*]b[/list]c'), $h);
$bad = [];
foreach (['markdown', 'flarum'] as $f) {
    $h = $draw("- a\n  - b\n    1. c\n    2. d\n- e\n\n1. x\n   - y\n2. z", $f);
    if ($h !== '<ul class="rt-list"><li>a<ul class="rt-list"><li>b<ol class="rt-list rt-list-num"><li>c</li><li>d</li></ol></li></ul></li><li>e</li></ul>'
             . '<ol class="rt-list rt-list-num"><li>x<ul class="rt-list"><li>y</li></ul></li><li>z</li></ol>') $bad[] = "$f: $h";
}
check('an indented point belongs to the point above it, and the numbers go on after it', $bad === [], implode(' | ', $bad));
$deep = '';
for ($i = 0; $i < 400; $i++) $deep .= str_repeat('  ', $i) . "- p$i\n";
$h = $draw($deep, 'flarum');
check('a staircase of four hundred steps is eight lists deep and keeps every point', substr_count($h, '<li>') === 400 && substr_count($h, '<ul') === 8, substr_count($h, '<li>') . '/' . substr_count($h, '<ul'));

$slow = [];
$took = static function (string $token, int $n, string $f) use ($rtCfg): float {
    $t0 = microtime(true);
    richtextRender(str_repeat($token, intdiv($n, strlen($token))), $f, $rtCfg, true);
    return microtime(true) - $t0;
};
foreach (['>!a', '>!a ', '||a ', '~~a ', '[img]', '[img]a', '[table]a', '[quote]', '[quote=a]b', '[b]a', '[url=https://a.pl]a', '[a](', '[a](https://a.pl ', '![a](', '**a ', '__a ', "- a\n", "> a\n", '- ',
          '[hide', '[hide=', '[list][*]a', '[td]a', '[upl-image a]', '<https://a.pl', 'https://a.pl/', "| a |\n"] as $token) {
    foreach (['bbcode', 'markdown', 'flarum'] as $f) {
        $long = $took($token, 100000, $f);
        if ($long < 0.5) continue;
        $short = min($took($token, 25000, $f), $took($token, 25000, $f));
        if ($long > 9 * $short) $long = min($long, $took($token, 100000, $f), $took($token, 100000, $f));
        if ($long > 9 * $short) $slow[] = json_encode($token) . "/$f " . round($long, 2) . ' s, a quarter of it ' . round($short, 2) . ' s';
    }
}
check('the time grows with the text and not with its square: twenty-six shapes nothing closes, a hundred thousand characters each', $slow === [], implode(', ', $slow));

$twice = ['https://evil.example\\@tryhackx.org/x', 'https://evil.example\\.tryhackx.org/x', 'https://tryhackx.org@evil.example/', 'https://u:p@evil.example/', 'https://tryhackx.org/a\\b'];
check('an address a browser reads differently than this site is no link, no source link and never trusted',
      array_filter($twice, static fn($u) => richtextSafeUrl($u) !== null || richtextValidateSourceUrl($u, $cfg) === null || richtextIsTrusted($u, $cfg)
          || richtextAutoSourceUrl((string)json_encode(['url' => $u]), $cfg) !== null || str_contains($draw("[url=$u]x[/url]"), '<a')) === []);
check('… while an @ in the path is part of the address, and a trusted one asks nothing', $draw('[url=https://tryhackx.org/@me/a@b]x[/url]') === '<p><a href="https://tryhackx.org/@me/a@b">x</a></p>');
check('a trusted domain is known with a dot at its end and in capitals', richtextIsTrusted('https://TryHackX.org./x', $cfg) && !richtextIsTrusted('https://tryhackx.org.evil.example/x', $cfg));

$bad = [];
foreach (['https://tracker.example/api.php?endpoint=user_messages&with=alice', 'https://tracker.example/?lang=en', 'https://TRACKER.example./?action=bridge&token=x', 'http://tracker.example:443/?lang=en',
          'https://tracker.example/api.php/x.png', 'https://tracker.example/x.png?lang=en'] as $u) {
    foreach (['bbcode' => "[img]$u" . '[/img]', 'markdown' => "![x]($u)", 'flarum' => "![x]($u)"] as $f => $t) if (str_contains($draw($t, $f), '<img')) $bad[] = "$f $u";
}
check('a picture whose address is a page of this site is a link: reading a text must not press anything', $bad === [], implode(' | ', $bad));
check('… and this site\'s own pictures are pictures, the full-size address too',
      substr_count($draw('[img]https://tracker.example/i/5-10x10.webp[/img][img]https://tracker.example/i/5-10x10.webp?full=1[/img][img]https://tracker.example/assets/img/logo.png[/img]'), '<img') === 3
      && !str_contains($draw('[img]https://tracker.example/i/5-10x10.webp?full=1[/img]'), 'src="https://tracker.example/i/5-10x10.webp?'));

$seen = static fn(string $t, array $c = [], string $for = 'description', string $f = 'bbcode'): string => richtextRenderIn($for, null, $t, $f, $c + $rtCfg + ['site_url' => 'https://tracker.example/'], true);
$foreign = '[img]https://pics.example/a.png[/img]';
$h = $seen($foreign);
check('a picture of another site in a description waits for a click, and says whose server it will ask',
      !str_contains($h, '<img') && str_contains($h, '<button type="button" class="rt-img-ask" data-src="https://pics.example/a.png"') && str_contains($h, 'pics.example</span>'), $h);
check('… shown at once or written as a link where the owner prefers that',
      str_contains($seen($foreign, ['rt_foreign_images' => 'show']), '<img class="rt-img"')
      && str_contains($seen($foreign, ['rt_foreign_images' => 'link']), 'class="rt-img-link"') && !str_contains($seen($foreign, ['rt_foreign_images' => 'link']), '<img')
      && !str_contains($seen($foreign, ['rt_foreign_images' => 'anything']), '<img'));
check('… and at once from the sites the owner listed, with their subdomains and nobody else\'s',
      str_contains($seen($foreign, ['rt_image_hosts' => 'https://example/, pics.example']), '<img') && str_contains($seen('[img]https://a.pics.example/a.png[/img]', ['rt_image_hosts' => 'pics.example']), '<img')
      && !str_contains($seen('[img]https://notpics.example/a.png[/img]', ['rt_image_hosts' => 'pics.example']), '<img'));
$h = $seen('[thxlabels=2][thxrow][img]https://a.example/1.png[/img][img]https://tracker.example/i/5-10x10.webp[/img][/thxrow][/thxlabels]');
check('… a label keeps its place in the grid', str_contains($h, '<button type="button" class="rt-img-ask rt-label"') && str_contains($h, '<img class="rt-img rt-label"'), $h);
$h = $seen('[url=https://a.example/x][img]https://b.example/1.png[/img][/url]', ['rt_foreign_images' => 'link']);
check('… and inside a link it is that link\'s words, not a link in a link', substr_count($h, '<a ') === 1 && str_contains($h, 'href="https://a.example/x"') && str_contains($h, 'b.example'), $h);
$bad = [];
foreach (['bbcode' => $foreign, 'markdown' => '![x](https://pics.example/a.png)', 'flarum' => 'https://pics.example/a.png'] as $f => $t) {
    $h = $seen($t, ['rt_foreign_images' => 'show', 'rt_image_hosts' => 'pics.example'], 'message', $f);
    if (str_contains($h, '<img') || !str_contains($h, 'href="https://pics.example/a.png"')) $bad[] = "$f: $h";
}
check('in a private message it is a link whatever Settings say about descriptions', $bad === [], implode(' | ', $bad));
$c = richtextCountHtml(richtextRender('[img]https://a.example/1.png[/img] https://b.example [magnet]magnet:?xt=urn:btih:' . str_repeat('a', 40) . '[/magnet]', 'bbcode', ['rt_magnet_uri' => '0'] + $rtCfg, true));
check('one drawing counts what a separate count did, a magnet card without its address included', $c === ['images' => 1, 'links' => 2], json_encode($c));

$plain = static fn(string $t, string $f = 'bbcode', bool $in = true): string => str_replace(' data-external="1"', '', $draw($t, $f, $in));
$bare = static fn(string $u): string => '<a href="' . $u . '">' . $u . '</a>';
$all = ['bbcode', 'markdown', 'flarum'];

$bad = [];
foreach (["Zobacz :https://example.com:, potem", '(zobacz :https://example.com:)', '(zobacz :https://example.com/strona:)', 'Adres :https://example.com/strona:. I dalej', 'Czy :https://example.com/a:?!',
          'https://pl.wikipedia.org/wiki/Torrent_(plik)', '(:https://pl.wikipedia.org/wiki/Torrent_(plik):).', ':https://example.com/?a=1&amp;b=2:; dalej', '&#039;:https://example.com/a:&#039;', '„:https://example.com:”, ale', ':https://example.com/a:… dalej'] as $row) {
    [$before, $url, $after] = str_contains($row, ':https') ? preg_split('/:(?=https)|(?<!https):/', $row, 3) : ['', $row, ''];
    foreach ($all as $f) {
        $h = $plain(html_entity_decode($before . $url . $after, ENT_QUOTES), $f);
        if ($h !== "<p>$before" . $bare($url) . "$after</p>") $bad[] = "$f $row: $h";
    }
}
check('an address in a sentence is a link to that address: the comma, the full stop, the quote and the bracket round it stay outside', $bad === [], implode(' | ', $bad));
$h = [$plain('**https://example.com/a**'), $plain('**https://example.com/a**', 'flarum'), $plain('**https://example.com/a**', 'markdown')];
check('… and so do the marks round it, which are marks where the format has them', $h === ['<p>**' . $bare('https://example.com/a') . '**</p>', '<p><strong>' . $bare('https://example.com/a') . '</strong></p>',
      '<p><strong>' . $bare('https://example.com/a') . '</strong></p>'], implode(' | ', $h));
$h = [$plain('https://example.com/a.mp4, dalej'), $plain('https://example.com/a.png. Dalej', 'flarum'), $plain('(https://youtu.be/aqz-KE-bpKQ)', 'flarum')];
check('… a film and a picture as well', str_contains($h[0], 'href="https://example.com/a.mp4"') && str_contains($h[0], '</a>, dalej') && str_contains($h[1], 'src="https://example.com/a.png">. Dalej')
      && str_contains($h[2], 'watch?v=aqz-KE-bpKQ"') && str_ends_with($h[2], '</a>)</p>'), implode(' | ', $h));

$bad = [];
foreach (['https://example.org/?a=MQ==&b=Mg==' => '<p>' . $bare('https://example.org/?a=MQ==&amp;b=Mg==') . '</p>', '[pobierz](https://example.org/~jan/~plik.zip)' => '<p><a href="https://example.org/~jan/~plik.zip">pobierz</a></p>',
          'waga ~5 GB, po wypakowaniu ~12 GB' => '<p>waga ~5 GB, po wypakowaniu ~12 GB</p>', '2 * 3 * 4 i a == b == c' => '<p>2 * 3 * 4 i a == b == c</p>', 'H~2~O, x^2^ i y^3^' => '<p>H<sub>2</sub>O, x<sup>2</sup> i y<sup>3</sup></p>',
          "> raz\n> dwa" => '<blockquote class="rt-quote">raz<br>dwa</blockquote>', "- a\n  - b" => '<ul class="rt-list"><li>a<ul class="rt-list"><li>b</li></ul></li></ul>',
          '~~https://example.org/a~~ i ==stare: https://example.org/b==' => '<p><s>' . $bare('https://example.org/a') . '</s> i <mark class="rt-mark">stare: ' . $bare('https://example.org/b') . '</mark></p>',
          '\\*bez kursywy\\* i snake_case_word' => '<p>*bez kursywy* i snake_case_word</p>', "||wers\n- a||\n\ntu ||tajne|| dalej" => null, '1984. Rok' => '<p>1984. Rok</p>'] as $t => $want) {
    $h = $plain($t, 'markdown');
    if ($want === null ? !preg_match('~^<details class="rt-spoiler">.*wers<ul class="rt-list"><li>a</li></ul></div></details><p>tu <span class="rt-ispoiler" tabindex="0">tajne</span> dalej</p>$~s', $h) : $h !== $want) $bad[] = json_encode($t) . ": $h";
}
check('Markdown leaves an address whole and a "~5 GB" as it is; a list in a list, a quote of two lines and the marks in pairs are what they say', $bad === [], implode(' | ', $bad));
$h = $plain("> [!NOTE]\n> uwaga **ważna**\n> - a\n\n- [x] tak\n- [ ] nie\n\n==x== <kbd>C</kbd>", 'markdown');
check('… and keeps what only it has: a callout, tasks, marked words, a key', str_contains($h, '<div class="rt-callout rt-callout-note"><div class="rt-callout-k">Note</div>uwaga <strong>ważna</strong><ul class="rt-list"><li>a</li></ul></div>')
      && substr_count($h, 'class="rt-task') === 4 && str_contains($h, '<mark class="rt-mark">x</mark> <kbd>C</kbd>'), $h);

$bad = [];
foreach (['flarum', 'markdown'] as $f) {
    $h = $plain('[a](https://example.com/foo\\_bar) ![a\\_b](https://example.com/foo\\_bar.png) [b](https://example.com/foo\\)bar) \\*tekst\\* https://example.com/x\\_y', $f);
    if ($h !== '<p><a href="https://example.com/foo_bar">a</a> <img class="rt-img" loading="lazy" referrerpolicy="no-referrer" alt="a_b" src="https://example.com/foo_bar.png"> <a href="https://example.com/foo)bar">b</a> *tekst* '
             . $bare('https://example.com/x_y') . '</p>') $bad[] = "$f: $h";
}
$h = $plain('[url=https://example.com/foo\\_bar]x[/url] [youtube]https://youtu.be/aqz\\-KE\\-bpKQ[/youtube]', 'flarum');
check('a character after a backslash is that character in an address too', $bad === [] && str_contains($h, 'href="https://example.com/foo_bar"') && str_contains($h, 'watch?v=aqz-KE-bpKQ"'), implode(' | ', $bad) . $h);

$bad = [];
foreach (['bbcode' => ['[quote=Ala]cześć[/quote]', '[list][*]a[/list]', '[code]x[/code]', '[hr]', '[center]a[/center]', '[table][tr][td]1[/td][/tr][/table]'], 'markdown' => ['> cześć', '- a', "```\nx\n```", '---', '# Tytuł', "| A |\n|---|\n| 1 |"],
          'flarum' => ['> cześć', '- a', '[code]x[/code]', '---', '# Tytuł', '[quote]a[/quote]']] as $f => $blocks) {
    foreach ($blocks as $b) {
        foreach (["przed\n\n$b\npo", "przed\n\n$b\n\n\npo"] as $t) {
            $h = $plain($t, $f);
            if (str_contains($h, '<br>') || !str_starts_with($h, '<p>przed</p><') || !str_ends_with($h, '><p>po</p>')) $bad[] = "$f " . json_encode($t) . ": $h";
        }
    }
    if ($plain("a\nb\n\nc\n\n\n\nd", $f) !== '<p>a<br>b</p><p>c</p><p>d</p>') $bad[] = "$f akapity";
}
check('no empty line is left beside a quote, a list, code, a line, a heading or a table, and an empty line still starts a paragraph', $bad === [], implode(' | ', $bad));

$lost = [];
foreach (['[url=www.a.pl]pobierz[/url]' => 0, '[img]www.a.pl/x.png[/img]' => 0, '[url="https://a.pl/x"]x[/url]' => 0, '[url=https://a.pl/' . str_repeat('x', 1900) . ']x[/url]' => 0, 'https://a.pl i [b]nic[/b]' => 0,
          '[url=a.pl/x]pobierz[/url]' => 1, '[img]x.png[/img]' => 1, '[url=https://a.pl/' . str_repeat('x', 2000) . ']x[/url]' => 1, '[url=javascript:alert(1)]x[/url][img]ftp://a.pl/x.png[/img]' => 2] as $t => $gone) {
    $c = (object)['n' => 0];
    if (richtextValidate($t, 'bbcode', ['rt_lost' => $c] + $rtCfg) !== null || $c->n !== $gone || (richtextLostNote($c) !== '') !== ($gone > 0)) $lost[] = substr($t, 0, 40) . " $c->n";
}
foreach (['[x](www.a.pl) [Full](2008)' => 0, '[x](/tmp/a) ![z](b.png)' => 2] as $t => $gone) {
    richtextRender($t, 'markdown', ['rt_lost' => $c = (object)['n' => 0]] + $rtCfg, true);
    if ($c->n !== $gone) $lost[] = $t;
}
richtextRender('[url=https://a.pl/x]x[/url]', 'bbcode', ['rt_links_text' => '1', 'rt_lost' => $c = (object)['n' => 0]] + $rtCfg);
if ($c->n !== 0) $lost[] = 'a new account';
check('an address that is not drawn is counted and named to its author, the text is not refused; "www." and quotes round it are understood', $lost === []
      && str_contains($plain('[url=www.a.pl]pobierz[/url][img]www.a.pl/x.png[/img]'), '<a href="https://www.a.pl">pobierz</a><img') && str_contains(richtextLostNote((object)['n' => 3]), '3'), implode(' | ', $lost));

$h = $plain("A[^1] i B[^ź].\n\n[^1]: pierwsze **źródło**\n[^ź]: https://example.org/z\n[^3]: bez odnośnika", 'markdown');
check('two notes in one line are two links and a list of two, and a note nothing points at stays readable', substr_count($h, '<sup class="rt-fn">') === 2 && !str_contains($h, '^1') && str_contains($h, '<p>[^3]: bez odnośnika</p>')
      && str_contains($h, '<li id="fn-1">pierwsze <strong>źródło</strong></li>') && substr_count($h, '<li') === 2 && str_contains($h, '>' . $bare('https://example.org/z') . '</li></ol>'), $h);
$bad = [];
foreach (['markdown' => "[hide]zob. [^1] i [a][b][/hide]\n\n[^1]: TAJNE\n[b]: https://TAJNE.example/", 'flarum' => "[hide][a][b][/hide]\n\n[b]: https://TAJNE.example/"] as $f => $t) {
    if (stripos($draw($t, $f, false), 'tajne') !== false) $bad[] = "$f guest";
    if (stripos($draw($t, $f, true), 'tajne') === false) $bad[] = "$f member";
}
check('… unless the reader is a guest and the text has a hidden part, which may be what pointed at it', $bad === [], implode(', ', $bad));

$h = [];
foreach (['pl', 'en'] as $code) {
    $GLOBALS['__lang']['current'] = null;
    langInit(['default_language' => $code, 'enabled_languages' => 'en,pl'], $code);
    $h[$code] = strip_tags(richtextRender("> [!WARNING]\n> x\n\n[hide]y[/hide]", 'markdown', $rtCfg) . '|' . richtextRender('x[/hide]', 'bbcode', $rtCfg)) . '|' . richtextValidateSourceUrl('http://a.pl', $rtCfg);
}
check('what the renderer says by itself is in the reader\'s language', str_starts_with($h['pl'], 'Ostrzeżeniex') && substr_count($h['pl'], 'Zaloguj się') === 2
      && str_contains($h['pl'], 'musi zaczynać się') && str_starts_with($h['en'], 'Warningx') && str_contains($h['en'], 'has to start with'), implode(' || ', $h));

$noise = [];
set_error_handler(static function (int $no, string $what) use (&$noise): bool { $noise[] = $what; return true; });
$h = $plain('[size=0]a[/size][size=0%]b[/size][size=1]c[/size][size=7]d[/size][size=8]e[/size][size=150%]f[/size]');
restore_error_handler();
check('a size of nothing leaves the words as they are and nothing in the log', $noise === [] && str_starts_with($h, '<p>ab<span class="rt-size" style="font-size:10px">c</span>') && substr_count($h, 'rt-size') === 4, implode(', ', $noise) . $h);

$bad = [];
foreach (['watch?v=aqz-KE-bpKQ', 'watch?feature=x&v=aqz-KE-bpKQ&t=9', 'embed/aqz-KE-bpKQ', 'shorts/aqz-KE-bpKQ', 'live/aqz-KE-bpKQ?si=x', 'youtu.be'] as $p) {
    $u = $p === 'youtu.be' ? 'https://youtu.be/aqz-KE-bpKQ' : 'https://www.youtube.com/' . $p;
    foreach (["[youtube]{$u}[/youtube]" => 'bbcode', $u => 'flarum', '[yt]' . substr($u, 8) . '[/yt]' => 'flarum'] as $t => $f) {
        if (!str_contains($draw($t, $f), 'YouTube: aqz-KE-bpKQ</a>')) $bad[] = "$f $t";
    }
}
check('a film is a film by every address YouTube has, in the tag and without it', $bad === [] && !str_contains($draw('https://evil.example/?v=aqz-KE-bpKQ', 'flarum'), 'YouTube:'), implode(', ', $bad));

$bad = [];
foreach (['Wpisz `[code]tekst[/code]` w poście' => ['flarum', '<p>Wpisz <code class="rt-inline">[code]tekst[/code]</code> w poście</p>'], "```\n[code]a[/code]\n```" => ['flarum', '<pre class="rt-code"><code>[code]a[/code]</code></pre>'],
          'a ```b``` c' => ['markdown', '<p>a <code class="rt-inline">b</code> c</p>'], "~~~\n```\na\n```\n~~~" => ['markdown', "<pre class=\"rt-code\"><code>```\na\n```</code></pre>"], "```\nkod```\npo" => ['markdown', '<pre class="rt-code"><code>kod</code></pre><p>po</p>']] as $t => [$f, $want]) {
    if (($h = $draw($t, $f)) !== $want) $bad[] = "$f " . json_encode($t) . ": $h";
}
check('code in code is shown as it was typed', $bad === [], implode(' | ', $bad));

$slow = [];
foreach (['https://a.pl/' . str_repeat(')', 60000), 'a' . str_repeat("\n", 60000) . 'b', str_repeat('<kbd>', 12000) . 'x</kbd>', str_repeat('a ~~ b ', 5000) . str_repeat('https://a.pl/~~ ', 5000), implode("\n", array_map(static fn($i) => "[^$i]\n[^$i]: y", range(1, 4000)))] as $t) {
    foreach ($all as $f) {
        $t0 = microtime(true);
        if ($draw($t, $f) === '') $slow[] = "$f empty " . substr($t, 0, 20);
        if (microtime(true) - $t0 > 3.0) $slow[] = $f . ' ' . round(microtime(true) - $t0, 1) . ' s ' . substr($t, 0, 20);
    }
}
check('… and none of it makes a long text slow', $slow === [], implode(', ', $slow));
$long = $draw(str_repeat('[quote=x]a[/quote] ', 400) . str_repeat('b', 20000), 'bbcode');
check('hundreds of quotes before a long text are all drawn, and the text with them', substr_count($long, '<blockquote') === 400 && strlen($long) > 20000, strlen($long) . ' signs');

finish();
