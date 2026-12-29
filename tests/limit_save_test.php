<?php
require_once __DIR__ . '/_firewall.php';
$tick = static function () use ($db, $fw): array { $cfg = $fw->settings(); return netlimitTick($db, $cfg, time()); };
$rate = static fn(?string $text): int => preg_match('/\n\s*limit rate over (\d+)\/second/', (string)$text, $m) ? (int)$m[1] : 0;

$cfg = $fw->settings(['net_limit_enabled' => '1', 'net_limit_pps' => '95000', 'net_limit_burst' => '2000', 'net_limit_guard' => '0']);
$r = netlimitApply($cfg, 95000, 2000, 6969);
check('a limit is saved as it was loaded', $r['json']['saved'] === true && $fw->same() && $rate($fw->saved()) === 95000, json_encode($r));
$st = netlimitStatus($cfg, true);
check('… and the helper says the file fits what is loaded', $st['file_matches'] === true && $st['version'] === 3 && preg_match('/^[0-9a-f]{16}$/', (string)$st['cfg']) === 1, json_encode([$st['cfg'], $st['file_matches']]));

$cfg = $fw->settings(['net_limit_trusted' => '192.0.2.7']);
$fw->readOnly(true);
$r = netlimitApply($cfg, 95000, 2000, 6969);
if (!empty($r['json']['saved'])) {
    skip('a folder nobody can write', 'this machine writes into it anyway (root)');
    $fw->readOnly(false);
} else {
    check('addresses reach the firewall although the file cannot be written', $r['ok'] && $fw->set('trusted4') === ['192.0.2.7'] && $r['json']['persist_deferred'] === true, json_encode($r));
    check('… and the file is known to be an old one', netlimitStatus($cfg, true)['file_matches'] === false && !str_contains((string)$fw->saved(), '192.0.2.7'));
    $fw->readOnly(false);
    $done = $tick();
    check('… until the janitor writes it, whole', $done['persisted'] === true && $fw->same() && netlimitStateRead()['persist_deferred'] === false, json_encode($done));

    $fw->readOnly(true);
    $r = netlimitOff($cfg);
    check('the limit goes away, its file cannot', $r['ok'] && $fw->loaded() === null && $fw->saved() !== null && netlimitStateRead()['unpersist_deferred'] === true, json_encode($r));
    $fw->settings(['net_limit_enabled' => '0']);
    $fw->readOnly(false);
    $tick();
    check('… so the janitor deletes it, or the limit would be back after a restart', $fw->saved() === null && netlimitStateRead()['unpersist_deferred'] === false);

    netlimitApply($cfg, 95000, 2000, 6969);
    $fw->readOnly(true);
    netlimitOff($cfg);
    $fw->readOnly(false);
    $cfg = $fw->settings(['net_limit_enabled' => '1']);
    netlimitApply($cfg, 80000, 2000, 6969);
    $tick();
    check('… but never one that belongs to a limit set in the meantime', $rate($fw->saved()) === 80000 && $fw->rate() === 80000);
}

$before = (string)$fw->saved();
$good = (string)file_get_contents($fw->at . '/bin/nft');
file_put_contents($fw->at . '/bin/nft', str_replace('  -c) shift;', "  -c) case \"\$3\" in *.new) echo 'Error: half a file' >&2; exit 1 ;; esac; shift;", $good));
$r = netlimitApply($cfg, 70000, 2000, 6969);
check('a file that does not pass nft is not put in place of a good one', !$r['ok'] && $fw->saved() === $before && glob($fw->at . '/nftd/*.new') === [], json_encode($r));
file_put_contents($fw->at . '/bin/nft', $good);
$r = netlimitPersist($cfg);
check('… and the next save writes what is loaded', $r['ok'] && $fw->same() && $rate($fw->saved()) === 70000, json_encode($r));

exec('bash -c "command -v flock" 2>&1', $has, $none);
if ($none !== 0) {
    skip('two changes in the same second', 'no flock here (Git Bash on Windows)');
} else {
    $runs = $ends = [];
    foreach ([50000, 60000] as $pps) {
        $runs[$pps] = proc_open("bash tools/opentracker/tracker-netlimit.sh set $pps 2000 6969 --trusted=192.0.2.7", [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $ends[$pps]);
    }
    $said = array_map(static fn(array $p): string => stream_get_contents($p[1]), $ends);
    array_map('proc_close', $runs);
    check('two changes in the same second both finish and the file is the later one\'s', count(array_filter($said, static fn(string $s): bool => str_contains($s, '"ok":true'))) === 2
          && in_array($fw->rate(), [50000, 60000], true) && $rate($fw->saved()) === $fw->rate(), json_encode([$said, $fw->rate(), $rate($fw->saved())]));
}

file_put_contents($fw->at . '/root.conf', "# set by root\nmax_pps = 90000\n");
$r = $fw->helper('set 95000 2000 6969');
check('root\'s own bound holds whatever the panel asks', $r['ok'] === false && str_contains($r['error'], '90000') && $fw->rate() < 90000, json_encode($r));
check('… and the panel knows it', $fw->helper('status --brief')['cap'] === 90000 && $fw->helper('set 90000 2000 6969')['ok'] === true);
unlink($fw->at . '/root.conf');

$fw->stand('t_out');
$fw->stand('epps', '50000');
file_put_contents($fw->at . '/nftd/ottrack.nft', "table inet ottrack {\n    chain output {\n        limit rate over 50000/second counter name capped drop\n    }\n}\n");
$fw->readOnly(true);
$r = netlimitEgress($cfg, 60000);
$fw->readOnly(false);
if (!empty($r['json']['persist_deferred'])) {
    $fw->settings(['net_monitor_enabled' => '0', 'net_auto_enabled' => '0']);
    $tick();
    check('a budget the panel could not save is saved by the janitor, with the chart off too', str_contains((string)file_get_contents($fw->at . '/nftd/ottrack.nft'), '60000/second'), (string)file_get_contents($fw->at . '/nftd/ottrack.nft'));
}
$fw->stand('egress_twice');
$r = netlimitEgress($cfg, 40000);
check('a budget loaded twice is not changed by half: the panel says what to do', !$r['ok'] && str_contains((string)$r['error'], 'more than once') && netlimitStatus($cfg, true)['egress']['rules'] === 2, json_encode($r));
finish();
