<?php

const FACTS_NAME_VERSION = 5;

const FACTS_ANIME_GROUPS = 'subsplease|erai-raws|horriblesubs|ember|judas|asw|yameii|varyg|lolihouse|sakurato|nekomoe kissaten|dbd-raws|vcb-studio|kitaujisub|ani|toonshub'
    . '|ohys-raws|leopard-raws|beatrice-raws|reinforce|commie|gjm|kaleido-subs|anime time|animerg';

const FACTS_TITLE_END = '(?:2160|1440|1080|720|576|540|480|360)[pi](?:\d\d)?|\d{3,4} ?[x×] ?\d{3,4}|[48]k|uhd|fhd|qhd|full[ ._-]?hd'
    . '|web[ ._-]?(?:dl|rip)|blu[ ._-]?ray|(?:bd|br|dvd|hd|tv|sat|dvb|vhs|cam)[ ._-]?rip|hdtv|pdtv|dvd(?:5|9|scr)|bd(?:25|50)|(?:bd)?remux|hd[ ._-]?cam|telesync|hd-?t[sc]|telecine'
    . '|x26[45]|h[ .]?26[45]|hevc|avc|av1|vp9|xvid|divx|mpeg-?[24]|hdr(?:10)?(?:\+|plus|p)?|dovi|dolby[ ._-]?vision|10[ ._-]?bit|hi10p?'
    . '|atmos|true-?hd|dts(?:-?(?:hd|x))?|e?-?ac-?3|(?:ddp?|aac)\+?[ ._]?[257][ ._]?[01]|flac|mp3|\d{2,3}[ ._-]?kbps|(?:16|24)[ ._-]?bit|epub|pdf|mobi|azw3|m4b|cbz|cbr'
    . '|dual[ ._-]?audio|lektor|napisy|vostfr|truefrench|complete[ ._-](?:series|season|collection)|v\d+(?:\.\d+)+|repack|proper';

const FACTS_TITLE_TAIL = ['the', 'pl', 'polish', 'pol', 'german', 'french', 'spanish', 'italian', 'russian', 'ukrainian', 'turkish', 'english', 'eng', 'hindi', 'tamil', 'telugu', 'malayalam', 'kannada', 'bengali',
    'japanese', 'korean', 'chinese', 'vff', 'vfq', 'multi', 'dual', 'audio', 'sub', 'subs', 'subbed', 'dub', 'dubbed', 'dubbing', 'extended', 'uncut', 'unrated', 'uncensored', 'remastered', 'imax', 'theatrical', 'directors',
    'director', 's', 'cut', 'edition', 'limited', 'internal', 'final', 'complete', 'web', 'bd', 'dvd', 'hd', 'open', 'matte', 'criterion', 'anniversary'];

const FACTS_NAME_RES = ['q:sd' => 1, 'q:720p' => 2, 'q:1080p' => 3, 'q:1440p' => 4, 'q:2160p' => 5];

const FACTS_NAME_BITS = ['v:h264', 'v:h265', 'v:av1', 'v:vp9', 'v:mpeg2', 'v:xvid', 'v:vc1', 'h:hdr10', 'h:hdr10p', 'h:dv', 'h:hlg', 'h:hdr',
    'a:aac', 'a:ac3', 'a:eac3', 'a:atmos', 'a:dts', 'a:dtshdma', 'a:truehd', 'a:flac', 'a:opus', 'a:mp3', 'a:pcm',
    's:webdl', 's:webrip', 's:bluray', 's:remux', 's:hdtv', 's:dvd', 's:cam',
    'l:multi', 'l:lektor_pl', 'l:dub_pl', 'l:sub_pl', 'l:audio_pl', 'l:audio_en', 'l:sub_en',
    'v:10bit', 'g:anime', 'l:fr', 'l:de', 'l:es', 'l:it', 'l:ru', 'l:ja', 'l:ko', 'l:zh', 'l:hi'];

