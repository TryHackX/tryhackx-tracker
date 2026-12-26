<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$message = reportTextClean($input['message'] ?? '', REPORT_TEXT_MAX + 1);
$format = reportTextFormat($input['format'] ?? 'plain', $cfg);

if ($id < 1) {
    jsonResponse(['error' => __('api.common.invalid_id')], 400);
}
if ($message === '') {
    jsonResponse(['error' => __('api.report_text.required')], 400);
}
if (($why = reportTextValidate($message, $format, $cfg)) !== null) {
    jsonResponse(['error' => $why], 400);
}

$result = sendCustomEmail($db, $id, $message, $cfg, null, $format);

auditNote(['target_type' => 'report', 'target_id' => $id, 'with' => ['id' => $id], 'detail' => ['chars' => mb_strlen($message)]]);
if ($result) {
    jsonResponse(['success' => true]);
} else {
    jsonResponse(['error' => __('api.report.email_send_failed')], 500);
}
