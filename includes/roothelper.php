<?php

const ROOT_HELPER_READS = ['status', 'check', 'preview', 'plan'];

function webAccount(): string {
    $id = function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid()) : false;
    return is_array($id) && $id['name'] !== 'root' ? (string)$id['name'] : 'www-data';
}

function rootHelperSudoLine(string $script): string {
    $name = basename($script, '.sh');
    return "echo '" . webAccount() . ' ALL=(root) NOPASSWD: ' . $script . "' | sudo tee /etc/sudoers.d/" . $name;
}

function rootHelperCommandOk(string $cmd): bool {
    return preg_match('#^[A-Za-z0-9 _./-]{1,255}$#D', $cmd) === 1;
}

function rootHelperExec(string $cmd, array $args, ?array &$lines = null): ?int {
    foreach ($args as $a) $cmd .= ' ' . escapeshellarg((string)$a);
    $lines = [];
    $code = null;
    @exec($cmd . ' 2>&1', $lines, $code);
    $lines = array_map(static fn(string $l): string => mb_scrub($l, 'UTF-8'), $lines);
    return $code;
}

function rootHelperMayRun(string $script, ?string &$said = null): bool {
    $code = rootHelperExec('sudo -n -l', [$script], $lines);
    $said = trim(implode(' ', $lines));
    return $code === 0;
}

function rootHelperRun(string $cmd, array $args, string $missing, string $kept = ''): array {
    $cmd = trim($cmd);
    $out = ['ok' => false, 'json' => null, 'output' => '', 'code' => null, 'error' => null];
    if ($cmd === '') return ['error' => $missing] + $out;
    if (!rootHelperCommandOk($cmd)) return ['error' => __('api.helper.bad_command')] + $out;
    if (!trackerExecAvailable()) return ['error' => __('api.helper.exec_disabled')] + $out;
    $code = $out['code'] = rootHelperExec($cmd, $args, $lines);
    if ($kept !== '' && !in_array($args[0], ROOT_HELPER_READS, true) && !in_array('--dry-run', $args, true)) answerForget($kept);
    $out['output'] = trim(implode("\n", $lines));
    foreach (array_reverse($lines) as $line) {
        $said = str_starts_with(trim($line), '{') ? json_decode($line, true) : null;
        if (is_array($said)) { $out['json'] = $said; break; }
    }
    if ($out['json'] === null) {
        $out['error'] = $out['output'] !== '' ? __('api.helper.no_json', ['out' => mb_substr($out['output'], 0, 300)]) : __('api.helper.no_output', ['code' => (int)$code]);
    } elseif (empty($out['json']['ok']) || $code !== 0) {
        $out['error'] = (string)($out['json']['error'] ?? __('api.helper.exit_code', ['code' => (int)$code]));
    } else {
        $out['ok'] = true;
    }
    return $out;
}