function factsMode(array $cfg): string
{
    return ($cfg['facts_source'] ?? 'desc') === 'desc_name' ? 'desc_name' : 'desc';
}

function factsNameClean(string $name): string
{
    return preg_replace(['~[\[(【]\s*[^\]\)】\s]*\.(?:pl|org|com|net|to|re|mx|bz|info|cc|ws|me|io|se|ru|eu|xyz|lol|ag|is|co|uk|tv)\s*[\])】]~iu',
                         '~(?<![A-Za-z0-9])www\.[^\s\])】]+~iu'], ' ', $name) ?? $name;
}

function factsFromName(string $name): array
{
    $name = factsNameClean($name);
    $n = ' ' . mb_strtolower($name) . ' ';
    $has = static fn(string $re): bool => preg_match('/(?<![a-z0-9])(?:' . $re . ')(?![a-z0-9])/u', $n) === 1;
    $caps = static fn(string $re): bool => preg_match('/(?<![A-Za-z0-9])(?:' . $re . ')(?![A-Za-z0-9])/u', ' ' . $name . ' ') === 1;
    $adult = factsNameAdult($name, $n);
    $res = null;
    if ($has('2160p|(?:3840|4096) ?[x×] ?\d{3,4}')) $res = 2160;
    elseif ($has('1440p|2560 ?[x×] ?\d{3,4}|qhd')) $res = 1440;
    elseif ($has('1080[pi]|1920 ?[x×] ?\d{3,4}|fhd|full[ ._-]?hd')) $res = 1080;
    elseif ($has('720p|1280 ?[x×] ?\d{3,4}')) $res = 720;
    elseif ($has('576[pi]|480[pi]|360p|720 ?[x×] ?(?:576|480)')) $res = 480;
    $gate = $res !== null || $has('(?:hd|sat|dvb|tv|bd|br|web|dvd)[ ._-]?rip|web[ ._-]?dl|blu[ ._-]?ray|xxx|s\d{1,2}e\d{1,3}') || $caps('PAL|NTSC')
         || preg_match('/\.(?:mkv|mp4|avi|m4v|wmv|mov|webm)\s*$/iu', $name);
    if ($res === null && $has('4k|uhd')) $res = 2160;
    $codec = null;
    foreach (['v:h265' => 'x265|h[ .]?265|hevc', 'v:h264' => 'x264|h[ .]?264|avc', 'v:av1' => 'av1', 'v:vp9' => 'vp9',
              'v:xvid' => 'xvid|divx', 'v:mpeg2' => 'mpeg-?2', 'v:vc1' => 'vc-?1'] as $id => $re) {
        if ($has($re)) { $codec = $id; break; }
    }
    $src = null;
    foreach (['s:remux' => 'remux|bdremux', 's:webrip' => 'web[ ._-]?rip', 's:webdl' => 'web[ ._-]?dl', 's:bluray' => 'blu[ ._-]?ray|bd[ ._-]?rip|br[ ._-]?rip|bd25|bd50',
              's:hdtv' => 'hdtv|tv[ ._-]?rip|pdtv', 's:dvd' => 'dvd[ ._-]?rip|dvd5|dvd9|dvdscr', 's:cam' => 'hd[ ._-]?cam|cam[ ._-]?rip|telesync|hd-?ts|hd-?tc|telecine'] as $id => $re) {
        if ($has($re)) { $src = $id; break; }
    }
    $gate = $gate || $codec !== null || $src !== null;
    if ($src === null && $caps('WEB')) $src = 's:webdl';
    if ($src === null && $res !== null && $caps('AMZN|NF|DSNP|HMAX|ATVP|PCOK|HULU|PMTP|SKST|CRAV')) $src = 's:webdl';
    if ($src === null && $res !== null && $caps('BD')) $src = 's:bluray';
    if ($src === null && $caps('DVD')) $src = 's:dvd';
    if ($src === null && $caps('CAM')) $src = 's:cam';
    if (!$gate) return factsNameOther($name, $n, $adult);
    $tags = [];
    if ($res !== null) $tags[] = factsResTag($res);
    if ($codec !== null) $tags[] = $codec;
    if ($has('hdr10\+|hdr10plus|hdr10p')) $tags[] = 'h:hdr10p';
    if (preg_match('/(?<![a-z0-9])hdr10(?![a-z0-9+]|plus)/u', $n)) $tags[] = 'h:hdr10';
    if ($has('dovi|dolby[ ._-]?vision') || $caps('DV[5-8]?')) $tags[] = 'h:dv';
    if ($has('hlg')) $tags[] = 'h:hlg';
    if (!array_filter($tags, fn($t) => str_starts_with($t, 'h:')) && $has('hdr')) $tags[] = 'h:hdr';
    if ($has('atmos')) $tags[] = 'a:atmos';
    if ($has('true-?hd')) $tags[] = 'a:truehd';
    if ($has('dts-?hd[ ._-]?ma|dts-?x|dtsx')) $tags[] = 'a:dtshdma';
    elseif ($has('dts(?:-?hd)?')) $tags[] = 'a:dts';
    if ($has('e-?ac-?3|eac3|dd\+|ddp(?:[ ._]?[257](?:[ ._]?[01])?)?')) $tags[] = 'a:eac3';
    elseif ($has('ac-?3|dd[ ._]?[257](?:[ ._]?[01])?')) $tags[] = 'a:ac3';
    if ($has('aac(?:[ ._]?[257](?:[ ._]?[01])?)?')) $tags[] = 'a:aac';
    if ($has('flac')) $tags[] = 'a:flac';
    if ($caps('OPUS') || $has('opus[ ._]?[1-7]\.?[01]|(?:av1|vvc|hevc|x26[45]|vp9|aac)[ ._-]+opus|opus[ ._-]+(?:av1|vvc|hevc|x26[45]|vp9)|\[opus\]')) $tags[] = 'a:opus';
    if ($has('mp3')) $tags[] = 'a:mp3';
    if ($has('l?pcm')) $tags[] = 'a:pcm';
    if ($has('10[ ._-]?bit|hi10p?|ma10p')) $tags[] = 'v:10bit';
    if ($src !== null) $tags[] = $src;
    $lang = [];
    if ($has('lektor(?:[ ._-]?pl)?')) $lang[] = 'l:lektor_pl';
    if ($has('dubbing(?:[ ._-]?pl)?|pldub|dubpl|dub[ ._-]?pl|pl[ ._-]?dub')) $lang[] = 'l:dub_pl';
    if ($has('napisy(?:[ ._-]?pl)?|plsubs?|subpl|pl[ ._-]?subs?|subs?[ ._-]?pl')) $lang[] = 'l:sub_pl';
    if (!$lang && ($has('polish') || $caps('PL|POL'))) $lang[] = 'l:audio_pl';
    $nAudio = (string)preg_replace('/(?<![a-z0-9])(?:eng?|english)[ ._-]?subs?(?![a-z0-9])/u', ' ', $n);
    if ($nAudio !== $n) $lang[] = 'l:sub_en';
    if (preg_match('/(?<![a-z0-9])(?:eng|english)(?![a-z0-9])/u', $nAudio)) $lang[] = 'l:audio_en';
    if (preg_match('/(?<![A-Za-z0-9])(?:MULTi|MULTI|Multi)\d?(?![A-Za-z0-9])(?![ ._-]?(?:subs?|SUBS?|Subs?))/u', $name) || $has('dual[ ._-]?audio')) $lang[] = 'l:multi';
    foreach (['l:fr' => ['french|truefrench|vostfr|vff|vfq', 'FRE|FRA'], 'l:de' => ['german|deutsch', 'GER'], 'l:es' => ['spanish|castellano|español|espanol|latino', 'SPA|ESP'],
              'l:it' => ['italian|italiano', 'ITA'], 'l:ru' => ['russian', 'RUS'], 'l:ja' => ['japanese', 'JPN|JAP'], 'l:ko' => ['korean', 'KOR'],
              'l:zh' => ['chinese|mandarin|cantonese|中文|国语|國語|粤语|粵語|简繁|繁中|简中|中字|简体|繁體', 'CHS|CHT'], 'l:hi' => ['hindi', 'HINDI']] as $id => [$words, $codes]) {
        if ($has($words) || $caps($codes)) $lang[] = $id;
    }
    $tags = array_merge($tags, $lang);
    if (preg_match('/^\s*\[(?:' . FACTS_ANIME_GROUPS . ')\]/iu', $name)) $tags[] = 'g:anime';
    $series = $has('s\d{1,2}(?:e\d{1,3})+|s\d{1,2}(?:-s?\d{1,2})?|season|sezon|complete[ ._-]series|\d{1,2}x\d{2,3}|odc(?:inek)?[ ._-]{0,2}\d{1,4}|episode[ ._-]?\d{1,4}|(?:mini)?serial') || preg_match('/\s-\s(?!19\d\d|20\d\d)\d{2,4}(?:v\d)?\s|\[(?!19\d\d\]|20\d\d\])\d{1,4}(?:v\d)?\]|[\[(](?!(?:19|20)\d\d\s?[-~])\d{2,4}\s?[-~]\s?\d{2,4}[\])]|第\s?\d+\s?[话話集]|全\d+集/u', $n);
    $tags[] = $adult ? 't:adult' : ($series ? 't:series' : 't:movie');
    $order = array_flip(FACTS_GROUPS);
    usort($tags, fn($a, $b) => [$order[$a[0]] ?? 99] <=> [$order[$b[0]] ?? 99]);
    return ['tags' => array_values(array_unique($tags)), 'year' => factsNameYear($n)];
}

