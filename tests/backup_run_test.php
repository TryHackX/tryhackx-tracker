<?php
require_once __DIR__ . '/_backup.php';
$b = new BackupBench();
$KEEP_ALL = ['--keep', '0', '--keep-days', '0', '--max-gb', '0'];

$r = $b->run('check', '{dir}');
check('it finds the toolkit and a dump client', $r['ok'] && $r['json']['script'] === true && $r['json']['mode'] === 'script' && $r['json']['mariadb_dump'] === true, $r['out']);
$r = $b->run('profiles');
foreach (['tracker-lekki', 'tracker-pelny', 'tracker-baza'] as $p) check("the profile $p means the same here and in the panel", ($r['json']['profiles'][$p] ?? '') === backupProfileItems($p, []), $r['out']);
foreach ([['an unknown profile', ['run', '{dir}', 'nope']], ['shell characters among items', ['run', '{dir}', 'custom', '--items', 'bad;rm']], ['a custom profile without items', ['run', '{dir}', 'custom']],
          ['a name with a path in it', ['verify', '{dir}', '../../etc/passwd']], ['a file it did not make', ['delete', '{dir}', 'nonsense-id']], ['a relative directory', ['run', 'relative/dir', 'tracker-lekki']],
          ['an option in place of a database', ['run', '{dir}', 'tracker-baza', '--db', '-Ar/tmp/x']], ['an option in place of a key', ['run', '{dir}', 'tracker-baza', '--gpg-recipient', '--output=x']]] as [$what, $args]) {
    $r = $b->run(...$args);
    check("refused: $what", !$r['ok'] && $r['rc'] !== 0 && $r['error'] !== '' && $b->files() === [], $r['out']);
}

$b->env(['BACKUP_ALLOW_ANY_DIR' => '0', 'BACKUP_CONF' => $b->posix($b->tmp . '/conf')]);
foreach (['/usr/bin', '/etc/ssl', '/var/lib/mysql', '/tmp/x', '//var/www/html', '/./var/www/html', '/var/www/../www/html', '/', '/home', '/var/backups'] as $d) {
    $r = $b->run('test-path', $d);
    check("refused as a place for backups: $d", ($r['json']['ok'] ?? null) === false && ($r['json']['errors'][0] ?? '') !== '', $r['out']);
}
$r = $b->call('two-lines', $b->program());
check('refused as a place for backups: a name of two lines', ($r['json']['ok'] ?? null) === false && str_contains((string)($r['json']['errors'][0] ?? ''), 'do not belong'), $r['out']);
$r = $b->run('test-path', '/mnt/copies');
check('a place root has not named is refused, and it says how to name it', ($r['json']['ok'] ?? null) === false && str_contains((string)$r['json']['errors'][0], 'dir=/mnt/copies'), $r['out']);
$r = $b->run('test-path', '/var/backups/tracker/');
check('the usual place needs no naming', !str_contains(json_encode($r['json']['errors'] ?? ''), 'may not use'), $r['out']);
file_put_contents($b->tmp . '/conf', "# where backups may go\ndir = /mnt/copies  \n");
$r = $b->run('test-path', '/mnt/copies');
check('once root has named it, it is taken', !str_contains(json_encode($r['json']['errors'] ?? ''), 'may not use'), $r['out']);
$r = $b->run('test-path', '/var/backups/tracker');
check('… and then the usual place is not, unless it is named too', str_contains(json_encode($r['json']['errors'] ?? ''), 'may not use'), $r['out']);
$b->env(['BACKUP_ALLOW_ANY_DIR' => '1']);

