<?php
require_once __DIR__ . '/facts_desc.php';
require_once __DIR__ . '/facts_name.php';
require_once __DIR__ . '/facts_filter.php';
require_once __DIR__ . '/facts_sort.php';

const FACTS_VERSION = 3;
const FACTS_TICK_BATCH = 40;
const FACTS_GROUPS = ['q', 'v', 'h', 'a', 's', 'l', 't', 'g'];
const FACTS_ONGOING = 9999;

const FACTS_LABELS = [
    'q:2160p' => '2160p', 'q:1440p' => '1440p', 'q:1080p' => '1080p', 'q:720p' => '720p', 'q:sd' => 'SD',
    'v:h264' => 'AVC', 'v:h265' => 'HEVC', 'v:av1' => 'AV1', 'v:vp9' => 'VP9', 'v:mpeg2' => 'MPEG-2', 'v:xvid' => 'XviD', 'v:vc1' => 'VC-1', 'v:10bit' => '10-bit',
    'h:hdr10' => 'HDR10', 'h:hdr10p' => 'HDR10+', 'h:dv' => 'Dolby Vision', 'h:hlg' => 'HLG', 'h:hdr' => 'HDR',
    'a:aac' => 'AAC', 'a:ac3' => 'AC-3', 'a:eac3' => 'E-AC-3', 'a:atmos' => 'Atmos', 'a:dts' => 'DTS', 'a:dtshdma' => 'DTS-HD MA',
    'a:truehd' => 'TrueHD', 'a:flac' => 'FLAC', 'a:opus' => 'Opus', 'a:mp3' => 'MP3', 'a:pcm' => 'PCM',
    's:webdl' => 'WEB-DL', 's:webrip' => 'WEBRip', 's:bluray' => 'BluRay', 's:remux' => 'REMUX', 's:hdtv' => 'HDTV', 's:dvd' => 'DVD', 's:cam' => 'CAM/TS',
    'l:multi' => 'MULTi',
];

const FACTS_WORDS = ['l:lektor_pl', 'l:dub_pl', 'l:sub_pl', 'l:audio_pl', 'l:audio_en', 'l:sub_en', 'l:fr', 'l:de', 'l:es', 'l:it', 'l:ru', 'l:ja', 'l:ko', 'l:zh', 'l:hi',
    't:movie', 't:series', 't:game', 't:music', 't:software', 't:book', 't:audiobook', 't:adult'];

const FACTS_KINDS = ['t:movie' => 1, 't:series' => 2, 't:game' => 3, 't:music' => 4, 't:software' => 5, 't:book' => 6, 't:audiobook' => 7, 't:adult' => 8];

const FACTS_ALIASES = [
    'q:2160p' => '4k uhd 2160 ultra hd', 'q:1440p' => '2k qhd 1440', 'q:1080p' => 'full hd fhd 1080 1080i', 'q:720p' => 'hd 720', 'q:sd' => 'sd 480p 576p',
    'v:h264' => 'h264 h.264 x264 avc', 'v:h265' => 'h265 h.265 x265 hevc', 'v:xvid' => 'xvid divx', 'v:mpeg2' => 'mpeg2 mpeg-2', 'v:vc1' => 'vc1 vc-1',
    'h:hdr10' => 'hdr hdr10', 'h:hdr10p' => 'hdr10+ hdr10plus', 'h:dv' => 'dv dovi dolby vision', 'h:hdr' => 'hdr',
    'a:ac3' => 'ac3 ac-3 dd dolby digital', 'a:eac3' => 'eac3 e-ac-3 ddp dd+ dolby digital plus', 'a:dtshdma' => 'dts-hd ma dtshd master audio',
    'a:truehd' => 'truehd true hd', 'a:pcm' => 'pcm lpcm', 'a:atmos' => 'atmos dolby atmos', 'a:dts' => 'dts', 'a:aac' => 'aac',
    'a:flac' => 'flac lossless bezstratny', 'a:opus' => 'opus', 'a:mp3' => 'mp3', 'h:hlg' => 'hlg', 'v:av1' => 'av1', 'v:vp9' => 'vp9',
    's:webdl' => 'web-dl webdl web', 's:webrip' => 'webrip web-rip', 's:bluray' => 'bluray blu-ray bdrip brrip bd', 's:hdtv' => 'hdtv tvrip pdtv',
    's:dvd' => 'dvd dvdrip dvd5 dvd9', 's:cam' => 'cam ts telesync hdcam telecine', 's:remux' => 'remux bdremux',
    'l:multi' => 'multi dual audio wielojęzyczny', 'l:lektor_pl' => 'lektor polski pl voice-over voiceover', 'l:dub_pl' => 'dubbing dub polski pl pldub',
    'l:sub_pl' => 'napisy polskie pl subtitles plsub plsubs', 'l:audio_pl' => 'polski pl audio', 'l:audio_en' => 'english eng angielski audio',
    'l:sub_en' => 'napisy angielskie en english subtitles engsub',
    'v:10bit' => '10bit 10-bit hi10 hi10p', 'l:fr' => 'french francuski vostfr truefrench', 'l:de' => 'german niemiecki deutsch',
    'l:es' => 'spanish hiszpański castellano latino', 'l:it' => 'italian włoski ita', 'l:ru' => 'russian rosyjski rus',
    'l:ja' => 'japanese japoński jpn', 'l:ko' => 'korean koreański kor', 'l:zh' => 'chinese chiński mandarin chs cht', 'l:hi' => 'hindi',
];