function factsNameTitle(string $name, ?int $year): array
{
    $name = factsNameClean($name);
    $name = preg_replace('/^(?:[\s._-]*(?:\[[^\]]*+\]|【[^】]*+】))++(?=.*\pL)/u', '', $name) ?? $name;
    if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $name)) {
        $latin = implode(' ', preg_grep('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', preg_split('/[\s._\/]+/u', $name) ?: [], PREG_GREP_INVERT) ?: []);
        if (preg_match('/^[^\pL]*+\pL{3}/u', $latin)) $name = $latin;
    }
    $ends = [];
    $episode = '';
    if (preg_match('/(?<![a-z0-9])(?:s(\d{1,2})(?:[ ._-]?e(\d{1,4}))?(?:(?:[ ._]?-[ ._]?[se]?|[ ._-]?e)(\d{1,4}))?|(\d{1,2})x(\d{2,3})|(?:season|sezon|seria)[ ._-]?(\d{1,2})(?:[ ._]?-[ ._]?(\d{1,2}))?)(?![a-z0-9])/iu',
                   $name, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)
        || preg_match('/\s-\s()(\d{1,4})(?:v\d)?(?=\s*(?:[\[(]|\.\w{3}$|$))/u', $name, $m, PREG_OFFSET_CAPTURE)) {
        $ends[] = $m[0][1];
        $n = static fn(int $i): ?int => ($m[$i][0] ?? '') === '' ? null : (int)$m[$i][0];
        foreach (['s' => $n(1) ?? $n(4) ?? $n(6), 'e' => $n(2) ?? $n(5), '-' => $n(3) ?? $n(7)] as $sign => $no) if ($no !== null) $episode .= $sign . $no;
    }
    $quality = preg_match('/(?<![a-z0-9])(?:' . FACTS_TITLE_END . ')(?![a-z0-9])|\.(?:mkv|mp4|avi|m4v|wmv|mov|webm)\s*$|\[/iu', $name, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : null;
    if ($quality !== null) $ends[] = $quality;
    $words = static function (string $s): array {
        $w = explode('-', factsLatin(preg_replace(["/['’`´]/u", '/&/'], ['', ' and '], $s) ?? ''));
        for ($n = count($w); $n > 1 && in_array($w[$n - 1], FACTS_TITLE_TAIL, true); $n--);
        return array_slice($w, 0, $n);
    };
    $rest = [];
    if ($year !== null && preg_match_all('/(?<![0-9])' . $year . '(?![0-9])/', $name, $m, PREG_OFFSET_CAPTURE)) {
        $ends[] = $at = end($m[0])[1];
        if ($episode === '' && $quality !== null && $quality > $at) $rest = array_diff($words(substr($name, $at + 4, $quality - $at - 4)), FACTS_TITLE_TAIL, ['']);
    }
    $ends = array_filter($ends, static fn(int $at): bool => preg_match('/[\pL\pN]/u', substr($name, 0, $at)) === 1);
    $title = $words($ends ? substr($name, 0, min($ends)) : $name);
    if (count($title) > 1 && $title[0] === 'the') array_shift($title);
    return [implode(' ', array_merge($title, count($rest) > 1 ? $rest : [])), $episode];
}

