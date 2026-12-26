<?php
require_once __DIR__ . '/../../includes/settings_save.php';
require_once __DIR__ . '/../../includes/settings_rules.php';

$input = readJsonBody();
if (!$input || !is_array($input)) jsonResponse(['error' => __('api.common.invalid_input')], 400);

$data = [];
foreach (settingsRegistry() as $k => $r) {
    $given = $input[$k] ?? null;
    if (!array_key_exists($k, $input) || ($given !== null && !is_scalar($given))) continue;
    $given = trim(settingsLines((string)$given));
    if ($given !== '' || $r[0] !== 'secret') $data[$k] = $given;
}
if (!$data) jsonResponse(['error' => __('api.settings.no_valid_settings')], 400);

$data = array_filter($data, fn($v, $k) => !array_key_exists($k, $cfg) || $v !== settingsLines((string)$cfg[$k]), ARRAY_FILTER_USE_BOTH);
if (!$data) {
    auditSuppress();
    jsonResponse(['success' => true, 'unchanged' => true]);
}
$typed = $data;

$seen = $input['seen'] ?? null;
$moved = !is_array($seen) ? [] : array_filter($data, fn($k) => !auditIsSecretKey($k) && ($seen[$k] ?? settingsMark('')) !== settingsMark((string)($cfg[$k] ?? '')), ARRAY_FILTER_USE_KEY);
if ($moved && empty($input['overwrite'])) {
    auditSuppress();
    jsonResponse(['error' => __('api.settings.changed_meanwhile'), 'code' => 'changed', 'changed' => array_map(fn($k) => (string)($cfg[$k] ?? ''), array_combine(array_keys($moved), array_keys($moved)))], 409);
}

[$data, $warnings] = settingsRules($db, $cfg, settingsTyped($data));

$adjusted = settingsAdjusted($typed, $data);
$data = array_filter($data, fn($v, $k) => !array_key_exists($k, $cfg) || (string)$v !== settingsLines((string)$cfg[$k]), ARRAY_FILTER_USE_BOTH);

$reauthChanged = [];
foreach (SETTINGS_REAUTH as $k) {
    if (array_key_exists($k, $data) && $data[$k] !== (string)($cfg[$k] ?? settingDefault($k))) $reauthChanged[] = $k;
}
$faPackNow = ($data['fa_source'] ?? ($cfg['fa_source'] ?? 'cdn6')) === 'pack' ? (string)($data['fa_pack'] ?? ($cfg['fa_pack'] ?? '')) : '';
$faPackWas = ($cfg['fa_source'] ?? 'cdn6') === 'pack' ? (string)($cfg['fa_pack'] ?? '') : '';
if ($faPackNow !== '' && $faPackNow !== $faPackWas) $reauthChanged[] = 'fa_pack';
if ($reauthChanged) {
    $confirmPassword = (string)($input['confirm_password'] ?? '');
    if ($confirmPassword === '') {
        jsonResponse(['error' => __('api.settings.reauth_required', ['keys' => implode(', ', $reauthChanged)]),
                      'reauth_required' => true, 'reauth_keys' => $reauthChanged], 403);
    }
    requireAdminReauth($confirmPassword, $cfg);
}

$auditDiff = auditSettingsDiff($cfg, $data);
if (isset($data['site_url'])) imagesBaseMoved($db, $cfg, imagesBase($cfg), imagesBase(['site_url' => $data['site_url']] + $cfg));
if ($data) setSettings($db, $data);
settingsHistoryAdd($db, $cfg, $data);
backupScheduleBegins($cfg, $data + $cfg);
if (($data['facts_source'] ?? '') === 'desc_name') setSetting($db, 'name_facts_cursor', '');

if (array_key_exists('rep_mode', $data) && (string)$data['rep_mode'] !== (string)($cfg['rep_mode'] ?? 'thumbs')) {
    repRecountAll($db, $data + $cfg);
}

if (array_key_exists('users_require_email_verify', $data)
    && (string)$data['users_require_email_verify'] !== (string)($cfg['users_require_email_verify'] ?? '1')) {
    userSyncVerifiedGroupAll($db, $data + $cfg);
}

if ($auditDiff) {
    auditNote(['target_type' => 'setting', 'target_id' => count($auditDiff) === 1 ? array_key_first($auditDiff) : '', 'say' => 'settings.save',
               'with' => ['n' => count($auditDiff), 'keys' => mb_strimwidth(implode(', ', array_keys($auditDiff)), 0, 118, '…')], 'detail' => $auditDiff]);
} else {
    auditSuppress();
}

$applied = isset($data['admin_login_path']) ? ['admin_login_path' => adminLoginPath($data + $cfg)] : [];

if (isset($data['site_url']) && !isset($data['mail_from_email']) && ($from = (string)($cfg['mail_from_email'] ?? '')) !== '') {
    $mailHosts = mailFromAllowedHosts($data + $cfg);
    if ($mailHosts && !in_array(strtolower(substr(strrchr($from, '@'), 1)), $mailHosts, true)) $warnings[] = __('api.settings.sender_moved', ['from' => $from, 'hosts' => implode(', ', $mailHosts)]);
}
if (isset($data['tracker_mode'])) {
    $cfg['tracker_mode'] = (string)$data['tracker_mode'];
    $agree = scheduleModeAgreement($cfg, true);
    if (!empty($agree['stopped'])) $warnings[] = __('api.schedule.not_running');
    elseif (!empty($agree['known']) && $agree['match'] === false) $warnings[] = __('api.settings.saved_tracker_not_switched', ['actual' => $agree['actual'], 'panel' => $agree['panel']]);
    elseif (empty($agree['known'])) $warnings[] = __('api.settings.saved_mode_unconfirmed', ['detail' => !empty($agree['error']) ? ' (' . $agree['error'] . ')' : '']);
}

if (array_intersect_key($data, ['net_limit_pps' => 1, 'net_limit_burst' => 1, 'net_limit_port' => 1, 'net_limit_trusted' => 1, 'net_limit_blocked' => 1]) && netlimitEnabled($data + $cfg)) $warnings[] = __('api.settings.saved_limit_waits');

jsonResponse(['success' => true] + ($applied ? ['applied' => $applied] : []) + ($warnings ? ['warning' => implode(' ', $warnings)] : [])
             + ($adjusted ? ['adjusted' => $adjusted] : []) + ['seen' => settingsMarks($data)]);
