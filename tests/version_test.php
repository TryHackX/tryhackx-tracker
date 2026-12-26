<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

check('TRACKER_VERSION looks like a version', (bool)preg_match('/^\d+\.\d+\.\d+$/', TRACKER_VERSION), TRACKER_VERSION);

$changelog = (string)@file_get_contents($root . '/CHANGELOG.md');
preg_match('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $m);
check('the changelog has a newest release heading', !empty($m[1]), substr($changelog, 0, 120));
check('… and it is the version the code reports', ($m[1] ?? '') === TRACKER_VERSION,
    ($m[1] ?? '(none)') . ' vs ' . TRACKER_VERSION);

foreach ([['none', false, false], ['public', false, true], ['panel', true, false], ['both', true, true]] as $case) {
    [$mode, $inPanel, $inPublic] = $case;
    check("version_display=$mode: panel " . ($inPanel ? 'yes' : 'no') . ", public " . ($inPublic ? 'yes' : 'no'),
        versionShown(['version_display' => $mode], true) === $inPanel
        && versionShown(['version_display' => $mode], false) === $inPublic);
}
check('an unknown value falls back to the default rather than to "both"',
    versionShown(['version_display' => 'yes please'], true) === true
    && versionShown(['version_display' => 'yes please'], false) === false);
check('and so does a missing row', versionShown([], true) === true && versionShown([], false) === false);

$footer = (string)@file_get_contents($root . '/templates/footer.php');
check('the footer partial exists and carries the version line', str_contains($footer, 'versionShown($cfg, $footerInPanel)'));
check('… and it is not still duplicated in the layout',
    !preg_match('/footer_brand_enabled/', (string)@file_get_contents($root . '/templates/layout.php')));
check('the public layout includes it', str_contains((string)@file_get_contents($root . '/templates/layout.php'), "include __DIR__ . '/footer.php'"));

$missing = [];
foreach (glob($root . '/templates/admin/*.php') as $f) {
    $src = (string)@file_get_contents($f);
    if (!str_contains($src, '</html>')) continue;
    if (!str_contains($src, "include __DIR__ . '/../footer.php'")) $missing[] = basename($f);
}
check('every panel page includes it too', $missing === [], implode(', ', $missing));

$searchSrc = (string)@file_get_contents($root . '/api/index_search.php');
check('the search endpoint sets its own time limit', str_contains($searchSrc, 'set_time_limit($budget + 10)') && str_contains($searchSrc, "'until'             => microtime(true) + \$budget"));
check('… clamped, because that row is editable from outside the panel',
      array_map(static fn($v) => indexSearchBudget(['search_time_budget' => $v]), ['99999', '1', '', '45']) === [300, 10, 60, 45] && str_contains($searchSrc, '$budget = indexSearchBudget($cfg);'));
check('… and after session_write_close(), so a slow search does not hold the lock while it runs',
    inOrder($searchSrc, 'session_write_close()', 'set_time_limit($budget + 10)'));

check('a new site tells its version in the panel only', (settingsFresh()['version_display'] ?? null) === 'panel');

finish();
