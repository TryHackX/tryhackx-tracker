<?php
$r = contentReportActionRequest($db, $cfg, readJsonBody());
if (!empty($r['body']['success'])) auditSuppress();
jsonResponse($r['body'], (int)$r['status']);
