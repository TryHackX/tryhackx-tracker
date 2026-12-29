<?php
require_once __DIR__ . '/_lib.php';
define('TRACKER_SCHEMA_FORCE_HEAVY', 1);

$fresh = testScratch();
$ins = $fresh->prepare("INSERT INTO settings (`key`,`value`) VALUES (?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)");
foreach (settingsFresh() as $k => $v) $ins->execute([$k, $v]);
$ins->execute(['schema_version', '0']);
$cfgF = [];
foreach ($fresh->query("SELECT `key`,`value` FROM settings")->fetchAll() as $r) $cfgF[$r['key']] = $r['value'];
ensureSchema($fresh, $cfgF);

$up = testScratch();
$up->exec("INSERT INTO settings (`key`,`value`) VALUES ('schema_version','0')");
$cfgU = [];
foreach ($up->query("SELECT `key`,`value` FROM settings")->fetchAll() as $r) $cfgU[$r['key']] = $r['value'];
ensureSchema($up, $cfgU);

$ver = fn(PDO $db) => (int)$db->query("SELECT `value` FROM settings WHERE `key`='schema_version'")->fetchColumn();
check('a fresh install lands on the current schema version', $ver($fresh) === TRACKER_SCHEMA_VERSION,
      $ver($fresh) . ' vs ' . TRACKER_SCHEMA_VERSION);
check('… and so does an upgrade', $ver($up) === TRACKER_SCHEMA_VERSION, (string)$ver($up));

$tables = function (PDO $db) {
    $t = array_column($db->query("SHOW TABLES")->fetchAll(PDO::FETCH_NUM), 0);
    sort($t);
    return $t;
};
$tf = $tables($fresh); $tu = $tables($up);
check('a fresh install has more than a handful of tables', count($tf) > 20, (string)count($tf));
check('the two have exactly the same tables', $tf === $tu,
      'fresh missing: ' . implode(', ', array_diff($tu, $tf)) . ' | only on fresh: ' . implode(', ', array_diff($tf, $tu)));

$colDiffs = [];
$idxDiffs = [];
foreach (array_intersect($tf, $tu) as $t) {
    $cf = array_column($fresh->query("SHOW COLUMNS FROM `$t`")->fetchAll(), 'Field');
    $cu = array_column($up->query("SHOW COLUMNS FROM `$t`")->fetchAll(), 'Field');
    sort($cf); sort($cu);
    if ($cf !== $cu) {
        $colDiffs[] = $t . ' [fresh missing: ' . implode(',', array_diff($cu, $cf))
                    . '][only on fresh: ' . implode(',', array_diff($cf, $cu)) . ']';
    }
    $kf = array_unique(array_column($fresh->query("SHOW INDEX FROM `$t`")->fetchAll(), 'Key_name'));
    $ku = array_unique(array_column($up->query("SHOW INDEX FROM `$t`")->fetchAll(), 'Key_name'));
    sort($kf); sort($ku);
    if ($kf !== $ku) $idxDiffs[] = $t . ' [' . implode(',', array_diff($ku, $kf)) . ']';
}
check('every table has the same columns in both', $colDiffs === [], implode(' ; ', array_slice($colDiffs, 0, 4)));
check('… and the same indexes', $idxDiffs === [], implode(' ; ', array_slice($idxDiffs, 0, 4)));

$keys = function (PDO $db) {
    $k = $db->query("SELECT `key` FROM settings")->fetchAll(PDO::FETCH_COLUMN);
    sort($k);
    return $k;
};
$kf = $keys($fresh); $ku = $keys($up);
check('a fresh install knows every setting an upgraded one does', array_diff($ku, $kf) === [],
      implode(', ', array_slice(array_diff($ku, $kf), 0, 8)));
foreach (['auth_bridge_enabled', 'fav_enabled', 'version_display', 'search_time_budget', 'lang_swap_enabled'] as $k) {
    check("… including $k", in_array($k, $kf, true));
}

$perms = function (PDO $db) {
    $out = [];
    foreach ($db->query("SELECT slug, permissions FROM user_groups ORDER BY slug")->fetchAll() as $r) {
        $j = json_decode((string)$r['permissions'], true) ?: [];
        $k = array_keys(array_filter($j));
        sort($k);
        $out[$r['slug']] = $k;
    }
    return $out;
};
$pf = $perms($fresh); $pu = $perms($up);
check('the same groups exist in both', array_keys($pf) === array_keys($pu),
      'fresh: ' . implode(',', array_keys($pf)) . ' | upgraded: ' . implode(',', array_keys($pu)));
foreach ($pu as $slug => $want) {
    $have = $pf[$slug] ?? [];
    check("group '$slug' holds the same permissions on a fresh install",
          $have === $want, 'missing: ' . implode(', ', array_diff($want, $have)));
}
foreach (['favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public',
          'index.view', 'index.browse', 'index.files', 'index.files_all', 'index.magnet', 'whitelist.add'] as $perm) {
    check("Member verified gets $perm out of the box", in_array($perm, $pf['verified'] ?? [], true));
}
check('neither member nor Member verified gets profile.cover on either', !in_array('profile.cover', array_merge($pf['member'] ?? [], $pf['verified'] ?? []), true)
      && !in_array('profile.cover', array_merge($pu['member'] ?? [], $pu['verified'] ?? []), true));
check('the premium group is seeded on a fresh install and carries exactly the paid extras',
      ($pf['premium'] ?? null) === ['profile.cover', 'shout.upload_emote'], implode(',', $pf['premium'] ?? []));
check('the seeded moderator group exists on a fresh install', isset($pf['moderator']));
check('… and it is not empty', count($pf['moderator'] ?? []) > 10, (string)count($pf['moderator'] ?? []));
check('… and it can read the descriptions it approves', in_array('content.view', $pf['moderator'] ?? [], true));

$marks = $fresh->query("SELECT `key` FROM settings WHERE `key` LIKE 'schema_grant_%'")->fetchAll(PDO::FETCH_COLUMN);
check('the grant markers are recorded on a fresh install too', count($marks) >= 3, implode(', ', $marks));

$tv = fn(PDO $db) => $db->query("SELECT `value` FROM settings WHERE `key` = 'transparency_enabled'")->fetchColumn();
check('an upgraded install has the Transparency page\'s switch, on', $tv($up) === '1', var_export($tv($up), true));
check('… and so does a fresh one', $tv($fresh) === '1', var_export($tv($fresh), true));
$up->exec("UPDATE settings SET `value` = '0' WHERE `key` = 'transparency_enabled'");
$up->exec("UPDATE settings SET `value` = '90' WHERE `key` = 'schema_version'");
$cfgU2 = [];
foreach ($up->query("SELECT `key`,`value` FROM settings")->fetchAll() as $r) $cfgU2[$r['key']] = $r['value'];
ensureSchema($up, $cfgU2);
check('… and an operator\'s "off" survives the migration to 91', $tv($up) === '0' && $ver($up) === TRACKER_SCHEMA_VERSION,
      var_export($tv($up), true) . ' / ' . $ver($up));

finish();
