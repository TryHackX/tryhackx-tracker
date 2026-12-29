<?php
require_once __DIR__ . '/htmlsafe.php';

const BULK_BODY_MAX_BYTES = 60000;

const BULK_DOC_MAX_BYTES = 95000;

const BULK_STALE_DAYS = 14;

function bulkMailEnabled(array $cfg): bool { return ($cfg['bulk_mail_enabled'] ?? '0') === '1'; }

function bulkMailDailyCap(array $cfg): int {
    return max(0, min(1000000, (int)($cfg['bulk_mail_daily_cap'] ?? 0)));
}

function bulkFormats(array $cfg): array {
    $f = array_merge(['plain'], richtextFormats($cfg, 'mail'));
    if (htmlSafeAvailable()) $f[] = 'html';
    return $f;
}

function bulkMailPerTick(array $cfg): int {
    return max(1, min(500, (int)($cfg['bulk_mail_per_minute'] ?? 20) ?: 20));
}

function bulkMailMaxAttempts(array $cfg): int {
    return max(1, min(10, (int)($cfg['bulk_mail_max_attempts'] ?? 3) ?: 3));
}

const BULK_WHO = 'u.id, u.username, u.email, u.bulk_optout, u.email_verified, u.status, u.banned_until';

function bulkAudience(PDO $db, array $spec): array {
    $mode = (string)($spec['mode'] ?? '');
    if ($mode === 'selected') {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($spec['ids'] ?? [])))));
        if (!$ids) return [];
        $ids = array_slice($ids, 0, 5000);
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $st  = $db->prepare("SELECT " . BULK_WHO . " FROM users u WHERE u.id IN ($in) ORDER BY u.id");
        $st->execute($ids);
        return $st->fetchAll();
    }
    if ($mode === 'group') {
        $gid = (int)($spec['group_id'] ?? 0);
        if ($gid < 1) return [];
        $st = $db->prepare(
            "SELECT " . BULK_WHO . "
               FROM users u
               JOIN user_group_members m ON m.user_id = u.id
              WHERE m.group_id = ? AND (m.expires_at IS NULL OR m.expires_at > NOW())
              ORDER BY u.id");
        $st->execute([$gid]);
        return $st->fetchAll();
    }
    if ($mode === 'all') {
        return $db->query("SELECT " . BULK_WHO . " FROM users u ORDER BY u.id")->fetchAll();
    }
    return [];
}

function bulkUnsubscribed(PDO $db, array $emails): array {
    $out = [];
    foreach (array_chunk(array_values(array_filter($emails)), 500) as $some) {
        $in = implode(',', array_fill(0, count($some), '?'));
        $st = $db->prepare("SELECT email FROM unsubscribed_emails WHERE email IN ($in) UNION SELECT email FROM email_preferences WHERE type = 'bulk' AND enabled = 0 AND email IN ($in)");
        $st->execute([...$some, ...$some]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $e) $out[mb_strtolower((string)$e)] = true;
    }
    return $out;
}

function bulkRefusal(array $cfg, array $r, array $off): string {
    $email = trim((string)($r['email'] ?? ''));
    if ($email === '') return 'no_email';
    if (!userIsActive($r)) return 'inactive';
    if ((int)$r['email_verified'] !== 1 && userEmailVerifyRequired($cfg)) return 'unverified';
    if ((int)$r['bulk_optout'] === 1) return 'opted_out';
    return isset($off[mb_strtolower($email)]) ? 'unsubscribed' : '';
}

function bulkPreview(PDO $db, array $cfg, array $spec): array {
    $rows = bulkAudience($db, $spec);
    $off = bulkUnsubscribed($db, array_column($rows, 'email'));
    $out = ['audience' => count($rows), 'no_email' => 0, 'inactive' => 0, 'unverified' => 0, 'opted_out' => 0, 'unsubscribed' => 0,
            'recipients' => 0];
    foreach ($rows as $r) {
        if (($why = bulkRefusal($cfg, $r, $off)) !== '') { $out[$why]++; continue; }
        $out['recipients']++;
    }
    return $out;
}

