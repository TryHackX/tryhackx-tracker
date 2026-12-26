<?php
require_once __DIR__ . '/roothelper.php';

const SCHEDULE_DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
const SCHEDULE_DAY_LABELS = ['mon' => 'Mon', 'tue' => 'Tue', 'wed' => 'Wed', 'thu' => 'Thu', 'fri' => 'Fri', 'sat' => 'Sat', 'sun' => 'Sun'];
const SCHEDULE_DEFAULT_TZ  = 'Europe/Warsaw';
const SCHEDULE_DEFAULT_CMD = 'sudo -n /usr/local/sbin/tracker-mode.sh';
const SCHEDULE_MIN_ATTEMPT_INTERVAL = 60;
const SCHEDULE_PATIENCE = 3;
const SCHEDULE_WEEK_MINUTES = 7 * 1440;

function scheduleEnabled(array $cfg): bool {
    return (($cfg['tracker_schedule_enabled'] ?? '0') === '1');
}

function scheduleValidTimezone(string $tz): bool {
    return $tz !== '' && in_array($tz, timezone_identifiers_list(), true);
}

function scheduleTimezone(array $cfg): string {
    $tz = trim((string)($cfg['tracker_schedule_tz'] ?? ''));
    return scheduleValidTimezone($tz) ? $tz : SCHEDULE_DEFAULT_TZ;
}

function scheduleSwitchCommand(array $cfg): string {
    $cmd = trim((string)($cfg['tracker_mode_switch_cmd'] ?? SCHEDULE_DEFAULT_CMD));
    return rootHelperCommandOk($cmd) ? $cmd : '';
}

function scheduleParseTime(string $t): ?int {
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($t), $m)) return null;
    $h = (int)$m[1]; $mi = (int)$m[2];
    if ($h > 23 || $mi > 59) return null;
    return $h * 60 + $mi;
}

function scheduleParseJson(?string $json): ?array {
    $raw = json_decode((string)$json, true);
    if (!is_array($raw)) return null;
    foreach (array_keys($raw) as $k) {
        if (!in_array($k, SCHEDULE_DAYS, true)) return null;
    }
    $out = [];
    foreach (SCHEDULE_DAYS as $d) {
        $v = $raw[$d] ?? 'none';
        if ($v === 'all' || $v === 'none') { $out[$d] = $v; continue; }
        if (is_array($v) && isset($v['from'], $v['to']) && is_string($v['from']) && is_string($v['to'])) {
            $f = scheduleParseTime($v['from']); $t = scheduleParseTime($v['to']);
            if ($f === null || $t === null) return null;
            $out[$d] = ['from' => sprintf('%02d:%02d', intdiv($f, 60), $f % 60), 'to' => sprintf('%02d:%02d', intdiv($t, 60), $t % 60)];
            continue;
        }
        return null;
    }
    return $out;
}

function scheduleParse(array $cfg, bool $requireEnabled = true): ?array {
    if ($requireEnabled && !scheduleEnabled($cfg)) return null;
    $days = scheduleParseJson((string)($cfg['tracker_schedule'] ?? ''));
    if ($days === null) return null;
    $windows = [];
    foreach (SCHEDULE_DAYS as $i => $d) {
        $v = $days[$d];
        if ($v === 'none') continue;
        $base = $i * 1440;
        if ($v === 'all') { $windows[] = [$base, $base + 1440]; continue; }
        $f = scheduleParseTime($v['from']); $t = scheduleParseTime($v['to']);
        $end = $t > $f ? $base + $t : $base + 1440 + $t;
        $windows[] = [$base + $f, $end];
    }
    return ['tz' => scheduleTimezone($cfg), 'days' => $days, 'windows' => $windows, 'cmd' => scheduleSwitchCommand($cfg)];
}

