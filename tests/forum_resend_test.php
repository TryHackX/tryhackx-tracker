<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
$cfgOn = array_merge($cfg, ['site_url' => 'https://tracker.test']);
$GLOBALS['cfg'] = $cfgOn;

$h = fn(int $i): string => 'c2831' . str_repeat('0', 34) . $i;
$ins = $db->prepare("INSERT INTO whitelist (info_hash, name, total_size, files_count, source, created_at, banned, content_status, meta_status, description, description_format)
                     VALUES (?, ?, 1000, 1, 'admin', NOW(), 0, ?, 'done', ?, 'bbcode')");
$ins->execute([$h(1), 'Quxwerty Release One', 'rejected', 'some words']);
$ins->execute([$h(2), 'Quxwerty Release Two', 'approved', 'other words']);
$found = fn(array $q): array => array_values(array_filter(array_column(indexSearchCatalogue($db, $cfgOn,
    $q + ['search' => 'Quxwerty', 'include_whitelist' => true, 'per_page' => 50, 'page' => 1])['rows'], 'info_hash'),
    fn($x) => str_starts_with((string)$x, 'c2831')));
$all = $found([]);
sort($all);
check('the search lists a registered torrent whatever became of its description', $all === [$h(1), $h(2)], json_encode($all));
check('… "hide rejected" is still there for whoever picks it', $found(['content' => 'not_rejected']) === [$h(2)]);
$db->prepare("INSERT INTO forum_descs (info_hash, client_id, discussion_id, post_id, state, import_sha) VALUES (?, 1, 99, 99, 'declined', 'x')")->execute([$h(1)]);
$wid = (int)$db->query("SELECT id FROM whitelist WHERE info_hash = '" . $h(1) . "'")->fetchColumn();
$ok = forumDescDelete($db, $cfgOn, 'wl', $wid, true, false);
$row = $db->query("SELECT description, content_status FROM whitelist WHERE id = " . $wid)->fetch(PDO::FETCH_ASSOC);
$fdLeft = (int)$db->query("SELECT COUNT(*) FROM forum_descs WHERE info_hash = '" . $h(1) . "'")->fetchColumn();
check('delete for a resend: the text goes and the forum\'s decision is forgotten, so its next send is new', $ok && $row && $row['description'] === null && $fdLeft === 0,
      json_encode([$ok, $row, $fdLeft]));

finish();
