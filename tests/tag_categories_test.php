<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();

$hash = str_repeat('d1', 20);
$db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status) VALUES (?, 'Quolbex Fixture', 'done')")->execute([$hash]);
$db->prepare("INSERT INTO tags (slug, name, status, origin, created_at) VALUES ('tc-count', 'TC count', 'approved', 'member', NOW())")->execute();
tagsAttach($db, $cfg, $hash, 'x:tc-count', null, TAG_ORIGIN_MEMBER, true);
tagsCount($db, 'x:tc-count');
$uses = fn() => (int)$db->query("SELECT uses FROM tags WHERE slug = 'tc-count'")->fetchColumn();
$u1 = $uses();
tagsDetach($db, $hash, 'x:tc-count', null, true);
tagsCount($db, 'x:tc-count');
check('a tag\'s count changes the moment it is added or taken off', $u1 === 1 && $uses() === 0, $u1 . ' / ' . $uses());

tagsSeedBase($db);
tagsCatSeed($db);
$cats = array_column(tagsCatList($db, true), null, 'slug');
$catOf = fn(string $slug) => $db->query("SELECT c.slug FROM tags t JOIN tag_categories c ON c.id = t.category_id WHERE t.slug = " . $db->quote($slug))->fetchColumn();
check('built-in groups and starter categories, the base tags in them', isset($cats['language'], $cats['resolution'], $cats['release'], $cats['platform'])
      && $cats['language']['grp'] === 'l' && $catOf('lektor-ivo') === 'language' && $catOf('netflix') === 'platform' && $catOf('extended') === 'release',
      json_encode(array_keys($cats)));
check('… a built-in group is named like the group, a starter in the reader\'s language', $cats['language']['l'] === __('js.filters.t_l') && $cats['release']['l'] === 'Release');
$add = tagsCatAction($db, 'cat_add', ['name' => 'Films', 'color' => '#ff0000'], null);
$dup = tagsCatAction($db, 'cat_add', ['name' => 'Films'], null);
$kid = (int)($add['id'] ?? 0);
$db->prepare("INSERT INTO tags (slug, name, status, origin, created_at) VALUES ('tc-mine', 'TC mine', 'approved', 'member', NOW())")->execute();
$tid = (int)$db->query("SELECT id FROM tags WHERE slug = 'tc-mine'")->fetchColumn();
tagsCatAction($db, 'cat_assign', ['ids' => [$tid], 'category' => $kid], null);
$before = array_column(tagsCatList($db, true), 'id');
tagsCatAction($db, 'cat_move', ['id' => $kid, 'dir' => -1], null);
$after = array_column(tagsCatList($db, true), 'id');
check('categories: added once, a tag moved into one, the order changed', !empty($add['ok']) && ($dup['error'] ?? '') === 'cat_exists' && $catOf('tc-mine') === 'films'
      && array_search($kid, $after, true) === array_search($kid, $before, true) - 1);
$grpId = (int)$cats['language']['id'];
check('… a built-in group cannot be deleted, a category can, its tags stay', (tagsCatAction($db, 'cat_delete', ['id' => $grpId], null)['error'] ?? '') === 'forbidden'
      && !empty(tagsCatAction($db, 'cat_delete', ['id' => $kid], null)['ok']) && $catOf('tc-mine') === false
      && (int)$db->query("SELECT COUNT(*) FROM tags WHERE slug = 'tc-mine'")->fetchColumn() === 1);
[$ua, $ub] = [testAccount('tc_ann'), testAccount('tc_bob')];
$s1 = tagsCatSuggest($db, 'x:tc-mine', '', 'New ones', $ua, false);
$open = $db->query("SELECT id, new_name FROM tag_cat_suggestions WHERE tag_slug = 'tc-mine' AND status = 'open'")->fetch(PDO::FETCH_ASSOC);
$acc = $open ? tagsCatAction($db, 'sugg_accept', ['id' => (int)$open['id']], null) : [];
check('a member\'s suggestion waits; accepting a new name makes the category and moves the tag', !empty($s1['ok']) && empty($s1['direct']) && ($open['new_name'] ?? '') === 'New ones'
      && !empty($acc['ok']) && $catOf('tc-mine') === 'new-ones');
$s2 = tagsCatSuggest($db, 'x:tc-mine', 'release', '', $ub, true);
check('… a moderator\'s choice applies at once', !empty($s2['direct']) && $catOf('tc-mine') === 'release');
$ask = static fn(array $given, array $body): array => testRoute('tag_cat_suggest', ['cfg' => ['users_enabled' => '1', 'tags_enabled' => '1'], 'body' => $body] + $given);
$db->prepare("INSERT INTO user_group_members (user_id, group_id, granted_at) SELECT ?, id, NOW() FROM user_groups WHERE slug = 'moderator'")->execute([$ub]);
$said = [$ask([], ['tag' => 'x:tc-count', 'category' => 'release']), $ask(['as' => $ua], ['tag' => 'x:tc-count', 'category' => 'release']), $ask(['as' => $ub], ['tag' => 'x:tc-mine', 'category' => 'language'])];
check('… and from the page: a guest is sent to sign in, a member waits, a moderator decides', array_column($said, 'code') === [401, 200, 200]
      && $said[1]['json']['direct'] === false && $said[2]['json']['direct'] === true && $catOf('tc-mine') === 'language', json_encode(array_column($said, 'text')));
$page = testRoute('admin/tag_cats', ['panel' => true])['json'] ?? [];
check('the panel shows what waits, and who asked for it', !empty($page['manage']) && array_intersect_key($page['suggestions'][0] ?? [], ['tag' => 1, 'cat' => 1, 'who' => 1]) === ['tag' => 'x:tc-count', 'cat' => 'Release', 'who' => 'tc_ann'],
      json_encode($page['suggestions'] ?? $page));
