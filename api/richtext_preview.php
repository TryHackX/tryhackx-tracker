<?php
$input = readJsonBody();

requireCsrf($input['csrf_token'] ?? null);

$for = in_array($input['for'] ?? '', ['message', 'shout', 'list', 'comment'], true) ? (string)$input['for'] : 'description';
if ($for === 'comment') {
    if (!commentsEnabled($cfg)) jsonResponse(['error' => 'disabled'], 404);
    if (!commentMayPost($db, $cfg, currentUser($db))['ok']) jsonResponse(['error' => __('api.content.access_required')], 403);
} elseif ($for === 'list') {
    if (!listsEnabled($cfg)) jsonResponse(['error' => 'lists_disabled'], 404);
    if (!currentUser($db) || !userCan($db, $cfg, 'lists.use')) jsonResponse(['error' => __('api.content.access_required')], 403);
} elseif ($for === 'message') {
    if (!pmEnabled($cfg)) jsonResponse(['error' => 'pm_disabled'], 404);
    if (!userCan($db, $cfg, 'pm.send')) jsonResponse(['error' => __('api.content.access_required')], 403);
} elseif ($for === 'shout') {
    if (!shoutEnabled($cfg)) jsonResponse(['error' => 'disabled'], 404);
    if (!userCan($db, $cfg, 'shout.post')) jsonResponse(['error' => __('api.content.access_required')], 403);
} else {
    if (($cfg['wl_allow_description'] ?? '0') !== '1') {
        jsonResponse(['error' => __('api.content.descriptions_disabled')], 404);
    }
    if (!userCan($db, $cfg, 'content.submit') && !userCan($db, $cfg, 'content.propose')) {
        jsonResponse(['error' => __('api.content.access_required')], 403);
    }
}

session_write_close();
$me = currentUser($db);
$text = (string)($input['text'] ?? '');
$fmt  = (string)($input['format'] ?? 'bbcode');

$perMin = max(5, min(300, (int)($cfg['rate_limit_preview'] ?? 30) ?: 30));
if (!rateLimitAllow('rtpreview', ipBucket(getClientIp($cfg)), $perMin, 60, intdiv(mb_strlen($text), 20000) + 1)) {
    jsonResponse(['error' => __('api.content.too_many_previews')], 429);
}

if ($for === 'comment') {
    $clean = writtenText($text);
    $cap = commentSourceCap($cfg);
    if (mb_strlen($clean) > $cap || strlen($clean) > COMMENT_SOURCE_BYTES) {
        jsonResponse(['error' => __('api.comment.too_long_source', ['max' => $cap]), 'too_long' => true,
                      'length' => mb_strlen($clean), 'limit' => $cap], 400);
    }
    $mayLink = commentWriterMayLink($cfg, $me);
    $imgRules = commentImageRules($db, $cfg, $me);
    $p = commentParse($clean, $cfg, $mayLink, $imgRules);
    $ctx = commentRenderContext($db, $cfg, $me, [$clean]) + ['links' => $mayLink && !antispamLinksTextNow($db, $cfg, $me), 'images' => $imgRules];
    $bad = $clean === '' ? null : commentProblem($clean, $cfg, $mayLink, $imgRules);
    jsonResponse([
        'success' => true,
        'html'    => commentRenderHtml($clean, 'bbcode', $cfg, $ctx),
        'format'  => 'bbcode',
        'length'  => (int)$p['chars'],
        'limit'   => commentMax($cfg),
        'images'  => ['used' => (int)$p['images'], 'limit' => $imgRules !== null ? (int)$imgRules['max'] : 0],
        'links'   => ['used' => (int)$p['links'], 'limit' => $mayLink ? COMMENT_MAX_LINKS : 0],
        'problem' => $bad !== null ? __('api.comment.' . $bad['code'], $bad['vars']) : null,
    ]);
}
$fmtChoices = $for === 'shout' ? shoutFormatChoices($cfg) : richtextFormats($cfg, $for);
if (!in_array($fmt, $fmtChoices, true)) $fmt = $fmtChoices[0];

$recHash = strtolower((string)($input['hash'] ?? ''));
$recLim = $for === 'description' && preg_match('/^[0-9a-f]{40}$/', $recHash) ? forumDescLimits($db, $recHash) : null;
$rcfg = $recLim !== null ? ['rt_record_limits' => $recLim] + $cfg : $cfg;
$max = $for === 'message' ? pmMaxChars($cfg)
     : ($for === 'shout' ? shoutMaxChars($cfg) : ($for === 'list' ? listDescSourceCap($cfg) : richtextRecordLimits($rcfg)['chars']));
if ($max > 0 && mb_strlen($text) > $max) {
    jsonResponse(['error' => __('api.content.description_too_long', ['length' => mb_strlen($text), 'limit' => $max]),
                  'too_long' => true, 'length' => mb_strlen($text), 'limit' => $max], 400);
}

$asText = in_array($for, ['shout', 'list'], true) && antispamLinksTextNow($db, $cfg, $me);
if ($for === 'list') $text = listDescClean($text);
$lost = (object)['n' => 0];
$raw = $fmt === 'plain' ? '' : richtextRender($text, $fmt, ['rt_lost' => $lost] + ($for === 'shout' ? ['rt_magnet_compact' => '1'] : [])
                                              + (in_array($for, ['description', 'message'], true) ? richtextVideoCfg($cfg) : $cfg), true);
$counts = richtextCountHtml($raw);
if ($for === 'shout') {
    $html = shoutBodyHtml($text, $fmt, $cfg, shoutRenderContext($db, $cfg, $me ?? [], [$text]) + ['links_text' => $asText] + ($asText ? [] : ['raw' => $raw]));
    $problem = shoutBodyProblem($cfg, $text, $fmt, $counts);
} elseif ($for === 'list') {
    $bad = listDescProblem($text, $fmt, $cfg, null, null, '', $raw);
    jsonResponse([
        'success' => true,
        'html'    => listDescRender($db, $cfg, $text, $fmt, $asText, $asText ? null : $raw),
        'format'  => $fmt,
        'length'  => listDescVisible($text, $fmt),
        'limit'   => listsDescMax($cfg),
        'images'  => ['used' => $counts['images'], 'limit' => imagesPlaceMax($cfg, 'list')],
        'links'   => ['used' => $counts['links'], 'limit' => richtextMaxLinks($cfg)],
        'problem' => $bad !== null ? __('api.lists.' . $bad['code'], $bad['vars']) : null,
        'note'    => richtextLostNote($lost),
    ]);
} else {
    $html = richtextDress($for, $db, $raw, $cfg);
    $problem = richtextValidate($text, $fmt, $for === 'message' ? array_merge($cfg, ['desc_max_chars' => (string)$max]) : $rcfg, $for, $counts);
}
jsonResponse([
    'success' => true,
    'html'    => $html,
    'format'  => $fmt,
    'length'  => mb_strlen($text),
    'limit'   => $max,
    'images'  => ['used' => $counts['images'], 'limit' => richtextRecordLimits($rcfg)['images']],
    'links'   => ['used' => $counts['links'], 'limit' => richtextRecordLimits($rcfg)['links']],
    'problem' => $problem,
    'note'    => richtextLostNote($lost),
]);
