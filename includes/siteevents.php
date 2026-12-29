<?php
foreach (['whitelist', 'netlimit', 'trackerping', 'jobs'] as $f) require_once __DIR__ . '/' . $f . '.php';

const EVENTS_KEEP_DAYS = 400;
const EVENTS_GAP = 600;
const EVENTS_TOGETHER = 3600;
const EVENTS_MAX = 200;

function siteEventsFile(): string { return __DIR__ . '/../config/site_events.json'; }

function siteEvent(PDO $db, int $ts, string $kind, array $detail = [], string $who = ''): void {
    $db->prepare('INSERT INTO system_events (ts, kind, who, detail) VALUES (?, ?, ?, ?)')
       ->execute([$ts, $kind, mb_substr($who, 0, 64), (string)json_encode((object)$detail, JSON_UNESCAPED_UNICODE)]);
}

function siteEventWho(PDO $db, array $actions, int $ts): string {
    $st = $db->prepare('SELECT actor_name FROM audit_log WHERE ok = 1 AND action IN (' . implode(',', array_fill(0, count($actions), '?')) . ') AND `at` BETWEEN FROM_UNIXTIME(?) AND FROM_UNIXTIME(?) ORDER BY id DESC LIMIT 1');
    $st->execute([...$actions, $ts - 120, $ts + 120]);
    return (string)$st->fetchColumn();
}

function machineBootTime(?int $now = null): ?int {
    $up = (float)(is_readable('/proc/uptime') ? @file_get_contents('/proc/uptime') : 0);
    return $up > 0 ? (int)(($now ?? time()) - $up) : null;
}

function siteEventsNow(array $cfg, array $was, int $now): array {
    $net = netlimitStateRead();
    $known = is_array($net['status']) && $now - (int)$net['status_at'] < 900;
    $ping = trackerPingState();
    return [
        'at'      => $now,
        'version' => TRACKER_VERSION,
        'mode'    => trackerMode($cfg),
        'limit'   => $known ? (($net['status']['mode'] ?? '') === 'limit' ? (int)$net['status']['pps'] : 0) : ($was['limit'] ?? null),
        'applied' => (int)$net['last_apply_at'],
        'boot'    => machineBootTime($now) ?? $was['boot'] ?? null,
        'tracker' => trackerBootTime() ?? $was['tracker'] ?? null,
        'silent'  => trackerPingEnabled($cfg) && trackerPingDown($ping) ? (int)$ping['since'] : 0,
    ];
}

function siteEventsTick(PDO $db, array $cfg, ?int $now = null, ?array $is = null): int {
    $now ??= time();
    $was = is_file(siteEventsFile()) ? json_decode((string)@file_get_contents(siteEventsFile()), true) : null;
    $is ??= siteEventsNow($cfg, is_array($was) ? $was : [], $now);
    if (!stateFileWrite(siteEventsFile(), $is) || !is_array($was)) return 0;
    $out = [];
    if ($now - (int)$was['at'] > EVENTS_GAP) $out[] = [(int)$was['at'], 'gap', ['until' => $now], ''];
    foreach (['boot' => 'reboot', 'tracker' => 'restart'] as $what => $kind) {
        if ($is[$what] === null || $was[$what] === null || $is[$what] - $was[$what] < 120) continue;
        $out[] = [(int)$is[$what], $kind, [], $kind === 'restart' ? siteEventWho($db, ['tracker.restart', 'opentracker.apply', 'tracker.mode'], (int)$is[$what]) : ''];
    }
    if ($is['version'] !== $was['version']) $out[] = [$now, 'version', ['from' => $was['version'], 'to' => $is['version']], ''];
    if ($is['mode'] !== $was['mode']) $out[] = [$now, 'mode', ['from' => $was['mode'], 'to' => $is['mode']], siteEventWho($db, ['tracker.mode'], $now) ?: '@schedule'];
    if ($is['limit'] !== null && $was['limit'] !== null && $is['limit'] !== $was['limit']) {
        $at = $is['applied'] > $was['applied'] ? $is['applied'] : $now;
        $by = $is['applied'] > $was['applied'] ? (string)netlimitStateRead()['last_apply_source'] : '';
        $out[] = [$at, 'limit', ['from' => $was['limit'], 'to' => $is['limit']], siteEventWho($db, ['netlimit.apply', 'netlimit.panic', 'netlimit.off'], $at) ?: ($by !== '' ? '@' . $by : '')];
    }
    if ($was['silent'] === 0 && $is['silent'] > 0) $out[] = [$is['silent'], 'silent', [], ''];
    foreach ($out as [$ts, $kind, $detail, $who]) siteEvent($db, $ts, $kind, $detail, $who);
    if ($was['silent'] > 0 && $is['silent'] === 0) {
        $db->prepare("UPDATE system_events SET detail = JSON_SET(detail, '$.until', ?) WHERE kind = 'silent' ORDER BY id DESC LIMIT 1")->execute([$now]);
    }
    return count($out);
}

function siteEventsPrune(PDO $db, ?int $now = null): int {
    return (int)$db->exec('DELETE FROM system_events WHERE ts < ' . (($now ?? time()) - EVENTS_KEEP_DAYS * 86400));
}

function siteEvents(PDO $db, int $from, int $to): array {
    $st = $db->prepare('SELECT ts, kind, who, detail FROM system_events WHERE ts BETWEEN ? AND ? ORDER BY ts DESC, id DESC LIMIT ' . EVENTS_MAX);
    $st->execute([$from, $to]);
    $rows = [];
    foreach (array_reverse($st->fetchAll(PDO::FETCH_ASSOC)) as $r) {
        $r = ['ts' => (int)$r['ts'], 'detail' => (array)json_decode((string)$r['detail'], true), 'n' => 1] + $r;
        $i = null;
        if ($r['kind'] === 'limit') foreach ($rows as $k => $o) if ($o['kind'] === 'limit' && $r['ts'] - $o['ts'] < EVENTS_TOGETHER) $i = $k;
        if ($i === null) { $rows[] = $r; continue; }
        $rows[$i]['detail']['to'] = $r['detail']['to'] ?? null;
        $rows[$i]['n']++;
        if ($rows[$i]['who'] !== $r['who']) $rows[$i]['who'] = '';
    }
    $said = static fn(string $kind, mixed $v): string => match ($kind) {
        'limit' => (int)$v > 0 ? langNumber((int)$v) : __('api.events.no_limit'),
        'mode'  => __('api.state.mode_' . $v),
        default => (string)$v,
    };
    return array_map(static function (array $r) use ($said): array {
        $d = $r['detail'];
        $until = isset($d['until']) ? (int)$d['until'] : null;
        $with = ['from' => $said($r['kind'], $d['from'] ?? ''), 'to' => $said($r['kind'], $d['to'] ?? ''), 'n' => $r['n'], 'time' => $until !== null ? formatUptime(max(1, $until - $r['ts'])) : ''];
        $key = $r['kind'] . ($r['kind'] === 'limit' && $r['n'] > 1 ? '_many' : ($r['kind'] === 'silent' && $until === null ? '_now' : ''));
        $who = (string)$r['who'];
        if (str_starts_with($who, '@')) $who = langHas($by = 'api.events.by_' . strtr(substr($who, 1), '-', '_')) ? __($by) : '';
        return ['ts' => $r['ts'], 'until' => $until, 'kind' => $r['kind'], 'text' => __('api.events.' . $key, $with), 'who' => $who];
    }, $rows);
}
