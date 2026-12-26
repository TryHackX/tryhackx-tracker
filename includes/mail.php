<?php

require_once __DIR__ . '/htmlsafe.php';

function mailEncodeHeaderText(string $s): string {
    $s = str_replace(["\r", "\n"], '', $s);
    if (!preg_match('/[^\x20-\x7E]/', $s)) return $s;
    $words = [];
    for ($at = 0; $at < strlen($s); $at += strlen($part)) $words[] = '=?UTF-8?B?' . base64_encode($part = mb_strcut($s, $at, 45, 'UTF-8')) . '?=';
    return implode("\r\n ", $words);
}

function mailPhrase(string $name): string {
    $name = trim(str_replace(["\r", "\n"], '', $name));
    if (preg_match('/[^\x20-\x7E]/', $name)) return mailEncodeHeaderText($name);
    return preg_match("~^[A-Za-z0-9 !#$%&'*+/=?^_`{|}\~-]*$~", $name) ? $name : '"' . addcslashes($name, '"\\') . '"';
}

function mailFromAllowedHosts(array $cfg): array {
    $host = strtolower((string)parse_url(trim((string)($cfg['site_url'] ?? '')), PHP_URL_HOST));
    if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) return [];
    $labels = explode('.', $host);
    $out = [];
    for ($i = 0; count($labels) - $i >= 2; $i++) $out[] = implode('.', array_slice($labels, $i));
    return $out;
}

function mailSenderAddress(array $cfg): string {
    $from = str_replace(["\r", "\n"], '', trim((string)($cfg['mail_from_email'] ?? '')));
    if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) return $from;
    $contact = str_replace(["\r", "\n"], '', (string)($cfg['site_email'] ?? 'noreply@localhost'));
    return filter_var($contact, FILTER_VALIDATE_EMAIL) ? $contact : 'noreply@localhost';
}

function mailAbsoluteUrl(array $cfg, string $pathAndQuery): string {
    $base = rtrim(trim((string)($cfg['site_url'] ?? '')), '/');
    if ($base === '') $base = rtrim(getBaseUrl(), '/');
    return $base . '/' . ltrim($pathAndQuery, '/');
}

function sendEmail(string $to, string $subject, string $plainText, string $htmlBody, array $cfg, string $unsubscribeUrl = ''): bool {
    if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) return false;
    $siteName = mailPhrase($cfg['site_name'] ?? 'Tracker');
    $fromEmail = mailSenderAddress($cfg);
    $contactEmail = str_replace(["\r", "\n"], '', $cfg['site_email'] ?? '');
    if (!filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) $contactEmail = $fromEmail;
    $boundary = md5(uniqid(time()));

    $emailDomain = substr(strrchr($fromEmail, "@"), 1);
    if (!$emailDomain) {
        $emailDomain = 'localhost';
    }
    $msgId = "<" . bin2hex(random_bytes(16)) . "@" . $emailDomain . ">";

    $headers = "Date: " . date('r') . "\r\n";
    $headers .= "From: $siteName <$fromEmail>\r\n";
    $headers .= "Reply-To: $contactEmail\r\n";
    $headers .= "Message-ID: $msgId\r\n";
    $headers .= "X-Mailer: Tracker\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";
    if ($unsubscribeUrl) {
        $headers .= "List-Unsubscribe: <$unsubscribeUrl>, <mailto:$contactEmail>\r\n";
        $headers .= "List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n";
    }

    $body = "--$boundary\r\n";
    $body .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
    $body .= chunk_split(base64_encode($plainText)) . "\r\n";
    $body .= "--$boundary\r\n";
    $body .= "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
    $body .= chunk_split(base64_encode($htmlBody)) . "\r\n";
    $body .= "--$boundary--";

    error_clear_last();
    if (@mail($to, mailEncodeHeaderText($subject), $body, $headers, "-f" . $fromEmail)) return true;
    $why = mailWhy();
    error_log('[mail] not sent to somebody at ' . substr((string)strrchr($to, '@'), 1) . ', "' . $subject . '": ' . $why);
    mailFailed($why);
    return false;
}