function factsTagLabel(string $id, array $genres = []): string
{
    if (isset(FACTS_LABELS[$id])) return FACTS_LABELS[$id];
    if (in_array($id, FACTS_WORDS, true)) return __('facts.tag.' . str_replace(':', '_', $id));
    if (str_starts_with($id, 'g:')) return (string)($genres[substr($id, 2)] ?? ($id === 'g:anime' ? 'Anime' : substr($id, 2)));
    return $id;
}

function factsTagValid(string $id): bool
{
    if (isset(FACTS_LABELS[$id]) || in_array($id, FACTS_WORDS, true)) return true;
    if (preg_match('/^x:[a-z0-9-]{1,64}$/', $id)) return true;
    return preg_match('/^g:[a-z0-9-]{2,40}$/', $id) === 1;
}

function factsNameChips(string $name): ?array
{
    $f = factsFromName($name);
    if (!$f['tags']) return null;
    $tags = array_map(fn($id) => ['id' => $id, 'g' => substr($id, 0, 1), 'l' => factsTagLabel($id)], $f['tags']);
    return array_filter(['tags' => $tags, 'year' => $f['year'] !== null ? (string)$f['year'] : null, 'from' => 'name', 'max' => factsChipsMax($GLOBALS['cfg'] ?? [])],
                        fn($v) => $v !== null);
}

function factsChipsMax(array $cfg): int
{
    return max(1, min(20, (int)($cfg['facts_chips_max'] ?? 6) ?: 6));
}

function factsChipsOn(array $cfg, string $place): bool
{
    return (['search' => $cfg['facts_chips_search'] ?? '1', 'info' => $cfg['facts_chips_info'] ?? '1', 'panel' => $cfg['facts_chips_panel'] ?? '1',
             'lists' => $cfg['facts_chips_lists'] ?? '1'][$place] ?? '1') === '1';
}

function factsRowChips(?array $desc, string $name, array $cfg, string $place = ''): ?array
{
    if (!factsChipsOn($cfg, $place)) return null;
    $read = factsMode($cfg) === 'desc_name' && $name !== '' ? factsNameChips($name) : null;
    if ($desc === null || $read === null) return $desc ?? $read;
    $tags = $desc['tags'] ?? [];
    if (in_array('t:adult', array_column($read['tags'], 'id'), true)) $tags = array_filter($tags, fn($t) => $t['id'] !== 't:movie');
    $told = array_column($tags, 'g', 'g');
    $tags = array_merge($tags, array_filter($read['tags'], fn($t) => !isset($told[$t['g']])));
    $order = array_flip(FACTS_GROUPS);
    usort($tags, fn($a, $b) => ($order[$a['g']] ?? 99) <=> ($order[$b['g']] ?? 99));
    return ['tags' => $tags] + $desc + array_intersect_key($read, ['year' => true]);
}

