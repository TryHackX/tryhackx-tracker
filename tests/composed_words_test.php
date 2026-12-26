<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$reported = array_keys(CONTENT_REPORT_KINDS);
$words = [
    'js.moderation.kind_'    => [...moderationSourceKinds(), 'auto'],
    'js.moderation.act_'     => ['warn', 'remove', 'mute', 'ban'],
    'js.moderation.done_'    => ['warn', 'mute', 'ban'],
    'js.moderation.shorten_' => ['mute', 'ban'],
    'js.moderation.err_'     => ['failed', 'unknown_action', 'no_author', 'target_is_staff', 'target_is_you', 'staff_ban', 'days_invalid', 'reason_required', 'ban_is_permanent', 'not_found', 'already_revoked', 'kept'],
    'js.creport.kind_'       => $reported,
    'js.creport.head_'       => [...$reported, 'replaced', 'image_copy', 'torrent_index'],
    'js.creport.place_'      => [...IMAGES_PLACE_SOURCES, 'description', 'comment', 'proposal', 'page'],
    'js.creport.outcome_'    => ['closed', 'removed', 'warned', 'muted', 'banned'],
    'js.creport.done_'       => array_diff(CONTENT_REPORT_ACTIONS, ['mute', 'ban']),
    'js.creport.err_'        => ['changed', 'gone', 'no_author', 'handled'],
    'js.msgrep.done_'        => ['close', 'reopen', 'delete_message', 'warn', 'unmute', 'unban'],
    'notify.warn_about_'     => array_diff(moderationSourceKinds(), ['users']),
    'notify.warn_removed_'   => [...$reported, 'message'],
    'notify.creport_what_'   => $reported,
    'notify.creport_removed_' => $reported,
    'unsub.'                 => [...MAIL_KINDS, ...array_map(static fn($k) => $k . '_hint', MAIL_KINDS)],
];
foreach (langAvailable() as $code => $_) {
    $dictionary = require $root . '/lang/' . $code . '.php';
    $missing = [];
    foreach ($words as $prefix => $values) foreach ($values as $v) if (trim((string)($dictionary[$prefix . $v] ?? '')) === '') $missing[] = $prefix . $v;
    check("$code: no key is shown instead of a word", $missing === [], implode(', ', $missing));
}
finish();
