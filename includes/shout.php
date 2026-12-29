<?php
require_once __DIR__ . '/antispam.php';
require_once __DIR__ . '/people.php';
require_once __DIR__ . '/emotes.php';

function shoutEnabled(array $cfg): bool
{
    return usersEnabled($cfg) && (($cfg['shout_enabled'] ?? '0') === '1');
}

function shoutPlacement(array $cfg): string
{
    $v = (string)($cfg['shout_placement'] ?? 'home');
    return in_array($v, ['home', 'page', 'both'], true) ? $v : 'home';
}

function shoutOrder(array $cfg): string
{
    $v = (string)($cfg['shout_order'] ?? 'bottom');
    return $v === 'top' ? 'top' : 'bottom';
}

function shoutEditMinutes(array $cfg): int
{
    return max(0, min(1440, (int)($cfg['shout_edit_minutes'] ?? 10)));
}

function shoutDeleteOwnMinutes(array $cfg): int
{
    return max(0, min(1440, (int)($cfg['shout_delete_own_minutes'] ?? 10)));
}

function shoutFormat(array $cfg): string
{
    $v = (string)($cfg['shout_format'] ?? 'bbcode');
    if ($v === 'plain') return 'plain';
    $on = richtextFormats($cfg, 'shout');
    return in_array($v, $on, true) ? $v : $on[0];
}

function shoutFormatChoices(array $cfg): array
{
    return shoutFormat($cfg) === 'plain' ? ['plain'] : richtextFormats($cfg, 'shout');
}

function shoutLiveSeconds(array $cfg): int
{
    $v = (int)($cfg['shout_live_seconds'] ?? 10);
    return $v <= 0 ? 0 : max(3, min(120, $v));
}

function shoutLiveSecondsGuest(array $cfg): int
{
    $v = (int)($cfg['shout_live_seconds_guest'] ?? 30);
    return $v <= 0 ? 0 : max(3, min(300, $v));
}

function shoutLiveSecondsFor(array $cfg, bool $isGuest): int
{
    return $isGuest ? shoutLiveSecondsGuest($cfg) : shoutLiveSeconds($cfg);
}

function shoutMaxChars(array $cfg): int   { return max(1, min(2000, (int)($cfg['shout_max_chars'] ?? 500) ?: 500)); }
function shoutWidgetRows(array $cfg): int { return max(5, min(100, (int)($cfg['shout_widget_rows'] ?? 25) ?: 25)); }
function shoutPageRows(array $cfg): int   { return max(20, min(500, (int)($cfg['shout_page_rows'] ?? 100) ?: 100)); }
function shoutFloodSeconds(array $cfg): int { return max(0, min(300, (int)($cfg['shout_flood_seconds'] ?? 5))); }
function shoutKeepRows(array $cfg): int   { return max(100, min(100000, (int)($cfg['shout_keep_rows'] ?? 2000) ?: 2000)); }
function shoutKeepDays(array $cfg): int   { return max(1, min(3650, (int)($cfg['shout_keep_days'] ?? 30) ?: 30)); }
function shoutRules(array $cfg): string { return trim((string)($cfg['shout_rules'] ?? '')); }

function shoutNav(array $cfg): bool
{
    return shoutEnabled($cfg) && (($cfg['shout_nav'] ?? '0') === '1');
}

function shoutNavUrl(array $cfg, string $baseUrl): string
{
    return $baseUrl . (shoutPlacement($cfg) === 'home' ? '#shoutbox' : '?action=' . shoutPageAction($cfg));
}

function shoutPageAction(array $cfg): string
{
    $v = strtolower(trim((string)($cfg['shout_page_action'] ?? '')));
    if (!preg_match('/^[a-z0-9_-]{2,32}$/', $v)) return 'shoutbox';
    return in_array($v, siteReservedActions($cfg, 'shout_page_action'), true) ? 'shoutbox' : $v;
}

function shoutSystemLines(array $cfg): bool
{
    return shoutEnabled($cfg) && (($cfg['shout_system_lines'] ?? '0') === '1');
}

function shoutMayView(PDO $db, array $cfg): bool
{
    return shoutEnabled($cfg) && userCan($db, $cfg, 'shout.view');
}

function shoutMayPost(PDO $db, array $cfg, ?array $user): array
{
    if (!shoutEnabled($cfg)) return ['ok' => false, 'reason' => 'disabled', 'until' => null];
    if (!$user || (int)($user['id'] ?? 0) <= 0) return ['ok' => false, 'reason' => 'login', 'until' => null];
    if (!userIdHasPermission($db, $cfg, (int)$user['id'], 'shout.post')) {
        return ['ok' => false, 'reason' => 'no_permission', 'until' => null];
    }
    $until = pmMutedUntil($user);
    if ($until !== null) return ['ok' => false, 'reason' => 'muted', 'until' => $until];
    return ['ok' => true, 'reason' => '', 'until' => null];
}

const SHOUT_NAMES_LINE = 10;
const SHOUT_NAMES_PAGE = 500;

function shoutMentionCandidates(string $token): array
{
    $shorter = [];
    for ($t = $token; strlen($t) > 3 && in_array($t[-1], ['.', '-'], true);) $shorter[] = $t = substr($t, 0, -1);
    return array_merge([$token], array_slice($shorter, -3));
}

function shoutMentionTokens(string $body): array
{
    return preg_match_all('/(?<![\w@])@([A-Za-z0-9_.-]{3,32})/', $body, $m) ? array_slice(array_values(array_unique($m[1])), 0, SHOUT_NAMES_LINE) : [];
}

