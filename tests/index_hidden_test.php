<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();

$bc = ['index_block_on' => '1'];
check('hidden names: alone, or a word about minors together with an adult one',
      indexBlockMatch($bc, 'pthc thing') === 'pthc' && indexBlockMatch($bc, 'girl 14yo nude') === '14yo' && indexBlockMatch($bc, 'Loli hentai pack') === 'loli'
      && indexBlockMatch($bc, 'Kids (1995) 1080p') === null && indexBlockMatch($bc, 'Sex Education S04') === null && indexBlockMatch($bc, 'Lolita (1997)') === null
      && indexBlockMatch(['index_block_on' => '0'], 'pthc') === null);
$bh = str_repeat('d3', 20);
[$kept, $hid] = indexBlockSplit($db, [['info_hash' => $bh, 'name' => 'pthc sample'], ['info_hash' => str_repeat('d1', 20), 'name' => 'Fine name']]);
$db->prepare("UPDATE index_blocked SET allowed = 1 WHERE info_hash = ?")->execute([$bh]);
[$kept2, $hid2] = indexBlockSplit($db, [['info_hash' => $bh, 'name' => 'pthc sample']]);
check('… kept out of the catalogue and listed, until allowed back', count($kept) === 1 && $hid === [$bh] && count($kept2) === 1 && $hid2 === []
      && (int)$db->query("SELECT COUNT(*) FROM index_blocked WHERE info_hash = " . $db->quote($bh))->fetchColumn() === 1);
$db->prepare("DELETE FROM index_blocked WHERE info_hash = ?")->execute([$bh]);
$db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at) VALUES (?, 'pthc sample', 'done', NOW())")->execute([$bh]);
$ways = [
    'by hand'       => fn() => indexCatalogSync($db, [$bh]),
    'a poll'        => fn() => indexCatalogSync($db, [$bh], false),
    'a new name'    => function () use ($db): void {
        indexStateUpdate(function (array &$s) use ($db) { $s['catalog_recent_from'] = $db->query('SELECT NOW()')->fetchColumn(); return true; });
        indexCatalogSyncRecent($db);
    },
    'the whole walk' => fn() => testCatalogue($db),
];
$let = [];
foreach ($ways as $name => $do) {
    $db->prepare("INSERT INTO index_catalog (info_hash, name, last_seen) VALUES (?, 'pthc sample', NOW())")->execute([$bh]);
    $do();
    if ($db->query("SELECT COUNT(*) FROM index_catalog WHERE info_hash = " . $db->quote($bh))->fetchColumn()) $let[] = $name;
    $db->prepare("DELETE FROM index_catalog WHERE info_hash = ?")->execute([$bh]);
}
check('… on every way into the catalogue', $let === [], implode(', ', $let));

finish();
