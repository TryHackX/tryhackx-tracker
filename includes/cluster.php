<?php
require_once __DIR__ . '/roothelper.php';
function otClusterValidName(string $n): bool {
    return $n !== 'primary' && (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,15}\z/', $n);
}
function otClusterCommand(array $cfg): string { return trim((string)($cfg['ot_cluster_cmd'] ?? '')); }
function otClusterEnabled(array $cfg): bool {
    return (($cfg['ot_cluster_enabled'] ?? '0') === '1') && otClusterCommand($cfg) !== '';
}
function otClusterPortBase(array $cfg): int {
    $v = (int)($cfg['ot_cluster_port_base'] ?? 0);
    return ($v >= 1024 && $v <= 65500) ? $v : 0;
}

function otClusterRun(array $cfg, array $args): array {
    return rootHelperRun(otClusterCommand($cfg), $args, __('api.cluster.no_helper'));
}

function otClusterState(): array {
    $s = netlimitStateRead();
    return is_array($s['cluster'] ?? null) ? $s['cluster'] : [];
}
function otClusterStateSet(array $parts): void {
    netlimitStateUpdate(function (array &$s) use ($parts) {
        foreach ($parts as $k => $v) $s['cluster'][$k] = $v;
        return true;
    });
}
function otClusterWaiting(): array { return array_values((array)(otClusterState()['pending'] ?? [])); }
function otClusterQueue(array $change): void {
    netlimitStateUpdate(function (array &$s) use ($change) {
        $waiting = array_filter((array)($s['cluster']['pending'] ?? []), fn($w) => ($w['name'] ?? '') !== $change['name']);
        $s['cluster']['pending'] = array_values(array_slice([...$waiting, $change + ['at' => time()]], -8));
        $s['cluster']['last_change'] = null;
        return true;
    });
}

function otClusterRoster(array $cfg, bool $fresh = false): array {
    $cached = otClusterState()['roster'] ?? null;
    if (!is_array($cached)) $cached = ['instances' => [], 'count' => 0, 'at' => 0];
    if (!otClusterEnabled($cfg)) return ['instances' => [], 'count' => 0, 'at' => (int)($cached['at'] ?? 0), 'cached' => true, 'off' => true];
    if (!$fresh) return $cached + ['cached' => true];

    $r = otClusterRun($cfg, ['status']);
    if (!$r['ok'] || !is_array($r['json'])) {
        return $cached + ['cached' => true, 'error' => $r['error'] ?? __('api.helper.no_answer')];
    }
    $roster = [
        'instances' => array_values((array)($r['json']['instances'] ?? [])),
        'count'     => (int)($r['json']['count'] ?? 0),
        'primary'   => (array)($r['json']['primary'] ?? []),
        'template_present' => !empty($r['json']['template_present']),
        'at'        => time(),
    ];
    otClusterStateSet(['roster' => $roster]);
    return $roster + ['cached' => false];
}

function otClusterProposePorts(array $cfg, array $roster): array {
    $base = otClusterPortBase($cfg);
    $primaryUdp = (int)($roster['primary']['udp_port'] ?? 0);
    $primaryTcp = (int)($roster['primary']['tcp_port'] ?? 0);
    if ($base <= 0) $base = $primaryUdp > 0 ? $primaryUdp + 1 : 0;
    if ($base <= 0) return ['udp' => 0, 'tcp' => 0, 'why' => __('api.cluster.port_unread')];

    $taken = [];
    if ($primaryUdp) $taken[$primaryUdp] = true;
    if ($primaryTcp) $taken[$primaryTcp] = true;
    foreach ((array)($roster['instances'] ?? []) as $i) {
        if (!empty($i['udp_port'])) $taken[(int)$i['udp_port']] = true;
        if (!empty($i['tcp_port'])) $taken[(int)$i['tcp_port']] = true;
    }
    foreach (otClusterWaiting() as $w) if (($w['op'] ?? '') === 'create') $taken[(int)$w['udp']] = $taken[(int)$w['tcp']] = true;
    for ($p = $base; $p < $base + 16 && $p <= 65534; $p++) {
        if (isset($taken[$p])) continue;
        return ['udp' => $p, 'tcp' => $p, 'why' => __('api.cluster.port_next')];
    }
    return ['udp' => 0, 'tcp' => 0, 'why' => __('api.cluster.port_none')];
}

function otClusterAnnounceUrls(array $cfg): array {
    $urls = [];
    foreach (['announce_url', 'announce_url_https'] as $k) {
        $u = trim((string)($cfg[$k] ?? ''));
        if ($u !== '') $urls[] = $u;
    }
    if (!otClusterEnabled($cfg)) return $urls;
    $roster = otClusterRoster($cfg);
    $main = (array)($roster['primary'] ?? []);
    $extra = [];
    foreach ((array)($roster['instances'] ?? []) as $i) {
        if (($i['state'] ?? '') !== 'active') continue;
        foreach ($urls as $u) {
            $kind = ['udp' => 'udp_port', 'http' => 'tcp_port'][strtolower((string)strstr($u, '://', true))] ?? null;
            $from = $kind === null ? 0 : (int)($main[$kind] ?? 0);
            $to = $kind === null ? 0 : (int)($i[$kind] ?? 0);
            if ($from <= 0 || $to <= 0 || $to === $from) continue;
            $swapped = preg_replace('#:' . $from . '(/|$)#', ':' . $to . '$1', $u, 1, $n);
            if ($n === 1 && $swapped !== null && !in_array($swapped, $extra, true)) $extra[] = $swapped;
        }
    }
    return array_merge($urls, $extra);
}