function scheduleModeAtMinute(array $parsed, int $minute): string {
    $minute = (($minute % SCHEDULE_WEEK_MINUTES) + SCHEDULE_WEEK_MINUTES) % SCHEDULE_WEEK_MINUTES;
    foreach ($parsed['windows'] as [$s, $e]) {
        if ($minute >= $s && $minute < $e) return 'whitelist';
        $m2 = $minute + SCHEDULE_WEEK_MINUTES;
        if ($m2 >= $s && $m2 < $e) return 'whitelist';
    }
    return 'blacklist';
}

function scheduleLocalNow(array $parsed, ?DateTimeImmutable $now = null): array {
    $now = $now ?? new DateTimeImmutable('now');
    $zone = new DateTimeZone($parsed['tz']);
    $local = $now->setTimezone($zone);
    $ts = $now->getTimestamp();
    $wall = $ts + $local->getOffset();
    $turns = $zone->getTransitions($ts - 10800, $ts) ?: [];
    if (count($turns) > 1) {
        [$before, $last] = array_slice($turns, -2);
        if ($ts - $last['ts'] < $before['offset'] - $last['offset']) $wall = $last['ts'] + $before['offset'];
    }
    $minute = ((int)gmdate('N', $wall) - 1) * 1440 + intdiv($wall % 86400, 60);
    return [$local, $minute];
}

function scheduleDesiredMode(array $cfg, ?DateTimeImmutable $now = null): ?string {
    $p = scheduleParse($cfg);
    if ($p === null) return null;
    [, $minute] = scheduleLocalNow($p, $now);
    return scheduleModeAtMinute($p, $minute);
}

function scheduleNextChange(array $cfg, ?DateTimeImmutable $now = null): ?DateTimeImmutable {
    $p = scheduleParse($cfg);
    if ($p === null) return null;
    [$local, $minute] = scheduleLocalNow($p, $now);
    $current = scheduleModeAtMinute($p, $minute);
    $bounds = [];
    foreach ($p['windows'] as [$s, $e]) { $bounds[$s % SCHEDULE_WEEK_MINUTES] = true; $bounds[$e % SCHEDULE_WEEK_MINUTES] = true; }
    if (!$bounds) return null;
    $best = null;
    foreach (array_keys($bounds) as $b) {
        $delta = (($b - $minute) % SCHEDULE_WEEK_MINUTES + SCHEDULE_WEEK_MINUTES) % SCHEDULE_WEEK_MINUTES;
        if ($delta === 0) $delta = SCHEDULE_WEEK_MINUTES;
        if (scheduleModeAtMinute($p, $b) === $current) continue;
        if ($best === null || $delta < $best) $best = $delta;
    }
    if ($best === null) return null;
    $target = $minute + $best;
    $dayOffset = intdiv($target, 1440) - intdiv($minute, 1440);
    $tod = $target % 1440;
    return $local->setTime(0, 0)->modify(sprintf('%+d days', $dayOffset))->setTime(intdiv($tod, 60), $tod % 60);
}

function scheduleDescribe(array $cfg): string {
    $p = scheduleParse($cfg, false);
    if ($p === null) return 'invalid schedule';
    $ruleOf = function ($v): string {
        if ($v === 'all') return 'all day';
        if ($v === 'none') return '';
        $f = scheduleParseTime($v['from']); $t = scheduleParseTime($v['to']);
        return $v['from'] . '–' . $v['to'] . ($t <= $f ? ' (next day)' : '');
    };
    $groups = [];
    foreach (SCHEDULE_DAYS as $d) {
        $rule = $ruleOf($p['days'][$d]);
        if ($rule === '') continue;
        $n = count($groups);
        $prevIdx = $n ? array_search($groups[$n - 1][1], SCHEDULE_DAYS, true) : -2;
        if ($n && $groups[$n - 1][2] === $rule && $prevIdx === array_search($d, SCHEDULE_DAYS, true) - 1) {
            $groups[$n - 1][1] = $d;
        } else {
            $groups[] = [$d, $d, $rule];
        }
    }
    if (!$groups) return 'no whitelist hours — open (blacklist) mode all week (' . $p['tz'] . ')';
    $parts = [];
    foreach ($groups as [$a, $b, $rule]) {
        $parts[] = ($a === $b ? SCHEDULE_DAY_LABELS[$a] : SCHEDULE_DAY_LABELS[$a] . '–' . SCHEDULE_DAY_LABELS[$b]) . ' ' . $rule;
    }
    return implode(', ', $parts) . ' (' . $p['tz'] . ')';
}

