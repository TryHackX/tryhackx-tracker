<?php
$r = messageReportActionRequest($db, $cfg, readJsonBody());
jsonResponse($r['body'], (int)$r['status']);
