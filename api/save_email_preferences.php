<?php
$input = readJsonBody();
if (!$input || !is_array($input)) {
    jsonResponse(['error' => __('api.common.invalid_input')], 400);
}

$email = trim(strInput($input, 'email'));
$token = trim(strInput($input, 'token'));
$preferences = $input['preferences'] ?? [];

if (!$email || !$token) {
    jsonResponse(['error' => __('api.unsubscribe.missing_params')], 400);
}

$secret = $cfg['hmac_secret'] ?? '';
if (!verifyUnsubscribeToken($email, $token, $secret)) {
    jsonResponse(['error' => __('api.unsubscribe.invalid_token')], 403);
}

if (!is_array($preferences)) {
    jsonResponse(['error' => __('api.unsubscribe.invalid_preferences')], 400);
}

mailChoose($db, $email, $preferences);
jsonResponse(['success' => true]);
