<?php
require_once __DIR__ . '/content.php';
require_once __DIR__ . '/index.php';

function hashCheckGates(PDO $db, array $cfg): array {
    $indexOn = indexEnabled($cfg);
    return [
        'seen'       => $indexOn && ($cfg['index_search_enabled'] ?? '1') === '1' && userCan($db, $cfg, 'index.browse'),
        'registered' => userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1',
        'content'    => userCan($db, $cfg, 'content.view'),
    ];
}

function hashCheckLookup(PDO $db, array $cfg, string $hash, ?array $gates = null): array {
    $hash = strtolower($hash);
    $gates = ($gates ?? hashCheckGates($db, $cfg)) + ['seen' => false, 'registered' => false, 'content' => false];
    $out = [
        'hash'       => $hash,
        'mode'       => trackerMode($cfg),
        'banned'     => null,
        'registered' => null,
        'seen'       => null,
        'meta'       => ['status' => 'none', 'source' => null, 'name' => null],
        'files'      => ['fetched' => 0, 'total' => null],
        'known'      => false,
    ];

    $st = $db->prepare("SELECT reason, source, created_at FROM banned_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    if ($b = $st->fetch(PDO::FETCH_ASSOC)) {
        $out['banned'] = ['since' => $b['created_at'], 'source' => $b['source']];
    }

    $st = $db->prepare(
        "SELECT name, banned, review_status, probe_status, content_status, meta_status, files_count, created_at
           FROM whitelist WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    $w = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    $st = $db->prepare(
        "SELECT name, first_seen, last_seen, seen_count, last_seeders, last_leechers, meta_status, files_count
           FROM index_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    $i = $st->fetch(PDO::FETCH_ASSOC) ?: null;

    $out['known'] = $out['banned'] !== null || $w !== null || $i !== null;

    if ($w !== null && $gates['registered']) {
        $out['registered'] = [
            'state'   => whitelistStateOf($w),
            'since'   => $w['created_at'],
            'name'    => $w['name'] !== null && $w['name'] !== '' ? $w['name'] : null,
            'content' => (string)($w['content_status'] ?? 'none'),
        ];
        $out['meta'] = ['status' => (string)$w['meta_status'], 'source' => 'whitelist', 'name' => $out['registered']['name']];
        $out['files']['total'] = $w['files_count'] !== null ? (int)$w['files_count'] : null;
    }

    if ($i !== null && $gates['seen']) {
        $name = $i['name'] !== null && $i['name'] !== '' && !indexHiddenRows($db, $cfg, [['info_hash' => $hash, 'name' => $i['name']]]) ? $i['name'] : null;
        $out['seen'] = [
            'first'    => $i['first_seen'],
            'last'     => $i['last_seen'],
            'times'    => (int)$i['seen_count'],
            'seeders'  => (int)$i['last_seeders'],
            'leechers' => (int)$i['last_leechers'],
            'name'     => $name,
        ];
        $out['meta'] = ['status' => (string)$i['meta_status'], 'source' => 'index',
                        'name' => $name ?? ($out['meta']['name'] ?? null)];
        if ($i['files_count'] !== null) $out['files']['total'] = (int)$i['files_count'];

        $st = $db->prepare("SELECT COUNT(*), COALESCE(SUM(" . FILES_PAD_SQL . "), 0) FROM index_files WHERE info_hash = ?");
        $st->execute([$hash]);
        [$stored, $pads] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
        $out['files']['fetched'] = $stored - $pads;
        if (isset($out['files']['total'])) $out['files']['total'] = max(0, $out['files']['total'] - $pads);
    }

    $out['content'] = null;
    if ($gates['content']) {
        $rec = contentRecordFor($db, $hash);
        if ($rec !== null && ($rec['content_status'] ?? 'none') !== 'none'
            && ($rec['kind'] !== 'wl' || $gates['registered'])) {
            $out['content'] = ['status' => (string)$rec['content_status'], 'kind' => $rec['kind']];
        }
    }

    $withheld = [];
    foreach (['registered', 'seen', 'content'] as $k) if (!$gates[$k]) $withheld[] = $k;
    $out['withheld'] = $withheld;
    return $out;
}
