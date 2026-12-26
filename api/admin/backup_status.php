<?php
$now = time();
$dir = backupDir($cfg);

$profiles = [];
foreach (BACKUP_PROFILES as $pid) {
    $profiles[] = [
        'id'    => $pid,
        'label' => backupProfileLabel($pid),
        'hint'  => backupProfileItems($pid, $cfg),
    ];
}

$dbBytes = 0;
try {
    $dbBytes = (int)$db->query(
        "SELECT SUM(DATA_LENGTH + INDEX_LENGTH) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn();
} catch (\Throwable $e) {}

$out = [
    'ok'          => true,
    'server_time' => $now,
    'profiles'    => $profiles,
    'db_bytes'    => $dbBytes,
    'configured'  => [
        'enabled'      => backupEnabled($cfg),
        'dir'          => $dir,
        'profile'      => backupProfile($cfg),
        'profile_label' => backupProfileLabel(backupProfile($cfg)),
        'items'        => backupProfileItems(backupProfile($cfg), $cfg),
        'keep'         => backupKeep($cfg),
        'keep_full'    => backupKeepFull($cfg),
        'keep_days'    => backupKeepDays($cfg),
        'max_gb'       => backupMaxGb($cfg),
        'nice'         => backupNice($cfg),
        'gpg'          => backupGpgRecipient($cfg),
    ],
    'schedule' => [
        'valid'    => backupParseSchedule((string)($cfg['backup_schedule'] ?? '')) !== null,
        'describe' => backupScheduleDescribe((string)($cfg['backup_schedule'] ?? ''), backupTimezone($cfg)),
        'next'     => backupScheduleNext((string)($cfg['backup_schedule'] ?? ''), backupTimezone($cfg), $now),
    ],
    'check'    => null,
    'status'   => null,
    'archives' => [],
    'safety'   => [],
    'error'    => null,
];

if (backupCommand($cfg) === '') {
    $out['error'] = __('api.backup.no_helper');
} elseif (!trackerExecAvailable()) {
    $out['error'] = __('api.helper.exec_disabled');
} else {
    $out['status'] = backupStatus($cfg);
    $check = backupKnown($cfg, 'check', fn() => backupCheck($cfg));
    $out['check'] = $check;
    if (!empty($check['root']) || !empty($check['mariadb_dump']) || !empty($check['script'])) {
        $list = backupKnown($cfg, 'list', fn() => backupList($cfg));
        $out['archives'] = $list['archives'] ?? [];
        $out['safety'] = $list['safety'] ?? [];
        $out['total_bytes'] = (int)($list['total_bytes'] ?? 0);
        $out['safety_bytes'] = (int)($list['safety_bytes'] ?? 0);
        $out['free_bytes']  = (int)($list['free_bytes'] ?? 0);
        if (!empty($list['error'])) $out['error'] = $list['error'];
    } elseif (!empty($check['error'])) {
        $out['error'] = (string)$check['error'];
    }
}

$state = backupStateRead();
$out['last_error'] = $state['last_error'] ?? null;
$out['last_error_at'] = (int)$state['last_error_at'];
$out['problem'] = is_array($state['problem']) ? array_intersect_key($state['problem'], array_flip(['kind', 'newest'])) + ['retry_at' => (int)$state['retry_at']] : null;

jsonResponse($out);
