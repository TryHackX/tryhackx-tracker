<?php

function reportsLastHour(PDO $db, string $ip): array {
    $where = ipBucketSql('ip', $ip);
    $stmt = $db->prepare("SELECT COUNT(DISTINCT COALESCE(group_id, id)), COUNT(*) FROM reports WHERE " . $where['sql'] . " AND timestamp > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $stmt->execute([$where['arg']]);
    return array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
}

function archiveMove(PDO $db, string $from, string $to, array $row, string $onAgain): bool {
    $own = !$db->inTransaction();
    try {
        if ($own) $db->beginTransaction();
        $names = array_keys($row);
        $db->prepare("INSERT INTO `$to` (`" . implode('`, `', $names) . '`) VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ") ON DUPLICATE KEY UPDATE $onAgain")
           ->execute(array_values($row));
        $db->prepare("DELETE FROM `$from` WHERE id = ?")->execute([$row['id']]);
        if ($own) $db->commit();
        return true;
    } catch (PDOException $e) {
        if (!$own) throw $e;
        if ($db->inTransaction()) $db->rollBack();
        error_log("[archive] $from #" . (int)$row['id'] . ' could not be moved: ' . $e->getMessage());
        return false;
    }
}

function archiveAppeal(PDO $db, array $a): bool {
    return archiveMove($db, 'appeals', 'appeal_archives', [
        'id' => $a['id'], 'infoHash' => $a['infoHash'], 'report_id' => $a['report_id'], 'name' => $a['name'], 'email' => $a['email'], 'message' => $a['message'],
        'appeal_type' => $a['appeal_type'] ?? 'unblock', 'status' => $a['status'], 'admin_response' => $a['admin_response'],
        'admin_response_format' => (string)($a['admin_response_format'] ?? 'plain'), 'ip' => $a['ip'], 'timestamp' => $a['timestamp'], 'archived_at' => date('Y-m-d H:i:s'),
    ], 'status = VALUES(status), admin_response = VALUES(admin_response), admin_response_format = VALUES(admin_response_format), archived_at = VALUES(archived_at)');
}

function closeFulfilledAppeals(PDO $db, string $infoHash, string $type, int $exceptId, array $cfg): int {
    $st = $db->prepare("SELECT * FROM appeals WHERE infoHash = ? AND appeal_type = ? AND status = 'pending' AND id != ?");
    $st->execute([$infoHash, $type, $exceptId]);
    $answer = langFor(mailSiteLang($cfg), $type === 'block' ? 'mail.apd_same_block' : 'mail.apd_same_unblock');
    $n = 0;
    foreach ($st->fetchAll() as $a) {
        if (!archiveAppeal($db, ['status' => 'accepted', 'admin_response' => $answer, 'admin_response_format' => 'plain'] + $a)) continue;
        $n++;
        appealMail($db, $a, 'accepted', $cfg, ['listed' => true]);
    }
    return $n;
}

function appealMail(PDO $db, array $appeal, string $kind, array $cfg, array $opts = []): void {
    $level = ob_get_level();
    ob_start();
    try {
        sendAppealDecision($db, $appeal, $kind, $cfg, $opts);
    } catch (\Throwable $e) {
        error_log("[appeal] the \"$kind\" mail of appeal #" . (int)$appeal['id'] . ' failed: ' . $e->getMessage());
    }
    while (ob_get_level() > $level) ob_end_clean();
}

function reportState(array $r): string {
    return !empty($r['blocked']) ? 'blocked' : (!empty($r['checked']) ? 'checked' : (!empty($r['opened_at']) ? 'opened' : 'pending'));
}

function reportTorrentsMax(array $cfg): int { return max(1, min(100, (int)($cfg['report_batch_max'] ?? 20))); }
function reportCase(array $r): int { return (int)($r['group_id'] ?? 0) ?: (int)$r['id']; }

function reportCaseRows(PDO $db, array $report): array {
    $out = [];
    foreach (['reports', 'archives'] as $table) {
        $st = $db->prepare("SELECT * FROM `$table` WHERE id = ? OR group_id = ?");
        $st->execute([(int)$report['id'], reportCase($report)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['id']] = $r + ['archived' => $table === 'archives'];
    }
    ksort($out);
    return array_values($out);
}

function reportsAsked(PDO $db, array $input, string $table): array {
    $ids = array_values(array_unique(array_map(static fn($v): int => is_scalar($v) ? (int)$v : 0, is_array($input['ids'] ?? null) ? $input['ids'] : [$input['id'] ?? 0])));
    if (!$ids || min($ids) < 1 || count($ids) > 200) jsonResponse(['error' => __('api.common.invalid_id')], 400);
    $table = $table === 'archives' ? 'archives' : 'reports';
    $st = $db->prepare("SELECT * FROM `$table` WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY id");
    $st->execute($ids);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) < count($ids)) jsonResponse(['error' => __($table === 'archives' ? 'api.report.archived_not_found' : 'api.report.not_found')], 404);
    if (count(array_unique(array_map('reportCase', $rows))) > 1) jsonResponse(['error' => __('api.common.invalid_id')], 400);
    auditNote(['target_type' => 'report', 'target_id' => (int)$rows[0]['id'], 'detail' => ['hash' => $rows[0]['infoHash']] + (count($rows) > 1 ? ['ids' => array_map('intval', array_column($rows, 'id'))] : [])]);
    return $rows;
}

function reportNamesShown(array $cfg): string {
    $v = (string)($cfg['transparency_names'] ?? 'decided');
    return in_array($v, ['decided', 'blocked', 'none'], true) ? $v : 'decided';
}

function reportNamesSql(array $cfg): string {
    return ['decided' => '(checked = 1 OR blocked = 1)', 'blocked' => 'blocked = 1', 'none' => '0 = 1'][reportNamesShown($cfg)] . ' AND hide_public = 0';
}

function archiveReport(PDO $db, array $r): bool {
    return archiveMove($db, 'reports', 'archives', ['checked' => 1, 'checked_at' => $r['checked_at'] ?? date('Y-m-d H:i:s')] + $r,
                       'checked = VALUES(checked), checked_at = VALUES(checked_at), blocked = VALUES(blocked), hide_public = VALUES(hide_public), no_mail = VALUES(no_mail)');
}

function closeBlockedReports(PDO $db, array $cfg, string|array $infoHashes, array $quiet = []): array {
    $hashes = array_values(array_unique(array_map('strtolower', (array)$infoHashes)));
    if (!$hashes) return [];
    $st = $db->prepare("SELECT * FROM reports WHERE infoHash IN (" . implode(',', array_fill(0, count($hashes), '?')) . ") ORDER BY id");
    $st->execute($hashes);
    $closed = $tell = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (int)$r['id'];
        if (!archiveReport($db, ['blocked' => 1] + $r)) continue;
        $closed[] = $id;
        if (!in_array($id, $quiet, true)) $tell[reportCase($r)][] = $id;
    }
    foreach ($tell as $ids) sendStatusNotification($db, $ids, 'blocked', $cfg, 'archives');
    return $closed;
}

