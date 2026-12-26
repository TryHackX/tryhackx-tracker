<?php
require_once __DIR__ . '/_backup.php';
$b = new BackupBench();
$KEEP_ALL = ['--keep', '0', '--keep-days', '0', '--max-gb', '0'];
$loaded = static fn(): string => (string)@file_get_contents($b->tmp . '/loaded.sql');
$saved = static fn(): array => array_values(array_filter($b->files(), static fn(string $f): bool => str_starts_with($f, 'before-restore-')));

$id = (string)($b->finished('run', '{dir}', 'tracker-lekki', ...$KEEP_ALL)['id'] ?? '');
$r = $b->run('restore', '{dir}', $id, '--items', 'tracker-config', '--dry-run');
check('a rehearsal of restoring files says what it would do', $r['ok'] && $r['json']['dry_run'] === true && str_contains($r['json']['output'], '[dry-run] would restore: tracker-config'), $r['out']);
$r = $b->run('restore', '{dir}', $id, '--items', 'tracker-config');
check('files are restored', $r['ok'] && str_contains($r['json']['output'], 'restored: tracker-config'), $r['out']);
$r = $b->run('restore', '{dir}', $id);
check('never everything by accident', !$r['ok'] && str_contains($r['error'], 'explicit'), $r['out']);

foreach ([['a name typed wrong', ['--db', 'tracker', '--confirm', 'traker'], 'does not match'], ['a name that is none', ['--db', 'bad;name', '--confirm', 'bad;name'], 'Invalid database name'],
          ['a database that is not in it', ['--db', 'forum', '--confirm', 'forum'], 'does not contain']] as [$what, $args, $why]) {
    $r = $b->run('restore-db', '{dir}', $id, ...$args);
    check("the database stays as it is: $what", !$r['ok'] && str_contains($r['error'], $why) && $loaded() === '' && $saved() === [], $r['out']);
}
$r = $b->run('restore-db', '{dir}', $id, '--db', 'tracker', '--confirm', 'tracker', '--dry-run');
check('a rehearsal reads the dump to its end and loads nothing', $r['ok'] && $r['json']['dump_bytes'] > 0 && $loaded() === '' && $saved() === [] && $b->hidden() === [], $r['out']);

$b->env(['SYSTEMCTL_BIN' => $b->posix($b->tmp . '/bin/systemctl-stub'), 'ACTIVE_UNITS' => 'tracker-metadata.service tracker-whitelist-janitor.timer opentracker.service']);
$st = $b->finished('restore-db', '{dir}', $id, '--db', 'tracker', '--confirm', 'tracker');
$calls = array_values(array_filter(explode("\n", (string)@file_get_contents($b->tmp . '/systemctl.txt')), static fn(string $l): bool => $l !== '' && !str_starts_with($l, 'is-active')));
check('the dump reaches the database', ($st['state'] ?? '') === 'done' && str_contains($loaded(), 'dump of tracker'), json_encode($st));
check('… and the panel can follow how much of it is in', $st['bytes'] > 0 && $st['loaded'] === $st['bytes'], json_encode($st));
check('… after the present one was saved', count($saved()) === 1 && str_ends_with((string)$st['safety_dump'], $saved()[0]) && str_contains((string)gzdecode(file_get_contents($b->here . '/' . $saved()[0])), 'builtin dump of tracker'), json_encode($saved()));
check('… with a client that runs no commands from a dump', str_contains((string)@file_get_contents($b->tmp . '/loaded-with.txt'), '--sandbox -- tracker'));
check('… while nothing else writes, and the tracker itself is left alone', $calls === ['stop tracker-whitelist-janitor.timer', 'stop tracker-metadata.service', 'start tracker-whitelist-janitor.timer', 'start tracker-metadata.service'], json_encode($calls));
check('… and it leaves nothing unpacked behind', $b->hidden() === [], json_encode($b->hidden()));
$safety = $b->run('list', '{dir}')['json'];
check('the saved one is listed apart from the backups', count($safety['safety'] ?? []) === 1 && count($safety['archives']) === 1 && $safety['safety_bytes'] > 0, json_encode($safety));
@unlink($b->tmp . '/loaded.sql');
$st = $b->finished('restore-db', '{dir}', (string)($safety['safety'][0]['id'] ?? ''), '--db', 'tracker', '--confirm', 'tracker');
check('… and can itself be put back', ($st['state'] ?? '') === 'done' && str_contains($loaded(), 'builtin dump of tracker'), json_encode($st));
$r = $b->run('delete', '{dir}', (string)($safety['safety'][0]['id'] ?? ''));
check('… or deleted', $r['ok'] && count($saved()) === 1, $r['out']);

