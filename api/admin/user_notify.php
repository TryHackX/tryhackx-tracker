<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$u = userFindById($db, $id);
if (!$u) jsonResponse(['error' => __('api.users.not_found')], 404);
$title = mb_substr(trim((string)($input['title'] ?? '')), 0, 190);
if ($title === '') jsonResponse(['error' => __('api.users.title_required')], 400);
$format = reportTextFormat($input['format'] ?? 'plain', $cfg);
if ($format === 'plain') {
    $body = mb_substr(trim((string)($input['body'] ?? '')), 0, 5000);
    userNotify($db, $id, 'admin', $title, $body);
    $mailHtml = '';
} else {
    $body = reportTextClean($input['body'] ?? '', 5001);
    if (($why = reportTextValidate($body, $format, $cfg, 5000)) !== null) jsonResponse(['error' => $why], 400);
    userNotify($db, $id, 'admin', $title, '', null, null, $body !== '' ? $body : null, $body !== '' ? $format : null);
    [$mailHtml, $body] = mailRichParts($body, $format, $cfg);
}
$mail = empty($input['email']) ? null
      : userNotifyMail($db, $cfg, $u, ($cfg['site_name'] ?? 'Tracker') . ' — ' . $title, $body !== '' ? $body : $title, $mailHtml !== '' ? ['body_html' => $mailHtml] : []);
auditNote(['target_type' => 'user', 'target_id' => $u['username'], 'with' => ['name' => $u['username']], 'detail' => ['title' => $title, 'mail' => $mail]]);
jsonResponse(['success' => true, 'mail' => $mail]);
