<?php
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/roothelper.php';

function sysctlKeys(): array {
    static $k = null;
    if ($k !== null) return $k;
    return $k = [
        'rmem_max' => [
            'sysctl' => 'net.core.rmem_max', 'unit' => 'bytes', 'group' => 'receive',
            'label' => __('api.sysctl.key_rmem_max_label'),
            'what'  => __('api.sysctl.key_rmem_max_what'),
            'min' => 4096, 'max' => 268435456,
        ],
        'rmem_default' => [
            'sysctl' => 'net.core.rmem_default', 'unit' => 'bytes', 'group' => 'receive',
            'label' => __('api.sysctl.key_rmem_default_label'),
            'what'  => __('api.sysctl.key_rmem_default_what'),
            'min' => 4096, 'max' => 268435456, 'ack' => true,
        ],
        'wmem_max' => [
            'sysctl' => 'net.core.wmem_max', 'unit' => 'bytes', 'group' => 'send',
            'label' => __('api.sysctl.key_wmem_max_label'),
            'what'  => __('api.sysctl.key_wmem_max_what'),
            'min' => 4096, 'max' => 268435456,
        ],
        'wmem_default' => [
            'sysctl' => 'net.core.wmem_default', 'unit' => 'bytes', 'group' => 'send',
            'label' => __('api.sysctl.key_wmem_default_label'),
            'what'  => __('api.sysctl.key_wmem_default_what'),
            'min' => 4096, 'max' => 268435456, 'ack' => true,
        ],
        'netdev_max_backlog' => [
            'sysctl' => 'net.core.netdev_max_backlog', 'unit' => 'packets', 'group' => 'queue',
            'label' => __('api.sysctl.key_netdev_max_backlog_label'),
            'what'  => __('api.sysctl.key_netdev_max_backlog_what'),
            'min' => 100, 'max' => 32768,
        ],
        'udp_mem' => [
            'sysctl' => 'net.ipv4.udp_mem', 'unit' => 'pages3', 'group' => 'global',
            'label' => __('api.sysctl.key_udp_mem_label'),
            'what'  => __('api.sysctl.key_udp_mem_what'),
            'min' => 4096, 'max' => 0,
        ],
        'udp_rmem_min' => [
            'sysctl' => 'net.ipv4.udp_rmem_min', 'unit' => 'bytes', 'group' => 'receive',
            'label' => __('api.sysctl.key_udp_rmem_min_label'),
            'what'  => __('api.sysctl.key_udp_rmem_min_what'),
            'min' => 4096, 'max' => 16777216,
        ],
        'udp_wmem_min' => [
            'sysctl' => 'net.ipv4.udp_wmem_min', 'unit' => 'bytes', 'group' => 'send',
            'label' => __('api.sysctl.key_udp_wmem_min_label'),
            'what'  => __('api.sysctl.key_udp_wmem_min_what'),
            'min' => 4096, 'max' => 16777216,
        ],
    ];
}

function sysctlCommand(array $cfg): string { return trim((string)($cfg['sysctl_cmd'] ?? '')); }
function sysctlEnabled(array $cfg): bool { return (($cfg['sysctl_enabled'] ?? '0') === '1') && sysctlCommand($cfg) !== ''; }
const SYSCTL_CONFIRM_MIN = 120;
const SYSCTL_CONFIRM_MAX = 900;
function sysctlConfirmSeconds(array $cfg): int {
    return (int)(round(max(SYSCTL_CONFIRM_MIN, min(SYSCTL_CONFIRM_MAX, (int)($cfg['sysctl_confirm_seconds'] ?? SYSCTL_CONFIRM_MIN))) / 60) * 60);
}

function sysctlRun(array $cfg, array $args): array {
    return rootHelperRun(sysctlCommand($cfg), $args, __('api.sysctl.run_no_helper'), 'sysctl_status');
}

function sysctlStatus(array $cfg, int $port = 6969, bool $fresh = false): array {
    return answerKept('sysctl_status', sysctlCommand($cfg) . ' ' . $port, HELPER_STATUS_TTL, static function () use ($cfg, $port): array {
        $r = sysctlRun($cfg, ['status', (string)$port]);
        return $r['ok'] ? $r['json'] : ['ok' => false, 'error' => $r['error'] ?? __('api.common.unknown_error'), 'output' => $r['output']];
    }, $fresh);
}

