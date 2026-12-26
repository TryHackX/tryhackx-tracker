<?php
require_once __DIR__ . '/../includes/sounds.php';

$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'login_required'], 401);
if (!soundsEnabled($cfg) || !userCan($db, $cfg, 'sounds.use')) jsonResponse(['error' => 'sounds_off'], 403);

$lib = soundLibrary($db, getBaseUrl());
$prefs = soundPrefsValidate($input['prefs'] ?? null, array_keys($lib));
soundPrefsSave($db, (int)$u['id'], $prefs);
$u['sound_prefs'] = json_encode($prefs);
jsonResponse([
    'success' => true,
    'prefs'   => $prefs,
    'client'  => soundClientConfig($db, $cfg, $u, getBaseUrl()),
]);
