<?php

const CONTENT_REPORT_KINDS = [
    'comment'     => ['right' => 'comments', 'id' => true, 'hash' => true, 'on' => 'commentsEnabled', 'target' => 'reportTargetComment', 'now' => 'reportNowComment', 'draw' => 'reportDrawComment', 'remove' => 'reportRemoveComment',
                      'link' => '?action=search&hash={hash}#comment-{id}', 'own' => 'own', 'icon' => 'bi-chat-left-text'],
    'description' => ['right' => 'descriptions', 'id' => false, 'hash' => true, 'on' => 'contentEnabled', 'target' => 'reportTargetDescription', 'now' => 'reportNowDescription', 'draw' => 'reportDrawDescription', 'remove' => 'reportRemoveDescription',
                      'link' => '?action=search&hash={hash}', 'own' => 'own', 'icon' => 'bi-card-text'],
    'shout'       => ['right' => 'shouts', 'id' => true, 'hash' => false, 'on' => 'shoutEnabled', 'target' => 'reportTargetShout', 'now' => 'reportNowShout', 'draw' => 'reportDrawShout', 'remove' => 'reportRemoveShout',
                      'link' => '{room}#shout-{id}', 'own' => 'own', 'icon' => 'bi-chat-left-dots'],
    'image'       => ['right' => 'images', 'id' => true, 'hash' => false, 'on' => 'usersEnabled', 'target' => 'reportTargetImage', 'now' => 'reportNowImage', 'draw' => null, 'remove' => 'reportRemoveImage',
                      'link' => '', 'own' => 'own_image', 'icon' => 'bi-image'],
    'torrent'     => ['right' => 'torrents', 'id' => false, 'hash' => true, 'on' => 'torrentReportsEnabled', 'target' => 'reportTargetTorrent', 'now' => 'reportNowTorrent', 'draw' => null, 'remove' => 'reportRemoveTorrent',
                      'link' => '?action=search&hash={hash}', 'own' => 'own_torrent', 'icon' => 'bi-flag'],
];

const CONTENT_REPORT_SNAPSHOT_BYTES = 60000;

function torrentReportsEnabled(array $cfg): bool { return ($cfg['torrent_reports_enabled'] ?? '0') === '1' && indexEnabled($cfg); }

function contentReportKindOn(array $cfg, string $kind): bool
{
    return usersEnabled($cfg) && isset(CONTENT_REPORT_KINDS[$kind]) && CONTENT_REPORT_KINDS[$kind]['on']($cfg);
}