function bulkNotify(PDO $db, array $spec, string $title, string $body, string $format = 'plain'): int {
    $rows = bulkAudience($db, $spec);
    if (!$rows) return 0;
    $title = mb_substr(trim($title), 0, 190);
    if ($title === '') return 0;
    $rich = in_array($format, array_merge(richtextRichFormats(), ['html']), true);
    if ($rich) {
        $body = trim($body);
        if (strlen($body) > BULK_BODY_MAX_BYTES) $body = rtrim(mb_strcut($body, 0, BULK_BODY_MAX_BYTES, 'UTF-8'));
    } else {
        $body = mb_substr(trim($body), 0, 5000);
    }
    $sent = 0;
    foreach (array_chunk($rows, 500) as $chunk) {
        $values = [];
        $params = [];
        foreach ($chunk as $r) {
            $values[] = $rich ? '(?, ?, ?, NULL, ?, ?)' : '(?, ?, ?, ?, NULL, NULL)';
            $params[] = (int)$r['id'];
            $params[] = 'admin';
            $params[] = $title;
            if ($rich) { $params[] = $body !== '' ? $body : null; $params[] = $body !== '' ? $format : null; }
            else $params[] = $body !== '' ? $body : null;
        }
        $db->prepare("INSERT INTO user_notifications (user_id, type, title, body, rich, rich_format) VALUES " . implode(', ', $values))
           ->execute($params);
        $sent += count($chunk);
    }
    return $sent;
}

function bulkNewBatchId(): string { return bin2hex(random_bytes(8)); }

function bulkBodyHtml(string $body, string $format, array $cfg, ?array &$report = null): string {
    $report = ['flattened' => 0, 'cut' => false];
    if ($format === 'html') {
        return '<div>' . htmlSafeClean($body, 'mail', $report) . '</div>';
    }
    if (in_array($format, richtextRichFormats(), true)) {
        $html = richtextRenderForEmail($body, $format, $cfg);
        if ($html !== '') return '<div>' . $html . '</div>';
    }
    return '<div>' . nl2br(sanitize($body)) . '</div>';
}

function bulkMailParts(string $subject, string $body, string $format, string $frame, array $cfg, string $unsubUrl, ?string $lang = null): array {
    $inner = bulkBodyHtml($body, $format, $cfg, $report);
    $html = $frame === 'none' ? buildEmailHtmlBare($subject, $inner, $cfg, $unsubUrl, $lang)
          : buildEmailHtml(['title' => $subject, 'greeting' => '', 'body' => $inner, 'unsubscribe_url' => $unsubUrl, 'lang' => $lang], $cfg);
    $text = ($format === 'plain' || !in_array($format, array_merge(richtextRichFormats(), ['html']), true))
        ? trim($body) : htmlToText($inner);
    $foot = mailFooterText($cfg, $lang, $unsubUrl);
    return ['html' => $html, 'text' => $text . ($foot !== '' ? "\n\n--\n" . $foot : '') . "\n",
            'inner' => $inner, 'flattened' => (int)($report['flattened'] ?? 0)];
}

function bulkBodyProblem(string $body, string $format, array $cfg, string $frame = 'site', ?array $parts = null): ?string {
    if (strlen($body) > BULK_BODY_MAX_BYTES) {
        return __('api.bulk.too_long', ['max' => number_format(BULK_BODY_MAX_BYTES, 0, '.', ' ')]);
    }
    if ($format === 'html' && !htmlSafeAvailable()) return __('api.bulk.html_unavailable');
    if ($parts === null) {
        $unsub = getUnsubscribeUrl('preview@example.com', $cfg);
        $parts = bulkMailParts('…', $body, $format, $frame === 'none' ? 'none' : 'site', $cfg, $unsub);
    }
    if ($format === 'html' && trim(htmlToText((string)$parts['inner'])) === '' && stripos((string)$parts['inner'], '<img') === false) {
        return __('api.bulk.html_empty');
    }
    $size = strlen((string)$parts['html']);
    if ($size > BULK_DOC_MAX_BYTES) {
        return __('api.bulk.doc_too_big', ['kb' => number_format($size / 1000, 0, '.', ' '), 'max' => number_format(BULK_DOC_MAX_BYTES / 1000, 0, '.', ' ')]);
    }
    return null;
}

