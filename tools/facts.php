<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require_once $root . '/includes/bootstrap.php';
siteLoad();

[, $opts] = cliArguments($argv, ['--all', '--names'], 0, 'usage: php tools/facts.php [--all] [--names]');
$all = isset($opts['all']);

$db = getDb();
$cfg = getSettings($db);
ensureSchema($db, $cfg);
$cfg = getSettings($db, true);
$GLOBALS['cfg'] = $cfg;
langInit([], 'en');
if ($all && schemaReady($db)) $db->exec("UPDATE desc_facts SET ver = 0");
$total = 0;
$left = schemaReady($db) ? factsUnread($db) : 0;
while ($left > 0) {
    $n = factsTick($db, 200);
    $total += $n;
    echo "read $n descriptions\n";
    $was = $left;
    $left = factsUnread($db);
    if ($left >= $was) break;
}
echo "done: $total descriptions read, " . (int)$db->query("SELECT COUNT(*) FROM desc_facts")->fetchColumn() . " with facts\n";
if ($left > 0) echo "$left could not be read; the reason is in the PHP error log ([facts])\n";
factsCountsTick($db, $cfg);

if (isset($opts['names'])) {
    if (factsMode($cfg) !== 'desc_name') { echo "names: the setting reads descriptions only — nothing to do\n"; exit(0); }
    if ($all) {
        $db->exec("REPLACE INTO settings (`key`, `value`) VALUES ('name_facts_cursor', '')");
        $cfg['name_facts_cursor'] = '';
    }
    $names = 0;
    do {
        $r = factsNameTick($db, $cfg, 60.0);
        $names += $r['read'];
        $cfg = getSettings($db, true);
        echo "names with facts so far: $names\n";
    } while (!$r['done']);
    echo "names done: " . (int)$db->query("SELECT COUNT(*) FROM name_facts")->fetchColumn() . " rows\n";
    factsCountsTick($db, getSettings($db, true));
}
