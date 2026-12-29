<?php
require_once __DIR__ . '/../includes/sounds.php';

if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'not_logged_in'], 401);
if (!soundsEnabled($cfg) || !userCan($db, $cfg, 'sounds.use')) jsonResponse(['error' => 'sounds_off'], 403);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$lib = soundLibrary($db, getBaseUrl());
jsonResponse([
    'success'  => true,
    'library'  => soundLibraryForClient($lib),
    'prefs'    => soundPrefsFor($db, $u, $lib),
    'defaults' => soundSiteDefaults($cfg, $lib),
    'kinds'    => soundEventKinds(),
    'pre_max'  => SOUNDS_PREROLL_MAX_MS,
]);