$b->env(['SYSTEMD_RUN' => $b->posix($b->tmp . '/bin/systemd-run-stub')]);
$st = $b->finished('run', '{dir}', 'tracker-lekki', '--nice', '19', '--verify', ...$KEEP_ALL);
$b->env(['SYSTEMD_RUN' => '/nonexistent/systemd-run']);
$unit = (string)@file_get_contents($b->tmp . '/unit.txt');
check('a backup is made, checked and described', ($st['state'] ?? '') === 'done' && $st['verified'] === true && $st['bytes'] > 0 && $st['log_tail'] !== '', json_encode($st));
check('it runs as a unit of its own, out of the way of the site', str_contains($unit, '--unit=tracker-backup-') && str_contains($unit, '--property=Nice=19') && str_contains($unit, 'IOSchedulingClass=idle'), $unit);
$id = (string)($st['id'] ?? '');
check('its name is one the panel accepts', backupValidId($id), $id);
$one = $b->run('list', '{dir}')['json']['archives'] ?? [];
check('the list knows it without opening it', count($one) === 1 && $one[0]['id'] === $id && $one[0]['profile'] === 'tracker-lekki' && strlen($one[0]['sha256']) === 64 && $one[0]['verified'] === true && $one[0]['encrypted'] === false, json_encode($one));
$r = $b->run('cat', '{dir}', $id);
check('it can be downloaded', $r['rc'] === 0 && strlen($r['out']) > 100);

$file = $b->native((string)$st['archive']);
$good = (string)file_get_contents($file);
check('a good archive passes, and its inside too', $b->run('verify', '{dir}', $id)['ok'] && $b->run('verify', '{dir}', $id, '--deep')['ok']);
file_put_contents($file, $good . 'rot');
$r = $b->run('verify', '{dir}', $id);
check('a changed one does not, and that is remembered', !$r['ok'] && str_contains((string)$r['json']['message'], 'changed') && $b->run('list', '{dir}')['json']['archives'][0]['verified'] === false, $r['out']);
$b->fresh();
$name = $b->old('tracker-db-20260101-000000', 1, null);
$r = $b->run('verify', '{dir}', $name);
check('an archive nobody described gets its sum written down', $r['ok'] && str_contains((string)$r['json']['message'], 'no sum was written down') && $b->run('list', '{dir}')['json']['archives'][0]['verified'] === true, $r['out']);
file_put_contents($b->here . '/tracker-db-20260102-000000.sql.gz.gpg', 'who knows');
$r = $b->run('verify', '{dir}', 'tracker-db-20260102-000000');
check('… unless it is encrypted: then there is nothing to compare', !$r['ok'] && str_contains((string)$r['json']['message'], 'nothing to compare'), $r['out']);

$b->fresh();
$b->env(['BACKUP_SCRIPT' => '/nonexistent/Backup-serwera.sh']);
$old = $b->old('tracker-db-20260101-000000', 5, 'tracker-db');
$b->env(['GZIP_SAYS_BAD' => '1']);
$st = $b->finished('run', '{dir}', 'tracker-baza', '--verify', '--keep', '1', '--keep-days', '1', '--max-gb', '0');
$b->env(['GZIP_SAYS_BAD' => null]);
check('an archive that fails its check is a failed backup', ($st['state'] ?? '') === 'failed' && $st['verified'] === false && str_contains($st['error'], 'did not pass'), json_encode($st));
check('… and the good one from before stays', in_array("$old.sql.gz", $b->files(), true) && count($b->files()) === 2, json_encode($b->files()));
$r = $b->run('prune', '{dir}', '1', '1', '0');
check('… later too: a bad archive does not count', $r['ok'] && $r['json']['removed'] === [], $r['out']);
$b->env(['DUMP_FAIL' => '1']);
$st = $b->finished('run', '{dir}', 'tracker-baza', ...$KEEP_ALL);
$b->env(['DUMP_FAIL' => null]);
check('a dump that breaks off leaves no archive', ($st['state'] ?? '') === 'failed' && count($b->files()) === 2 && $b->hidden() === [], json_encode([$st, $b->files(), $b->hidden()]));