function factsRefresh(PDO $db, string $hash): void
{
    $hash = strtolower($hash);
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return;
    try {
        if (factsMode($GLOBALS['cfg'] ?? []) === 'desc_name') {
            $st = $db->prepare("SELECT name FROM index_catalog WHERE info_hash = ? UNION ALL SELECT name FROM whitelist WHERE info_hash = ? AND banned = 0 LIMIT 1");
            $st->execute([$hash, $hash]);
            $name = $st->fetchColumn();
            if ($name !== false) factsNameStore($db, [['info_hash' => $hash, 'name' => (string)$name]]);
        }
        $st = $db->prepare("SELECT id FROM whitelist WHERE info_hash = ? AND description IS NOT NULL AND description <> '' LIMIT 1");
        $st->execute([$hash]);
        if (($id = $st->fetchColumn()) !== false) { factsTouch($db, 'wl', (string)$id); return; }
        $st = $db->prepare("SELECT id FROM hash_content WHERE info_hash = ? AND description IS NOT NULL AND description <> '' LIMIT 1");
        $st->execute([$hash]);
        if (($id = $st->fetchColumn()) !== false) factsTouch($db, 'idx', (string)$id);
    } catch (\Throwable $e) {
        error_log('[facts] refresh ' . $hash . ': ' . $e->getMessage());
    }
}

function factsCounts(PDO $db, array $cfg): array
{
    $n = [];
    $genres = [];
    if (schemaReady($db)) {
        $rows = $db->query("SELECT info_hash, tags, genres FROM desc_facts")->fetchAll(PDO::FETCH_ASSOC);
        $pub = $rows ? factsPublished($db, array_map(fn($r) => strtolower((string)$r['info_hash']), $rows), true) : [];
        foreach ($rows as $r) {
            if (!isset($pub[strtolower((string)$r['info_hash'])])) continue;
            $labels = [];
            foreach (explode('|', (string)$r['genres']) as $pair) {
                if (!str_contains($pair, '=')) continue;
                [$k, $v] = explode('=', $pair, 2);
                $labels[$k] = $v;
            }
            foreach (array_filter(explode(',', trim((string)$r['tags'], ','))) as $id) {
                if (!factsTagValid($id)) continue;
                $n[$id] = ($n[$id] ?? 0) + 1;
                if (str_starts_with($id, 'g:')) $genres[substr($id, 2)] = $labels[substr($id, 2)] ?? substr($id, 2);
            }
        }
    }
    if (factsMode($cfg) === 'desc_name' && schemaReady($db)) {
        $kinds = array_flip(FACTS_KINDS);
        $sizes = array_flip(FACTS_NAME_RES);
        foreach ($db->query("SELECT nf_kind, nf_res, nf_bits, COUNT(*) FROM name_facts GROUP BY nf_kind, nf_res, nf_bits") as $r) {
            [$kind, $res, $bits, $c] = array_map('intval', array_values($r));
            $ids = array_filter([$kinds[$kind] ?? '', $sizes[$res] ?? '']);
            foreach (FACTS_NAME_BITS as $i => $id) if ($bits >> $i & 1) $ids[] = $id;
            foreach ($ids as $id) $n[$id] = ($n[$id] ?? 0) + $c;
        }
        if (!empty($n['g:anime']) && !isset($genres['anime'])) $genres['anime'] = 'Anime';
    }
    arsort($n);
    return ['at' => time(), 'n' => $n, 'g' => $genres];
}

function factsCountsTick(PDO $db, array $cfg): void
{
    $c = factsCounts($db, $cfg);
    $db->prepare("REPLACE INTO settings (`key`, `value`) VALUES ('facts_counts', ?)")->execute([json_encode($c, JSON_UNESCAPED_UNICODE)]);
}

