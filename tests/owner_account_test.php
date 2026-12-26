<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$db = getDb();
$cfg = getSettings($db);
$cfg['users_enabled'] = '1';

$admins = fn(): array => $db->query("SELECT u.username FROM user_group_members m JOIN user_groups g ON g.id = m.group_id AND g.slug = 'admin'
                                     JOIN users u ON u.id = m.user_id ORDER BY u.username")->fetchAll(PDO::FETCH_COLUMN);
$saved = fn(string $key): string => (string)$db->query("SELECT `value` FROM settings WHERE `key` = " . $db->quote($key))->fetchColumn();
$put = fn(string $key, string $value) => setSetting($db, $key, $value);
$migrate = function () use ($db): void { userPermissionsForget(); trackerSchemaDataMigrations($db, getSettings($db, true)); userPermissionsForget(); };
$row = fn(int $id): array => userFindById($db, $id) ?? [];

$login = $saved('admin_username');
$owner = (int)$saved('owner_user_id');
check('a new installation knows the number of the owner\'s account', $owner > 0 && $row($owner)['username'] === $login && $admins() === [$login], json_encode($admins()));
check('… and that account opens with the panel\'s password', $row($owner)['pass_hash'] === ADMIN_PASSWORD_HASH);

$try = fn(string $name, bool $byOwner = false, array $with = []): string
    => (string)(userCreate($db, $with + $cfg, $name, '', 'Kwiat-Lampa-7!', '', 'registration', $byOwner)['error'] ?? 'made');
foreach (['Moderator', 'SUPPORT', 'root'] as $name) check("$name is reserved", $try($name) === 'username_taken');
check('the owner can still make such an account', $try('Moderator', true) === 'made');
check('the list is a setting', $try('support', false, ['users_reserved_names' => "staff\nhelp"]) === 'made'
      && $try('Staff', false, ['users_reserved_names' => "staff\nhelp"]) === 'username_taken');
$free = ['admin_username' => 'The.Boss'];
check('the name of the panel\'s sign-in is reserved in any letter case', $try('the.boss', false, $free) === 'username_taken');
check('… for the owner as well, and with an empty list', $try('THE.BOSS', true, $free) === 'username_taken'
      && $try('the.boss', false, $free + ['users_reserved_names' => '']) === 'username_taken');
check('the sign-in bridge gives such a person another name', authBridgeUsername($db, $free + $cfg, 'the.boss', '7') === 'the.boss2');

$put('admin_username', 'newboss');
$put('owner_user_id', '');
$foreign = testAccount('foreign_one');
$db->prepare("UPDATE users SET username = 'NewBoss' WHERE id = ?")->execute([$foreign]);
$migrate();
check('an account that only has the name of the panel\'s sign-in is given nothing', $admins() === [$login] && $saved('owner_user_id') === '', json_encode($admins()));
check('… and is not the owner\'s', !userIsRootAdmin($row($foreign), getSettings($db, true)) && ownerAccountProblem($db, getSettings($db, true)) === 'foreign');
$db->prepare("UPDATE users SET username = 'foreign_one' WHERE id = ?")->execute([$foreign]);
$migrate();
$made = (int)$saved('owner_user_id');
check('once the name is free the owner gets an account of that name', $made > 0 && $made !== $foreign && $row($made)['username'] === 'newboss'
      && $row($made)['pass_hash'] === ADMIN_PASSWORD_HASH && in_array('newboss', $admins(), true), json_encode($admins()));
$put('owner_user_id', '');
$migrate();
check('an administrator with that name is the owner', (int)$saved('owner_user_id') === $made);
$migrate();
check('a second run changes nothing', (int)$saved('owner_user_id') === $made && (int)$db->query("SELECT COUNT(*) FROM users WHERE username = 'newboss'")->fetchColumn() === 1);

$now = getSettings($db, true);
$db->prepare("UPDATE users SET username = 'other_name' WHERE id = ?")->execute([$made]);
check('the account stays the owner\'s under another name', userIsRootAdmin($row($made), $now) && !userIsRootAdmin(['id' => $foreign, 'username' => 'newboss'], $now));
$db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$made]);
$migrate();
check('… and gets the Admin group back', in_array('other_name', $admins(), true) && ownerAccountProblem($db, $now) === '');
$put('admin_username', 'a b');
$put('owner_user_id', '999999');
$migrate();
check('a sign-in name no account can have gets no account', ownerAccountProblem($db, getSettings($db, true)) === 'name' && $saved('owner_user_id') === '999999');

$put('admin_username', 'other_name');
$put('owner_user_id', (string)$made);
$file = $root . '/config/hash.txt';
$left = fn(): array => glob($file . '.tmp.*') ?: [];
panelCredentialsSave($db, getSettings($db, true), 'both_new', 'Both-New-1x');
check('the panel\'s name and password are saved together, the owner\'s account follows both',
      $saved('admin_username') === 'both_new' && $row($made)['username'] === 'both_new' && password_verify('Both-New-1x', trim((string)file_get_contents($file)))
      && password_verify('Both-New-1x', (string)$row($made)['pass_hash']) && (int)$row($made)['sessions_valid_from'] >= time() - 60 && $left() === []);
$before = [$saved('admin_username'), $row($made), file_get_contents($file)];
$after = fn(): array => [$saved('admin_username'), $row($made), file_get_contents($file)];
$failed = false;
try { panelCredentialsSave($db, getSettings($db, true), 'foreign_one', 'Never-Saved-1x'); } catch (\Throwable $e) { $failed = true; }
check('when the database refuses, the old password stays in its file too', $failed && $after() === $before && $left() === []);
rename($file, $file . '.kept');
mkdir($file);
$failed = false;
try { panelCredentialsSave($db, getSettings($db, true), 'never_saved', 'Never-Saved-1x'); } catch (\Throwable $e) { $failed = true; }
rmdir($file);
rename($file . '.kept', $file);
check('when the file cannot be replaced, nothing changes in the database', $failed && $after() === $before && $left() === []);
check('… and the settings read in this process are the saved ones', getSettings($db)['admin_username'] === 'both_new');
finish();