$b->fresh();
$r = $b->run('run', '{dir}', 'tracker-baza', '--gpg-recipient', 'owner@example.org', ...$KEEP_ALL);
check('without the key no backup is begun', !$r['ok'] && str_contains($r['error'], 'no public key') && $b->files() === [], $r['out']);
$r = $b->run('check', '{dir}', 'owner@example.org');
check('… and the panel hears it before', !$r['ok'] && $r['json']['gpg_key'] === false, $r['out']);
$b->env(['GPG_KEY' => 'owner@example.org', 'GPG_FAIL' => '1']);
$st = $b->finished('run', '{dir}', 'tracker-baza', '--gpg-recipient', 'owner@example.org', ...$KEEP_ALL);
check('when encrypting fails nothing readable is left', ($st['state'] ?? '') === 'failed' && str_contains($st['error'], 'Encrypting') && $b->files() === [], json_encode([$st, $b->files()]));
$b->env(['GPG_FAIL' => null]);
$st = $b->finished('run', '{dir}', 'tracker-baza', '--gpg-recipient', 'owner@example.org', '--verify', ...$KEEP_ALL);
check('when it works only the encrypted one is there', ($st['state'] ?? '') === 'done' && $st['encrypted'] === true && count($b->files()) === 1 && str_ends_with($b->files()[0], '.sql.gz.gpg'), json_encode([$st, $b->files()]));
$b->env(['GPG_KEY' => null]);

$b->fresh();
$r = $b->run('check', '{dir}');
check('without the toolkit it dumps the database itself', $r['json']['mode'] === 'builtin' && $r['json']['script'] === false, $r['out']);
$st = $b->finished('run', '{dir}', 'tracker-pelny', '--db', 'tracker', '--verify', ...$KEEP_ALL);
$dumped = (string)@file_get_contents($b->tmp . '/dumped.txt');
check('… and says it holds the database alone', ($st['state'] ?? '') === 'done' && $st['items'] === 'tracker-db' && $b->run('list', '{dir}')['json']['archives'][0]['items'] === 'tracker-db', json_encode($st));
check('… all of it, in one dump, the name never taken for an option', substr_count($dumped, "\n") === 1 && !str_contains($dumped, '--ignore-table') && str_ends_with(trim($dumped), '-- tracker'), $dumped);
$b->fresh();
$st = $b->finished('run', '{dir}', 'tracker-lekki', '--db', 'tracker', ...$KEEP_ALL);
$dumped = (string)@file_get_contents($b->tmp . '/dumped.txt');
$sql = (string)@gzdecode((string)@file_get_contents($b->native((string)($st['archive'] ?? ''))));
check('the light one leaves out the rows of both index tables', ($st['state'] ?? '') === 'done' && $st['items'] === 'tracker-db-lekka' && str_contains($dumped, '--ignore-table=tracker.index_hashes')
      && str_contains($dumped, '--ignore-table=tracker.index_files'), $dumped);
check('… and puts the empty tables behind the rest', str_contains($dumped, '--no-data -- tracker index_hashes index_files')
      && strpos($sql, 'dump of tracker') !== false && inOrder($sql, 'dump of tracker', 'dump of index_files'), $sql);
$b->env(['DUMP_FAIL_NODATA' => '1']);
$st = $b->finished('run', '{dir}', 'tracker-lekki', '--db', 'tracker', ...$KEEP_ALL);
$b->env(['DUMP_FAIL_NODATA' => null]);
$sql = (string)@gzdecode((string)@file_get_contents($b->native((string)($st['archive'] ?? ''))));
check('when those cannot be read the backup is made without them, and says so', ($st['state'] ?? '') === 'done' && str_contains($sql, 'dump of tracker') && !str_contains($sql, 'index_files') && str_contains($st['log_tail'], 'WARNING'), json_encode($st));

$b->fresh();
$b->env(['DB_BYTES' => (string)(30 * 1073741824), 'FREE_BYTES' => (string)(5 * 1073741824)]);
$r = $b->run('run', '{dir}', 'tracker-baza', ...$KEEP_ALL);
check('without room for it no dump is begun', !$r['ok'] && str_contains($r['error'], 'Not enough room') && str_contains($r['error'], '30720 MB') && $b->files() === [], $r['out']);
$b->env(['FREE_BYTES' => (string)(13 * 1073741824)]);
check('with enough of it, it is', ($b->finished('run', '{dir}', 'tracker-baza', ...$KEEP_ALL)['state'] ?? '') === 'done');
$b->env(['DB_BYTES' => null, 'FREE_BYTES' => null]);