function scheduleDescribeText(array $cfg, ?string $lang = null): string {
    $p = scheduleParse($cfg, false);
    $t = fn(string $key, array $params = []): string => $lang !== null
        ? langFor($lang, $key, $params) : __($key, $params);
    if ($p === null) return $t('api.schedule.invalid_short');
    $ruleOf = function ($v) use ($t): string {
        if ($v === 'all') return $t('info.sched_all_day');
        if ($v === 'none') return '';
        $next = scheduleParseTime($v['to']) <= scheduleParseTime($v['from']);
        return $t($next ? 'info.sched_window_next' : 'info.sched_window', ['from' => $v['from'], 'to' => $v['to']]);
    };
    $days = array_values(SCHEDULE_DAYS);
    $groups = [];
    foreach ($days as $i => $d) {
        $rule = $ruleOf($p['days'][$d] ?? 'none');
        if ($rule === '') continue;
        $n = count($groups);
        if ($n && $groups[$n - 1][2] === $rule && $groups[$n - 1][1] === $i - 1) $groups[$n - 1][1] = $i;
        else $groups[] = [$i, $i, $rule];
    }
    if (!$groups) return $t('info.sched_none', ['tz' => $p['tz']]);
    $name = fn(int $i): string => $t('common.dow_' . ($i + 1));
    $parts = [];
    foreach ($groups as [$a, $b, $rule]) $parts[] = ($a === $b ? $name($a) : $name($a) . '–' . $name($b)) . ' ' . $rule;
    return $t('info.sched_list', ['list' => implode(', ', $parts), 'tz' => $p['tz']]);
}

function scheduleFormatLocal(array $cfg, ?DateTimeImmutable $t, bool $withDate = false): string {
    if ($t === null) return '';
    $l = $t->setTimezone(new DateTimeZone(scheduleTimezone($cfg)));
    return $l->format($withDate ? 'D Y-m-d H:i' : 'H:i D');
}

function scheduleFormatLocalText(array $cfg, ?DateTimeImmutable $t, bool $withDate = false, ?string $lang = null): string {
    if ($t === null) return '';
    $l = $t->setTimezone(new DateTimeZone(scheduleTimezone($cfg)));
    $key = 'common.dow_' . (int)$l->format('N');
    $day = $lang !== null ? langFor($lang, $key) : __($key);
    return $day . ' ' . $l->format($withDate ? 'Y-m-d H:i' : 'H:i');
}

function scheduleStatus(array $cfg, ?DateTimeImmutable $now = null): array {
    $now = $now ?? new DateTimeImmutable('now');
    $enabled = scheduleEnabled($cfg);
    $valid = scheduleParseJson((string)($cfg['tracker_schedule'] ?? '')) !== null;
    $desired = $enabled ? scheduleDesiredMode($cfg, $now) : null;
    $next = $enabled ? scheduleNextChange($cfg, $now) : null;
    $state = whitelistStateRead();
    return [
        'enabled'        => $enabled,
        'valid'          => $valid,
        'tz'             => scheduleTimezone($cfg),
        'describe'       => scheduleDescribe($cfg),
        'describe_text'  => scheduleDescribeText($cfg),
        'current'        => trackerMode($cfg),
        'desired'        => $desired,
        'next_change'    => $next ? $next->getTimestamp() : null,
        'next_change_local' => $next ? scheduleFormatLocal($cfg, $next, true) : null,
        'next_change_text'  => $next ? scheduleFormatLocalText($cfg, $next, true) : null,
        'cmd'            => scheduleSwitchCommand($cfg),
        'cmd_set'        => scheduleSwitchCommand($cfg) !== '',
        'agreement'      => scheduleModeAgreement($cfg),
        'last_check_at'  => (int)($state['schedule_last_check_at'] ?? 0),
        'last_attempt_at' => (int)($state['schedule_last_attempt_at'] ?? 0),
        'last_switch_at' => (int)($state['schedule_last_switch_at'] ?? 0),
        'last_result'    => $state['schedule_last_result'] ?? null,
        'last_error'     => $state['schedule_last_error'] ?? null,
        'last_from'      => $state['schedule_last_from'] ?? null,
        'last_to'        => $state['schedule_last_to'] ?? null,
        'last_output'    => $state['schedule_last_output'] ?? '',
        'last_notes'     => $state['schedule_last_notes'] ?? '',
    ];
}

