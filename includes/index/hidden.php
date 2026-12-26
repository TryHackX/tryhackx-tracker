<?php

const IDX_BLOCK_WORDS = "pthc\nhussyfan\nr@ygold\njailbait\nchild porn\nkiddie porn\nkiddy porn\nunderage porn\npedo\npedophile\npaedophile\npedofil"
    . "\nchristchurch shooting\nchristchurch mosque\nbrenton tarrant";

const IDX_BLOCK_MINOR = "loli\nlolicon\nshota\nshotacon\npreteen\nunderage\nlittle girl\nlittle girls\nyoung girl\nchild\nchildren\nkid\nkids"
    . "\n小学生\n中学生\n幼女\n萝莉\nロリ\n児童\n儿童\n未成年\nジュニアアイドル";

const IDX_BLOCK_ADULT = '/(?<![a-z0-9])(?:xxx|porn\w*|sex\w*|nude\w*|naked|hentai|nsfw|r-?18|fuck\w*|cum|creampie|blowjob|onlyfans|erotic\w*|18\+)(?![a-z0-9])'
    . '|エロ|成人|色情|無修正|无码|裸|做爱|性交|セックス/u';

const IDX_BLOCK_AGE = '/(?<![0-9])(?:[1-9]|1[0-7])\s?(?:yo|y\/o|yrs?\s?old|years?\s?old)(?![a-z])/u';

function indexBlockPattern(string $list): ?string {
    $alts = [];
    foreach (preg_split('/[\r\n,]+/', $list) ?: [] as $w) {
        $w = trim(mb_strtolower($w));
        if ($w === '' || mb_strlen($w) > 60) continue;
        $q = str_replace(' ', '[\s._-]*', preg_quote($w, '/'));
        $alts[] = preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $w) ? $q : '(?<![a-z0-9])' . $q . '(?![a-z0-9])';
    }
    return $alts ? '/' . implode('|', $alts) . '/u' : null;
}

function indexBlockMatch(array $cfg, string $name): ?string {
    if (($cfg['index_block_on'] ?? '1') !== '1' || $name === '') return null;
    static $memo = [];
    $alone = (string)($cfg['index_block_words'] ?? IDX_BLOCK_WORDS);
    $minor = (string)($cfg['index_block_minor'] ?? IDX_BLOCK_MINOR);
    $key = md5($alone . "\0" . $minor);
    $memo[$key] ??= [indexBlockPattern($alone), indexBlockPattern($minor)];
    [$a, $m] = $memo[$key];
    $n = mb_strtolower($name);
    if ($a !== null && preg_match($a, $n, $hit)) return trim($hit[0]);
    if ((($m !== null && preg_match($m, $n, $hit)) || preg_match(IDX_BLOCK_AGE, $n, $hit)) && preg_match(IDX_BLOCK_ADULT, $n)) return trim($hit[0]);
    return null;
}

function indexHiddenRows(PDO $db, array $cfg, array $rows): array {
    $hid = [];
    foreach ($rows as $r) if (indexBlockMatch($cfg, (string)($r['name'] ?? '')) !== null) $hid[strtolower((string)$r['info_hash'])] = true;
    if (!$hid || !schemaReady($db)) return $hid;
    $st = $db->prepare("SELECT info_hash FROM index_blocked WHERE allowed = 1 AND info_hash IN (" . implode(',', array_fill(0, count($hid), '?')) . ")");
    $st->execute(array_keys($hid));
    return array_diff_key($hid, array_flip($st->fetchAll(PDO::FETCH_COLUMN)));
}

