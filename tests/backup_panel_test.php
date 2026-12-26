<?php
require_once __DIR__ . '/_backup.php';
$b = new BackupBench();
$command = $b->command();
if ($command === null) { skip('the Backups page', 'the folder for temporary files has a space in its name'); finish(); }
[$db] = testStart();
$cfg = ['backup_cmd' => $command, 'backup_dir' => $b->dir, 'backup_script_path' => '', 'backup_keep' => '1', 'backup_keep_full' => '0', 'backup_keep_days' => '0', 'backup_max_size_gb' => '0'];
$pass = (string)getenv('SMOKE_ADMIN_PASS');
$press = static fn(string $op, array $more = []): array => testRoute('admin/backup_action', ['panel' => true, 'cfg' => $cfg, 'body' => $more + ['op' => $op, 'password' => $pass]]);
$logged = static fn(string $action): int => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = '$action' AND ok = 1")->fetchColumn();
$loaded = static fn(): string => (string)@file_get_contents($b->tmp . '/loaded.sql');
$ids = array_map(static fn(): string => (string)($b->finished('run', '{dir}', 'tracker-lekki', '--keep', '0', '--keep-days', '0', '--max-gb', '0')['id'] ?? ''), [1, 2]);
$there = static fn(): array => array_column($b->run('list', '{dir}')['json']['archives'] ?? [], 'id');
check('there are two backups to work on', count($there()) === 2 && !in_array('', $ids, true), json_encode($ids));

$test = static fn(string $dir): array => (array)testRoute('admin/backup_test_path', ['panel' => true, 'cfg' => $cfg, 'body' => ['backup_dir' => $dir]])['json'];
$good = $test($b->dir);
check('the test of the folder asks the root program, and says what there is to work with', ($good['ok'] ?? null) === true && ($good['path'] ?? '') !== '' && isset($good['check']), json_encode($good));
$bad = $test('/var/www/html');
check('… a folder the web can read is refused before anybody is asked', ($bad['ok'] ?? null) === false && !empty($bad['local']) && ($bad['errors'] ?? []) !== [], json_encode($bad));

$r = $press('verify', ['id' => $ids[0]]);
check('a whole copy is said to be whole', $r['code'] === 200 && $r['json']['success'] === true && $r['json']['message'] !== '', $r['text']);
$file = $b->here . '/' . (array_values(array_filter($b->files(), static fn(string $f): bool => str_contains($f, substr($ids[1], -15)) && str_ends_with($f, '.tar.gz')))[0] ?? 'none');
$was = (string)file_get_contents($file);
file_put_contents($file, substr($was, 0, intdiv(strlen($was), 2)));
$r = $press('verify', ['id' => $ids[1]]);
check('… and a damaged one is not', $r['code'] === 200 && $r['json']['success'] === false && (string)$r['json']['error'] !== '', $r['text']);
file_put_contents($file, $was);
check('… until it is whole again', $press('verify', ['id' => $ids[1], 'deep' => true])['json']['success'] === true);
check('a name that is none of ours goes nowhere', $press('verify', ['id' => '../../etc/passwd'])['code'] === 400);

$r = $press('restore', ['id' => $ids[0], 'items' => 'tracker-config', 'dry_run' => true]);
check('files: a rehearsal tells what it would do', $r['code'] === 200 && str_contains($r['json']['output'], '[dry-run] would restore: tracker-config'), $r['text']);
$r = $press('restore', ['id' => $ids[0], 'items' => 'tracker-config,tracker-db']);
check('… for real they are put back, and never the database with them', $r['code'] === 200 && str_contains($r['json']['output'], 'restored: tracker-config') && $r['json']['items'] === 'tracker-config' && $loaded() === '', $r['text']);
check('… nothing chosen, or the database alone, is refused', [$press('restore', ['id' => $ids[0], 'items' => ''])['code'], $press('restore', ['id' => $ids[0], 'items' => 'tracker-db'])['code']] === [400, 400]);
$r = $press('restore-db', ['id' => $ids[0], 'db' => 'tracker', 'confirm' => 'trakcer']);
check('the database: a name typed wrong stops it', $r['code'] === 400 && $loaded() === '', $r['text']);
$r = $press('restore-db', ['id' => $ids[0], 'db' => 'tracker', 'confirm' => 'tracker', 'dry_run' => true]);
check('… a rehearsal reads the copy to its end and loads nothing', $r['code'] === 200 && $r['json']['dump_bytes'] > 0 && $loaded() === '' && !is_file(backupGateFile()), $r['text']);
$before = [$logged('backup.restore'), $logged('backup.restore_db')];
@unlink($b->here . '/.tracker-backup-state.json');
$r = $press('restore-db', ['id' => $ids[0], 'db' => 'tracker', 'confirm' => 'tracker']);
$again = $press('restore-db', ['id' => $ids[0], 'db' => 'tracker', 'confirm' => 'tracker']);
$st = $b->wait();
check('… for real it is loaded, once however often it is pressed', $r['code'] === 200 && $again['code'] === 500 && ($st['state'] ?? '') === 'done' && str_contains($loaded(), 'dump of tracker'), json_encode([$r['text'], $again['text'], $st]));
$gate = (array)json_decode((string)@file_get_contents(backupGateFile()), true);
file_put_contents(backupGateFile(), json_encode(['asked_at' => 0] + $gate));
check('… and the site opens again when it is done, with a line in the log', backupGate() === null && !is_file(backupGateFile()) && backupAfterRestore($db) && $logged('backup.restore') === $before[0] + 1, json_encode($gate));

$r = $press('prune', ['dry_run' => true, 'password' => '']);
check('what the rules would delete is shown without a password', $r['code'] === 200 && count($r['json']['removed']) === 1 && count($there()) === 2, $r['text']);
check('… deleting it takes one', $press('prune', ['password' => 'no'])['code'] === 403 && count($there()) === 2);
$r = $press('prune');
check('… and then the older one is gone', $r['code'] === 200 && count($r['json']['removed']) === 1 && count($there()) === 1 && $logged('backup.prune') === 1, $r['text']);
$left = $there()[0] ?? '';
check('a copy is deleted by hand with the password alone', $press('delete', ['id' => $left, 'password' => ''])['code'] === 403 && $there() === [$left] && $press('delete', ['id' => $left])['code'] === 200 && $there() === []);

finish();
