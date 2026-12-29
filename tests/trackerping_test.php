<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/health.php';
$db = getDb();
$cfg = getSettings($db, true);

function standIn(string $how): array {
    $code = '$s = stream_socket_server("udp://127.0.0.1:0", $n, $w, STREAM_SERVER_BIND); echo stream_socket_get_name($s, false), "\n"; $seen = 0; $asked = [];
        while (true) { $d = stream_socket_recvfrom($s, 2048, 0, $from); if ($d === false || $d === "") continue; $a = unpack("N", substr($d, 8, 4))[1]; $id = substr($d, 12, 4); $seen++;
            if ($argv[1] === "silent" || ($argv[1] === "half" && $a === 2) || ($argv[1] === "drops" && $seen === 1)) continue;
            if ($argv[1] === "slow") usleep(120000);
            stream_socket_sendto($s, $a === 0 ? pack("N", 0) . $id . "12345678" : (substr($d, 0, 8) === "12345678" ? pack("N", 2) . $id . pack("NNN", 1, 2, 3) : pack("N", 3) . $id . "bad"), 0, $from); }';
    $p = proc_open([PHP_BINARY, '-r', $code, '--', $how], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return [$p, trim((string)fgets($pipes[1]))];
}
$open = [];
$at = function (string $how) use (&$open): array {
    if (!isset($open[$how])) $open[$how] = standIn($how);
    return trackerPingParse($open[$how][1]);
};
register_shutdown_function(function () use (&$open) { foreach ($open as [$p]) @proc_terminate($p); });

$r = trackerPing(...$at('ok'));
check('a tracker that answers: yes, with the time', $r['ok'] === true && $r['error'] === null && $r['ms'] > 0 && $r['ms'] < 1000, json_encode($r));
$r = trackerPing(...[...$at('slow')]);
check('a slow one is answered for as long as it took', $r['ok'] && $r['ms'] >= 200, json_encode($r));
$r = trackerPing(...$at('drops'));
check('one lost packet is asked again, not reported', $r['ok'] === true, json_encode($r));
$r = trackerPing(...[...$at('half'), 0.8]);
check('a connection without the counts is a miss, and says which half', $r === ['ok' => false, 'ms' => null, 'error' => 'scrape'], json_encode($r));
$silent = $at('silent');
$t = microtime(true);
$r = trackerPing(...[...$silent, 0.8]);
check('silence is a miss, and the question ends in time', $r['error'] === 'connect' && microtime(true) - $t < 3, json_encode($r) . ' ' . (microtime(true) - $t));

check('without a setting it is this machine and the port of the UDP announce address', trackerPingAddress(['announce_url' => 'udp://tracker.example.org:7070/announce']) === ['127.0.0.1', 7070]
      && trackerPingAddress(['announce_url' => 'http://tracker.example.org:8080/announce', 'net_limit_port' => '6970']) === ['127.0.0.1', 6970]);
check('the setting takes a name, IPv4 and IPv6 with a port, and nothing else', trackerPingAddress(['tracker_ping_address' => '10.0.0.5:6969']) === ['10.0.0.5', 6969] && trackerPingParse('[::1]:6969') === ['::1', 6969]
      && array_filter(array_map('trackerPingParse', ['', 'tracker', '1.2.3.4', '1.2.3.4:0', '1.2.3.4:70000', 'http://a:1', "a:1\nb:2"])) === []);

$box = getenv('MAIL_BOX') ?: '';
$mails = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM sent_emails")->fetchColumn();
$cfg = ['digest_to' => 'owner@example.org', 'site_name' => 'Ping test', 'tracker_ping_enabled' => '1'] + $cfg;
@unlink(trackerPingFile());
$on = fn(string $how) => ['tracker_ping_address' => $open[$how][1]] + $cfg;
$at('ok'); $at('silent');
$now = time();
trackerPingTick($db, $on('silent'), $now);
$s = trackerPingTick($db, $on('silent'), $now + 60);
check('an address that has never answered is no alarm, however often it is asked', $s['misses'] === 2 && !trackerPingDown($s) && trackerPingProblem($on('silent'), $now + 60) === null && $mails() === 0, json_encode($s));
$s = trackerPingTick($db, $on('ok'), $now + 120);
check('another address begins from nothing', $s['ok'] && $s['misses'] === 0 && $s['answered_at'] === $now + 120, json_encode($s));

proc_terminate($open['ok'][0]); usleep(300000);
$one = trackerPingTick($db, $on('ok'), $now + 180);
check('one miss is not an alarm yet', $one['misses'] === 1 && trackerPingProblem($on('ok'), $now + 180) === null && $mails() === 0, json_encode($one));
$two = trackerPingTick($db, $on('ok'), $now + 240);
$says = trackerPingProblem($on('ok'), $now + 240);
check('two are: a sentence for the panel and one mail', $two['misses'] === 2 && is_string($says) && str_contains($says, timeWithZone($now + 180, $cfg)) && $mails() === 1, json_encode([$two, $says, $mails()]));
trackerPingTick($db, $on('ok'), $now + 300);
check('… and only one, however long it lasts', $mails() === 1);
$h = healthReport($db, $on('ok') + ['schema_version' => (string)TRACKER_SCHEMA_VERSION]);
check('the health check fails and says why', $h['http'] === 503 && in_array($says = trackerPingProblem($on('ok')), $h['body']['problems'], true) && $h['body']['tracker']['answers'] === false, json_encode($h['body']['problems']));
check('an old answer is not taken for today\'s', trackerPingProblem($on('ok'), $now + 300 + 400) === null);
check('the row of samples carries the miss', trackerPingSample($on('ok'), $now + 300) === PING_NO_ANSWER && trackerPingSample($on('ok'), $now + 600) === null);

$back = proc_open([PHP_BINARY, '-r', str_replace('127.0.0.1:0', $open['ok'][1], '$s = stream_socket_server("udp://127.0.0.1:0", $n, $w, STREAM_SERVER_BIND); echo "up\n"; while (true) { $d = stream_socket_recvfrom($s, 2048, 0, $f);
        $a = unpack("N", substr($d, 8, 4))[1]; stream_socket_sendto($s, pack("N", $a) . substr($d, 12, 4) . ($a === 0 ? "12345678" : pack("NNN", 0, 0, 0)), 0, $f); }')], [1 => ['pipe', 'w']], $pipes);
fgets($pipes[1]);
$s = trackerPingTick($db, $on('ok'), $now + 360);
proc_terminate($back);
check('when it answers again there is one more mail, and the alarm ends', $s['ok'] && !$s['told'] && $mails() === 2 && trackerPingProblem($on('ok'), $now + 360) === null, json_encode([$s, $mails()]));
check('the row carries the time in tenths of a millisecond', trackerPingSample($on('ok'), $now + 360) === (int)round($s['ms'] * 10));

$db->exec("DELETE FROM net_samples");
$put = $db->prepare("INSERT INTO net_samples (ts, span, pps_total, ping_x10) VALUES (?, 60, 100, ?)");
$t0 = intdiv(time(), 60) * 60 - 600;
foreach ([4, 6, PING_NO_ANSWER, null, 12] as $i => $v) $put->execute([$t0 + $i * 60, $v]);
$s = netlimitSeries($db, $cfg, $t0 - 1, $t0 + 600)['series'];
check('the chart gets the times, the misses apart from them, and nothing where nobody asked', $s['ping_ms'] === [0.4, 0.6, null, null, 1.2] && $s['ping_missed'] === [null, null, 1, null, null], json_encode([$s['ping_ms'], $s['ping_missed']]));
$row = $db->query("SELECT AVG(NULLIF(ping_x10, 65535)) FROM net_samples")->fetchColumn();
check('… also when several minutes make one point', abs((float)$row - 22 / 3) < 0.01, (string)$row);

check('switched off, it asks nobody and forgets', trackerPingTick($db, ['tracker_ping_enabled' => '0'] + $on('ok')) === null && !is_file(trackerPingFile()) && trackerPingProblem(['tracker_ping_enabled' => '0'] + $cfg) === null);
finish();
