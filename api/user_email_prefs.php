<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'login_required'], 401);
$email = trim((string)($u['email'] ?? ''));
if ($email === '') jsonResponse(['error' => 'no_email'], 400);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    $type = strInput($input, 'type') === 'bulk' ? 'bulk' : 'account';
    $now = mailChoose($db, $email, [$type => !empty($input['enabled'])]);
    jsonResponse(['success' => true, 'enabled' => $now[$type], 'type' => $type]);
}

$now = mailChoices($db, $email);
jsonResponse(['success' => true, 'enabled' => $now['account'], 'bulk_enabled' => $now['bulk']]);