function shoutParseMentions(PDO $db, string $body, int $authorId): array
{
    $tokens = shoutMentionTokens($body);
    if (!$tokens) return [];
    $found = shoutAccounts($db, array_merge(...array_map('shoutMentionCandidates', $tokens)));
    $ids = [];
    foreach ($tokens as $token) {
        foreach (shoutMentionCandidates($token) as $name) {
            $u = $found[mb_strtolower($name)] ?? null;
            if ($u === null) continue;
            if ((int)$u['id'] !== $authorId) $ids[(int)$u['id']] = true;
            break;
        }
    }
    return array_slice(array_keys(array_diff_key($ids, blockedBetween($db, $authorId, array_keys($ids)))), 0, 5);
}

function shoutAccounts(PDO $db, array $names): array
{
    $names = array_values(array_unique(array_map('mb_strtolower', $names)));
    if (!$names) return [];
    $st = $db->prepare("SELECT id, username FROM users WHERE username IN (" . implode(',', array_fill(0, count($names), '?')) . ")");
    $st->execute($names);
    $found = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) $found[mb_strtolower((string)$u['username'])] = $u;
    return $found;
}

function shoutKnownNames(PDO $db, array $bodies): array
{
    $names = [];
    foreach ($bodies as $b) foreach (shoutMentionTokens((string)$b) as $token) foreach (shoutMentionCandidates($token) as $name) $names[mb_strtolower($name)] = true;
    return array_map(fn ($u) => (string)$u['username'], shoutAccounts($db, array_slice(array_map('strval', array_keys($names)), 0, SHOUT_NAMES_PAGE)));
}

function shoutLinkMentions(string $html, array $known, string $baseUrl, string $meName = ''): string
{
    if (!$known || !str_contains($html, '@')) return $html;
    $meKey = mb_strtolower($meName);
    return htmlWords($html, fn (string $words): string => preg_replace_callback('/(?<![\w@])@([A-Za-z0-9_.-]{3,32})/', function ($m) use ($known, $baseUrl, $meKey) {
        foreach (shoutMentionCandidates($m[1]) as $cand) {
            $key = mb_strtolower($cand);
            if (!isset($known[$key])) continue;
            $cls = 'shout-mention' . ($key === $meKey ? ' shout-mention-me' : '');
            return '<a class="' . $cls . '" href="' . htmlspecialchars($baseUrl . '?action=u&name=' . rawurlencode($known[$key]), ENT_QUOTES, 'UTF-8')
                 . '">@' . htmlspecialchars($cand, ENT_QUOTES, 'UTF-8') . '</a>'
                 . htmlspecialchars(substr($m[1], strlen($cand)), ENT_QUOTES, 'UTF-8');
        }
        return $m[0];
    }, $words) ?? $words, false);
}

function shoutLinkImages(string $html, string $title = ''): string
{
    if ($html === '' || !str_contains($html, 'rt-img')) return $html;
    $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return $html;
    $titleAttr = $title !== '' ? ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"' : '';
    $inLink = 0;
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) continue;
        if (preg_match('#^<a\b#i', $part)) { $inLink++; continue; }
        if (preg_match('#^</a\s*>#i', $part)) { $inLink = max(0, $inLink - 1); continue; }
        if ($inLink > 0 || !preg_match('#^<img\b[^>]*\bclass="rt-img"#i', $part)) continue;
        if (!preg_match('#\bsrc="([^"]+)"#', $part, $m)) continue;
        $parts[$i] = '<a class="shout-img-link" href="' . $m[1] . '" target="_blank" rel="noopener noreferrer"'
                   . $titleAttr . '>' . $part . '</a>';
    }
    return implode('', $parts);
}

function shoutBodyProblem(array $cfg, string $body, string $format, ?array $counts = null): ?string
{
    if ($format === 'plain') return null;
    return richtextValidate($body, $format, array_merge($cfg, ['desc_max_chars' => (string)shoutMaxChars($cfg)]), 'shout', $counts);
}

function shoutRenderContext(PDO $db, array $cfg, array $me, array $bodies): array
{
    return [
        'known'     => shoutKnownNames($db, $bodies),
        'base'      => getBaseUrl(),
        'me_name'   => (string)($me['username'] ?? ''),
        'emotes'    => emoteMapFor($db, $cfg, 'shout'),
        'stickers'  => shoutStickersEnabled($cfg),
        'img_title' => __('shout.img_open'),
    ];
}

function shoutBodyHtml(string $body, string $format, array $cfg, array $ctx): string
{
    $asText = !empty($ctx['links_text']);
    if ($format === 'plain') {
        $html = nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
        $html = emojiFaRenderHtml($html, $cfg);
    } else {
        $rcfg = ($asText ? ['rt_links_text' => '1'] : []) + ['rt_magnet_compact' => '1'] + $cfg;
        $html = imagesPlaceHtml($rcfg, $ctx['raw'] ?? richtextRender($body, $format, $rcfg, true));
        if (!$asText) $html = shoutLinkImages($html, (string)($ctx['img_title'] ?? ''));
    }
    return emoteRenderHtml(shoutLinkMentions($html, (array)($ctx['known'] ?? []), (string)($ctx['base'] ?? ''), (string)($ctx['me_name'] ?? '')),
                           (array)($ctx['emotes'] ?? []), !empty($ctx['stickers']));
}

