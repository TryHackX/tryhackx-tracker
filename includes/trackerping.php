<?php
const PING_MISSES = 2;
const PING_SECONDS = 2.0;
const PING_NO_ANSWER = 65535;

function trackerPingEnabled(array $cfg): bool { return ($cfg['tracker_ping_enabled'] ?? '1') === '1'; }

function trackerPingParse(string $address): ?array {
    if (!preg_match('/^(\[([0-9a-f:.]+)\]|[a-z0-9.-]+):(\d{1,5})$/i', trim($address), $m) || (int)$m[3] < 1 || (int)$m[3] > 65535) return null;
    return [($m[2] ?? '') !== '' ? $m[2] : $m[1], (int)$m[3]];
}

function trackerPingAddress(array $cfg): array {
    $given = trackerPingParse((string)($cfg['tracker_ping_address'] ?? ''));
    if ($given !== null) return $given;
    $url = trim((string)($cfg['announce_url'] ?? ''));
    return ['127.0.0.1', (int)(preg_match('#^udp://#i', $url) ? parse_url($url, PHP_URL_PORT) : 0) ?: netlimitPort($cfg)];
}

function trackerPing(string $host, int $port, float $seconds = PING_SECONDS): array {
    $begun = hrtime(true);
    $left = static fn(): float => $seconds - (hrtime(true) - $begun) / 1e9;
    $s = @stream_socket_client('udp://' . (str_contains($host, ':') ? "[$host]" : $host) . ':' . $port, $no, $why, $seconds);
    if (!$s) return ['ok' => false, 'ms' => null, 'error' => 'connect'];
    stream_set_blocking($s, false);
    $ask = static function (string $head, string $rest, int $action, int $least) use ($s, $left): string|false|null {
        $id = random_bytes(4);
        while ($left() > 0) {
            if (@fwrite($s, $head . pack('N', $action) . $id . $rest) === false) return false;
            for ($until = $left() - 0.5; $left() > max(0.0, $until);) {
                $r = [$s]; $w = $e = null;
                $wait = max(0.0, min(0.5, $left()));
                if (@stream_select($r, $w, $e, 0, (int)($wait * 1e6)) !== 1) continue;
                $got = @fread($s, 2048);
                if ($got === false || $got === '') return false;
                if (strlen($got) >= $least && substr($got, 0, 8) === pack('N', $action) . $id) return $got;
            }
        }
        return null;
    };
    $door = $ask("\x00\x00\x04\x17\x27\x10\x19\x80", '', 0, 16);
    $said = is_string($door) ? $ask(substr($door, 8, 8), random_bytes(20), 2, 20) : $door;
    fclose($s);
    if (!is_string($said)) return ['ok' => false, 'ms' => null, 'error' => $said === false ? 'closed' : (is_string($door) ? 'scrape' : 'connect')];
    return ['ok' => true, 'ms' => round((hrtime(true) - $begun) / 1e6, 1), 'error' => null];
}

function trackerPingFile(): string { return __DIR__ . '/../config/ping_state.json'; }

function trackerPingState(): array {
    $s = is_file(trackerPingFile()) ? json_decode((string)@file_get_contents(trackerPingFile()), true) : null;
    return (is_array($s) ? $s : []) + ['at' => 0, 'where' => '', 'ok' => null, 'ms' => null, 'error' => null, 'misses' => 0, 'since' => null, 'answered_at' => null, 'told' => false];
}

function trackerPingTick(PDO $db, array $cfg, ?int $now = null): ?array {
    if (!trackerPingEnabled($cfg)) {
        @unlink(trackerPingFile());
        return null;
    }
    $now ??= time();
    [$host, $port] = trackerPingAddress($cfg);
    $r = trackerPing($host, $port);
    $was = trackerPingState();
    if ($was['where'] !== "$host:$port") $was = ['misses' => 0, 'since' => null, 'answered_at' => null, 'told' => false] + $was;
    $s = ['at' => $now, 'where' => "$host:$port", 'ok' => $r['ok'], 'ms' => $r['ms'], 'error' => $r['error'], 'misses' => $r['ok'] ? 0 : $was['misses'] + 1,
          'since' => $r['ok'] ? null : ($was['since'] ?? $now), 'answered_at' => $r['ok'] ? $now : $was['answered_at'], 'told' => $was['told']];
    $down = trackerPingDown($s);
    if ($down !== $s['told']) {
        $site = (string)($cfg['site_name'] ?? 'Tracker');
        $lines = $down ? [__('mail.ping_down', ['where' => $s['where'], 'since' => timeWithZone($s['since'], $cfg)]), __('api.ping.error_' . $r['error']), __('mail.ping_down_what')]
                       : [__('mail.ping_back', ['time' => formatUptime(max(60, $now - (int)$was['since']))])];
        if (ownerMail($db, $cfg, __($down ? 'mail.ping_down_subject' : 'mail.ping_back_subject', ['site' => $site]), $lines, '?action=admin-traffic', __('mail.limit_open')) || digestAddress($cfg) === '') $s['told'] = $down;
    }
    $tmp = trackerPingFile() . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, json_encode($s)) !== false) @rename($tmp, trackerPingFile());
    return $s;
}

function trackerPingDown(array $state): bool { return $state['misses'] >= PING_MISSES && $state['answered_at'] !== null; }

function trackerPingProblem(array $cfg, ?int $now = null): ?string {
    if (!trackerPingEnabled($cfg)) return null;
    $s = trackerPingState();
    if (($now ?? time()) - (int)$s['at'] > 300 || !trackerPingDown($s)) return null;
    return __('api.ping.down', ['since' => timeWithZone((int)$s['since'], $cfg), 'n' => $s['misses']]);
}

function trackerPingSample(array $cfg, int $now): ?int {
    $s = trackerPingState();
    if (!trackerPingEnabled($cfg) || $s['ok'] === null || abs($now - (int)$s['at']) > 90) return null;
    return $s['ok'] ? (int)min(PING_NO_ANSWER - 1, round($s['ms'] * 10)) : PING_NO_ANSWER;
}