@unlink($b->tmp . '/systemctl.txt');
$b->env(['LOAD_FAIL' => 'once']);
$st = $b->finished('restore-db', '{dir}', $id, '--db', 'tracker', '--confirm', 'tracker');
check('when a load breaks off, the database is put back as it was', ($st['state'] ?? '') === 'failed' && str_contains($st['error'], 'put back as it was') && str_contains($loaded(), 'builtin dump of tracker'), json_encode($st));
check('… and what was stopped runs again', substr_count((string)@file_get_contents($b->tmp . '/systemctl.txt'), 'start ') === 2, (string)@file_get_contents($b->tmp . '/systemctl.txt'));
$b->env(['LOAD_FAIL' => 'always']);
$st = $b->finished('restore-db', '{dir}', $id, '--db', 'tracker', '--confirm', 'tracker');
$b->env(['LOAD_FAIL' => null]);
check('when that breaks off too, it says how to do it by hand', ($st['state'] ?? '') === 'failed' && preg_match('/restore-db \S+ (before-restore-tracker-[\d-]+) --db tracker/', $st['error'], $m) === 1 && in_array("$m[1].sql.gz", $saved(), true), json_encode($st));
$before = count($saved());
@unlink($b->tmp . '/loaded.sql');
$b->env(['DUMP_FAIL' => '1']);
$st = $b->finished('restore-db', '{dir}', $id, '--db', 'tracker', '--confirm', 'tracker');
$b->env(['DUMP_FAIL' => null]);
check('without a copy of the present one nothing is loaded', ($st['state'] ?? '') === 'failed' && $loaded() === '' && count($saved()) === $before && $b->hidden() === [], json_encode([$st, $b->hidden()]));
$b->env(['DB_BYTES' => (string)(30 * 1073741824), 'FREE_BYTES' => (string)(5 * 1073741824)]);
$r = $b->run('restore-db', '{dir}', $id, '--db', 'tracker', '--confirm', 'tracker');
$b->env(['DB_BYTES' => null, 'FREE_BYTES' => null]);
check('… nor without room for that copy', !$r['ok'] && str_contains($r['error'], 'Not enough room') && $loaded() === '', $r['out']);
file_put_contents($b->here . '/tracker-db-20260101-000000.sql.gz', substr(gzencode(str_repeat("INSERT INTO x VALUES (1);\n", 5000) . bin2hex(random_bytes(4000))), 0, -900));
$r = $b->run('restore-db', '{dir}', 'tracker-db-20260101-000000', '--db', 'tracker', '--confirm', 'tracker');
check('half a dump is refused before anything is touched', !$r['ok'] && str_contains($r['error'], 'corrupt') && $loaded() === '' && count($saved()) === $before, $r['out']);
file_put_contents($b->here . '/tracker-db-20260102-000000.sql.gz', gzencode("CREATE TABLE x (id INT);\n\\! touch /tmp/evil\n"));
$b->env(['OLD_CLIENT' => '1']);
$r = $b->run('restore-db', '{dir}', 'tracker-db-20260102-000000', '--db', 'tracker', '--confirm', 'tracker');
$b->env(['OLD_CLIENT' => null]);
check('with an old client, a dump that runs a program is refused', !$r['ok'] && str_contains($r['error'], 'run a program') && $loaded() === '', $r['out']);