function indexBlockSplit(PDO $db, array $rows): array {
    $cfg = $GLOBALS['cfg'] ?? [];
    if (!$rows || !schemaReady($db) || !($hidden = indexHiddenRows($db, $cfg, $rows))) return [$rows, []];
    $ins = $db->prepare("INSERT INTO index_blocked (info_hash, name, word, allowed, created_at) VALUES (?, ?, ?, 0, NOW())
                         ON DUPLICATE KEY UPDATE name = VALUES(name), word = VALUES(word)");
    $kept = [];
    $hid = [];
    foreach ($rows as $r) {
        $h = strtolower((string)$r['info_hash']);
        if (!isset($hidden[$h])) { $kept[] = $r; continue; }
        $ins->execute([$h, mb_substr((string)$r['name'], 0, 500), mb_substr((string)indexBlockMatch($cfg, (string)$r['name']), 0, 100)]);
        $hid[] = $h;
    }
    return [$kept, $hid];
}

function indexCatalogShow(PDO $db, array $cfg, array $hashes): void {
    indexCatalogSync($db, $hashes, false);
    if (factsMode($cfg) !== 'desc_name') return;
    $st = $db->prepare('SELECT info_hash, name FROM index_catalog WHERE info_hash IN (' . implode(',', array_fill(0, count($hashes), '?')) . ')');
    $st->execute($hashes);
    factsNameStore($db, $st->fetchAll(PDO::FETCH_ASSOC));
}

function indexBlockedRefresh(PDO $db, array $cfg): void {
    if (!schemaReady($db)) return;
    $words = md5(json_encode([$cfg['index_block_on'] ?? '1', $cfg['index_block_words'] ?? IDX_BLOCK_WORDS, $cfg['index_block_minor'] ?? IDX_BLOCK_MINOR]));
    $was = indexStateRead()['block_words'];
    if ($was === $words) return;
    $rows = $db->query('SELECT info_hash, name FROM index_blocked WHERE allowed = 0')->fetchAll(PDO::FETCH_ASSOC);
    $free = array_diff(array_map('strtolower', array_column($rows, 'info_hash')), array_map('strval', array_keys(indexHiddenRows($db, $cfg, $rows))));
    foreach (array_chunk(array_values($free), 2000) as $chunk) {
        $db->prepare('DELETE FROM index_blocked WHERE allowed = 0 AND info_hash IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')')->execute($chunk);
        indexCatalogShow($db, $cfg, $chunk);
    }
    indexStateUpdate(static function (array &$s) use ($words, $was): bool {
        $s['block_words'] = $words;
        if ($was !== null) [$s['catalog_cursor'], $s['catalog_hurry']] = ['', true];
        return true;
    });
}

function indexBlockedTick(PDO $db): void {
    if (!schemaReady($db)) return;
    $db->exec("DELETE b FROM index_blocked b LEFT JOIN index_hashes h ON h.info_hash = b.info_hash WHERE h.info_hash IS NULL");
}

function indexBlockedList(PDO $db, bool $allowed, int $page): array {
    if (!schemaReady($db)) return ['rows' => [], 'total' => 0, 'other' => 0, 'page' => 1, 'pages' => 1];
    $per = 50;
    $st = $db->prepare("SELECT COUNT(*) FROM index_blocked WHERE allowed = ?");
    $st->execute([$allowed ? 1 : 0]);
    $total = (int)$st->fetchColumn();
    $st->execute([$allowed ? 0 : 1]);
    $other = (int)$st->fetchColumn();
    $pages = max(1, (int)ceil($total / $per));
    $page = max(1, min($pages, $page));
    $st = $db->prepare("SELECT b.info_hash, b.name, b.word, b.created_at FROM index_blocked b WHERE b.allowed = ?
                         ORDER BY b.created_at DESC, b.info_hash LIMIT $per OFFSET " . (($page - 1) * $per));
    $st->execute([$allowed ? 1 : 0]);
    return ['rows' => $st->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'other' => $other, 'page' => $page, 'pages' => $pages];
}

function indexBlockedAction(PDO $db, array $cfg, string $op, array $hashes): array {
    $hashes = array_values(array_unique(array_filter(array_map(fn($h) => strtolower(trim((string)$h)), $hashes), fn($h) => preg_match('/^[0-9a-f]{40}$/', $h) === 1)));
    if (!$hashes || count($hashes) > 200 || !schemaReady($db)) return ['ok' => false, 'error' => 'invalid'];
    $in = implode(',', array_fill(0, count($hashes), '?'));
    if ($op === 'allow') {
        $db->prepare("UPDATE index_blocked SET allowed = 1 WHERE info_hash IN ($in)")->execute($hashes);
        indexCatalogShow($db, $cfg, $hashes);
        return ['ok' => true, 'n' => count($hashes)];
    }
    if ($op === 'unallow') {
        $db->prepare("UPDATE index_blocked SET allowed = 0 WHERE info_hash IN ($in)")->execute($hashes);
        indexCatalogForget($db, $hashes);
        return ['ok' => true, 'n' => count($hashes)];
    }
    if ($op === 'ban') {
        $st = $db->prepare("SELECT info_hash, word FROM index_blocked WHERE info_hash IN ($in)");
        $st->execute($hashes);
        $why = array_map(static fn(string $word): array => ['reason' => 'Hidden name: ' . $word], $st->fetchAll(PDO::FETCH_KEY_PAIR));
        if (!$why) return ['ok' => false, 'error' => 'invalid'];
        $r = trackerBlockHashes($db, $cfg, array_map('strval', array_keys($why)), ['source' => 'admin'], $why);
        if (!$r['ok']) return ['ok' => false, 'error' => $r['problem']];
        $db->prepare("DELETE FROM index_blocked WHERE info_hash IN ($in)")->execute($hashes);
        return ['ok' => true, 'n' => count($why), 'warning' => $r['warning']];
    }
    return ['ok' => false, 'error' => 'invalid'];
}