function contentReportTorrent(PDO $db, string $hash): ?array
{
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return null;
    $st = $db->prepare("SELECT name, submitter_id, banned FROM whitelist WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    $w = $st->fetch(PDO::FETCH_ASSOC);
    if ($w) return ['name' => (string)($w['name'] ?? ''), 'owner' => $w['submitter_id'] !== null ? (int)$w['submitter_id'] : null, 'banned' => (int)$w['banned'] === 1];
    $st = $db->prepare("SELECT (SELECT name FROM index_hashes WHERE info_hash = ? LIMIT 1) AS name, EXISTS(SELECT 1 FROM banned_hashes WHERE info_hash = ?) AS banned,
                               (SELECT snapshot FROM content_reports WHERE kind = 'torrent' AND info_hash = ? ORDER BY id DESC LIMIT 1) AS said");
    $st->execute([$hash, $hash, $hash]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || ($r['name'] === null && (int)$r['banned'] !== 1)) return null;
    return ['name' => (string)($r['name'] ?? $r['said'] ?? ''), 'owner' => null, 'banned' => (int)$r['banned'] === 1];
}

function contentReportPerm(string $kind, string $what): string
{
    return 'panel.reports.' . (CONTENT_REPORT_KINDS[$kind]['right'] ?? 'none') . '.' . ($what === 'handle' ? 'handle' : 'view');
}

function contentReportWordsId(string $text): int
{
    return crc32(contentReportSnapshot($text));
}

function contentReportSnapshot(string $text): string
{
    return strlen($text) > CONTENT_REPORT_SNAPSHOT_BYTES ? rtrim(mb_strcut($text, 0, CONTENT_REPORT_SNAPSHOT_BYTES, 'UTF-8')) : $text;
}

function reportTargetComment(PDO $db, array $cfg, array $me, int $id, string $hash): ?array
{
    if ($id <= 0) return null;
    $row = commentRow($db, $id);
    if ($row === null || (string)$row['status'] !== 'visible') return null;
    if (!commentHashVisible($db, $cfg, $me, (string)$row['info_hash']) || !commentCan($db, $cfg, $me, 'comment.view')) return null;
    return ['target_id' => (int)$row['id'], 'info_hash' => (string)$row['info_hash'],
            'author_id' => $row['user_id'] !== null ? (int)$row['user_id'] : null,
            'text' => (string)$row['body'], 'format' => (string)$row['body_format']];
}

function reportTargetDescription(PDO $db, array $cfg, array $me, int $id, string $hash): ?array
{
    $hash = strtolower(trim($hash));
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return null;
    if (!commentHashVisible($db, $cfg, $me, $hash)) return null;
    if (!userIdHasPermission($db, $cfg, (int)$me['id'], 'content.view')) return null;
    $rec = contentRecordFor($db, $hash);
    if ($rec === null || !contentOccupied($rec) || ($rec['content_status'] ?? '') !== 'approved' || !empty($rec['banned'])) return null;
    if ($rec['kind'] === 'wl' && (!userIdHasPermission($db, $cfg, (int)$me['id'], 'whitelist.view') || ($cfg['index_search_include_whitelist'] ?? '1') !== '1')) return null;
    $text = (string)($rec['description'] ?? '');
    $format = (string)($rec['description_format'] ?? 'bbcode');
    if ($text === '') { $text = (string)($rec['source_url'] ?? ''); $format = 'plain'; }
    return ['target_id' => 0, 'info_hash' => $hash,
            'author_id' => $rec['content_user_id'] !== null ? (int)$rec['content_user_id'] : null,
            'text' => $text, 'format' => $format];
}

function reportTargetShout(PDO $db, array $cfg, array $me, int $id, string $hash): ?array
{
    if ($id <= 0 || !shoutEnabled($cfg) || !userIdHasPermission($db, $cfg, (int)$me['id'], 'shout.view')) return null;
    $st = $db->prepare("SELECT id, user_id, body, body_format, is_system FROM shouts WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || !empty($row['is_system'])) return null;
    return ['target_id' => (int)$row['id'], 'info_hash' => '',
            'author_id' => $row['user_id'] !== null ? (int)$row['user_id'] : null,
            'text' => (string)$row['body'], 'format' => (string)$row['body_format']];
}

function reportTargetImage(PDO $db, array $cfg, array $me, int $id, string $hash): ?array
{
    if ($id <= 0) return null;
    $row = imagesRow($db, $id);
    if ($row === null || !imagesIsPublic($db, $row)) return null;
    return ['target_id' => (int)$row['id'], 'info_hash' => '',
            'author_id' => $row['user_id'] !== null ? (int)$row['user_id'] : null,
            'text' => contentReportImageLine($cfg, $row), 'format' => 'plain'];
}

function reportTargetTorrent(PDO $db, array $cfg, array $me, int $id, string $hash): ?array
{
    $hash = strtolower(trim($hash));
    if (!commentHashVisible($db, $cfg, $me, $hash)) return null;
    $tr = contentReportTorrent($db, $hash);
    if ($tr === null || $tr['banned']) return null;
    return ['target_id' => 0, 'info_hash' => $hash, 'author_id' => $tr['owner'], 'text' => $tr['name'], 'format' => 'plain'];
}

function contentReportTargetFor(PDO $db, array $cfg, ?array $me, string $kind, int $id, string $hash): ?array
{
    if ((int)($me['id'] ?? 0) <= 0 || !isset(CONTENT_REPORT_KINDS[$kind])) return null;
    $target = CONTENT_REPORT_KINDS[$kind]['target']($db, $cfg, $me, $id, $hash);
    return $target === null ? null : ['kind' => $kind] + $target;
}

function contentReportImageLine(array $cfg, array $row): string
{
    $line = trim((string)$row['name']) !== '' ? (string)$row['name'] : '#' . (int)$row['id'];
    $line .= ' — ' . (int)$row['full_w'] . '×' . (int)$row['full_h'] . ', ' . max(1, (int)round((int)$row['bytes'] / 1024)) . ' KB';
    $line .= ' — ' . imagesUrl($cfg, (int)$row['id'], (int)$row['full_w'], (int)$row['full_h'], imagesExt($row));
    if ((string)$row['source'] === 'copy' && (string)($row['source_url'] ?? '') !== '') $line .= ' — ' . (string)$row['source_url'];
    return $line;
}

function contentReportImageHtml(array $now): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<a class="crep-img-link" href="' . $e((string)($now['full'] ?? '')) . '" target="_blank" rel="noopener">'
         . '<img class="crep-img" loading="lazy" referrerpolicy="no-referrer" alt="" src="' . $e((string)($now['thumb'] ?? '')) . '"></a>'
         . '<div class="crep-img-line">' . $e((string)($now['text'] ?? '')) . '</div>';
}

function reportNowComment(PDO $db, array $cfg, int $id, string $hash): array
{
    $row = commentRow($db, $id);
    $name = $hash !== '' ? commentTorrentName($db, $hash) : '';
    if ($row === null) return ['name' => $name];
    return ['exists' => (string)$row['status'] !== 'deleted', 'state' => (string)$row['status'], 'text' => (string)$row['body'],
            'format' => (string)$row['body_format'], 'author_id' => $row['user_id'] !== null ? (int)$row['user_id'] : null,
            'author' => (string)($row['username'] ?? ''), 'name' => $name, 'guest_tag' => (string)($row['guest_tag'] ?? ''),
            'delete_reason' => (string)($row['delete_reason'] ?? '')];
}

function reportNowDescription(PDO $db, array $cfg, int $id, string $hash): array
{
    $rec = contentRecordFor($db, $hash);
    $name = contentNameFor($db, $hash);
    if ($rec === null || !contentOccupied($rec)) return ['state' => 'none', 'name' => $name];
    $text = (string)($rec['description'] ?? '');
    $format = (string)($rec['description_format'] ?? 'bbcode');
    if ($text === '') { $text = (string)($rec['source_url'] ?? ''); $format = 'plain'; }
    $author = null;
    if ($rec['content_user_id'] !== null) {
        $u = userFindById($db, (int)$rec['content_user_id']);
        $author = $u ? (string)$u['username'] : null;
    }
    return ['exists' => true, 'state' => (string)$rec['content_status'], 'text' => $text, 'format' => $format,
            'author_id' => $rec['content_user_id'] !== null ? (int)$rec['content_user_id'] : null, 'author' => (string)($author ?? ''),
            'name' => $name, 'source_url' => (string)($rec['source_url'] ?? ''), 'banned' => !empty($rec['banned'])];
}

function reportNowShout(PDO $db, array $cfg, int $id, string $hash): array
{
    $st = $db->prepare("SELECT s.id, s.user_id, s.body, s.body_format, s.is_system, s.deleted_at, u.username,
                               TIMESTAMPDIFF(SECOND, u.created_at, COALESCE(s.edited_at, s.created_at)) AS author_age_s
                          FROM shouts s LEFT JOIN users u ON u.id = s.user_id WHERE s.id = ? LIMIT 1");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return [];
    return ['exists' => $row['deleted_at'] === null, 'state' => $row['deleted_at'] === null ? 'visible' : 'deleted',
            'text' => (string)$row['body'], 'format' => (string)$row['body_format'],
            'author_id' => $row['user_id'] !== null ? (int)$row['user_id'] : null, 'author' => (string)($row['username'] ?? ''), 'name' => '',
            'links' => !antispamWrittenNew($db, $cfg, (int)$row['user_id'], $row['author_age_s'])];
}

function reportNowImage(PDO $db, array $cfg, int $id, string $hash): array
{
    $row = imagesRow($db, $id);
    if ($row === null) {
        $rm = imagesRemoval($db, $id);
        if ($rm === null) return [];
        return ['state' => 'deleted', 'author_id' => $rm['user_id'] !== null ? (int)$rm['user_id'] : null, 'name' => (string)$rm['name'],
            'copy' => (string)$rm['source'] === 'copy', 'blocked' => (int)$rm['blocked'] === 1];
    }
    $u = $row['user_id'] !== null ? userFindById($db, (int)$row['user_id']) : null;
    return ['exists' => true, 'state' => 'visible', 'text' => contentReportImageLine($cfg, $row), 'format' => 'plain',
            'author_id' => $row['user_id'] !== null ? (int)$row['user_id'] : null, 'author' => $u ? (string)$u['username'] : '',
            'name' => (string)$row['name'], 'copy' => (string)$row['source'] === 'copy', 'blocked' => false,
            'thumb' => imagesUrl($cfg, (int)$row['id'], (int)$row['w'], (int)$row['h'], imagesExt($row)),
            'full' => imagesUrl($cfg, (int)$row['id'], (int)$row['full_w'], (int)$row['full_h'], imagesExt($row)),
            'places' => imagesWhereUsed($db, (int)$row['id'])];
}

function reportNowTorrent(PDO $db, array $cfg, int $id, string $hash): array
{
    $tr = contentReportTorrent($db, $hash);
    if ($tr === null) return [];
    $u = $tr['owner'] !== null ? userFindById($db, (int)$tr['owner']) : null;
    return ['exists' => !$tr['banned'], 'state' => $tr['banned'] ? 'banned' : 'visible', 'text' => $tr['name'], 'format' => 'plain',
            'author_id' => $tr['owner'], 'author' => $u ? (string)$u['username'] : '', 'name' => $tr['name']];
}

function contentReportCurrent(PDO $db, array $cfg, string $kind, int $targetId, string $hash): array
{
    return (isset(CONTENT_REPORT_KINDS[$kind]) ? CONTENT_REPORT_KINDS[$kind]['now']($db, $cfg, $targetId, $hash) : [])
         + ['exists' => false, 'state' => 'gone', 'text' => '', 'format' => 'plain', 'author_id' => null, 'author' => '', 'name' => ''];
}

function reportDrawComment(PDO $db, array $cfg, string $text, string $format, ?int $authorId, bool $links): string
{
    $ctx = commentRenderContext($db, $cfg, null, [$text]);
    $ctx['links'] = commentLinksOn($cfg) && ($authorId ?? 0) > 0;
    if (($authorId ?? 0) > 0) $ctx['images'] = commentImageView($db, $cfg);
    return commentRenderHtml($text, $format, $cfg, $ctx);
}

function reportDrawDescription(PDO $db, array $cfg, string $text, string $format, ?int $authorId, bool $links): string
{
    return $format === 'plain' ? reportDrawPlain($text) : richtextRenderIn('description', $db, $text, $format, $cfg, true);
}

function reportDrawShout(PDO $db, array $cfg, string $text, string $format, ?int $authorId, bool $links): string
{
    return shoutBodyHtml($text, $format, $cfg, ['links_text' => !$links] + shoutRenderContext($db, $cfg, [], [$text]));
}

function reportDrawPlain(string $text): string { return nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false); }

function contentReportRender(PDO $db, array $cfg, string $kind, string $text, string $format, ?int $authorId, bool $links = false): string
{
    if ($text === '') return '';
    $draw = CONTENT_REPORT_KINDS[$kind]['draw'] ?? null;
    try {
        return $draw === null ? reportDrawPlain($text) : $draw($db, $cfg, $text, $format, $authorId, $links);
    } catch (\Throwable $e) {
        error_log('[reports] a ' . $kind . ' could not be drawn: ' . $e->getMessage());
        return reportDrawPlain($text);
    }
}

function contentReportWhere(array $cfg, string $kind, int $targetId, string $hash): string
{
    $link = CONTENT_REPORT_KINDS[$kind]['link'] ?? '';
    if ($hash === '' && str_contains($link, '{hash}')) return '';
    return strtr($link, ['{hash}' => $hash, '{id}' => (string)$targetId, '{room}' => in_array(shoutPlacement($cfg), ['page', 'both'], true) ? '?action=' . shoutPageAction($cfg) : '?']);
}

/** @return array{status?: int, body?: array, out?: array, detail?: array} */
function reportRemoveComment(PDO $db, array $cfg, array $me, int $id, string $hash, array $how): array
{
    $row = commentRow($db, $id);
    if ($row === null) return contentReportPanelFail(409, 'gone');
    $why = $how['reason'] !== '' ? mb_substr((string)preg_replace('/\s+/u', ' ', $how['reason']), 0, 500, 'UTF-8') : 'after a report (#' . $how['report'] . ')';
    $r = commentDelete($db, $cfg, $me, $row, $why, ['notify' => false, 'authority' => 'panel', 'log' => false]);
    return empty($r['ok']) ? contentReportPanelFail((int)($r['status'] ?? 409), (string)($r['error'] ?? 'failed')) : [];
}

function reportRemoveDescription(PDO $db, array $cfg, array $me, int $id, string $hash, array $how): array
{
    $rec = contentRecordFor($db, $hash);
    if ($rec === null || !contentOccupied($rec)) return contentReportPanelFail(409, 'gone');
    contentDelete($db, $cfg, $rec, $me, 'any', ['notify' => false, 'log' => false]);
    return [];
}

function reportRemoveShout(PDO $db, array $cfg, array $me, int $id, string $hash, array $how): array
{
    $r = shoutDelete($db, $cfg, $me, $id, ['authority' => 'panel', 'log' => false]);
    if (!empty($r['ok'])) return [];
    return $r['error'] === 'not_found' ? contentReportPanelFail(409, 'gone') : contentReportPanelFail(403, (string)$r['error']);
}

function reportRemoveImage(PDO $db, array $cfg, array $me, int $id, string $hash, array $how): array
{
    $r = imagesModerationRemove($db, $cfg, $id, $how['block'], $me['username']);
    if (empty($r['ok'])) return contentReportPanelFail(409, 'gone');
    return ['out' => ['removed_images' => count($r['removed']), 'blocked' => (bool)$r['blocked']], 'detail' => ['images' => $r['removed'], 'blocked' => (bool)$r['blocked']]];
}

function reportRemoveTorrent(PDO $db, array $cfg, array $me, int $id, string $hash, array $how): array
{
    $ctx = ['source' => 'admin', 'reason' => mb_substr('Torrent report #' . $how['report'] . ($how['reason'] !== '' ? ': ' . $how['reason'] : ''), 0, 255)];
    $r = trackerBlockHashes($db, $cfg, [$hash], $ctx);
    if (!$r['ok']) return contentReportPanelFail(409, 'failed', ['message' => $r['problem']]);
    return ['out' => ['banned' => true] + ($r['warning'] !== null ? ['warning_text' => $r['warning']] : [])];
}