function factsTitleKey(string $name, ?int $year, int $kind): int
{
    [$title, $episode] = factsNameTitle($name, $year);
    return $title === '' ? 0 : (int)hexdec(substr(sha1(($episode !== '' ? FACTS_KINDS['t:series'] : $kind) . "\n$title\n$episode"), 0, 15));
}

function factsNameYear(string $n): ?int
{
    $max = (int)date('Y') + 1;
    $n = (string)preg_replace('/[\[(][0-9a-f]{8}[\])]/', ' ', $n);
    $year = '(19[2-9][0-9]|20[0-9][0-9])(?![0-9])(?!\s*[x×]\s*(?!26[4-6])[0-9]{3,4})(?!\s*[km]b(?:ps|\/s|it))';
    if (preg_match('/[(\[]\s*' . $year . '/u', $n, $ym) && (int)$ym[1] <= $max) return (int)$ym[1];
    if (preg_match_all('/(?<![0-9])(?<![0-9][x×])' . $year . '/u', $n, $ym)) {
        foreach (array_reverse($ym[1]) as $y) { if ((int)$y <= $max) return (int)$y; }
    }
    return null;
}

function factsNameAdult(string $name, string $n): bool
{
    $code = '(?:FC2[ ._-]?PPV[ ._-]?\d{5,8}|(?!(?:UFC|WRC|WWE|AEW|NBA|NFL|NHL|MLB|ISO|IEC|IEEE|RFC|DIN|CVE|SCP|GTX|RTX)-)[A-Z]{2,6}-(?!(?:19|20)\d\d(?!\d))\d{3,5}(?![0-9]))';
    $lead = '^\s*(?:(?:【[^】]{0,60}】|\[[^\]]{0,60}\])\s*)*';
    if (preg_match('/' . $lead . 'FC2[ ._-]?PPV/iu', $name)) return true;
    if (preg_match('/' . $lead . $code . '(?:[ ._-]?(?:CH|C|UC|U|4K|HD|FHD|uncensored|leak|破解|中文字幕))*+(?:\.(?:mp4|mkv|avi|wmv))?\s*$/u', $name)) return true;
    if (preg_match('/' . $lead . $code . '[ ._-]*(?:\[[^\]]*\]\s*)?[\p{Han}\p{Hiragana}\p{Katakana}【]/u', $name)) return true;
    return preg_match('/(?<![a-z0-9])(?:xxx|porn|porno|pornhub|onlyfans|fansly|brazzers|bangbros|realitykings|naughty[ ._-]?america|hentai|nsfw|r-?18|jav|18\+|playboy)(?![a-z0-9])'
                    . '|成年コミック|成人向け|無修正|无码|無碼|エロ|色情|av女优|av女優/u', $n) === 1;
}

