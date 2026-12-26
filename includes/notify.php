<?php

function userAlertDays(array $cfg): int { return max(0, min(30, (int)($cfg['account_alert_days'] ?? 7))); }
function usersNotifyExpiryDays(array $cfg): int { return max(0, min(30, (int)($cfg['users_notify_expiry_days'] ?? 3))); }

function recipientLang(array $cfg, ?array $user): string
{
    $ok = static fn(string $c): bool => $c !== '' && langSupported($cfg, $c);
    $mine = strtolower(trim((string)($user['language'] ?? '')));
    if ($ok($mine)) return $mine;
    $uid = (int)($user['id'] ?? 0);
    if ($uid > 0 && isset($_SESSION) && is_array($_SESSION) && (int)($_SESSION['user_id'] ?? 0) === $uid
        && !empty($GLOBALS['__lang']['current'])) {
        $now = strtolower(langCurrent());
        if ($ok($now)) return $now;
    }
    $site = strtolower(trim((string)($cfg['default_language'] ?? '')));
    if ($site !== 'auto' && $ok($site)) return $site;
    return LANG_FALLBACK;
}

function recipientLangOf(PDO $db, ?array $cfg, int $userId): string
{
    $cfg = $cfg ?? (is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : []);
    $row = null;
    if ($userId > 0) {
        try {
            $st = $db->prepare("SELECT id, language FROM users WHERE id = ?");
            $st->execute([$userId]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\Throwable $e) { $row = null; }
    }
    return recipientLang($cfg, $row);
}

function userNotify(PDO $db, int $userId, string $type, string $title, string $body = '', ?string $link = null, ?int $senderId = null,
                    ?string $rich = null, ?string $richFormat = null): void {
    $link = ($link !== null && preg_match('/^\?action=[A-Za-z0-9_\-]+(?:&[A-Za-z0-9_\-]+=[A-Za-z0-9_.\-%]*)*(?:#[A-Za-z0-9_\-]+)?$/', $link)
             && strlen($link) <= 255) ? $link : null;
    $cols = ['user_id', 'type', 'title', 'body'];
    $vals = [$userId, mb_substr($type, 0, 32), mb_substr($title, 0, 190), $body !== '' ? $body : null];
    if ($link !== null) { $cols[] = 'link'; $vals[] = $link; }
    if ($rich !== null && trim($rich) !== '' && in_array($richFormat, array_merge(richtextRichFormats(), ['html']), true)) {
        $rich = trim($rich);
        if (strlen($rich) > 60000) $rich = rtrim(mb_strcut($rich, 0, 60000, 'UTF-8'));
        $cols[] = 'rich'; $vals[] = $rich;
        $cols[] = 'rich_format'; $vals[] = $richFormat;
    }
    if ($senderId !== null && $senderId > 0) { $cols[] = 'sender_id'; $vals[] = $senderId; }
    $db->prepare("INSERT INTO user_notifications (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")->execute($vals);
}

function userNotifyMail(PDO $db, array $cfg, array $user, string $subject, string $bodyText, array $opts = []): string {
    $email = trim((string)($user['email'] ?? ''));
    if ($email === '') return 'no_address';
    $transactional = !empty($opts['transactional']);
    if ($transactional) $db->prepare("DELETE FROM mail_queue WHERE batch_id = 'account' AND status = 'queued' AND user_id = ? AND subject = ?")->execute([(int)($user['id'] ?? 0), mb_substr($subject, 0, 255)]);
    if (!$transactional && isUnsubscribed($db, $email, 'account')) return 'opted_out';
    $lang = (string)($opts['lang'] ?? recipientLang($cfg, $user));
    try {
        ob_start();
        $unsub = (!$transactional) ? getUnsubscribeUrl($email, $cfg) : '';
        $plain = $bodyText . (!empty($opts['action_url']) ? "\n\n" . $opts['action_url'] : '');
        $html = buildEmailHtml([
            'title' => $opts['title'] ?? $subject,
            'greeting' => langFor($lang, 'mail.hello', ['name' => sanitize($user['username'] ?? '')]),
            'body' => !empty($opts['body_html']) ? (string)$opts['body_html'] : nl2br(sanitize($bodyText)),
            'action_url' => $opts['action_url'] ?? '',
            'action_label' => $opts['action_label'] ?? '',
            'details' => [], 'unsubscribe_url' => $unsub, 'lang' => $lang,
        ], $cfg);
        $sent = @sendEmail($email, $subject, $plain, $html, $cfg, $unsub);
        ob_end_clean();
        if ($sent) return 'sent';
        return $transactional && empty($opts['once']) && mailLater($db, (int)($user['id'] ?? 0) ?: null, $email, $subject, $plain, $html) ? 'later' : 'failed';
    } catch (\Throwable $e) {
        if (ob_get_level()) ob_end_clean();
        error_log('[mail] ' . $e->getMessage());
        return 'failed';
    }
}

function accountMailAllow(array $cfg, int $userId, string $to, bool $confirmed, bool $count = true): bool {
    $max = max(0, (int)($cfg['account_mail_per_hour'] ?? 3));
    $cap = max(0, (int)($cfg['account_mail_daily_cap'] ?? 200));
    $counted = ['u' . $userId, hash('sha256', mb_strtolower(trim($to)))];
    foreach ($counted as $one) if (!rateLimitPeek('account_mail', $one, $max)) return false;
    if (!$count) return true;
    if (!$confirmed && $cap > 0 && !mailDayAllow(rateLimitDir() . '/_account_mail.json', $cap)) return false;
    foreach ($counted as $one) rateLimitAllow('account_mail', $one, $max);
    return true;
}

function userUnreadCount(PDO $db, int $userId): int {
    $st = $db->prepare("SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND read_at IS NULL");
    $st->execute([$userId]);
    return (int)$st->fetchColumn();
}

function userPulseCounts(PDO $db, array $cfg, array $user): array
{
    $id = (int)$user['id'];
    $pm = pmEnabled($cfg);
    $out = ['unread' => userUnreadCount($db, $id), 'unread_pm' => $pm ? pmUnreadCount($db, $id) : 0, 'unread_pm_friend' => $pm ? pmUnreadCountFriends($db, $id) : 0];
    if (shoutEnabled($cfg) && userCan($db, $cfg, 'shout.view')) {
        $n = shoutUnreadCounts($db, $cfg, $user);
        $out += ['unread_shout' => $n['shout'], 'unread_shout_friend' => $n['shout_friend'], 'unread_shout_mention' => $n['mention']];
    }
    if (commentsEnabled($cfg)) {
        $n = commentUnreadCounts($db, $id);
        $out += ['unread_comment' => $n['comment'], 'unread_comment_mention' => $n['comment_mention'], 'unread_comment_reply' => $n['comment_reply']];
    }
    return $out;
}

function navUnreadCounts(PDO $db, array $cfg, array $user, bool $shoutBadge, bool $all = false): array {
    $out = ['notif' => 0, 'pm' => 0, 'shout' => null, 'all' => null];
    try {
        if ($all) {
            $n = userPulseCounts($db, $cfg, $user);
            return ['notif' => $n['unread'], 'pm' => $n['unread_pm'], 'shout' => $shoutBadge ? ($n['unread_shout'] ?? 0) : null, 'all' => $n];
        }
        $uid = (int)$user['id'];
        $out['notif'] = userUnreadCount($db, $uid);
        $out['pm'] = pmEnabled($cfg) ? pmUnreadCount($db, $uid) : 0;
        if ($shoutBadge) $out['shout'] = (int)(shoutUnreadCounts($db, $cfg, $user)['shout'] ?? 0);
        return $out;
    } catch (\Throwable $e) {
        return ['notif' => 0, 'pm' => 0, 'shout' => null, 'all' => null];
    }
}

const USER_ALERTS = ['password' => 'notify.password_changed', 'reset' => 'notify.password_reset', 'email' => 'notify.email_changed', 'email_removed' => 'notify.email_removed',
                     'twofa_on' => 'notify.twofa_on', 'twofa_off' => 'notify.twofa_off', 'linked' => 'notify.bridge_linked', 'unlinked' => 'notify.bridge_unlinked',
                     'deleting' => 'notify.deleting'];

const USER_ALERTS_PER_HOUR = 6;

function userAlert(PDO $db, array $cfg, array $user, string $kind, array $with = [], string $by = 'member'): void {
    $days = userAlertDays($cfg);
    $always = in_array($kind, ['email', 'email_removed', 'linked', 'unlinked', 'deleting'], true);
    if ((int)($user['email_verified'] ?? 0) !== 1 || trim((string)($user['email'] ?? '')) === '') return;
    if ($days === 0 && !$always) return;
    if ($kind === 'deleting' && $days > 0) $days = max($days, accountDeleteDays($cfg));
    if (!in_array($kind, ['email', 'email_removed', 'deleting'], true) && !rateLimitAllow('account_alert', 'u' . (int)$user['id'], USER_ALERTS_PER_HOUR, 3600)) return;
    $lang = recipientLang($cfg, $user);
    $title = langFor($lang, USER_ALERTS[$kind], $with);
    $lines = [$title . '.'];
    if ($kind === 'email') $lines[] = langFor($lang, 'mail.alert_email_now', $with);
    if ($kind === 'deleting') $lines[] = langFor($lang, 'mail.alert_deleting', $with);
    $button = [];
    if ($by === 'staff') {
        $lines[] = langFor($lang, 'mail.changed_by_admin');
    } else {
        $from = $by === 'member' ? implode(', ', array_filter([userAgentName((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), getClientIp($cfg)])) : '';
        $lines[] = langFor($lang, $from !== '' ? 'mail.alert_when_where' : 'mail.alert_when', ['when' => timeWithZone(time(), $cfg, $user), 'where' => $from]);
        $lines[] = langFor($lang, 'mail.alert_you');
        $lines[] = $days > 0 ? langFor($lang, $kind === 'deleting' ? 'mail.alert_not_you_deleting' : 'mail.alert_not_you', ['days' => plural($days, 'info.days', [], $lang)]) : langFor($lang, 'mail.alert_answer');
        if ($days > 0) {
            $token = userTokenIssue($db, (int)$user['id'], 'notme', $days * 86400, false, (string)json_encode(['kind' => $kind, 'with' => $with, 'email' => trim((string)$user['email'])], JSON_UNESCAPED_UNICODE));
            $button = ['action_url' => mailAbsoluteUrl($cfg, '?action=notme&token=' . $token), 'action_label' => langFor($lang, 'mail.alert_button')];
        }
    }
    userNotifyMail($db, $cfg, $user, ($cfg['site_name'] ?? 'Tracker') . ' — ' . $title, implode("\n\n", $lines),
        ['title' => $title, 'transactional' => true, 'lang' => $lang] + $button);
}
