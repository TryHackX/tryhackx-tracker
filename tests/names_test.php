<?php
require_once __DIR__ . '/_lib.php';
langInit([], 'en');

$read = static function (string $name): array {
    $f = factsFromName($name);
    $one = static fn(string $group): string => (string)(array_values(array_map(fn($t) => substr($t, 2), array_filter($f['tags'], fn($t) => str_starts_with($t, $group . ':'))))[0] ?? '-');
    return [(string)($f['year'] ?? '-'), $one('q'), $one('s'), $one('t')];
};
$wrong = [];
$names = 0;
foreach (file(__DIR__ . '/names.txt', FILE_IGNORE_NEW_LINES) as $line) {
    if ($line === '' || $line[0] === '#') continue;
    $names++;
    [$name, $year, $res, $source, $kind] = array_map('trim', explode(' | ', $line));
    $got = $read($name);
    if ($got !== [$year, $res, $source, $kind]) $wrong[] = $name . "\n        is " . implode(' ', $got) . ', should be ' . implode(' ', [$year, $res, $source, $kind]);
}
check("$names names are read as a person would read them", $names > 180 && $wrong === [], count($wrong) . " wrong:\n    " . implode("\n    ", $wrong));

$works = [
    ['The.Matrix.1999.1080p.BluRay.x264-GROUP', 'Matrix (1999) [2160p] [4K] [BluRay] [5.1] [YTS.MX]', 'Matrix 1999 PL 720p BRRip XviD AC3-MORS', 'The Matrix 1999 REMASTERED 1080p BluRay HEVC', '[ www.site.com ] The.Matrix.1999.MULTi.VFF.1080p.WEB-DL'],
    ['Matrix.PL.1080p.WEB-DL'],
    ['The.Matrix.Reloaded.2003.1080p.BluRay.x264'],
    ['Blade.Runner.2049.2017.2160p.UHD.BluRay.x265', 'Blade Runner 2049 (2017) Hindi Dubbed 720p'],
    ['2012.2009.1080p.BluRay.x264', '2012 (2009) DVDRip XviD'],
    ['The.French.Dispatch.2021.1080p.WEB-DL', 'The French Dispatch (2021) FRENCH 720p WEBRip'],
    ["Don't Look Up (2021) 1080p WEBRip", 'Dont.Look.Up.2021.2160p.NF.WEB-DL'],
    ['Pokémon Detective Pikachu 2019 1080p', 'Pokemon.Detective.Pikachu.2019.720p.BluRay'],
    ['Tom & Jerry 2021 1080p', 'Tom.and.Jerry.2021.WEB-DL.XviD'],
    ["Alien.1979.Director's.Cut.2160p", 'Alien 1979 Directors Cut 1080p', 'Alien (1979) DVDRip'],
    ['流浪地球2 The Wandering Earth II 2023 1080p WEB-DL', 'The.Wandering.Earth.II.2023.2160p.WEB-DL'],
    ['Game.of.Thrones.S01E02.1080p.BluRay.x264', 'Game of Thrones 1x02 PL HDTV XviD'],
    ['Game.of.Thrones.S01E03.1080p.BluRay.x264'],
    ['Game.of.Thrones.S01.1080p.BluRay.x265-RARBG', 'Game of Thrones - Season 1 - Complete [1080p]', 'Game of Thrones Sezon 1 Lektor PL 1080p'],
    ['The.Office.US.S05E01E02.720p', 'The Office (US) S05E01-E02 1080p'],
    ['[SubsPlease] Sousou no Frieren - 05 (1080p) [ABCD1234].mkv', '[Erai-raws] Sousou no Frieren - 05v2 [1080p][HEVC].mkv'],
    ['[SubsPlease] Sousou no Frieren - 06 (1080p) [ABCD1235].mkv'],
    ['Formula.1.2024.R05.Miami.Grand.Prix.Race.1080p', 'Formula 1 2024 R05 Miami Grand Prix Race 720p'],
    ['Formula.1.2024.R06.Monaco.Grand.Prix.Race.1080p'],
    ['Pink Floyd - The Dark Side of the Moon (1973) [FLAC 24-192]', 'Pink Floyd - The Dark Side Of The Moon 1973 MP3 320kbps'],
    ['Dune.2021.1080p.WEB-DL.x264'],
    ['Dune (2021) FLAC 24bit soundtrack'],
];
$known = $wrong = [];
foreach ($works as $i => $titles) {
    foreach ($titles as $name) {
        $f = factsFromName($name);
        $of = [factsTitleKey($name, $f['year'], factsNameCodes($f['tags'])[0]), $f['year']];
        $known[json_encode($of)][$i] = $name;
        if ($of !== ($first[$i] ??= $of) || $of[0] < 1) $wrong[] = $name . ' is "' . implode('" "', factsNameTitle($name, $f['year'])) . '"';
    }
}
foreach ($known as $names) if (count($names) > 1) $wrong[] = 'one title for ' . implode(' and ', $names);
check('the releases of one film, episode, race or album have one title, and two works have two', $wrong === [], implode("\n    ", $wrong));

