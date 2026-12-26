<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require_once $root . '/includes/bootstrap.php';
siteLoad();
$usage = 'usage: php tools/index_compact.php status|start|stop|run';
[$args] = cliArguments($argv, [], 1, $usage);
$cmd = $args[0] ?? 'status';
$db = getDb();
$gb = static fn(?int $n): string => $n === null ? 'unknown' : sprintf('%.1f GB', $n / 1073741824);
$line = static function (array $c): void {
    echo date('H:i:s'), ' ', $c['phase'] !== '' ? $c['phase'] : 'end', ' copied=', $c['copied'], ' cursor=', $c['cursor'], '/', $c['top'], $c['phase'] === 'check' ? ' checked=' . $c['checked'] . ' fixed=' . $c['fixed'] : '',
        $c['error'] !== null ? ' error=' . $c['error'] : '', "\n";
};
$status = static function () use ($db, $gb): array {
    $s = indexCompactStatus($db);
    echo 'index_files:  ', $gb($s['files']['bytes']), ', ', $s['files']['rows'], ' rows, ', $s['files']['compressed'] ? 'compressed' : 'not compressed', "\n";
    echo 'index_hashes: ', $gb($s['hashes']['bytes']), ', ', $s['hashes']['rows'], ' rows', $s['names'] !== '' ? ', name index ' . $s['names'] : '', "\n";
    echo 'free:         ', $gb($s['free']), ' of ', $gb($s['total']), ', a run needs ', $gb($s['need']), "\n";
    echo 'run:          ', $s['run']['active'] ? $s['run']['phase'] . ($s['run']['percent'] !== null ? ' ' . $s['run']['percent'] . '%' : '') : 'none',
        $s['run']['error'] !== null ? ', last error: ' . $s['run']['error'] . ($s['run']['detail'] !== null ? ' ' . $s['run']['detail'] : '') : '',
        $s['why'] !== null ? ', cannot start: ' . $s['why'] : '', "\n";
    return $s;
};
if ($cmd === 'status') { $status(); exit(0); }
if ($cmd === 'start' || $cmd === 'stop') {
    $r = $cmd === 'start' ? indexCompactStart($db) : indexCompactStop($db);
    echo $r['ok'] ? "ok\n" : 'refused: ' . $r['error'] . "\n";
    exit($r['ok'] ? 0 : 1);
}
if ($cmd !== 'run') { fwrite(STDERR, $usage . "\n"); exit(2); }
if (!indexCompactActive()) {
    $r = indexCompactStart($db);
    if (!$r['ok']) { echo 'refused: ', $r['error'], "\n"; exit(1); }
}
do {
    $c = indexCompactStep($db, ['seconds' => 30]);
    $line($c);
    if ($c['busy'] || $c['error'] === 'lock') sleep(5);
} while (indexCompactActive());
$status();
exit(indexCompactState()['error'] === null ? 0 : 1);
