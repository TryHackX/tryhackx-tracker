<?php
if (!indexEnabled($cfg) || ($cfg['index_search_enabled'] ?? '1') !== '1') {
    jsonResponse(['error' => __('api.index.search_unavailable')], 404);
}
if (!userCan($db, $cfg, 'index.browse')) {
    jsonResponse(['error' => __('api.index.search_access_required')], 403);
}

$hash = strtolower(trim(strInput($_GET, 'hash')));

if ($_SERVER['REQUEST_METHOD'] === 'GET' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
if (!preg_match('/^[0-9a-f]{40}$/', $hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);

$canWl = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
[$idx, $wl] = indexInfoRows($db, $cfg, $hash, $canWl);
if (!$idx && !$wl) jsonResponse(['error' => __('api.index.not_found_dot')], 404);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    if ((string)($input['op'] ?? '') !== 'refresh') jsonResponse(['error' => __('api.common.unknown_op')], 400);
    if (($cfg['search_allow_sl_refresh'] ?? '0') !== '1') {
        jsonResponse(['error' => __('api.index.refresh_disabled')], 403);
    }
    requireCsrf($input['csrf_token'] ?? null);
    $cool = max(10, min(3600, (int)($cfg['search_sl_refresh_seconds'] ?? 120) ?: 120));
    $stamp = sys_get_temp_dir() . '/idx_sl_' . $hash . '.stamp';
    $age = is_file($stamp) ? (time() - (int)@filemtime($stamp)) : PHP_INT_MAX;
    if ($age < $cool) {
        $last = json_decode((string)@file_get_contents($stamp), true);
        if (is_array($last) && isset($last['seeders'], $last['leechers'], $last['completed'])) {
            jsonResponse(['success' => true, 'cached' => true, 'seeders' => (int)$last['seeders'],
                          'leechers' => (int)$last['leechers'], 'completed' => (int)$last['completed'],
                          'message' => __('api.index.refreshed_shared', ['s' => $age])]);
        }
        jsonResponse(['error' => __('api.index.just_refreshed', ['s' => $cool - $age]),
                      'retry_after' => $cool - $age], 429);
    }
    if (!rateLimitAllow('sl_refresh', ipBucket(getClientIp($cfg)), max(0, (int)($cfg['rate_limit_sl_refresh'] ?? 30)))) {
        jsonResponse(['error' => __('api.index.refresh_rate_limited')], 429);
    }
    @file_put_contents($stamp, '');
    $sl = scrapeOpenTracker($db, $cfg, ['info_hash' => $hash] + ($wl ? ['id' => (int)$wl['id']] : []), true);
    if (!is_array($sl)) jsonResponse(['error' => __('api.index.tracker_no_answer_2')], 502);
    indexSwarmStore($db, [$hash => $sl]);
    @file_put_contents($stamp, json_encode(['seeders' => (int)$sl['seeders'], 'leechers' => (int)$sl['leechers'], 'completed' => (int)$sl['completed']]));
    jsonResponse(['success' => true, 'seeders' => (int)$sl['seeders'],
                  'leechers' => (int)$sl['leechers'], 'completed' => (int)$sl['completed'],
                  'message' => __('api.index.refreshed')]);
}

$canContent = userCan($db, $cfg, 'content.view') && (richtextViewerSignedIn($db) || !forumDescMembersOnly($db, $hash));
$content = richtextContentFor($db, $cfg, $hash);
if (($content['kind'] ?? null) === 'wl' && !$wl) {
    $content = ['source_url' => null, 'source_trusted' => false, 'description_html' => '', 'content_status' => 'none',
                'kind' => null, 'author' => null, 'author_id' => null, 'author_avatar' => '', 'credits' => []];
}
$hasWords = ($content['content_status'] ?? 'none') === 'approved'
         && (($content['description_html'] ?? '') !== '' || ($content['source_url'] ?? null) !== null);
$sourceUrl  = $canContent ? ($content['source_url'] ?? null) : null;
$sourceAuto = false;
$descHtml   = $canContent ? (string)($content['description_html'] ?? '') : '';

if ($canContent && $sourceUrl === null && $wl && !(int)$wl['banned']) {
    $auto = richtextAutoSourceUrl($wl['source_ref'] ?? null, $cfg);
    if ($auto !== null) { $sourceUrl = $auto; $sourceAuto = true; }
}

$rec = contentRecordFor($db, $hash);
if ($rec !== null && $rec['kind'] === 'wl' && !$wl) $rec = null;
$me = usersEnabled($cfg) ? currentUser($db) : null;
$occupied = $rec !== null && contentOccupied($rec);
$canAdd = contentEnabled($cfg) && !$occupied && userCan($db, $cfg, 'content.submit')
       && (($rec !== null && !$rec['banned']) || ($idx && !$rec));
$canPropose = contentEnabled($cfg) && $occupied && !$rec['banned'] && userCan($db, $cfg, 'content.propose')
           && max(0, min(50, (int)($cfg['wl_edit_max_pending'] ?? 3))) > 0;
$mine = null; $mineNote = null;
if ($me !== null && $rec !== null && $rec['content_user_id'] === (int)$me['id']
    && in_array($rec['content_status'], ['pending', 'rejected'], true)) {
    $mine = $rec['content_status'];
    $mineNote = $rec['content_rejected_note'];
}
$meId = $me !== null ? (int)$me['id'] : 0;
$canEdit = $canPropose && $meId > 0 && $rec !== null && $rec['content_status'] === 'approved'
        && userIdHasPermission($db, $cfg, $meId, 'content.propose') && userIdHasPermission($db, $cfg, $meId, 'content.view');
$deleteRight = contentDeleteRight($db, $cfg, $rec, $me);
$reportFlags = ($canContent && $hasWords)
    ? contentReportDescFlags($db, $cfg, $me, $hash, $rec) : ['can' => false, 'reported' => false];
$forumDesc = ($canContent && $rec !== null && $rec['kind'] === 'wl')
    ? forumDescInfo($db, $cfg, $hash, $rec, userCan($db, $cfg, 'panel.whitelist.content')) : null;
if ($forumDesc !== null) $forumDesc['at'] = userDisplayAt($forumDesc['at'], $me, $cfg);
$credits = $canContent ? array_values((array)($content['credits'] ?? [])) : [];
if ($forumDesc !== null && $forumDesc['author'] !== null && (!$credits || $credits[0]['kind'] !== 'first')) {
    array_unshift($credits, ['kind' => 'first', 'pct' => null, 'state' => 'forum', 'name' => $forumDesc['author'],
                             'avatar' => '', 'profile' => false, 'you' => false]);
}

$tagModerate = $me && userCan($db, $cfg, 'tags.moderate');
$tagEdit = ($me && tagsEnabled($cfg) && schemaReady($db) && ($tagModerate || userCan($db, $cfg, 'tags.add')))
    ? ['add' => userCan($db, $cfg, 'tags.add') || $tagModerate, 'create' => userCan($db, $cfg, 'tags.create'), 'moderate' => $tagModerate,
       'max' => tagsLimit($cfg, 'tags_name_max', 32, 2, 40)] : null;
$infoName = (string)($idx['name'] ?? ($wl['name'] ?? ''));
$versions = factsVersionsBy($db, $cfg, $hash, $infoName);
$infoFacts = factsChipsOn($cfg, 'info')
    ? tagsMergeChips(factsRowChips(($canContent && $hasWords) ? (factsChipsFor($db, [$hash], richtextViewerSignedIn($db))[strtolower($hash)] ?? null) : null, $infoName, $cfg, 'info'),
                     tagsForHashes($db, [$hash], $me ? (int)$me['id'] : null, $tagModerate)[strtolower($hash)] ?? null, $cfg) : null;
if ($tagEdit !== null && $tagEdit['add']) {
    $tagEdit['suggest'] = tagsSuggest($db, $hash, $infoName,
        ($canContent && $hasWords) ? html_entity_decode(strip_tags(str_replace('<', ' <', $descHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '',
        array_column($infoFacts['tags'] ?? [], 'id'));
    if (userCan($db, $cfg, 'tags.favourite')) {
        $tagHave = array_flip(array_column($infoFacts['tags'] ?? [], 'id'));
        $tagEdit['mine'] = array_values(array_filter(tagsFavChips($db, tagsFavList($db, (int)$me['id'])),
            fn($c) => $c['g'] !== 'g' && !isset($tagHave[$c['id']])));
    }
}

jsonResponse([
    'success'   => true,
    'info_hash' => $hash,
    'name'      => $idx['name'] ?? ($wl['name'] ?? null),
    'magnet'    => userCan($db, $cfg, 'index.magnet')
                   ? buildMagnet($hash, (string)($idx['name'] ?? ($wl['name'] ?? '')), $cfg) : null,
    'whitelisted' => $canWl ? (bool)$wl : null,
    'fav'         => (favEnabled($cfg) && ($meFav = currentUser($db)) && userCan($db, $cfg, 'favourites.use'))
                     ? favHas($db, (int)$meFav['id'], $hash) : null,
    'bell'        => $me !== null && userCan($db, $cfg, 'favourites.use') ? favBellState($db, $cfg, (int)$me['id'], favRowsFor($db, [$hash], $canWl)[0]) : null,
    'source_url'  => $sourceUrl,
    'source_trusted' => $sourceUrl ? richtextIsTrusted($sourceUrl, $cfg) : false,
    'source_auto'    => $sourceAuto,
    'source_auto_note' => $sourceAuto
        ? ((($wl['source'] ?? '') === 'forum') ? __('api.index.source_auto_forum') : __('api.index.source_auto_importer'))
        : null,
    'description_html' => $descHtml,
    'gallery' => ($canContent && $hasWords && thumbsOn($cfg, 'info')) ? thumbsGallery($db, $hash, richtextViewerSignedIn($db)) : [],
    'facts'            => $infoFacts,
    'versions'         => $versions !== null && factsVersionsFind($db, $versions, $hash, 1) ? ($versions[2] ? 'similar' : 'same') : null,
    'tag_edit'         => $tagEdit,
    'content_author'    => $canContent ? ($content['author'] ?? null) : null,
    'content_author_avatar' => ($canContent && ($content['author'] ?? null) !== null) ? (string)($content['author_avatar'] ?? '') : '',
    'content_author_profile' => profilesEnabled($cfg),
    'content_credits'   => $credits,
    'content_forum'     => $forumDesc,
    'content_hidden'    => !$canContent && $hasWords,
    'content_mine'      => $mine,
    'content_mine_note' => $mineNote,
    'can_content_submit'  => $canAdd,
    'can_content_propose' => $canPropose,
    'can_content_edit'    => $canEdit,
    'content_edit'        => $canEdit ? ['description' => (string)($rec['description'] ?? ''),
                                         'description_format' => (string)$rec['description_format'],
                                         'source_url' => (string)($rec['source_url'] ?? ''), 'base' => contentSha($rec)] : null,
    'can_content_delete'  => $deleteRight,
    'can_content_report'  => (bool)$reportFlags['can'],
    'content_reported'    => (bool)$reportFlags['reported'],
    'content_formats'   => richtextFormats($cfg),
    'content_max'       => richtextRecordLimits(['rt_record_limits' => forumDescLimits($db, $hash) ?? []] + $cfg)['chars'],
    'stats' => [
        'first_seen'  => $idx['first_seen'] ?? ($wl['created_at'] ?? null),
        'last_seen'   => $idx['last_seen'] ?? null,
        'first_seen_time' => userDisplayAt($idx['first_seen'] ?? ($wl['created_at'] ?? null), $me, $cfg),
        'last_seen_time'  => userDisplayAt($idx['last_seen'] ?? null, $me, $cfg),
        'seen_count'  => $idx ? (int)$idx['seen_count'] : null,
        'seeders'     => $idx ? (int)$idx['last_seeders'] : ($wl ? (int)$wl['scrape_seeders'] : null),
        'leechers'    => $idx ? (int)$idx['last_leechers'] : ($wl ? (int)$wl['scrape_leechers'] : null),
        'completed'   => $idx ? (int)$idx['last_completed'] : ($wl ? (int)$wl['scrape_completed'] : null),
        'peak_seeders' => $idx ? (int)$idx['peak_seeders'] : null,
        'total_size'  => $idx['total_size'] ?? ($wl['total_size'] ?? null),
        'files_count' => $idx['files_count'] ?? ($wl['files_count'] ?? null),
        'scraped_at'  => $wl['scraped_at'] ?? null,
    ],
    'row' => ['content_status' => (string)($wl['content_status'] ?? 'none')] + ($canContent ? ['desc' => indexDescFlags($db, [$hash], $wl !== null)[$hash] ?? 0] : []),
    'can_refresh' => ($cfg['search_allow_sl_refresh'] ?? '0') === '1',
    'can_files'   => userCan($db, $cfg, 'index.files'),
    'comments'    => commentPanelInfo($db, $cfg, $me, $hash),
    'torrent_report' => ($me && contentReportKindOn($cfg, 'torrent') && contentReportMayReport($db, $cfg, $me)
                         && ($reportable = contentReportTorrent($db, $hash)) !== null && !$reportable['banned'])
                        ? ['reported' => contentReportOpenBy($db, 'torrent', 0, $hash, (int)$me['id'])] : null,
    'wl_request'  => ($wlReq = wlReqState($db, $cfg, $hash, $me)) !== null
                     ? $wlReq + ['again_time' => userDisplayAt($wlReq['again'], $me, $cfg)] : null,
] + (repEnabled($cfg) ? repPanel($db, $cfg, $hash)
                      : ['rating' => null, 'rating_hist' => null, 'rated_at' => null, 'my_vote' => 0, 'can_vote' => false, 'vote_refusal' => null]));