function factsNameOther(string $name, string $n, bool $adult): array
{
    $has = static fn(string $re): bool => preg_match('/(?<![a-z0-9])(?:' . $re . ')(?![a-z0-9])/u', $n) === 1;
    $caps = static fn(string $re): bool => preg_match('/(?<![A-Za-z0-9])(?:' . $re . ')(?![A-Za-z0-9])/u', ' ' . $name . ' ') === 1;
    $tags = [];
    $trim = trim($name);
    if ($adult) $tags[] = 't:adult';
    elseif ($has('fitgirl|dodi|elamigos|el[ ._-]amigos|steamrip|anadius|insaneramzes|razor1911|early[ ._-]access|nsp|xci')
            || $caps('RUNE|PLAZA|CODEX|FLT|GOG|TENOKE|EMPRESS|DINOByTES|CPY|HOODLUM|PROPHET|TiNYiSO|SKIDROW|RELOADED|DARKSiDERS')) $tags[] = 't:game';
    elseif ($has('audiobook|audiobooki|audio[ ._-]book|m4b|czyta|narrated|unabridged|słuchowisko|sluchowisko')) $tags[] = 't:audiobook';
    elseif ($has('epub|pdf|mobi|azw3?|fb2|djvu|cbr|cbz|ebook|e-book|同人誌|dl版|中国翻訳') || preg_match('/\(c\d{2,3}\)/u', $n)) $tags[] = 't:book';
    elseif ($has('flac|alac|\d{3}[ ._-]?kbps|(?:16|24)[ ._-]?bit|(?:16|24)[ ._-](?:44|48|88|96|176|192)(?:[.,]\d)?(?:[ ._-]?khz)?|hi-?res|vinyl|winyl|discography|dyskografia|ost|soundtrack|lossless')
            || $caps('APE')) $tags[] = 't:music';
    elseif ($has('x64|x86|amd64|arm64|portable|pre-?activated|multilingual|keygen|macos|windows|win(?:7|8|10|11)|apk|dmg|exe|msi|setup')
            || preg_match('/(?<![0-9a-z])v\d+(?:\.\d+){2,}|_\d+(?:\.\d+){2,}/u', $n)) $tags[] = 't:software';
    elseif ($has('mp3|wav')) $tags[] = 't:music';
    elseif ($has('build[ ._]?\d{4,}|simulator')) $tags[] = 't:game';
    elseif (preg_match('/^[^-–—\[\]\.]{2,80} \((?:19|20)\d{2}\)$/u', $trim) || preg_match("/^[A-Za-z0-9'&,!]+(?:\.[A-Za-z0-9'&,!]+)+\.(?:19|20)\d{2}$/u", $trim)) {
        $tags[] = 't:movie';
    }
    if (in_array('t:music', $tags, true)) {
        if ($has('flac')) $tags[] = 'a:flac';
        if ($has('mp3|\d{3}[ ._-]?kbps')) $tags[] = 'a:mp3';
    }
    if (!$tags) return ['tags' => [], 'year' => null];
    $order = array_flip(FACTS_GROUPS);
    usort($tags, fn($a, $b) => [$order[$a[0]] ?? 99] <=> [$order[$b[0]] ?? 99]);
    return ['tags' => $tags, 'year' => factsNameYear($n)];
}