const SCHEDULE_ACTUAL_TTL = 90;

function scheduleActualMode(array $cfg, bool $fresh = false): array {
    $out = ['ok' => false, 'mode' => null, 'error' => null, 'output' => '', 'at' => 0, 'cached' => false];
    $cmd = scheduleSwitchCommand($cfg);
    if ($cmd === '') {
        $out['error'] = __('api.schedule.no_switch_cmd');
        return $out;
    }
    $state = whitelistStateRead();
    $at = (int)($state['mode_actual_at'] ?? 0);
    if (!$fresh && $at > 0 && (time() - $at) < SCHEDULE_ACTUAL_TTL && !empty($state['mode_actual'])) {
        return ['ok' => true, 'mode' => (string)$state['mode_actual'], 'error' => null,
                'output' => (string)($state['mode_actual_output'] ?? ''), 'at' => $at, 'cached' => true];
    }
    if (!trackerExecAvailable()) {
        $out['error'] = __('api.schedule.exec_disabled_status');
        return $out;
    }
    $rc = rootHelperExec($cmd, ['status'], $lines);
    $output = trim(implode("\n", $lines));
    $out['output'] = mb_substr($output, 0, 500);
    $last = strtolower(trim((string)end($lines)));
    if ($rc !== 0 && $last !== 'stopped') {
        $out['error'] = __('api.schedule.helper_failed', ['code' => $rc, 'out' => $output !== '' ? mb_substr($output, 0, 200) : __('api.schedule.no_output')]);
        return $out;
    }
    if (!in_array($last, ['white', 'black', 'stopped'], true)) {
        $out['error'] = __('api.schedule.bad_last_line', ['line' => $last === '' ? __('api.schedule.empty') : mb_substr($last, 0, 80)]);
        return $out;
    }
    $out['ok'] = true;
    $out['mode'] = ['white' => 'whitelist', 'black' => 'blacklist'][$last] ?? $last;
    $out['at'] = time();
    whitelistStateUpdate(function (&$st) use ($out) {
        $st['mode_actual'] = $out['mode'];
        $st['mode_actual_at'] = $out['at'];
        $st['mode_actual_output'] = $out['output'];
    });
    return $out;
}

function scheduleAgreementText(array $agree): string {
    if (!$agree['known']) return __('api.schedule.mode_unreadable', ['error' => $agree['error'] ?? '']);
    if ($agree['stopped']) return __('api.schedule.not_running');
    return $agree['match'] ? __('api.schedule.mode_matches', ['actual' => $agree['actual']]) : __('api.schedule.mode_mismatch', ['panel' => $agree['panel'], 'actual' => $agree['actual']]);
}

function scheduleModeAgreement(array $cfg, bool $fresh = false): array {
    $panel = trackerMode($cfg);
    $actual = scheduleActualMode($cfg, $fresh);
    return [
        'known'  => $actual['ok'],
        'match'  => $actual['ok'] ? ($actual['mode'] === $panel) : null,
        'panel'  => $panel,
        'actual' => $actual['mode'],
        'stopped' => $actual['mode'] === 'stopped',
        'error'  => $actual['error'],
        'output' => $actual['output'],
        'at'     => $actual['at'],
    ];
}

