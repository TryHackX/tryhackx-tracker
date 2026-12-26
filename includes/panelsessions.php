<?php
const PANEL_BROWSER_COOKIE = 'thx_panel';
const PANEL_PLACE_DAYS = 30;

function panelPlaceMail(array $cfg): string {
    $who = (string)($cfg['panel_place_mail'] ?? 'self');
    return in_array($who, ['off', 'self', 'both'], true) ? $who : 'self';
}

function panelSessionOpen(PDO $db, array $cfg, ?array $user): void {
    try {
        $cookie = strInput($_COOKIE, PANEL_BROWSER_COOKIE);
        if (!preg_match('/^[a-f0-9]{32}$/', $cookie)) $cookie = bin2hex(random_bytes(16));
        if (!headers_sent()) setcookie(PANEL_BROWSER_COOKIE, $cookie, cookieBaseParams($cfg, ['expires' => time() + 365 * 86400]));
        $here = panelPlace($cfg, $user !== null ? (int)$user['id'] : null, $user['username'] ?? (string)($cfg['admin_username'] ?? 'admin'), hash('sha256', $cookie));
        $new = panelPlaceIsNew($db, $here);
        panelSessionWrite($db, $here);
        if ($new) panelPlaceTell($db, $cfg, $user, $here);
    } catch (\Throwable $e) {
        error_log('[panel] this session is not on the list: ' . $e->getMessage());
    }
}

