<?php

const FACTS_TEXT_MAX = 400000;

function factsPlain(string $text): string
{
    $text = mb_substr(str_replace(["\r\n", "\r"], "\n", $text), 0, FACTS_TEXT_MAX);
    if (!mb_check_encoding($text, 'UTF-8')) $text = mb_scrub($text, 'UTF-8');
    $text = richtextStripHidden($text, "\n");
    $text = preg_replace('~\[magnet\b[^\]]*\].*?\[/magnet\]~isu', ' ', $text) ?? $text;
    $text = preg_replace('~\[/?[a-z*][a-z0-9*]{0,15}(?:=[^\]\n]{0,200})?\]~iu', '', $text) ?? $text;
    $text = preg_replace('~(\*\*|__)~', '', $text) ?? $text;
    $text = str_replace(['\\~', '\\*', '\\_', '\\#', '\\-'], ['~', '*', '_', '#', '-'], $text);
    return preg_replace('/^[ \t]*#{1,6}[ \t]+/mu', '', $text) ?? $text;
}

function factsFields(string $line): array
{
    if (!preg_match_all('/(?:^|,\s*)([\p{Lu}][\p{L}\p{N} ()\/._\'-]{0,40}?)\s*:(?!\/\/)[ \t\x{00A0}]*/u', $line, $m, PREG_OFFSET_CAPTURE)) return [];
    $out = [];
    $n = count($m[0]);
    for ($i = 0; $i < $n; $i++) {
        $start = $m[0][$i][1] + strlen($m[0][$i][0]);
        $end = $i + 1 < $n ? $m[0][$i + 1][1] : strlen($line);
        $value = trim(substr($line, $start, max(0, $end - $start)), " \t,;\u{00A0}");
        $out[] = [trim($m[1][$i][0]), $value];
    }
    return $out;
}

function factsSections(string $plain): array
{
    $sections = [['type' => 'general', 'f' => []]];
    $cur = 0;
    foreach (explode("\n", $plain) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^[_\-=*]{3,}$/u', $line)) {
            $sections[] = ['type' => 'general', 'f' => []];
            $cur = count($sections) - 1;
            continue;
        }
        if (preg_match('/^(general|video|audio|text|menu)(?:\s*#\s*\d+)?$/iu', $line, $hm)) {
            $sections[] = ['type' => strtolower($hm[1]), 'f' => []];
            $cur = count($sections) - 1;
            continue;
        }
        $fields = factsFields($line);
        if (!$fields) continue;
        $head = strtolower($fields[0][0]);
        if (in_array($head, ['video', 'audio', 'text'], true) && ($fields[0][1] === '' || preg_match('/^#?\d+/', $fields[0][1]))) {
            $sections[] = ['type' => $head, 'f' => []];
            $cur = count($sections) - 1;
            array_shift($fields);
        }
        foreach ($fields as [$k, $v]) $sections[$cur]['f'][] = [mb_strtolower($k), $v];
    }
    return $sections;
}

function factsField(array $section, array $labels): ?string
{
    foreach ($section['f'] as [$k, $v]) if (in_array($k, $labels, true) && $v !== '') return $v;
    return null;
}

function factsNumber(string $raw): ?float
{
    $s = preg_replace('/[ \x{00A0}\x{202F}\']/u', '', trim($raw)) ?? '';
    if ($s === '' || !preg_match('/^\d[\d.,]*$/', $s)) return null;
    $dot = strrpos($s, '.');
    $comma = strrpos($s, ',');
    if ($dot !== false && $comma !== false) {
        $dec = $dot > $comma ? '.' : ',';
        $s = str_replace($dec === '.' ? ',' : '.', '', $s);
        $s = str_replace($dec, '.', $s);
    } elseif ($comma !== false) {
        $s = substr_count($s, ',') > 1 ? str_replace(',', '', $s) : str_replace(',', '.', $s);
    } elseif ($dot !== false && substr_count($s, '.') > 1) {
        $s = str_replace('.', '', $s);
    }
    return is_numeric($s) ? (float)$s : null;
}

