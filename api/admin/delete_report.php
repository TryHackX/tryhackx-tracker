<?php
$rows = reportsAsked($db, readJsonBody(), 'reports');
$done = [];
foreach ($rows as $r) if (archiveReport($db, $r)) $done[] = (int)$r['id'];
if (!$done) jsonResponse(['error' => __('api.report.archive_db_error')], 500);
sendStatusNotification($db, $done, 'archived', $cfg, 'archives');

auditNote(['with' => ['id' => $done[0]], 'detail' => ['hash' => $rows[0]['infoHash'], 'title' => mb_substr((string)$rows[0]['objectTitle'], 0, 120)] + (count($done) > 1 ? ['ids' => $done] : [])]);
jsonResponse(['success' => true, 'archived' => count($done)]);