function otClusterWork(array $cfg): array {
    $done = [];
    foreach (otClusterWaiting() as $w) {
        $name = (string)($w['name'] ?? '');
        if (($w['op'] ?? '') === 'create' && netlimitAutoEnabled($cfg)) {
            $r = ['ok' => false, 'json' => null, 'error' => __('api.cluster.auto_limiter_on')];
        } else {
            $r = otClusterRun($cfg, $w['op'] === 'create'
                ? ['create', $name, (string)$w['udp'], (string)$w['tcp'], (string)($w['affinity'] ?? ''), (string)($w['workers'] ?? 0)] : ['remove', $name]);
        }
        if ($r['ok'] && !empty($r['json']['deferred'])) continue;
        $result = ['op' => $w['op'], 'name' => $name, 'ok' => $r['ok'], 'error' => $r['ok'] ? null : (string)$r['error'], 'at' => time()];
        $done[] = $result;
        netlimitStateUpdate(function (array &$s) use ($w, $result) {
            $s['cluster']['pending'] = array_values(array_filter((array)($s['cluster']['pending'] ?? []), fn($x) => $x !== $w));
            $s['cluster']['last_change'] = $result;
            return true;
        });
    }
    return $done;
}

function otClusterTick(array $cfg): array {
    $out = ['did' => null, 'reloaded' => 0, 'failed' => 0, 'error' => null];
    if (PHP_SAPI !== 'cli' || !otClusterEnabled($cfg)) return $out;
    foreach (otClusterWork($cfg) as $w) {
        $out['did'] = $w['op'];
        if (!$w['ok']) $out['error'] = $w['op'] . ' ' . $w['name'] . ': ' . $w['error'];
    }

    $roster = otClusterRoster($cfg, true);
    if (empty($roster['instances'])) return $out;
    $newest = 0;
    foreach ([whitelistPath($cfg), normalizeListPath((string)($cfg['blacklist_path'] ?? ''))] as $p) {
        if ($p === '' || !is_file($p)) continue;
        $newest = max($newest, (int)@filemtime($p));
    }
    if ($newest <= 0 || $newest <= (int)(otClusterState()['last_reload_at'] ?? 0)) return $out;

    $r = otClusterRun($cfg, ['reload', '--all']);
    $results = (array)($r['json']['reloaded'] ?? []);
    $failed = (int)($r['json']['failed'] ?? 0);
    $units = [];
    foreach ($results as $x) $units[(string)($x['name'] ?? '?')] = ['ok' => !empty($x['ok']), 'state' => (string)($x['state'] ?? '?'), 'at' => time()];
    otClusterStateSet($r['ok'] || $results
        ? ['last_reload_at' => $newest, 'last_reload_units' => $units, 'last_reload_failed' => $failed]
        : ['last_reload_error' => (string)($r['error'] ?? 'the reload helper did not run'), 'last_reload_error_at' => time()]);
    return ['did' => $out['did'] ?? 'reload', 'reloaded' => count($results) - $failed, 'failed' => $failed, 'error' => $r['ok'] ? $out['error'] : $r['error']];
}

function otClusterWarnings(array $cfg): array {
    if (!otClusterEnabled($cfg)) return [];
    $out = [];
    $state = otClusterState();
    $roster = otClusterRoster($cfg);
    $mode = ($cfg['tracker_mode'] ?? '') === 'whitelist' ? 'white' : 'black';
    foreach ((array)($roster['instances'] ?? []) as $i) {
        $n = (string)($i['name'] ?? '?');
        if (($i['state'] ?? '') !== 'active') {
            $out[] = ['level' => 'danger', 'text' => __('api.cluster.warn_not_running', ['name' => $n, 'state' => $i['state'] ?? 'unknown'])];
            continue;
        }
        $rb = (string)($i['running_build'] ?? '');
        $cm = (string)($i['conf_mode'] ?? '');
        if ($rb !== '' && $cm !== '' && $rb !== 'unknown' && $cm !== 'unknown' && $rb !== $cm) {
            $out[] = ['level' => 'danger', 'text' => __('api.cluster.warn_build_drift', ['name' => $n, 'build' => $rb, 'mode' => $cm])];
        } elseif (in_array($cm, ['white', 'black'], true) && $cm !== $mode) {
            $out[] = ['level' => 'danger', 'text' => __('api.cluster.warn_other_mode', ['name' => $n, 'mode' => __('api.cluster.mode_' . $cm)])];
        }
    }
    foreach ((array)($state['last_reload_units'] ?? []) as $n => $u) {
        if (empty($u['ok'])) {
            $out[] = ['level' => 'warning', 'text' => __('api.cluster.warn_reload_failed', ['name' => $n, 'state' => $u['state'] ?? '?'])];
        }
    }
    return $out;
}
