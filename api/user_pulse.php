<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled', 'live' => 0], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'not_logged_in', 'live' => 0], 401);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

jsonResponse(['success' => true, 'live' => siteLiveSeconds($cfg)] + userPulseCounts($db, $cfg, $u));
