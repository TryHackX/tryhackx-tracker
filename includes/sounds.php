<?php
const SOUNDS_MAX_BYTES = 512 * 1024;
const SOUNDS_MIN_BYTES = 256;
const SOUNDS_MAX_CUSTOM = 40;
const SOUNDS_MAX_MS = 15000;
const SOUNDS_PREROLL_MAX_MS = 3000;
const SOUNDS_NAME_MAX = 60;
const SOUNDS_NAME_MIN = 2;

function soundsEnabled(array $cfg): bool
{
    return usersEnabled($cfg) && (($cfg['sounds_enabled'] ?? '1') === '1');
}

function soundEventKinds(?array $cfg = null): array
{
    $kinds = ['notification', 'message_friend', 'message'];
    $cfg = $cfg ?? (is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : null);
    if ($cfg !== null && shoutEnabled($cfg)) {
        $kinds[] = 'shout_friend';
        $kinds[] = 'shout';
        $kinds[] = 'mention';
    }
    if ($cfg !== null && commentsEnabled($cfg)) {
        $kinds[] = 'comment';
        $kinds[] = 'comment_mention';
        $kinds[] = 'comment_reply';
    }
    return $kinds;
}

function soundBuiltinDir(): string
{
    return dirname(__DIR__) . '/assets/sounds';
}

function soundPrettyName(string $base): string
{
    $s = preg_replace('/[-_]+/', ' ', $base);
    return ucfirst(trim((string)$s));
}

function soundBuiltins(string $baseUrl = ''): array
{
    static $names = null;
    if ($names === null) {
        $names = [];
        $dir = soundBuiltinDir();
        $files = is_dir($dir) ? scandir($dir) : [];
        foreach ($files ?: [] as $f) {
            if (!preg_match('/^([a-z0-9][a-z0-9-]{0,48})\.(mp3|ogg|wav)$/', $f, $m)) continue;
            $names[$m[1]] = ['file' => $f, 'ext' => $m[2]];
        }
        ksort($names);
    }
    $out = [];
    foreach ($names as $base => $info) {
        $id = 'b:' . $base;
        $out[$id] = ['id' => $id, 'name' => soundPrettyName($base), 'url' => $baseUrl . 'assets/sounds/' . $info['file'],
                     'ms' => null, 'custom' => false];
    }
    return $out;
}

