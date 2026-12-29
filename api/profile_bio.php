<?php
$r = profileBioSaveRequest($db, $cfg, currentUser($db), readJsonBody(), getClientIp($cfg));
jsonResponse($r['body'], (int)$r['status']);
