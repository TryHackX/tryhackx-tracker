<?php
foreach (['db_clock', 'jobs', 'mail', 'whitelist', 'schedule', 'netlimit', 'backup', 'trackerping', 'stats_timeline', 'queues', 'digest'] as $f) require_once __DIR__ . '/' . $f . '.php';

const STATE_EVERY = 300;
const STATE_LATE_AFTER = 900;
const STATE_MAIL_AFTER = 3;
const STATE_TELLS = ['disk', 'certificate', 'folders', 'names', 'stats', 'database'];
const STATE_CERTIFICATE_DAYS = 14;
const STATE_DISK = ['warn' => [0.10, 5 * 1073741824], 'fail' => [0.02, 1073741824]];

function siteStateFile(): string { return __DIR__ . '/../config/site_state.json'; }

function siteStateKept(): array {
    $s = is_file(siteStateFile()) ? json_decode((string)@file_get_contents(siteStateFile()), true) : null;
    return (is_array($s) ? $s : []) + ['at' => 0, 'level' => 'ok', 'warn' => 0, 'fail' => 0, 'seen' => [], 'certificate' => null];
}

function siteStateChecks(PDO $db, array $cfg, ?array $list = null, ?int $now = null): array {
    $now ??= time();
    $out = [];
    $say = static function (string $id, string $level, string|array $text, string $page = '') use (&$out): void {
        $out[] = ['id' => $id, 'level' => $level, 'text' => array_values((array)$text), 'page' => $page];
    };
    $ago = static fn(int $at): string => formatUptime(max(1, $now - $at));

    $ran = (int)(jobsStateRead()['tick']['at'] ?? 0);
    $bad = jobsProblems($now);
    $say('jobs', $bad === [] ? 'ok' : ($ran > 0 && $now - $ran > STATE_LATE_AFTER ? 'fail' : 'warn'), $bad ?: __('api.state.jobs_ok', ['age' => $ago($ran)]));

    $service = trackerServiceState($cfg);
    $agree = scheduleModeAgreement($cfg, false);
    $silent = trackerPingProblem($cfg, $now);
    $ping = trackerPingEnabled($cfg) ? trackerPingState() : [];
    [$level, $text] = match (true) {
        $service === 'stopped' || $agree['stopped'] => ['fail', __('api.state.tracker_stopped')],
        $service === 'looping'                      => ['fail', __('api.state.tracker_looping')],
        $silent !== null                            => ['fail', $silent],
        ($ping['ok'] ?? null) === true              => ['ok', __('api.state.tracker_answers', ['ms' => langDecimal((float)$ping['ms'], 1), 'age' => $ago((int)$ping['at'])])],
        $service === 'active'                       => ['ok', __('api.state.tracker_active')],
        default                                     => ['off', __('api.state.tracker_unknown')],
    };
    $say('tracker', $level, $text, 'admin-traffic');
    if ($agree['known'] && !$agree['stopped']) {
        $modes = ['panel' => __('api.state.mode_' . $agree['panel']), 'actual' => __('api.state.mode_' . $agree['actual'])];
        $say('mode', $agree['match'] ? 'ok' : 'fail', __($agree['match'] ? 'api.state.mode_ok' : 'api.state.mode_differs', $modes), 'admin-whitelist');
    }

    try {
        $list ??= whitelistStatus($db, $cfg);
    } catch (\Throwable $e) {
        $say('list', 'fail', __('api.state.list_unreadable', ['error' => $e->getMessage()]), 'admin-whitelist');
    }
    $told = ['list' => [], 'names' => []];
    $worst = ['list' => 'ok', 'names' => 'ok'];
    foreach ($list['warnings'] ?? [] as $w) {
        $about = ($w['about'] ?? '') === 'names' ? 'names' : 'list';
        $told[$about][] = trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)($w['text'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (($w['level'] ?? 'warn') === 'danger') $worst[$about] = 'fail';
        elseif ($worst[$about] === 'ok') $worst[$about] = 'warn';
    }
    if ($list !== null) {
        $written = (int)($list['file']['mtime'] ?? 0);
        $say('list', $worst['list'], $told['list'] ?: ($list['mode'] === 'whitelist'
            ? __('api.state.list_ok', ['n' => langNumber((int)$list['counts']['active']), 'age' => $written > 0 ? $ago($written) : '?'])
            : __('api.state.list_open', ['n' => langNumber((int)$list['counts']['banned_hashes'])])), 'admin-whitelist');
        $beat = $list['worker_heartbeat_age'];
        $waits = (int)$list['counts']['pending_meta'];
        if ($told['names'] === [] && $beat !== null && $beat > STATE_LATE_AFTER) [$worst['names'], $told['names']] = ['warn', [__('api.state.names_silent', ['age' => formatUptime($beat)])]];
        $say('names', $told['names'] === [] && $beat === null ? 'off' : $worst['names'],
            $told['names'] ?: ($beat === null ? __('api.state.names_off') : __('api.state.names_ok', ['age' => formatUptime(max(1, $beat)), 'n' => langNumber($waits)])), 'admin-index');
    }

    $net = netlimitStateRead();
    if (!netlimitEnabled($cfg)) {
        $say('limit', 'off', __('api.state.limit_off'), 'admin-traffic');
    } else {
        $there = ($net['status']['mode'] ?? '') === 'limit';
        $pps = ['pps' => langNumber((int)($net['status']['pps'] ?? 0) ?: netlimitPps($cfg))];
        [$level, $text] = match (true) {
            (int)$net['last_error_at'] > (int)$net['last_ok_at'] => ['warn', __('api.state.limit_unknown', ['error' => (string)$net['last_error']])],
            (int)$net['status_at'] < $now - STATE_LATE_AFTER     => ['warn', __('api.state.limit_old')],
            $there                                               => ['ok', __('api.state.limit_ok', $pps)],
            default                                              => ['fail', __('api.state.limit_gone', ['pps' => langNumber(netlimitPps($cfg))])],
        };
        $say('limit', $level, $text, 'admin-traffic');
    }

    $copies = backupStateRead();
    $when = static fn(int $at): string => timeWithZone($at, $cfg);
    if (!backupEnabled($cfg)) {
        $say('copies', 'off', __('api.state.copies_off'), 'admin-backups');
    } elseif (($text = backupProblemText($cfg)) !== null) {
        $say('copies', 'warn', $text, 'admin-backups');
    } else {
        $byHand = backupParseSchedule((string)($cfg['backup_schedule'] ?? '')) === null;
        $last = (int)$copies['last_run_at'];
        $say('copies', $byHand ? 'off' : 'ok', __($last > 0 ? ($byHand ? 'api.state.copies_by_hand' : 'api.state.copies_ok') : 'api.state.copies_none', ['when' => $last > 0 ? $when($last) : '']), 'admin-backups');
    }

    $mail = mailProblem($now);
    $sent = siteStateNumber($db, "SELECT UNIX_TIMESTAMP(MAX(`timestamp`)) FROM sent_emails");
    $say('mail', $mail === null ? 'ok' : 'warn', $mail ?? __($sent ? 'api.state.mail_ok' : 'api.state.mail_none', ['age' => $sent ? $ago($sent) : '']), 'admin-users');

    if (($cfg['tracker_stats_enabled'] ?? '0') === '1' || ($cfg['stats_timeline_enabled'] ?? '0') === '1') {
        $copy = trackerStatsCopy();
        $at = (int)($copy['fetched_at'] ?? 0);
        $failed = trackerStatsFailed($copy) && $now - $at > STATE_LATE_AFTER;
        $say('stats', $failed ? 'warn' : 'ok', __($failed ? 'api.state.stats_failed' : ($at > 0 ? 'api.state.stats_ok' : 'api.state.stats_none'), ['age' => $at > 0 ? $ago($at) : '?']), 'admin-traffic');
    }

    $places = siteStateDisks($db);
    if ($places !== []) {
        $level = 'ok';
        $lines = [];
        foreach ($places as [$free, $all]) {
            foreach (['warn', 'fail'] as $l) if ($free < min(STATE_DISK[$l][1], $all / 2) || $free / $all < STATE_DISK[$l][0]) $level = $level === 'fail' ? 'fail' : $l;
            $lines[] = __('api.state.disk', ['free' => backupFormatBytes((int)$free), 'all' => backupFormatBytes((int)$all), 'pct' => (int)round(100 * $free / $all)]);
        }
        $say('disk', $level, $level === 'ok' ? $lines : [__('api.state.disk_little'), ...$lines], 'admin-backups');
    }

    $late = schemaProblem($cfg);
    $say('database', $late === null ? 'ok' : 'fail', $late === null ? __('api.state.database_ok', ['version' => siteStateServer($db), 'n' => TRACKER_SCHEMA_VERSION])
        : __($late['error'] === null ? 'api.jobs.schema_waits' : 'api.jobs.schema_failed', ['have' => $late['have'], 'want' => $late['want'], 'error' => (string)$late['error']]));

    $blocked = array_map('rateLimitHealthText', rateLimitHealth());
    $say('folders', $blocked === [] ? 'ok' : 'warn', $blocked ?: __('api.state.folders_ok'));

    $paper = siteStateKept()['certificate'];
    if (is_array($paper)) {
        $days = (int)floor(((int)$paper['until'] - $now) / 86400);
        [$level, $text] = match (true) {
            (int)$paper['until'] === 0       => ['warn', __('api.state.certificate_unread', ['error' => (string)$paper['error']])],
            $days < 0                        => ['fail', __('api.state.certificate_over', ['when' => $when((int)$paper['until'])])],
            $days < STATE_CERTIFICATE_DAYS   => [$days < 3 ? 'fail' : 'warn', __('api.state.certificate_soon', ['when' => $when((int)$paper['until']), 'n' => $days])],
            default                          => ['ok', __('api.state.certificate_ok', ['when' => $when((int)$paper['until']), 'n' => $days])],
        };
        $say('certificate', $level, $text);
    }

    $odd = siteStateOddSettings($cfg);
    $say('settings', $odd === [] ? 'ok' : 'warn', array_column($odd, 1) ?: __('api.state.settings_ok'), 'settings' . ($odd ? '#' . $odd[0][0] : ''));
    return $out;
}

function siteStateNumber(PDO $db, string $sql): int {
    try { return (int)$db->query($sql)->fetchColumn(); } catch (\Throwable $e) { return 0; }
}

function siteStateServer(PDO $db): string {
    try { return preg_match('/^(\d+\.\d+\.\d+)/', (string)$db->query('SELECT VERSION()')->fetchColumn(), $m) ? $m[1] : '?'; } catch (\Throwable $e) { return '?'; }
}

function siteStateDisks(PDO $db): array {
    $out = [];
    $data = '';
    try { $data = (string)$db->query('SELECT @@datadir')->fetchColumn(); } catch (\Throwable $e) {}
    foreach (array_filter([dirname(__DIR__), $data]) as $dir) {
        $free = @disk_free_space($dir);
        $all = @disk_total_space($dir);
        if ($free === false || !$all) continue;
        $out[(string)$all] = [min($free, $out[(string)$all][0] ?? $free), $all];
    }
    return array_values($out);
}

function siteStateOddSettings(array $cfg): array {
    $on = static fn(string $k, string $default = '0'): bool => ($cfg[$k] ?? $default) === '1';
    $out = [];
    if ($on('recaptcha_enabled') && !captchaConfigured($cfg)) $out[] = ['set-recaptcha_enabled', __('api.state.odd_captcha')];
    if ($on('digest_enabled') && digestAddress($cfg) === '') $out[] = ['set-digest_to', __('api.state.odd_digest')];
    if ($on('state_mail') && digestAddress($cfg) === '') $out[] = ['set-digest_to', __('api.state.odd_week')];
    if (trim((string)($cfg['hmac_secret'] ?? '')) === '') $out[] = ['set-hmac_secret', __('api.state.odd_secret')];
    if (usersEnabled($cfg) && userEmailVerifyRequired($cfg) && !filter_var((string)($cfg['site_email'] ?? ''), FILTER_VALIDATE_EMAIL)) $out[] = ['set-site_email', __('api.state.odd_verify')];
    if (!filter_var((string)($cfg['site_url'] ?? ''), FILTER_VALIDATE_URL)) $out[] = ['set-site_url', __('api.state.odd_url')];
    if (trackerMode($cfg) === 'whitelist' && whitelistPath($cfg) === '') $out[] = ['set-whitelist_path', __('api.state.odd_list')];
    if ($on('tracker_stats_enabled') && trim((string)($cfg['tracker_stats_url'] ?? '')) === '') $out[] = ['set-tracker_stats_url', __('api.state.odd_stats')];
    if ($on('net_auto_enabled') && !netlimitEnabled($cfg)) $out[] = ['set-net_auto_enabled', __('api.state.odd_auto')];
    return $out;
}

function siteStateLevel(array $checks): string {
    $levels = array_column($checks, 'level');
    return in_array('fail', $levels, true) ? 'fail' : (in_array('warn', $levels, true) ? 'warn' : 'ok');
}

function siteStateCertificate(array $cfg, ?int $now = null): ?array {
    $now ??= time();
    $url = parse_url((string)($cfg['site_url'] ?? ''));
    if (($url['scheme'] ?? '') !== 'https' || ($url['host'] ?? '') === '') return null;
    $host = (string)$url['host'];
    $how = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $s = @stream_socket_client('ssl://' . $host . ':' . (int)($url['port'] ?? 443), $no, $why, 8, STREAM_CLIENT_CONNECT, $how);
    $paper = $s ? openssl_x509_parse(stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? '') : false;
    if ($s) fclose($s);
    return ['at' => $now, 'until' => (int)($paper['validTo_time_t'] ?? 0), 'error' => $paper ? '' : ($why ?: '?')];
}

function siteStateTick(PDO $db, array $cfg, ?int $now = null, bool $force = false): ?array {
    $now ??= time();
    $kept = siteStateKept();
    if (!$force && $now - (int)$kept['at'] < STATE_EVERY) return null;
    if ($now - (int)($kept['certificate']['at'] ?? 0) >= 86400) {
        $paper = siteStateCertificate($cfg, $now);
        if ($paper !== null && $paper['until'] === 0 && (int)($kept['certificate']['until'] ?? 0) > $now) $paper['until'] = (int)$kept['certificate']['until'];
        $kept['certificate'] = $paper;
        stateFileWrite(siteStateFile(), $kept);
    }
    $checks = siteStateChecks($db, $cfg, null, $now);
    $seen = $new = [];
    foreach ($checks as $c) {
        if (!in_array($c['level'], ['warn', 'fail'], true)) continue;
        $was = $kept['seen'][$c['id']] ?? ['times' => 0, 'mailed' => false];
        $seen[$c['id']] = ['times' => (int)$was['times'] + 1, 'mailed' => (bool)$was['mailed']];
        if (in_array($c['id'], STATE_TELLS, true) && !$was['mailed'] && $seen[$c['id']]['times'] >= STATE_MAIL_AFTER) $new[] = $c;
    }
    if ($new !== [] && ($cfg['state_alarm_mail'] ?? '1') === '1') {
        $site = (string)($cfg['site_name'] ?? 'Tracker');
        $lines = array_map(static fn(array $c): string => __('api.state.t_' . $c['id']) . ': ' . implode(' ', $c['text']), $new);
        if (ownerMail($db, $cfg, __('mail.state_alarm_subject', ['site' => $site]), [__('mail.state_alarm'), $lines], '?action=admin-state', __('mail.state_open'))) {
            foreach ($new as $c) $seen[$c['id']]['mailed'] = true;
        }
    }
    $levels = array_count_values(array_column($checks, 'level'));
    $kept = ['at' => $now, 'level' => siteStateLevel($checks), 'warn' => $levels['warn'] ?? 0, 'fail' => $levels['fail'] ?? 0, 'seen' => $seen] + $kept;
    stateFileWrite(siteStateFile(), $kept);
    return $kept;
}

function siteStateMark(?int $now = null): array {
    $s = siteStateKept();
    if ((int)$s['at'] > 0 && ($now ?? time()) - (int)$s['at'] > STATE_LATE_AFTER) return ['fail', 1];
    return [(string)$s['level'], (int)$s['warn'] + (int)$s['fail']];
}

function siteStateWeek(PDO $db, array $cfg, ?int $now = null, int $days = 7): array {
    $now ??= time();
    $a = $now - $days * 86400;
    $b = $a - $days * 86400;
    $rows = static function (string $sql, array $with) use ($db): ?array {
        try {
            $st = $db->prepare($sql);
            $st->execute($with);
            return $st->fetch(PDO::FETCH_NUM) ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    };
    $since = static fn(string $table, string $at, string $count = 'COUNT(*)', string $and = ''): ?array => [
        (int)($rows("SELECT $count FROM $table WHERE $at >= FROM_UNIXTIME(?) $and", [$a])[0] ?? 0),
        (int)($rows("SELECT $count FROM $table WHERE $at >= FROM_UNIXTIME(?) AND $at < FROM_UNIXTIME(?) $and", [$b, $a])[0] ?? 0),
    ];
    $out = [
        'torrents' => $since('whitelist', 'created_at'),
        'members'  => usersEnabled($cfg) ? $since('users', 'created_at') : null,
        'reports'  => $since('reports', '`timestamp`', 'COUNT(DISTINCT COALESCE(group_id, id))'),
        'comments' => commentsEnabled($cfg) ? $since('hash_comments', 'created_at') : null,
        'peers'    => null, 'packets' => null, 'answers' => null,
    ];
    $peak = static fn(int $from, int $to): int => (int)($rows('SELECT MAX(p) FROM (SELECT MAX(peers_max) AS p FROM stats_samples_1h WHERE ts >= ? AND ts < ? UNION ALL SELECT MAX(peers) FROM stats_samples WHERE ts >= ? AND ts < ?) x', [$from, $to, $from, $to])[0] ?? 0);
    if (($now7 = $peak($a, $now)) > 0) $out['peers'] = [$now7, $peak($b, $a)];
    $net = static fn(int $from, int $to): ?array => $rows('SELECT ROUND(AVG(pps_total)), SUM(ping_x10 IS NOT NULL), SUM(ping_x10 = ' . PING_NO_ANSWER . ') FROM net_samples WHERE ts >= ? AND ts < ?', [$from, $to]);
    [$new, $old] = [$net($a, $now), $net($b, $a)];
    if ((int)($new[0] ?? 0) > 0) $out['packets'] = [(int)$new[0], (int)($old[0] ?? 0)];
    if ((int)($new[1] ?? 0) > 0) $out['answers'] = [round(100 - 100 * (int)$new[2] / (int)$new[1], 2), (int)($old[1] ?? 0) > 0 ? round(100 - 100 * (int)$old[2] / (int)$old[1], 2) : null];
    return array_filter($out, 'is_array');
}

function siteStateWeekMail(PDO $db, array $cfg, ?int $now = null): bool {
    if (($cfg['state_mail'] ?? '0') !== '1') return false;
    $now ??= time();
    $here = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(siteTimezone($cfg)));
    $day = max(1, min(7, (int)($cfg['state_mail_day'] ?? 1)));
    $hour = max(0, min(23, (int)($cfg['state_mail_hour'] ?? 8)));
    $due = $here->setTime($hour, 0)->modify('-' . (((int)$here->format('N') - $day + 7) % 7) . ' days');
    if ($due > $here) $due = $due->modify('-7 days');
    if ((int)($cfg['state_mail_last'] ?? 0) >= $due->getTimestamp()) return false;
    if ($now - $due->getTimestamp() > 86400) return false;
    $site = (string)($cfg['site_name'] ?? 'Tracker');
    $checks = siteStateChecks($db, $cfg, null, $now);
    $bad = array_filter($checks, static fn(array $c): bool => in_array($c['level'], ['fail', 'warn'], true));
    $parts = [$bad === [] ? __('mail.state_week_ok') : __('mail.state_week_bad')];
    if ($bad !== []) $parts[] = array_values(array_map(static fn(array $c): string => __('api.state.t_' . $c['id']) . ': ' . implode(' ', $c['text']), $bad));
    $waits = array_values(digestLines(queueCounts($db, $cfg)));
    if ($waits !== []) array_push($parts, __('mail.state_week_waits'), $waits);
    $lines = [];
    foreach (siteStateWeek($db, $cfg, $now) as $id => [$n, $was]) {
        $say = static fn($v): string => $id === 'answers' ? langDecimal((float)$v, 2) . '%' : langNumber((int)$v);
        $lines[] = __('api.state.w_' . $id) . ': ' . $say($n) . ($was === null ? '' : ' (' . __('mail.state_week_before', ['n' => $say($was)]) . ')');
    }
    if ($lines !== []) array_push($parts, __('mail.state_week_numbers'), $lines);
    if (!ownerMail($db, $cfg, __($bad === [] ? 'mail.state_week_subject_ok' : 'mail.state_week_subject_bad', ['site' => $site, 'n' => count($bad)]), $parts, '?action=admin-state', __('mail.state_open'))) return false;
    setSettings($db, ['state_mail_last' => (string)$now]);
    return true;
}
