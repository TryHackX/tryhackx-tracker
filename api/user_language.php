<?php
require_once __DIR__ . '/../includes/lang.php';

if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'login_required'], 401);

$choices = langForUsers($cfg);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    $lang = strtolower(trim((string)($input['language'] ?? '')));
    if ($lang !== '' && !isset($choices[$lang])) {
        jsonResponse(['error' => __('api.lang.not_offered')], 400);
    }
    $db->prepare("UPDATE users SET language = ? WHERE id = ?")
       ->execute([$lang === '' ? null : $lang, (int)$u['id']]);
    setcookie(LANG_COOKIE, '', cookieBaseParams($cfg, ['expires' => 1]));
    jsonResponse(['success' => true, 'language' => $lang]);
}

jsonResponse([
    'success'      => true,
    'language'     => (string)($u['language'] ?? ''),
    'choices'      => $choices,
    'site_default' => (string)($cfg['default_language'] ?? LANG_FALLBACK),
]);