$b->fresh();
$b->env(['DUMP_SLOW' => '60']);
@unlink($b->here . '/.tracker-backup-state.json');
$r = $b->run('run', '{dir}', 'tracker-baza', ...$KEEP_ALL);
$going = $b->until(static fn(): bool => str_starts_with((string)($b->state()['step'] ?? ''), 'dumping'));
check('a long backup is under way', $r['ok'] && $going && ($b->run('status', '{dir}')['json']['running'] ?? null) === true, json_encode($b->state()));
$r = $b->run('run', '{dir}', 'tracker-baza', ...$KEEP_ALL);
check('a second one is refused', !$r['ok'] && str_contains($r['error'], 'already going on'), $r['out']);
$r = $b->run('cancel', '{dir}');
$b->env(['DUMP_SLOW' => null]);
check('it can be stopped', $r['ok'] && ($b->state()['state'] ?? '') === 'failed' && str_contains($b->state()['error'], 'Cancelled'), $r['out']);
check('… and leaves nothing that looks like a backup', $b->files() === [] && $b->until(static fn(): bool => $b->hidden() === [], 10), json_encode([$b->files(), $b->hidden()]));
check('… nor anything in the way of the next one', ($b->finished('run', '{dir}', 'tracker-baza', ...$KEEP_ALL)['state'] ?? '') === 'done');

$b->fresh();
$else = trim($b->call('somebody')['out']);
$r = $b->run('run', '{dir}', 'tracker-baza', ...$KEEP_ALL);
check('from the first moment the panel sees that something is going on', $r['ok'] && ($b->state()['state'] ?? '') !== '', $r['out']);
$b->wait();
$say = static fn(string $pid): int|false => file_put_contents($b->here . '/.tracker-backup-state.json', '{"state":"running","id":"tracker-db-20200101-000000","mode":"builtin","profile":"tracker-baza","items":"tracker-db",'
    . '"started_at":1,"pid":' . $pid . ',"step":"dumping","bytes":0,"archive":"","error":"","encrypted":false,"verified":null,"log_tail":"","ts":1}');
foreach (['999999' => 'a process that is gone', $else => 'a process of somebody else'] as $pid => $what) {
    if (!ctype_digit((string)$pid)) { skip("a state left by $what", 'no process could be started for it'); continue; }
    @mkdir($b->here . '/.tracker-backup.lock.d');
    file_put_contents($b->here . '/.tracker-backup.lock.d/pid', $pid);
    $say((string)$pid);
    $r = $b->run('cancel', '{dir}');
    check("$what is not killed", !$r['ok'] && ($what === 'a process that is gone' || trim((string)shell_exec('bash -c "kill -0 ' . $pid . ' && echo alive"')) === 'alive'), $r['out']);
    $say((string)$pid);
    $r = $b->run('status', '{dir}');
    check("… the state left behind by it reads as failed, and says why", $r['json']['state'] === 'failed' && $r['json']['running'] === false && str_contains($r['json']['error'], 'gone without finishing'), $r['out']);
    $st = $b->finished('run', '{dir}', 'tracker-baza', ...$KEEP_ALL);
    check('… and the next backup starts', ($st['state'] ?? '') === 'done', json_encode($st));
}
@shell_exec('bash -c "kill ' . (int)$else . '"');
$b->fresh();
$new = '{"state":"running","id":"tracker-db-20200101-000000","mode":"builtin","started_at":%d,"pid":0,"unit":"","step":"starting","log_tail":"","ts":1}';
file_put_contents($b->here . '/.tracker-backup-state.json', sprintf($new, time()));
check('one that is only starting counts as running', $b->run('status', '{dir}')['json']['running'] === true);
file_put_contents($b->here . '/.tracker-backup-state.json', sprintf($new, time() - 600));
check('… one that never started does not', $b->run('status', '{dir}')['json']['state'] === 'failed');
$b->fresh();
$b->env(['SYSTEMCTL_BIN' => $b->posix($b->tmp . '/bin/ends-meanwhile'), 'STATE_FILE' => $b->dir . '/.tracker-backup-state.json']);
file_put_contents($b->here . '/.tracker-backup-state.json', '{"state":"running","id":"tracker-db-20200101-000000","started_at":1,"pid":5,"unit":"tracker-backup-x.service","step":"dumping","log_tail":"","ts":1}');
$r = $b->run('status', '{dir}');
$b->env(['SYSTEMCTL_BIN' => '/nonexistent/systemctl']);
check('one that ends just while somebody asks keeps its result', $r['json']['state'] === 'done' && $r['json']['running'] === false && ($b->state()['state'] ?? '') === 'done', $r['out']);
$r = $b->run('_worker', '{dir}', 'tracker-db-20260101-000000', 'builtin', 'tracker-db', 'x', '', '0', '0', '0', '0', '0', '-Ar/etc/x');
check('the inner half does not take bad arguments either', !$r['ok'], $r['out']);
$b->env(['SUDO_UID' => '33']);
$r = $b->run('_worker', '{dir}', 'tracker-db-20260101-000000', 'builtin', 'tracker-db', 'x', '', '0', '0', '0', '0', '0', 'tracker');
$b->env(['SUDO_UID' => null]);
check('… and cannot be called through sudo at all', !$r['ok'] && str_contains($r['error'], 'starts it itself'), $r['out']);

