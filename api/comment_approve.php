<?php
$r = commentApproveRequest($db, $cfg, currentUser($db), readJsonBody());
jsonResponse($r['body'], (int)$r['status']);
