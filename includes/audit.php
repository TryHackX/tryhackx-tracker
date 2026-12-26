<?php
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/endpoints.php';

const AUDIT_KEEP_DAYS_DEFAULT = 180;
const AUDIT_MAX_DETAIL        = 4000;

const AUDIT_GROUPS = [
    'auth'     => ['login', 'logout', 'panel', 'password', 'account', 'twofa', 'auth'],
    'settings' => ['settings', 'page', 'language', 'csp', 'iconpack', 'sounds'],
    'content'  => ['content', 'comment', 'image', 'tags', 'shout', 'cleanup'],
    'hashes'   => ['whitelist', 'blacklist', 'index'],
    'reports'  => ['report', 'appeal', 'creport', 'pm', 'antispam'],
    'users'    => ['user', 'group', 'warning', 'autopenalty'],
    'machine'  => ['tracker', 'netlimit', 'iplist', 'sysctl', 'ot', 'livesync', 'dbmem', 'backup', 'tuner'],
    'mail'     => ['bulk'],
    'api'      => ['api', 'api_client', 'api_ban', 'fed'],
];

const AUDIT_REPORTED = ['pm.report', 'creport.file'];

function auditGroupOf(string $action): string {
    $area = explode('.', $action, 2)[0];
    foreach (AUDIT_GROUPS as $group => $areas) if (in_array($area, $areas, true)) return $group;
    return 'other';
}

function auditIsSecretKey(string $key): bool {
    return (bool)preg_match('/(secret|password|passwd|token|api_key|_key$|hmac|salt|private)/i', $key);
}

function auditActor(?PDO $db = null): array {
    if (isLoggedIn()) {
        $viaUser = (int)($_SESSION['admin_via_user'] ?? 0);
        if ($viaUser > 0 && $db instanceof PDO) {
            $u = userFindById($db, $viaUser);
            if ($u) {
                $isAdmin = userIsAdminGroup($db, $viaUser);
                return ['type' => $isAdmin ? 'admin' : 'moderator', 'id' => $viaUser, 'name' => (string)$u['username']];
            }
        }
        return ['type' => 'owner', 'id' => null, 'name' => 'panel'];
    }
    if (!empty($GLOBALS['apiClient']['id'])) {
        return ['type' => 'api', 'id' => (int)$GLOBALS['apiClient']['id'],
                'name' => (string)($GLOBALS['apiClient']['name'] ?? 'api client')];
    }
    if ($db instanceof PDO) {
        $u = currentUser($db);
        if ($u) return ['type' => 'user', 'id' => (int)$u['id'], 'name' => (string)$u['username']];
    }
    return PHP_SAPI === 'cli' ? ['type' => 'system', 'id' => null, 'name' => 'system'] : ['type' => 'guest', 'id' => null, 'name' => ''];
}

function auditSay(string $action, string|array|null $say, array $with): array {
    foreach ($with as &$v) if (is_string($v)) $v = mb_substr($v, 0, 120);
    unset($v);
    $out = [];
    foreach ($say === null ? [$action] : (array)$say as $name) {
        foreach (['audit.say.' . $name, $say === null ? 'js.audit.act.' . $name : $name] as $key) {
            if (langHas($key)) { $out[] = [$key, $with]; break; }
        }
    }
    return $out;
}

function auditTimes(array $with): array {
    foreach ($with as &$v) {
        if (is_array($v)) $v = auditTimes($v);
        elseif (is_string($v) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $v) && ($at = dbInstant($v)) !== null) $v = timeWithZone($at, $GLOBALS['cfg'] ?? []);
    }
    return $with;
}

function auditWords(array $said, ?string $lang = null, bool $names = false): string {
    $words = [];
    foreach ($said as $one) {
        $key = (string)($one[0] ?? '');
        $with = auditTimes((array)($one[1] ?? []));
        if (!langHas($key) || (!$names && str_starts_with($key, 'js.audit.act.'))) continue;
        foreach ($with as &$v) if (is_array($v)) $v = auditWords([$v], $lang, true);
        unset($v);
        $words[] = $lang === null ? __($key, $with) : langFor($lang, $key, $with);
    }
    return implode(' ', $words);
}

