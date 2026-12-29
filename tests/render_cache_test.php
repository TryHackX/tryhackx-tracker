<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
$base = ['desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1', 'desc_allow_flarum' => '1', 'desc_max_chars' => '4000', 'desc_max_images' => '3', 'desc_max_links' => '10',
         'site_url' => 'https://tracker.test/', 'link_trusted_domains' => ''];

$long = str_repeat("[b]Long[/b] description line with words.\n", 600);
$c1 = richtextRenderCached($db, $long, 'bbcode', ['rt_magnet_uri' => '1'] + $base, true);
$rows1 = (int)$db->query("SELECT COUNT(*) FROM render_cache")->fetchColumn();
$c2 = richtextRenderCached($db, $long, 'bbcode', ['rt_magnet_uri' => '1'] + $base, true);
$c3 = richtextRenderCached($db, $long, 'bbcode', ['rt_magnet_uri' => '1'] + $base, false);
$c4 = richtextRenderCached($db, $long, 'bbcode', ['rt_magnet_uri' => '0'] + $base, true);
check('render cache: a long description is kept once and read back the same',
      $rows1 === 1 && $c1 === $c2 && $c1 === richtextRender($long, 'bbcode', ['rt_magnet_uri' => '1'] + $base, true));
check('… a guest, and a reader without magnets, are kept apart', (int)$db->query("SELECT COUNT(*) FROM render_cache")->fetchColumn() === 3);
richtextRenderCached($db, 'short', 'bbcode', $base, true);
check('… a short one is never kept', (int)$db->query("SELECT COUNT(*) FROM render_cache")->fetchColumn() === 3);
$db->exec("UPDATE render_cache SET used_at = NOW() - INTERVAL 30 DAY");
check('… and the janitor drops what nobody read for two weeks', richtextCachePrune($db) === 3);

finish();
