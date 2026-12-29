<?php
function dbClockValidZone(string $tz): bool {
    return (bool)preg_match('/^[+-](?:[01]\d|2[0-3]):[0-5]\d$/', $tz)
        || (bool)preg_match('%^[A-Za-z][A-Za-z0-9_+-]*(?:/[A-Za-z0-9_+-]+){0,2}$%', $tz);
}

function dbClockPublish(PDO $db): string {
    $tz = (string)date('P');
    if (!dbClockValidZone($tz)) return '';
    try {
        $st = $db->prepare("SELECT `value` FROM settings WHERE `key` = 'db_time_zone' LIMIT 1");
        $st->execute();
        $have = (string)($st->fetchColumn() ?: '');
        if ($have !== $tz) {
            $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('db_time_zone', ?)
                          ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")->execute([$tz]);
        }
    } catch (\Throwable $e) {
        return '';
    }
    return $tz;
}

function dbInstant(mixed $datetime): ?int {
    $at = is_string($datetime) && $datetime !== '' ? strtotime($datetime) : false;
    return $at === false ? null : $at;
}

function dbDatetime(int $unix): string { return date('Y-m-d H:i:s', $unix); }

function timeInput(mixed $v, bool $end = false): int|false|null {
    $v = is_int($v) ? (string)$v : (is_string($v) ? str_replace('T', ' ', trim($v)) : '');
    if ($v === '') return null;
    if (preg_match('/^\d{9,11}$/', $v)) return (int)$v;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $v .= $end ? ' 23:59:59' : ' 00:00:00';
    elseif (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v)) $v .= ':00';
    $at = DateTime::createFromFormat('Y-m-d H:i:s', $v);
    return $at && $at->format('Y-m-d H:i:s') === $v ? $at->getTimestamp() : false;
}

function panelInstants(array $answer): array {
    foreach ($answer as $key => &$v) {
        if (is_array($v)) $v = panelInstants($v);
        elseif (is_string($v) && strlen($v) === 19 && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $v)
                && preg_match('/(?:^|_)(?:at|until|after|since|seen|timestamp|started|finished|from|to|new|mute|ban)$/', (string)$key)) $v = dbInstant($v);
    }
    return $answer;
}

function tzValidName(string $tz): bool {
    static $known = null;
    if ($tz === '') return false;
    if ($known === null) $known = array_fill_keys(DateTimeZone::listIdentifiers(), true);
    return isset($known[$tz]);
}

function siteTimezone(array $cfg): string {
    $own = trim((string)($cfg['site_timezone'] ?? ''));
    if (tzValidName($own)) return $own;
    $sched = trim((string)($cfg['tracker_schedule_tz'] ?? ''));
    if (tzValidName($sched)) return $sched;
    $php = date_default_timezone_get();
    return tzValidName($php) ? $php : 'UTC';
}

function userDisplayTimezone(?array $user, array $cfg): DateTimeZone {
    $own = trim((string)($user['timezone'] ?? ''));
    return new DateTimeZone(tzValidName($own) ? $own : siteTimezone($cfg));
}

function userDisplayTime(int $unix, DateTimeZone $tz, string $format = 'Y-m-d H:i:s P'): string {
    return (new DateTimeImmutable('@' . $unix))->setTimezone($tz)->format($format);
}

function userDisplayAt(mixed $datetime, ?array $user, array $cfg, string $format = 'Y-m-d H:i'): string {
    $at = dbInstant($datetime);
    return $at === null ? '' : userDisplayTime($at, userDisplayTimezone($user, $cfg), $format);
}

function timeWithZone(int $unix, array $cfg, ?array $user = null): string {
    return userDisplayTime($unix, userDisplayTimezone($user, $cfg), 'Y-m-d H:i T');
}

function userDisplayDow(int $unix, DateTimeZone $tz): int {
    return (int)(new DateTimeImmutable('@' . $unix))->setTimezone($tz)->format('N');
}

function userDisplayWeekday(int $unix, DateTimeZone $tz): string {
    return __('common.dow_' . userDisplayDow($unix, $tz));
}

function tzOffsetLabel(DateTimeZone $tz, ?int $at = null): string {
    $off = $tz->getOffset(new DateTimeImmutable('@' . ($at ?? time())));
    $abs = abs($off);
    return 'UTC' . ($off < 0 ? '-' : '+') . sprintf('%02d:%02d', intdiv($abs, 3600), intdiv($abs % 3600, 60));
}

function tzRegionLabel(string $region): string {
    $id = strtolower($region);
    if (preg_match('/^[a-z]+$/', $id) !== 1) return $region;
    $said = __('tz.region_' . $id);
    return $said === 'tz.region_' . $id ? $region : $said;
}

function tzChoices(?int $at = null, bool $short = false): array {
    $at = $at ?? time();
    $out = [];
    foreach (DateTimeZone::listIdentifiers() as $id) {
        $slash = strpos($id, '/');
        $region = $slash === false ? 'Other' : substr($id, 0, $slash);
        $name = ($short && $slash !== false)
            ? str_replace('_', ' ', str_replace('/', ' / ', substr($id, $slash + 1)))
            : $id;
        $out[$region][$id] = $name . ' (' . tzOffsetLabel(new DateTimeZone($id), $at) . ')';
    }
    return $out;
}

function tzOptions(string $chosen): string {
    $out = '';
    foreach (tzChoices(null, true) as $region => $zones) {
        $out .= '<optgroup label="' . sanitize(tzRegionLabel($region)) . '">';
        foreach ($zones as $id => $label) $out .= '<option value="' . sanitize($id) . '"' . ($id === $chosen ? ' selected' : '') . '>' . sanitize($label) . '</option>';
        $out .= '</optgroup>';
    }
    return $out;
}
