<?php
$input = readJsonBody();

requireCsrf($input['csrf_token'] ?? null);
if ((trackerMode($cfg) !== 'whitelist' && !scheduleEnabled($cfg)) || ($cfg['whitelist_public_enabled'] ?? '1') !== '1') {
    jsonResponse(['error' => 'registration_disabled'], 400);
}

$submitMode = (($cfg['whitelist_submit_mode'] ?? 'public') === 'users' && usersEnabled($cfg)) ? 'users' : 'public';
$submitUser = null;
if ($submitMode === 'users') {
    $submitUser = currentUser($db);
    if (!$submitUser) jsonResponse(['error' => 'login_required'], 401);
    if (!userCan($db, $cfg, 'whitelist.add')) jsonResponse(['error' => 'no_permission'], 403);
} else {
    if (!captchaConfigured($cfg)) {
        jsonResponse(['error' => 'registration_unavailable'], 503);
    }
    requireCaptcha($input, $cfg);
}

$ip = getClientIp($cfg);
$bucket = ipBucket($ip);

$perHour = (int)($cfg['rate_limit_whitelist'] ?? 10);
if (!rateLimitAllow('whitelist', $bucket, $perHour, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
}
if ($submitUser !== null && !rateLimitAllow('whitelist', 'u' . (int)$submitUser['id'], $perHour, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
}

$max = max(1, min(500, (int)($cfg['whitelist_max_per_submission'] ?? 20)));
$raw = (string)($input['input'] ?? '');
if (strlen($raw) > $max * 2100) {
    jsonResponse(['error' => 'too_many', 'max' => $max], 400);
}
$parsed = parseHashInput($raw, $max);
if ($parsed['too_many']) {
    jsonResponse(['error' => 'too_many', 'max' => $max], 400);
}
$items = $parsed['items'];

if (($cfg['whitelist_require_tracker'] ?? '0') === '1') {
    $ourHosts = whitelistTrackerHosts($cfg);
    $need = __('api.wl.magnet_needs_tracker', ['trackers' => implode(' ' . __('api.wl.or') . ' ', array_filter([(string)($cfg['announce_url'] ?? ''), (string)($cfg['announce_url_https'] ?? '')]))]);
    foreach ($items as &$it) {
        if (empty($it['hash'])) continue;
        if (empty($it['magnet']) || !magnetHasTrackerHost((string)$it['magnet'], $ourHosts)) {
            $it['hash'] = null;
            $it['error'] = empty($it['magnet']) ? __('api.wl.bare_hash_refused') : $need;
        }
    }
    unset($it);
}
$validCount = count(array_filter($items, fn($it) => !empty($it['hash'])));
if ($validCount === 0) {
    jsonResponse(['error' => 'no_valid', 'results' => array_map(fn($it) => ['input' => $it['input'], 'hash' => null, 'status' => 'invalid', 'error' => $it['error']], $items)], 400);
}

$sent = array_values(array_unique(array_filter(array_column($items, 'hash'))));
$ph = implode(',', array_fill(0, count($sent), '?'));
$st = $db->prepare("SELECT info_hash FROM whitelist WHERE info_hash IN ($ph) AND probe_status <> 'failed' UNION SELECT info_hash FROM banned_hashes WHERE info_hash IN ($ph)");
$st->execute(array_merge($sent, $sent));
$newCount = count(array_diff($sent, $st->fetchAll(PDO::FETCH_COLUMN)));
$ipDaily = (int)($cfg['whitelist_ip_daily_max'] ?? 50);
if ($ipDaily > 0 && $newCount > 0) {
    $st = $db->prepare("SELECT COUNT(*) FROM whitelist WHERE ip_bucket = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)");
    $st->execute([$bucket]);
    if ((int)$st->fetchColumn() + $newCount > $ipDaily) {
        jsonResponse(['error' => 'daily_cap', 'retry_after' => 3600, 'scope' => 'ip'], 429);
    }
}
$globalDaily = (int)($cfg['whitelist_daily_cap'] ?? 2000);
if ($globalDaily > 0 && $newCount > 0) {
    $n = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)")->fetchColumn();
    if ($n + $newCount > $globalDaily) {
        jsonResponse(['error' => 'daily_cap', 'retry_after' => 3600, 'scope' => 'global'], 429);
    }
}

$srcOn    = ($cfg['wl_allow_source_url'] ?? '0') === '1';
$descOn   = ($cfg['wl_allow_description'] ?? '0') === '1';
$sourceUrl = $srcOn ? trim((string)($input['source_url'] ?? '')) : '';
$descText  = $descOn ? typedText((string)($input['description'] ?? ''), true) : '';
$descFmt   = (string)($input['description_format'] ?? 'bbcode');

if (wlProbeEnabled($cfg) && $validCount > wlProbeMaxPerSubmit($cfg)) {
    jsonResponse(['error' => __('api.wl.probe_max_per_submit', ['max' => wlProbeMaxPerSubmit($cfg)]),
                  'max' => wlProbeMaxPerSubmit($cfg)], 400);
}

if (($sourceUrl !== '' || $descText !== '') && $validCount > 1) {
    jsonResponse(['error' => __('api.wl.content_one_at_a_time')], 400);
}
if (($sourceUrl !== '' || $descText !== '') && !userCan($db, $cfg, 'content.submit')) {
    jsonResponse(['error' => __('api.wl.content_needs_access')], 403);
}
if (($sourceUrl !== '' || $descText !== '') && ($no = mutedRefusal($submitUser, $cfg)) !== null) jsonResponse(['error' => $no['message']] + $no, 403);
if ($sourceUrl !== '') {
    $e = richtextValidateSourceUrl($sourceUrl, $cfg);
    if ($e !== null) jsonResponse(['error' => $e], 400);
}
if ($descText !== '') {
    if (!in_array($descFmt, richtextFormats($cfg), true)) $descFmt = richtextFormats($cfg)[0];
    $e = richtextValidate($descText, $descFmt, $cfg);
    if ($e !== null) jsonResponse(['error' => $e], 400);
}
$descTicket = null;
if ($sourceUrl !== '' || $descText !== '') {
    $as = antispamCheck($db, $cfg, 'description', antispamSubject($submitUser, $ip), $descText . "\n" . $sourceUrl,
                        ['input' => $input, 'captcha_ok' => wasCaptchaJustSolved()]);
    if (!$as['ok']) jsonResponse($as['body'], (int)$as['status']);
    $descTicket = $as['ticket'];
}

$addCtx = ['source' => 'web', 'ip' => $ip, 'auto_meta' => false];
if ($submitUser !== null) {
    $addCtx['submitter_id'] = (int)$submitUser['id'];
    $addCtx['submitter_public'] = uploadsPublicEnabled($cfg)
        && userIdHasGrantedPermission($db, $cfg, (int)$submitUser['id'], 'uploads.public')
        && !empty($input['submitter_public']);
}
$r = whitelistAddHashes($db, $cfg, $items, $addCtx);

$probing = [];
if (wlProbeEnabled($cfg)) {
    foreach ($r['results'] as $res) {
        if (!empty($res['hash']) && $res['status'] === 'added') $probing[] = $res['hash'];
    }
    if ($probing) {
        wlProbeStart($db, $cfg, $probing);
        $_SESSION['wl_probe'] = array_slice(array_values(array_unique(array_merge((array)($_SESSION['wl_probe'] ?? []), $probing))), -500);
    }
}

$contentSaved = false;
$contentPending = false;
$contentProposed = false;
$contentError = null;
$contentNote = '';
if ($sourceUrl !== '' || $descText !== '') {
    foreach ($r['results'] as $res) {
        if (empty($res['hash']) || !in_array($res['status'], ['added', 'exists'], true)) continue;
        $ca = contentAttach($db, $cfg, $res['hash'],
            ['description' => $descText, 'description_format' => $descFmt, 'source_url' => $sourceUrl],
            $submitUser, $ip);
        if (empty($ca['ok'])) {
            $contentError = (string)$ca['error'];
            break;
        }
        $descTicket = null;
        $contentSaved = !empty($ca['saved']);
        $contentNote = (string)$ca['note'];
        $contentPending = !empty($ca['pending']);
        $contentProposed = !empty($ca['proposed']);
        break;
    }
    antispamRelease($db, $descTicket);
}

$magnets = [];
foreach ($r['results'] as $res) {
    if (!empty($res['hash']) && in_array($res['status'], ['added', 'exists'], true)) {
        $name = null;
        foreach ($items as $it) { if (($it['hash'] ?? null) === $res['hash']) { $name = $it['name'] ?? null; break; } }
        $magnets[$res['hash']] = buildMagnet($res['hash'], $name, $cfg);
    }
}

jsonResponse([
    'success' => true,
    'results' => array_map(fn($x) => ['input' => mb_substr((string)$x['input'], 0, 200), 'hash' => $x['hash'], 'status' => $x['status'], 'error' => $x['error']], $r['results']),
    'summary' => $r['summary'],
    'announce' => ['udp' => (string)($cfg['announce_url'] ?? ''), 'http' => (string)($cfg['announce_url_https'] ?? ''),
                   'all' => announceUrls($cfg)],
    'content_saved' => $contentSaved,
    'content_pending' => $contentPending,
    'content_proposed' => $contentProposed,
    'content_error' => $contentError,
    'content_note' => $contentNote,
    'probe' => wlProbeEnabled($cfg)
        ? ['on' => true, 'hashes' => $probing, 'timeout_minutes' => wlProbeTimeoutMinutes($cfg),
           'on_fail' => wlProbeOnFail($cfg)]
        : ['on' => false],
    'magnets' => $magnets,
    'active_in_seconds' => $r['active_in_seconds'],
    'file_ok' => (bool)($r['file']['ok'] ?? true),
    'captcha_solved' => true,
]);