function soundCustomList(PDO $db): array
{
    static $ok = null;
    if ($ok === false) return [];
    try {
        $rows = $db->query("SELECT id, name, mime, bytes, duration_ms, sha1, created_at FROM sounds ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $ok = true;
        return $rows ?: [];
    } catch (\Throwable $e) {
        $ok = false;
        return [];
    }
}

function soundCustomGet(PDO $db, int $id): ?array
{
    if ($id <= 0) return null;
    $st = $db->prepare("SELECT id, name, mime, bytes, duration_ms, sha1, data FROM sounds WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function soundCustomUrl(array $row, string $baseUrl = ''): string
{
    return $baseUrl . 'api.php?endpoint=sound&id=' . (int)$row['id'] . '&v=' . substr((string)$row['sha1'], 0, 8);
}

function soundLibrary(PDO $db, string $baseUrl = ''): array
{
    $lib = soundBuiltins($baseUrl);
    foreach (soundCustomList($db) as $row) {
        $id = 'c:' . (int)$row['id'];
        $lib[$id] = ['id' => $id, 'name' => (string)$row['name'], 'url' => soundCustomUrl($row, $baseUrl),
                     'ms' => $row['duration_ms'] === null ? null : (int)$row['duration_ms'], 'custom' => true,
                     'bytes' => (int)$row['bytes'], 'num' => (int)$row['id']];
    }
    return $lib;
}

function soundLibraryForClient(array $lib): array
{
    $out = [];
    foreach ($lib as $e) $out[] = ['id' => $e['id'], 'name' => $e['name'], 'url' => $e['url'], 'ms' => $e['ms'], 'custom' => $e['custom']];
    return $out;
}

function soundMp3Scan(string $b): ?array
{
    $n = strlen($b);
    $i = 0;
    if (substr($b, 0, 3) === 'ID3' && $n > 10) {
        $size = ((ord($b[6]) & 0x7f) << 21) | ((ord($b[7]) & 0x7f) << 14) | ((ord($b[8]) & 0x7f) << 7) | (ord($b[9]) & 0x7f);
        $i = 10 + $size + ((ord($b[5]) & 0x10) ? 10 : 0);
    }
    $bitrates = [
        1 => [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320],
        2 => [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
    ];
    $rates = [1 => [44100, 48000, 32000], 2 => [22050, 24000, 16000], 25 => [11025, 12000, 8000]];
    $frames = 0; $ms = 0.0; $started = false;
    while ($i + 4 <= $n) {
        $h = (ord($b[$i]) << 24) | (ord($b[$i + 1]) << 16) | (ord($b[$i + 2]) << 8) | ord($b[$i + 3]);
        $sync = ($h >> 21) === 0x7ff;
        $vbits = ($h >> 19) & 3;
        $version = [3 => 1, 2 => 2, 0 => 25][$vbits] ?? null;
        $layer = 4 - (($h >> 17) & 3);
        $br = ($h >> 12) & 15;
        $sr = ($h >> 10) & 3;
        $pad = ($h >> 9) & 1;
        if (!$sync || $version === null || $layer !== 3 || $br === 0 || $br === 15 || $sr === 3) {
            if ($started) break;
            $i++;
            if ($i > 65536) return null;
            continue;
        }
        $kbps = $bitrates[$version === 1 ? 1 : 2][$br];
        $rate = $rates[$version][$sr];
        $samples = $version === 1 ? 1152 : 576;
        $len = intdiv(intdiv($samples, 8) * $kbps * 1000, $rate) + $pad;
        if ($len < 24 || $i + $len > $n) break;
        $started = true;
        $frames++;
        $ms += $samples * 1000 / $rate;
        $i += $len;
    }
    if ($frames < 4) return null;
    return ['frames' => $frames, 'ms' => (int)round($ms)];
}

function soundWavScan(string $b): ?array
{
    if (strlen($b) < 44 || substr($b, 0, 4) !== 'RIFF' || substr($b, 8, 4) !== 'WAVE') return null;
    $i = 12; $n = strlen($b); $rate = 0; $ch = 0; $bits = 0; $data = 0;
    while ($i + 8 <= $n) {
        $id = substr($b, $i, 4);
        $size = unpack('V', substr($b, $i + 4, 4))[1];
        if ($id === 'fmt ' && $i + 24 <= $n) {
            $f = unpack('vformat/vch/Vrate/Vbps/vblock/vbits', substr($b, $i + 8, 16));
            $ch = (int)$f['ch']; $rate = (int)$f['rate']; $bits = (int)$f['bits'];
        } elseif ($id === 'data') {
            $data = min($size, $n - $i - 8);
        }
        $i += 8 + $size + ($size & 1);
    }
    if ($rate <= 0 || $ch <= 0) return null;
    $bytesPerSec = $rate * $ch * intdiv(max(8, $bits), 8);
    return ['ms' => $bytesPerSec > 0 ? (int)round($data * 1000 / $bytesPerSec) : null];
}

function soundOggScan(string $b): ?array
{
    $n = strlen($b);
    if ($n < 58 || substr($b, 0, 4) !== 'OggS') return null;
    $nseg = ord($b[26]);
    $off = 27 + $nseg;
    if ($off + 20 > $n) return null;
    $rate = 0;
    $preskip = 0;
    if (substr($b, $off, 8) === 'OpusHead') {
        $rate = 48000;
        $preskip = unpack('v', substr($b, $off + 10, 2))[1];
    } elseif (substr($b, $off, 7) === "\x01vorbis") {
        $rate = unpack('V', substr($b, $off + 12, 4))[1];
    } else {
        return null;
    }
    if ($rate <= 0) return null;
    $hay = $b;
    while (true) {
        $pos = strrpos($hay, 'OggS');
        if ($pos === false) return null;
        if ($pos + 27 <= $n && ord($b[$pos + 4]) === 0) break;
        $hay = substr($hay, 0, $pos);
    }
    $granule = unpack('P', substr($b, $pos + 6, 8))[1];
    if (!is_int($granule) || $granule < 0) return null;
    return ['ms' => (int)round(max(0, $granule - $preskip) * 1000 / $rate)];
}

function soundSniff(string $b): ?array
{
    if (substr($b, 0, 4) === 'OggS') {
        $ogg = soundOggScan($b);
        return $ogg === null ? null : ['mime' => 'audio/ogg', 'ext' => 'ogg', 'ms' => $ogg['ms']];
    }
    $wav = soundWavScan($b);
    if ($wav !== null) return ['mime' => 'audio/wav', 'ext' => 'wav', 'ms' => $wav['ms']];
    $mp3 = soundMp3Scan($b);
    if ($mp3 !== null) return ['mime' => 'audio/mpeg', 'ext' => 'mp3', 'ms' => $mp3['ms']];
    return null;
}

function soundCleanName(string $name): string
{
    $name = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $name) ?? '');
    $name = preg_replace('/\s+/', ' ', $name) ?? '';
    if (function_exists('mb_substr')) $name = mb_substr($name, 0, SOUNDS_NAME_MAX);
    else $name = substr($name, 0, SOUNDS_NAME_MAX);
    return $name;
}

function soundNameKey(string $name): string
{
    $name = soundCleanName($name);
    return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
}

function soundNamesTaken(PDO $db, int $exceptId = 0): array
{
    $keys = [];
    foreach (soundBuiltins() as $e) $keys[soundNameKey((string)$e['name'])] = true;
    foreach (soundCustomList($db) as $r) {
        if ((int)$r['id'] === $exceptId) continue;
        $keys[soundNameKey((string)$r['name'])] = true;
    }
    return $keys;
}

function soundNameProblem(PDO $db, string $name, int $exceptId = 0): ?string
{
    $name = soundCleanName($name);
    if ($name === '') return 'api.sounds.name_required';
    $len = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    if ($len < SOUNDS_NAME_MIN) return 'api.emote.name_short';
    if (isset(soundNamesTaken($db, $exceptId)[soundNameKey($name)])) return 'api.sounds.name_taken';
    return null;
}

function soundStore(PDO $db, string $name, string $bytes): array
{
    $name = soundCleanName($name);
    if (($bad = soundNameProblem($db, $name)) !== null) return ['ok' => false, 'error' => $bad];
    $len = strlen($bytes);
    if ($len < SOUNDS_MIN_BYTES) return ['ok' => false, 'error' => 'api.sounds.too_small'];
    if ($len > SOUNDS_MAX_BYTES) return ['ok' => false, 'error' => 'api.sounds.too_large'];
    if (count(soundCustomList($db)) >= SOUNDS_MAX_CUSTOM) return ['ok' => false, 'error' => 'api.sounds.too_many'];
    $kind = soundSniff($bytes);
    if ($kind === null) return ['ok' => false, 'error' => 'api.sounds.not_audio'];
    if ($kind['ms'] !== null && $kind['ms'] > SOUNDS_MAX_MS) return ['ok' => false, 'error' => 'api.sounds.too_long'];
    $sha = sha1($bytes);
    $st = $db->prepare("SELECT id FROM sounds WHERE sha1 = ?");
    $st->execute([$sha]);
    if ($st->fetchColumn()) return ['ok' => false, 'error' => 'api.sounds.duplicate'];
    $st = $db->prepare("INSERT INTO sounds (name, mime, bytes, duration_ms, sha1, data) VALUES (?, ?, ?, ?, ?, ?)");
    $st->bindValue(1, $name);
    $st->bindValue(2, $kind['mime']);
    $st->bindValue(3, $len, PDO::PARAM_INT);
    $st->bindValue(4, $kind['ms'], $kind['ms'] === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $st->bindValue(5, $sha);
    $st->bindValue(6, $bytes, PDO::PARAM_LOB);
    $st->execute();
    $id = (int)$db->lastInsertId();
    return ['ok' => true, 'row' => ['id' => $id, 'name' => $name, 'mime' => $kind['mime'], 'bytes' => $len,
                                     'duration_ms' => $kind['ms'], 'sha1' => $sha]];
}

function soundRename(PDO $db, int $id, string $name): array
{
    $st = $db->prepare("SELECT id FROM sounds WHERE id = ?");
    $st->execute([$id]);
    if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'api.sounds.unknown'];
    $name = soundCleanName($name);
    if (($bad = soundNameProblem($db, $name, $id)) !== null) return ['ok' => false, 'error' => $bad];
    $st = $db->prepare("UPDATE sounds SET name = ? WHERE id = ?");
    $st->execute([$name, $id]);
    return ['ok' => true, 'row' => ['id' => $id, 'name' => $name]];
}

function soundDelete(PDO $db, int $id): bool
{
    $st = $db->prepare("DELETE FROM sounds WHERE id = ?");
    $st->execute([$id]);
    if ($st->rowCount() < 1) return false;
    foreach (soundEventKinds() as $k) {
        $st = $db->prepare("DELETE FROM settings WHERE `key` = ? AND `value` = ?");
        $st->execute(['sound_default_' . $k, 'c:' . $id]);
    }
    return true;
}

function soundPrefsDefault(): array
{
    $ev = [];
    foreach (soundEventKinds() as $k) $ev[$k] = null;
    return ['on' => 0, 'vol' => 60, 'pre' => 1000, 'pre_kind' => 'silence', 'ev' => $ev];
}

function soundPrefsValidate($raw, array $libraryIds): array
{
    $p = soundPrefsDefault();
    if (is_string($raw)) $raw = json_decode($raw, true);
    if (!is_array($raw)) return $p;
    $p['on'] = !empty($raw['on']) ? 1 : 0;
    if (isset($raw['vol']) && is_numeric($raw['vol'])) $p['vol'] = max(0, min(100, (int)$raw['vol']));
    if (isset($raw['pre']) && is_numeric($raw['pre'])) $p['pre'] = max(0, min(SOUNDS_PREROLL_MAX_MS, (int)(round((int)$raw['pre'] / 100) * 100)));
    if (isset($raw['pre_kind']) && in_array($raw['pre_kind'], ['silence', 'hum'], true)) $p['pre_kind'] = $raw['pre_kind'];
    else $p['pre_kind'] = 'silence';
    $ev = is_array($raw['ev'] ?? null) ? $raw['ev'] : [];
    foreach (soundEventKinds() as $k) {
        if (!array_key_exists($k, $ev) || $ev[$k] === null) { $p['ev'][$k] = null; continue; }
        $v = is_scalar($ev[$k]) ? (string)$ev[$k] : '';
        $p['ev'][$k] = $v === '' ? '' : (in_array($v, $libraryIds, true) ? $v : null);
    }
    return $p;
}

function soundPrefsRaw(PDO $db, array $user): ?string
{
    if (array_key_exists('sound_prefs', $user)) return $user['sound_prefs'] === null ? null : (string)$user['sound_prefs'];
    $st = $db->prepare("SELECT sound_prefs FROM users WHERE id = ?");
    $st->execute([(int)$user['id']]);
    $v = $st->fetchColumn();
    return $v === false || $v === null ? null : (string)$v;
}

function soundPrefsFor(PDO $db, array $user, array $library): array
{
    return soundPrefsValidate(soundPrefsRaw($db, $user), array_keys($library));
}

function soundPrefsSave(PDO $db, int $userId, array $prefs): void
{
    $st = $db->prepare("UPDATE users SET sound_prefs = ? WHERE id = ?");
    $st->execute([json_encode($prefs, JSON_UNESCAPED_SLASHES), $userId]);
}

function soundSiteDefaults(array $cfg, array $library): array
{
    $out = [];
    foreach (soundEventKinds() as $k) {
        $id = (string)($cfg['sound_default_' . $k] ?? '');
        $out[$k] = isset($library[$id]) ? $id : '';
    }
    return $out;
}

function soundResolve(array $cfg, array $prefs, array $library, string $kind): ?array
{
    $choice = $prefs['ev'][$kind] ?? null;
    if ($choice === '') return null;
    $id = $choice ?? (string)($cfg['sound_default_' . $kind] ?? '');
    if ($id === '') return null;
    return $library[$id] ?? null;
}

function soundClientConfig(PDO $db, array $cfg, ?array $user, string $baseUrl = '', ?bool $may = null): ?array
{
    if ($user === null || !soundsEnabled($cfg)) return null;
    if (!($may ?? userCan($db, $cfg, 'sounds.use'))) return null;
    $raw = soundPrefsRaw($db, $user);
    $quick = $raw === null ? null : json_decode($raw, true);
    if (!is_array($quick) || empty($quick['on'])) return null;
    $lib = soundLibrary($db, $baseUrl);
    $p = soundPrefsValidate($raw, array_keys($lib));
    $ev = [];
    $any = false;
    foreach (soundEventKinds() as $k) {
        $r = soundResolve($cfg, $p, $lib, $k);
        $ev[$k] = $r ? ['id' => $r['id'], 'url' => $r['url']] : null;
        if ($r) $any = true;
    }
    if (!$any) return null;
    return ['vol' => $p['vol'], 'pre' => $p['pre'], 'pre_kind' => $p['pre_kind'], 'ev' => $ev];
}
