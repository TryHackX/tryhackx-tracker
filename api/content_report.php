<?php
$r = contentReportRequest($db, $cfg, usersEnabled($cfg) ? currentUser($db) : null, readJsonBody(), getClientIp($cfg));
jsonResponse($r['body'], (int)$r['status']);