function factsKinds(array $cfg): array
{
    $counts = json_decode((string)($cfg['facts_counts'] ?? ''), true);
    $n = is_array($counts['n'] ?? null) ? $counts['n'] : [];
    $out = [];
    foreach (FACTS_KINDS as $id => $code) {
        if ($code > 2 && empty($n[$id])) continue;
        $out[] = substr($id, 2);
    }
    return $out;
}

function factsNameCodes(array $tags): array
{
    $kind = 0;
    foreach ($tags as $id) {
        if (isset(FACTS_KINDS[$id])) { $kind = FACTS_KINDS[$id]; break; }
    }
    $res = 0;
    $bits = 0;
    foreach ($tags as $id) {
        if (isset(FACTS_NAME_RES[$id])) $res = max($res, FACTS_NAME_RES[$id]);
        $bit = array_search($id, FACTS_NAME_BITS, true);
        if ($bit !== false) $bits |= 1 << $bit;
    }
    return [$kind, $res, $bits];
}

function factsNameStore(PDO $db, array $rows): int
{
    if (!$rows || !schemaReady($db)) return 0;
    $up = [];
    $gone = [];
    $blocks = tagsBlocked($db, array_map(fn($r) => (string)($r['info_hash'] ?? ''), $rows));
    foreach ($rows as $r) {
        $hash = strtolower((string)($r['info_hash'] ?? ''));
        if (!preg_match('/^[0-9a-f]{40}$/', $hash)) continue;
        $f = factsFromName((string)($r['name'] ?? ''));
        if (isset($blocks[$hash])) $f['tags'] = array_values(array_diff($f['tags'], $blocks[$hash]));
        if (!$f['tags']) { $gone[] = $hash; continue; }
        [$kind, $res, $bits] = factsNameCodes($f['tags']);
        $up[] = [$hash, $kind, $res, (int)($f['year'] ?? 0), $bits, factsTitleKey((string)$r['name'], $f['year'], $kind)];
    }
    foreach (array_chunk($up, 500) as $chunk) {
        $sql = "INSERT INTO name_facts (info_hash, nf_kind, nf_res, nf_year, nf_bits, nf_title) VALUES " . implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?)'))
             . " ON DUPLICATE KEY UPDATE nf_kind = VALUES(nf_kind), nf_res = VALUES(nf_res), nf_year = VALUES(nf_year), nf_bits = VALUES(nf_bits), nf_title = VALUES(nf_title)";
        $st = $db->prepare($sql);
        $st->execute(array_merge(...$chunk));
    }
    foreach (array_chunk($gone, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $db->prepare("DELETE FROM name_facts WHERE info_hash IN ($in)")->execute($chunk);
    }
    return count($up);
}

