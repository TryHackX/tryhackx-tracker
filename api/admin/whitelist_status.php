<?php
$status = whitelistStatus($db, $cfg);
$status['server_time'] = time();

jsonResponse($status);