function panelPlace(array $cfg, ?int $userId, string $name, string $browser): array {
    return ['user' => $userId, 'name' => $name, 'browser' => $browser, 'ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), 'ip' => getClientIp($cfg)];
}

function panelSessionWrite(PDO $db, array $here): void {
    $db->prepare("INSERT INTO panel_sessions (user_id, name, browser, ua, ip, started_at, seen_at) VALUES (?, ?, ?, ?, ?, ?, NOW())")
       ->execute([$here['user'], $here['name'], $here['browser'], $here['ua'], $here['ip'], dbDatetime((int)($_SESSION['login_time'] ?? time()))]);
    $_SESSION['panel_row'] = (int)$db->lastInsertId();
}

function panelPlaceIsNew(PDO $db, array $here): bool {
    $st = $db->prepare("SELECT browser, ua, ip FROM panel_sessions WHERE user_id <=> ? AND seen_at >= NOW() - INTERVAL " . PANEL_PLACE_DAYS . " DAY");
    $st->execute([$here['user']]);
    $was = $st->fetchAll(PDO::FETCH_ASSOC);
    $near = ipBucket($here['ip']);
    if (!$was) {
        $st = $db->prepare("SELECT DISTINCT ip FROM audit_log WHERE (actor_id = ? OR (? IS NULL AND actor_type = 'owner')) AND action = 'login.ok' AND ok = 1 AND at >= NOW() - INTERVAL " . PANEL_PLACE_DAYS . " DAY");
        $st->execute([$here['user'], $here['user']]);
        return !in_array($near, array_map('ipBucket', $st->fetchAll(PDO::FETCH_COLUMN)), true);
    }
    foreach ($was as $w) {
        if (hash_equals((string)$w['browser'], $here['browser'])) return false;
        if (ipBucket((string)$w['ip']) === $near && userAgentName((string)$w['ua']) === userAgentName($here['ua'])) return false;
    }
    return true;
}

function panelPlaceTell(PDO $db, array $cfg, ?array $user, array $here): void {
    $who = panelPlaceMail($cfg);
    if ($who === 'off') return;
    register_shutdown_function(static function () use ($db, $cfg, $user, $here, $who): void {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        $owner = ownerToTell($db, $cfg);
        $tell = [];
        if ($user !== null && !userIsRootAdmin($user, $cfg) && (int)$user['email_verified'] === 1) $tell[] = [$user, true];
        if (!$tell) $tell[] = [$owner, $user === null || userIsRootAdmin($user, $cfg)];
        elseif ($who === 'both') $tell[] = [$owner, false];
        foreach ($tell as [$to, $own]) {
            if (!rateLimitAllow('panel_place', 'u' . (int)($to['id'] ?? 0), 10, 3600)) continue;
            $lang = recipientLang($cfg, $to);
            $title = langFor($lang, 'mail.panel_place');
            $where = implode(', ', array_filter([userAgentName($here['ua']), $here['ip']]));
            $lines = [langFor($lang, 'mail.panel_place_body', ['name' => $here['name']]),
                      langFor($lang, 'mail.alert_when_where', ['when' => timeWithZone(time(), $cfg, $to), 'where' => $where]),
                      ...($own ? [langFor($lang, 'mail.alert_you'), langFor($lang, 'mail.panel_place_not_you')] : [langFor($lang, 'mail.panel_place_other')])];
            if (!empty($to['id'])) userNotify($db, (int)$to['id'], 'account', $title, $lines[0] . ' ' . $lines[1]);
            $mine = $user !== null && $own && !userIsRootAdmin($user, $cfg);
            userNotifyMail($db, $cfg, $to, ($cfg['site_name'] ?? 'Tracker') . ' — ' . $title, implode("\n\n", $lines), [
                'title' => $title, 'transactional' => true, 'lang' => $lang,
                'action_url' => mailAbsoluteUrl($cfg, $mine ? '?action=account#acc-change' : '?action=' . adminLoginPath($cfg) . '&next=admin#panel-sessions'),
                'action_label' => langFor($lang, $mine ? 'common.go_account' : 'mail.panel_place_button')]);
        }
    });
}

function panelSessionHere(PDO $db, array $cfg): bool {
    try {
        $row = false;
        if (!empty($_SESSION['panel_row'])) {
            $st = $db->prepare("SELECT ended_at, seen_at FROM panel_sessions WHERE id = ?");
            $st->execute([(int)$_SESSION['panel_row']]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        }
        $active = (int)($_SESSION['last_activity'] ?? time());
        if (!$row) {
            $id = (int)($_SESSION['admin_via_user'] ?? 0);
            $user = $id > 0 ? userFindById($db, $id) : null;
            $cookie = strInput($_COOKIE, PANEL_BROWSER_COOKIE);
            panelSessionWrite($db, panelPlace($cfg, $user !== null ? $id : null, $user['username'] ?? (string)($cfg['admin_username'] ?? 'admin'), $cookie !== '' ? hash('sha256', $cookie) : ''));
        } elseif ($row['ended_at'] !== null) {
            return false;
        } elseif ($active - (int)dbInstant($row['seen_at']) >= 60) {
            $db->prepare("UPDATE panel_sessions SET seen_at = ?, ip = ?, ua = ? WHERE id = ?")
               ->execute([dbDatetime($active), getClientIp($cfg), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), (int)$_SESSION['panel_row']]);
        }
    } catch (\Throwable $e) {
        error_log('[panel] the list of sessions cannot be read: ' . $e->getMessage());
    }
    return true;
}

function panelSessionEnd(PDO $db, int $id): int {
    $st = $db->prepare("UPDATE panel_sessions SET ended_at = NOW() WHERE id = ? AND ended_at IS NULL");
    $st->execute([$id]);
    return $st->rowCount();
}
function panelSessionsEnd(PDO $db, ?int $userId, int $keep = 0): int {
    $st = $db->prepare("UPDATE panel_sessions SET ended_at = NOW() WHERE user_id <=> ? AND ended_at IS NULL AND id <> ?");
    $st->execute([$userId, $keep]);
    return $st->rowCount();
}

function panelSessionsOpen(PDO $db, array $cfg, ?int $userId = null): array {
    $idle = max(0, (int)($cfg['admin_session_idle_minutes'] ?? 60));
    $fixed = max(0, (int)($cfg['admin_session_absolute_hours'] ?? 12));
    $st = $db->prepare("SELECT id, user_id, name, ua, ip, started_at, seen_at FROM panel_sessions
                         WHERE ended_at IS NULL AND seen_at >= NOW() - INTERVAL ? MINUTE AND started_at >= NOW() - INTERVAL ? HOUR AND (? IS NULL OR user_id = ?)
                         ORDER BY seen_at DESC, id DESC LIMIT 100");
    $st->execute([$idle ?: PANEL_PLACE_DAYS * 1440, $fixed ?: PANEL_PLACE_DAYS * 24, $userId, $userId]);
    return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'current' => (int)$r['id'] === (int)($_SESSION['panel_row'] ?? 0), 'name' => (string)$r['name'],
        'account' => $r['user_id'] !== null, 'device' => userAgentName((string)$r['ua']), 'ip' => (string)$r['ip'],
        'started' => dbInstant($r['started_at']), 'seen' => dbInstant($r['seen_at'])], $st->fetchAll(PDO::FETCH_ASSOC));
}

function panelSessionsPrune(PDO $db): int {
    return (int)$db->exec("DELETE FROM panel_sessions WHERE seen_at < NOW() - INTERVAL " . PANEL_PLACE_DAYS . " DAY LIMIT 1000");
}
