<?php
require_once __DIR__ . '/lang.php';

const PASSWORD_MAX = 200;
const PASSWORD_PANEL_MIN = 10;
const PASSWORD_RULES = ['lower', 'upper', 'digit', 'special', 'guessable'];
const PASSWORD_POPULAR = 'assets/common-passwords.txt';

function passwordPolicy(array $cfg, bool $panel = false): array {
    $asked = array_map('trim', explode(',', (string)($cfg['password_rules'] ?? implode(',', PASSWORD_RULES))));
    $rules = ['length', ...array_intersect(['lower', 'upper', 'digit', 'special'], $asked)];
    if (in_array('guessable', $asked, true)) array_push($rules, 'common', 'name');
    return ['min' => max($panel ? PASSWORD_PANEL_MIN : 8, min(64, (int)($cfg['password_min_length'] ?? 8))), 'rules' => $rules];
}

function passwordIssues(string $password, array $cfg, array $names = [], bool $panel = false): array {
    $policy = passwordPolicy($cfg, $panel);
    $length = mb_strlen($password);
    $ok = [
        'length'  => $length >= $policy['min'] && $length <= PASSWORD_MAX,
        'lower'   => (bool)preg_match('/[a-z]/', $password),
        'upper'   => (bool)preg_match('/[A-Z]/', $password),
        'digit'   => (bool)preg_match('/[0-9]/', $password),
        'special' => (bool)preg_match('/[^a-zA-Z0-9]/', $password),
        'common'  => $password !== '' && !passwordIsPopular($password),
        'name'    => $password !== '' && !passwordHasName($password, $names),
    ];
    return array_values(array_filter($policy['rules'], static fn($rule) => !$ok[$rule]));
}

function passwordProblem(array $issues, array $cfg, bool $panel = false, ?string $lang = null): string {
    if (!$issues) return '';
    $words = array_map(static function ($rule) use ($cfg, $panel, $lang) {
        $key = 'password.' . $rule;
        $with = ['n' => passwordPolicy($cfg, $panel)['min']];
        $said = $lang === null ? __($key, $with) : langFor($lang, $key, $with);
        return mb_strtolower(mb_substr($said, 0, 1)) . mb_substr($said, 1);
    }, $issues);
    $with = ['rules' => implode(', ', $words)];
    return $lang === null ? __('password.problem', $with) : langFor($lang, 'password.problem', $with);
}

function passwordCore(string $text): string {
    $text = preg_replace('/^[^\p{L}@$]+|[^\p{L}]+$/u', '', mb_strtolower($text)) ?? '';
    $text = strtr($text, ['@' => 'a', '4' => 'a', '3' => 'e', '1' => 'i', '!' => 'i', '0' => 'o', '5' => 's', '$' => 's', '7' => 't']);
    return preg_replace('/[^\p{L}]+/u', '', $text) ?? '';
}

function passwordHasName(string $password, array $names): bool {
    $plain = mb_strtolower($password);
    $core = passwordCore($password);
    foreach ($names as $name) {
        $name = mb_strtolower(explode('@', trim((string)$name))[0]);
        $letters = passwordCore($name);
        if (mb_strlen($name) >= 4 && (str_contains($plain, $name) || (mb_strlen($letters) >= 4 && str_contains($core, $letters)))) return true;
        if ($letters !== '' && $core === $letters) return true;
    }
    return false;
}

function passwordIsPopular(string $password): bool {
    static $list = null;
    $list ??= array_fill_keys(@file(__DIR__ . '/../' . PASSWORD_POPULAR, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], true);
    $plain = mb_strtolower($password);
    foreach ([$plain, rtrim($plain, '0123456789!@#$%^&*()_-+=.,;:?/'), passwordCore($password)] as $form) {
        if ($form !== '' && isset($list[$form])) return true;
    }
    return false;
}

function passwordEye(): string {
    $said = _h('js.common.pw_show');
    return '<button type="button" class="pw-eye" aria-pressed="false" aria-label="' . $said . '" title="' . $said . '">'
        . '<i class="bi bi-eye" aria-hidden="true"></i><i class="bi bi-eye-slash" aria-hidden="true"></i></button>';
}

function passwordChecklist(array $cfg, string $for, array $o = []): string {
    $policy = passwordPolicy($cfg, !empty($o['panel']));
    $items = '';
    foreach ($policy['rules'] as $rule) {
        $items .= '<li class="pw-req" data-rule="' . $rule . '"><i class="bi bi-x-lg pw-no" aria-hidden="true"></i><i class="bi bi-check-lg pw-yes" aria-hidden="true"></i>'
            . '<span>' . _h('password.' . $rule, ['n' => $policy['min']]) . '</span><span class="pw-said">' . _h('password.met') . '</span></li>';
    }
    $names = array_values(array_filter(array_map(static fn($n) => explode('@', (string)$n)[0], $o['names'] ?? []), static fn($n) => $n !== ''));
    $data = ['for' => $for, 'min' => $policy['min'], 'names' => json_encode($names, JSON_UNESCAPED_UNICODE), 'fields' => implode(' ', $o['fields'] ?? []),
             'list' => in_array('common', $policy['rules'], true) ? getBaseUrl() . PASSWORD_POPULAR . assetVer(PASSWORD_POPULAR) : ''];
    $html = '<div class="pw-check" id="' . sanitize($o['id'] ?? $for . '-check') . '"';
    foreach ($data as $k => $v) $html .= ' data-' . $k . '="' . sanitize((string)$v) . '"';
    if (!empty($o['optional'])) $html .= ' data-optional hidden';
    return $html . '><div class="pw-bar" aria-hidden="true"><span></span></div><ul class="pw-reqs">' . $items . '</ul></div>';
}

function passwordMatch(string $for, string $repeat, bool $bad = true): string {
    return '<div class="pw-match" data-for="' . sanitize($for) . '" data-repeat="' . sanitize($repeat) . '" role="status">'
        . '<span class="pw-yes"><i class="bi bi-check-lg" aria-hidden="true"></i> ' . _h('password.match') . '</span>'
        . ($bad ? '<span class="pw-no"><i class="bi bi-x-lg" aria-hidden="true"></i> ' . _h('password.mismatch') . '</span>' : '') . '</div>';
}
