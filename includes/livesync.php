<?php
require_once __DIR__ . '/roothelper.php';
const LIVESYNC_GROUP = '239.192.23.5';

function livesyncEnabled(array $cfg): bool {
    return (($cfg['livesync_enabled'] ?? '0') === '1') && livesyncCommand($cfg) !== '';
}
function livesyncCommand(array $cfg): string { return trim((string)($cfg['livesync_cmd'] ?? '')); }

function livesyncBindIp(array $cfg): string { return trim((string)($cfg['livesync_bind_ip'] ?? '')); }
function livesyncPeerIp(array $cfg): string { return trim((string)($cfg['livesync_peer_ip'] ?? '')); }
function livesyncGroup(array $cfg): string { return trim((string)($cfg['livesync_group'] ?? '')) ?: LIVESYNC_GROUP; }
function livesyncPort(array $cfg): int {
    $p = (int)($cfg['livesync_port'] ?? 9696);
    return ($p >= 1024 && $p <= 65535) ? $p : 9696;
}
function livesyncArgs(array $cfg): array {
    return [livesyncBindIp($cfg), (string)livesyncPort($cfg), livesyncPeerIp($cfg), livesyncGroup($cfg)];
}

function livesyncPrivateV4(string $ip): bool {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return false;
    [$a, $b] = array_map('intval', explode('.', $ip));
    return $a === 10 || ($a === 172 && $b >= 16 && $b <= 31) || ($a === 192 && $b === 168) || ($a === 100 && $b >= 64 && $b <= 127);
}
function livesyncMulticast(string $ip): bool {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return false;
    $first = (int)$ip;
    return $first >= 224 && $first <= 239 && !str_starts_with($ip, '224.0.0.');
}

function livesyncValidate(array $cfg): array {
    $out = [];
    [$bind, , $peer, $group] = livesyncArgs($cfg);
    foreach (['bind' => $bind, 'peer' => $peer] as $which => $ip) {
        if ($ip === '') $out[] = __('api.livesync.err_' . $which . '_empty');
        elseif (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $out[] = __('api.livesync.err_' . $which);
        elseif (!livesyncPrivateV4($ip)) $out[] = __('api.livesync.err_' . $which . '_public', ['detail' => $ip]);
    }
    if ($bind !== '' && $bind === $peer) $out[] = __('api.livesync.err_same');
    if (livesyncPort($cfg) === 6969) $out[] = __('api.livesync.err_port_own');
    if (!livesyncMulticast($group)) $out[] = __('api.livesync.err_group');
    return $out;
}

function livesyncRun(array $cfg, array $args): array {
    $r = rootHelperRun(livesyncCommand($cfg), $args, __('api.livesync.no_helper'));
    if ($r['json'] !== null && !$r['ok']) $r['error'] = livesyncRefusal($r['json']);
    return $r;
}

function livesyncRefusal(array $json): string {
    $key = 'api.livesync.err_' . preg_replace('/[^a-z_]/', '', (string)($json['code'] ?? ''));
    $said = __($key, ['detail' => (string)($json['detail'] ?? '')]);
    return $said !== $key ? $said : (string)($json['error'] ?? __('api.livesync.helper_refused'));
}

function livesyncState(): array {
    $s = netlimitStateRead();
    return is_array($s['livesync'] ?? null) ? $s['livesync'] : [];
}
function livesyncStateSet(array $sub): void {
    netlimitStateUpdate(function (array &$s) use ($sub) { $s['livesync'] = $sub; return true; });
}

function livesyncStatus(array $cfg, bool $fresh = false): array {
    $state = livesyncState();
    $cached = is_array($state['status'] ?? null) ? $state['status'] : [];
    if (!livesyncEnabled($cfg)) return ['armed' => false, 'off' => true, 'cached' => true, 'at' => (int)($cached['at'] ?? 0)];
    if (!$fresh) return $cached + ['cached' => true];

    $r = livesyncRun($cfg, ['status']);
    if (!$r['ok']) return $cached + ['cached' => true, 'error' => $r['error'] ?? __('api.helper.no_answer')];
    $state['status'] = $r['json'] + ['at' => time()];
    livesyncStateSet($state);
    return $state['status'] + ['cached' => false];
}

function livesyncWarnings(array $cfg): array {
    if (!livesyncEnabled($cfg)) return [];
    $s = livesyncStatus($cfg);
    $out = [];
    if (empty($s['armed'])) return $out;
    if (empty($s['listening'])) $out[] = __('api.livesync.warn_silent', ['port' => (string)($s['port'] ?? '')]);
    if (($s['iface_is_tunnel'] ?? true) === false) $out[] = __('api.livesync.warn_no_tunnel');
    if (livesyncDiffers($cfg, $s)) $out[] = __('api.livesync.warn_changed');
    return $out;
}
function livesyncDiffers(array $cfg, array $status): bool {
    return !empty($status['armed']) && livesyncArgs($cfg) !== array_map(fn($k) => (string)($status[$k] ?? ''), ['bind_ip', 'port', 'peer', 'group']);
}

function livesyncTick(array $cfg): array {
    $out = ['did' => 'nothing', 'armed' => false, 'error' => null];
    if (PHP_SAPI !== 'cli' || !livesyncEnabled($cfg)) return $out;
    $s = livesyncStatus($cfg, true);
    return ['did' => 'refreshed', 'armed' => !empty($s['armed']), 'error' => $s['error'] ?? null];
}

function livesyncSetupHints(array $cfg): array {
    $bind = livesyncBindIp($cfg) ?: '10.9.0.1';
    $peer = livesyncPeerIp($cfg) ?: '10.9.0.2';
    $group = livesyncGroup($cfg);
    return [
        'sudo apt install wireguard',
        '( umask 077; wg genkey | sudo tee /etc/wireguard/tracker.key | wg pubkey )   # ' . __('api.livesync.hint_key'),
        'sudo nano /etc/wireguard/wg-tracker.conf',
        "[Interface]\nAddress = $bind/24\nListenPort = 51820\nPostUp = wg set %i private-key /etc/wireguard/tracker.key\n\n"
            . "[Peer]\nPublicKey = …\nEndpoint = …:51820\nAllowedIPs = $peer/32, $group/32\nPersistentKeepalive = 25",
        'sudo systemctl enable --now wg-quick@wg-tracker && ping -c1 ' . $peer,
        'make FEATURES="… -DWANT_SYNC_LIVE" opentracker && ./opentracker -v   # ' . __('api.livesync.hint_build'),
    ];
}