function bulkBodyWarning(array $parts): ?string {
    $n = (int)($parts['flattened'] ?? 0);
    return $n > 0 ? __('api.bulk.html_flattened', ['n' => $n, 'max' => HTMLSAFE_MAX_DEPTH]) : null;
}

function bulkQueue(PDO $db, array $cfg, array $spec, string $subject, string $body, string $format = 'plain', string $frame = 'site', ?string $batch = null): array {
    $subject = mb_substr(trim($subject), 0, 200);
    $body    = trim($body);
    if (!in_array($format, array_merge(['plain', 'html'], richtextRichFormats()), true)) $format = 'plain';
    if ($frame !== 'none') $frame = 'site';
    if ($subject === '' || $body === '') {
        return ['error' => __('api.bulk.subject_body_required')];
    }
    if (($problem = bulkBodyProblem($body, $format, $cfg, $frame)) !== null) return ['error' => $problem];
    $rows = bulkAudience($db, $spec);
    if (!$rows) return ['error' => __('api.bulk.audience_empty')];

    $batch ??= bulkNewBatchId();
    $off = bulkUnsubscribed($db, array_column($rows, 'email'));
    $to = array_values(array_filter($rows, static fn($r) => bulkRefusal($cfg, $r, $off) === ''));
    foreach (array_chunk($to, 200) as $some) {
        $params = [];
        foreach ($some as $r) array_push($params, $batch, (int)$r['id'], trim((string)$r['email']), $subject, $body, $format, $frame);
        $db->prepare("INSERT INTO mail_queue (batch_id, user_id, email, subject, body, format, frame) VALUES " . implode(', ', array_fill(0, count($some), '(?, ?, ?, ?, ?, ?, ?)')))
           ->execute($params);
    }
    return ['batch_id' => $batch, 'queued' => count($to), 'skipped' => count($rows) - count($to)];
}

function bulkRecentBatches(PDO $db, int $limit = 10): array {
    $limit = max(1, min(50, $limit));
    $sql = "SELECT batch_id, MIN(created_at) started, MAX(sent_at) finished,
                   COUNT(*) total,
                   SUM(status = 'sent') sent,
                   SUM(status = 'failed') failed,
                   SUM(status IN ('queued','sending')) pending,
                   MIN(subject) subject
              FROM mail_queue WHERE batch_id <> 'account' GROUP BY batch_id ORDER BY started DESC LIMIT $limit";
    return $db->query($sql)->fetchAll();
}

