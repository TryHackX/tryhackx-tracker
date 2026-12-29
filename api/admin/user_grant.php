<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$u = userFindById($db, $id);
if (!$u) jsonResponse(['error' => __('api.users.not_found')], 404);

$groupRef = trim((string)($input['group'] ?? ''));
$group = ctype_digit($groupRef)
    ? (function () use ($db, $groupRef) { $s = $db->prepare("SELECT * FROM user_groups WHERE id = ?"); $s->execute([(int)$groupRef]); return $s->fetch(PDO::FETCH_ASSOC) ?: null; })()
    : userGroupBySlug($db, $groupRef);
if (!$group) jsonResponse(['error' => __('api.groups.not_found')], 404);
if ($group['slug'] === 'guest') jsonResponse(['error' => __('api.users.guest_not_grantable')], 400);
auditNote(['target_type' => 'user', 'target_id' => (string)$u['username'], 'detail' => ['group' => $group['slug']]]);

$opensPanel = userGroupOpensPanel($group);
if ($opensPanel && !panelIsOwner($db)) jsonResponse(['error' => __('api.users.owner_only_panel_group')], 403);

$duration = (string)($input['duration'] ?? 'permanent');
$grantedAt = null;
if ($duration === 'custom') {
    $from = timeInput($input['from'] ?? '');
    $to = timeInput($input['to'] ?? '', true);
    if ($from === false || $to === false) jsonResponse(['error' => __('api.users.invalid_date')], 400);
    if ($from !== null && $to !== null && $to <= $from) jsonResponse(['error' => __('api.users.to_after_from')], 400);
    if ($to !== null && $to <= time()) jsonResponse(['error' => __('api.users.to_in_future')], 400);
    $grantedAt = $from === null ? null : dbDatetime($from);
    $expiresAt = $to === null ? null : dbDatetime($to);
} elseif (!isset(USER_DURATIONS[$duration])) {
    jsonResponse(['error' => __('api.users.invalid_duration')], 400);
}
if ($group['slug'] === 'admin' && userIsRootAdmin($u, $cfg) && ($duration === 'custom' ? $grantedAt !== null || $expiresAt !== null : $duration !== 'permanent')) {
    jsonResponse(['error' => __('api.users.owner_keeps_admin')], 400);
}
$now = userMembership($db, $id, (int)$group['id']);
$inForce = $now !== null && strtotime((string)$now['granted_at']) <= time() && ($now['expires_at'] === null || strtotime((string)$now['expires_at']) >= time());
if ($inForce && $grantedAt !== null && strtotime($grantedAt) > time() && empty($input['replace'])) {
    auditSuppress();
    jsonResponse(['error' => 'replace', 'code' => 'replace', 'until' => $now['expires_at'], 'from' => $grantedAt], 409);
}

$note = mb_substr(trim((string)($input['note'] ?? '')), 0, 255);
if ($opensPanel) requireAdminReauth((string)($input['confirm_password'] ?? ''), $cfg);
$res = userMembershipChange($db, $id, fn(): array => userGrantGroup($db, $id, (int)$group['id'],
    $duration === 'custom' ? $expiresAt : userDurationExpiry($db, $id, (int)$group['id'], $duration), 'admin', $note, true, $grantedAt));
$mail = null;
if (!empty($input['email'])) {
    $uLang = recipientLang($cfg, $u);
    $mail = userNotifyMail($db, $cfg, $u, langFor($uLang, 'mail.group_granted_subject', ['site' => $cfg['site_name'] ?? 'Tracker', 'group' => userGroupSaid($group, $uLang)['name']]),
        userGrantSentence($cfg, $u, $grantedAt, $res['expires_at'], $note, true), ['lang' => $uLang]);
}
auditNote(['say' => $res['expires_at'] !== null ? 'user.grant' : 'user.grant.forever', 'with' => ['name' => $u['username'], 'group' => $group['slug'], 'until' => (string)$res['expires_at']],
           'detail' => ['group' => $group['slug'], 'duration' => $duration, 'expires_at' => $res['expires_at'], 'note' => $note, 'mail' => $mail]]);
jsonResponse(['success' => true, 'mail' => $mail, 'group' => $group['slug'], 'granted_at' => $res['granted_at'], 'expires_at' => $res['expires_at']]);