$slow = 0.0;
foreach (['ABC-123' . str_repeat('UC', 400) . '!', 'ABC-123' . str_repeat(' C UC', 200) . '!', str_repeat('[', 300) . 'ABC-123', str_repeat('【a】', 200) . '!', str_repeat('2020 x ', 300), str_repeat('1920x', 400), str_repeat('- 12 ', 300)] as $name) {
    $best = 1.0;
    for ($i = 0; $i < 3; $i++) {
        $t0 = microtime(true);
        factsNameTitle($name, factsFromName($name)['year']);
        $best = min($best, microtime(true) - $t0);
    }
    $slow = max($slow, $best);
}
check('no name takes longer than five milliseconds', $slow < 0.005, round($slow * 1000, 2) . ' ms');

$kind = static fn(string $text): string => implode(' ', array_filter(factsFromDescription($text)['tags'], fn($t) => str_starts_with($t, 't:')));
$says = ["Typ: Gra\nRok wydania: 2015" => 't:game', "Rodzaj: Audiobook\nCzas trwania: 9 h 20 min" => 't:audiobook', "Type: Software\nYear: 2024" => 't:software', "Typ: E-book\nRok wydania: 2019" => 't:book',
         "Rodzaj: Komiks" => 't:book', "Typ: Album\nRok wydania: 1991\nCzas trwania: 54:47" => 't:music', "Rodzaj: Program TV\nCzas trwania: 45 min" => '',
         "Rok wydania: 1991\nCzas trwania: 62:40\nGatunek: Thrash metal" => '', "Autor: Lem\nRok wydania: 1961" => '', "Bardzo dobry film, polecam" => '',
         "Typ: Film dokumentalny\nRok produkcji: 2001" => 't:movie', "Rodzaj: Dramat\nTyp: Film" => 't:movie', "Rodzaj: Dramat\nSezony: 1-3" => 't:series', "Serial: TV Series" => 't:series', "Serial: nie" => '',
         "Video\nFormat: AVC\nWidth: 1 280 pixels\nHeight: 720 pixels" => 't:movie', "Typ: Serial\nSezon: 3" => 't:series', "Epizody: 12" => 't:series', "Typ: Gra\nEpizody: 5" => 't:game'];
$bad = [];
foreach ($says as $text => $want) if ($kind($text) !== $want) $bad[] = str_replace("\n", ', ', $text) . ' is ' . ($kind($text) ?: 'nothing') . ', should be ' . ($want ?: 'nothing');
check('a description of a game, a book, an album or a program is not a film', $bad === [], implode('; ', $bad));
$num = static fn(string $text, string $what) => factsFromDescription($text)[$what];
check('"45:30" is minutes, "02:15" is hours, and seconds after them settle it', array_map(fn($v) => $num('Czas trwania: ' . $v, 'duration_min'), ['45:30', '02:15', '1:54:30', '54:47', '12:05:00', '1:54', '0:52'])
      === [46, 135, 114, 55, 725, 114, 52], json_encode(array_map(fn($v) => $num('Czas trwania: ' . $v, 'duration_min'), ['45:30', '02:15', '1:54:30', '54:47', '12:05:00', '1:54', '0:52'])));
