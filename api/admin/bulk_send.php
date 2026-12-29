<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
if (!in_array($op, ['preview', 'render', 'test', 'queue', 'batches', 'cancel'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}

$audience = (array)($input['audience'] ?? []);
$subject  = (string)($input['subject'] ?? '');
$body     = (string)($input['body'] ?? '');

if (in_array($op, ['render', 'preview', 'batches', 'status'], true)) auditSuppress();
elseif ($op === 'cancel') auditNote(['action' => 'bulk.cancel']);
elseif ($op === 'test') auditNote(['action' => 'bulk.test']);
else auditNote(['target_type' => 'audience', 'target_id' => is_string($audience['mode'] ?? null) ? $audience['mode'] : '']);

$bulkFormats = bulkFormats($cfg);
$format = (string)($input['format'] ?? 'plain');
if (!in_array($format, $bulkFormats, true)) $format = 'plain';
$frame = ($input['frame'] ?? 'site') === 'none' ? 'none' : 'site';
$ownAddress = trim((string)($cfg['site_email'] ?? '')) !== '' ? trim((string)$cfg['site_email']) : 'preview@example.com';

if ($op === 'render') {
    $parts = bulkMailParts($subject !== '' ? $subject : '…', $body, $format, $frame, $cfg, getUnsubscribeUrl($ownAddress, $cfg));
    jsonResponse(['success' => true, 'format' => $format, 'formats' => $bulkFormats, 'frame' => $frame,
                  'html' => $parts['html'], 'text' => $parts['text'],
                  'problem' => bulkBodyProblem(trim($body), $format, $cfg, $frame, $parts) ?? bulkBodyWarning($parts)]);
}

if ($op === 'preview') {
    jsonResponse(['success' => true, 'enabled' => bulkMailEnabled($cfg), 'formats' => $bulkFormats]
                 + bulkPreview($db, $cfg, $audience));
}

if ($op === 'batches') {
    jsonResponse(['success' => true, 'batches' => bulkRecentBatches($db), 'depth' => bulkQueueDepth($db),
                  'enabled' => bulkMailEnabled($cfg), 'per_minute' => bulkMailPerTick($cfg), 'daily_cap' => bulkMailDailyCap($cfg), 'stale_days' => BULK_STALE_DAYS]);
}

if ($op === 'cancel') {
    requireAdminReauth((string)($input['password'] ?? ''), $cfg);
    $id = preg_replace('/[^a-f0-9]/', '', (string)($input['batch_id'] ?? ''));
    if ($id === '') jsonResponse(['error' => __('api.common.invalid_id')], 400);
    $n = bulkCancelBatch($db, $id);
    auditNote(['target_type' => 'batch', 'target_id' => $id, 'detail' => ['cancelled' => $n]]);
    jsonResponse(['success' => true, 'cancelled' => $n,
                  'message' => $n === 1 ? __('api.bulk.cancelled_one', ['n' => $n]) : __('api.bulk.cancelled_many', ['n' => $n])]);
}

if ($op === 'test') {
    if (!bulkMailEnabled($cfg)) jsonResponse(['error' => __('api.bulk.mail_off_first')], 409);
    $to = trim((string)($cfg['site_email'] ?? ''));
    auditNote(['target_type' => 'setting', 'target_id' => 'site_email']);
    if ($to === '') jsonResponse(['error' => __('api.bulk.no_site_email')], 400);
    if (trim($subject) === '' || trim($body) === '') jsonResponse(['error' => __('api.bulk.subject_body_required')], 400);
    if (($problem = bulkBodyProblem(trim($body), $format, $cfg, $frame)) !== null) jsonResponse(['error' => $problem], 400);
    $unsub = getUnsubscribeUrl($to, $cfg);
    $parts = bulkMailParts($subject, trim($body), $format, $frame, $cfg, $unsub);
    $ok = sendEmail($to, $subject, $parts['text'], $parts['html'], $cfg, $unsub);
    jsonResponse(['success' => $ok, 'to' => $to,
                  'message' => $ok ? __('api.bulk.test_sent', ['to' => $to]) : __('api.bulk.mailer_refused')]);
}

requireAdminReauth((string)($input['password'] ?? ''), $cfg);

$wantMail   = !empty($input['email']);
$wantNotify = !empty($input['notify']);
if (!$wantMail && !$wantNotify) {
    jsonResponse(['error' => __('api.bulk.choose_channel')], 400);
}
if ($wantMail && !bulkMailEnabled($cfg)) {
    jsonResponse(['error' => __('api.bulk.mail_off_notify_only')], 409);
}

$subject = trim($subject);
$body = trim($body);
if ($subject === '' || ($wantMail && $body === '')) jsonResponse(['error' => __($wantMail ? 'api.bulk.subject_body_required' : 'api.bulk.subject_required')], 400);
if (($problem = bulkBodyProblem($body, $format, $cfg, $frame)) !== null) jsonResponse(['error' => $problem], 400);

$batch = strInput($input, 'batch_id');
if (!preg_match('/^[a-f0-9]{16}$/', $batch)) $batch = bulkNewBatchId();
$out = dbOneAtATime($db, 'bulk|' . $batch, function () use ($db, $cfg, $audience, $subject, $body, $format, $frame, $batch, $wantMail, $wantNotify): array {
    if (!rateLimitPeek('bulk_batch', $batch, 1, 3600)) return ['error' => __('api.bulk.sent_already'), 'http' => 409];
    $out = ['success' => true, 'notified' => 0, 'queued' => 0, 'skipped' => 0, 'batch_id' => null];
    $db->beginTransaction();
    try {
        if ($wantNotify) $out['notified'] = bulkNotify($db, $audience, $subject, $body, $format);
        $r = $wantMail ? bulkQueue($db, $cfg, $audience, $subject, $body, $format, $frame, $batch) : [];
        if (!empty($r['error'])) { $db->rollBack(); return $r; }
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    rateLimitAllow('bulk_batch', $batch, 1, 3600);
    return $r + $out;
});
if (isset($out['error'])) jsonResponse(['error' => $out['error']], $out['http'] ?? 400);

if ($out['batch_id'] !== null) auditNote(['target_type' => 'batch', 'target_id' => $out['batch_id']]);
auditNote(['say' => 'bulk.queue', 'with' => ['subject' => $subject, 'mails' => $out['queued'], 'notices' => $out['notified']],
           'detail' => ['subject' => mb_substr($subject, 0, 190), 'audience' => $audience, 'notified' => $out['notified'], 'queued' => $out['queued'], 'skipped' => $out['skipped']]]);
$parts = [];
if ($out['notified']) $parts[] = $out['notified'] === 1 ? __('api.bulk.notified_one', ['n' => $out['notified']]) : __('api.bulk.notified_many', ['n' => $out['notified']]);
if ($out['queued']) {
    $mins = (int)ceil($out['queued'] / max(1, bulkMailPerTick($cfg)));
    $eta = $mins <= 1 ? __('api.bulk.eta_minute') : __('api.bulk.eta_minutes', ['m' => $mins]);
    $parts[] = $out['queued'] === 1 ? __('api.bulk.queued_one', ['n' => $out['queued'], 'eta' => $eta]) : __('api.bulk.queued_many', ['n' => $out['queued'], 'eta' => $eta]);
}
if ($out['skipped']) $parts[] = __('api.bulk.skipped', ['n' => $out['skipped']]);
$out['message'] = $parts ? ucfirst(implode(', ', $parts)) . '.' : __('api.bulk.nothing_to_do');
jsonResponse($out);
