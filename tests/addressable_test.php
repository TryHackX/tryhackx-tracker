<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$db = getDb();
$HASH = str_repeat('7e', 20);

$db->prepare('DELETE FROM whitelist WHERE info_hash = ?')->execute([$HASH]);
$db->prepare("INSERT INTO whitelist (info_hash, name, total_size, files_count, source, created_at, banned, content_status)
              VALUES (?, 'Addressable fixture', 4242, 2, 'admin', NOW(), 0, 'none')")->execute([$HASH]);
$wlId = (int)$db->lastInsertId();
$fi = $db->prepare('INSERT INTO whitelist_files (whitelist_id, path, size) VALUES (?, ?, ?)');
$fi->execute([$wlId, 'fixture/one.bin', 100]);
$fi->execute([$wlId, 'fixture/two.bin', 200]);

$byId = $db->prepare('SELECT * FROM whitelist WHERE id = ?');
$byId->execute([$wlId]);
$rowById = $byId->fetch();
$byHash = $db->prepare('SELECT * FROM whitelist WHERE info_hash = ? LIMIT 1');
$byHash->execute([$HASH]);
$rowByHash = $byHash->fetch();
check('the same row is reachable by id and by hash', $rowById && $rowByHash && (int)$rowById['id'] === (int)$rowByHash['id']);

$filesOf = function ($id) use ($db): array {
    $st = $db->prepare('SELECT path FROM whitelist_files WHERE whitelist_id = ? ORDER BY id');
    $st->execute([(int)$id]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
};
$viaId   = $filesOf($rowById['id'] ?? 0);
$viaHash = $filesOf($rowByHash['id'] ?? 0);
check('… and the file list follows the row, whichever way it was found',
    count($viaId) === 2 && $viaId === $viaHash, implode(',', $viaId) . ' | ' . implode(',', $viaHash));
check('… while the id the request did NOT send finds nothing, which is what the bug bound',
    $filesOf(0) === [], implode(',', $filesOf(0)));

$db->prepare('UPDATE whitelist SET banned = 1 WHERE info_hash = ?')->execute([$HASH]);
$infoSrc = (string)@file_get_contents($root . '/api/index_info.php');
check('the Info panel has no whitelist row of a banned torrent', indexInfoRows($db, getSettings($db, true), $HASH, true)[1] === null);
$filesSrc = (string)@file_get_contents($root . '/api/index_files.php');
check('… which is the filter api/index_files.php uses', str_contains($filesSrc, 'WL_SERVED_SQL') && str_contains(WL_SERVED_SQL, 'banned = 0'));

$res = indexSearchCatalogue($db, getSettings($db, true) + ['index_search_include_whitelist' => '1'],
    ['search' => 'Addressable fixture', 'include_whitelist' => true, 'per_page' => 25, 'page' => 1]);
$names = array_column($res['rows'] ?? [], 'name');
check('a banned row is not in the search results', !in_array('Addressable fixture', $names, true), implode(', ', $names));

$db->prepare('UPDATE whitelist SET banned = 0 WHERE info_hash = ?')->execute([$HASH]);
$res = indexSearchCatalogue($db, getSettings($db, true) + ['index_search_include_whitelist' => '1'],
    ['search' => 'Addressable fixture', 'include_whitelist' => true, 'per_page' => 25, 'page' => 1]);
$names = array_column($res['rows'] ?? [], 'name');
check('… and un-banning puts it back, so the test above is about `banned` and not about the fixture',
    in_array('Addressable fixture', $names, true), implode(', ', $names));

$postAt = strpos($infoSrc, "REQUEST_METHOD'] === 'POST'");
$gateAt = strpos($infoSrc, "\$canWl = userCan(");
check('the whitelist gate is computed BEFORE the refresh branch, not after it',
    $gateAt !== false && $postAt !== false && $gateAt < $postAt, "gate@$gateAt post@$postAt");

$shareTpls = '';
foreach (['/templates/pages/search.php', '/templates/partials/info_overlay.php',
          '/templates/pages/profile.php', '/templates/pages/account.php'] as $f) {
    $shareTpls .= (string)@file_get_contents($root . $f);
}
$searchTpl = (string)@file_get_contents($root . '/templates/pages/search.php');
$shareGates = substr_count($shareTpls, '$canShare') + substr_count($shareTpls, '$ioShare')
            + substr_count($shareTpls, "search_share_enabled");
check('the Share buttons are behind search_share_enabled', $shareGates >= 5, (string)$shareGates);
check('… including the one in the Info panel, wherever that panel is included',
      str_contains((string)@file_get_contents($root . '/templates/partials/info_overlay.php'), 'search_share_enabled'));
preg_match_all('/<\?php if \(\$canShare\): \?>(.*?)<\?php endif; \?>/s', $searchTpl, $blocks);
$inside = implode("
", $blocks[1] ?? []);
check('… and every block it guards holds only a Share button',
    $inside !== '' && !preg_match('/search-(input|table|form|body|pagination)/', $inside), $inside);

$css = (string)@file_get_contents($root . '/assets/css/shared.css');
check('what is hidden stays hidden, whatever display its class gives it: one rule, on every page, stronger than any class',
    str_contains($css, '[hidden] { display: none !important; }') && str_contains((string)@file_get_contents($root . '/templates/layout.php'), 'assets/css/shared.css'));

$db->prepare('DELETE FROM whitelist_files WHERE whitelist_id = ?')->execute([$wlId]);
$db->prepare('DELETE FROM whitelist WHERE info_hash = ?')->execute([$HASH]);
check('the fixture leaves nothing behind: its row and its two files are gone',
    (int)$db->query('SELECT COUNT(*) FROM whitelist_files WHERE whitelist_id = ' . (int)$wlId)->fetchColumn() === 0);

finish();
