<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once "$root/includes/settings_catalog.php";
langInit([], 'en');
$docs = [];
foreach (['README.md', 'INSTALL.md', 'worker/README.md', 'tools/opentracker/README.md', 'docs/pitfalls.md'] as $f) $docs[$f] = (string)file_get_contents("$root/$f");
$readme = $docs['README.md'];
$chapter = static fn(string $title): string => preg_match('/^## ' . preg_quote($title, '/') . '$(.*?)(?=^## |\z)/ms', $readme, $m) ? $m[1] : '';
$named = static fn(string $text): array => preg_match_all('/`([a-z0-9_\/.]+)`/', implode("\n", preg_match_all('/^\| (`[^|]*)\|/m', $text, $m) ? $m[1] : []), $n) ? $n[1] : [];

$routes = array_keys(API_ENDPOINTS);
preg_match_all('/CREATE TABLE IF NOT EXISTS `?(\w+)/', implode("\n", trackerSchemaStatements()), $m);
$tables = $m[1];
$rights = array_keys(userPermissionList());
$tools = array_map('basename', array_merge(glob("$root/tools/*.php"), glob("$root/tools/*.sh"), glob("$root/tools/opentracker/*.sh")));
$all = implode("\n", $docs);
$silent = [];
$short = static fn(string $route): string => substr((string)strrchr("/$route", '/'), 1);
$addresses = $named($chapter('API Reference'));
foreach ($routes as $name) if (!str_contains($readme, "`$name`") && !in_array($short($name), $addresses, true)) $silent[] = "address $name";
foreach (['table' => $tables, 'right' => $rights] as $kind => $names) foreach ($names as $name) if (!str_contains($readme, "`$name`")) $silent[] = "$kind $name";
foreach (array_column(settingsCatalogGroups(), 'title') as $title) if (!str_contains($readme, $title)) $silent[] = "settings $title";
foreach ($tools as $name) if (!str_contains($all, $name)) $silent[] = "tool $name";
sort($silent);
if (in_array('--list', $argv, true)) { echo implode("\n", $silent), "\n"; exit; }

$known = (array)file(__DIR__ . '/undocumented.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$new = array_diff($silent, $known);
check('the README describes every address, table, right, group of settings and tool', $new === [], 'not described: ' . implode(', ', $new));
$told = array_diff($known, $silent);
check('… and one that is described now is off the list', $told === [], 'take these off undocumented.txt: ' . implode(', ', $told));

$gone = array_merge(array_diff($addresses, $routes, array_map($short, $routes)), array_diff($named($chapter('Database Schema')), $tables));
preg_match_all('/`(panel(?:\.[a-z_]+)+)`/', $all, $m);
$gone = array_merge($gone, array_diff(array_unique($m[1]), $rights));
check('nothing is described that is not there any more', $gone === [], implode(', ', $gone));

$bad = [];
$defaults = settingsFresh();
foreach ($docs as $doc => $text) {
    preg_match_all('/`([a-z0-9_]+)`[^`\n|]{0,40}?\bdefault (\d[\d ]*)/', $text, $m, PREG_SET_ORDER);
    foreach ($m as [, $key, $value]) if (isset($defaults[$key]) && $defaults[$key] !== str_replace(' ', '', $value)) $bad[] = "$doc: $key is {$defaults[$key]}, not $value";
    preg_match_all('~\]\((?!https?:|mailto:|#)([^)#\s]+)(?:#[^)\s]*)?\)~', $text, $m);
    foreach (array_unique($m[1]) as $to) if (!file_exists(dirname("$root/$doc") . "/$to")) $bad[] = "$doc: the link to $to";
    preg_match_all('~(?<![\w./-])((?:tools|worker|includes|api|tests|templates|assets)/[\w./-]+\.(?:php|sh|py|md|json|js|css|example|service|timer|conf|sql))(?![\w])~', $text, $m);
    foreach (array_unique($m[1]) as $to) if (!file_exists("$root/$to")) $bad[] = "$doc: the file $to";
    preg_match_all('~\]\(#([^)\s]+)\)~', $text, $m);
    preg_match_all('/^#{1,6} (.+)$/m', $text, $heads);
    $places = array_map(static fn(string $h): string => str_replace(' ', '-', trim((string)preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower($h)))), $heads[1]);
    foreach (array_diff(array_unique($m[1]), $places) as $to) $bad[] = "$doc: the chapter #$to";
}
check('defaults, links, files and chapters named in the documents are as they say', $bad === [], implode(', ', $bad));

finish();
