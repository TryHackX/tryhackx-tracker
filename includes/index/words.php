<?php

const INDEX_HASH_PREFIX_RE = '/^[a-f0-9]{6,40}$/i';

function indexIsHashPrefix(string $s): bool {
    return preg_match(INDEX_HASH_PREFIX_RE, $s) === 1 && (strlen($s) >= 12 || preg_match('/\d/', $s) === 1);
}

function indexSearchTooShort(string $search): bool {
    $search = trim($search);
    return $search !== '' && mb_strlen($search) < 3 && !indexIsHashPrefix($search);
}

const INDEX_FT_STOPWORDS = ['a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in',
    'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www'];

const INDEX_FT_MIN_TOKEN = 3;
const INDEX_RANK_MAX_WORDS = 8;

function indexWords(string $search): array {
    return preg_split('/[^\p{L}\p{N}\p{M}_]+/u', mb_strtolower($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

function indexFulltextTerm(string $term): string {
    return implode(' ', array_map(static fn(string $w): string => $w . '*', array_filter(indexWords($term), static fn(string $w): bool => mb_strlen($w) >= 2)));
}

function indexHeldWords(string $search): array {
    return array_values(array_unique(array_filter(indexWords($search), static fn(string $w): bool => mb_strlen($w) >= INDEX_FT_MIN_TOKEN && !in_array($w, INDEX_FT_STOPWORDS, true))));
}

function indexNameClause(string $search): array {
    preg_match_all('/[\p{L}\p{N}]+(?:\+\+|#)?/u', $search, $m);
    $words = array_slice(array_values(array_unique($m[0] ?? [])), 0, INDEX_RANK_MAX_WORDS);
    if (!$words) return ['name LIKE ?', ['%' . likeEscape($search) . '%']];
    return [implode(' AND ', array_fill(0, count($words), 'name REGEXP ?')), array_map('indexRankWordRe', $words)];
}

function indexRankWords(string $search, bool $common = true): array {
    $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $w = array_slice(array_values(array_unique($words)), 0, INDEX_RANK_MAX_WORDS);
    $c = []; $x = [];
    if (preg_match('/[\p{M}_]/u', $search) !== 1) {
        foreach ($w as $word) {
            if (mb_strlen($word) >= INDEX_FT_MIN_TOKEN && !in_array($word, INDEX_FT_STOPWORDS, true)) $c[] = $word;
            elseif ($common) $x[] = $word;
        }
    }
    return ['w' => $w, 'c' => $c, 'x' => $x];
}

function indexRankHitActive(array $rw): bool {
    $c = count($rw['c']);
    return $c >= 1 && $c + count($rw['x'] ?? []) >= 2;
}

function indexRankTop(array $rw): int {
    return count($rw['c']) + count($rw['x'] ?? []);
}

function indexRankWordRe(string $word): string {
    return '(?i)(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])';
}

function indexRankAllWords(array $rw): array {
    $sql = 'MATCH(name) AGAINST(? IN BOOLEAN MODE)';
    $params = ['+' . implode('* +', $rw['c']) . '*'];
    foreach ($rw['x'] ?? [] as $word) { $sql .= ' AND name REGEXP ?'; $params[] = indexRankWordRe($word); }
    return [$sql, $params];
}

function indexRankSql(array $rw, bool $hit, bool $ord): array {
    $out = ['hit' => ['', []], 'ord' => ['', []]];
    if ($hit && indexRankHitActive($rw)) {
        $parts = []; $params = [];
        foreach ($rw['c'] as $c) { $parts[] = '(MATCH(name) AGAINST(? IN BOOLEAN MODE) > 0)'; $params[] = $c . '*'; }
        foreach ($rw['x'] ?? [] as $word) { $parts[] = 'IFNULL(name REGEXP ?, 0)'; $params[] = indexRankWordRe($word); }
        $out['hit'] = [implode(' + ', $parts), $params];
    }
    if ($ord && count($rw['w']) >= 2) {
        $like = '%' . implode('%', array_map('likeEscape', $rw['w'])) . '%';
        $whole = array_flip($rw['x'] ?? []);
        $q = array_map(static fn(string $x): string => preg_quote($x, '/') . (isset($whole[$x]) ? '(?![\p{L}\p{N}])' : ''), $rw['w']);
        $start = '(?<![\p{L}\p{N}])';
        $adjacent = '(?i)' . $start . implode('[\p{L}\p{N}]*[^\p{L}\p{N}]+', $q);
        $inOrder = '(?i)' . $start . implode('.*' . $start, $q);
        $out['ord'] = ['CASE WHEN name NOT LIKE ? THEN 0 WHEN name REGEXP ? THEN 2 WHEN name REGEXP ? THEN 1 ELSE 0 END',
                       [$like, $adjacent, $inOrder]];
    }
    return $out;
}