function reportsUnblocked(PDO $db, string $infoHash): void {
    foreach (['reports', 'archives'] as $table) $db->prepare("UPDATE `$table` SET blocked = 0 WHERE infoHash = ? AND blocked = 1")->execute([strtolower($infoHash)]);
}

function autoArchiveOldReports(PDO $db, array $cfg): int {
    $days = (int)($cfg['auto_archive_days'] ?? 90);
    if ($days <= 0) return 0;

    $stmt = $db->prepare(
        "SELECT * FROM reports WHERE checked = 1 AND blocked = 0 AND COALESCE(checked_at, timestamp) < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 50"
    );
    $stmt->execute([$days]);
    $old = $stmt->fetchAll();
    $count = 0;

    foreach ($old as $r) {
        if (archiveReport($db, $r)) $count++;
    }
    return $count;
}

function autoArchiveOldAppeals(PDO $db, array $cfg): int {
    $days = (int)($cfg['auto_archive_appeal_days'] ?? 90);
    if ($days <= 0) return 0;

    $stmt = $db->prepare(
        "SELECT * FROM appeals WHERE status IN ('accepted', 'rejected') AND timestamp < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 50"
    );
    $stmt->execute([$days]);
    $old = $stmt->fetchAll();
    $count = 0;

    foreach ($old as $a) {
        if (archiveAppeal($db, $a)) {
            $count++;
        }
    }
    return $count;
}

function pruneOldSentEmails(PDO $db, array $cfg): int {
    $days = (int)($cfg['sent_emails_retention_days'] ?? 0) ?: archivesKeepDays($cfg);
    if ($days <= 0) return 0;

    $stmt = $db->query("DELETE FROM sent_emails WHERE timestamp < DATE_SUB(NOW(), INTERVAL $days DAY) LIMIT 500");
    return $stmt ? $stmt->rowCount() : 0;
}

function archivesKeepDays(array $cfg): int { return max(0, min(36500, (int)($cfg['archives_retention_days'] ?? 730))); }

function archiveForgetPeople(PDO $db, string $table, string $where, array $args): int {
    $words = $table === 'appeal_archives' ? 'message' : 'add_message';
    $st = $db->prepare("UPDATE `$table` SET name = '', email = '', ip = '', `$words` = '' WHERE (name <> '' OR email <> '' OR ip <> '' OR COALESCE(`$words`, '') <> '') AND $where");
    $st->execute($args);
    return $st->rowCount();
}

function archivePeopleTick(PDO $db, array $cfg): int {
    $days = archivesKeepDays($cfg);
    if ($days === 0) return 0;
    return archiveForgetPeople($db, 'archives', 'timestamp < NOW() - INTERVAL ? DAY LIMIT 1000', [$days])
         + archiveForgetPeople($db, 'appeal_archives', 'timestamp < NOW() - INTERVAL ? DAY LIMIT 1000', [$days]);
}