function factsStore(PDO $db, string $hash, string $src, string $text, string $title): array
{
    $f = factsFromDescription($text, $title);
    if (($blocked = tagsBlocked($db, [$hash])[strtolower($hash)] ?? [])) $f['tags'] = array_values(array_diff($f['tags'], $blocked));
    $genres = implode('|', array_map(fn($k, $v) => $k . '=' . str_replace(['|', '='], ' ', $v), array_keys($f['genres']), $f['genres']));
    $st = $db->prepare("INSERT INTO desc_facts (info_hash, src, ver, text_sha, res, vbitrate, year_from, year_to, seasons, episodes, duration_min, imdb, filmweb, pics, tags, genres,
                                                vbitrate_max, vmode, obitrate, obitrate_max, omode, abitrate, abitrate_max, amode, acodec, achannels, updated_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                        ON DUPLICATE KEY UPDATE src = VALUES(src), ver = VALUES(ver), text_sha = VALUES(text_sha), res = VALUES(res), vbitrate = VALUES(vbitrate),
                            vbitrate_max = VALUES(vbitrate_max), vmode = VALUES(vmode), obitrate = VALUES(obitrate), obitrate_max = VALUES(obitrate_max),
                            omode = VALUES(omode), abitrate = VALUES(abitrate), abitrate_max = VALUES(abitrate_max), amode = VALUES(amode),
                            acodec = VALUES(acodec), achannels = VALUES(achannels),
                            year_from = VALUES(year_from), year_to = VALUES(year_to), seasons = VALUES(seasons), episodes = VALUES(episodes),
                            duration_min = VALUES(duration_min), imdb = VALUES(imdb), filmweb = VALUES(filmweb), pics = VALUES(pics), tags = VALUES(tags),
                            genres = VALUES(genres), updated_at = VALUES(updated_at)");
    $st->execute([$hash, $src, FACTS_VERSION, sha1($text), $f['res'], $f['vbitrate'], $f['year_from'], $f['year_to'], $f['seasons'], $f['episodes'],
                  $f['duration_min'], $f['imdb'], $f['filmweb'], $f['pics'], $f['tags'] ? ',' . implode(',', $f['tags']) . ',' : '', mb_substr($genres, 0, 400),
                  $f['vbitrate_max'], $f['vmode'], $f['obitrate'], $f['obitrate_max'], $f['omode'], $f['abitrate'], $f['abitrate_max'], $f['amode'],
                  $f['acodec'] !== null ? mb_substr($f['acodec'], 0, 24) : null, $f['achannels']]);
    thumbsFromText($db, $hash, $text);
    return $f;
}

function factsTouch(PDO $db, string $src, string $key): bool
{
    if (!in_array($src, ['wl', 'idx'], true) || !schemaReady($db)) return false;
    try {
        $sql = $src === 'wl' ? "SELECT info_hash, name, description FROM whitelist WHERE id = ?"
                             : "SELECT c.info_hash, i.name, c.description FROM hash_content c LEFT JOIN index_hashes i ON i.info_hash = c.info_hash WHERE c.id = ?";
        $st = $db->prepare($sql);
        $st->execute([(int)$key]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return false;
        $hash = strtolower((string)$r['info_hash']);
        if (trim((string)$r['description']) === '') $db->prepare("DELETE FROM desc_facts WHERE info_hash = ? AND src = ?")->execute([$hash, $src]);
        else factsStore($db, $hash, $src, (string)$r['description'], (string)($r['name'] ?? ''));
        return true;
    } catch (\Throwable $e) {
        if ($e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true)) throw $e;
        error_log('[facts] ' . $src . ' ' . $key . ': ' . $e->getMessage());
        return false;
    }
}

const FACTS_UNREAD = [
    'wl' => "FROM whitelist w LEFT JOIN desc_facts f ON f.info_hash = w.info_hash
              WHERE w.description IS NOT NULL AND w.description <> '' AND (f.info_hash IS NULL OR f.ver <> ? OR f.text_sha <> CONVERT(SHA1(w.description) USING ascii))",
    'idx' => "FROM hash_content c LEFT JOIN desc_facts f ON f.info_hash = c.info_hash
               WHERE c.description IS NOT NULL AND c.description <> '' AND (f.info_hash IS NULL OR f.ver <> ? OR f.text_sha <> CONVERT(SHA1(c.description) USING ascii))
                 AND NOT EXISTS (SELECT 1 FROM whitelist w WHERE w.info_hash = c.info_hash AND w.description IS NOT NULL AND w.description <> '')",
];

function factsUnread(PDO $db): int
{
    $n = 0;
    foreach (FACTS_UNREAD as $sql) {
        $st = $db->prepare("SELECT COUNT(*) " . $sql);
        $st->execute([FACTS_VERSION]);
        $n += (int)$st->fetchColumn();
    }
    return $n;
}

function factsTick(PDO $db, int $limit = FACTS_TICK_BATCH): int
{
    if (!schemaReady($db)) return 0;
    $n = 0;
    foreach (['wl' => 'w.id', 'idx' => 'c.id'] as $src => $id) {
        $st = $db->prepare("SELECT $id " . FACTS_UNREAD[$src] . " ORDER BY $id LIMIT " . (int)$limit);
        $st->execute([FACTS_VERSION]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $key) if (factsTouch($db, $src, (string)$key)) $n++;
    }
    $db->exec("DELETE f FROM desc_facts f LEFT JOIN whitelist w ON w.info_hash = f.info_hash AND w.description IS NOT NULL AND w.description <> ''
                LEFT JOIN hash_content c ON c.info_hash = f.info_hash AND c.description IS NOT NULL AND c.description <> ''
                WHERE w.id IS NULL AND c.id IS NULL");
    return $n;
}

function factsPublished(PDO $db, array $hashes, bool $signedIn): array
{
    $hashes = array_values(array_unique(array_filter(array_map('strtolower', array_map('strval', $hashes)), fn($h) => preg_match('/^[0-9a-f]{40}$/', $h) === 1)));
    if (!$hashes) return [];
    $out = [];
    foreach (array_chunk($hashes, 1000) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT info_hash FROM whitelist WHERE info_hash IN ($in) AND banned = 0 AND content_status = 'approved' AND description IS NOT NULL AND description <> ''");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $h) $out[strtolower((string)$h)] = true;
        $st = $db->prepare("SELECT c.info_hash FROM hash_content c LEFT JOIN banned_hashes b ON b.info_hash = c.info_hash
                             WHERE c.info_hash IN ($in) AND c.content_status = 'approved' AND c.description IS NOT NULL AND c.description <> '' AND b.info_hash IS NULL");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $h) $out[strtolower((string)$h)] = true;
        if (!$signedIn) {
            try {
                $st = $db->prepare("SELECT info_hash FROM forum_descs WHERE info_hash IN ($in) AND audience = 'members'");
                $st->execute($chunk);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $h) unset($out[strtolower((string)$h)]);
            } catch (\Throwable $e) {
                error_log('[facts] the forum audience was not read: ' . $e->getMessage());
            }
        }
    }
    return $out;
}

function factsChipsFor(PDO $db, array $hashes, bool $signedIn = true): array
{
    if (!schemaReady($db)) return [];
    $pub = factsPublished($db, $hashes, $signedIn);
    if (!$pub) return [];
    $list = array_keys($pub);
    $in = implode(',', array_fill(0, count($list), '?'));
    $st = $db->prepare("SELECT * FROM desc_facts WHERE info_hash IN ($in)");
    $st->execute($list);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[strtolower((string)$r['info_hash'])] = factsChips($r);
    return $out;
}

function factsChips(array $r): array
{
    $genres = [];
    foreach (explode('|', (string)($r['genres'] ?? '')) as $pair) {
        if (!str_contains($pair, '=')) continue;
        [$k, $v] = explode('=', $pair, 2);
        $genres[$k] = $v;
    }
    $tags = [];
    foreach (array_filter(explode(',', trim((string)($r['tags'] ?? ''), ','))) as $id) {
        if (!factsTagValid($id)) continue;
        $tags[] = ['id' => $id, 'g' => substr($id, 0, 1), 'l' => factsTagLabel($id, $genres)];
    }
    $year = null;
    if ($r['year_from'] !== null) {
        $from = (int)$r['year_from'];
        $to = (int)$r['year_to'];
        $year = $to === FACTS_ONGOING ? $from . '–' : ($to > $from ? $from . '–' . $to : (string)$from);
    }
    $cfg = $GLOBALS['cfg'] ?? [];
    $int = static fn($v) => $v !== null && $v !== '' ? (int)$v : null;
    $rates = [];
    if (($cfg['facts_chips_rates'] ?? '1') === '1') {
        foreach (['o' => ['obitrate', 'obitrate_max', 'omode'], 'v' => ['vbitrate', 'vbitrate_max', 'vmode'], 'a' => ['abitrate', 'abitrate_max', 'amode']] as $k => [$avg, $max, $mode]) {
            $one = array_filter(['r' => $int($r[$avg] ?? null), 'x' => $int($r[$max] ?? null), 'm' => ($r[$mode] ?? null) ?: null], fn($v) => $v !== null);
            if ($k === 'a') $one += array_filter(['c' => ($r['acodec'] ?? null) ?: null, 'ch' => ($r['achannels'] ?? null) ?: null], fn($v) => $v !== null);
            if (isset($one['r']) || isset($one['x'])) $rates[$k] = $one;
        }
    }
    $ratings = ($cfg['facts_chips_ratings'] ?? '1') === '1';
    return array_filter([
        'tags' => $tags,
        'year' => $year,
        'rates' => $rates,
        'seasons' => $r['seasons'] !== null ? (int)$r['seasons'] : null,
        'episodes' => $r['episodes'] !== null ? (int)$r['episodes'] : null,
        'duration' => $r['duration_min'] !== null ? (int)$r['duration_min'] : null,
        'imdb' => $ratings && $r['imdb'] !== null ? (float)$r['imdb'] : null,
        'filmweb' => $ratings && $r['filmweb'] !== null ? (float)$r['filmweb'] : null,
        'max' => factsChipsMax($cfg),
    ], fn($v) => $v !== null && $v !== []);
}

function factsCatalog(array $cfg = [], ?PDO $db = null): array
{
    $counts = json_decode((string)($cfg['facts_counts'] ?? ''), true);
    $n = ($cfg['facts_filter_counts'] ?? '1') === '1' && is_array($counts['n'] ?? null) ? $counts['n'] : null;
    $out = [];
    foreach (array_merge(array_keys(FACTS_LABELS), FACTS_WORDS) as $id) {
        if (str_starts_with($id, 't:')) continue;
        $c = ['id' => $id, 'g' => substr($id, 0, 1), 'l' => factsTagLabel($id), 'a' => FACTS_ALIASES[$id] ?? ''];
        if ($n !== null) $c['n'] = (int)($n[$id] ?? 0);
        $out[] = $c;
    }
    foreach (is_array($counts['g'] ?? null) ? $counts['g'] : [] as $slug => $label) {
        if (!preg_match('/^[a-z0-9-]{2,40}$/', (string)$slug)) continue;
        $c = ['id' => 'g:' . $slug, 'g' => 'g', 'l' => mb_substr((string)$label, 0, 40), 'a' => ''];
        if ($n !== null) $c['n'] = (int)($n['g:' . $slug] ?? 0);
        $out[] = $c;
    }
    $order = array_flip(FACTS_GROUPS);
    usort($out, fn($a, $b) => [$order[$a['g']] ?? 99, -($a['n'] ?? 0)] <=> [$order[$b['g']] ?? 99, -($b['n'] ?? 0)]);
    if ($db !== null && tagsEnabled($cfg)) {
        foreach (tagsCatalog($db) as $c) {
            if ($n === null) unset($c['n']);
            $out[] = $c;
        }
    }
    return $out;
}

function factsListAttach(PDO $db, array $cfg, array $rows): array
{
    $chipsOn = factsChipsOn($cfg, 'lists');
    $thumbsOn = thumbsOn($cfg, 'lists');
    $repOn = repChipOn($cfg);
    if (!$rows || (!$chipsOn && !$thumbsOn && !$repOn)) return $rows;
    $hashes = [];
    foreach ($rows as $r) {
        if (!empty($r['info_hash'])) $hashes[] = strtolower((string)$r['info_hash']);
    }
    if (!$hashes) return $rows;
    $canContent = userCan($db, $cfg, 'content.view') && ($cfg['wl_allow_description'] ?? '0') === '1';
    $signedIn = richtextViewerSignedIn($db);
    $desc = $chipsOn && $canContent ? factsChipsFor($db, $hashes, $signedIn) : [];
    $me = usersEnabled($cfg) ? currentUser($db) : null;
    $extra = $chipsOn ? tagsForHashes($db, $hashes, $me ? (int)$me['id'] : null, $me !== null && userCan($db, $cfg, 'tags.moderate')) : [];
    $thumbs = $thumbsOn && $canContent ? thumbsFor($db, $cfg, $hashes, $signedIn) : [];
    $reps = $repOn ? repChipsFor($db, $cfg, $hashes) : [];
    foreach ($rows as &$r) {
        $h = strtolower((string)($r['info_hash'] ?? ''));
        if ($h === '') continue;
        if (isset($thumbs[$h])) $r['thumb'] = $thumbs[$h];
        if (isset($reps[$h])) $r['rep'] = $reps[$h];
        if (!$chipsOn) continue;
        $chips = factsRowChips($desc[$h] ?? null, (string)($r['name'] ?? ''), $cfg, 'lists');
        $chips = tagsMergeChips($chips, $extra[$h] ?? null, $cfg);
        if ($chips !== null) $r['facts'] = $chips;
    }
    unset($r);
    return $rows;
}