function factsNameTick(PDO $db, array $cfg, float $budget = 15.0): array
{
    if (factsMode($cfg) !== 'desc_name' || !schemaReady($db)) return ['read' => 0, 'done' => true];
    if (($cfg['name_facts_ver'] ?? '1') !== (string)FACTS_NAME_VERSION) {
        $db->prepare("REPLACE INTO settings (`key`, `value`) VALUES ('name_facts_cursor', ''), ('name_facts_ver', ?)")->execute([(string)FACTS_NAME_VERSION]);
        $cfg['name_facts_cursor'] = '';
    }
    $t0 = microtime(true);
    $cursor = (string)($cfg['name_facts_cursor'] ?? '');
    if ($cursor === 'done') return ['read' => 0, 'done' => true];
    $read = 0;
    $st = $db->prepare("SELECT info_hash, name FROM index_catalog WHERE info_hash > ? ORDER BY info_hash LIMIT 5000");
    while (microtime(true) - $t0 < $budget) {
        $st->execute([$cursor]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            $read += factsNameWhitelist($db);
            $cursor = 'done';
            break;
        }
        $read += factsNameStore($db, $rows);
        $cursor = (string)$rows[count($rows) - 1]['info_hash'];
    }
    $db->prepare("REPLACE INTO settings (`key`, `value`) VALUES ('name_facts_cursor', ?)")->execute([$cursor]);
    return ['read' => $read, 'done' => $cursor === 'done'];
}

function factsNameWhitelist(PDO $db): int
{
    $rows = $db->query("SELECT info_hash, name FROM whitelist WHERE banned = 0 AND name IS NOT NULL AND name <> ''")->fetchAll(PDO::FETCH_ASSOC);
    $n = factsNameStore($db, $rows);
    $db->prepare("REPLACE INTO settings (`key`, `value`) VALUES ('name_facts_wl_at', ?)")->execute([(string)time()]);
    return $n;
}
