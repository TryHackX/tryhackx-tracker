<?php
require_once __DIR__ . '/queues.php';

function digestEnabled(array $cfg): bool { return (($cfg['digest_enabled'] ?? '0') === '1'); }
function digestHours(array $cfg): int    { return max(1, min(168, (int)($cfg['digest_hours'] ?? 24) ?: 24)); }
function digestMin(array $cfg): int      { return max(0, min(10000, (int)($cfg['digest_min'] ?? 1))); }

function digestAddress(array $cfg): string
{
    $clean = static fn(string $a): string => str_replace([chr(13), chr(10)], '', trim($a));
    $own = $clean((string)($cfg['digest_to'] ?? ''));
    if ($own !== '') return filter_var($own, FILTER_VALIDATE_EMAIL) ? $own : '';
    $site = $clean((string)($cfg['site_email'] ?? ''));
    return filter_var($site, FILTER_VALIDATE_EMAIL) ? $site : '';
}

function digestDue(array $cfg, ?int $now = null): bool
{
    $now = $now ?? time();
    $last = (int)($cfg['digest_last_at'] ?? 0);
    return $last <= 0 || ($now - $last) >= digestHours($cfg) * 3600;
}

function digestLines(array $counts): array
{
    $out = [];
    foreach (array_filter($counts) as $queue => $n) $out[$queue] = __('digest.line_' . $queue, ['n' => $n]);
    return $out;
}

function digestTick(PDO $db, array $cfg, ?int $now = null): array
{
    $now = $now ?? time();
    $res = ['enabled' => digestEnabled($cfg), 'due' => false, 'total' => 0,
            'sent' => false, 'skipped' => null, 'counts' => []];
    if (!$res['enabled']) return $res;
    if (!digestDue($cfg, $now)) { $res['skipped'] = 'not_due'; return $res; }
    $res['due'] = true;

    $counts = queueCounts($db, $cfg);
    $res['counts'] = $counts;
    $res['total'] = array_sum($counts);
    if ($res['total'] < max(1, digestMin($cfg))) { $res['skipped'] = 'below_threshold'; return $res; }

    $to = digestAddress($cfg);
    if ($to === '') { $res['skipped'] = 'no_address'; return $res; }

    $site = (string)($cfg['site_name'] ?? 'Tracker');
    if (!ownerMail($db, $cfg, plural($res['total'], 'digest.subject', ['site' => $site]),
                   [__('digest.intro', ['site' => $site]), array_values(digestLines($counts)), __('digest.outro')], '?action=admin', __('digest.open_panel'))) {
        $res['skipped'] = 'send_failed';
        return $res;
    }

    setSettings($db, ['digest_last_at' => (string)$now]);
    $res['sent'] = true;
    return $res;
}

function ownerMail(PDO $db, array $cfg, string $subject, array $parts, string $page, string $button): bool
{
    $to = digestAddress($cfg);
    if ($to === '') return false;
    $url = mailAbsoluteUrl($cfg, $page);
    $plain = $body = '';
    foreach ($parts as $part) {
        if (is_array($part)) {
            $plain .= implode('', array_map(static fn(string $l): string => "  * $l\n", $part)) . "\n";
            $body .= '<ul style="padding-left:18px;">' . implode('', array_map(static fn(string $l): string => '<li style="margin:4px 0;">' . sanitize($l) . '</li>', $part)) . '</ul>';
        } else {
            $plain .= "$part\n\n";
            $body .= '<p>' . sanitize($part) . '</p>';
        }
    }
    $plain = rtrim($plain) . ($url !== '' ? "\n$url" : '');
    $html = buildEmailHtml(['title' => $subject, 'greeting' => '', 'body' => $body, 'action_url' => $url, 'action_label' => $button, 'details' => [], 'unsubscribe_url' => ''], $cfg);
    try { $sent = (bool)@sendEmail($to, $subject, $plain, $html, $cfg); } catch (\Throwable $e) { $sent = false; }
    if (!$sent) return false;
    try {
        $db->prepare("INSERT INTO sent_emails (report_id, to_email, subject, message, info_hash) VALUES (0, ?, ?, ?, NULL)")
           ->execute([$to, mb_substr($subject, 0, 255), $plain]);
    } catch (\Throwable $e) {}
    return true;
}

function whitelistFileAlarm(PDO $db, array $cfg, ?int $now = null): bool
{
    $now = $now ?? time();
    $state = whitelistStateRead();
    $since = (int)($state['regen_needed_since'] ?? 0);
    if (empty($state['regen_needed']) || $since <= 0 || $now - $since < 900 || $now - (int)($state['alarm_at'] ?? 0) < 3600) return false;
    $sent = ownerMail($db, $cfg, __('mail.list_subject', ['site' => (string)($cfg['site_name'] ?? 'Tracker')]),
                      [__('mail.list_body', ['n' => intdiv($now - $since, 60)]), (string)($state['last_error'] ?? '') ?: __('mail.list_no_reason')],
                      '?action=admin-whitelist', __('mail.switch_open'));
    if ($sent) whitelistStateUpdate(static function (array &$s) use ($now) { $s['alarm_at'] = $now; });
    return $sent;
}
