<?php
const IPLIST_KINDS       = ['allow', 'block'];
const IPLIST_MODES       = ['hard', 'soft'];
const IPLIST_SOURCES     = ['manual', 'url'];
const IPLIST_TTL_MIN     = 15;
const IPLIST_TTL_MAX     = 43200;
const IPLIST_TTL_DEFAULT = 720;
const IPLIST_MAX_TOTAL   = 250000;
const IPLIST_MAX_ENTRIES = 100000;
const IPLIST_FETCH_MAX_BYTES = 8 * 1024 * 1024;
const IPLIST_FETCH_WIDEST4   = 7;
const IPLIST_FETCH_WIDEST6   = 16;
const IPLIST_FETCH_MAX_SHARE = 50;
const IPLIST_SHRINK_FROM     = 100;
const IPLIST_RETRY_MINUTES   = 60;

function ipListFamily(string $cidr): int {
    return str_contains(explode('/', $cidr)[0], ':') ? 6 : 4;
}

/** @return array{addr4:int,nets6:int} */
function ipListCoverage(array $entries): array {
    $addr4 = 0;
    $nets6 = 0;
    foreach ($entries as $c) {
        if (ipListFamily($c) === 6) { $nets6++; continue; }
        $bits = str_contains($c, '/') ? (int)explode('/', $c, 2)[1] : 32;
        if ($bits < 0 || $bits > 32) continue;
        $addr4 += 1 << (32 - $bits);
    }
    return ['addr4' => $addr4, 'nets6' => $nets6];
}

/** @return array{entries: list<string>, skipped: int, truncated: int} */
function ipListParse(string $text, int $cap = IPLIST_MAX_ENTRIES): array {
    $out = [];
    $seen = [];
    $skipped = 0;
    $truncated = 0;
    foreach (preg_split('/\R/', $text) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if ($line[0] === '#' || $line[0] === ';') continue;
        $line = trim(preg_split('/[\s,;#]/', $line, 2)[0]);
        if ($line === '') continue;
        if (!netlimitValidAddress($line)) { $skipped++; continue; }
        if (isset($seen[$line])) continue;
        if (count($out) >= $cap) { $truncated++; continue; }
        $seen[$line] = true;
        $out[] = $line;
    }
    return ['entries' => $out, 'skipped' => $skipped, 'truncated' => $truncated];
}

/**
 * @param list<string> $entries
 * @return list<string>
 */
function ipListMerge(array $entries): array {
    $keys = [];
    foreach ($entries as $i => $cidr) {
        $p = ipListPack($cidr);
        if ($p !== null) $keys[$i] = chr($p[2]) . ipListMask($p[0], $p[1], true) . chr($p[1]);
    }
    asort($keys, SORT_STRING);
    $kept = [];
    $last = '';
    foreach ($keys as $i => $key) {
        if ($last !== '' && $key[0] === $last[0]) {
            $bits = ord($last[-1]);
            if (ord($key[-1]) >= $bits && ipListMask(substr($key, 1, -1), $bits, true) === substr($last, 1, -1)) continue;
        }
        $last = $key;
        $kept[$i] = $entries[$i];
    }
    ksort($kept);
    return array_values($kept);
}

