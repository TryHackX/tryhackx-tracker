<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();

$h1 = str_repeat('f1', 20);
$db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status) VALUES (?, 'Quolbex Index Only', 'done')")->execute([$h1]);
$mk = $db->prepare("INSERT INTO tags (slug, name, status, origin, hidden, created_at) VALUES (?, ?, ?, 'member', ?, NOW() - INTERVAL ? MINUTE)");
foreach ([['tc-gone', 'TC gone', 'approved', 0, 60], ['tc-cat', 'TC cat', 'approved', 0, 60], ['tc-hid', 'TC hid', 'approved', 1, 60],
          ['tc-rej', 'TC rej', 'rejected', 0, 60], ['tc-new', 'TC new', 'pending', 0, 0], ['tc-old', 'TC old', 'pending', 0, 60]] as $t) $mk->execute($t);
tagsSeedBase($db);
tagsCatSeed($db);
$catId = fn(string $slug) => (int)$db->query("SELECT id FROM tag_categories WHERE slug = " . $db->quote($slug))->fetchColumn();
$db->prepare("UPDATE tags SET category_id = ? WHERE slug = 'tc-cat'")->execute([$catId('release')]);
$have = fn(string $s) => (int)$db->query("SELECT COUNT(*) FROM tags WHERE slug = " . $db->quote($s))->fetchColumn() === 1;
tagsAttach($db, $cfg, $h1, 'x:tc-gone', null, TAG_ORIGIN_MEMBER, true);
tagsCount($db, 'x:tc-gone');
$kept = tagsPrune($db, $cfg, 'x:tc-gone');
tagsDetach($db, $h1, 'x:tc-gone', null, true);
tagsCount($db, 'x:tc-gone');
$off = tagsPrune($db, ['tags_prune_unused' => '0'] + $cfg, 'x:tc-gone');
$gone = tagsPrune($db, $cfg, 'x:tc-gone');
check('a tag nobody uses any more is deleted when it is taken off — not while a torrent has it, not with the setting off',
      $kept === 0 && $off === 0 && $gone === 1 && !$have('tc-gone'), json_encode([$kept, $off, $gone]));
$base = (string)array_key_first(TAGS_BASE);
$baseCat = $db->query("SELECT category_id FROM tags WHERE slug = " . $db->quote($base))->fetchColumn();
$db->prepare("UPDATE tags SET category_id = NULL WHERE slug = ?")->execute([$base]);
$sweep = tagsPrune($db, $cfg);
$db->prepare("UPDATE tags SET category_id = ? WHERE slug = ?")->execute([$baseCat !== false ? $baseCat : null, $base]);
check('… and by the janitor: an old unused one goes; a fresh one, one in a category, a hidden or rejected one and a base tag stay',
      $sweep >= 1 && !$have('tc-old') && $have('tc-new') && $have('tc-cat') && $have('tc-hid') && $have('tc-rej') && $have($base),
      json_encode([$sweep, $have('tc-old'), $have('tc-new'), $have('tc-cat'), $have('tc-hid'), $have('tc-rej'), $have($base)]));

$db->exec("INSERT INTO tags (slug, name, status, origin, created_at) VALUES ('tc-forum', 'TC forum', 'approved', 'member', NOW() - INTERVAL 1 DAY)");
$db->exec("INSERT INTO tag_forum_map (client_id, forum_slug, name, target, state, seen_at) VALUES (1, 'tc-forum', 'TC forum', 'x:tc-forum', 'approved', NOW())");
tagsPrune($db, $cfg);
check('… and one that a tag of the forum leads to', $have('tc-forum'));

finish();