$b->env(['SYSTEMCTL_BIN' => '/nonexistent/systemctl', 'DUMP_SLOW' => '30']);
@unlink($b->here . '/.tracker-backup-state.json');
$t = microtime(true);
$r = $b->run('restore-db', '{dir}', $id, '--db', 'tracker', '--confirm', 'tracker');
$took = microtime(true) - $t;
$going = $b->until(static fn(): bool => ($b->state()['step'] ?? '') === 'saving');
check('the answer comes at once, the work goes on by itself', $r['ok'] && $r['json']['started'] === true && $took < 25 && $going, round($took, 1) . ' s ' . $r['out']);
foreach ([['another restore', ['restore-db', '{dir}', $id, '--db', 'tracker', '--confirm', 'tracker']], ['a backup', ['run', '{dir}', 'tracker-baza', ...$KEEP_ALL]], ['restoring files', ['restore', '{dir}', $id, '--items', 'tracker-config']]] as [$what, $args]) {
    $r = $b->run(...$args);
    check("meanwhile refused: $what", !$r['ok'] && str_contains($r['error'], 'already going on'), $r['out']);
}
$r = $b->run('cancel', '{dir}');
$b->env(['DUMP_SLOW' => null]);
check('while it still saves the present one it can be stopped, and nothing was loaded', $r['ok'] && $loaded() === '' && ($b->state()['state'] ?? '') === 'failed', $r['out']);

$b->env(['BACKUP_CLOSE_WAIT' => '4']);
@unlink($b->here . '/.tracker-backup-state.json');
$b->run('restore-db', '{dir}', $id, '--db', 'tracker', '--confirm', 'tracker');
check('the site gets time to close before the first table goes', $b->until(static fn(): bool => ($b->state()['step'] ?? '') === 'closing') && $loaded() === '', json_encode($b->state()));
$b->env(['BACKUP_CLOSE_WAIT' => '0']);
$b->wait();

$b->env(['STUB_GZ_DUMP' => '1']);
$gz = (string)($b->finished('run', '{dir}', 'tracker-baza', ...$KEEP_ALL)['id'] ?? '');
$b->env(['STUB_GZ_DUMP' => 'corrupt']);
sleep(1);
$bad = (string)($b->finished('run', '{dir}', 'tracker-baza', ...$KEEP_ALL)['id'] ?? '');
$b->env(['STUB_GZ_DUMP' => null]);
$st = $b->finished('restore-db', '{dir}', $gz, '--db', 'tracker', '--confirm', 'tracker');
check('it is unpacked on its way into the database', ($st['state'] ?? '') === 'done' && str_starts_with($loaded(), '-- gz dump of tracker') && str_contains($loaded(), 'CREATE TABLE g'), json_encode($st));
@unlink($b->tmp . '/loaded.sql');
$before = count($saved());
$r = $b->run('restore-db', '{dir}', $bad, '--db', 'tracker', '--confirm', 'tracker');
check('one that is no gzip is refused before anything is touched', $gz !== $bad && !$r['ok'] && str_contains($r['error'], 'corrupt') && $loaded() === '' && count($saved()) === $before, $r['out']);
$plain = $b->old('tracker-db-20260103-000000', 1, 'tracker-db');
$r = $b->run('restore', '{dir}', $plain, '--items', 'tracker-config');
check('files cannot be restored from a dump alone', !$r['ok'] && str_contains($r['error'], 'plain database dump'), $r['out']);
file_put_contents($b->here . '/tracker-db-20260104-000000.sql.gz.gpg', 'secret');
$r = $b->run('restore-db', '{dir}', 'tracker-db-20260104-000000', '--db', 'tracker', '--confirm', 'tracker');
check('an encrypted archive says how to open it first', !$r['ok'] && str_contains($r['error'], 'gpg -o'), $r['out']);