function ipListAll(PDO $db): array {
    try {
        $rows = $db->query(
            "SELECT l.*, (SELECT COUNT(*) FROM ip_list_entries e WHERE e.list_id = l.id) AS entries
               FROM ip_lists l ORDER BY l.kind, l.name")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
    foreach ($rows as &$r) {
        $r['id']       = (int)$r['id'];
        $r['enabled']  = (int)$r['enabled'] === 1;
        $r['entries']  = (int)$r['entries'];
        $r['ttl_minutes'] = (int)$r['ttl_minutes'];
        $r['addr4']    = (int)($r['addr4'] ?? 0);
        $r['nets6']    = (int)($r['nets6'] ?? 0);
    }
    return $rows;
}

function ipListFind(PDO $db, int $id): ?array {
    try {
        $st = $db->prepare("SELECT * FROM ip_lists WHERE id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

function ipListEntriesText(PDO $db, int $id): ?array {
    try {
        $st = $db->prepare("SELECT `text` FROM ip_list_sources WHERE list_id = ?");
        $st->execute([$id]);
        $src = $st->fetchColumn();
        if (is_string($src) && trim($src) !== '') return ['text' => $src, 'original' => true];
        $st = $db->prepare("SELECT cidr FROM ip_list_entries WHERE list_id = ?
                             ORDER BY family, INET6_ATON(SUBSTRING_INDEX(cidr, '/', 1)), cidr");
        $st->execute([$id]);
        return ['text' => implode("\n", $st->fetchAll(PDO::FETCH_COLUMN)), 'original' => false];
    } catch (\Throwable $e) {
        return null;
    }
}

/** @return array{allow4:list<string>,allow6:list<string>,hard4:list<string>,hard6:list<string>,soft4:list<string>,soft6:list<string>,total:int,truncated:int} */
function ipListEffective(PDO $db, array $cfg): array {
    $out = ['allow4' => [], 'allow6' => [], 'hard4' => [], 'hard6' => [],
            'soft4' => [], 'soft6' => [], 'total' => 0, 'truncated' => 0];

    foreach (netlimitTrusted($cfg) as $c) {
        $out[ipListFamily($c) === 6 ? 'allow6' : 'allow4'][] = $c;
    }
    $rows = $db->query(
        "SELECT l.kind, l.mode, e.cidr, e.family
           FROM ip_lists l JOIN ip_list_entries e ON e.list_id = l.id
          WHERE l.enabled = 1
          ORDER BY l.kind ASC, l.id ASC");
    while ($r = $rows->fetch(PDO::FETCH_ASSOC)) {
        if ($out['total'] >= IPLIST_MAX_TOTAL) { $out['truncated']++; continue; }
        $six = (int)$r['family'] === 6;
        if ($r['kind'] === 'allow')      $key = $six ? 'allow6' : 'allow4';
        elseif ($r['mode'] === 'hard')   $key = $six ? 'hard6'  : 'hard4';
        else                             $key = $six ? 'soft6'  : 'soft4';
        $out[$key][] = $r['cidr'];
        $out['total']++;
    }
    foreach (['allow4', 'allow6', 'hard4', 'hard6', 'soft4', 'soft6'] as $k) {
        $out[$k] = array_values(array_unique($out[$k]));
    }
    return $out;
}

function ipListMark(PDO $db, array $cfg): string {
    $lists = $db->query("SELECT id, kind, mode, addr4, nets6, updated_at, updated_at > NOW() - INTERVAL 2 SECOND AS new FROM ip_lists WHERE enabled = 1 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    return sha1((string)json_encode([$cfg['net_lists_enabled'] ?? '0', netlimitTrusted($cfg), netlimitBlocked($cfg), $lists, array_sum(array_column($lists, 'new')) ? microtime(true) : 0]));
}

function ipListCreate(PDO $db, array $in): array {
    $name = trim((string)($in['name'] ?? ''));
    $kind = (string)($in['kind'] ?? 'block');
    $mode = (string)($in['mode'] ?? 'hard');
    $src  = (string)($in['source'] ?? 'manual');
    $url  = trim((string)($in['url'] ?? ''));
    $ttl  = (int)($in['ttl_minutes'] ?? IPLIST_TTL_DEFAULT);

    if ($name === '' || mb_strlen($name) > 64)      return ['error' => __('api.iplist.name_required')];
    if (!in_array($kind, IPLIST_KINDS, true))       return ['error' => __('api.iplist.unknown_kind')];
    if (!in_array($mode, IPLIST_MODES, true))       return ['error' => __('api.iplist.unknown_mode')];
    if (!in_array($src, IPLIST_SOURCES, true))      return ['error' => __('api.iplist.unknown_source')];
    if ($src === 'url') {
        if (!preg_match('#^https?://#i', $url) || mb_strlen($url) > 500) {
            return ['error' => __('api.iplist.url_required')];
        }
    } else {
        $url = '';
    }
    $ttl = max(IPLIST_TTL_MIN, min(IPLIST_TTL_MAX, $ttl ?: IPLIST_TTL_DEFAULT));
    if ($kind === 'allow') $mode = 'hard';

    try {
        $st = $db->prepare("INSERT INTO ip_lists (name, kind, mode, source, url, ttl_minutes, enabled)
                            VALUES (?, ?, ?, ?, ?, ?, 1)");
        $st->execute([$name, $kind, $mode, $src, $url, $ttl]);
        return ['id' => (int)$db->lastInsertId()];
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) return ['error' => __('api.iplist.name_exists')];
        return ['error' => __('api.iplist.create_failed')];
    }
}

function ipListUpdate(PDO $db, int $id, array $in): array {
    $l = ipListFind($db, $id);
    if (!$l) return ['error' => __('api.iplist.no_such_list')];
    $isUrl = $l['source'] === 'url';
    $name = trim((string)($in['name'] ?? $l['name']));
    $kind = (string)($in['kind'] ?? $l['kind']);
    $mode = (string)($in['mode'] ?? $l['mode']);
    $url  = $isUrl ? trim((string)($in['url'] ?? $l['url'])) : (string)$l['url'];
    $ttl  = $isUrl ? (int)($in['ttl_minutes'] ?? $l['ttl_minutes']) : (int)$l['ttl_minutes'];

    if ($name === '' || mb_strlen($name) > 64)      return ['error' => __('api.iplist.name_required')];
    if (!in_array($kind, IPLIST_KINDS, true))       return ['error' => __('api.iplist.unknown_kind')];
    if (!in_array($mode, IPLIST_MODES, true))       return ['error' => __('api.iplist.unknown_mode')];
    if ($isUrl && (!preg_match('#^https?://#i', $url) || mb_strlen($url) > 500)) {
        return ['error' => __('api.iplist.url_required')];
    }
    $ttl = max(IPLIST_TTL_MIN, min(IPLIST_TTL_MAX, $ttl ?: IPLIST_TTL_DEFAULT));
    if ($kind === 'allow') $mode = 'hard';

    $enforce = $kind !== $l['kind'] || $mode !== $l['mode'];
    $refetch = $isUrl && $url !== (string)$l['url'];
    if (!$enforce && !$refetch && $name === $l['name'] && $ttl === (int)$l['ttl_minutes']) {
        return ['changed' => false, 'enforce' => false, 'refetch' => false];
    }
    try {
        $db->prepare("UPDATE ip_lists SET name = ?, kind = ?, mode = ?, url = ?, ttl_minutes = ?, updated_at = NOW()
                       WHERE id = ?")
           ->execute([$name, $kind, $mode, $url, $ttl, $id]);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) return ['error' => __('api.iplist.name_exists')];
        return ['error' => __('api.iplist.toggle_failed')];
    }
    return ['changed' => true, 'enforce' => $enforce, 'refetch' => $refetch];
}

function ipListSetEntries(PDO $db, int $id, string $text, bool $keepText = false): array {
    $p = ipListParse($text);
    if (!$p['entries']) return ['error' => __('api.iplist.no_entries')];
    $read = count($p['entries']);
    $p['entries'] = ipListMerge($p['entries']);
    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM ip_list_entries WHERE list_id = ?")->execute([$id]);
        foreach (array_chunk($p['entries'], 1000) as $chunk) {
            $args = [];
            foreach ($chunk as $c) array_push($args, $id, $c, ipListFamily($c));
            $db->prepare("INSERT IGNORE INTO ip_list_entries (list_id, cidr, family) VALUES " . implode(', ', array_fill(0, count($chunk), '(?, ?, ?)')))->execute($args);
        }
        $cov = ipListCoverage($p['entries']);
        $db->prepare("UPDATE ip_lists SET last_fetch_at = NOW(), last_error = ?, updated_at = NOW(),
                             addr4 = ?, nets6 = ? WHERE id = ?")
           ->execute([$p['truncated'] ? mb_substr(__('api.iplist.over_the_cap', ['n' => langNumber($p['truncated']), 'max' => langNumber(IPLIST_MAX_ENTRIES)]), 0, 190) : null,
                      $cov['addr4'], $cov['nets6'], $id]);
        if ($keepText) {
            $db->prepare("REPLACE INTO ip_list_sources (list_id, `text`, updated_at) VALUES (?, ?, NOW())")
               ->execute([$id, str_replace(["\r\n", "\r"], "\n", $text)]);
        }
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['error' => __('api.iplist.store_failed')];
    }
    return ['added' => count($p['entries']), 'skipped' => $p['skipped'], 'merged' => $read - count($p['entries']), 'truncated' => $p['truncated']];
}

function ipListToggle(PDO $db, int $id, bool $on): bool {
    try {
        $db->prepare("UPDATE ip_lists SET enabled = ?, updated_at = NOW() WHERE id = ?")->execute([$on ? 1 : 0, $id]);
        return true;
    } catch (\Throwable $e) { return false; }
}

function ipListDelete(PDO $db, int $id): bool {
    try {
        $db->beginTransaction();
        $db->prepare("DELETE FROM ip_list_entries WHERE list_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM ip_list_sources WHERE list_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM ip_lists WHERE id = ?")->execute([$id]);
        $db->commit();
        return true;
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return false;
    }
}

function ipListRefresh(PDO $db, int $id, bool $force = false, bool $anySize = false): array {
    $l = ipListFind($db, $id);
    if (!$l) return ['error' => __('api.iplist.no_such_list')];
    if ($l['source'] !== 'url') return ['error' => __('api.iplist.not_url_list')];

    $ttl = max(IPLIST_TTL_MIN, (int)$l['ttl_minutes']);
    $age = $l['last_fetch_at'] ? (time() - strtotime((string)$l['last_fetch_at'])) : PHP_INT_MAX;
    $tried = $l['last_error'] !== null && $l['last_try_at'] ? time() - strtotime((string)$l['last_try_at']) : PHP_INT_MAX;
    if (!$force && ($age < $ttl * 60 || $tried < min($ttl, IPLIST_RETRY_MINUTES) * 60)) return ['skipped' => true, 'age_s' => $age];

    if (!function_exists('curl_init')) return ['error' => __('api.iplist.curl_required')];
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $l['url'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => TRACKER_AGENT . ' ip-list',
        CURLOPT_NOPROGRESS => false,
        CURLOPT_PROGRESSFUNCTION => function ($c, $dt, $dn) { return $dn > IPLIST_FETCH_MAX_BYTES ? 1 : 0; },
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);

    $fail = null;
    if ($body === false)      $fail = __('api.iplist.fetch_failed', ['err' => $err]);
    elseif ($code !== 200)    $fail = 'HTTP ' . $code;
    elseif (trim((string)$body) === '') $fail = __('api.iplist.reply_empty');

    $extra = [];
    if ($fail === null) {
        $doubt = ipListFetchDoubt($db, $id, (string)$body, $anySize);
        if ($doubt !== null) { $fail = $doubt['error']; $extra = array_diff_key($doubt, ['error' => 1]); }
    }
    if ($fail === null) {
        $r = ipListSetEntries($db, $id, (string)$body);
        if (isset($r['error'])) $fail = $r['error'];
        else return ['added' => $r['added'], 'skipped_lines' => $r['skipped']] + $r;
    }
    try {
        $db->prepare("UPDATE ip_lists SET last_error = ?, last_try_at = NOW() WHERE id = ?")
           ->execute([mb_substr($fail, 0, 190), $id]);
    } catch (\Throwable $e) {
        error_log('[iplist] list #' . $id . ': its last error could not be recorded (' . $e->getMessage() . '); it was: ' . $fail);
    }
    return ['error' => $fail] + $extra;
}

function ipListFetchDoubt(PDO $db, int $id, string $body, bool $anySize): ?array {
    if (preg_match('/^(\xEF\xBB\xBF)?\s*</', $body)) return ['error' => __('api.iplist.reply_html')];
    $entries = ipListParse($body)['entries'];
    foreach ($entries as $cidr) {
        [, $bits, $len] = ipListPack($cidr);
        if ($bits < ($len === 4 ? IPLIST_FETCH_WIDEST4 : IPLIST_FETCH_WIDEST6)) return ['error' => __('api.iplist.reply_too_wide', ['range' => $cidr])];
    }
    $share = (int)round(ipListCoverage(ipListMerge($entries))['addr4'] / 2 ** 32 * 100);
    if ($share > IPLIST_FETCH_MAX_SHARE) return ['error' => __('api.iplist.reply_too_much', ['n' => $share])];
    if (!$anySize && $entries) {
        $st = $db->prepare("SELECT COUNT(*) FROM ip_list_entries WHERE list_id = ?");
        $st->execute([$id]);
        $had = (int)$st->fetchColumn();
        if ($had > IPLIST_SHRINK_FROM && count($entries) * 2 < $had) {
            return ['error' => __('api.iplist.reply_smaller', ['had' => langNumber($had), 'has' => langNumber(count($entries))]),
                    'needs' => 'smaller', 'had' => $had, 'has' => count($entries)];
        }
    }
    return null;
}

function ipListTick(PDO $db): array {
    $out = ['checked' => 0, 'refreshed' => 0, 'failed' => 0];
    foreach (ipListAll($db) as $l) {
        if ($l['source'] !== 'url' || !$l['enabled']) continue;
        $out['checked']++;
        $r = ipListRefresh($db, (int)$l['id']);
        if (isset($r['error'])) $out['failed']++;
        elseif (empty($r['skipped'])) $out['refreshed']++;
    }
    return $out;
}

function ipListPack(string $cidr): ?array {
    $addr = $cidr;
    $bits = null;
    if (str_contains($cidr, '/')) {
        [$addr, $b] = explode('/', $cidr, 2);
        if ($b === '' || !ctype_digit($b)) return null;
        $bits = (int)$b;
    }
    $bin = @inet_pton($addr);
    if ($bin === false) return null;
    $len = strlen($bin);
    $max = $len * 8;
    if ($bits === null) $bits = $max;
    if ($bits < 0 || $bits > $max) return null;
    return [$bin, $bits, $len];
}

function ipListMask(string $bin, int $bits, bool $whole = false): string {
    $bytes = intdiv($bits, 8);
    $rest = $bits % 8;
    $out = substr($bin, 0, $bytes);
    if ($rest !== 0) $out .= chr(ord($bin[$bytes]) & ((0xFF << (8 - $rest)) & 0xFF));
    return $whole ? str_pad($out, strlen($bin), "\0") : $out;
}

/**
 * @param list<string> $manual
 * @param list<string> $against
 * @return list<array{manual:string,covered_by:string}>
 */
function ipListOverlapsWith(array $manual, array $against, int $cap = 12): array {
    if (!$manual || !$against) return [];

    $packed = [];
    foreach ($manual as $m) {
        $p = ipListPack($m);
        if ($p !== null) $packed[] = [$m, $p];
    }
    if (!$packed) return [];

    $atPm = [];
    $byLen = [];
    $lens = [];
    $maxPm = [];
    foreach ($packed as [$m, $p]) {
        [$bin, $pm, $fam] = $p;
        $atPm[$fam][$pm][ipListMask($bin, $pm)] = $m;
        $lens[$fam][$pm] = true;
        $maxPm[$fam] = max($maxPm[$fam] ?? 0, $pm);
        for ($L = 0; $L <= $pm; $L++) {
            $byLen[$fam][$L][ipListMask($bin, $L)] = $m;
        }
    }
    foreach ($lens as $fam => $set) { $lens[$fam] = array_keys($set); sort($lens[$fam]); }

    $hits = [];
    $seen = [];
    $want = count($packed);
    foreach ($against as $b) {
        $pb = ipListPack($b);
        if ($pb === null) continue;
        [$bbin, $pbits, $fam] = $pb;
        if (!isset($atPm[$fam])) continue;

        $found = null;
        foreach ($lens[$fam] as $pm) {
            if ($pm > $pbits) break;
            $k = ipListMask($bbin, $pm);
            if (isset($atPm[$fam][$pm][$k])) { $found = $atPm[$fam][$pm][$k]; break; }
        }
        if ($found === null && $pbits <= ($maxPm[$fam] ?? -1) && isset($byLen[$fam][$pbits])) {
            $k = ipListMask($bbin, $pbits);
            if (isset($byLen[$fam][$pbits][$k])) $found = $byLen[$fam][$pbits][$k];
        }
        if ($found === null || isset($seen[$found])) continue;

        $seen[$found] = true;
        $hits[] = ['manual' => $found, 'covered_by' => $b];
        if (count($hits) >= $cap || count($seen) === $want) return $hits;
    }
    return $hits;
}

function ipListSurprises(PDO $db, array $cfg): array {
    [$trusted, $blocked] = [netlimitTrusted($cfg), netlimitBlocked($cfg)];
    if (!$trusted && !$blocked) return ['conflicts' => [], 'exceptions' => []];
    return answerKept('net_conflicts', ipListMark($db, $cfg), 3600, static function () use ($db, $cfg, $trusted, $blocked): array {
        $eff = ipListEffective($db, $cfg);
        return ['ok' => true, 'conflicts' => ipListOverlapsWith($trusted, array_merge($eff['hard4'], $eff['hard6'], $eff['soft4'], $eff['soft6'], $blocked)),
                'exceptions' => ipListOverlapsWith($blocked, array_merge($eff['allow4'], $eff['allow6']))];
    });
}

function ipListSetsFile(): string { return __DIR__ . '/../config/net_sets.txt'; }

function ipListsWaiting(array $cfg): bool { return (($cfg['net_lists_enabled'] ?? '0') === '1') && (($cfg['net_lists_dirty'] ?? '0') === '1'); }
function ipListsChanged(PDO $db): void { setSettings($db, ['net_lists_dirty' => '1']); }

/** @return array{path:string,lines:int,written:bool,truncated:int,stamp:string} */
function ipListWriteSetsFile(PDO $db, array $cfg): array {
    $mark = ipListMark($db, $cfg);
    $write = static fn(): array => ipListWriteSets($db, $cfg);
    $r = answerKept('net_sets', $mark, 3600, $write);
    clearstatcache(true, ipListSetsFile());
    return $r['cached'] && @filesize(ipListSetsFile()) !== $r['bytes'] ? answerKept('net_sets', $mark, 3600, $write, true) : $r;
}

function ipListWriteSets(PDO $db, array $cfg): array {
    $path = ipListSetsFile();
    $on   = (($cfg['net_lists_enabled'] ?? '0') === '1');
    $body = '';
    $n = 0;
    $over = 0;
    if ($on) {
        $eff = ipListEffective($db, $cfg);
        $over = $eff['truncated'];
        $manual = netlimitTrusted($cfg);
        $skip = array_flip($manual);
        $buf = [];
        foreach ([['allow4', 'allow'], ['allow6', 'allow'], ['hard4', 'block'],
                  ['hard6', 'block'], ['soft4', 'soft'], ['soft6', 'soft']] as [$k, $kind]) {
            foreach ($eff[$k] as $c) {
                if ($kind === 'allow' && isset($skip[$c])) continue;
                $buf[] = $kind . ' ' . $c;
                $n++;
            }
        }
        $body = $buf ? implode("\n", $buf) . "\n" : '';
    }
    $tmp = $path . '.tmp.' . getmypid();
    $ok = @file_put_contents($tmp, $body) !== false && @rename($tmp, $path);
    if (!$ok) @unlink($tmp);
    return ['ok' => $ok, 'path' => $path, 'lines' => $n, 'written' => (bool)$ok, 'truncated' => $over, 'stamp' => $ok ? md5($body) : '', 'bytes' => strlen($body)];
}

function ipListLoad(PDO $db, array $cfg, string $source, ?array $sets = null): array {
    $sets ??= ipListWriteSetsFile($db, $cfg);
    if (!$sets['written']) return ['ok' => false, 'error' => __('api.iplist.write_failed', ['file' => basename($sets['path'])]), 'sets' => $sets];
    [$pps, $burst, $port] = netlimitInForce($cfg);
    $r = netlimitApply($cfg, $pps, $burst, $port, false, $source);
    if ($r['ok']) setSettings($db, ['net_lists_stamp' => $sets['stamp']] + (($cfg['net_lists_enabled'] ?? '0') === '1' ? ['net_lists_dirty' => '0'] : []));
    return $r + ['sets' => $sets];
}

function ipListJanitor(PDO $db, array $cfg): array {
    $on = (($cfg['net_lists_enabled'] ?? '0') === '1');
    $out = ($on ? ipListTick($db) : ['checked' => 0, 'refreshed' => 0, 'failed' => 0]) + ['on' => $on, 'waiting' => ipListsWaiting($cfg), 'lines' => 0, 'loaded' => null, 'error' => null];
    if ($out['waiting'] || tunerBusy()) return $out;
    $cfg = getSettings($db, true);
    if (ipListsWaiting($cfg)) return $out;
    $sets = ipListWriteSetsFile($db, $cfg);
    $out['lines'] = $sets['lines'];
    if (!netlimitEnabled($cfg) || $sets['stamp'] === '' || $sets['stamp'] === (string)($cfg['net_lists_stamp'] ?? '')) return $out;
    $r = ipListLoad($db, $cfg, $on ? 'lists' : 'lists-off', $sets);
    return ['loaded' => (bool)$r['ok'], 'error' => $r['ok'] ? null : (string)($r['error'] ?? '?')] + $out;
}
