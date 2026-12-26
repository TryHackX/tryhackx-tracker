<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
$base = ['desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1', 'desc_allow_flarum' => '1', 'desc_max_chars' => '4000', 'desc_max_images' => '3', 'desc_max_links' => '10',
         'site_url' => 'https://tracker.test/', 'link_trusted_domains' => ''];
$hash = '0123456789abcdef0123456789abcdef01234567';
$mag = 'magnet:?xt=urn:btih:0123456789ABCDEF0123456789abcdef01234567&dn=Big.Buck_Bunny.2008&xl=1363148800'
     . '&tr=udp%3A%2F%2Ftracker.example.org%3A6969%2Fannounce&tr=javascript%3Aalert(1)';

$md = richtextRender("one\n\n---\n\ntwo\n* * *\nthree", 'markdown', $base, true);
check('markdown: --- and * * * draw a line', substr_count($md, '<hr class="rt-hr">') === 2, $md);
check('the forum format reads pipe tables', str_contains(richtextRender("| a | b |\n|---|---|\n| 1 | 2 |", 'flarum', $base, true), '<table class="rt-table">'));
$forumTags = ['[b]x[/b]', '[i]x[/i]', '[u]x[/u]', '[s]x[/s]', '[del]x[/del]', '[url=https://e.org]x[/url]', '[url]https://e.org[/url]',
    '[img]https://e.org/a.png[/img]', '[email]a@e.org[/email]', '[code]x[/code]', '[code=php]x[/code]', '[quote]x[/quote]', '[quote=Ann]x[/quote]',
    '[quote author=Ann]x[/quote]', "[list]\n[*]a\n[/list]", "[list=1]\n[*]a\n[/list]", '[color=red]x[/color]', '[center]x[/center]', '[size=20]x[/size]',
    '[spoiler]x[/spoiler]', '[spoiler=T]x[/spoiler]', '[spoiler title=T]x[/spoiler]', '[table][tr][th]a[/th][/tr][tr][td]b[/td][/tr][/table]',
    "[magnet]{$mag}[/magnet]", '[thxlabels=2][thxrow][img]https://e.org/a.png[/img][/thxrow][/thxlabels]', '[upl-image-preview uuid=1 url=https://e.org/u.png alt=up]',
    '[upl-image uuid=1 url=https://e.org/u.png]alt[/upl-image]', '[upl-file uuid=2 size=10KB]notes.txt[/upl-file]',
    '[upl-text-preview uuid=3 url=https://e.org/t.txt]t.txt[/upl-text-preview]', '[hide]x[/hide]', '[youtube]aqz-KE-bpKQ[/youtube]', '[left]x[/left]',
    '[right]x[/right]', '[hr]', '[sub]x[/sub]', '[sup]x[/sup]', "| a | b |\n|---|---|\n| 1 | 2 |", "- [ ] task\n- [x] done", '@"Some One"#p12',
    "# H1", "x\n\n---\n\ny", '>!sp!<', '||sp||', '~~x~~', '[font=Arial]x[/font]', '[highlight]x[/highlight]'];
$raw = [];
foreach ($forumTags as $t) {
    $out = strip_tags(richtextRender($t, 'flarum', ['rt_magnet_uri' => '1'] + $base, true));
    if (preg_match('/\[\/?(?:b|i|u|s|del|url|img|email|code|quote|list|\*|color|center|size|spoiler|table|tr|th|td|magnet|thxlabels|thxrow|upl-[a-z-]+|hide|youtube|left|right|hr|sub|sup|font|highlight)\b[^\]]*\]/i', $out)
        || str_contains($out, '|---|') || str_contains($out, '#p12') || str_contains($out, '>!') || str_contains($out, '||')) $raw[] = $t;
}
check('parity: every tag of the forum\'s extensions renders and leaves no raw text (' . count($forumTags) . ' tags)', $raw === [], implode(' | ', $raw));
$links = richtextRender("https://vimeo.com/123456\nhttps://www.twitch.tv/chan\nhttps://soundcloud.com/a/b", 'bbcode', $base, true);
check('Vimeo, Twitch and SoundCloud are named links with their mark, nothing embedded',
      str_contains($links, 'bi-vimeo') && str_contains($links, 'Vimeo: 123456') && str_contains($links, 'Twitch: chan')
      && str_contains($links, 'SoundCloud: a/b') && !str_contains($links, '<iframe'), $links);
$vOff = richtextRender('https://cdn.example.org/clip.mp4', 'bbcode', richtextVideoCfg($base), true);
$vOn = richtextRender('https://cdn.example.org/clip.mp4', 'bbcode', richtextVideoCfg(['rt_video_files' => '1'] + $base), true);
check('a video file is a link, and a click-to-play player only with rt_video_files on', !str_contains($vOff, 'data-vfile') && str_contains($vOn, 'data-vfile="1"'));
check('… and the YouTube player stays with its own setting', !str_contains(richtextRender('[youtube]aqz-KE-bpKQ[/youtube]', 'bbcode',
      richtextVideoCfg(['rt_video_files' => '1', 'rt_youtube' => 'link'] + $base), true), 'data-yt='));
check('CSP: media from https only while video files play', !str_contains(cspPolicy(['csp_mode' => 'enforce'], 'public'), 'media-src')
      && str_contains(cspPolicy(['csp_mode' => 'enforce', 'rt_video_files' => '1'], 'public'), "media-src 'self' https:"));

$md = richtextRender("# One\n## Two\n### Three\n#### Four\n##### Five\n###### Six", 'markdown', $base);
check('markdown headings carry their level', str_contains($md, 'class="rt-h rt-h1">One') && str_contains($md, 'class="rt-h rt-h2">Two')
      && str_contains($md, 'class="rt-h rt-h3">Three') && str_contains($md, 'class="rt-h rt-h4">Four') && str_contains($md, 'class="rt-h rt-h5">Five')
      && str_contains($md, 'class="rt-h rt-h6">Six'), $md);
$fl = richtextRender("# One\n\n## Two\n\n#### Four\n\nSetext\n===\n\nLower\n---", 'flarum', $base);
check('… and so do the forum format\'s, setext ones too', str_contains($fl, 'class="rt-h rt-h1">One') && str_contains($fl, 'class="rt-h rt-h2">Two')
      && str_contains($fl, 'class="rt-h rt-h4">Four') && str_contains($fl, 'class="rt-h rt-h1">Setext') && str_contains($fl, 'class="rt-h rt-h2">Lower'), $fl);
check('… also in a mail', str_contains(richtextMailStyles('<h4 class="rt-h rt-h1">A</h4>'), 'font-size:24px'));

finish();