check('"Sezon: 3" is one season, "Sezony: 3" is three', array_map(fn($v) => $num($v, 'seasons'), ['Sezon: 3', 'Season: 12', 'Sezony: 1-3', 'Sezony: 3', 'Seasons: 5', 'Liczba sezonów: 8', 'Sezon: 1-4', 'Sezon: S02']) === [1, 1, 3, 3, 5, 8, 4, 1],
      json_encode(array_map(fn($v) => $num($v, 'seasons'), ['Sezon: 3', 'Season: 12', 'Sezony: 1-3', 'Sezony: 3', 'Seasons: 5', 'Liczba sezonów: 8', 'Sezon: 1-4', 'Sezon: S02'])));
$source = static fn(string $v): string => implode(' ', array_filter(factsFromDescription('Źródło: ' . $v)['tags'], fn($t) => str_starts_with($t, 's:')));
check('the source of a description, however it is spelled', array_map($source, ['WEB Rip', 'WEB-Rip', 'WEBRip', 'WEB.Rip 1080p', 'WEB', 'WEB DL', 'WEB-DL', 'Blu Ray', 'BD Rip', 'BluRay REMUX', 'BR Rip'])
      === ['s:webrip', 's:webrip', 's:webrip', 's:webrip', 's:webdl', 's:webdl', 's:webdl', 's:bluray', 's:bluray', 's:remux', 's:bluray'], json_encode(array_map($source, ['WEB Rip', 'WEB-Rip', 'WEBRip', 'WEB.Rip 1080p', 'WEB', 'WEB DL', 'WEB-DL', 'Blu Ray', 'BD Rip', 'BluRay REMUX', 'BR Rip'])));

$cfgBoth = ['facts_source' => 'desc_name'];
$row = static function (string $text, string $name) use ($cfgBoth): array {
    $f = factsFromDescription($text, $name);
    $chips = factsRowChips(factsChips(['tags' => ',' . implode(',', $f['tags']) . ',', 'genres' => '', 'imdb' => null, 'filmweb' => null, 'duration_min' => null] + $f), $name, $cfgBoth);
    return [implode(' ', array_column($chips['tags'] ?? [], 'id')), $chips['year'] ?? null];
};
$name = 'Film.2020.1080p.BluRay.x264.Lektor.PL-GRP';
check('"very good, get it" takes nothing off the row', $row('Bardzo dobry film, polecam', $name) === ['q:1080p v:h264 s:bluray l:lektor_pl t:movie', '2020'], json_encode($row('Bardzo dobry film, polecam', $name)));
check('… nor does a genre with a year, which are added', $row("Gatunek: Komedia\nRok produkcji: 2019", $name) === ['q:1080p v:h264 s:bluray l:lektor_pl t:movie g:komedia', '2019'], json_encode($row("Gatunek: Komedia\nRok produkcji: 2019", $name)));
$info = "Video\nFormat: HEVC\nWidth: 1 280 pixels\nHeight: 720 pixels";
check('… and where the two differ the description is right: 720p and HEVC, once', $row($info, $name) === ['q:720p v:h265 s:bluray l:lektor_pl t:movie', '2020'], json_encode($row($info, $name)));
check('… a game with a trailer in its description is a game', $row("Typ: Gra\n" . $info, 'Some.Game-RUNE')[0] === 'q:720p v:h265 t:game');
check('… the data of a picture do not take the 18+ mark away', $row($info, 'Some Title XXX 1080p')[0] === 'q:720p v:h265 t:adult', $row($info, 'Some Title XXX 1080p')[0]);
check('… with names not read, only the description speaks', factsRowChips(['tags' => []], $name, ['facts_source' => 'desc']) === ['tags' => []]);
finish();