function sysctlValidate(string $key, string $value, array $st): string {
    $keys = sysctlKeys();
    if (!isset($keys[$key])) return 'unknown key: ' . $key;
    $k = $keys[$key];
    $memKb = (int)($st['mem_total_kb'] ?? 0);
    $pageSize = max(1, (int)($st['page_size'] ?? 4096));
    $cpus = max(1, (int)($st['cpus'] ?? 1));

    if ($k['unit'] === 'pages3') {
        $parts = preg_split('/\s+/', trim($value));
        if (count($parts) !== 3) return __('api.sysctl.udp_mem_three');
        foreach ($parts as $p) if (!ctype_digit($p)) return __('api.sysctl.udp_mem_digits');
        [$a, $b, $c] = array_map('intval', $parts);
        if (!($a < $b && $b < $c)) return __('api.sysctl.udp_mem_increasing');
        if ($memKb > 0) {
            $totalPages = (int)($memKb * 1024 / $pageSize);
            $ref = preg_split('/\s+/', trim((string)(($st['baseline']['values']['udp_mem'] ?? '')
                                                     ?: ($st['values']['udp_mem'] ?? ''))));
            $refA = count($ref) === 3 && ctype_digit($ref[0]) ? (int)$ref[0] : 0;
            $refB = count($ref) === 3 && ctype_digit($ref[1]) ? (int)$ref[1] : 0;
            $refC = count($ref) === 3 && ctype_digit($ref[2]) ? (int)$ref[2] : 0;
            $capA = max((int)($totalPages / 100), $refA * 2);
            $capB = max((int)($totalPages / 10),  $refB * 2);
            $capC = max((int)($totalPages / 4),   $refC * 2);
            if ($a > $capA) {
                return __('api.sysctl.udp_mem_min_high', ['pages' => langNumber($a), 'bytes' => sysctlHumanBytes($a * $pageSize), 'cap' => langNumber($capA)]);
            }
            if ($b > $capB) return __('api.sysctl.udp_mem_pressure_high', ['cap' => langNumber($capB)]);
            if ($c > $capC) {
                return __('api.sysctl.udp_mem_max_high', ['pages' => langNumber($c), 'bytes' => sysctlHumanBytes($c * $pageSize), 'ram' => sysctlHumanBytes($memKb * 1024)]);
            }
        }
        return '';
    }

    if (!ctype_digit(trim($value))) return __('api.sysctl.not_integer', ['label' => $k['label']]);
    $v = (int)$value;
    if ($v < $k['min']) return __('api.sysctl.below_min', ['label' => $k['label'], 'min' => langNumber($k['min'])]);
    if ($k['max'] > 0 && $v > $k['max']) {
        if ($key === 'netdev_max_backlog') {
            return __('api.sysctl.backlog_too_high', ['max' => langNumber($k['max']), 'cpus' => $cpus, 'total' => langNumber($k['max'] * $cpus)]);
        }
        return __('api.sysctl.above_max', ['label' => $k['label'], 'max' => langNumber($k['max'])]);
    }
    if ($k['unit'] === 'bytes' && $memKb > 0 && $v > (int)($memKb * 1024 / 8)) {
        return __('api.sysctl.eighth_of_ram', ['label' => $k['label']]);
    }
    return '';
}

function sysctlBigStep(string $key, string $wanted, string $current): bool {
    if (sysctlKeys()[$key]['unit'] === 'pages3') return false;
    $a = (int)$current; $b = (int)$wanted;
    return $a > 0 && $b > $a * 4;
}

function sysctlState(): array {
    $s = netlimitStateRead();
    return is_array($s['sysctl'] ?? null) ? $s['sysctl'] : [];
}

function sysctlStateChange(callable $change): array {
    $now = [];
    netlimitStateUpdate(function (array &$s) use ($change, &$now) {
        $now = is_array($s['sysctl'] ?? null) ? $s['sysctl'] : [];
        $change($now);
        $s['sysctl'] = $now;
        return true;
    });
    return $now;
}

function sysctlRequest(string $op, array $extra = []): void {
    sysctlStateChange(function (array &$s) use ($op, $extra) { $s['request'] = ['op' => $op, 'at' => time()] + $extra; });
}

