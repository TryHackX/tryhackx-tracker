<?php
$grAnswer = function (array $g, array $plan) use ($db): array {
    $st = $db->prepare("SELECT COUNT(*) FROM user_group_members WHERE group_id = ?");
    $st->execute([(int)$g['id']]);
    $slug = (string)$g['slug'];
    $label = userGroupRecommendedLabel($slug);
    foreach (['label' => 'a.users.rec_name_', 'about' => 'a.users.rec_about_'] as $k => $prefix) {
        $said = __($prefix . $slug);
        if ($said !== $prefix . $slug) $label[$k] = $said;
    }
    $isAdmin = $slug === 'admin';
    return [
        'group'       => ['id' => (int)$g['id'], 'slug' => (string)$g['slug'], 'name' => userGroupSaid($g)['name'], 'members' => (int)$st->fetchColumn()],
        'recommended' => ['label' => $label['label'], 'about' => $label['about'], 'ids' => $plan['recommended']],
        'held'        => $plan['held'],
        'add'         => $plan['add'],
        'remove'      => $plan['remove'],
        'consent'     => $isAdmin ? ['ids' => userConsentPermissions(), 'add' => $plan['consent_add'], 'applied' => (bool)$plan['consent']] : null,
        'blanket'     => $isAdmin,
    ];
};
$grLoad = function (int $id) use ($db): ?array {
    $st = $db->prepare("SELECT * FROM user_groups WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $g = $grLoad((int)($_GET['id'] ?? 0));
    if ($g === null) jsonResponse(['error' => __('api.groups.not_found')], 404);
    $plan = userGroupRecommendedPlan($g, strInput($_GET, 'consent') === '1');
    if ($plan === null) jsonResponse(['error' => __('api.groups.no_recommended')], 400);
    jsonResponse($grAnswer($g, $plan));
}

requirePost();
$input = readJsonBody(false);
$id = (int)($input['id'] ?? 0);
$mode = (string)($input['mode'] ?? '');
$consent = !empty($input['consent']);
if (!in_array($mode, ['add', 'reset'], true)) jsonResponse(['error' => __('api.groups.rec_bad_mode')], 400);
$expect = $input['expect'] ?? null;
if (!is_array($expect) || !is_array($expect['add'] ?? null) || ($mode === 'reset' && !is_array($expect['remove'] ?? null))) {
    jsonResponse(['error' => __('api.groups.rec_expect')], 400);
}
$was = $grLoad($id);
$plan = $was ? userGroupRecommendedPlan($was, $consent) : null;
if ($plan && $plan['slug'] !== 'admin' && array_filter($plan['add'], 'userIsPanelPermission')) {
    requireAdminReauth((string)($input['confirm_password'] ?? ''), $cfg);
}
$r = userGroupApplyRecommended($db, $id, $mode, $consent, $expect);
if (isset($r['error'])) {
    $g = $grLoad($id);
    switch ($r['error']) {
        case 'not_found':      jsonResponse(['error' => __('api.groups.not_found')], 404);
        case 'no_recommended': jsonResponse(['error' => __('api.groups.no_recommended')], 400);
        case 'bad_mode':       jsonResponse(['error' => __('api.groups.rec_bad_mode')], 400);
        case 'changed':
            jsonResponse(['error' => __('api.groups.rec_changed'), 'code' => 'changed',
                          'preview' => ($g && !empty($r['plan'])) ? $grAnswer($g, $r['plan']) : null], 409);
        default:               jsonResponse(['error' => __('api.groups.rec_admin_capability'), 'code' => (string)$r['error']], 409);
    }
}
$g = $r['group'];
if (!$r['changed']) {
    auditSuppress();
} else {
    auditNote(userGroupRecommendedAudit($g, $mode, $consent && (string)$g['slug'] === 'admin', $r['added'], $r['removed']));
}
jsonResponse(['success' => true, 'changed' => (bool)$r['changed'], 'added' => $r['added'], 'removed' => $r['removed'],
              'preview' => $grAnswer($g, $r['plan'])]);