function scheduleRecordResult(array $r): void {
    try {
        whitelistStateUpdate(function (&$s) use ($r) {
            $s['schedule_last_result'] = $r['ok'] ? 'ok' : 'failed';
            $s['schedule_last_error']  = $r['ok'] ? null : (string)($r['error'] ?? __('api.common.unknown_error'));
            $s['schedule_last_from']   = $r['from'] ?? null;
            $s['schedule_last_to']     = $r['to'] ?? null;
            $s['schedule_last_output'] = mb_substr((string)($r['output'] ?? ''), 0, 500);
            $s['schedule_last_notes']  = mb_substr(implode(' | ', (array)($r['notes'] ?? [])), 0, 500);
            if ($r['ok']) $s['schedule_last_switch_at'] = time();
            $s['schedule_failures'] = $r['ok'] ? 0 : (int)($s['schedule_failures'] ?? 0) + 1;
        });
    } catch (\Throwable $e) {
        error_log('[schedule] state write failed: ' . $e->getMessage());
    }
}

function scheduleRefuse(array &$out, string $why): bool {
    $out['ok'] = false;
    $out['error'] = $why;
    error_log('[schedule] ' . $why);
    scheduleRecordResult($out);
    return false;
}

function scheduleOldListServes(PDO $db, array $cfg): bool {
    $path = whitelistPath($cfg);
    clearstatcache();
    if ($path === '' || !is_file($path) || (int)filesize($path) === 0) return false;
    $st = $db->prepare("SELECT COUNT(*) FROM whitelist w JOIN banned_hashes b ON b.info_hash = w.info_hash WHERE b.created_at >= FROM_UNIXTIME(?)");
    $st->execute([(int)filemtime($path)]);
    return (int)$st->fetchColumn() === 0;
}

function scheduleSwitchTo(PDO $db, array &$cfg, string $desired, array &$out): bool {
    $cmd = scheduleSwitchCommand($cfg);
    if ($desired === 'blacklist') {
        $sync = scheduleSyncBansToBlacklist($db, $cfg);
        if (!$sync['ok']) return scheduleRefuse($out, __('api.schedule.bans_not_in_file', ['error' => $sync['error']]));
        if ($sync['added'] > 0) $out['notes'][] = __('api.schedule.note_bans', ['n' => $sync['added']]);
    } else {
        $black = normalizeListPath((string)($cfg['blacklist_path'] ?? ''));
        if ($black !== '' && file_exists($black) && (!is_file($black) || !is_readable($black))) {
            return scheduleRefuse($out, __('api.schedule.blacklist_not_read', ['path' => $black]));
        }
        $imp = whitelistImportBlacklist($db, $cfg);
        if ($imp['error']) $out['notes'][] = __('api.schedule.note_import_failed', ['error' => $imp['error']]);
        elseif ($imp['imported'] > 0) $out['notes'][] = __('api.schedule.note_import', ['n' => $imp['imported']]);
        $rg = whitelistRegenerate($db, $cfg);
        if (!$rg['ok']) {
            if (!scheduleOldListServes($db, $cfg)) return scheduleRefuse($out, __('api.schedule.list_not_written', ['error' => $rg['error'] ?? '?']));
            $out['notes'][] = __('api.schedule.note_list', ['error' => $rg['error'] ?? '?']);
        }
    }

    if ($cmd !== '') {
        if (!trackerExecAvailable()) return scheduleRefuse($out, __('api.schedule.exec_disabled_switch'));
        $arg = $desired === 'whitelist' ? 'white' : 'black';
        $all = otClusterEnabled($cfg) && !preg_match('/(^|\s)--(all|instance)(\s|$)/', $cmd);
        $rc = rootHelperExec($cmd, $all ? ['--all', $arg] : [$arg], $lines);
        $output = trim(implode("\n", $lines));
        $out['output'] = $output;
        $lastLine = strtolower(trim((string)end($lines)));
        if ($rc !== 0) {
            return scheduleRefuse($out, $rc === 6 ? __('api.schedule.switch_went_back', ['wanted' => $desired, 'mode' => $lastLine === 'white' ? 'whitelist' : 'blacklist'])
                          : __('api.schedule.switch_failed', ['code' => $rc, 'out' => $output !== '' ? mb_substr($output, 0, 300) : __('api.schedule.no_output')]));
        }
        if (($lastLine === 'white' || $lastLine === 'black') && $lastLine !== $arg) {
            return scheduleRefuse($out, __('api.schedule.switch_wrong_mode', ['mode' => $lastLine, 'wanted' => $arg]));
        }
    }

    whitelistStateUpdate(function (&$st) { unset($st['mode_actual'], $st['mode_actual_at'], $st['mode_actual_output']); });
    setSetting($db, 'tracker_mode', $desired);
    $cfg['tracker_mode'] = $desired;
    if (isset($GLOBALS['cfg']) && is_array($GLOBALS['cfg'])) $GLOBALS['cfg']['tracker_mode'] = $desired;
    $out['changed'] = true;

    if ($cmd !== '') {
        whitelistNoteReloaded(true, 'mode switch → ' . $desired);
        resetBlacklistChanges();
    } else {
        whitelistMarkDirty(true);
        $rl = whitelistMaybeReload($cfg, true);
        if ($rl && empty($rl['ok'])) $out['notes'][] = __('api.schedule.note_reload', ['output' => $rl['output'] ?? '']);
    }
    return true;
}