function factsKbps(string $value): ?int
{
    $value = explode(' / ', $value)[0];
    if (!preg_match('/(\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?:[.,]\d+)?|\d+(?:[.,]\d+)?)\s*(kb\/s|kbps|mb\/s|mbps|b\/s)/iu', $value, $m)) return null;
    $n = factsNumber($m[1]);
    if ($n === null || $n <= 0) return null;
    $unit = strtolower($m[2]);
    $kbps = str_starts_with($unit, 'm') ? $n * 1000 : ($unit === 'b/s' ? $n / 1000 : $n);
    $kbps = (int)round($kbps);
    return $kbps >= 1 && $kbps <= 1000000 ? $kbps : null;
}

function factsPixels(?string $value): ?int
{
    if ($value === null || !preg_match('/(\d{1,2}(?:[ \x{00A0}\x{202F}]\d{3})|\d{2,5})\s*(?:pixels?|px|pikseli)?/iu', $value, $m)) return null;
    $n = (int)preg_replace('/\D/', '', $m[1]);
    return $n >= 16 && $n <= 20000 ? $n : null;
}

function factsResClass(int $w, int $h): int
{
    if ($w >= 3200 || $h >= 1800) return 2160;
    if ($w >= 2200 || $h >= 1300) return 1440;
    if ($w >= 1600 || $h >= 900) return 1080;
    if ($w >= 1100 || $h >= 650) return 720;
    return 480;
}

function factsResTag(int $res): string
{
    return $res >= 2160 ? 'q:2160p' : ($res >= 1440 ? 'q:1440p' : ($res >= 1080 ? 'q:1080p' : ($res >= 720 ? 'q:720p' : 'q:sd')));
}

function factsVideoCodec(string $format, string $more = ''): ?string
{
    $f = strtolower($format . ' ' . $more);
    if (preg_match('/\b(hevc|h\.?265|x265)\b/', $f)) return 'v:h265';
    if (preg_match('/\b(avc|h\.?264|x264)\b/', $f)) return 'v:h264';
    if (preg_match('/\bav1\b/', $f)) return 'v:av1';
    if (preg_match('/\bvp9\b/', $f)) return 'v:vp9';
    if (preg_match('/\bvc-?1\b|\bwvc1\b/', $f)) return 'v:vc1';
    if (preg_match('/mpeg-4 visual|\bxvid\b|\bdivx\b/', $f)) return 'v:xvid';
    if (preg_match('/mpeg video|mpeg-2|\bmpeg2\b/', $f)) return 'v:mpeg2';
    return null;
}

function factsHdr(string $value): array
{
    $v = strtolower($value);
    $out = [];
    if (str_contains($v, 'dolby vision') || preg_match('/\bdvhe\b|\bdovi\b/', $v)) $out[] = 'h:dv';
    if (str_contains($v, 'hdr10+') || str_contains($v, 'st 2094 app 4') || str_contains($v, 'hdr10 plus')) $out[] = 'h:hdr10p';
    if (preg_match('/hdr10(?!\+)/', $v) || str_contains($v, 'st 2086') || str_contains($v, 'pq')) $out[] = 'h:hdr10';
    if (str_contains($v, 'hlg') || str_contains($v, 'arib std-b67')) $out[] = 'h:hlg';
    return $out;
}

function factsAudio(string $format, string $commercial, string $title = ''): array
{
    $f = strtolower(trim($format));
    $c = strtolower($commercial . ' ' . $title);
    $out = [];
    if (str_contains($c, 'atmos') || preg_match('/\bjoc\b|16-ch/', $f)) $out[] = 'a:atmos';
    if (str_contains($c, 'truehd') || str_starts_with($f, 'mlp')) $out[] = 'a:truehd';
    elseif (str_contains($c, 'master audio') || str_contains($f, 'xll') || str_contains($c, 'dts:x') || str_contains($c, 'dts-hd ma')) $out[] = 'a:dtshdma';
    elseif (str_starts_with($f, 'dts') || str_contains($c, 'dts')) $out[] = 'a:dts';
    elseif (str_starts_with($f, 'e-ac-3') || str_contains($c, 'digital plus') || str_contains($c, 'dd+')) $out[] = 'a:eac3';
    elseif (str_starts_with($f, 'ac-3') || str_contains($c, 'dolby digital')) $out[] = 'a:ac3';
    elseif (str_starts_with($f, 'aac') || str_contains($c, 'aac')) $out[] = 'a:aac';
    elseif (str_starts_with($f, 'flac')) $out[] = 'a:flac';
    elseif (str_starts_with($f, 'opus')) $out[] = 'a:opus';
    elseif (str_starts_with($f, 'mpeg audio') || str_starts_with($f, 'mp3')) $out[] = 'a:mp3';
    elseif (str_starts_with($f, 'pcm') || str_starts_with($f, 'lpcm')) $out[] = 'a:pcm';
    return $out;
}