function auditSaid(string $text): array {
    $said = $GLOBALS['__said'][$text] ?? null;
    if ($said === null) return ['summary' => $text];
    foreach ($said[1] as &$v) if (is_string($v) && isset($GLOBALS['__said'][$v])) $v = $GLOBALS['__said'][$v];
    return ['say' => $said[0], 'with' => $said[1]];
}

function auditLog(?PDO $db, string $action, array $opts = []): void {
    try {
        if (!($db instanceof PDO) || $action === '') return;
        $cfg = is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : [];
        $actor = $opts['actor'] ?? auditActor($db);
        $ip = getClientIp($cfg);
        $detail = (array)($opts['detail'] ?? []);
        if (in_array($action, AUDIT_REPORTED, true)) {
            $detail['reporter'] = ['id' => $actor['id'], 'name' => $actor['name'], 'ip' => $ip];
            $actor = ['type' => $actor['type'], 'id' => null, 'name' => ''];
            $ip = '';
        }
        $summary = (string)($opts['summary'] ?? '');
        $said = $summary === '' ? auditSay($action, $opts['say'] ?? null, (array)($opts['with'] ?? [])) : [];
        if ($said) $summary = auditWords($said, (string)($cfg['default_language'] ?? ''), true);
        $json = static fn(array $d) => json_encode(($said ? ['_say' => $said] : []) + $d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $stored = $said || $detail ? (string)$json($detail) : null;
        if ($stored !== null && strlen($stored) > AUDIT_MAX_DETAIL) {
            $stored = (string)$json(array_intersect_key($detail, ['reporter' => 1]) + ['truncated' => true, 'bytes' => strlen($stored)]);
        }
        $st = $db->prepare(
            "INSERT INTO audit_log (actor_type, actor_id, actor_name, action, action_group,
                                    target_type, target_id, summary, detail, ip, ok)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $st->execute([
            (string)$actor['type'],
            $actor['id'] !== null ? (int)$actor['id'] : null,
            mb_substr((string)$actor['name'], 0, 64),
            mb_substr($action, 0, 40),
            auditGroupOf($action),
            mb_substr((string)($opts['target_type'] ?? ''), 0, 24),
            mb_substr((string)($opts['target_id'] ?? ''), 0, 80),
            mb_substr($summary, 0, 255),
            $stored,
            mb_substr((string)$ip, 0, 45),
            array_key_exists('ok', $opts) ? (int)(bool)$opts['ok'] : 1,
        ]);
    } catch (\Throwable $e) {
        error_log('[audit] ' . $e->getMessage());
    }
}

function auditSettingsDiff(array $before, array $after): array {
    $diff = [];
    foreach ($after as $k => $v) {
        $old = $before[$k] ?? null;
        if ((string)$old === (string)$v) continue;
        if (auditIsSecretKey($k)) {
            $diff[$k] = ['changed' => true, 'hidden' => 'this value is a credential and is not recorded'];
            continue;
        }
        $diff[$k] = ['from' => mb_substr((string)$old, 0, 120), 'to' => mb_substr((string)$v, 0, 120)];
    }
    return $diff;
}

function auditFetch(PDO $db, array $q = [], bool $owner = false): array {
    $per   = max(10, min(200, (int)($q['per_page'] ?? 50)));
    $page  = max(1, (int)($q['page'] ?? 1));
    $where = [];
    $args  = [];

    $group = (string)($q['group'] ?? '');
    if ($group !== '' && $group !== 'all') { $where[] = 'action_group = ?'; $args[] = $group; }

    $actor = trim((string)($q['actor'] ?? ''));
    if ($actor !== '') { $where[] = 'actor_name = ?'; $args[] = $actor; }

    $search = trim((string)($q['search'] ?? ''));
    if ($search !== '') {
        $like = '%' . likeEscape($search) . '%';
        $in = [];
        foreach (langAll() as $key => $name) if (str_starts_with($key, 'js.audit.act.') && mb_stripos($name, $search) !== false) $in[] = substr($key, 13);
        $where[] = '(action LIKE ? OR summary LIKE ? OR target_id LIKE ? OR actor_name LIKE ? OR ip LIKE ?'
                 . ' OR (detail LIKE ?' . ($owner ? '' : ' AND detail NOT LIKE \'%"reporter":%\'') . ')'
                 . ($in ? ' OR action IN (' . implode(',', array_fill(0, count($in), '?')) . ')' : '') . ')';
        array_push($args, $like, $like, $like, $like, $like, $like, ...$in);
    }
    if (!empty($q['failed_only'])) $where[] = 'ok = 0';

    $sql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $cs = $db->prepare("SELECT COUNT(*) FROM audit_log $sql");
    $cs->execute($args);
    $total = (int)$cs->fetchColumn();

    [$page, $pages, $off] = listPage($total, $page, $per);
    $st = $db->prepare("SELECT * FROM audit_log $sql ORDER BY id DESC LIMIT $per OFFSET $off");
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $names = auditAccountNames($db, $rows);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['ok'] = (bool)$r['ok'];
        $r['target'] = ctype_digit((string)$r['target_id']) ? ($r['target_type'] === 'user' ? $names[(int)$r['target_id']] ?? null : null) ?? '#' . $r['target_id'] : (string)$r['target_id'];
        $detail = (array)json_decode((string)$r['detail'], true);
        if (array_filter((array)($detail['_say'] ?? []), fn($one) => langHas((string)($one[0] ?? '')))) $r['summary'] = auditWords($detail['_say']);
        if ($owner && is_array($detail['reporter'] ?? null)) {
            $r['actor_name'] = (string)($detail['reporter']['name'] ?? '');
            $r['ip'] = (string)($detail['reporter']['ip'] ?? '');
        }
        unset($detail['_say'], $detail['reporter']);
        $r['detail'] = auditTimes($detail) ?: null;
    }
    unset($r);

    return ['rows' => $rows, 'total' => $total, 'page' => $page,
            'pages' => $pages, 'per_page' => $per];
}

