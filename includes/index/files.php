<?php

const FILES_PAD_SQL = "path REGEXP '(^|/)([.]pad/[0-9]|_____padding_file_)'";
const INDEX_FILE_LIST_MATCHES = 50;

function indexFilesPage(PDO $db, string $table, string|int $owner, ?int $count, int $limit, int $offset = 0): array {
    $key = $table === 'index_files' ? 'info_hash' : 'whitelist_id';
    $st = $db->prepare("SELECT id, path, size FROM `$table` WHERE $key = ? AND NOT " . FILES_PAD_SQL . " ORDER BY id LIMIT " . $limit . " OFFSET " . $offset);
    $st->execute([$owner]);
    $rows = array_map(static fn(array $f): array => ['id' => (int)$f['id'], 'path' => (string)$f['path'], 'size' => (int)$f['size']], $st->fetchAll(PDO::FETCH_ASSOC));
    if ($count === null) return [$rows, null];
    $st = $db->prepare("SELECT COUNT(*) FROM `$table` WHERE $key = ? AND " . FILES_PAD_SQL);
    $st->execute([$owner]);
    return [$rows, max(0, $count - (int)$st->fetchColumn())];
}

function indexFilesShortfall(?int $filesCount, int $fetched, int $limit, int $before = 0): array {
    $truncated = $fetched > $limit;
    $stored = $before + min($fetched, $limit);
    if ($filesCount !== null && $stored > $filesCount) $stored = $filesCount;
    return [
        'truncated' => $truncated,
        'stored'    => $stored,
        'short'     => !$truncated && $filesCount !== null && $filesCount > $stored,
    ];
}

function indexFilesCapped(bool $truncated, int $offset, int $rows, int $max): bool {
    return $truncated && ($offset + $rows) >= $max;
}

function indexFileWords(array $cfg, string $search): array {
    if (indexIsHashPrefix(trim($search))) return [];
    return array_slice(array_values(array_diff(indexHeldWords($search), indexWords((string)($cfg['index_files_skip_words'] ?? '')))), 0, INDEX_RANK_MAX_WORDS);
}

function indexFileListMatches(PDO $db, array $cfg, string $kind, $owner, string $search, int $pageLastId, int $cap = INDEX_FILE_LIST_MATCHES): array {
    $none = ['rows' => [], 'more' => false];
    $words = indexFileWords($cfg, $search);
    $from = match ($kind) {
        'index'     => 'index_files FORCE INDEX (idx_if_hash) WHERE info_hash = ?',
        'whitelist' => 'whitelist_files FORCE INDEX (idx_wf_whitelist) WHERE whitelist_id = ?',
        default     => '',
    };
    if (!$words || $from === '') return $none;
    $cap = max(1, min(200, $cap));
    $has = str_repeat(' AND path REGEXP ?', count($words));
    $args = array_map(static fn(string $w): string => '(?i)(?<![\p{L}\p{N}_])' . preg_quote($w, '/'), $words);
    try {
        $found = indexAsk($db, "SELECT id, path, size FROM $from$has ORDER BY (id > ?) DESC, id ASC LIMIT " . ($cap + 1),
                          array_merge([$owner], $args, [max(0, $pageLastId)]), null, INDEX_ASK_FILES_SECONDS)->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('[index] the matching files of one torrent: ' . $e->getMessage());
        return $none;
    }
    $more = count($found) > $cap;
    if ($more) $found = array_slice($found, 0, $cap);
    $rows = [];
    foreach ($found as $f) {
        $rows[] = ['path' => (string)$f['path'], 'size' => (int)$f['size'], 'in_page' => (int)$f['id'] <= $pageLastId];
    }
    return ['rows' => $rows, 'more' => $more];
}