$db->exec("UPDATE tags SET category_id = " . $cats['release']['id'] . " WHERE slug = 'tc-mine'");
$db->exec("UPDATE tags SET uses = 4 WHERE slug = 'tc-mine'");
$x = array_values(array_filter(factsCatalog(['facts_counts' => json_encode(['n' => []])] + $cfg, $db), fn($c) => $c['id'] === 'x:tc-mine'));
check('the filters get people\'s tags with their category', ($x[0]['k'] ?? '') === 'release' && ($x[0]['kl'] ?? '') === 'Release' && ($x[0]['n'] ?? 0) === 4, json_encode($x));

check('the most popular block: a setting from 0 to 500', tagsPopularMax(['tags_popular_max' => '900']) === 500 && tagsPopularMax(['tags_popular_max' => '0']) === 0 && tagsPopularMax([]) === 100);

$mk = $db->prepare("INSERT INTO tags (slug, name, status, origin, hidden, created_at) VALUES (?, ?, ?, 'member', ?, NOW() - INTERVAL ? MINUTE)");
$catId = fn(string $slug) => (int)$db->query("SELECT id FROM tag_categories WHERE slug = " . $db->quote($slug))->fetchColumn();
foreach ([['tc-sa', 'TC S b', 'approved', 0, 60], ['tc-sb', 'TC S a', 'pending', 0, 60], ['tc-sc', 'TC S c', 'rejected', 0, 60]] as $t) $mk->execute($t);
$db->prepare("UPDATE tags SET category_id = ? WHERE slug = 'tc-sa'")->execute([$catId('language')]);
$db->prepare("UPDATE tags SET category_id = ? WHERE slug = 'tc-sc'")->execute([$catId('release')]);
$order = fn(string $sort) => array_column(tagsAdminList($db, ['q' => 'TC S', 'sort' => $sort, 'per_page' => 50])['rows'], 'slug');
check('the tags\' table sorts by any column, by several at once, and ignores what it does not know',
      $order('name:asc') === ['tc-sb', 'tc-sa', 'tc-sc'] && $order('name:desc') === ['tc-sc', 'tc-sa', 'tc-sb']
      && $order('status:desc,name:asc') === ['tc-sc', 'tc-sb', 'tc-sa'] && $order('cat:asc') === ['tc-sa', 'tc-sc', 'tc-sb']
      && $order("bogus:asc,name';--") === $order('uses:desc'),
      json_encode([$order('name:asc'), $order('status:desc,name:asc'), $order('cat:asc')]));

$g1 = tagsGroupAction($db, 'grp_add', ['name' => 'Kinds', 'pinned' => 1]);
$dupG = tagsGroupAction($db, 'grp_add', ['name' => 'Kinds']);
$k = tagsCatAction($db, 'cat_add', ['name' => 'Cartoons'], null);
$kid = (int)($k['id'] ?? 0);
$gid = (int)($g1['id'] ?? 0);
$in1 = tagsGroupAction($db, 'cat_group', ['id' => $kid, 'group' => $gid]);
$inSys = tagsGroupAction($db, 'cat_group', ['id' => $catId('language'), 'group' => $gid]);
check('groups of categories: added once, a category put in one, a built-in group cannot be', !empty($g1['ok']) && ($dupG['error'] ?? '') === 'grp_exists'
      && ($in1['n'] ?? 0) === 1 && ($inSys['n'] ?? 1) === 0, json_encode([$g1, $dupG, $in1, $inSys]));
$mk->execute(['tc-g', 'TC grouped', 'approved', 0, 60]);
$db->prepare("UPDATE tags SET category_id = ?, uses = 3 WHERE slug = 'tc-g'")->execute([$kid]);
$entry = fn() => array_values(array_filter(tagsCatalog($db, 5000), fn($c) => $c['id'] === 'x:tc-g'))[0] ?? [];
$e1 = $entry();
tagsGroupAction($db, 'grp_save', ['id' => $gid, 'pinned' => 0]);
$e2 = $entry();
check('… the filters get a tag\'s group with its category, and whether the group has a card of its own', ($e1['k'] ?? '') === 'cartoons' && ($e1['p'] ?? '') === 'kinds'
      && ($e1['pl'] ?? '') === 'Kinds' && ($e1['pp'] ?? null) === 1 && ($e2['pp'] ?? null) === 0, json_encode([$e1, $e2]));
$g2 = tagsGroupAction($db, 'grp_add', ['name' => 'Second']);
$before = array_column(tagsGroupList($db), 'slug');
tagsGroupAction($db, 'grp_move', ['id' => (int)($g2['id'] ?? 0), 'dir' => -1]);
$after = array_column(tagsGroupList($db), 'slug');
$ren = tagsGroupAction($db, 'grp_save', ['id' => $gid, 'name' => 'Kinds renamed']);
check('… moved, renamed', array_search('second', $after, true) === array_search('second', $before, true) - 1 && !empty($ren['ok'])
      && (string)$db->query("SELECT name FROM tag_cat_groups WHERE id = $gid")->fetchColumn() === 'Kinds renamed', json_encode([$before, $after]));
$del = tagsGroupAction($db, 'grp_delete', ['id' => $gid]);
check('… deleted, its categories stay without a group', !empty($del['ok']) && isset(tagsCatAdmin($db)['groups'])
      && (int)$db->query("SELECT COUNT(*) FROM tag_categories WHERE id = $kid AND group_id IS NULL")->fetchColumn() === 1);

finish();
