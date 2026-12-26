<?php
auditSuppress();
$input = readJsonBody();
$formats = array_merge(['plain'], richtextFormats($cfg, 'report'));
$format = is_string($input['format'] ?? null) ? (string)$input['format'] : 'plain';
if (!in_array($format, $formats, true)) $format = 'plain';
$text = reportTextClean($input['text'] ?? '', REPORT_TEXT_MAX + 1);
$lost = (object)['n' => 0];
jsonResponse([
    'success' => true,
    'formats' => $formats,
    'format'  => $format,
    'html'    => reportTextHtml($text, $format, ['rt_lost' => $lost] + $cfg),
    'problem' => reportTextValidate($text, $format, $cfg),
    'note'    => richtextLostNote($lost),
]);