function sysctlServed(array &$s, array $request): void {
    if (($s['request'] ?? null) == $request) unset($s['request']);
}

function sysctlTrialOver(array &$s, string $how): void {
    unset($s['armed']);
    $s['last_error'] = null;
    if ($how === 'not_confirmed') { $s['last_revert_at'] = time(); $s['last_revert_reason'] = $how; }
    else unset($s['last_revert_at'], $s['last_revert_reason']);
}

function sysctlPagesToBytes(int $pages, int $pageSize): int { return $pages * max(1, $pageSize); }

function sysctlHumanBytes($bytes): string {
    $b = (float)$bytes;
    if ($b <= 0) return '0 B';
    $u = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    $i = 0;
    while ($b >= 1024 && $i < count($u) - 1) { $b /= 1024; $i++; }
    if ($b >= 100 || $i === 0) return langNumber($b) . ' ' . $u[$i];
    return rtrim(rtrim(number_format($b, 2, '.', ''), '0'), '.') . ' ' . $u[$i];
}

function sysctlSocketVerdict(array $st): array {
    $rb = (int)($st['socket']['rb'] ?? 0);
    $vals = (array)($st['values'] ?? []);
    $rmemMax = (int)($vals['rmem_max'] ?? 0);
    $rmemDef = (int)($vals['rmem_default'] ?? 0);
    if ($rb <= 0 || $rmemMax <= 0) return ['known' => false];
    if ($rb === $rmemDef && $rb !== 2 * $rmemMax) {
        return [
            'known' => true, 'asks' => false, 'rb' => $rb,
            'text' => __('api.sysctl.verdict_no_ask', ['rb' => sysctlHumanBytes($rb)]),
        ];
    }
    if ($rb >= 2 * $rmemMax) {
        return [
            'known' => true, 'asks' => true, 'rb' => $rb,
            'text' => __('api.sysctl.verdict_clamped', ['rb' => sysctlHumanBytes($rb)]),
        ];
    }
    if ($rmemDef > 0 && $rb < $rmemDef) {
        return [
            'known' => true, 'asks' => false, 'stale' => true, 'rb' => $rb,
            'text' => __('api.sysctl.verdict_stale', ['rb' => sysctlHumanBytes($rb), 'def' => sysctlHumanBytes($rmemDef)]),
        ];
    }

    return ['known' => true, 'asks' => true, 'rb' => $rb,
            'text' => __('api.sysctl.verdict_fine', ['rb' => sysctlHumanBytes($rb)])];
}

