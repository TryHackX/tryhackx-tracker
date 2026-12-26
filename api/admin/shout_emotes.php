<?php
require_once __DIR__ . '/../../includes/shout.php';

$base = getBaseUrl();
$listing = function () use ($db, $cfg, $base): array {
    $rows = [];
    $old = shoutEmoteSvgOld($db);
    foreach (shoutEmotes($db, $cfg, false) as $e) {
        $rows[] = [
            'id' => $e['id'], 'code' => $e['code'], 'name' => $e['name'], 'mime' => $e['mime'],
            'bytes' => $e['bytes'], 'w' => $e['width'], 'h' => $e['height'],
            'sticker' => $e['is_sticker'], 'enabled' => $e['enabled'],
            'url' => shoutEmoteUrl($e, $base), 'created_at' => $e['created_at'],
            'uploaded_by' => $e['uploaded_by'], 'uploader' => null, 'uploader_avatar' => '',
            'pending' => !empty($e['waiting']) && $e['uploaded_by'] !== null,
            'issue' => $old[$e['id']] ?? '',
        ];
    }
    $ids = array_values(array_unique(array_filter(array_column($rows, 'uploaded_by'), fn($v) => $v !== null)));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id, username, avatar_sha FROM users WHERE id IN ($in)");
        $st->execute($ids);
        $names = [];
        $faces = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $names[(int)$u['id']] = (string)$u['username'];
            $faces[(int)$u['id']] = userAvatarField($u, 20, $base, $cfg);
        }
        foreach ($rows as $i => $r) {
            if ($r['uploaded_by'] !== null) {
                $rows[$i]['uploader'] = $names[(int)$r['uploaded_by']] ?? null;
                $rows[$i]['uploader_avatar'] = $faces[(int)$r['uploaded_by']] ?? '';
            }
        }
    }
    return $rows;
};
$limits = fn(): array => ['max_kb' => shoutEmoteMaxKb($cfg), 'max_px' => shoutEmoteMaxPx($cfg),
                          'per_user' => shoutEmotePerUser($cfg), 'enabled' => shoutEmotesEnabled($cfg),
                          'stickers' => shoutStickersEnabled($cfg), 'approval' => shoutEmoteApproval($cfg)];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => true, 'emotes' => $listing()] + $limits());
}

$maxKb = shoutEmoteMaxKb($cfg);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxKb * 1024 * 2 + 4096) {
    jsonResponse(['error' => __('api.emote.too_large', ['kb' => $maxKb])], 413);
}
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
$id = (int)($input['id'] ?? 0);

if ($op === '' || $op === 'list') {
    auditSuppress();
    jsonResponse(['success' => true, 'emotes' => $listing()] + $limits());
}

if ($op === 'upload') {
    $b64 = (string)($input['data'] ?? '');
    if (($comma = strpos($b64, ',')) !== false && str_starts_with($b64, 'data:')) $b64 = substr($b64, $comma + 1);
    if (strlen($b64) > (int)($maxKb * 1024 * 4 / 3) + 64) {
        jsonResponse(['error' => __('api.emote.too_large', ['kb' => $maxKb])], 413);
    }
    $bytes = base64_decode($b64, true);
    if ($bytes === false || $bytes === '') jsonResponse(['error' => __('api.emote.not_image')], 400);
    $r = shoutEmoteStore($db, $cfg, (string)($input['code'] ?? ''), (string)($input['name'] ?? ''), $bytes,
                         null, !empty($input['sticker']));
    if (empty($r['ok'])) {
        $vars = ['kb' => $maxKb, 'px' => shoutEmoteMaxPx($cfg), 'n' => shoutEmotePerUser($cfg),
                 'code' => (string)($r['detail'] ?? ''), 'name' => (string)($r['detail'] ?? '')];
        if ($r['error'] === 'api.emote.unsafe_svg') $vars['why'] = shoutEmoteIssueText((string)$r['detail']);
        jsonResponse(['error' => __((string)$r['error'], $vars), 'detail' => (string)($r['detail'] ?? '')],
                     (int)($r['status'] ?? 400));
    }
    auditNote(['action' => 'shout.emote_add', 'target_type' => 'emote', 'target_id' => ':' . $r['row']['code'] . ':',
               'detail' => ['id' => (int)$r['row']['id'], 'mime' => (string)$r['row']['mime'], 'bytes' => (int)$r['row']['bytes']]]);
    jsonResponse(['success' => true, 'message' => __('api.emote.added'), 'emotes' => $listing(),
                  'added' => ['id' => (int)$r['row']['id'], 'code' => (string)$r['row']['code']]] + $limits());
}