function factsLang(string $value): ?string
{
    $v = mb_strtolower(trim($value));
    if ($v === '') return null;
    if (preg_match('/^(polish|polski|pl|pol)\b/u', $v)) return 'pl';
    if (preg_match('/^(english|angielski|en|eng)\b/u', $v)) return 'en';
    return 'other';
}

function factsSource(string $value): ?string
{
    $v = strtolower($value);
    if (str_contains($v, 'remux')) return 's:remux';
    if (preg_match('/web[ ._-]?rip/', $v)) return 's:webrip';
    if (preg_match('/web[ ._-]?dl|\bweb\b/', $v)) return 's:webdl';
    if (preg_match('/blu[ ._-]?ray|\bbd(?:[ ._-]?rip|25|50)?\b|\bbr[ ._-]?rip\b/', $v)) return 's:bluray';
    if (str_contains($v, 'hdtv') || str_contains($v, 'tvrip')) return 's:hdtv';
    if (preg_match('/\bdvd|\bvob\b/', $v)) return 's:dvd';
    if (preg_match('/\b(cam|hdcam|ts|telesync|hdts|tc|telecine)\b/', $v)) return 's:cam';
    return null;
}

function factsGenreSlug(string $genre): string
{
    $s = mb_strtolower(trim($genre));
    $s = strtr($s, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z']);
    $s = (string)preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}

function factsLatin(string $s): string
{
    static $plain = null;
    $plain ??= class_exists('Transliterator') ? (Transliterator::create('Any-Latin; Latin-ASCII; Lower()') ?: false) : false;
    return factsGenreSlug($plain ? (string)$plain->transliterate($s) : $s);
}

function factsLabelValue(string $plain, array $labels): ?string
{
    $alt = implode('|', array_map(fn($l) => preg_quote($l, '/'), $labels));
    if (!preg_match('/(?:^|[,;|\x{2022}\x{00B7}\x{25AA}\x{25BA}*]|\s-\s)[ \t\x{00A0}]*(?:' . $alt . ')[ \t\x{00A0}]*(?::|：|\s[-–]\s)[ \t\x{00A0}]*([^\n]{0,300})/miu', $plain, $m)) return null;
    $value = $m[1];
    if (preg_match('/,\s*[\p{L}][\p{L}\p{N} ()\/._\'-]{0,40}?\s*[:：](?!\/\/)/u', $value, $next, PREG_OFFSET_CAPTURE)) $value = substr($value, 0, $next[0][1]);
    $value = preg_replace('/^[\s\x{00A0},.;]+|[\s\x{00A0},.;]+$/u', '', $value) ?? '';
    return $value === '' ? null : $value;
}

function factsYears(string $value): array
{
    if (!preg_match_all('/(?<!\d)(\d{4})(?!\d)/', $value, $m)) return [null, null];
    $max = (int)date('Y') + 2;
    $years = array_values(array_filter(array_map('intval', $m[1]), fn($y) => $y >= 1870 && $y <= $max));
    if (!$years) return [null, null];
    $end = max($years);
    if (count($years) === 1 && preg_match('/\d{4}\s*[-–—]\s*(?:$|\)|…|\.\.\.|obecnie|present|now)/iu', $value)) $end = FACTS_ONGOING;
    return [min($years), $end];
}

function factsCount(string $value): ?int
{
    if (!preg_match('/(\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+|\d+)/u', $value, $m)) return null;
    $n = (int)preg_replace('/\D/', '', $m[1]);
    return $n >= 1 && $n <= 100000 ? $n : null;
}

function factsSeasons(string $value): ?int
{
    $value = preg_replace('/\([^)]*\)/u', ' ', $value) ?? $value;
    $count = 0;
    $rest = preg_replace_callback('/(?<![\p{L}\d])S?(\d{1,3})\s*[-–—]\s*S?(\d{1,3})(?!\d)/iu', function (array $m) use (&$count): string {
        if ((int)$m[2] >= (int)$m[1]) $count += (int)$m[2] - (int)$m[1] + 1;
        return ' ';
    }, $value) ?? $value;
    preg_match_all('/(?<!\d)\d{1,3}(?!\d)/', $rest, $m);
    $singles = array_map('intval', $m[0] ?? []);
    $n = ($count === 0 && count($singles) === 1) ? $singles[0] : $count + count($singles);
    return $n >= 1 && $n <= 500 ? $n : null;
}

function factsMinutes(string $value): ?int
{
    $value = str_replace(['\\', '~', '≈', '±'], ' ', $value);
    $sum = 0.0;
    $count = 0;
    foreach (array_slice(preg_split('/\s+[-–—\/]\s+|\s*\|\s*/u', $value) ?: [], 0, 20) as $part) {
        $part = mb_strtolower(trim($part));
        if ($part === '') continue;
        $total = 0.0;
        $found = false;
        if (preg_match('/(?<!\d)(\d{1,3}):(\d{2})(?::(\d{2}))?(?!\d)/', $part, $mm)) {
            $total = isset($mm[3]) || (int)$mm[1] <= 9 ? (int)$mm[1] * 60 + (int)$mm[2] : (int)$mm[1] + (int)$mm[2] / 60;
            $found = true;
        } else {
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*(?:h|hr|hrs|hours?|godz\.?|godzin[ay]?|godzina)(?![\p{L}])/u', $part, $mm)) { $total += (float)str_replace(',', '.', $mm[1]) * 60; $found = true; }
            if (preg_match('/(\d+)\s*(?:m|min|mins|minut[ay]?|minutes?)(?![\p{L}])/u', $part, $mm)) { $total += (int)$mm[1]; $found = true; }
            if (preg_match('/(\d+)\s*(?:s|sec|secs|sek|seconds?|sekund[ay]?)(?![\p{L}])/u', $part, $mm)) { $total += (int)$mm[1] / 60; $found = true; }
            if (!$found && preg_match('/^(\d{1,4})$/', $part, $mm)) { $total = (int)$mm[1]; $found = true; }
        }
        if ($found && $total > 0) { $sum += $total; $count++; }
    }
    if (!$count) return null;
    $n = (int)round($sum / $count);
    return $n >= 1 && $n <= 6000 ? $n : null;
}

function factsRating(string $plain, string $site): ?float
{
    if (!preg_match('/(?<![\p{L}])' . preg_quote($site, '/') . '(?![\p{L}])[^\d\n]{0,20}(\d{1,2}(?:[.,]\d{1,2})?)\s*\/\s*10(?!\d)/iu', $plain, $m)) return null;
    $v = (float)str_replace(',', '.', $m[1]);
    return $v >= 0 && $v <= 10 ? round($v, 1) : null;
}

function factsRateMode(string $value): ?string
{
    $value = explode(' / ', $value)[0];
    if (preg_match('/variable|zmienn/iu', $value)) return 'V';
    if (preg_match('/constant|sta[łl]/iu', $value)) return 'C';
    return null;
}

function factsChannels(string $value): ?string
{
    if (!preg_match('/(\d{1,2})\s*(?:channels?|kana)/iu', $value, $m)) return null;
    $n = (int)$m[1];
    return [1 => '1.0', 2 => '2.0', 3 => '2.1', 6 => '5.1', 7 => '6.1', 8 => '7.1'][$n] ?? ($n > 0 && $n <= 24 ? $n . 'ch' : null);
}

function factsAudioLabel(array $trackTags): ?string
{
    foreach (['a:truehd', 'a:dtshdma', 'a:dts', 'a:eac3', 'a:ac3', 'a:flac', 'a:pcm', 'a:opus', 'a:aac', 'a:mp3'] as $id) {
        if (in_array($id, $trackTags, true)) return FACTS_LABELS[$id] . (in_array('a:atmos', $trackTags, true) ? ' Atmos' : '');
    }
    return null;
}

function factsKindWord(string $value): ?string
{
    foreach (['t:audiobook' => 'audio[ -]?book(?:i|s)?|s[łl]uchowisk[oa]',
              't:series' => 'series|serial|miniserial|miniseries|mini-series|sitcom',
              't:game' => 'gr[ay]|games?',
              't:book' => 'ksi[ąa][żz]k[ai]|e-?book(?:i|s)?|books?|komiksy?|comics?|manga|czasopism[oa]|magazines?',
              't:music' => 'muzyka|music|albumy?|albums|p[łl]yt[ay]|singiel|soundtrack|dyskografi[ae]|discography',
              't:software' => 'program(?!\s+(?:tele|tv))|programy|software|aplikacj[ae]|applications?|apps?|system operacyjny|operating system',
              't:movie' => 'filmy?|movies?|films|dokument(?:y|alny)?|documentar(?:y|ies)|animacj[ae]|animation'] as $id => $words) {
        if (preg_match('/(?<![\p{L}])(?:' . $words . ')(?![\p{L}])/iu', $value)) return $id;
    }
    return null;
}

function factsFromDescription(string $text, string $title = ''): array
{
    $plain = factsPlain($text);
    $sections = factsSections($plain);
    $tags = [];
    $res = null;
    $rates = [];
    $vmax = [];
    $vmode = null;
    $orates = [];
    $omax = [];
    $omode = null;
    $tracks = [];
    $audioLangs = [];
    $subLangs = [];
    $fallbackCodec = null;
    foreach ($sections as $sec) {
        if ($sec['type'] === 'video') {
            $codec = factsVideoCodec((string)factsField($sec, ['format']), (string)factsField($sec, ['codec id', 'writing library', 'format profile']));
            if ($codec !== null) $tags[$codec] = true;
            $w = factsPixels(factsField($sec, ['width']));
            $h = factsPixels(factsField($sec, ['height']));
            if ($w !== null && $h !== null) $res = max($res ?? 0, factsResClass($w, $h));
            $rate = factsField($sec, ['bit rate', 'nominal bit rate']);
            if ($rate !== null && ($k = factsKbps($rate)) !== null) $rates[] = $k;
            $mx = factsField($sec, ['maximum bit rate']);
            if ($mx !== null && ($k = factsKbps($mx)) !== null) $vmax[] = $k;
            $vmode ??= factsRateMode((string)factsField($sec, ['bit rate mode']));
            foreach (factsHdr((string)factsField($sec, ['hdr format', 'transfer characteristics'])) as $x) $tags[$x] = true;
        } elseif ($sec['type'] === 'audio') {
            $trackTags = factsAudio((string)factsField($sec, ['format']), (string)factsField($sec, ['commercial name']), (string)factsField($sec, ['title']));
            foreach ($trackTags as $x) $tags[$x] = true;
            $ar = factsField($sec, ['bit rate', 'nominal bit rate']);
            $am = factsField($sec, ['maximum bit rate']);
            $tracks[] = ['rate' => $ar !== null ? factsKbps($ar) : null, 'max' => $am !== null ? factsKbps($am) : null,
                         'mode' => factsRateMode((string)factsField($sec, ['bit rate mode'])), 'codec' => factsAudioLabel($trackTags),
                         'ch' => factsChannels((string)factsField($sec, ['channel(s)', 'channels']))];
            $lang = factsLang((string)factsField($sec, ['language']));
            if ($lang !== null) $audioLangs[$lang] = true;
            $trackTitle = mb_strtolower((string)factsField($sec, ['title']));
            if ($lang === 'pl' && str_contains($trackTitle, 'lektor')) $tags['l:lektor_pl'] = true;
            if ($lang === 'pl' && str_contains($trackTitle, 'dubbing')) $tags['l:dub_pl'] = true;
        } elseif ($sec['type'] === 'text') {
            $lang = factsLang((string)factsField($sec, ['language']));
            if ($lang !== null) $subLangs[$lang] = true;
        } else {
            $fallbackCodec ??= factsVideoCodec('', (string)factsField($sec, ['writing library']));
            $o = factsField($sec, ['overall bit rate']);
            if ($o !== null && ($k = factsKbps($o)) !== null) $orates[] = $k;
            $om = factsField($sec, ['maximum overall bit rate']);
            if ($om !== null && ($k = factsKbps($om)) !== null) $omax[] = $k;
            $omode ??= factsRateMode((string)factsField($sec, ['overall bit rate mode']));
        }
    }
    usort($tracks, fn($a, $b) => [$b['rate'] ?? $b['max'] ?? 0, count(array_filter($b, fn($v) => $v !== null))] <=> [$a['rate'] ?? $a['max'] ?? 0, count(array_filter($a, fn($v) => $v !== null))]);
    $best = $tracks && ($tracks[0]['rate'] !== null || $tracks[0]['max'] !== null || $tracks[0]['ch'] !== null) ? $tracks[0] : null;
    if ($fallbackCodec !== null && !array_filter(array_keys($tags), fn($t) => str_starts_with($t, 'v:'))) $tags[$fallbackCodec] = true;

    $kind = null;
    foreach (['Typ', 'Type', 'Rodzaj'] as $label) $kind ??= factsKindWord((string)factsLabelValue($plain, [$label]));
    $serial = factsLabelValue($plain, ['Serial']);
    if ($kind === null && $serial !== null && !preg_match('/^(?:nie|no)\b|^-/iu', $serial)) $kind = 't:series';

    $release = factsLabelValue($plain, ['Typ wydania', 'Release type', 'Źródło', 'Source', 'Format / Jakość']);
    if ($release !== null) {
        $src = factsSource($release);
        if ($src !== null) $tags[$src] = true;
        if (preg_match('/\bhdr\b/i', $release) && !array_filter(array_keys($tags), fn($t) => str_starts_with($t, 'h:'))) $tags['h:hdr'] = true;
        if ($res === null && preg_match('/\b(2160|1440|1080|720|576|480)[pi]\b/i', $release, $rm)) $res = (int)$rm[1] >= 576 ? (int)$rm[1] : 480;
    }

    $langInfo = mb_strtolower((string)factsLabelValue($plain, ['Informacje językowe', 'Wersja językowa', 'Język', 'Language info']));
    if ($langInfo !== '') {
        if (preg_match('/lektor\s*(pl|polski)|polski\s*lektor/u', $langInfo)) $tags['l:lektor_pl'] = true;
        if (preg_match('/dubbing\s*(pl|polski)|polski\s*dubbing/u', $langInfo)) $tags['l:dub_pl'] = true;
        if (preg_match('/napisy\s*(pl|polskie)|polskie\s*napisy/u', $langInfo)) $tags['l:sub_pl'] = true;
        if (preg_match('/napisy\s*(en|eng|angielskie)|angielskie\s*napisy/u', $langInfo)) $tags['l:sub_en'] = true;
        if (preg_match('/(dubbing|lektor|audio)\s*(en|eng|angielski)|oryginaln|angielski\s*(dubbing|audio)/u', $langInfo)) $tags['l:audio_en'] = true;
        if (preg_match('/\bmulti/u', $langInfo)) $tags['l:multi'] = true;
    }
    if (isset($audioLangs['pl']) && !isset($tags['l:lektor_pl']) && !isset($tags['l:dub_pl'])) $tags['l:audio_pl'] = true;
    if (isset($audioLangs['en'])) $tags['l:audio_en'] = true;
    if (isset($subLangs['pl'])) $tags['l:sub_pl'] = true;
    if (isset($subLangs['en'])) $tags['l:sub_en'] = true;
    if (count($audioLangs) >= 3) $tags['l:multi'] = true;

    [$yFrom, $yTo] = [null, null];
    $yearValue = factsLabelValue($plain, ['Rok premiery', 'Rok produkcji', 'Rok wydania', 'Year', 'Released', 'Zakres czasowy']);
    $firstLine = (string)strtok(ltrim($plain), "\n");
    $spans = [];
    if ($yearValue !== null) $spans[] = factsYears($yearValue);
    foreach ([$firstLine, $title] as $t) if (preg_match('/\(\s*(\d{4})\s*(?:([-–—])\s*(\d{4})?\s*)?\)/u', $t, $ym)) $spans[] = factsYears($ym[0]);
    $spans = array_filter($spans, fn($s) => $s[0] !== null);
    if ($spans) { $yFrom = min(array_column($spans, 0)); $yTo = max(array_column($spans, 1)); }

    $seasonsValue = factsLabelValue($plain, ['Sezony', 'Seasons', 'Liczba sezonów']);
    $seasons = $seasonsValue !== null ? factsSeasons($seasonsValue) : null;
    if ($seasonsValue === null && ($seasonsValue = factsLabelValue($plain, ['Sezon', 'Season'])) !== null) {
        $seasons = preg_match('/^\D*\d{1,3}\D*$/u', $seasonsValue) ? 1 : factsSeasons($seasonsValue);
    }
    $episodes = ($v = factsLabelValue($plain, ['Epizody', 'Odcinki', 'Episodes', 'Ilość odcinków', 'Liczba odcinków'])) !== null ? factsCount($v) : null;
    $duration = ($v = factsLabelValue($plain, ['Czas trwania', 'Duration', 'Runtime', 'Długość'])) !== null ? factsMinutes($v) : null;
    $pattern = preg_match('/(?<![\p{L}\p{N}])S(\d{1,2})[ ._-]?E\d{1,4}(?![\p{N}])/iu', $title . "\n" . $plain);

    if ($kind === null || $kind === 't:movie') {
        if (($seasonsValue !== null && preg_match('/[1-9]/', $seasonsValue)) || ($episodes !== null && $episodes >= 2) || $pattern) $kind = 't:series';
        elseif ($res !== null || array_filter(array_keys($tags), fn($t) => str_starts_with($t, 'v:'))) $kind = 't:movie';
    }
    if ($kind !== null) $tags[$kind] = true;

    $genres = [];
    $g = factsLabelValue($plain, ['Gatunek', 'Gatunki', 'Genre', 'Genres']);
    if ($g !== null) {
        foreach (preg_split('/\s*[,\/|]\s*/u', $g) ?: [] as $one) {
            $one = trim($one, " \t.;");
            $slug = factsGenreSlug($one);
            if ($slug === '' || mb_strlen($one) > 40 || count($genres) >= 8) continue;
            $genres[$slug] = mb_strtoupper(mb_substr($one, 0, 1)) . mb_substr($one, 1);
            $tags['g:' . $slug] = true;
        }
    }

    if ($res !== null) $tags[factsResTag($res)] = true;
    $ordered = [];
    foreach (FACTS_GROUPS as $grp) foreach (array_keys($tags) as $t) if (str_starts_with($t, $grp . ':')) $ordered[] = $t;

    return [
        'res' => $res,
        'vbitrate' => $rates ? (int)round(array_sum($rates) / count($rates)) : null,
        'vbitrate_max' => $vmax ? max($vmax) : null, 'vmode' => $vmode,
        'obitrate' => $orates ? (int)round(array_sum($orates) / count($orates)) : null, 'obitrate_max' => $omax ? max($omax) : null, 'omode' => $omode,
        'abitrate' => $best['rate'] ?? null, 'abitrate_max' => $best['max'] ?? null, 'amode' => $best['mode'] ?? null,
        'acodec' => $best['codec'] ?? null, 'achannels' => $best['ch'] ?? null,
        'year_from' => $yFrom, 'year_to' => $yTo,
        'seasons' => $seasons, 'episodes' => $episodes, 'duration_min' => $duration,
        'imdb' => factsRating($plain, 'IMDb'), 'filmweb' => factsRating($plain, 'Filmweb'),
        'pics' => preg_match('/\[img\b|!\[[^\]]*\]\(|upl-image/i', $text) ? 1 : 0,
        'tags' => $ordered, 'genres' => $genres,
    ];
}