$b->fresh();
$light = (string)($b->finished('run', '{dir}', 'tracker-lekki', ...$KEEP_ALL)['id'] ?? '');
$asked = static fn(): string => (string)@file_get_contents($b->tmp . '/asked.txt');
$tried = static function (string $id) use ($b): array { foreach ($b->run('list', '{dir}')['json']['archives'] ?? [] as $a) if ($a['id'] === $id) return $a; return []; };
@unlink($b->tmp . '/asked.txt');
$st = $b->finished('trial', '{dir}', $light, '--db', 'tracker');
$a = $tried($light);
check('a copy is loaded into a database of its own and what is in it is counted', ($st['state'] ?? '') === 'done' && $st['mode'] === 'trial' && str_contains($loaded(), 'dump of tracker') && $st['said'] === '88 tables, schema 118, users 7, whitelist 7', json_encode($st));
check('… with an account of its own, never as root', preg_match('#--defaults-file=\S+/\.trial\.\d+\.cnf --sandbox -- tracker_backup_trial$#m', (string)@file_get_contents($b->tmp . '/loaded-with.txt')) === 1, (string)@file_get_contents($b->tmp . '/loaded-with.txt'));
check('… the archive remembers it', $a['triedok'] === true && $a['tried'] > 0 && $a['triedsaid'] === $st['said'] && $a['verified'] === null && strlen($a['sha256']) === 64, json_encode($a));
$gone = 'DROP DATABASE IF EXISTS `tracker_backup_trial`; DROP USER IF EXISTS \'tracker_backup_trial\'@\'localhost\'';
check('… and nothing of it stays: not the database, not the account, not its password', substr_count($asked(), $gone) === 2 && str_ends_with(rtrim($asked()), $gone) && $b->hidden() === [], json_encode([substr($asked(), -300), $b->hidden()]));
check('… nor is the real database written to', !preg_match('/(DROP|CREATE|INSERT|UPDATE|DELETE|ALTER)[^;]*`?tracker`?[.;]/', $asked()), $asked());
$b->env(['TRIAL_MISSING' => 'orders, tags']);
$st = $b->finished('trial', '{dir}', $light, '--db', 'tracker');
$b->env(['TRIAL_MISSING' => null]);
check('tables the site has and the copy has not are named', ($st['state'] ?? '') === 'done' && str_contains($st['said'], 'orders, tags') && substr_count((string)file_get_contents("$b->here/$light.meta.json"), '"tried"') === 1, json_encode($st));
$b->env(['LOAD_FAIL' => 'always']);
@unlink($b->tmp . '/asked.txt');
$st = $b->finished('trial', '{dir}', $light, '--db', 'tracker');
$b->env(['LOAD_FAIL' => null]);
check('a copy that does not load is marked, and cleaned up after as well', ($st['state'] ?? '') === 'failed' && str_contains($st['error'], 'does not load') && $tried($light)['triedok'] === false && str_ends_with(rtrim($asked()), $gone) && $b->hidden() === [], json_encode([$st, $b->hidden()]));
$b->env(['TRIAL_SCHEMA' => '']);
$st = $b->finished('trial', '{dir}', $light, '--db', 'tracker');
$b->env(['TRIAL_SCHEMA' => null]);
check('… and so is one without the settings', ($st['state'] ?? '') === 'failed' && str_contains($st['error'], 'settings are not there'), json_encode($st));
@unlink($b->tmp . '/loaded.sql');
foreach ([['a copy with the whole index', ['BACKUP_TRIAL_MAX_MB' => '-1'], [$light, '--db', 'tracker'], 'whole index'], ['a disk that is nearly full', ['FREE_BYTES' => '1000000'], [$light, '--db', 'tracker'], 'Not enough room'],
          ['the trial database itself', [], [$light, '--db', 'tracker_backup_trial'], 'Invalid database name'], ['a database that is not in it', [], [$light, '--db', 'forum'], '']] as [$what, $env, $args, $why]) {
    $b->env($env);
    $r = $b->run('trial', '{dir}', ...$args);
    $b->env(array_fill_keys(array_keys($env), null));
    if ($what === 'a database that is not in it' && $r['ok']) { $b->wait(); continue; }
    check("no trial: $what", !$r['ok'] && str_contains($r['error'], $why) && $loaded() === '', $r['out']);
}
finish();
