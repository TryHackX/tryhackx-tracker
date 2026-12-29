<?php
const LOADS_ITSELF = true;
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$ask = "function captchaHttpPost(string \$url, array \$fields): ?array {\n";
$code = str_replace($ask, $ask . "    return (\$GLOBALS['answering'])(\$url, \$fields);\n", (string)file_get_contents($root . '/includes/captcha.php'), $found);
if ($found !== 1) stopSuite(1, 'captchaHttpPost() is not where it was');
$own = tempnam(sys_get_temp_dir(), 'captcha');
$copy = tempnam(sys_get_temp_dir(), 'functions');
$here = var_export($root . '/includes', true);
file_put_contents($own, str_replace('__DIR__', $here, $code));
file_put_contents($copy, str_replace(["__DIR__ . '/captcha.php'", '__DIR__'], [var_export($own, true), $here], (string)file_get_contents($root . '/includes/functions.php')));
require $copy;
array_map('unlink', [$own, $copy]);

$token = str_repeat('t', 40);
$answers = ['nothing' => null, 'an empty answer' => [], 'no' => ['success' => false, 'score' => 0.9], 'no, with the reason' => ['success' => false, 'score' => 0.9, 'error-codes' => ['invalid-input-response']],
            'the word true' => ['success' => 'true', 'score' => 0.9], 'the number 1' => ['success' => 1, 'score' => 0.9], 'yes' => ['success' => true]];
foreach (['recaptcha' => ['recaptcha_site_key', 'recaptcha_secret', 'www.google.com'], 'turnstile' => ['turnstile_site_key', 'turnstile_secret', 'challenges.cloudflare.com'],
          'hcaptcha' => ['hcaptcha_site_key', 'hcaptcha_secret', 'api.hcaptcha.com'], 'recaptcha_v3' => ['recaptcha_v3_site_key', 'recaptcha_v3_secret', 'www.google.com']] as $provider => [$site, $secret, $host]) {
    $cfg = ['recaptcha_enabled' => '1', 'captcha_provider' => $provider, $site => 'the-site-key', $secret => 'the-secret', 'recaptcha_v3_min_score' => '0.5'];
    $cfg['captcha_proven'] = captchaKeysMark($cfg);
    $sent = null;
    $through = static function (?array $answer, ?string $action = null, ?string $given = null) use (&$sent, $cfg, $token): bool {
        $sent = null;
        $GLOBALS['answering'] = static function (string $url, array $fields) use (&$sent, $answer): ?array { $sent = [parse_url($url, PHP_URL_HOST), $fields]; return $answer; };
        return verifyCaptcha($given ?? $token, $cfg, $action);
    };
    $passed = array_keys(array_filter($answers, $through));
    check("$provider: of all the answers only a yes lets through", $passed === ($provider === 'recaptcha_v3' ? [] : ['yes']), implode(', ', $passed));
    $yes = ['success' => true, 'score' => 0.5, 'action' => 'login'];
    check('… it is asked about the answer sent, with its own secret', $through($yes) && $sent[0] === $host && $sent[1]['secret'] === 'the-secret' && $sent[1]['response'] === $token, json_encode($sent));
    check('… and not at all about one too short to be an answer', !$through($yes, null, 'short') && $sent === null, json_encode($sent));
    if ($provider !== 'recaptcha_v3') continue;
    $scores = array_filter([0.1, 0.49, 0.5, 0.9, 'high', null], static fn(mixed $score): bool => $through(['success' => true, 'score' => $score]));
    check('… a score under the lowest one, no score and a score that is no number are refused', array_values($scores) === [0.5, 0.9], json_encode($scores));
    check('… and so is an answer given to another form', $through($yes, 'login') && !$through($yes, 'register'));
}

finish();