function scheduleApply(PDO $db, array &$cfg, bool $force = false): array {
    $from = trackerMode($cfg);
    $out = ['ok' => true, 'changed' => false, 'from' => $from, 'to' => null, 'error' => null, 'output' => '', 'notes' => [], 'skipped' => null];
    try {
        if (!scheduleEnabled($cfg)) { $out['skipped'] = 'disabled'; return $out; }
        $desired = scheduleDesiredMode($cfg);
        $state = whitelistStateRead();
        if ((time() - (int)($state['schedule_last_check_at'] ?? 0)) >= 30) {
            $state = whitelistStateUpdate(function (&$s) { $s['schedule_last_check_at'] = time(); });
        }
        if ($desired === null) { $out['ok'] = false; $out['error'] = __('api.schedule.invalid'); $out['skipped'] = 'invalid'; return $out; }
        $out['to'] = $desired;
        if ($desired === $from) { $out['skipped'] = 'in-sync'; return $out; }

        $lastAttempt = (int)($state['schedule_last_attempt_at'] ?? 0);
        $failures = (int)($state['schedule_failures'] ?? 0);
        if (!$force && (time() - $lastAttempt) < ($failures < SCHEDULE_PATIENCE ? SCHEDULE_MIN_ATTEMPT_INTERVAL : 3600)) { $out['skipped'] = 'throttled'; return $out; }
        whitelistStateUpdate(function (&$s) { $s['schedule_last_attempt_at'] = time(); });

        if (!scheduleSwitchTo($db, $cfg, $desired, $out)) {
            if ($failures + 1 === SCHEDULE_PATIENCE) {
                $site = (string)($cfg['site_name'] ?? 'Tracker');
                ownerMail($db, $cfg, __('mail.switch_subject', ['site' => $site]), [__('mail.switch_failed', ['mode' => $desired, 'n' => SCHEDULE_PATIENCE]), (string)$out['error']], '?action=admin-whitelist', __('mail.switch_open'));
            }
            return $out;
        }
        scheduleRecordResult($out);
        return $out;
    } catch (\Throwable $e) {
        $out['ok'] = false;
        $out['error'] = __('api.schedule.failed', ['error' => $e->getMessage()]);
        error_log('[schedule] ' . $e->getMessage());
        scheduleRecordResult($out);
        return $out;
    }
}
