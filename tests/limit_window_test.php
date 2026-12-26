<?php
require_once __DIR__ . '/_firewall.php';
$now = time();
$after = static function () use ($db, $fw): array { $cfg = $fw->settings(); return netlimitTick($db, $cfg, time() + 20 * 60); };
$ends = static function (int $ago): void { netlimitStateUpdate(static function (array &$s) use ($ago): bool { $s['panic']['until'] = time() - $ago; return true; }); };

$cfg = $fw->settings(['net_limit_enabled' => '1', 'net_limit_pps' => '95000', 'net_limit_burst' => '2000']);
netlimitApply($cfg, 95000, 2000, 6969);
netlimitPanic($db, $cfg);
$ends(5);
$r = netlimitPanic($db, $fw->settings());
check('a second "Throttle hard" right after the first still remembers the limit from before both', ($r['restore_pps'] ?? 0) === 95000 && $fw->rate() === NET_PANIC_PPS, json_encode($r));
$done = $after();
check('… and that one is back at the end', $fw->rate() === 95000 && $fw->settings()['net_limit_pps'] === '95000' && ($done['panic']['restored'] ?? false), json_encode($done));

netlimitPanic($db, $fw->settings());
$r = netlimitApplyAndRemember($db, $fw->settings(), 60000, 2000, 6969, 'admin');
check('a limit set while the window lasts ends it', $r['panic_ended'] === true && $fw->rate() === 60000);
$after();
check('… and stays', $fw->rate() === 60000 && $fw->settings()['net_limit_pps'] === '60000');

$cfg = $fw->settings(['net_limit_pps' => '6000']);
netlimitApply($cfg, 6000, 2000, 6969);
netlimitPanic($db, $cfg);
check('"Throttle hard" never lets more through than the limit it finds', $fw->rate() === 6000, (string)$fw->rate());
$after();

netlimitApplyMonitor($fw->settings(), null, false, 'admin');
$fw->settings(['net_limit_enabled' => '0', 'net_limit_pps' => '95000']);
netlimitPanic($db, $fw->settings());
check('it works from counting too', $fw->rate() === NET_PANIC_PPS);
$after();
check('… and counting is what comes back, with the counters', $fw->loaded() !== null && $fw->rate() === 0 && str_contains($fw->loaded(), 'in_total') && $fw->settings()['net_limit_enabled'] === '0', (string)$fw->loaded());

netlimitPanic($db, $fw->settings());
$fw->stand('refuse_replace');
file_put_contents($fw->at . '/bin/nft', str_replace('  -c) shift;', "  -c) [ ! -e \"\$S/broken\" ] || { echo 'Error: broken' >&2; exit 1; }; shift;", file_get_contents($fw->at . '/bin/nft')));
$fw->stand('broken');
$done = $after();
check('a return the firewall refuses is not forgotten', $done['error'] !== null && (int)netlimitStateRead()['panic']['until'] > 0, json_encode($done));

$status = netlimitStatus($fw->settings(), true);
$said = netlimitStateRead()['apply_error'];
check('the refusal is kept with its reason and who asked, a good reading does not wipe it', !empty($status['ok']) && ($said['source'] ?? '') === 'panic-restore' && str_contains($said['text'] ?? '', 'broken'), json_encode($said));
$fw->stand('broken', null);
$fw->stand('refuse_replace', null);
$done = $after();
check('… until the firewall has taken it', netlimitStateRead()['apply_error'] === null && (int)netlimitStateRead()['panic']['until'] === 0 && $done['error'] === null, json_encode($done));

$cfg = $fw->settings(['net_limit_enabled' => '1', 'net_limit_ceiling' => '70000', 'net_limit_pps' => '95000', 'net_auto_min' => '10000', 'net_auto_max' => '240000', 'net_auto_target' => '30000', 'net_auto_target_cpu' => '100']);
netlimitApply($cfg, 95000, 2000, 6969);
check('no load goes over "Never more than", whoever asks', $fw->rate() === 70000, (string)$fw->rate());
check('the automatic mode keeps to it', netlimitAutoMax($cfg) === 70000);
$auto = netlimitAutoDecide(['over' => 9, 'under' => 0], 200000, 240000, $fw->settings(['net_limit_ceiling' => '0', 'net_auto_max' => '80000']), 0.1, $now);
check('… and comes straight back into its band when it finds the limit outside it', $auto['action'] !== 'hold' && $auto['pps'] === 80000, json_encode($auto));

