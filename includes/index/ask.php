<?php

final class IndexSearchTimeout extends \RuntimeException {}
final class IndexSearchTooBroad extends \RuntimeException {}
const INDEX_ASK_SECONDS = 20.0;
const INDEX_ASK_FILES_SECONDS = 5.0;

function indexIn(string $column, array $values): array {
    return $values ? [$column . ' IN (' . implode(',', array_fill(0, count($values), '?')) . ')', array_values($values)] : ['1 = 0', []];
}

function indexAsk(PDO $db, string $sql, array $args = [], ?float $until = null, float $most = INDEX_ASK_SECONDS): PDOStatement {
    if ($until !== null) {
        $most = min($most, $until - microtime(true));
        if ($most <= 0) throw new IndexSearchTimeout('the time for this search is over');
    }
    if ($until !== null || $most < INDEX_ASK_SECONDS) $sql = sprintf('SET STATEMENT max_statement_time = %.3F FOR ', max(0.001, $most)) . $sql;
    try {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    } catch (\PDOException $e) {
        throw indexSearchStopped($e) ?? $e;
    }
}

function indexSearchStopped(\Throwable $e): ?\RuntimeException {
    if ($e instanceof IndexSearchTimeout || $e instanceof IndexSearchTooBroad) return $e;
    if (!$e instanceof \PDOException) return null;
    $code = (int)($e->errorInfo[1] ?? 0);
    if (in_array($code, [1969, 3024, 1317, 188], true)) return new IndexSearchTimeout($e->getMessage(), 0, $e);
    return $code === 128 ? new IndexSearchTooBroad($e->getMessage(), 0, $e) : null;
}

function indexNoFulltext(\Throwable $e): bool {
    return $e instanceof \PDOException && (int)($e->errorInfo[1] ?? 0) === 1191;
}