function mailWhy(): string {
    $said = trim((string)(error_get_last()['message'] ?? ''));
    if (ini_get('html_errors')) $said = html_entity_decode($said, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return $said !== '' ? $said : 'the mail program refused it';
}

function mailFailed(string $why, ?int $now = null): void {
    $now ??= time();
    if (!rateLimitEnsureDir()) return;
    $file = rateLimitDir() . '/_mail_failed.json';
    $h = @fopen($file . '.lock', 'c');
    if (!$h || !flock($h, LOCK_EX)) return;
    $at = array_filter((array)(rateLimitReadJson($file, true)['data']['at'] ?? []), static fn($t) => (int)$t > $now - 3600);
    rateLimitWrite($file, ['at' => array_slice([...$at, $now], -100), 'why' => mb_substr($why, 0, 200)]);
    flock($h, LOCK_UN);
    fclose($h);
}

function mailProblem(?int $now = null): ?string {
    $now ??= time();
    $d = rateLimitReadJson(rateLimitDir() . '/_mail_failed.json', false)['data'];
    $n = count(array_filter((array)($d['at'] ?? []), static fn($t) => (int)$t > $now - 3600));
    return $n > 0 ? __('api.jobs.mail_failed', ['n' => $n, 'error' => (string)($d['why'] ?? '')]) : null;
}

function mailLater(PDO $db, ?int $userId, string $email, string $subject, string $text, string $html): bool {
    $st = $db->prepare("INSERT INTO mail_queue (batch_id, user_id, email, subject, body, attempts, next_attempt_at) VALUES ('account', ?, ?, ?, ?, 1, NOW() + INTERVAL 5 MINUTE)");
    return $st->execute([$userId, $email, mb_substr($subject, 0, 255), (string)json_encode(['text' => $text, 'html' => $html], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
}

function mailRetryTick(PDO $db, array $cfg): int {
    if (PHP_SAPI !== 'cli') return 0;
    $db->exec("DELETE FROM mail_queue WHERE batch_id = 'account' AND (status <> 'queued' AND next_attempt_at < NOW() - INTERVAL 1 HOUR)");
    $sent = 0;
    $drop = $db->prepare("DELETE FROM mail_queue WHERE id = ?");
    foreach ($db->query("SELECT id, email, subject, body, attempts FROM mail_queue WHERE batch_id = 'account' AND status = 'queued' AND next_attempt_at <= NOW() ORDER BY id LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $claim = $db->prepare("UPDATE mail_queue SET status = 'sending', next_attempt_at = NOW() WHERE id = ? AND status = 'queued'");
        $claim->execute([(int)$r['id']]);
        if ($claim->rowCount() !== 1) continue;
        $mail = json_decode((string)$r['body'], true);
        if (sendEmail((string)$r['email'], (string)$r['subject'], (string)($mail['text'] ?? ''), (string)($mail['html'] ?? ''), $cfg)) {
            $sent++;
        } elseif ((int)$r['attempts'] < 2) {
            $db->prepare("UPDATE mail_queue SET status = 'queued', attempts = attempts + 1, next_attempt_at = NOW() + INTERVAL 25 MINUTE WHERE id = ?")->execute([(int)$r['id']]);
            continue;
        }
        $drop->execute([(int)$r['id']]);
    }
    return $sent;
}

const MAIL_KINDS = ['submission', 'review', 'status', 'custom', 'appeal', 'account', 'bulk'];

function mailChoices(PDO $db, string $email): array {
    $st = $db->prepare("SELECT 1 FROM unsubscribed_emails WHERE email = ? LIMIT 1");
    $st->execute([$email]);
    $out = array_fill_keys(MAIL_KINDS, !$st->fetchColumn());
    $st = $db->prepare("SELECT type FROM email_preferences WHERE email = ? AND enabled = 0");
    $st->execute([$email]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $kind) if (isset($out[$kind])) $out[$kind] = false;
    return $out;
}

function mailChoose(PDO $db, string $email, array $set): array {
    $all = array_merge(mailChoices($db, $email), array_map('boolval', array_intersect_key($set, array_flip(MAIL_KINDS))));
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    $st = $db->prepare("INSERT INTO email_preferences (email, type, enabled) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE enabled = VALUES(enabled)");
    foreach ($all as $kind => $on) $st->execute([$email, $kind, $on ? 1 : 0]);
    $db->prepare(in_array(true, $all, true) ? "DELETE FROM unsubscribed_emails WHERE email = ?" : "INSERT IGNORE INTO unsubscribed_emails (email) VALUES (?)")->execute([$email]);
    $db->prepare("UPDATE users SET bulk_optout = ? WHERE email = ?")->execute([$all['bulk'] ? 0 : 1, $email]);
    if ($own) $db->commit();
    return $all;
}

function mailChoicesMove(PDO $db, string $from, string $to): void {
    if ($from === '' || $to === '' || !($off = array_filter(mailChoices($db, $from), static fn($on) => !$on))) return;
    mailChoose($db, $to, $off);
}

function unsubscribeAll(PDO $db, string $email): void {
    mailChoose($db, $email, array_fill_keys(MAIL_KINDS, false));
}

function isUnsubscribed(PDO $db, string $email, string $type = ''): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM unsubscribed_emails WHERE email = ?");
    $stmt->execute([$email]);
    if ($stmt->fetchColumn() > 0) return true;

    if ($type !== '') {
        $stmt = $db->prepare("SELECT enabled FROM email_preferences WHERE email = ? AND type = ?");
        $stmt->execute([$email, $type]);
        $row = $stmt->fetch();
        if ($row && (int)$row['enabled'] === 0) return true;
    }
    return false;
}

function mailT(?string $lang, string $key, array $params = []): string {
    if ($lang !== null && $lang !== '') return langFor($lang, $key, $params);
    return __($key, $params);
}

function mailSiteLang(array $cfg): string {
    return recipientLang($cfg, null);
}

function mailRequestLang(array $cfg): string {
    if (!empty($GLOBALS['__lang']['current'])) return langCurrent();
    return mailSiteLang($cfg);
}

function mailPlain(string $html): string {
    return htmlToText($html);
}

function getStatusHtml(string $state, ?string $lang = null): string {
    $colors = [
        'blocked'        => '#ef4444',
        'blocked_action' => '#ef4444',
        'deleted'        => '#ef4444',
        'reviewed'       => '#3b82f6',
        'awaiting'       => '#f59e0b',
        'in_review'      => '#f59e0b',
        'unblocked'      => '#3b82f6',
        'closed'         => '#6b7280',
        'reopened'       => '#8b5cf6',
    ];
    $word = isset($colors[$state]) ? mailT($lang, 'mail.st_' . $state) : $state;
    $color = $colors[$state] ?? '#e0e0e0';
    return '<strong style="color:' . $color . '">' . sanitize($word) . '</strong>';
}

function mailWhen(mixed $datetime, array $cfg): string {
    $at = dbInstant($datetime);
    return $at === null ? '' : timeWithZone($at, $cfg);
}

function reportMailState(array $r): string {
    if (!empty($r['archived']) && empty($r['blocked'])) return 'closed';
    return ['checked' => 'reviewed', 'opened' => 'in_review', 'pending' => 'awaiting'][reportState($r)] ?? 'blocked';
}

function reportMailTable(array $report, string $state, string $lang, array $cfg): array {
    $hash = static fn(array $r): string => '<code>' . sanitize((string)$r['infoHash']) . '</code>';
    $lines = array_map(static fn(array $r): string => '#' . (int)$r['id'] . ' ' . $hash($r) . ($state === '' ? ' ' . getStatusHtml(reportMailState($r), $lang) : ''), $report['torrents'] ?? [$report]);
    return [
        mailT($lang, 'mail.r_report_id')  => '#' . reportCase($report),
        mailT($lang, empty($report['group_id']) ? 'mail.r_info_hash' : 'mail.r_torrents') => empty($report['group_id']) ? $hash($report) : implode('<br>', $lines),
        mailT($lang, 'mail.r_date_filed') => mailWhen($report['timestamp'] ?? null, $cfg),
    ] + ($state === '' ? [] : [mailT($lang, 'mail.r_status') => getStatusHtml($state, $lang)]);
}

function mailDetailsPlain(array $details): string {
    $out = '';
    foreach ($details as $k => $v) $out .= $k . ': ' . html_entity_decode(strip_tags(str_replace('<br>', "\n  ", (string)$v)), ENT_QUOTES, 'UTF-8') . "\n";
    return $out;
}

function mailSubmissionConfirmationParts(array $report, array $cfg, string $lang): array {
    $id = reportCase($report);
    $unsubUrl = getUnsubscribeUrl((string)$report['email'], $cfg);
    $siteUrl = rtrim(trim((string)($cfg['site_url'] ?? '')), '/');
    $statusUrl = $siteUrl !== '' ? $siteUrl . '/?action=status' : '';
    $details = reportMailTable($report, 'awaiting', $lang, $cfg);
    $intro  = mailT($lang, 'mail.sub_body', ['id' => $id]);
    $check  = $statusUrl !== '' ? mailT($lang, 'mail.check_status', ['url' => $statusUrl]) : mailT($lang, 'mail.check_status_nourl');
    $notYou = mailT($lang, 'mail.not_you');
    $footer = mailT($lang, 'mail.sub_footer');
    $subject = mailT($lang, 'mail.sub_subject', ['id' => $id]);

    $plain = mailT($lang, 'mail.hello_plain') . "\n\n" . $intro . "\n\n" . $check . "\n\n" . mailDetailsPlain($details)
           . "\n" . $notYou . "\n\n" . $footer . "\n\n"
           . ($unsubUrl !== '' ? mailT($lang, 'mail.unsubscribe_plain', ['url' => $unsubUrl]) . "\n" : '');
    $checkHtml = sanitize($check);
    if ($statusUrl !== '') {
        $checkHtml = str_replace(sanitize($statusUrl), '<a href="' . sanitize($statusUrl) . '" style="color:#4a9eff;">' . sanitize($statusUrl) . '</a>', $checkHtml);
    }
    $html = buildEmailHtml([
        'title' => mailT($lang, 'mail.sub_title'),
        'greeting' => sanitize(mailT($lang, 'mail.hello_plain')),
        'body' => sanitize($intro) . '<br><br>' . $checkHtml . '<br><br>' . sanitize($notYou),
        'details' => $details,
        'footer_note' => $footer,
        'unsubscribe_url' => $unsubUrl,
        'lang' => $lang,
    ], $cfg);
    return ['subject' => $subject, 'plain' => $plain, 'html' => $html, 'unsubscribe' => $unsubUrl];
}

function sendSubmissionConfirmation(PDO $db, int|array $ids, array $cfg, ?string $lang = null): bool {
    $report = reportForMail($db, $ids);
    if (!$report || empty($report['email'])) return false;
    if (isUnsubscribed($db, $report['email'], 'submission')) return false;

    $m = mailSubmissionConfirmationParts($report, $cfg, $lang ?? mailRequestLang($cfg));
    $sent = sendEmail($report['email'], $m['subject'], $m['plain'], $m['html'], $cfg, $m['unsubscribe']);
    if ($sent) {
        $stmt = $db->prepare("INSERT INTO sent_emails (report_id, to_email, subject, message, info_hash) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([(int)$report['id'], $report['email'], $m['subject'], "Submission confirmation", $report['infoHash']]);
    }
    return $sent;
}

function sendReportMail(PDO $db, array $report, string $kind, string $state, array $say, array $cfg, string $lang): bool {
    $to = (string)($report['email'] ?? '');
    if ($to === '' || isUnsubscribed($db, $to, $kind)) return false;
    $unsubUrl = getUnsubscribeUrl($to, $cfg);
    $hello = mailT($lang, 'mail.hello_plain');
    $details = reportMailTable($report, $state, $lang, $cfg);
    $footer = (string)($say['footer'] ?? '');
    [$messageHtml, $messageText] = $say['message'] ?? ['', ''];
    if (!empty($report['group_id'])) $say['body'] .= '<br><br>' . sanitize(mailT($lang, 'mail.r_about', ['n' => count($report['torrents'] ?? [$report])]));
    $plain = $hello . "\n\n" . mailPlain($say['body']) . "\n\n"
           . ($messageText !== '' ? '--- ' . mailT($lang, 'mail.team_message') . " ---\n" . $messageText . "\n\n" : '')
           . mailDetailsPlain($details) . "\n" . ($footer !== '' ? $footer . "\n\n" : '')
           . mailT($lang, 'mail.unsubscribe_plain', ['url' => $unsubUrl]) . "\n";
    $html = buildEmailHtml(['title' => $say['title'] ?? $say['subject'], 'greeting' => sanitize($hello), 'body' => $say['body'], 'custom_message_html' => $messageHtml,
                            'details' => $details, 'footer_note' => $footer, 'unsubscribe_url' => $unsubUrl, 'lang' => $lang], $cfg);
    if (!sendEmail($to, $say['subject'], $plain, $html, $cfg, $unsubUrl)) return false;
    $db->prepare("INSERT INTO sent_emails (report_id, to_email, subject, message, message_format, info_hash) VALUES (?, ?, ?, ?, ?, ?)")
       ->execute([(int)$report['id'], $to, $say['subject'], $say['log'], $say['log_format'] ?? 'plain', $report['infoHash']]);
    return true;
}

function reportForMail(PDO $db, int|array $ids, string $table = 'reports'): ?array {
    $ids = array_values((array)$ids);
    if (!$ids) return null;
    $stmt = $db->prepare("SELECT * FROM `" . ($table === 'archives' ? 'archives' : 'reports') . "` WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") ORDER BY id");
    $stmt->execute($ids);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return $rows ? $rows[0] + ['torrents' => $rows] : null;
}

function sendUnderReviewNotification(PDO $db, int|array $ids, array $cfg, ?string $lang = null): bool {
    $report = reportForMail($db, $ids);
    if (!$report || !empty($report['no_mail'])) return false;
    $lang ??= mailSiteLang($cfg);
    return sendReportMail($db, $report, 'review', 'in_review', [
        'subject' => mailT($lang, 'mail.rev_subject', ['id' => reportCase($report)]), 'title' => mailT($lang, 'mail.rev_title'),
        'body' => sanitize(mailT($lang, 'mail.rev_body')), 'footer' => mailT($lang, 'mail.rev_footer'), 'log' => 'Report is now under review.',
    ], $cfg, $lang);
}

function sendStatusNotification(PDO $db, int|array $ids, string $newStatus, array $cfg, string $source = 'reports', ?string $lang = null): bool {
    $report = reportForMail($db, $ids, $source);
    if (!$report || !empty($report['no_mail'])) return false;
    $lang ??= mailSiteLang($cfg);
    $state = ['checked' => 'reviewed', 'blocked' => 'blocked_action', 'opened' => 'in_review', 'unblocked' => 'unblocked', 'archived' => 'closed', 'restored' => 'reopened'][$newStatus];
    return sendReportMail($db, $report, 'status', $state, [
        'subject' => mailT($lang, 'mail.stn_subject_' . $newStatus, ['id' => reportCase($report)]),
        'body' => mailT($lang, 'mail.stn_' . $newStatus . ($newStatus === 'blocked' && count($report['torrents']) > 1 ? '_many' : '')), 'log' => "Status changed to: $newStatus",
    ], $cfg, $lang);
}

function sendDeletionNotification(PDO $db, array $report, string $reason, array $cfg, ?string $lang = null): bool {
    if (!empty($report['no_mail'])) return false;
    $lang ??= mailSiteLang($cfg);
    return sendReportMail($db, $report, 'status', 'deleted', [
        'subject' => mailT($lang, 'mail.del_subject', ['id' => reportCase($report)]), 'body' => mailT($lang, 'mail.del_body', ['id' => reportCase($report)]),
        'message' => mailRichParts($reason, 'plain', $cfg), 'footer' => mailT($lang, 'mail.del_footer'),
        'log' => 'Report permanently deleted. Reason: ' . ($reason !== '' ? $reason : 'None'),
    ], $cfg, $lang);
}

const MAIL_TEAM_TEXT_MAX = 2000;

function mailRichParts(string $text, string $format, array $cfg): array {
    $text = trim($text);
    if ($text === '') return ['', ''];
    if (in_array($format, richtextRichFormats(), true)) {
        $html = richtextRenderForEmail($text, $format, $cfg);
        if ($html !== '') return [$html, htmlToText($html)];
    }
    return [nl2br(sanitize($text)), $text];
}

function sendCustomEmail(PDO $db, int $reportId, string $customMessage, array $cfg, ?string $lang = null, string $format = 'plain'): bool {
    $report = reportForMail($db, $reportId);
    if (!$report) return false;
    if (!empty($report['group_id'])) $report['torrents'] = reportCaseRows($db, $report);
    $customMessage = mb_substr(trim($customMessage), 0, MAIL_TEAM_TEXT_MAX, 'UTF-8');
    if (!in_array($format, array_merge(['plain'], richtextRichFormats()), true)) $format = 'plain';
    $lang ??= mailSiteLang($cfg);
    $states = array_unique(array_map('reportMailState', $report['torrents']));
    $state = count($states) > 1 ? '' : $states[0];
    return sendReportMail($db, $report, 'custom', $state, [
        'subject' => mailT($lang, 'mail.cus_subject', ['id' => reportCase($report)]), 'title' => mailT($lang, 'mail.cus_title', ['id' => reportCase($report)]),
        'body' => sanitize(mailT($lang, 'mail.cus_body')), 'message' => mailRichParts($customMessage, $format, $cfg),
        'footer' => mailT($lang, 'mail.cus_footer'), 'log' => $customMessage, 'log_format' => $format,
    ], $cfg, $lang);
}

function mailAppealConfirmationParts(array $appeal, array $cfg, string $lang): array {
    $isBlock = ($appeal['appeal_type'] ?? 'unblock') === 'block';
    $type = mailT($lang, $isBlock ? 'mail.app_type_block' : 'mail.app_type_unblock');
    $site = (string)($cfg['site_name'] ?? 'Tracker');
    $unsubUrl = getUnsubscribeUrl((string)$appeal['email'], $cfg);
    $details = [
        mailT($lang, 'mail.r_info_hash')    => '<code>' . sanitize((string)$appeal['infoHash']) . '</code>',
        mailT($lang, 'mail.r_request_type') => sanitize($type),
        mailT($lang, 'mail.r_date')         => mailWhen($appeal['timestamp'] ?? null, $cfg),
        mailT($lang, 'mail.r_status')       => getStatusHtml('awaiting', $lang),
    ];
    $say = mailT($lang, $isBlock ? 'mail.app_body_block' : 'mail.app_body_unblock');
    $notYou = mailT($lang, 'mail.not_you');
    $footer = mailT($lang, 'mail.app_footer');
    $subject = mailT($lang, 'mail.app_subject', ['type' => $type, 'site' => $site]);

    $plain = mailT($lang, 'mail.hello_plain') . "\n\n" . $say . "\n\n" . mailDetailsPlain($details)
           . "\n" . $notYou . "\n\n" . $footer . "\n\n"
           . ($unsubUrl !== '' ? mailT($lang, 'mail.unsubscribe_plain', ['url' => $unsubUrl]) . "\n" : '');
    $html = buildEmailHtml([
        'title' => mailT($lang, 'mail.app_title', ['type' => $type]),
        'greeting' => sanitize(mailT($lang, 'mail.hello_plain')),
        'body' => sanitize($say) . '<br><br>' . sanitize($notYou),
        'details' => $details,
        'footer_note' => $footer,
        'unsubscribe_url' => $unsubUrl,
        'lang' => $lang,
    ], $cfg);
    return ['subject' => $subject, 'plain' => $plain, 'html' => $html, 'unsubscribe' => $unsubUrl];
}

function sendAppealConfirmation(PDO $db, int $appealId, array $cfg, ?string $lang = null): bool {
    $stmt = $db->prepare("SELECT * FROM appeals WHERE id = ?");
    $stmt->execute([$appealId]);
    $appeal = $stmt->fetch();
    if (!$appeal || empty($appeal['email'])) return false;
    if (isUnsubscribed($db, $appeal['email'], 'appeal')) return false;

    $m = mailAppealConfirmationParts($appeal, $cfg, $lang ?? mailRequestLang($cfg));
    return sendEmail($appeal['email'], $m['subject'], $m['plain'], $m['html'], $cfg, $m['unsubscribe']);
}

function mailAppealDecisionParts(array $appeal, string $kind, array $cfg, string $lang, array $opts = []): array {
    $isBlock = ($appeal['appeal_type'] ?? 'unblock') === 'block';
    $type = mailT($lang, $isBlock ? 'mail.app_type_block' : 'mail.app_type_unblock');
    $site = (string)($cfg['site_name'] ?? 'Tracker');
    $colors = ['accepted' => '#22c55e', 'rejected' => '#ef4444'];
    if (!in_array($kind, ['accepted', 'rejected', 'reopened', 'auto_closed'], true)) $kind = 'rejected';
    $decision = mailT($lang, 'mail.apd_dec_' . $kind);
    $decisionHtml = isset($colors[$kind])
        ? '<span style="color:' . $colors[$kind] . '">' . sanitize($decision) . '</span>'
        : sanitize($decision);
    $unsubUrl = getUnsubscribeUrl((string)$appeal['email'], $cfg);

    if ($kind === 'reopened') {
        $subject = mailT($lang, 'mail.apd_subject_reopened', ['type' => $type, 'site' => $site]);
        $bodyHtml = sanitize(mailT($lang, $isBlock ? 'mail.apd_reopened_block' : 'mail.apd_reopened_unblock'));
        $statusLabel = mailT($lang, 'mail.r_status');
    } elseif ($kind === 'auto_closed') {
        $subject = mailT($lang, 'mail.apd_subject_auto_closed', ['type' => $type, 'site' => $site]);
        $bodyHtml = sanitize(mailT($lang, $isBlock ? 'mail.apd_auto_closed_block' : 'mail.apd_auto_closed_unblock'));
        $statusLabel = mailT($lang, 'mail.r_decision');
    } else {
        $subject = mailT($lang, 'mail.apd_subject_decided', ['type' => $type, 'decision' => $decision, 'site' => $site]);
        $bodyHtml = mailT($lang, $isBlock ? 'mail.apd_body_block' : 'mail.apd_body_unblock', ['decision' => $decisionHtml]);
        if (!empty($opts['listed'])) {
            $bodyHtml .= ' ' . sanitize(mailT($lang, $isBlock ? 'mail.apd_listed_block' : 'mail.apd_listed_unblock'));
        }
        $statusLabel = mailT($lang, 'mail.r_decision');
    }
    $details = [
        mailT($lang, 'mail.r_info_hash')    => '<code>' . sanitize((string)($appeal['infoHash'] ?? '')) . '</code>',
        mailT($lang, 'mail.r_request_type') => sanitize($type),
        $statusLabel                        => '<strong>' . $decisionHtml . '</strong>',
    ];
    $response = mb_substr(trim((string)($opts['response'] ?? '')), 0, MAIL_TEAM_TEXT_MAX, 'UTF-8');
    [$responseHtml, $responseText] = mailRichParts($response, (string)($opts['response_format'] ?? 'plain'), $cfg);
    $greeting = mailT($lang, 'mail.hello_plain');

    $plain = $greeting . "\n\n" . mailPlain($bodyHtml) . "\n\n"
           . ($response !== '' ? '--- ' . mailT($lang, 'mail.team_message') . " ---\n" . $responseText . "\n\n" : '')
           . mailDetailsPlain($details)
           . ($unsubUrl !== '' ? "\n" . mailT($lang, 'mail.unsubscribe_plain', ['url' => $unsubUrl]) . "\n" : '');
    $html = buildEmailHtml([
        'title' => $subject,
        'greeting' => sanitize($greeting),
        'body' => $bodyHtml,
        'details' => $details,
        'custom_message_html' => $responseHtml,
        'unsubscribe_url' => $unsubUrl,
        'lang' => $lang,
    ], $cfg);
    return ['subject' => $subject, 'plain' => $plain, 'html' => $html, 'unsubscribe' => $unsubUrl];
}

function sendAppealDecision(PDO $db, array $appeal, string $kind, array $cfg, array $opts = [], ?string $lang = null): bool {
    $to = trim((string)($appeal['email'] ?? ''));
    if ($to === '' || isUnsubscribed($db, $to, 'appeal')) return false;
    $m = mailAppealDecisionParts($appeal, $kind, $cfg, $lang ?? mailSiteLang($cfg), $opts);
    return sendEmail($to, $m['subject'], $m['plain'], $m['html'], $cfg, $m['unsubscribe']);
}

function buildEmailHtml(array $data, array $cfg): string {
    $lang = isset($data['lang']) && is_string($data['lang']) && $data['lang'] !== '' ? $data['lang'] : null;
    $title = htmlspecialchars((string)($data['title'] ?? ''), ENT_QUOTES, 'UTF-8');
    $greeting = $data['greeting'] ?? '';
    $body = $data['body'] ?? '';
    $bodyHtml = $body;
    $details = $data['details'] ?? [];
    $footerNote = $data['footer_note'] ?? '';
    $unsubUrl = $data['unsubscribe_url'] ?? '';
    $siteName = htmlspecialchars((string)($cfg['site_name'] ?? 'Tracker'), ENT_QUOTES, 'UTF-8');

    $rows = '';
    foreach ($details as $label => $value) {
        $label = htmlspecialchars((string)$label, ENT_QUOTES, 'UTF-8');
        $rows .= "<tr><td style='padding:8px 14px;color:#8899aa;white-space:nowrap;font-size:13px;border-bottom:1px solid #1a1a2e;'>$label</td>" .
                 "<td style='padding:8px 14px;color:#e0e0e0;font-size:13px;border-bottom:1px solid #1a1a2e;'>$value</td></tr>";
    }

    $customBlock = '';
    $customHtml = (string)($data['custom_message_html'] ?? '');
    if ($customHtml !== '') {
        $teamWord = sanitize(mailT($lang, 'mail.team_message'));
        $customBlock = <<<HTML
        <div style="margin:16px 0;padding:14px 18px;background:#0d1117;border-left:3px solid #4a9eff;border-radius:4px;">
            <p style="color:#8899aa;font-size:11px;text-transform:uppercase;letter-spacing:0.5px;margin:0 0 8px;">{$teamWord}</p>
            <div style="color:#e0e0e0;margin:0;line-height:1.6;">{$customHtml}</div>
        </div>
HTML;
    }

    $footerNoteHtml = '';
    if ($footerNote) {
        $footerNoteHtml = '<p style="color:#8899aa;font-size:12px;margin:16px 0 0;font-style:italic;">' . sanitize($footerNote) . '</p>';
    }

    $actionBlock = '';
    $actionUrl = trim((string)($data['action_url'] ?? ''));
    if ($actionUrl !== '' && preg_match('#^https?://#i', $actionUrl)) {
        $actionLabel = sanitize((string)(($data['action_label'] ?? '') !== '' ? $data['action_label'] : mailT($lang, 'mail.open_link')));
        $safeUrl = sanitize($actionUrl);
        $fallback = sanitize(mailT($lang, 'mail.button_fallback'));
        $actionBlock = <<<HTML
        <div style="text-align:center;margin:22px 0 10px;">
            <a href="{$safeUrl}" style="display:inline-block;background:#4a9eff;color:#04121f;font-weight:600;font-size:14px;padding:11px 26px;border-radius:6px;text-decoration:none;">{$actionLabel}</a>
        </div>
        <p style="color:#8899aa;font-size:11px;margin:0 0 14px;text-align:center;">{$fallback}<br>
        <a href="{$safeUrl}" style="color:#4a9eff;font-size:11px;word-break:break-all;">{$safeUrl}</a></p>
HTML;
    }

    $footerHtml = mailFooterHtml($cfg, $lang, (string)$unsubUrl, 'dark');
    $htmlLang = sanitize($lang ?? langCurrent());

    return <<<HTML
<!DOCTYPE html><html lang="{$htmlLang}"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>
<body style="margin:0;padding:0;background:#0a0a1a;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,monospace,sans-serif;">
<div style="max-width:600px;margin:20px auto;background:#111;border:1px solid #2a2a3e;border-radius:8px;overflow:hidden;">
<div style="background:linear-gradient(135deg,#1a1a2e 0%,#16213e 100%);padding:24px;text-align:center;border-bottom:1px solid #2a2a3e;">
<h2 style="color:#4a9eff;margin:0;font-size:18px;font-weight:600;">{$title}</h2>
<p style="color:#5a6a7a;margin:6px 0 0;font-size:12px;">{$siteName}</p>
</div>
<div style="padding:24px;color:#e0e0e0;">
<p style="color:#ccc;margin:0 0 16px;">{$greeting}</p>
<div style="line-height:1.7;margin:0 0 16px;">{$bodyHtml}</div>
{$actionBlock}
{$customBlock}
<table style="width:100%;border-collapse:collapse;margin:20px 0;background:#0a0a1a;border-radius:6px;overflow:hidden;">{$rows}</table>
{$footerNoteHtml}
</div>
{$footerHtml}
</div></body></html>
HTML;
}

function mailSenderIdentity(array $cfg): string {
    $s = (string)preg_replace('/\s*[\r\n]+\s*/u', ', ', trim((string)($cfg['mail_sender_address'] ?? '')));
    $s = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
    return mb_substr($s, 0, 300, 'UTF-8');
}

function mailFooterHtml(array $cfg, ?string $lang, string $unsubUrl, string $theme = 'dark'): string {
    $dark = $theme !== 'light';
    $siteName  = htmlspecialchars((string)($cfg['site_name'] ?? 'Tracker'), ENT_QUOTES, 'UTF-8');
    $siteEmail = htmlspecialchars((string)($cfg['site_email'] ?? ''), ENT_QUOTES, 'UTF-8');
    $ident     = htmlspecialchars(mailSenderIdentity($cfg), ENT_QUOTES, 'UTF-8');
    $box   = $dark ? 'padding:16px 24px;background:#0a0a14;text-align:center;border-top:1px solid #2a2a3e;'
                   : 'margin:24px 0 0;padding:16px 24px;background:#f4f5f7;text-align:center;border-top:1px solid #d9dce1;';
    $link  = $dark ? 'color:#8ab4f8;font-size:12px;text-decoration:underline;' : 'color:#1a5fb4;font-size:12px;text-decoration:underline;';
    $small = $dark ? 'color:#8899aa;font-size:11px;margin:8px 0 0;line-height:1.5;' : 'color:#555b66;font-size:11px;margin:8px 0 0;line-height:1.5;';
    $font  = $dark ? '' : 'font-family:Arial,Helvetica,sans-serif;';
    $out  = '<div style="' . $font . $box . '">';
    if ($unsubUrl !== '') {
        $out .= '<a href="' . sanitize($unsubUrl) . '" style="' . $link . '">' . sanitize(mailT($lang, 'mail.manage_prefs')) . '</a>';
    }
    $out .= '<p style="' . $small . '">' . $siteName . ($siteEmail !== '' ? ' &bull; ' . $siteEmail : '') . '</p>';
    if ($ident !== '') $out .= '<p style="' . $small . '">' . $ident . '</p>';
    return $out . '</div>';
}

function mailFooterText(array $cfg, ?string $lang, string $unsubUrl): string {
    $lines = [];
    if ($unsubUrl !== '') $lines[] = mailT($lang, 'mail.unsubscribe_plain', ['url' => $unsubUrl]);
    $site = trim((string)($cfg['site_name'] ?? ''));
    $mail = trim((string)($cfg['site_email'] ?? ''));
    if ($site !== '' || $mail !== '') $lines[] = $site . (($site !== '' && $mail !== '') ? ' - ' : '') . $mail;
    $ident = mailSenderIdentity($cfg);
    if ($ident !== '') $lines[] = $ident;
    return implode("\n", $lines);
}

function buildEmailHtmlBare(string $title, string $bodyHtml, array $cfg, string $unsubUrl, ?string $lang = null): string {
    $htmlLang = sanitize($lang ?? langCurrent());
    return '<!DOCTYPE html><html lang="' . $htmlLang . '"><head><meta charset="UTF-8">'
         . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
         . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title></head>'
         . '<body style="margin:0;padding:0;background:#ffffff;">' . $bodyHtml
         . mailFooterHtml($cfg, $lang, $unsubUrl, 'light') . '</body></html>';
}