function auditAccountNames(PDO $db, array $rows): array {
    $ids = array_values(array_unique(array_map('intval', array_column(array_filter($rows, fn($r) => $r['target_type'] === 'user' && ctype_digit((string)$r['target_id'])), 'target_id'))));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT id, username FROM users WHERE id IN ($in)");
    $st->execute($ids);
    return $st->fetchAll(PDO::FETCH_KEY_PAIR);
}

function auditActors(PDO $db): array {
    try {
        return $db->query("SELECT actor_name, COUNT(*) n FROM audit_log WHERE actor_name <> ''
                            GROUP BY actor_name ORDER BY n DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { return []; }
}

function auditKeepDays(array $cfg): int {
    return max(7, min(3650, (int)($cfg['audit_keep_days'] ?? AUDIT_KEEP_DAYS_DEFAULT) ?: AUDIT_KEEP_DAYS_DEFAULT));
}

function auditPrune(PDO $db, array $cfg): int {
    try {
        $st = $db->prepare("DELETE FROM audit_log WHERE at < (NOW() - INTERVAL ? DAY) LIMIT 5000");
        $st->execute([auditKeepDays($cfg)]);
        return $st->rowCount();
    } catch (\Throwable $e) {
        error_log('[audit] prune: ' . $e->getMessage());
        return 0;
    }
}

function auditEndpointAction(string $endpoint, string $op = ''): ?string {
    $name = API_ENDPOINTS[$endpoint]['log'] ?? null;
    if ($name === null || !str_ends_with($name, '*')) return $name;
    $asked = substr($name, 0, -1) . strtr($op, '-', '_');
    return langHas('js.audit.act.' . $asked) ? $asked : rtrim($name, '*._');
}

function auditIsNoise(string $endpoint): bool { return !empty(API_ENDPOINTS[$endpoint]['quiet']); }

const AUDIT_BODY = ['id', 'ids', 'user_id', 'group_id', 'hash', 'infoHash', 'hashes', 'label', 'op', 'action', 'status', 'reason'];

function auditBody(): array {
    $facts = [];
    foreach (AUDIT_BODY as $field) {
        $v = $GLOBALS['__body'][$field] ?? null;
        if (is_array($v)) $v = array_slice(array_filter(array_map(fn($one) => is_scalar($one) ? mb_substr((string)$one, 0, 120) : null, array_values($v))), 0, 20);
        elseif (is_scalar($v)) $v = mb_substr((string)$v, 0, 120);
        if ($v !== null && $v !== '' && $v !== []) $facts[$field] = $v;
    }
    foreach (['hash', 'infoHash', 'id', 'user_id', 'group_id', 'hashes', 'ids', 'label'] as $field) {
        if (isset($facts[$field])) return [is_array($facts[$field]) ? $facts[$field][0] : $facts[$field], $facts];
    }
    return ['', $facts];
}

function auditNote(array $note): void {
    $GLOBALS['__audit_note'] = array_merge($GLOBALS['__audit_note'] ?? [], $note);
}

function auditSuppress(): void { $GLOBALS['__audit_off'] = true; }

function auditFinish(array $data, int $code): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!empty($GLOBALS['__audit_off'])) return;
        $endpoint = (string)($GLOBALS['__audit_endpoint'] ?? '');
        if ($endpoint === '' || !(str_starts_with($endpoint, 'admin/') || str_starts_with($endpoint, 'v1/'))) return;
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') return;
        if (auditIsNoise($endpoint)) return;
        $db = $GLOBALS['db'] ?? null;
        if (!($db instanceof PDO)) return;
        $cfg = $GLOBALS['cfg'] ?? [];
        if (($cfg['audit_enabled'] ?? '1') !== '1') return;

        $note = (array)($GLOBALS['__audit_note'] ?? []);
        $ok = (bool)($note['ok'] ?? ($code < 400 && empty($data['error']) && ($data['success'] ?? true) !== false));
        if ($ok && !empty(API_ENDPOINTS[$endpoint]['log_refusals'])) return;
        [$target, $facts] = auditBody();
        $op = $facts['op'] ?? $facts['action'] ?? '';
        $action = (string)($note['action'] ?? auditEndpointAction($endpoint, is_string($op) ? $op : '') ?? str_replace(['admin/', 'v1/'], ['panel.', 'api.'], $endpoint));
        if ($action === 'login.ok' && !$ok) $action = 'login.fail';

        $line = ['ok' => $ok, 'target_type' => $note['target_type'] ?? '', 'target_id' => $note['target_id'] ?? '', 'detail' => $note['detail'] ?? null];
        if ((string)$line['target_id'] === '') {
            $line['target_id'] = $target !== '' ? $target : (is_scalar($data['id'] ?? null) ? (string)$data['id'] : '');
            $line['target_type'] = $line['target_type'] ?: (str_starts_with($action, 'user.') ? 'user' : '');
            $line['detail'] ??= $facts;
        }
        if (!$ok) {
            $why = is_string($data['error'] ?? null) ? $data['error'] : '';
            if (preg_match('/^[a-z0-9_]*$/', $why) && is_string($data['message'] ?? null) && $data['message'] !== '') $why = $data['message'];
            if ($why !== '') $line += auditSaid($why);
        } elseif (isset($note['say']) || isset($note['with']) || isset($note['summary'])) {
            $line += array_intersect_key($note, ['say' => 1, 'with' => 1, 'summary' => 1]);
        } elseif (is_string($data['message'] ?? null) && $data['message'] !== '') {
            $line += auditSaid($data['message']);
        }
        auditLog($db, $action, $line);
    } catch (\Throwable $e) {
        error_log('[audit] finish: ' . $e->getMessage());
    }
}