function shoutDrawsNothing(array $cfg, string $body, string $format): bool
{
    $html = $format === 'plain' ? htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : richtextRender($body, $format, $cfg, true);
    if (preg_match('/<(?:img|i class)/', $html)) return false;
    $words = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return !preg_match('/[^\s\p{Cc}\p{Cf}\p{Z}\p{M}\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]/u', $words);
}

function shoutPost(PDO $db, array $cfg, array $user, string $body, string $format, string $ip, array $opts = []): array
{
    $gate = shoutMayPost($db, $cfg, $user);
    if (!$gate['ok']) return ['ok' => false, 'error' => $gate['reason'], 'until' => $gate['until'], 'row' => null];
    $uid = (int)$user['id'];

    $body = writtenText($body);
    $t = antispamCheck($db, $cfg, 'shout', antispamSubject($user, $ip), $body, ['input' => (array)($opts['input'] ?? []), 'verify' => $opts['verify'] ?? null]);
    if (!$t['ok']) {
        return ['ok' => false, 'error' => $t['kind'] === 'wait' ? 'flood' : 'antispam', 'retry_after' => (int)$t['seconds'],
                'antispam' => $t, 'row' => null];
    }
    $ticket = $t['ticket'];
    $refuse = function (array $r) use ($db, $ticket): array { antispamRelease($db, $ticket); return $r; };

    if ($body === '') return $refuse(['ok' => false, 'error' => 'empty', 'row' => null]);
    $max = shoutMaxChars($cfg);
    if (mb_strlen($body) > $max) return $refuse(['ok' => false, 'error' => 'too_long', 'limit' => $max, 'row' => null]);

    $format = in_array($format, shoutFormatChoices($cfg), true) ? $format : shoutFormat($cfg);
    if (shoutDrawsNothing($cfg, $body, $format)) return $refuse(['ok' => false, 'error' => 'empty', 'row' => null]);
    $lost = (object)['n' => 0];
    $bad = shoutBodyProblem(['rt_lost' => $lost] + $cfg, $body, $format);
    if ($bad === null) $bad = imagesPlaceCheck($db, $cfg, 'shout', $body, $format, $user);
    if ($bad !== null) return $refuse(['ok' => false, 'error' => 'invalid_body', 'detail' => $bad, 'row' => null]);

    $db->prepare("INSERT INTO shouts (user_id, body, body_format) VALUES (?, ?, ?)")->execute([$uid, $body, $format]);
    $id = (int)$db->lastInsertId();
    if (str_contains($body, '/i/')) imagesRefsTouch($db, $cfg, 'shout', (string)$id);

    foreach (shoutParseMentions($db, $body, $uid) as $mid) {
        $db->prepare("INSERT IGNORE INTO shout_mentions (shout_id, user_id) VALUES (?, ?)")->execute([$id, $mid]);
    }

    $rows = shoutRows($db, $cfg, $user, 1, $id - 1);
    $row = ($rows && (int)$rows[0]['id'] === $id) ? $rows[0] : null;
    return ['ok' => true, 'error' => '', 'row' => $row, 'id' => $id, 'note' => richtextLostNote($lost)];
}

