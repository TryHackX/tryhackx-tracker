<?php
require_once __DIR__ . '/../../includes/homeblocks.php';
require_once __DIR__ . '/../../includes/pagecontent.php';
$homeKeys = array_values(array_filter(homeLayoutOrder($cfg), fn($k) => !homeSectionHidden($cfg, $k)));
$homeOwn = array_filter(array_combine($homeKeys, array_map(fn($k) => pageContentActive($db, 'home:' . $k, $cfg), $homeKeys)));
$homeBlocks = homeBlocks($db, $cfg, $baseUrl, array_values(array_diff($homeKeys, array_keys($homeOwn))));
$homePh = $homeOwn ? homePlaceholders($db, $cfg, $baseUrl, implode("\n", array_column($homeOwn, 'body'))) : [];
foreach ($homeKeys as $homeKey) {
    $body = $homeBlocks[$homeKey] ?? '';
    $custom = $homeOwn[$homeKey] ?? null;
    if ($custom) {
        $text = pageContentResolveMarkers((string)$custom['body'], $cfg, $db);
        $body = '<div class="rt rt-home">' . homeTextHtml($text, (string)$custom['format'], richtextVideoCfg($cfg), richtextViewerSignedIn($db), $homePh) . '</div>';
    }
    if (trim(strip_tags($body)) === '' && !str_contains($body, '<img') && !str_contains($body, 'home-stats-widget')) continue;
    if ($homeKey !== 'header') {
        $h = homeHeading($cfg, $homeKey);
        if ($h !== '') echo '<h2>' . sanitize($h) . '</h2>' . "\n";
    }
    echo $body;
}
?>
