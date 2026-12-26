<?php

function cleanTorrentName(?string $name): ?string {
    if ($name === null) return null;
    $name = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $name) ?? '';
    $name = trim(preg_replace('/\s+/u', ' ', withoutHiddenMarks($name)) ?? '');
    if ($name === '') return null;
    if (!mb_check_encoding($name, 'UTF-8')) $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
    return mb_substr($name, 0, 255);
}

function parseMagnetOrHash(string $token): array {
    $token = trim($token);
    $out = ['input' => mb_substr($token, 0, 2048), 'hash' => null, 'name' => null, 'magnet' => null, 'error' => null];
    if ($token === '') { $out['error'] = 'empty'; return $out; }
    if (preg_match('/^magnet:\?/i', $token)) {
        $token = str_ireplace('&amp;', '&', $token);
        if (!preg_match('/[?&]xt=urn:btih:([a-fA-F0-9]{40}|[a-zA-Z2-7]{32})(?![a-zA-Z0-9])/i', $token, $m)) {
            $out['error'] = __('api.wl.magnet_no_btih');
            return $out;
        }
        $raw = $m[1];
        $hash = strlen($raw) === 40 ? strtolower($raw) : (base32ToHex(strtoupper($raw)) ?? null);
        if (!$hash || !isValidInfoHash($hash)) { $out['error'] = __('api.wl.invalid_base32'); return $out; }
        $out['hash'] = strtolower($hash);
        if (preg_match('/[?&]dn=([^&]+)/i', $token, $dn)) $out['name'] = cleanTorrentName(rawurldecode(str_replace('+', ' ', $dn[1])));
        $out['magnet'] = mb_substr($token, 0, 2048);
        return $out;
    }
    if (preg_match('/^(?:urn:btih:)?([a-fA-F0-9]{40})$/i', $token, $m)) { $out['hash'] = strtolower($m[1]); return $out; }
    if (preg_match('/^(?:urn:btih:)?([a-zA-Z2-7]{32})$/i', $token, $m)) {
        $hash = base32ToHex(strtoupper($m[1]));
        if ($hash && isValidInfoHash($hash)) { $out['hash'] = strtolower($hash); return $out; }
        $out['error'] = __('api.wl.invalid_base32'); return $out;
    }
    $out['error'] = __('api.wl.not_magnet_or_hash');
    return $out;
}

function splitHashInput(string $text): array {
    $out = [];
    foreach (preg_split('/[\r\n]+/', str_replace("\xEF\xBB\xBF", '', $text)) as $line) {
        foreach (preg_split('/(?=magnet:\?)/i', $line, -1, PREG_SPLIT_NO_EMPTY) as $piece) {
            if (stripos($piece, 'magnet:?') === 0) {
                $piece = rtrim($piece, " \t,;");
                $after = [];
                while (preg_match('/^[ \t,;][0-9a-f]{40}$/iD', substr($piece, -41))) {
                    $after[] = substr($piece, -40);
                    $piece = rtrim(substr($piece, 0, -41), " \t,;");
                }
                $out[] = $piece;
                $piece = implode(' ', array_reverse($after));
            }
            foreach (preg_split('/[\s,;]+/', $piece, -1, PREG_SPLIT_NO_EMPTY) as $token) $out[] = $token;
        }
    }
    return $out;
}

function parseHashInput(string $text, int $max): array {
    $items = []; $seen = []; $tooMany = false;
    foreach (splitHashInput($text) as $tok) {
        if (count($items) >= $max) { $tooMany = true; break; }
        $p = parseMagnetOrHash($tok);
        if ($p['hash'] !== null) {
            if (isset($seen[$p['hash']])) continue;
            $seen[$p['hash']] = true;
        }
        $items[] = $p;
    }
    return ['items' => $items, 'too_many' => $tooMany];
}

function whitelistTrackerHosts(array $cfg): array {
    $hosts = [];
    foreach (preg_split('/[\s,;]+/', (string)($cfg['whitelist_tracker_hosts'] ?? '')) ?: [] as $h) {
        $h = strtolower(trim($h, " \t\r\n/."));
        if ($h === '') continue;
        if (preg_match('#^[a-z]+://#', $h)) $h = (string)(parse_url($h, PHP_URL_HOST) ?? '');
        elseif (preg_match('/^(.+):\d{1,5}$/', $h, $m) && !preg_match('/^[0-9a-f:]+$/i', $h)) $h = $m[1];
        $h = trim($h, '[]');
        if ($h !== '') $hosts[$h] = true;
    }
    foreach (['announce_url', 'announce_url_https'] as $k) {
        $u = trim((string)($cfg[$k] ?? ''));
        $h = $u !== '' ? strtolower((string)(parse_url($u, PHP_URL_HOST) ?? '')) : '';
        if ($h !== '') $hosts[trim($h, '[]')] = true;
    }
    return array_keys($hosts);
}

function magnetTrackerHosts(string $magnet): array {
    $out = [];
    if (!preg_match_all('/[?&]tr=([^&#]+)/i', $magnet, $mm)) return $out;
    foreach ($mm[1] as $enc) {
        $u = rawurldecode(str_replace('+', '%20', $enc));
        $h = (string)(parse_url(trim($u), PHP_URL_HOST) ?? '');
        if ($h !== '') $out[strtolower(trim($h, '[]'))] = true;
    }
    return array_keys($out);
}

function magnetHasTrackerHost(string $magnet, array $hosts): bool {
    if (!$hosts) return false;
    $set = array_fill_keys(array_map('strtolower', $hosts), true);
    foreach (magnetTrackerHosts($magnet) as $h) if (isset($set[$h])) return true;
    return false;
}

function buildMagnet(string $hash, ?string $name, array $cfg): string {
    $m = 'magnet:?xt=urn:btih:' . strtolower($hash);
    if ($name !== null && $name !== '') $m .= '&dn=' . rawurlencode($name);
    foreach (announceUrls($cfg) as $u) {
        if (preg_match('#^(udp|https?|wss?)://#i', $u)) $m .= '&tr=' . rawurlencode($u);
    }
    return $m;
}

function announceUrls(array $cfg): array {
    return otClusterAnnounceUrls($cfg);
}