function sysctlRpsCommand(int $cpus): string {
    $mask = dechex((1 << max(1, min(32, $cpus))) - 1);
    $lines = [];
    foreach ((@glob('/sys/class/net/*/queues/rx-*/rps_cpus') ?: []) as $f) {
        if (strpos($f, '/lo/') !== false) continue;
        $lines[] = 'echo ' . $mask . ' > ' . $f;
    }
    if (!$lines) $lines[] = 'echo ' . $mask . ' > /sys/class/net/<iface>/queues/rx-0/rps_cpus';
    return implode("
", $lines);
}

function sysctlPacketSpread(): ?array {
    $now = sysctlSoftnetRead();
    if ($now === null) return null;
    $before = sysctlState()['softnet'] ?? null;
    $shares = is_array($before) ? sysctlSpreadFrom((array)($before['cpus'] ?? []), $now, time() - (int)($before['at'] ?? 0)) : null;
    if ($shares === null || $shares['new']) {
        sysctlStateChange(function (array &$s) use ($now, $shares) {
            $s['softnet'] = ['at' => time(), 'cpus' => $now, 'last' => $shares === null ? ($s['softnet']['last'] ?? null) : ['busiest' => $shares['busiest'], 'share' => $shares['share']]];
        });
    }
    $said = $shares !== null && $shares['new'] ? $shares : ($before['last'] ?? null);
    if (!is_array($said)) return null;

    $rpsOn = false;
    $queues = @glob('/sys/class/net/*/queues/rx-*/rps_cpus') ?: [];
    foreach ($queues as $f) {
        $mask = trim((string)@file_get_contents($f));
        if ($mask !== '' && preg_replace('/[0,\s]/', '', $mask) !== '') { $rpsOn = true; break; }
    }

    return [
        'cpus'      => count($now),
        'busiest'   => (int)$said['busiest'],
        'share'     => (float)$said['share'],
        'rps_on'    => $rpsOn,
        'queues'    => count($queues),
        'concentrated' => $said['share'] >= 0.9,
    ];
}

function sysctlSoftnetRead(): ?array {
    $raw = (string)@file_get_contents('/proc/net/softnet_stat');
    preg_match_all('/^\s*([0-9a-f]+)\s/mi', $raw, $m);
    return count($m[1]) < 2 ? null : array_map('hexdec', $m[1]);
}

function sysctlSpreadFrom(array $before, array $now, int $seconds): ?array {
    if (count($before) !== count($now) || $seconds < 0 || $seconds > 3600) return null;
    if ($seconds < 5) return ['busiest' => 0, 'share' => 0.0, 'new' => false];
    $done = array_map(static fn(int $a, int $b): int => $b >= $a ? $b - $a : $b - $a + 0x100000000, array_values($before), array_values($now));
    $total = array_sum($done);
    if ($total <= 0) return null;
    return ['busiest' => (int)array_search(max($done), $done, true), 'share' => max($done) / $total, 'new' => true];
}

function sysctlDropsLately(array $st): array {
    $total = (int)($st['socket']['drops'] ?? 0);
    $marks = sysctlState()['drops'] ?? null;
    $opened = ['n' => 0, 'at' => 0];
    if (!is_array($marks) || $total < (int)$marks['newer']['n']) $marks = ['older' => $opened, 'newer' => ['n' => $total, 'at' => time()], 'new' => true];
    elseif (time() - (int)$marks['newer']['at'] >= 86400) $marks = ['older' => $marks['newer'], 'newer' => ['n' => $total, 'at' => time()], 'new' => true];
    if (!empty($marks['new'])) {
        unset($marks['new']);
        sysctlStateChange(function (array &$s) use ($marks) { $s['drops'] = $marks; });
    }
    return ['n' => $total - (int)$marks['older']['n'], 'since' => (int)$marks['older']['at']];
}

function sysctlAdvice(array $st, array $cfg): array {
    $out = [];
    $vals = (array)($st['values'] ?? []);
    $pageSize = max(1, (int)($st['page_size'] ?? 4096));
    $memKb = (int)($st['mem_total_kb'] ?? 0);
    $cpus = max(1, (int)($st['cpus'] ?? 1));

    if (empty($st['netns_shared'])) {
        $out[] = ['level' => 'bad', 'text' => __('api.sysctl.adv_netns')];
    }

    $verdict = sysctlSocketVerdict($st);
    if (!empty($verdict['known'])) {
        $out[] = ['level' => empty($verdict['asks']) ? 'warn' : 'info', 'text' => $verdict['text']];
    }

    $lost = sysctlDropsLately($st);
    if ($lost['n'] > 0) {
        $out[] = ['level' => 'warn', 'text' => $lost['since'] > 0
            ? __('api.sysctl.adv_socket_drops_since', ['n' => langNumber($lost['n']), 'since' => timeWithZone($lost['since'], $GLOBALS['cfg'] ?? [])])
            : __('api.sysctl.adv_socket_drops', ['n' => langNumber($lost['n'])])];
    }
    $send = sysctlSendSide($st);
    if ($send['waiting'] > 0) $out[] = ['level' => 'warn', 'text' => __('api.sysctl.adv_waiting_to_send', ['n' => $send['waiting'], 'tb' => sysctlHumanBytes($send['tb'])])];
    if ($send['stale']) $out[] = ['level' => 'warn', 'text' => __('api.sysctl.adv_send_stale', ['tb' => sysctlHumanBytes($send['tb']), 'def' => sysctlHumanBytes((int)$vals['wmem_default'])])];

    $softDrop = $st['softnet_dropped'] ?? null;
    if ($softDrop === null) {
        $out[] = ['level' => 'info', 'text' => __('api.sysctl.adv_softnet_unread')];
    } elseif ((int)$softDrop === 0) {
        $out[] = ['level' => 'info', 'text' => __('api.sysctl.adv_softnet_zero', ['cpus' => $cpus])];
    } else {
        $out[] = ['level' => 'warn', 'text' => __('api.sysctl.adv_softnet_over', ['n' => langNumber((int)$softDrop), 'cpus' => $cpus])];
    }

    $spread = sysctlPacketSpread();
    if ($spread !== null && $spread['concentrated']) {
        $pct = round($spread['share'] * 100);
        $out[] = ['level' => 'warn', 'text' => __('api.sysctl.adv_one_core', [
                'busiest' => $spread['busiest'], 'pct' => $pct, 'cpus' => $spread['cpus'],
                'rps'  => $spread['rps_on'] ? __('api.sysctl.adv_rps_on') : __('api.sysctl.adv_rps_off'),
                'hint' => $spread['rps_on'] ? '' : __('api.sysctl.adv_rps_hint')]),
            'command' => $spread['rps_on'] ? null : sysctlRpsCommand($spread['cpus'])];
    } elseif ($spread !== null && !$spread['concentrated']) {
        $out[] = ['level' => 'info', 'text' => __('api.sysctl.adv_spread_ok', ['cpus' => $spread['cpus'], 'pct' => round($spread['share'] * 100)])];
    }

    $used = (int)($st['udp_pages_used'] ?? 0);
    $mem = preg_split('/\s+/', trim((string)($vals['udp_mem'] ?? '')));
    if (count($mem) === 3 && ctype_digit($mem[1])) {
        $pressure = (int)$mem[1];
        if ($pressure > 0 && $used < (int)($pressure / 10)) {
            $out[] = ['level' => 'info', 'text' => __('api.sysctl.adv_udp_mem_fine', [
                'used' => langNumber($used), 'used_bytes' => sysctlHumanBytes(sysctlPagesToBytes($used, $pageSize)),
                'pressure' => langNumber($pressure), 'pressure_bytes' => sysctlHumanBytes(sysctlPagesToBytes($pressure, $pageSize))])];
        } elseif ($pressure > 0) {
            $out[] = ['level' => 'warn', 'text' => __('api.sysctl.adv_udp_mem_near', ['used' => langNumber($used), 'pressure' => langNumber($pressure)])];
        }
    }

    if (!empty($st['conflicts'])) {
        $out[] = ['level' => 'warn', 'text' => __('api.sysctl.adv_conflicts', ['files' => implode(', ', array_map('strval', (array)$st['conflicts']))])];
    }

    if (empty($st['systemd_run'])) {
        $out[] = ['level' => 'warn', 'text' => __('api.sysctl.adv_no_systemd_run')];
    }

    if ($memKb > 0) {
        $out[] = ['level' => 'info', 'text' => __('api.sysctl.adv_machine', ['ram' => sysctlHumanBytes($memKb * 1024), 'cpus' => $cpus, 'page' => langNumber($pageSize)])];
    }

    if (netlimitAutoEnabled($cfg)) {
        $out[] = ['level' => 'bad', 'text' => __('api.sysctl.adv_auto_limiter')];
    }

    return $out;
}

function sysctlSendSide(array $st): array {
    $tb = (int)($st['socket']['tb'] ?? 0);
    $default = (int)($st['values']['wmem_default'] ?? 0);
    return ['tb' => $tb, 'waiting' => (int)($st['socket']['waiting'] ?? 0), 'stale' => $tb > 0 && $tb < $default];
}

function sysctlSuggest(array $st): array {
    $out = [];
    $vals = (array)($st['values'] ?? []);
    $verdict = sysctlSocketVerdict($st);
    $send = sysctlSendSide($st);
    if (sysctlDropsLately($st)['n'] <= 0 && $send['waiting'] <= 0) return $out;

    $memKb = (int)($st['mem_total_kb'] ?? 0);
    $most = $memKb > 0 ? intdiv($memKb * 1024, 32) : 8 * 1048576;
    $behind = $send['tb'] > 0 && ($send['stale'] || $send['waiting'] > 0 || $send['tb'] < (int)($st['socket']['rb'] ?? 0));
    $more = static function (string $key, int $usual) use ($vals, $most, $behind): ?string {
        $now = (int)($vals[$key] ?? 0);
        $want = min($most, $now >= $usual && !($behind && $key[0] === 'r') ? $now * 2 : $usual);
        return $want > $now ? (string)$want : null;
    };
    $put = static function (string $key, ?string $value, string $why) use (&$out): void { if ($value !== null) $out[$key] = ['value' => $value, 'why' => __($why)]; };
    $usual = 8 * 1048576;
    if ($behind && !$send['stale']) {
        $put('wmem_max', $more('wmem_max', $usual), 'api.sysctl.why_wmem_max');
        $put('wmem_default', $more('wmem_default', $usual), 'api.sysctl.why_wmem_default');
    }
    if (sysctlDropsLately($st)['n'] > 0 && empty($verdict['stale'])) {
        $put('rmem_max', $more('rmem_max', $usual), 'api.sysctl.why_rmem_max');
        if (!empty($verdict['known']) && empty($verdict['asks'])) $put('rmem_default', $more('rmem_default', $usual), 'api.sysctl.why_rmem_default');
        $put('udp_rmem_min', (int)($vals['udp_rmem_min'] ?? 0) < 16384 ? '16384' : null, 'api.sysctl.why_udp_rmem_min');
    }
    return $out;
}

function sysctlTick(array $cfg): array {
    $out = ['did' => null, 'ok' => null, 'error' => null, 'reverted' => false];
    if (PHP_SAPI !== 'cli') return $out;
    $s = sysctlState();
    $req = is_array($s['request'] ?? null) ? $s['request'] : null;
    $armed = is_array($s['armed'] ?? null) ? $s['armed'] : null;
    $op = (string)($req['op'] ?? '');
    if (sysctlCommand($cfg) === '') return $out;

    if ($op === 'revert' || $op === 'cancel') {
        $r = sysctlRun($cfg, [$op]);
        sysctlStateChange(function (array &$s) use ($r, $req, $op) {
            if (!$r['ok']) { $s['last_error'] = $r['error']; return; }
            sysctlServed($s, $req);
            sysctlTrialOver($s, $op);
        });
        return ['did' => $op, 'ok' => $r['ok'], 'error' => $r['error'], 'reverted' => (bool)$r['ok']];
    }

    if ($op === 'arm') {
        $r = sysctlRun($cfg, array_merge(['arm', (string)($req['seconds'] ?? SYSCTL_CONFIRM_MIN), (string)($req['nonce'] ?? '')], (array)($req['pairs'] ?? [])));
        sysctlStateChange(function (array &$s) use ($r, $req) {
            sysctlServed($s, $req);
            if (!$r['ok']) { $s['last_error'] = $r['error']; return; }
            sysctlTrialOver($s, 'armed');
            $s['armed'] = [
                'nonce'    => (string)($req['nonce'] ?? ''),
                'deadline' => (int)($r['json']['deadline'] ?? (time() + SYSCTL_CONFIRM_MIN)),
                'watchdog' => (string)($r['json']['watchdog'] ?? 'none'),
                'keys'     => (array)($r['json']['keys'] ?? []),
                'all_landed' => !empty($r['json']['all_landed']),
            ];
        });
        return ['did' => 'arm', 'ok' => $r['ok'], 'error' => $r['error'], 'reverted' => false];
    }

    if ($op === 'confirm') {
        $r = sysctlRun($cfg, ['confirm', (string)($req['nonce'] ?? '')]);
        $done = $r['ok'] && empty($r['json']['deferred']);
        sysctlStateChange(function (array &$s) use ($r, $req, $done) {
            if ($r['ok'] && !$done) return;
            sysctlServed($s, $req);
            if ($done) sysctlTrialOver($s, 'kept');
            else $s['last_error'] = $r['error'];
        });
        return ['did' => 'confirm', 'ok' => $r['ok'], 'error' => $r['error'], 'reverted' => false];
    }

    if ($armed && time() > (int)($armed['deadline'] ?? 0)) {
        $r = sysctlRun($cfg, ['revert', '--watchdog']);
        sysctlStateChange(function (array &$s) use ($r, $armed) {
            if (!$r['ok']) { $s['last_error'] = $r['error']; return; }
            if (($s['armed']['nonce'] ?? '') === ($armed['nonce'] ?? '')) sysctlTrialOver($s, 'not_confirmed');
        });
        return ['did' => 'watchdog', 'ok' => $r['ok'], 'error' => $r['error'], 'reverted' => (bool)$r['ok']];
    }

    return $out;
}