if ($op === 'enable' || $op === 'disable') {
    $st = $db->prepare("SELECT code, enabled, approved_at, uploaded_by FROM shout_emotes WHERE id = ?");
    $st->execute([$id]);
    $was = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($was === null) jsonResponse(['error' => __('api.emote.unknown')], 404);
    if ($op === 'enable') shoutEmoteApprove($db, $id);
    else                  shoutEmoteSetFlag($db, $id, 'enabled', false);
    $approved = $op === 'enable' && $was['approved_at'] === null && $was['uploaded_by'] !== null;
    if ($approved) shoutEmoteTell($db, $cfg, (int)$was['uploaded_by'], (string)$was['code'], true);
    auditNote(['action' => $approved ? 'shout.emote_approve' : 'shout.emote_change', 'target_type' => 'emote', 'target_id' => ':' . $was['code'] . ':',
               'detail' => ['id' => $id, 'op' => $op, 'uploaded_by' => $was['uploaded_by'] !== null ? (int)$was['uploaded_by'] : null]]);
    jsonResponse(['success' => true, 'message' => __($approved ? 'api.emote.approved' : 'api.common.saved'),
                  'emotes' => $listing()] + $limits());
}

if ($op === 'rename') {
    $r = shoutEmoteRename($db, $id, (string)($input['name'] ?? ''));
    if (empty($r['ok'])) {
        jsonResponse(['error' => __((string)$r['error'], ['name' => (string)($r['detail'] ?? '')]),
                      'detail' => (string)($r['detail'] ?? '')], (int)($r['status'] ?? 400));
    }
    auditNote(['target_type' => 'emote', 'target_id' => ':' . $r['row']['code'] . ':', 'detail' => ['id' => $id, 'name' => (string)$r['row']['name']]]);
    jsonResponse(['success' => true, 'message' => __('api.emote.renamed'), 'emotes' => $listing(),
                  'renamed' => ['id' => (int)$r['row']['id'], 'name' => (string)$r['row']['name']]] + $limits());
}

if ($op === 'sticker') {
    if (!shoutEmoteSetFlag($db, $id, 'is_sticker', !empty($input['on'])) && shoutEmoteGet($db, $id) === null) {
        jsonResponse(['error' => __('api.emote.unknown')], 404);
    }
    auditNote(['target_type' => 'emote', 'target_id' => ':' . (shoutEmoteGet($db, $id)['code'] ?? $id) . ':', 'detail' => ['id' => $id, 'sticker' => !empty($input['on'])]]);
    jsonResponse(['success' => true, 'message' => __('api.common.saved'), 'emotes' => $listing()] + $limits());
}

if ($op === 'delete') {
    $r = shoutEmoteDelete($db, $id, null);
    if (empty($r['ok'])) jsonResponse(['error' => __((string)$r['error'])], (int)($r['status'] ?? 400));
    if ($r['row']['approved_at'] === null && $r['row']['uploaded_by'] !== null) shoutEmoteTell($db, $cfg, (int)$r['row']['uploaded_by'], (string)$r['row']['code'], false);
    auditNote(['action' => 'shout.emote_delete', 'target_type' => 'emote', 'target_id' => ':' . $r['row']['code'] . ':', 'detail' => ['id' => (int)$r['row']['id']]]);
    jsonResponse(['success' => true, 'message' => __('api.emote.deleted'), 'emotes' => $listing()] + $limits());
}

jsonResponse(['error' => __('api.common.unknown_op')], 400);
