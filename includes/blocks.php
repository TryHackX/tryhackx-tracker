<?php

const BAN_NOTE_WAITING         = 'the hash was banned (the text was waiting)';
const BAN_NOTE_PUBLISHED       = 'the hash was banned (the text was published)';

const BAN_REASONS = [
    '~^Block request #(?<n>\d+) accepted$~'          => 'appeal',
    '~^Torrent report #(?<n>\d+)(?:: (?<why>.*))?$~s' => 'report',
    '~^API report #(?<n>\d+) \((?<who>.*)\)$~s'      => 'api',
    '~^Hidden name: (?<word>.*)$~s'                  => 'name',
    '~^Imported from blacklist file$~'               => 'import',
    '~^Banned from admin panel$~'                    => '',
];

function isHashBanned(PDO $db, string $hash): bool {
    $st = $db->prepare("SELECT 1 FROM banned_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([strtolower($hash)]);
    return (bool)$st->fetchColumn();
}

function banReasonText(?string $reason): ?string {
    foreach (BAN_REASONS as $pattern => $key) {
        if (!preg_match($pattern, (string)$reason, $m)) continue;
        return $key === '' ? null : __('api.ban.why_' . $key, $m) . (($m['why'] ?? '') !== '' ? ': ' . $m['why'] : '');
    }
    return $reason;
}

function contentNoteText(?string $note): ?string {
    $known = [BAN_NOTE_WAITING => 'waiting', BAN_NOTE_PUBLISHED => 'published', 'the hash was banned' => 'waiting', CONTENT_WITHDRAWN_NOTE => 'withdrawn'];
    return isset($known[(string)$note]) ? __('api.content.note_' . $known[(string)$note]) : $note;
}

function whitelistBan(PDO $db, array $cfg, array $hashes, array $ctx = [], array $each = []): array {
    $hashes = array_values(array_unique(array_filter(array_map('strtolower', $hashes), 'isValidInfoHash')));
    $out = ['banned' => 0, 'affected' => 0, 'list' => null, 'reload' => null];
    if (!$hashes) return $out;
    $src = in_array($ctx['source'] ?? '', ['report', 'appeal', 'admin', 'import'], true) ? $ctx['source'] : 'admin';
    foreach (array_chunk($hashes, 1000) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $have = $db->prepare("SELECT COUNT(*) FROM banned_hashes WHERE info_hash IN ($ph)");
        $have->execute($chunk);
        $out['banned'] += count($chunk) - (int)$have->fetchColumn();
        $names = $db->prepare("SELECT info_hash, name FROM index_hashes WHERE info_hash IN ($ph) AND name <> ''
                               UNION ALL SELECT info_hash, name FROM whitelist WHERE info_hash IN ($ph) AND name <> ''");
        $names->execute(array_merge($chunk, $chunk));
        $names = $names->fetchAll(PDO::FETCH_KEY_PAIR);

        $rows = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?)'));
        $args = [];
        foreach ($chunk as $h) {
            $one = ($each[$h] ?? []) + $ctx;
            array_push($args, $h, mb_substr((string)($one['reason'] ?? ''), 0, 255) ?: null, $src,
                       isset($one['source_id']) ? (int)$one['source_id'] : null, isset($names[$h]) ? mb_substr((string)$names[$h], 0, 255) : null);
        }
        $db->prepare("INSERT INTO banned_hashes (info_hash, reason, source, source_id, name) VALUES $rows
                      ON DUPLICATE KEY UPDATE reason = COALESCE(VALUES(reason), reason), source = VALUES(source),
                                              source_id = VALUES(source_id), name = COALESCE(VALUES(name), name)")
           ->execute($args);
    }
    foreach (array_chunk($hashes, WL_SQL_IN_CHUNK) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("UPDATE whitelist SET banned = 1 WHERE banned = 0 AND info_hash IN ($ph)");
        $st->execute($chunk);
        $out['affected'] += $st->rowCount();
        if ($st->rowCount() > 0) banPicturesTouch($db, $cfg, 'wl', "SELECT id FROM whitelist WHERE description IS NOT NULL AND info_hash IN ($ph)", $chunk);
        banTexts($db, $cfg, $chunk, true);
    }
    require_once __DIR__ . '/index.php';
    indexDelete($db, $hashes);
    if ($out['affected'] > 0 && trackerMode($cfg) === 'whitelist') {
        $out['list'] = whitelistRegenerate($db, $cfg);
        whitelistMarkDirty(true);
        $out['reload'] = whitelistMaybeReload($cfg);
    }
    return $out;
}

function banPicturesTouch(PDO $db, array $cfg, string $src, string $sql, array $args): void {
    $ids = $db->prepare($sql);
    $ids->execute($args);
    foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) imagesRefsTouch($db, $cfg, $src, (string)$id);
}

function banTexts(PDO $db, array $cfg, array $hashes, bool $hide): void {
    $ph = implode(',', array_fill(0, count($hashes), '?'));
    foreach ([['wl', 'whitelist', 'content_status', 'content_rejected_note', 'content_reviewed_at'],
              ['idx', 'hash_content', 'content_status', 'content_rejected_note', 'content_reviewed_at'],
              ['edit', 'wl_content_edits', 'status', 'note', 'reviewed_at']] as [$src, $table, $status, $note, $at]) {
        foreach ($src === 'idx' ? ['pending' => BAN_NOTE_WAITING, 'approved' => BAN_NOTE_PUBLISHED] : ['pending' => BAN_NOTE_WAITING] as $was => $why) {
            try {
                $find = $db->prepare($hide ? "SELECT id FROM `$table` WHERE `$status` = ? AND info_hash IN ($ph)"
                                           : "SELECT id FROM `$table` WHERE `$status` = 'rejected' AND (`$note` = ?" . ($was === 'pending' ? " OR `$note` = 'the hash was banned'" : '') . ") AND info_hash IN ($ph)");
                $find->execute(array_merge([$hide ? $was : $why], $hashes));
                $ids = $find->fetchAll(PDO::FETCH_COLUMN);
                if (!$ids) continue;
                $in = implode(',', array_map('intval', $ids));
                $when = $was === 'approved' ? '' : ", `$at` = " . ($hide ? 'NOW()' : 'NULL');
                $db->prepare("UPDATE `$table` SET `$status` = ?, `$note` = ?$when WHERE id IN ($in)")->execute($hide ? ['rejected', $why] : [$was, null]);
                foreach ($ids as $id) imagesRefsTouch($db, $cfg, $src, (string)$id);
            } catch (\Throwable $e) {
                error_log('[whitelist] the texts of a banned torrent (' . $table . '): ' . $e->getMessage());
            }
        }
    }
}

function whitelistUnban(PDO $db, array $cfg, string $hash): bool {
    $hash = strtolower($hash);
    if (!isValidInfoHash($hash)) return false;
    $db->prepare("DELETE FROM banned_hashes WHERE info_hash = ?")->execute([$hash]);
    reportsUnblocked($db, $hash);
    $st = $db->prepare("UPDATE whitelist SET banned = 0 WHERE banned = 1 AND info_hash = ?");
    $st->execute([$hash]);
    if ($st->rowCount() > 0) banPicturesTouch($db, $cfg, 'wl', "SELECT id FROM whitelist WHERE info_hash = ? AND description IS NOT NULL", [$hash]);
    banTexts($db, $cfg, [$hash], false);
    if ($st->rowCount() > 0 && trackerMode($cfg) === 'whitelist') {
        $served = $db->prepare("SELECT 1 FROM whitelist WHERE info_hash = ? AND " . WL_SERVED_SQL);
        $served->execute([$hash]);
        if ($served->fetchColumn()) {
            whitelistAppendHashes($db, $cfg, [$hash]);
            whitelistMarkDirty(false);
            whitelistMaybeReload($cfg);
        }
    }
    return true;
}

function trackerBlockHashes(PDO $db, array $cfg, array $hashes, array $ctx = [], array $each = []): array {
    $hashes = array_values(array_unique(array_filter(array_map(static fn($h): string => strtolower(trim((string)$h)), $hashes), 'isValidInfoHash')));
    $out = ['ok' => true, 'banned' => 0, 'affected' => 0, 'problem' => null, 'suggestions' => [], 'warning' => null, 'reload' => null, 'mode' => trackerMode($cfg)];
    if (!$hashes) return ['ok' => false, 'problem' => __('api.wl.invalid_info_hash')] + $out;
    $why = [];
    $list = null;
    try {
        $r = whitelistBan($db, $cfg, $hashes, $ctx, $each);
        $out = ['banned' => $r['banned'], 'affected' => $r['affected'], 'reload' => $r['reload']] + $out;
        $list = $r['list'];
    } catch (\Throwable $e) {
        error_log('[tracker] a ban was not saved in the database: ' . $e->getMessage());
        $why[] = __('api.block.no_database');
    }
    $path = normalizeListPath((string)($cfg['blacklist_path'] ?? ''));
    $inFile = [];
    if ($path !== '') {
        $perm = listFileCheck($path, false);
        if (!$perm['ok']) { $inFile = $perm['errors']; $out['suggestions'] = $perm['suggestions']; }
        elseif (!addHashesToBlacklist($hashes, $path, $added)) $inFile = [__('api.schedule.bl_write_failed', ['path' => $path])];
    }
    if ($out['mode'] === 'whitelist') {
        if ($list !== null && !$list['ok'] && empty($list['busy'])) $why[] = (string)$list['error'];
        if ($inFile) $out['warning'] = __('api.block.file_behind', ['error' => implode(' ', $inFile)]);
    } else {
        $why = array_merge($why, $inFile);
        if ($path === '') $out['warning'] = __('api.block.no_path');
        if (!empty($added)) {
            whitelistMarkDirty(true);
            $out['reload'] = whitelistMaybeReload($cfg);
        }
    }
    if ($why) {
        $out['ok'] = false;
        $out['problem'] = __('api.block.not_on_tracker', ['error' => implode(' ', $why)]);
    }
    return $out;
}

function trackerUnblockHash(PDO $db, array $cfg, string $hash): array {
    $hash = strtolower(trim($hash));
    $out = ['ok' => false, 'problem' => null, 'warning' => null, 'reload' => null, 'mode' => trackerMode($cfg)];
    if (!isValidInfoHash($hash)) { $out['problem'] = __('api.wl.invalid_info_hash'); return $out; }
    $path = normalizeListPath((string)($cfg['blacklist_path'] ?? ''));
    if ($path !== '' && !removeHashesFromBlacklist([$hash], $path, $removed)) {
        if ($out['mode'] === 'blacklist') { $out['problem'] = __('api.block.not_freed', ['path' => $path]); return $out; }
        $out['warning'] = __('api.block.freed_but_listed', ['path' => $path]);
    }
    whitelistUnban($db, $cfg, $hash);
    if ($out['mode'] === 'blacklist' && !empty($removed)) {
        whitelistMarkDirty(false);
        $out['reload'] = whitelistMaybeReload($cfg);
    }
    $out['ok'] = true;
    return $out;
}

function isHashBlocked(PDO $db, array $cfg, string $hash): bool {
    return isHashBanned($db, $hash) || (trackerMode($cfg) !== 'whitelist' && isHashInBlacklist($hash, (string)($cfg['blacklist_path'] ?? '')));
}

function blocksTick(PDO $db, array $cfg): array {
    $out = ['joined' => null, 'added' => 0, 'error' => null];
    $path = normalizeListPath((string)($cfg['blacklist_path'] ?? ''));
    if ((int)($cfg['blocks_joined_at'] ?? 0) === 0) {
        if ($path !== '' && file_exists($path)) {
            $r = whitelistImportBlacklist($db, $cfg);
            if ($r['error'] !== null) return ['error' => $r['error']] + $out;
            $out['joined'] = $r['imported'];
        }
        setSettings($db, ['blocks_joined_at' => (string)time()]);
    }
    if (trackerMode($cfg) === 'whitelist' || $path === '') return $out;
    clearstatcache();
    $now = implode('|', $db->query("SELECT COUNT(*), MAX(created_at) FROM banned_hashes")->fetch(PDO::FETCH_NUM)) . '|' . (string)@filemtime($path) . '|' . (string)@filesize($path);
    if ($now === (whitelistStateRead()['blocks_seen'] ?? null)) return $out;
    $r = scheduleSyncBansToBlacklist($db, $cfg);
    if (!$r['ok']) return ['error' => $r['error']] + $out;
    $out['added'] = $r['added'];
    if ($r['added'] > 0) {
        whitelistMarkDirty(true);
        whitelistMaybeReload($cfg);
    } else {
        whitelistStateUpdate(function (&$s) use ($now) { $s['blocks_seen'] = $now; });
    }
    return $out;
}

function whitelistImportBlacklist(PDO $db, array $cfg): array {
    $out = ['imported' => 0, 'skipped' => 0, 'invalid' => 0, 'error' => null];
    $path = normalizeListPath((string)($cfg['blacklist_path'] ?? ''));
    if ($path === '' || !is_file($path) || !is_readable($path)) { $out['error'] = __('api.wl.blacklist_unreadable'); return $out; }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $hashes = [];
    foreach ($lines as $l) {
        $l = strtolower(trim($l));
        if (isValidInfoHash($l)) $hashes[$l] = true; else $out['invalid']++;
    }
    foreach (array_chunk(array_map('strval', array_keys($hashes)), WL_SQL_IN_CHUNK) as $chunk) {
        $known = $db->prepare('SELECT info_hash FROM banned_hashes WHERE info_hash IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $known->execute($chunk);
        $new = array_diff($chunk, $known->fetchAll(PDO::FETCH_COLUMN));
        $out['skipped'] += count($chunk) - count($new);
        $out['imported'] += whitelistBan($db, $cfg, $new, ['source' => 'import', 'reason' => 'Imported from blacklist file'])['banned'];
    }
    return $out;
}
