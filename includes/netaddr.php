<?php

function unmapIpv4(string $ip): string {
    $ip = trim($ip);
    if (str_contains($ip, ':') && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $v4 = @inet_ntop(substr($bin, 12));
            if ($v4 !== false) return $v4;
        }
    }
    return $ip;
}

const IP_PARSE_MAX_ENTRIES = 256;
const TRUSTED_PROXY_MIN_BITS4 = 8;
const TRUSTED_PROXY_MIN_BITS6 = 16;

function ipCidrPack(string $entry): ?array {
    $entry = trim($entry);
    if ($entry === '') return null;
    $addr = $entry;
    $bits = null;
    if (str_contains($entry, '/')) {
        [$addr, $b] = explode('/', $entry, 2);
        $addr = trim($addr);
        $b = trim($b);
        if ($b === '' || !ctype_digit($b)) return null;
        $bits = (int)$b;
    } else {
        $addr = unmapIpv4($addr);
    }
    $bin = @inet_pton($addr);
    if ($bin === false) return null;
    $max = strlen($bin) * 8;
    if ($bits === null) $bits = $max;
    if ($bits < 0 || $bits > $max) return null;
    return [$bin, $bits];
}

function ipCidrValid(string $entry): bool {
    return ipCidrPack($entry) !== null;
}

function ipMatchesCidr(string $ip, string $entry): bool {
    $net = ipCidrPack($entry);
    if ($net === null) return false;
    $bin = @inet_pton(unmapIpv4(trim($ip)));
    if ($bin === false) return false;
    [$nb, $bits] = $net;
    if (strlen($bin) !== strlen($nb)) return false;
    if ($bits === 0) return true;
    $whole = intdiv($bits, 8);
    $rest  = $bits % 8;
    if ($whole > 0 && strncmp($bin, $nb, $whole) !== 0) return false;
    if ($rest === 0) return true;
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($bin[$whole]) & $mask) === (ord($nb[$whole]) & $mask);
}

function ipInCidrList(string $ip, array $entries): bool {
    foreach ($entries as $entry) {
        if (ipMatchesCidr($ip, (string)$entry)) return true;
    }
    return false;
}

function ipParseList(string $raw, int $max = IP_PARSE_MAX_ENTRIES): array {
    $out = [];
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $entry) {
        $entry = trim($entry);
        if ($entry === '') continue;
        if (!in_array($entry, $out, true)) $out[] = $entry;
        if (count($out) >= $max) break;
    }
    return $out;
}

function trustedProxyEntryOk(string $entry): bool {
    $p = ipCidrPack($entry);
    if ($p === null) return false;
    return $p[1] >= (strlen($p[0]) === 4 ? TRUSTED_PROXY_MIN_BITS4 : TRUSTED_PROXY_MIN_BITS6);
}

function trustedProxyList(array $cfg): array {
    $out = [];
    foreach (ipParseList((string)($cfg['trusted_proxy_ips'] ?? '')) as $entry) {
        if (trustedProxyEntryOk($entry)) $out[] = $entry;
    }
    return $out;
}

function trustedProxyRejected(array $cfg): array {
    $raw = (string)($cfg['trusted_proxy_ips'] ?? '');
    $out = [];
    foreach (ipParseList($raw) as $entry) {
        if (!trustedProxyEntryOk($entry)) $out[] = $entry;
    }
    $all = 0;
    foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $e) { if (trim($e) !== '') $all++; }
    if ($all > IP_PARSE_MAX_ENTRIES) {
        $out[] = '… +' . ($all - IP_PARSE_MAX_ENTRIES) . ' (over the ' . IP_PARSE_MAX_ENTRIES . '-entry limit)';
    }
    return $out;
}

function getClientIp(?array $cfg = null): string {
    $remote = unmapIpv4($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $cfg = $cfg ?? ($GLOBALS['cfg'] ?? null);
    if (!is_array($cfg)) return $remote;

    $trusted = trustedProxyList($cfg);
    $header  = trim($cfg['client_ip_header'] ?? '');
    if (empty($trusted) || $header === '' || !ipInCidrList($remote, $trusted)) {
        return $remote;
    }

    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
    $value = $_SERVER[$serverKey] ?? '';
    if ($value === '') return $remote;

    $hops = array_reverse(array_map('trim', explode(',', $value)));
    foreach ($hops as $hop) {
        if ($hop === '' || !filter_var($hop, FILTER_VALIDATE_IP)) return $remote;
        $hop = unmapIpv4($hop);
        if (ipInCidrList($hop, $trusted)) continue;
        return $hop;
    }
    return $remote;
}

function ipBucket(string $ip): string {
    $ip = unmapIpv4($ip);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $bin = @inet_pton($ip);
        if ($bin !== false && strlen($bin) === 16) {
            $prefix = substr($bin, 0, 8) . str_repeat("\0", 8);
            $txt = @inet_ntop($prefix);
            if ($txt !== false) return $txt . '/64';
        }
    }
    return $ip;
}

function ipBucketSql(string $column, string $ip): array {
    $ip = unmapIpv4($ip);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return ['sql' => "LEFT(INET6_ATON($column), 8) = LEFT(INET6_ATON(?), 8)", 'arg' => $ip];
    }
    return ['sql' => "$column = ?", 'arg' => $ip];
}