function bulkCancelBatch(PDO $db, string $batchId): int {
    bulkInterrupted($db);
    $st = $db->prepare("UPDATE mail_queue SET status = 'skipped', last_error = 'cancelled by admin'
                         WHERE batch_id = ? AND status = 'queued'");
    $st->execute([$batchId]);
    return $st->rowCount();
}

function bulkInterrupted(PDO $db): void {
    $db->exec("UPDATE mail_queue SET status = 'failed', last_error = 'interrupted, may have been delivered' WHERE status = 'sending' AND next_attempt_at < NOW() - INTERVAL 1 HOUR");
}

function bulkTick(PDO $db, array $cfg): array {
    $out = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'left' => 0];
    if (PHP_SAPI !== 'cli') return $out;
    bulkInterrupted($db);
    if (!bulkMailEnabled($cfg)) {
        $out['skipped'] = (int)$db->exec("UPDATE mail_queue SET status = 'skipped', last_error = 'waited too long' WHERE status = 'queued' AND batch_id <> 'account'
                                                 AND created_at < NOW() - INTERVAL " . BULK_STALE_DAYS . " DAY");
        return $out;
    }

    $limit = bulkMailPerTick($cfg);
    $maxAttempts = bulkMailMaxAttempts($cfg);

    $cap = bulkMailDailyCap($cfg);
    if ($cap > 0) {
        $today = (int)$db->query("SELECT COUNT(*) FROM mail_queue WHERE status = 'sent' AND sent_at >= CURDATE() AND batch_id <> 'account'")->fetchColumn();
        $limit = min($limit, $cap - $today);
        if ($limit <= 0) {
            $out['capped'] = true;
            $out['left'] = bulkQueueDepth($db);
            return $out;
        }
    }

    $due = $db->prepare(
        "SELECT id, user_id, email, subject, body, format, frame, attempts FROM mail_queue
          WHERE status = 'queued' AND next_attempt_at <= NOW() AND batch_id <> 'account'
          ORDER BY id LIMIT $limit");
    $due->execute();
    $rows = $due->fetchAll();
    $who = $db->prepare("SELECT " . BULK_WHO . " FROM users u WHERE u.id = ?");

    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $claim = $db->prepare("UPDATE mail_queue SET status = 'sending', next_attempt_at = NOW() WHERE id = ? AND status = 'queued'");
        $claim->execute([$id]);
        if ($claim->rowCount() !== 1) continue;

        $who->execute([(int)$r['user_id']]);
        $user = $who->fetch() ?: [];
        $why = bulkRefusal($cfg, $user, bulkUnsubscribed($db, [(string)($user['email'] ?? '')]));
        if ($why !== '') {
            $db->prepare("UPDATE mail_queue SET status = 'skipped', last_error = ? WHERE id = ?")->execute(['not wanted any more: ' . $why, $id]);
            $out['skipped']++;
            continue;
        }
        $r['email'] = trim((string)$user['email']);

        $ok = false;
        $err = '';
        try {
            $unsub = getUnsubscribeUrl((string)$r['email'], $cfg);
            $lang = recipientLangOf($db, $cfg, (int)($r['user_id'] ?? 0));
            $parts = bulkMailParts((string)$r['subject'], (string)$r['body'], (string)($r['format'] ?? 'plain'),
                                   (string)($r['frame'] ?? 'site'), $cfg, $unsub, $lang);
            $ok = sendEmail((string)$r['email'], (string)$r['subject'], $parts['text'], $parts['html'], $cfg, $unsub);
        } catch (\Throwable $e) {
            $err = mb_substr($e->getMessage(), 0, 255);
        }

        if ($ok) {
            $db->prepare("UPDATE mail_queue SET status = 'sent', sent_at = NOW(), last_error = '' WHERE id = ?")
               ->execute([$id]);
            $out['sent']++;
            continue;
        }
        $attempts = (int)$r['attempts'] + 1;
        if ($attempts >= $maxAttempts) {
            $db->prepare("UPDATE mail_queue SET status = 'failed', attempts = ?, last_error = ? WHERE id = ?")
               ->execute([$attempts, $err !== '' ? $err : 'the mailer refused it', $id]);
            $out['failed']++;
        } else {
            $delay = 60 * (2 ** $attempts);
            $db->prepare("UPDATE mail_queue SET status = 'queued', attempts = ?, last_error = ?,
                                 next_attempt_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE id = ?")
               ->execute([$attempts, $err !== '' ? $err : 'the mailer refused it', $delay, $id]);
        }
    }

    $out['left'] = bulkQueueDepth($db);
    return $out;
}

function bulkQueueDepth(PDO $db): int {
    return (int)$db->query("SELECT COUNT(*) FROM mail_queue WHERE status IN ('queued','sending') AND batch_id <> 'account'")->fetchColumn();
}

function bulkPrune(PDO $db, int $days = 14): int {
    if (PHP_SAPI !== 'cli') return 0;
    $st = $db->prepare("DELETE FROM mail_queue WHERE status IN ('sent','failed','skipped')
                          AND created_at < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 5000");
    $st->execute([max(1, $days)]);
    return $st->rowCount();
}
