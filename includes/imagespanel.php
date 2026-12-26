<?php

const IMAGES_PANEL_PER_PAGE = 48;
const IMAGES_USED_MAX = 50;

function imagesPanelMaySee(PDO $db, array $cfg, int $id): bool
{
    $any = panelCan($db, $cfg, 'panel.whitelist.content') || panelCan($db, $cfg, 'panel.images.view');
    if ($any && !imagesOnlyInMessages($db, $id)) return true;
    return (panelCan($db, $cfg, 'panel.messages.view') && imagesInReportedMessage($db, $cfg, $id)) || (panelCan($db, $cfg, 'panel.reports.images.view') && imagesReportOpen($db, $id));
}

function imagesInReportedMessage(PDO $db, array $cfg, int $id): bool
{
    $st = $db->prepare("SELECT src_key FROM image_refs WHERE image_id = ? AND src = 'pm' LIMIT 200");
    $st->execute([$id]);
    $keys = implode(',', array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
    $not = implode(',', array_map('intval', reportShieldedAuthors($db, $cfg))) ?: '0';
    return $db->query("SELECT 1 FROM message_reports WHERE (message_id IN ($keys) OR context_id IN ($keys)) AND reported_user_id NOT IN ($not) LIMIT 1")->fetchColumn() !== false;
}

function imagesOnlyInMessages(PDO $db, int $id): bool
{
    $st = $db->prepare("SELECT COALESCE(MIN(src = 'pm'), 0) FROM image_refs WHERE image_id = ?");
    $st->execute([$id]);
    return (int)$st->fetchColumn() === 1;
}

function imagesReportOpen(PDO $db, int $id): bool
{
    $st = $db->prepare("SELECT 1 FROM content_reports WHERE kind = 'image' AND target_id = ? AND status = 'open' LIMIT 1");
    $st->execute([$id]);
    return $st->fetchColumn() !== false;
}

function imagesPanelSummary(PDO $db): array
{
    $r = $db->query("SELECT COUNT(*) AS n, COALESCE(SUM(public_at IS NOT NULL), 0) AS pub, COALESCE(SUM(source = 'copy'), 0) AS copies FROM images")->fetch(PDO::FETCH_ASSOC) ?: [];
    $bytes = (int)$db->query("SELECT COALESCE(SUM(bytes), 0) FROM image_blobs")->fetchColumn();
    $queue = ['pending' => 0, 'failed' => 0, 'done' => 0, 'ignored' => 0];
    try {
        foreach ($db->query("SELECT status, COUNT(*) AS n FROM image_remote GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $queue[(string)$x['status']] = (int)$x['n'];
        }
    } catch (\Throwable $e) {
        $queue = ['pending' => 0, 'failed' => 0, 'done' => 0, 'ignored' => 0];
    }
    return ['images' => (int)($r['n'] ?? 0), 'public' => (int)($r['pub'] ?? 0), 'copies' => (int)($r['copies'] ?? 0),
            'bytes' => $bytes, 'queue' => $queue];
}

function imagesPanelRowOut(array $cfg, array $r, bool $messages): array
{
    $private = !empty($r['only_pm']) && !$messages;
    return ($private ? ['url' => '', 'thumb_url' => '', 'full_url' => '', 'name' => ''] : []) + imagesRowOut($cfg, $r) + [
        'locked' => $private,
        'user_id' => $r['user_id'] === null ? null : (int)$r['user_id'],
        'user' => $r['username'] !== null ? (string)$r['username'] : '',
        'source' => (string)$r['source'],
        'source_url' => (string)($r['source_url'] ?? ''),
        'public_at' => $r['public_at'] !== null ? (string)$r['public_at'] : '',
    ];
}

function imagesPanelList(PDO $db, array $cfg, array $q): array
{
    imagesRefsEnsure($db, $cfg);
    $where = [];
    $args = [];
    $state = strInput($q, 'state');
    if ($state === 'public') $where[] = 'i.public_at IS NOT NULL';
    elseif ($state === 'private') $where[] = 'i.public_at IS NULL';
    elseif ($state === 'copied') $where[] = "i.source = 'copy'";
    elseif ($state === 'unused') $where[] = 'NOT EXISTS (SELECT 1 FROM image_refs r WHERE r.image_id = i.id)';
    elseif ($state === 'removal') $where[] = 'i.removal_at IS NOT NULL';
    $find = trim(mb_substr(strInput($q, 'q'), 0, 120));
    if ($find !== '') {
        if (preg_match('/^#?(\d{1,10})$/', $find, $m)) {
            $where[] = 'i.id = ?';
            $args[] = (int)$m[1];
        } else {
            $where[] = '(u.username LIKE ? OR i.name LIKE ? OR i.source_url LIKE ?)';
            $like = '%' . likeEscape($find) . '%';
            array_push($args, $like, $like, $like);
        }
    }
    $where = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $orderBy = ['old' => ' ORDER BY i.id ASC', 'big' => ' ORDER BY b.bytes DESC, i.id DESC'][strInput($q, 'sort')] ?? ' ORDER BY i.id DESC';
    $st = $db->prepare("SELECT COUNT(*) FROM images i JOIN image_blobs b ON b.sha256 = i.blob_sha LEFT JOIN users u ON u.id = i.user_id" . $where);
    $st->execute($args);
    $total = (int)$st->fetchColumn();
    $per = (int)($q['per'] ?? 0);
    $per = $per > 0 ? max(12, min(120, $per)) : IMAGES_PANEL_PER_PAGE;
    $pages = max(1, (int)ceil($total / $per));
    if (isset($q['offset']) && is_numeric($q['offset'])) {
        $offset = max(0, min((int)$q['offset'], max(0, $total - 1)));
        $offset -= $offset % $per;
    } else {
        $offset = (max(1, min((int)($q['page'] ?? 1), $pages)) - 1) * $per;
    }
    $page = intdiv($offset, $per) + 1;
    $sql = "SELECT i.id, i.user_id, i.blob_sha, i.name, i.source, i.source_url, i.created_at, i.public_at, i.checked_at, i.removal_at,
                   EXISTS (SELECT 1 FROM image_refs r WHERE r.image_id = i.id) AS used,
                   (SELECT MIN(r.src = 'pm') FROM image_refs r WHERE r.image_id = i.id) AS only_pm,
                   b.mime, b.animated, b.w, b.h, b.full_w, b.full_h, b.bytes, u.username
              FROM images i JOIN image_blobs b ON b.sha256 = i.blob_sha LEFT JOIN users u ON u.id = i.user_id" . $where . $orderBy . " LIMIT ? OFFSET ?";
    $st = $db->prepare($sql);
    $k = 1;
    foreach ($args as $a) $st->bindValue($k++, $a, is_int($a) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->bindValue($k++, $per, PDO::PARAM_INT);
    $st->bindValue($k, $offset, PDO::PARAM_INT);
    $st->execute();
    $messages = panelCan($db, $cfg, 'panel.messages.view');
    $rows = array_map(fn($r) => imagesPanelRowOut($cfg, $r, $messages), $st->fetchAll(PDO::FETCH_ASSOC));
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $per, 'offset' => $offset];
}

function imagesWhereUsed(PDO $db, int $id): array
{
    if ($id <= 0) return [];
    $out = [];
    foreach (imagesRefsWhere($db, $id, IMAGES_USED_MAX) as $r) {
        $src = (string)$r['src'];
        $key = (string)$r['src_key'];
        try {
            if ($src === 'page') {
                [$page, $lang] = array_pad(explode("\t", $key, 3), 2, '');
                $state = imagesRefState($db, 'page', $key);
                if (!$state['exists']) continue;
                $out[] = ['kind' => 'page', 'id' => 0, 'hash' => '', 'page' => $page, 'lang' => $lang, 'state' => $state['state'] === 'published' ? 'enabled' : 'disabled'];
                continue;
            }
            if (in_array($src, IMAGES_PLACE_SOURCES, true)) {
                $s = imagesPlaceRefState($db, $src, (int)$key);
                if (!$s['exists']) continue;
                $out[] = ['kind' => $src, 'id' => (int)$key, 'hash' => '', 'state' => $s['state']];
                continue;
            }
            $sql = match ($src) {
                'wl'   => "SELECT info_hash, content_status AS state FROM whitelist WHERE id = ?",
                'idx'  => "SELECT info_hash, content_status AS state FROM hash_content WHERE id = ?",
                'edit' => "SELECT info_hash, status AS state FROM wl_content_edits WHERE id = ?",
                default => "SELECT info_hash, status AS state FROM hash_comments WHERE id = ?",
            };
            $st = $db->prepare($sql);
            $st->execute([(int)$key]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) continue;
            $kind = match ($src) { 'wl', 'idx' => 'description', 'edit' => 'proposal', default => 'comment' };
            $out[] = ['kind' => $kind, 'id' => (int)$key, 'hash' => (string)$row['info_hash'], 'state' => (string)$row['state']];
        } catch (\Throwable $e) {
            continue;
        }
    }
    return $out;
}

/** @return array{ok: bool, left: int} */
function imagesPanelDelete(PDO $db, int $id, ?array $cfg = null): array
{
    $row = imagesRow($db, $id);
    if ($row === null) return ['ok' => false, 'left' => 0];
    $cfg = imagesRefsCfg($db, $cfg);
    $st = $db->prepare("SELECT url_sha, url FROM image_remote WHERE image_id = ?");
    $st->execute([$id]);
    $back = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($back) {
        $db->prepare("UPDATE image_remote SET status = 'ignored', error = 'removed', image_id = NULL WHERE image_id = ?")->execute([$id]);
        $to = (string)reset($back);
        $left = 0;
        foreach (imagesRefsWhere($db, $id) as $r) {
            try {
                $text = imagesRefsTextOf($db, (string)$r['src'], (string)$r['src_key']);
                if ($text === null) continue;
                $new = $text;
                foreach (imagesUrlsIn($text) as $u) {
                    if ((imagesOwn($cfg, $u)['id'] ?? 0) === $id) $new = str_replace([$u . '?full=1', $u], $to, $new);
                }
                if ($new !== $text && !imagesRefsWrite($db, (string)$r['src'], (string)$r['src_key'], $text, $new, $cfg)) $left++;
            } catch (\Throwable $e) {
                error_log('[images] write back before delete of ' . $id . ': ' . $e->getMessage());
                $left++;
            }
        }
        if ($left > 0) {
            $undo = $db->prepare("UPDATE image_remote SET status = 'done', error = '', image_id = ? WHERE url_sha = ?");
            foreach (array_keys($back) as $sha) $undo->execute([$id, $sha]);
            return ['ok' => false, 'left' => $left];
        }
    }
    return ['ok' => imagesDelete($db, $id), 'left' => 0];
}

function imagesModerationRemove(PDO $db, array $cfg, int $id, bool $block, string $by): array
{
    $row = imagesRow($db, $id);
    if ($row === null) return ['ok' => false, 'error' => 'gone'];
    $ids = [$id];
    if ($block) {
        $st = $db->prepare("SELECT id FROM images WHERE blob_sha = ? AND id <> ? ORDER BY id");
        $st->execute([(string)$row['blob_sha'], $id]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $other) $ids[] = (int)$other;
    }
    $ins = $db->prepare("INSERT INTO image_removals (image_id, blob_sha, user_id, source, name, mime, w, h, full_w, full_h, blocked, removed_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE blocked = GREATEST(blocked, VALUES(blocked)), removed_by = VALUES(removed_by), removed_at = NOW()");
    $done = [];
    foreach ($ids as $one) {
        $r = $one === $id ? $row : imagesRow($db, $one);
        if ($r === null) continue;
        $ins->execute([$one, (string)$r['blob_sha'], $r['user_id'] !== null ? (int)$r['user_id'] : null, (string)$r['source'] === 'copy' ? 'copy' : 'upload',
                       (string)$r['name'], (string)$r['mime'], (int)$r['w'], (int)$r['h'], (int)$r['full_w'], (int)$r['full_h'], $block ? 1 : 0, mb_substr($by, 0, 64)]);
        $db->prepare("UPDATE image_remote SET status = 'ignored', error = 'moderation' WHERE image_id = ?")->execute([$one]);
        thumbsForget($db, $one);
        $map = [];
        foreach ([['w', 'h'], ['full_w', 'full_h']] as [$a, $b]) {
            $from = imagesUrl($cfg, $one, (int)$r[$a], (int)$r[$b], imagesExt($r));
            $to = imagesUrl($cfg, $one, (int)$r[$a], (int)$r[$b], imagesRemovedExt($r));
            $map[$from . '?full=1'] = $to . '?full=1';
            $map[$from] = $to;
        }
        $refs = $db->prepare("SELECT src, src_key FROM image_refs WHERE image_id = ?");
        $refs->execute([$one]);
        foreach ($refs->fetchAll(PDO::FETCH_ASSOC) as $ref) {
            $text = imagesRefsTextOf($db, (string)$ref['src'], (string)$ref['src_key']);
            if ($text === null) continue;
            $next = $text;
            foreach ($map as $from => $to) $next = imagesReplaceUrl($next, $from, $to);
            if ($next !== $text) imagesRefsWrite($db, (string)$ref['src'], (string)$ref['src_key'], $text, $next, $cfg);
        }
        imagesDelete($db, $one);
        $done[] = $one;
    }
    return ['ok' => true, 'removed' => $done, 'blocked' => $block];
}