$cfg = $fw->settings(['net_auto_enabled' => '1', 'net_monitor_enabled' => '1', 'net_limit_pps' => '95000', 'net_auto_min' => '20000']);
netlimitApply($cfg, 95000, 2000, 6969);
netlimitPanic($db, $cfg);
netlimitStateUpdate(static function (array &$s): bool { $s['auto'] = ['over' => 9, 'under' => 9] + $s['auto']; $s['sample'] = ['ts' => time() - 60, 'counters' => ['in_total' => 0, 'in_passed' => 0, 'in_capped' => 0]]; return true; });
$fw->stand('counters', "table inet ottrack_in {\n\tcounter in_total {\n\t\tpackets 9000000 bytes 1\n\t}\n\tcounter in_passed {\n\t\tpackets 6000000 bytes 1\n\t}\n\tcounter in_capped {\n\t\tpackets 3000000 bytes 1\n\t}\n}\n");
$cfg = $fw->settings();
$done = netlimitTick($db, $cfg, time());
check('the automatic mode leaves "Throttle hard" alone', $done['sampled'] === true && $done['auto'] === null && $fw->rate() === NET_PANIC_PPS, json_encode($done));
$fw->settings(['net_auto_enabled' => '0', 'net_monitor_enabled' => '0']);
$after();

$mails = [];
$sent = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM sent_emails WHERE subject LIKE '%firewall%'")->fetchColumn();
$fw->settings(['site_email' => 'owner@example.org', 'admin_email' => 'owner@example.org', 'digest_email' => 'owner@example.org']);
$before = $sent();
$fw->lose();
$cfg = $fw->settings(['net_limit_pps' => '120000']);
$done = netlimitTick($db, $cfg, time());
check('a limit that has gone from the firewall is loaded again: the one that was in force, not one only saved', $fw->rate() === 95000 && ($done['guard']['ok'] ?? false), json_encode([$fw->rate(), $done]));
check('… and who loaded it is said in words', netlimitSourceWords((string)netlimitStateRead()['last_apply_source']) === __('api.net.src.guard'));
$fw->lose();
$done = netlimitTick($db, $cfg, time() + 60);
check('… at most once in ten minutes', $fw->rate() === 0 && !isset($done['guard']), json_encode($done));
$done = netlimitTick($db, $cfg, time() + 11 * 60);
check('… and again after them', $fw->rate() === 95000);
$fw->lose();
$fw->settings(['net_limit_guard' => '0']);
$cfg = $fw->settings();
netlimitTick($db, $cfg, time() + 40 * 60);
check('switched off, it does nothing', $fw->rate() === 0);
$cfg = $fw->settings(['net_limit_guard' => '1']);
netlimitOff($cfg);
$fw->settings(['net_limit_enabled' => '1']);
$cfg = $fw->settings();
netlimitTick($db, $cfg, time() + 60 * 60);
check('a limit the owner took off, or only switched on in Settings, is not loaded by it', $fw->rate() === 0);

$cfg = $fw->settings(['net_limit_pps' => '95000']);
netlimitApply($cfg, 95000, 2000, 6969);
check('no addresses, nothing waiting', netlimitBoxesState($cfg) === 'loaded');
$cfg = $fw->settings(['net_limit_trusted' => '10.0.0.0/8, 10.1.2.3, 192.0.2.7']);
check('addresses saved in Settings are not called loaded before they are', netlimitBoxesState($cfg) === 'waiting');
$fw->reloaded();
netlimitApply($cfg, 95000, 2000, 6969);
check('… they reach the firewall with the same limit, by a full load', $fw->reloaded() && $fw->set('trusted4') === ['10.0.0.0/8', '192.0.2.7'] && netlimitBoxesState($cfg) === 'loaded', (string)$fw->loaded());
$cfg = $fw->settings(['net_limit_trusted' => '10.0.0.0/8']);
netlimitApply($cfg, 95000, 2000, 6969);
check('… and one that was taken out leaves it', $fw->set('trusted4') === ['10.0.0.0/8']);
check('entries over the cap are named, not dropped in silence', count(netlimitAddressBoxRejected(implode(' ', array_map(static fn(int $i): string => "10.$i.0.1", range(0, NET_TRUSTED_MAX + 2))))) === 3 || NET_TRUSTED_MAX > 255);

$cfg = ['net_sample_seconds' => '60'];
check('a sample is due three seconds early, not ten', netlimitSampleDue(['sample' => ['ts' => $now - 57]], $cfg, $now) && !netlimitSampleDue(['sample' => ['ts' => $now - 50]], $cfg, $now));
finish();