$b->env(['BACKUP_SCRIPT' => $b->posix($b->tmp . '/bin/Backup-serwera.sh'), 'STUB_FAIL' => '1']);
$b->fresh();
$st = $b->finished('run', '{dir}', 'tracker-lekki', ...$KEEP_ALL);
$b->env(['STUB_FAIL' => null]);
check('a toolkit that fails is a failed backup with its code, and no archive', ($st['state'] ?? '') === 'failed' && str_contains($st['error'], 'exited with code 7') && $b->files() === [], json_encode($st));
file_put_contents($b->tmp . '/bin/evil.sh', "#!/bin/bash\ntouch \"\$BENCH/evil\"\n");
foreach ([$b->posix($b->tmp . '/bin/evil.sh'), $b->posix($b->tmp . '/bin/Backup-serwera.sh')] as $n => $script) {
    $line = $b->run('--script', $script, 'check', '{dir}');
    if ($n === 0) check('no other program is taken for the toolkit', !$line['ok'] && str_contains($line['error'], '--script refused') && !is_file($b->tmp . '/evil'), $line['out']);
}

$b->fresh();
$full = $b->old('tracker-db-20260101-000000', 20, 'tracker-db');
for ($n = 1; $n <= 8; $n++) $b->old(sprintf('tracker-db-202602%02d-000000', $n), 9 - $n);
$r = $b->run('prune', '{dir}', '7', '0', '0', '--keep-full', '2', '--dry-run');
check('a rehearsal says what would go and removes nothing', $r['json']['removed'] === ['tracker-db-20260201-000000'] && count($b->files()) === 9, $r['out']);
$r = $b->run('prune', '{dir}', '7', '30', '0', '--keep-full', '2');
check('eight light ones push out a light one, never the only full one', $r['json']['removed'] === ['tracker-db-20260201-000000'] && in_array("$full.sql.gz", $b->files(), true), $r['out']);
$b->old('tracker-db-20260102-000000', 15, 'tracker-db,tracker-config');
$b->old('tracker-db-20260103-000000', 14, null);
$r = $b->run('prune', '{dir}', '7', '0', '0', '--keep-full', '2');
check('of three full ones the oldest goes; one nobody described counts as full', $r['json']['removed'] === [$full], $r['out']);
$r = $b->run('prune', '{dir}', '0', '10', '0', '--keep-full', '0');
check('age removes full ones too, but the newest of them stays', $r['json']['removed'] === ['tracker-db-20260102-000000'], $r['out']);
$b->fresh();
$b->old('tracker-db-20260101-000000', 90, 'tracker-db');
$b->old('tracker-db-20260102-000000', 80);
$r = $b->run('prune', '{dir}', '1', '10', '0', '--keep-full', '1');
check('the last of each kind is never removed, however old', $r['json']['removed'] === [], $r['out']);
$big = $b->here . '/tracker-db-20260103-000000.sql.gz';
$b->old('tracker-db-20260103-000000', 1);
$h = fopen($big, 'r+b'); fseek($h, 1200 * 1048576); fwrite($h, 'x'); fclose($h); touch($big, time() - 86400);
$r = $b->run('prune', '{dir}', '0', '0', '1');
check('over the size the oldest that may go does', $r['json']['removed'] === ['tracker-db-20260102-000000'], $r['out']);
finish();