function shoutSystemPost(PDO $db, array $cfg, string $body, ?int $userId = null): int
{
    $body = trim($body);
    if (!shoutSystemLines($cfg) || $body === '') return 0;
    $author = ($userId !== null && $userId > 0) ? $userId : null;
    try {
        $st = $db->prepare("INSERT INTO shouts (user_id, body, body_format, is_system) VALUES (?, ?, 'plain', 1)");
        $st->bindValue(1, $author, $author === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $st->bindValue(2, mb_substr($body, 0, 500));
        $st->execute();
        return (int)$db->lastInsertId();
    } catch (\Throwable $e) {
        return 0;
    }
}

function shoutSystemWhitelistAdded(PDO $db, array $cfg, int $count, ?int $submitterId): void
{
    if ($count <= 0 || !shoutSystemLines($cfg)) return;
    $named = $submitterId !== null && $submitterId > 0;
    $key = 'shout.sys_wl_' . ($named ? 'named' : 'anon') . ($count === 1 ? '_one' : '_many');
    shoutSystemPost($db, $cfg, langFor((string)($cfg['default_language'] ?? ''), $key, ['n' => $count]),
                    $named ? $submitterId : null);
}

const SHOUT_ROW_SELECT = "SELECT s.id, s.user_id, s.body, s.body_format, s.created_at, s.is_system,
                                 s.pinned_at, s.edited_at, s.edited_by, u.username, u.avatar_sha,
                                 TIMESTAMPDIFF(SECOND, s.created_at, NOW()) AS age_s,
                                 TIMESTAMPDIFF(SECOND, u.created_at, COALESCE(s.edited_at, s.created_at)) AS author_age_s
                            FROM shouts s LEFT JOIN users u ON u.id = s.user_id";

function shoutClock(PDO $db): array
{
    try {
        $r = $db->query("SELECT UNIX_TIMESTAMP() AS now, (SELECT id FROM shouts WHERE pinned_at IS NULL ORDER BY id LIMIT 1) AS first")->fetch(PDO::FETCH_ASSOC);
        return ['now' => (int)$r['now'], 'first' => $r['first'] === null ? null : (int)$r['first']];
    } catch (\Throwable $e) {
        return ['now' => 0, 'first' => null];
    }
}

const SHOUT_CHANGES_MAX = 500;

function shoutChanges(PDO $db, array $cfg, array $me, int $from, int $after, int $since, int $pin): array
{
    $at = max(1, $since - 2);
    $st = $db->prepare("SELECT id, deleted_at IS NOT NULL AS gone FROM shouts
                         WHERE id BETWEEN ? AND ?
                           AND (deleted_at >= FROM_UNIXTIME(?) OR edited_at >= FROM_UNIXTIME(?) OR created_at >= FROM_UNIXTIME(?))
                         ORDER BY id DESC LIMIT " . SHOUT_CHANGES_MAX);
    $st->execute([$from, $after, $at, $at, $at]);
    $rows = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = ['gone' => array_keys(array_filter($rows)), 'changed' => []];
    $changed = array_keys(array_filter($rows, fn ($gone) => !$gone));
    if ($changed) {
        $st = $db->query(SHOUT_ROW_SELECT . " WHERE s.id IN (" . implode(',', $changed) . ") AND s.deleted_at IS NULL ORDER BY s.id");
        $out['changed'] = shoutShape($db, $cfg, $me, $st->fetchAll(PDO::FETCH_ASSOC));
    }
    $st = $db->prepare("SELECT id, edited_at >= FROM_UNIXTIME(?) AS edited FROM shouts
                         WHERE pinned_at IS NOT NULL AND deleted_at IS NULL ORDER BY pinned_at DESC LIMIT 1");
    $st->execute([$at]);
    $now = $st->fetch(PDO::FETCH_ASSOC) ?: ['id' => 0, 'edited' => 0];
    if ((int)$now['id'] !== $pin || !empty($now['edited'])) $out['pinned'] = shoutPinned($db, $cfg, $me);
    return $out;
}

function shoutHasOlder(PDO $db, int $oldestId): bool
{
    if ($oldestId <= 0) return false;
    try {
        $st = $db->prepare("SELECT 1 FROM shouts WHERE deleted_at IS NULL AND id < ? LIMIT 1");
        $st->execute([$oldestId]);
        return (bool)$st->fetchColumn();
    } catch (\Throwable $e) {
        return false;
    }
}

function shoutRows(PDO $db, array $cfg, array $me, int $limit, ?int $after = null, ?int $before = null): array
{
    $limit = max(1, min(500, $limit));
    if ($after !== null) {
        $st = $db->prepare(SHOUT_ROW_SELECT . " WHERE s.deleted_at IS NULL AND s.id > ? ORDER BY s.id ASC LIMIT $limit");
        $st->execute([(int)$after]);
        $raw = $st->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $sql = SHOUT_ROW_SELECT . " WHERE s.deleted_at IS NULL";
        $args = [];
        if ($before !== null) { $sql .= " AND s.id < ?"; $args[] = (int)$before; }
        $st = $db->prepare($sql . " ORDER BY s.id DESC LIMIT $limit");
        $st->execute($args);
        $raw = array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
    }
    return shoutShape($db, $cfg, $me, $raw);
}

function shoutShape(PDO $db, array $cfg, array $me, array $raw): array
{
    if (!$raw) return [];
    $meId = (int)($me['id'] ?? 0);

    $mayModerate = $meId > 0 && userIdHasPermission($db, $cfg, $meId, 'shout.moderate');
    $mayDeleteOwn = $meId > 0 && userIdHasPermission($db, $cfg, $meId, 'shout.delete_own');
    $mayEditAny = $meId > 0 && userIdHasPermission($db, $cfg, $meId, 'shout.edit_any');
    $mayEditOwn = $meId > 0 && userIdHasPermission($db, $cfg, $meId, 'shout.edit_own');
    $mayWrite   = ($mayEditAny || $mayEditOwn) && !empty(shoutMayPost($db, $cfg, $me)['ok']);
    $editWin    = shoutEditMinutes($cfg) * 60;
    $delWin     = shoutDeleteOwnMinutes($cfg) * 60;
    $render = shoutRenderContext($db, $cfg, $me, array_column($raw, 'body'));
    $base = (string)$render['base'];
    $siteName = trim((string)($cfg['site_name'] ?? ''));
    if ($siteName === '') $siteName = __('shout.system_who');
    $siteMark = userAvatarSiteField($base, $cfg);

    $tzRow = $meId > 0 ? $me : null;
    if ($meId > 0 && !array_key_exists('timezone', $me)) {
        try {
            $st = $db->prepare("SELECT timezone FROM users WHERE id = ?");
            $st->execute([$meId]);
            $tzRow = ['timezone' => $st->fetchColumn() ?: null];
        } catch (\Throwable $e) {
            $tzRow = null;
        }
    }
    $tz = userDisplayTimezone($tzRow, $cfg);
    $weekAgo = userDisplayTime(time() - 7 * 86400, $tz, 'Y-m-d');

    $mine = [];
    if ($meId > 0) {
        $ids = array_map('intval', array_column($raw, 'id'));
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT shout_id FROM shout_mentions WHERE user_id = ? AND shout_id IN ($in)");
        $st->execute(array_merge([$meId], $ids));
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $sid) $mine[(int)$sid] = true;
    }

    $blocked = array_flip(blockedBy($db, $meId));

    $pals = [];
    if ($meId > 0 && friendsEnabled($cfg)) {
        $authors = [];
        foreach ($raw as $r) {
            $a = $r['user_id'] === null ? 0 : (int)$r['user_id'];
            if ($a > 0 && $a !== $meId) $authors[$a] = true;
        }
        if ($authors) {
            $ids = array_keys($authors);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $db->prepare("SELECT user_id, friend_id FROM user_friends
                                 WHERE status = 'accepted'
                                   AND ((user_id = ? AND friend_id IN ($in)) OR (friend_id = ? AND user_id IN ($in)))");
            $st->execute(array_merge([$meId], $ids, [$meId], $ids));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $pals[(int)$f['user_id'] === $meId ? (int)$f['friend_id'] : (int)$f['user_id']] = true;
            }
        }
    }

    $reportFlags = contentReportFlags($db, $cfg, $meId > 0 ? $me : null, 'shout', $raw);

    $out = [];
    foreach ($raw as $r) {
        $system = !empty($r['is_system']);
        $authorId = $r['user_id'] === null ? 0 : (int)$r['user_id'];
        $authorName = ($authorId > 0 && $r['username'] !== null) ? (string)$r['username'] : '';
        $own = !$system && $meId > 0 && $authorId === $meId;
        $isBlocked = !$system && isset($blocked[$authorId]);
        $fmt = (string)$r['body_format'];
        $ts = dbInstant($r['created_at'] ?? null);
        $day = $ts !== null ? userDisplayTime($ts, $tz, 'Y-m-d') : '';
        $thisWeek = $day > $weekAgo;
        $age = (isset($r['age_s']) && is_numeric($r['age_s'])) ? max(0, (int)$r['age_s']) : null;
        $editable = false;
        $editLeft = 0;
        if (!$system && $mayWrite) {
            if ($mayEditAny) {
                $editable = true;
            } elseif ($own && $mayEditOwn && $editWin > 0 && $age !== null && $age < $editWin) {
                $editable = true;
                $editLeft = $editWin - $age;
            }
        }
        $deletable = $mayModerate;
        $delLeft = 0;
        if (!$deletable && $own && $mayDeleteOwn) {
            if ($delWin === 0) {
                $deletable = true;
            } elseif ($age !== null && $age < $delWin) {
                $deletable = true;
                $delLeft = $delWin - $age;
            }
        }
        $editedTs = dbInstant($r['edited_at'] ?? null);
        $editedBy = (($r['edited_by'] ?? null) === null) ? 0 : (int)$r['edited_by'];
        $render['links_text'] = !$system && $authorId > 0 && antispamWrittenNew($db, $cfg, $authorId, $r['author_age_s'] ?? null);
        $out[] = [
            'id'          => (int)$r['id'],
            'user'        => $authorName !== '' ? $authorName : $siteName,
            'user_id'     => $authorName !== '' ? $authorId : 0,
            'avatar'      => ($system || $authorName === '')
                ? $siteMark
                : userAvatarField(['username' => $authorName, 'avatar_sha' => $r['avatar_sha'] ?? null], 20, $base, $cfg),
            'time'        => $thisWeek ? userDisplayTime($ts, $tz, 'H:i') : $day,
            'at'          => $ts !== null ? userDisplayTime($ts, $tz, 'Y-m-d H:i:s P') : '',
            'ts'          => $ts,
            'day'         => $thisWeek ? userDisplayWeekday($ts, $tz) : '',
            'dow'         => $thisWeek ? userDisplayDow($ts, $tz) : 0,
            'html'        => shoutBodyHtml((string)$r['body'], $fmt, $cfg, $render),
            'own'         => $own,
            'system'      => $system,
            'pinned'      => ($r['pinned_at'] ?? null) !== null,
            'deletable'   => $deletable,
            'del_left'    => $delLeft,
            'editable'    => $editable,
            'edit_left'   => $editLeft,
            'edited'      => $editedTs !== null,
            'edited_mod'  => $editedTs !== null && $editedBy > 0 && $editedBy !== $authorId,
            'edited_at'   => $editedTs !== null ? userDisplayTime($editedTs, $tz, 'Y-m-d H:i:s P') : '',
            'mentions_me' => isset($mine[(int)$r['id']]) && !$isBlocked,
            'blocked'     => $isBlocked,
            'friend'      => !$system && $authorId > 0 && isset($pals[$authorId]),
            'can_report'  => !empty($reportFlags[(int)$r['id']]['can']),
            'reported'    => !empty($reportFlags[(int)$r['id']]['reported']),
        ];
    }
    return $out;
}

function shoutPinned(PDO $db, array $cfg, ?array $me): ?array
{
    try {
        $st = $db->prepare(SHOUT_ROW_SELECT . " WHERE s.deleted_at IS NULL AND s.pinned_at IS NOT NULL
                                                ORDER BY s.pinned_at DESC LIMIT 1");
        $st->execute();
        $raw = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return null;
    }
    $rows = shoutShape($db, $cfg, is_array($me) ? $me : [], $raw);
    return $rows ? $rows[0] : null;
}

function shoutPin(PDO $db, array $cfg, array $me, int $id, bool $on): array
{
    $meId = (int)($me['id'] ?? 0);
    if ($meId <= 0 || !userIdHasPermission($db, $cfg, $meId, 'shout.moderate')) {
        return ['ok' => false, 'error' => 'no_permission'];
    }
    $st = $db->prepare("SELECT id FROM shouts WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $st->execute([$id]);
    if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'not_found'];

    $changed = false;
    try {
        $db->beginTransaction();
        $st = $db->prepare("SELECT pinned_at IS NOT NULL FROM shouts WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
        $st->execute([$id]);
        $isPinned = (int)$st->fetchColumn() === 1;
        if ($on && !$isPinned) {
            $db->prepare("UPDATE shouts SET pinned_at = NULL, pinned_by = NULL WHERE pinned_at IS NOT NULL")->execute();
            $db->prepare("UPDATE shouts SET pinned_at = NOW(), pinned_by = ? WHERE id = ?")->execute([$meId, $id]);
            $changed = true;
        } elseif (!$on && $isPinned) {
            $db->prepare("UPDATE shouts SET pinned_at = NULL, pinned_by = NULL WHERE id = ?")->execute([$id]);
            $changed = true;
        }
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'error' => 'failed'];
    }
    if ($changed) {
        auditLog($db, 'shout.pin', ['target_type' => 'shout', 'target_id' => $id, 'say' => $on ? 'shout.pin' : 'shout.pin.off', 'with' => ['id' => $id]]);
    }
    $pinnedNow = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM shouts WHERE pinned_at IS NOT NULL AND deleted_at IS NULL")->fetchColumn();
    return ['ok' => true, 'error' => '', 'id' => $pinnedNow, 'changed' => $changed];
}

function shoutDelete(PDO $db, array $cfg, array $me, int $id, array $opts = []): array
{
    $meId = (int)($me['id'] ?? 0);
    $panel = ($opts['authority'] ?? '') === 'panel';
    if ($meId <= 0 && !$panel) return ['ok' => false, 'error' => 'no_permission'];
    $st = $db->prepare("SELECT s.id, s.user_id, s.is_system, u.username,
                               TIMESTAMPDIFF(SECOND, s.created_at, NOW()) AS age_s
                          FROM shouts s LEFT JOIN users u ON u.id = s.user_id
                         WHERE s.id = ? AND s.deleted_at IS NULL LIMIT 1");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['ok' => false, 'error' => 'not_found'];

    $own = empty($row['is_system']) && $row['user_id'] !== null && $meId > 0 && (int)$row['user_id'] === $meId;
    $mayModerate = $panel || userIdHasPermission($db, $cfg, $meId, 'shout.moderate');
    if (!$mayModerate && !($own && userIdHasPermission($db, $cfg, $meId, 'shout.delete_own'))) {
        return ['ok' => false, 'error' => 'no_permission'];
    }
    if (!$mayModerate) {
        $win = shoutDeleteOwnMinutes($cfg) * 60;
        if ($win > 0 && (int)$row['age_s'] >= $win) return ['ok' => false, 'error' => 'too_late'];
    }
    $db->prepare("UPDATE shouts SET deleted_by = ?, deleted_at = NOW() WHERE id = ? AND deleted_at IS NULL")
       ->execute([$meId > 0 ? $meId : null, $id]);
    if (!$own && ($opts['log'] ?? true) !== false) {
        auditLog($db, 'shout.delete', ['target_type' => 'shout', 'target_id' => $id, 'with' => ['id' => $id, 'name' => (string)($row['username'] ?? '?')], 'detail' => ['author_id' => (int)$row['user_id']]]);
    }
    return ['ok' => true, 'error' => ''];
}

function shoutEditRow(PDO $db, int $id): ?array
{
    if ($id <= 0) return null;
    $st = $db->prepare("SELECT s.id, s.user_id, s.body, s.body_format, s.is_system, s.created_at, u.username,
                               TIMESTAMPDIFF(SECOND, s.created_at, NOW()) AS age_s
                          FROM shouts s LEFT JOIN users u ON u.id = s.user_id
                         WHERE s.id = ? AND s.deleted_at IS NULL LIMIT 1");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function shoutEditRight(PDO $db, array $cfg, int $meId, array $row): string
{
    if ($meId <= 0 || !empty($row['is_system'])) return 'no_permission';
    if (userIdHasPermission($db, $cfg, $meId, 'shout.edit_any')) return '';
    $own = $row['user_id'] !== null && (int)$row['user_id'] === $meId;
    if (!$own || !userIdHasPermission($db, $cfg, $meId, 'shout.edit_own')) return 'no_permission';
    $win = shoutEditMinutes($cfg) * 60;
    if ($win <= 0) return 'no_permission';
    return (int)$row['age_s'] < $win ? '' : 'too_late';
}

function shoutEditSource(PDO $db, array $cfg, array $me, int $id): array
{
    $gate = shoutMayPost($db, $cfg, $me);
    if (!$gate['ok']) return ['ok' => false, 'error' => $gate['reason'], 'until' => $gate['until']];
    $row = shoutEditRow($db, $id);
    if (!$row) return ['ok' => false, 'error' => 'not_found'];
    $meId = (int)$me['id'];
    $why = shoutEditRight($db, $cfg, $meId, $row);
    if ($why !== '') return ['ok' => false, 'error' => $why];
    $left = 0;
    if (!userIdHasPermission($db, $cfg, $meId, 'shout.edit_any')) {
        $left = max(0, shoutEditMinutes($cfg) * 60 - (int)$row['age_s']);
    }
    return ['ok' => true, 'error' => '', 'id' => (int)$row['id'], 'body' => (string)$row['body'],
            'format' => (string)$row['body_format'], 'left' => $left];
}

function shoutSyncMentions(PDO $db, int $shoutId, string $body, int $authorId): array
{
    $want = shoutParseMentions($db, $body, $authorId);
    $st = $db->prepare("SELECT user_id FROM shout_mentions WHERE shout_id = ?");
    $st->execute([$shoutId]);
    $have = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $add = array_values(array_diff($want, $have));
    $drop = array_values(array_diff($have, $want));
    if ($add) {
        $ins = $db->prepare("INSERT IGNORE INTO shout_mentions (shout_id, user_id, late) VALUES (?, ?, 1)");
        foreach ($add as $uid) $ins->execute([$shoutId, $uid]);
    }
    if ($drop) {
        $in = implode(',', array_fill(0, count($drop), '?'));
        $db->prepare("DELETE FROM shout_mentions WHERE shout_id = ? AND user_id IN ($in)")
           ->execute(array_merge([$shoutId], $drop));
    }
    return ['added' => $add, 'dropped' => $drop];
}

function shoutEdit(PDO $db, array $cfg, array $me, int $id, string $body, string $ip = ''): array
{
    $gate = shoutMayPost($db, $cfg, $me);
    if (!$gate['ok']) return ['ok' => false, 'error' => $gate['reason'], 'until' => $gate['until'], 'row' => null];
    $meId = (int)$me['id'];

    $row = shoutEditRow($db, $id);
    if (!$row) return ['ok' => false, 'error' => 'not_found', 'row' => null];
    $why = shoutEditRight($db, $cfg, $meId, $row);
    if ($why !== '') return ['ok' => false, 'error' => $why, 'row' => null];

    $t = antispamCheck($db, $cfg, 'shout', antispamSubject($me, $ip), null, ['mode' => 'edit', 'edit_gap' => shoutFloodSeconds($cfg)]);
    if (!$t['ok']) {
        return ['ok' => false, 'error' => $t['kind'] === 'wait' ? 'flood' : 'antispam', 'retry_after' => (int)$t['seconds'],
                'antispam' => $t, 'row' => null];
    }
    $ticket = $t['ticket'];
    $refuse = function (array $r) use ($db, $ticket): array { antispamRelease($db, $ticket); return $r; };

    $body = writtenText($body);
    $max = shoutMaxChars($cfg);
    if (mb_strlen($body) > $max) return $refuse(['ok' => false, 'error' => 'too_long', 'limit' => $max, 'row' => null]);
    if (shoutDrawsNothing($cfg, $body, (string)$row['body_format'])) return $refuse(['ok' => false, 'error' => 'empty', 'row' => null]);
    $format = (string)$row['body_format'];
    $lost = (object)['n' => 0];
    $bad = shoutBodyProblem(['rt_lost' => $lost] + $cfg, $body, $format);
    if ($bad === null) $bad = imagesPlaceCheck($db, $cfg, 'shout', $body, $format, $me, (string)$row['body']);
    if ($bad !== null) return $refuse(['ok' => false, 'error' => 'invalid_body', 'detail' => $bad, 'row' => null]);

    $changed = $body !== (string)$row['body'];
    if (!$changed) antispamRelease($db, $ticket);
    if ($changed) {
        $st = $db->prepare("UPDATE shouts SET body = ?, edited_at = NOW(), edited_by = ? WHERE id = ? AND deleted_at IS NULL");
        $st->execute([$body, $meId, $id]);
        if ($st->rowCount() < 1) return $refuse(['ok' => false, 'error' => 'not_found', 'row' => null]);
        if (str_contains($body, '/i/') || str_contains((string)$row['body'], '/i/')) imagesRefsTouch($db, $cfg, 'shout', (string)$id);
        $authorId = $row['user_id'] === null ? 0 : (int)$row['user_id'];
        shoutSyncMentions($db, $id, $body, $authorId);
        if ($authorId !== $meId) {
            $wst = $db->prepare("SELECT edited_at FROM shouts WHERE id = ?");
            $wst->execute([$id]);
            $when = (string)($wst->fetchColumn() ?: '');
            auditLog($db, 'shout.edit', ['target_type' => 'shout', 'target_id' => $id, 'with' => ['id' => $id, 'name' => (string)($row['username'] ?? ('#' . $authorId))],
                'detail' => ['author_id' => $authorId, 'edited_at' => $when, 'said_at' => (string)$row['created_at']]]);
        }
    }

    $rows = shoutRows($db, $cfg, $me, 1, $id - 1);
    $out = ($rows && (int)$rows[0]['id'] === $id) ? $rows[0] : null;
    return ['ok' => true, 'error' => '', 'row' => $out, 'changed' => $changed, 'id' => $id, 'note' => richtextLostNote($lost)];
}

function shoutSeen(PDO $db, int $userId, int $id): void
{
    if ($userId <= 0 || $id <= 0) return;
    $db->prepare("UPDATE users SET shout_seen_id = GREATEST(shout_seen_id, ?) WHERE id = ?")->execute([$id, $userId]);
    try {
        $db->prepare("UPDATE shout_mentions SET late = 0 WHERE user_id = ? AND late = 1 AND shout_id <= ?")->execute([$userId, $id]);
    } catch (\Throwable $e) {
    }
}

function shoutFriendIds(PDO $db, int $meId): array
{
    if ($meId <= 0) return [];
    $st = $db->prepare("SELECT friend_id AS id FROM user_friends WHERE user_id = ? AND status = 'accepted'
                        UNION
                        SELECT user_id FROM user_friends WHERE friend_id = ? AND status = 'accepted'");
    $st->execute([$meId, $meId]);
    $ids = array_values(array_unique(array_filter(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), fn($v) => $v > 0)));
    sort($ids);
    return $ids;
}

function shoutCatchUpNew(PDO $db, int $meId): int
{
    $st = $db->prepare("SELECT COALESCE(MAX(s.id), 0) FROM shouts s
                         WHERE s.created_at < (SELECT u.created_at FROM users u WHERE u.id = ?)
                           AND (s.user_id IS NULL OR s.user_id <> ?)");
    $st->execute([$meId, $meId]);
    $mark = (int)($st->fetchColumn() ?: 0);
    if ($mark > 0) {
        $db->prepare("UPDATE users SET shout_seen_id = GREATEST(shout_seen_id, ?) WHERE id = ?")->execute([$mark, $meId]);
    }
    return $mark;
}

function shoutUnreadCounts(PDO $db, array $cfg, array $me): array
{
    $zero = ['shout' => 0, 'shout_friend' => 0, 'mention' => 0];
    $meId = (int)($me['id'] ?? 0);
    if ($meId <= 0 || !shoutEnabled($cfg)) return $zero;
    $seen = array_key_exists('shout_seen_id', $me) ? (int)$me['shout_seen_id'] : null;
    try {
        if ($seen === null) {
            $st = $db->prepare("SELECT shout_seen_id FROM users WHERE id = ?");
            $st->execute([$meId]);
            $seen = (int)($st->fetchColumn() ?: 0);
        }
        if ($seen === 0) $seen = shoutCatchUpNew($db, $meId);
        $friends = shoutFriendIds($db, $meId);
        $isFriend = $friends ? 's.user_id IN (' . implode(',', $friends) . ')' : '0';
        $blocked = blockedBy($db, $meId);
        $counts = 's.deleted_at IS NULL AND s.is_system = 0 AND s.user_id <> ?' . ($blocked ? ' AND s.user_id NOT IN (' . implode(',', $blocked) . ')' : '');
        $st = $db->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM($isFriend), 0) AS friends,
                    COALESCE(SUM(EXISTS(SELECT 1 FROM shout_mentions m WHERE m.shout_id = s.id AND m.user_id = ?)), 0) AS mentions
               FROM shouts s
              WHERE s.id > ? AND $counts");
        $st->execute([$meId, $seen, $meId]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out = ['shout' => (int)($r['total'] ?? 0), 'shout_friend' => (int)($r['friends'] ?? 0),
                'mention' => (int)($r['mentions'] ?? 0)];
    } catch (\Throwable $e) {
        return $zero;
    }
    try {
        $st = $db->prepare(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM($isFriend), 0) AS friends
               FROM shout_mentions m JOIN shouts s ON s.id = m.shout_id
              WHERE m.user_id = ? AND m.late = 1 AND m.shout_id <= ? AND $counts");
        $st->execute([$meId, $seen, $meId]);
        $late = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $n = (int)($late['total'] ?? 0);
        $out['shout'] += $n;
        $out['mention'] += $n;
        $out['shout_friend'] += (int)($late['friends'] ?? 0);
    } catch (\Throwable $e) {
    }
    return $out;
}

const SHOUT_PRUNE_BATCH = 1000;
const SHOUT_NOT_PINNED = "(pinned_at IS NULL OR deleted_at IS NOT NULL)";

function shoutDeleteIds(PDO $db, array $ids): int
{
    if (!$ids) return 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $db->prepare("DELETE FROM shout_mentions WHERE shout_id IN ($in)")->execute($ids);
    $st = $db->prepare("DELETE FROM shouts WHERE id IN ($in)");
    $st->execute($ids);
    return $st->rowCount();
}

function shoutPrune(PDO $db, array $cfg): array
{
    $out = ['by_age' => 0, 'by_count' => 0];
    try {
        $days = shoutKeepDays($cfg);
        $st = $db->prepare("SELECT id FROM shouts WHERE created_at < (NOW() - INTERVAL ? DAY) AND " . SHOUT_NOT_PINNED . " ORDER BY id ASC LIMIT " . SHOUT_PRUNE_BATCH);
        $st->execute([$days]);
        $out['by_age'] = shoutDeleteIds($db, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));

        $keep = shoutKeepRows($cfg);
        $cut = (int)($db->query("SELECT id FROM shouts ORDER BY id DESC LIMIT 1 OFFSET " . $keep)->fetchColumn() ?: 0);
        if ($cut > 0) {
            $st = $db->prepare("SELECT id FROM shouts WHERE id <= ? AND " . SHOUT_NOT_PINNED . " ORDER BY id ASC LIMIT " . SHOUT_PRUNE_BATCH);
            $st->execute([$cut]);
            $out['by_count'] = shoutDeleteIds($db, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
        }
    } catch (\Throwable $e) {
        return $out;
    }
    return $out;
}

function shoutPurge(PDO $db, array $cfg, ?int $olderThanDays): array
{
    $gone = 0;
    try {
        if ($olderThanDays === null) {
            $db->exec("DELETE FROM shout_mentions");
            return ['deleted' => (int)$db->exec("DELETE FROM shouts"), 'ok' => true];
        }
        $days = max(0, min(3650, $olderThanDays));
        while (true) {
            $st = $db->prepare("SELECT id FROM shouts WHERE created_at < (NOW() - INTERVAL ? DAY) ORDER BY id ASC LIMIT " . SHOUT_PRUNE_BATCH);
            $st->execute([$days]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            if (!$ids) return ['deleted' => $gone, 'ok' => true];
            $gone += shoutDeleteIds($db, $ids);
        }
    } catch (\Throwable $e) {
        error_log('[shoutbox] purge: ' . $e->getMessage());
        return ['deleted' => $gone, 'ok' => false];
    }
}
