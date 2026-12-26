<?php
header('Location: ' . getBaseUrl() . '?' . http_build_query(['action' => 'unsubscribe', 'email' => strInput($_GET, 'email'), 'token' => strInput($_GET, 'token')]), true, 307);
exit;
