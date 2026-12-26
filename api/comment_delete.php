<?php
$r = commentDeleteRequest($db, $cfg, currentUser($db), readJsonBody());
jsonResponse($r['body'], (int)$r['status']);
