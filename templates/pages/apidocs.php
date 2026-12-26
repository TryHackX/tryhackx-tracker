<?php
$apiOn = ($cfg['api_enabled'] ?? '0') === '1';

$docScopes = ['whitelist' => 'v1/whitelist/submit', 'abuse' => 'v1/blacklist/submit',
              'users' => 'v1/users/lookup', 'shop' => 'v1/users/grant',
              'federation' => 'v1/federation/export',
              'all' => 'v1/whitelist/submit'];
$docAsked = strInput($_GET, 'scope');
if ($docAsked === 'auth') $docAsked = 'users';
$docScope = isset($docScopes[$docAsked]) ? $docAsked : 'whitelist';
$docReview = strInput($_GET, 'approve', 'auto') === 'review';
$docBlockAsked = strInput($_GET, 'block');
$docBlockReview = $docBlockAsked !== '' ? $docBlockAsked !== 'auto' : ($docScope === 'abuse' ? $docReview : true);
$docDescribe = strInput($_GET, 'describe');
if (!in_array($docDescribe, ['queue', 'publish'], true)) $docDescribe = 'off';
$docDescMax = FORUM_DESC_CHARS_CAP;
$docDescLimits = [FORUM_DESC_MAX_TOPICS, FORUM_DESC_MAX_HASHES, FORUM_DESC_MAX_BODY];
$docPerMin   = apiRateLimitPerMin($cfg);
$docBytesDay = apiRateLimitBytesDay($cfg);
$docBanDays  = max(1, min(3650, (int)($cfg['api_ban_days'] ?? 30)));
$docTtl      = authBridgeTtl($cfg);
$docDec = __('apidocs.num_decimal');
$docNum = fn($n, int $dec = 0): string => $dec === 0 ? langNumber((float)$n)
    : number_format((float)$n, $dec, $docDec, __('apidocs.num_thousands'));
$docBanText = pageContentDays($docBanDays);
$docBytesText = $docBytesDay >= 1073741824 ? rtrim(rtrim($docNum($docBytesDay / 1073741824, 1), '0'), $docDec) . ' GB'
              : rtrim(rtrim($docNum($docBytesDay / 1048576, 1), '0'), $docDec) . ' MB';
$docFields = apiClientCleanFields($_GET['fields'] ?? [], $docScope);
$docFieldsWl = apiClientCleanFields($docFields, 'whitelist');
$docFieldsAb = apiClientCleanFields($docFields, 'abuse');
$docBase = apiAbsoluteBase($cfg);
$docApi = $docBase . '/api.php?endpoint=';
$docUrl = $docApi . $docScopes[$docScope];

$showSubmit = in_array($docScope, ['whitelist', 'all'], true);
$showAbuse  = in_array($docScope, ['abuse', 'all'], true);
$showAuth   = in_array($docScope, ['users', 'all'], true);
$showUsers  = in_array($docScope, ['users', 'shop', 'all'], true);
$showShop   = in_array($docScope, ['users', 'shop', 'all'], true);
$isShopOnly = $docScope === 'shop';
$showFed    = in_array($docScope, ['federation', 'all'], true);

$docJson = static fn(array $v): string => json_encode($v, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$docCall = static function (string $call, ?array $body, ?array $reply, string $query = '') use ($docApi, $docJson): void {
    [$method, $path] = explode(' ', $call);
    $asked = $method . ' ' . $docApi . $path . $query . ($body !== null ? "\n\n" . $docJson($body) : '');
    echo '<div class="apidocs-call" data-call="', sanitize($call), '"><pre class="apidocs-pre"><code>', sanitize($asked), '</code></pre>',
         $reply !== null ? '<pre class="apidocs-pre"><code>' . sanitize($docJson($reply)) . '</code></pre>' : '', "</div>\n";
};
$exHash = '0123456789abcdef0123456789abcdef01234567';
$exMagnet = 'magnet:?xt=urn:btih:' . $exHash;
$exNow = 1790000000;
$exPictures = ['images' => 'off', 'image_domains' => [], 'copy_images' => false];
$exAccount = ['id' => 7, 'username' => 'kasia', 'status' => 'active'];
$exGroups = [['slug' => 'premium', 'name' => 'Premium', 'granted_at' => '2026-09-22 18:40:11', 'expires_at' => '2026-10-22 18:40:11', 'active' => true]];

$exItem = ['magnet' => $exMagnet] + (in_array('name', $docFieldsWl, true) ? ['name' => 'Example release name'] : []);
$exRef = (in_array('url', $docFieldsWl, true) ? ['url' => 'https://partner.example.org/post/1234'] : []) + (in_array('source_id', $docFieldsWl, true) ? ['post_id' => 1234] : []);
if ($exRef) $exItem['ref'] = $exRef;
$exReply = [
    'ok' => true,
    'results' => [['index' => 0, 'input' => $exMagnet, 'hash' => $exHash, 'status' => $docReview ? 'pending' : 'added', 'error' => null]],
    'summary' => ['added' => $docReview ? 0 : 1, 'exists' => 0, 'banned' => 0, 'invalid' => 0, 'pending' => $docReview ? 1 : 0],
    'active_in_seconds' => 45, 'mode' => 'whitelist', 'auto_approve' => !$docReview, 'required_fields' => $docFieldsWl, 'server_time' => $exNow,
] + $exPictures;
$exPing = ['ok' => true, 'server_time' => $exNow, 'mode' => 'whitelist', 'whitelist_count' => 1234, 'api_version' => 1, 'client' => 'Partner forum',
           'describe' => $docDescribe, 'describe_max_chars' => $docDescMax, 'describe_max_bytes' => $docDescLimits[2], 'describe_max_topics' => $docDescLimits[0],
           'describe_max_hashes' => $docDescLimits[1], 'describe_tags' => true] + $exPictures;
$exDescText = '[b]Example release[/b] (2026) …';
$exTopic = ['discussion_id' => 160, 'post_id' => 162, 'url' => 'https://partner.example.org/d/160-example-release', 'author' => ['id' => '7', 'name' => 'kasia'],
            'edited_at' => '2026-10-20T10:11:12+00:00', 'format' => 'flarum', 'content' => $exDescText, 'chars' => mb_strlen($exDescText),
            'hashes' => [$exHash], 'audience' => 'guests', 'restore' => false, 'tags' => [['slug' => 'films', 'name' => 'Films']]];
$exDescribed = static fn(string $status): array => [
    'ok' => true, 'mode' => $docDescribe,
    'results' => [['topic' => 0, 'discussion_id' => 160, 'hash' => $exHash, 'status' => $status, 'detail' => null]],
    'summary' => [$status => 1] + ['created' => 0, 'queued' => 0, 'updated' => 0, 'replaced' => 0, 'proposed' => 0, 'kept' => 0, 'unchanged' => 0, 'too_long' => 0,
                  'invalid' => 0, 'withdrawn' => 0, 'released' => 0, 'declined' => 0, 'skipped' => 0, 'error' => 0],
    'max_chars' => 500000, 'max_topics' => $docDescLimits[0], 'max_hashes' => $docDescLimits[1], 'max_bytes' => $docDescLimits[2], 'server_time' => $exNow,
] + $exPictures;

$exStatus = [
    'ok' => true,
    'results' => [[
        'index' => 0, 'input' => $exHash, 'hash' => $exHash,
        'status' => $docReview ? 'rejected' : 'live', 'served' => !$docReview, 'mine' => true,
        'name' => 'Example release name',
        'review_note' => $docReview ? 'Duplicate of an earlier post' : null, 'removal' => null,
        'reviewed_at' => $docReview ? '2026-09-10T11:20:00+00:00' : null,
        'submitted_at' => '2026-09-10T09:05:00+00:00',
    ]],
    'summary' => ['unknown' => 0, 'pending' => 0, 'rejected' => $docReview ? 1 : 0, 'failed' => 0, 'live' => $docReview ? 0 : 1, 'banned' => 0, 'invalid' => 0],
    'mode' => 'whitelist', 'server_time' => $exNow,
];

$exReport = ['magnet' => $exMagnet];
if (in_array('title', $docFieldsAb, true)) $exReport['title'] = 'Example Film (2026)';
if (in_array('evidence_url', $docFieldsAb, true)) $exReport['evidence_url'] = 'https://rightsholder.example/catalogue/1234';
if (in_array('reason', $docFieldsAb, true)) $exReport['reason'] = 'Unlicensed copy of our film';
$exAbuse = (in_array('reporter', $docFieldsAb, true) ? ['reporter' => ['name' => 'Example Pictures', 'representative' => 'A. Nowak',
                                                                       'company' => 'Example Anti-Piracy', 'email' => 'abuse@example.org']] : [])
         + ['items' => [$exReport]] + (in_array('statement', $docFieldsAb, true) ? ['statement' => true] : []);
$exAbuseReply = [
    'ok' => true,
    'results' => [['index' => 0, 'input' => $exMagnet, 'hash' => $exHash, 'status' => $docBlockReview ? 'received' : 'blocked', 'report_id' => 41, 'error' => null]],
    'summary' => ['received' => $docBlockReview ? 1 : 0, 'blocked' => $docBlockReview ? 0 : 1, 'duplicate' => 0, 'already_blocked' => 0, 'invalid' => 0],
    'auto_block' => !$docBlockReview, 'required_fields' => $docFieldsAb, 'server_time' => $exNow,
];

$exOrder = 'SHOP-2026-000412';
$exGranted = ['ok' => true, 'user_id' => 7, 'group' => 'premium', 'previous_expires_at' => null, 'expires_at' => '2026-10-22 18:40:11',
              'effective' => true, 'reason' => '', 'order_id' => $exOrder, 'replayed' => false, 'server_time' => $exNow];
$exAgain = ['ok' => true, 'user_id' => 7, 'group_id' => 4, 'previous_expires_at' => null, 'expires_at' => '2026-10-22 18:40:11',
            'order_id' => $exOrder, 'order_state' => 'grant', 'replayed' => true, 'server_time' => $exNow];
?>
<h1><?= _h('apidocs.h1') ?></h1>

<?php if (!$apiOn): ?>
<div class="alert alert-error show"><?= _h('apidocs.api_off') ?></div>
<?php endif; ?>

<p><?= __('apidocs.intro') ?></p>

<div class="apidocs-summary">
    <div class="apidocs-fact"><span class="apidocs-k"><?= _h('apidocs.col_endpoint') ?></span>
        <code class="apidocs-v"><?= sanitize($docUrl) ?></code></div>
    <?php if ($showAbuse): ?>
    <div class="apidocs-fact"><span class="apidocs-k"><?= _h('apidocs.k_blocking') ?></span>
        <span class="apidocs-v"><?= _h($docBlockReview ? 'apidocs.block_review' : 'apidocs.block_auto') ?></span></div>
    <?php endif; ?>
    <?php if ($showSubmit): ?>
    <div class="apidocs-fact"><span class="apidocs-k"><?= _h('apidocs.k_approval') ?></span>
        <span class="apidocs-v"><?= _h($docReview ? 'apidocs.approve_review' : 'apidocs.approve_auto') ?></span></div>
    <div class="apidocs-fact"><span class="apidocs-k"><?= _h('apidocs.k_required') ?></span>
        <span class="apidocs-v"><?= $docFieldsWl ? sanitize(implode(', ', $docFieldsWl)) : _h('apidocs.required_none') ?></span></div>
    <div class="apidocs-fact"><span class="apidocs-k"><?= _h('apidocs.k_describe') ?></span>
        <span class="apidocs-v"><?= _h($docDescribe === 'queue' ? 'apidocs.describe_queue_short' : ($docDescribe === 'publish' ? 'apidocs.describe_publish_short' : 'apidocs.describe_off_short')) ?></span></div>
    <?php endif; ?>
    <?php if ($showAbuse): ?>
    <div class="apidocs-fact"><span class="apidocs-k"><?= _h($showSubmit ? 'apidocs.k_required_report' : 'apidocs.k_required') ?></span>
        <span class="apidocs-v"><?= $docFieldsAb ? sanitize(implode(', ', $docFieldsAb)) : _h('apidocs.required_none') ?></span></div>
    <?php endif; ?>
</div>

<h2><?= _h('apidocs.h_auth') ?></h2>
<p><?= __('apidocs.auth_body') ?></p>
<pre class="apidocs-pre"><code>Authorization: Bearer &lt;key_id&gt;.&lt;secret&gt;
Content-Type: application/json</code></pre>
<div class="alert alert-warn show"><?= __('apidocs.auth_ban', ['days' => $docBanText]) ?></div>

<?php if ($showSubmit): ?>
<div class="transparency-table-wrap">
<table class="transparency-table apidocs-table">
    <thead><tr><th><?= _h('apidocs.col_endpoint') ?></th><th><?= _h('apidocs.col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><code>POST v1/whitelist/submit</code></td><td><?= __('apidocs.ep_wl_submit') ?></td></tr>
        <tr><td><code>GET|POST v1/whitelist/status</code></td><td><?= __('apidocs.ep_wl_status') ?></td></tr>
        <?php if (wlRemovalPerDay($cfg) > 0): ?>
        <tr><td><code>POST v1/whitelist/removal</code></td><td><?= __('apidocs.ep_wl_removal') ?></td></tr>
        <?php endif; ?>
        <tr><td><code>GET v1/whitelist/ping</code></td><td><?= __('apidocs.ep_wl_ping') ?></td></tr>
        <?php if ($docDescribe !== 'off'): ?>
        <tr><td><code>POST v1/whitelist/describe</code></td><td><?= __('apidocs.ep_wl_describe') ?></td></tr>
        <?php endif; ?>
    </tbody>
</table>
</div>

<h2><?= _h('apidocs.h_request') ?></h2>
<p><?= __('apidocs.request_body') ?></p>
<?php if ($docFieldsWl): ?>
<div class="alert alert-warn show"><?= __('apidocs.required_note', ['fields' => sanitize(implode(', ', $docFieldsWl))]) ?></div>
<?php endif; ?>
<?php $docCall('POST v1/whitelist/submit', ['items' => [$exItem], 'source' => 'api'], $exReply); ?>
<p><?= __($docReview ? 'apidocs.reply_review' : 'apidocs.reply_auto') ?></p>
<p><?= __('apidocs.mode_note') ?></p>
<p><?= __('apidocs.images_consent') ?></p>

<h2><?= _h('apidocs.h_status') ?></h2>
<div class="transparency-table-wrap">
<table class="transparency-table apidocs-table">
    <thead><tr><th><?= _h('apidocs.col_status') ?></th><th><?= _h('apidocs.col_means') ?></th></tr></thead>
    <tbody>
        <?php if (!$docReview): ?>
        <tr><td><code>added</code></td><td><?= __('apidocs.st_added') ?></td></tr>
        <?php else: ?>
        <tr><td><code>pending</code></td><td><?= _h('apidocs.st_pending') ?></td></tr>
        <?php endif; ?>
        <tr><td><code>exists</code></td><td><?= __('apidocs.st_exists') ?></td></tr>
        <tr><td><code>waiting</code></td><td><?= __('apidocs.st_waiting') ?></td></tr>
        <tr><td><code>rejected</code></td><td><?= __('apidocs.st_rejected') ?></td></tr>
        <tr><td><code>banned</code></td><td><?= _h('apidocs.st_banned') ?></td></tr>
        <tr><td><code>invalid</code></td><td><?= __('apidocs.st_invalid') ?></td></tr>
    </tbody>
</table>
</div>

<h2><?= _h('apidocs.h_check') ?></h2>
<p><?= __($docReview ? 'apidocs.check_body_review' : 'apidocs.check_body_auto') ?></p>
<?php
$docCall('GET v1/whitelist/status', null, null, '&hash=' . $exHash);
$docCall('POST v1/whitelist/status', ['items' => [$exHash]], $exStatus);
?>
<div class="transparency-table-wrap">
<table class="transparency-table apidocs-table">
    <thead><tr><th><?= _h('apidocs.col_status') ?></th><th><?= _h('apidocs.col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><code>live</code></td><td><?= _h('apidocs.ck_live') ?></td></tr>
        <tr><td><code>pending</code></td><td><?= _h('apidocs.ck_pending') ?></td></tr>
        <tr><td><code>rejected</code></td><td><?= __('apidocs.ck_rejected') ?></td></tr>
        <tr><td><code>failed</code></td><td><?= _h('apidocs.ck_failed') ?></td></tr>
        <tr><td><code>banned</code></td><td><?= _h('apidocs.ck_banned') ?></td></tr>
        <tr><td><code>unknown</code></td><td><?= __('apidocs.ck_unknown') ?></td></tr>
        <tr><td><code>invalid</code></td><td><?= __('apidocs.ck_invalid') ?></td></tr>
    </tbody>
</table>
</div>
<p class="text-muted"><?= __('apidocs.check_note') ?></p>

<?php if (wlRemovalPerDay($cfg) > 0): ?>
<h2><?= _h('apidocs.h_removal') ?></h2>
<p><?= __('apidocs.removal_body', ['n' => $docNum(wlRemovalPerDay($cfg))]) ?></p>
<?php $docCall('POST v1/whitelist/removal', ['hash' => $exHash, 'reason' => 'The topic was deleted'], ['ok' => true, 'hash' => $exHash, 'status' => 'asked',
      'removal' => ['state' => 'open', 'reply' => null, 'at' => '2026-09-22 18:40:11'], 'server_time' => $exNow]); ?>
<div class="transparency-table-wrap">
<table class="transparency-table apidocs-table">
    <thead><tr><th><?= _h('apidocs.col_status') ?></th><th><?= _h('apidocs.col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><code>asked</code></td><td><?= _h('apidocs.rm_asked') ?></td></tr>
        <tr><td><code>already</code></td><td><?= _h('apidocs.rm_already') ?></td></tr>
        <tr><td><code>kept</code></td><td><?= __('apidocs.rm_kept') ?></td></tr>
        <tr><td><code>not_found</code></td><td><?= _h('apidocs.rm_not_found') ?></td></tr>
        <tr><td><code>removal_limit</code></td><td><?= _h('apidocs.rm_limit') ?></td></tr>
    </tbody>
</table>
</div>
<?php endif; ?>

<h2><?= _h('apidocs.h_ping') ?></h2>
<p><?= __('apidocs.ping_body') ?></p>
<?php $docCall('GET v1/whitelist/ping', null, $exPing); ?>

<?php if ($docDescribe !== 'off'): ?>
<h2><?= _h('apidocs.h_describe') ?></h2>
<p><?= __($docDescribe === 'queue' ? 'apidocs.describe_body_queue' : 'apidocs.describe_body_publish') ?></p>
<?php $docCall('POST v1/whitelist/describe', ['topics' => [$exTopic], 'max_chars' => 500000], $exDescribed($docDescribe === 'queue' ? 'queued' : 'created')); ?>
<p><?= __('apidocs.describe_fields') ?></p>
<p><?= __('apidocs.describe_limits', ['cap' => $docNum($docDescMax), 'topics' => $docDescLimits[0],
                                      'hashes' => $docDescLimits[1], 'mb' => intdiv($docDescLimits[2], 1048576)]) ?></p>
<div class="transparency-table-wrap">
<table class="transparency-table apidocs-table">
    <thead><tr><th><?= _h('apidocs.col_status') ?></th><th><?= _h('apidocs.col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><code>created</code></td><td><?= _h('apidocs.ds_created') ?></td></tr>
        <tr><td><code>queued</code></td><td><?= _h('apidocs.ds_queued') ?></td></tr>
        <tr><td><code>updated</code></td><td><?= _h('apidocs.ds_updated') ?></td></tr>
        <tr><td><code>replaced</code></td><td><?= _h('apidocs.ds_replaced') ?></td></tr>
        <tr><td><code>proposed</code></td><td><?= _h('apidocs.ds_proposed') ?></td></tr>
        <tr><td><code>kept</code></td><td><?= _h('apidocs.ds_kept') ?></td></tr>
        <tr><td><code>unchanged</code></td><td><?= _h('apidocs.ds_unchanged') ?></td></tr>
        <tr><td><code>too_long</code></td><td><?= _h('apidocs.ds_too_long') ?></td></tr>
        <tr><td><code>invalid</code></td><td><?= _h('apidocs.ds_invalid') ?></td></tr>
        <tr><td><code>not_registered</code></td><td><?= _h('apidocs.ds_not_registered') ?></td></tr>
        <tr><td><code>registered_elsewhere</code></td><td><?= _h('apidocs.ds_registered_elsewhere') ?></td></tr>
        <tr><td><code>banned</code></td><td><?= _h('apidocs.ds_banned') ?></td></tr>
        <tr><td><code>other_topic</code></td><td><?= _h('apidocs.ds_other_topic') ?></td></tr>
        <tr><td><code>stale</code></td><td><?= _h('apidocs.ds_stale') ?></td></tr>
        <tr><td><code>removed</code></td><td><?= _h('apidocs.ds_removed') ?></td></tr>
        <tr><td><code>declined</code></td><td><?= _h('apidocs.ds_declined') ?></td></tr>
        <tr><td><code>withdrawn</code></td><td><?= _h('apidocs.ds_withdrawn') ?></td></tr>
        <tr><td><code>released</code></td><td><?= _h('apidocs.ds_released') ?></td></tr>
        <tr><td><code>error</code></td><td><?= _h('apidocs.ds_error') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __('apidocs.describe_withdraw') ?></p>
<?php $docCall('POST v1/whitelist/describe', ['topics' => [['discussion_id' => 160, 'post_id' => 162, 'visible' => false, 'gone' => true, 'hashes' => [$exHash]]]], $exDescribed('released')); ?>
<p><?= __('apidocs.describe_audience') ?></p>
<p><?= __('apidocs.describe_restore') ?></p>
<p class="text-muted"><?= __('apidocs.describe_off_note') ?></p>
<?php endif; ?>
<?php endif; ?>

<?php if ($showAbuse): ?>
<h2><?= _h('apidocs.h_abuse') ?></h2>
<p><?= __('apidocs.abuse_intro') ?></p>
<div class="alert <?= $docBlockReview ? 'alert-info' : 'alert-warn' ?> show"><?= __($docBlockReview ? 'apidocs.abuse_note_review' : 'apidocs.abuse_note_auto') ?></div>
<p><?= __('apidocs.abuse_fields', ['n' => API_MAX_ITEMS]) ?><?= reportNamesShown($cfg) !== 'none' ? ' ' . __('apidocs.abuse_public') : '' ?></p>

<?php if ($docFieldsAb): ?>
<div class="alert alert-warn show"><?= __('apidocs.required_note_abuse', ['fields' => sanitize(implode(', ', $docFieldsAb))]) ?></div>
<?php endif; ?>

<?php $docCall('POST v1/blacklist/submit', $exAbuse, $exAbuseReply); ?>
<p><?= __($docBlockReview ? 'apidocs.abuse_reply_review' : 'apidocs.abuse_reply_auto') ?></p>

<div class="transparency-table-wrap">
<table class="transparency-table apidocs-table">
    <thead><tr><th><?= _h('apidocs.col_status') ?></th><th><?= _h('apidocs.col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><code>received</code></td><td><?= _h('apidocs.ab_received') ?></td></tr>
        <?php if (!$docBlockReview): ?>
        <tr><td><code>blocked</code></td><td><?= __('apidocs.ab_blocked') ?></td></tr>
        <?php endif; ?>
        <tr><td><code>duplicate</code></td><td><?= __('apidocs.ab_duplicate') ?></td></tr>
        <tr><td><code>already_blocked</code></td><td><?= _h('apidocs.ab_already') ?></td></tr>
        <tr><td><code>invalid</code></td><td><?= __('apidocs.ab_invalid') ?></td></tr>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($showAuth): ?>
<h2><?= _h('apidocs.h_bridge') ?></h2>
<p><?= __('apidocs.bridge_intro') ?></p>
<ol class="apidocs-rules">
    <li><?= __('apidocs.bridge_step1') ?></li>
    <li><?= __('apidocs.bridge_step2') ?></li>
    <li><?= __('apidocs.bridge_step3', ['ttl' => $docTtl]) ?></li>
    <li><?= __('apidocs.bridge_step4') ?></li>
</ol>
<?php if (!authBridgeEnabled($cfg)): ?>
<div class="alert alert-warn show"><?= __('apidocs.bridge_off') ?></div>
<?php endif; ?>
<div class="transparency-table-wrap">
<table class="transparency-table apidocs-table">
    <thead><tr><th><?= _h('apidocs.col_endpoint') ?></th><th><?= _h('apidocs.col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><code>v1/auth/login</code></td><td><?= __('apidocs.ep_auth_login') ?></td></tr>
        <tr><td><code>v1/auth/logout</code></td><td><?= __('apidocs.ep_auth_logout') ?></td></tr>
        <tr><td><code>v1/auth/verify</code></td><td><?= __('apidocs.ep_auth_verify') ?></td></tr>
        <tr><td><code>v1/auth/merge</code></td><td><?= __('apidocs.ep_auth_merge') ?></td></tr>
        <tr><td><code>v1/auth/status</code></td><td><?= __('apidocs.ep_auth_status') ?></td></tr>
    </tbody>
</table>
</div>
<div class="alert alert-warn show"><?= __('apidocs.bridge_warning') ?></div>

<h3><code>v1/auth/login</code></h3>
<?php $docCall('POST v1/auth/login', ['external_id' => '412', 'username' => 'kasia', 'email' => 'kasia@example.org'],
    ['ok' => true, 'created' => true, 'merged' => false, 'user' => $exAccount,
     'handoff' => ['token' => 'a1b2…', 'url' => $docBase . '/?action=bridge&token=a1b2…', 'expires_in' => $docTtl], 'server_time' => $exNow]); ?>
<p><?= __('apidocs.bridge_login_rules') ?></p>
<h3><code>v1/auth/status</code></h3>
<?php $docCall('POST v1/auth/status', ['external_id' => '412'],
    ['ok' => true, 'found' => true, 'linked' => true, 'user' => $exAccount, 'external_id' => '412', 'provider' => 'Partner forum',
     'last_login_at' => '2026-09-22 18:40:11', 'logged_out_at' => null, 'groups' => $exGroups, 'server_time' => $exNow]); ?>
<p><?= __('apidocs.err_status') ?></p>
<h3><code>v1/auth/merge</code></h3>
<?php
$docCall('POST v1/auth/merge', ['external_id' => '413', 'login' => 'marek'],
    ['ok' => true, 'linked' => true, 'created' => false, 'user' => ['id' => 8, 'username' => 'marek', 'status' => 'active'], 'identity_id' => 3, 'server_time' => $exNow]);
$docCall('POST v1/auth/merge', ['external_id' => '413', 'unlink' => true], ['ok' => true, 'linked' => false, 'found' => true, 'user_id' => 8, 'server_time' => $exNow]);
?>
<p><?= __('apidocs.err_merge') ?></p>
<h3><code>v1/auth/verify</code></h3>
<p><?= __('apidocs.bridge_reverse') ?></p>
<?php $docCall('POST v1/auth/verify', ['token' => 'c3d4…'],
    ['ok' => true, 'user' => ['id' => 7, 'username' => 'kasia', 'email' => 'kasia@example.org', 'status' => 'active', 'email_verified' => true, 'created_at' => '2026-09-01 12:00:00'],
     'external_id' => '412', 'groups' => $exGroups, 'server_time' => $exNow]); ?>
<p><?= __('apidocs.err_verify') ?></p>
<h3><code>v1/auth/logout</code></h3>
<?php $docCall('POST v1/auth/logout', ['external_id' => '412'], ['ok' => true, 'found' => true, 'ended' => true, 'user_id' => 7, 'server_time' => $exNow]); ?>
<p><?= __('apidocs.err_logout') ?></p>
<?php endif; ?>

<?php if ($showUsers): ?>
<h2><?= _h('apidocs.h_users') ?></h2>
<p><?= __('apidocs.users_intro') ?></p>
<div class="transparency-table-wrap">
<table class="transparency-table apidocs-table">
    <thead><tr><th><?= _h('apidocs.col_endpoint') ?></th><th><?= _h('apidocs.col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><code>v1/users/lookup</code></td><td><?= __('apidocs.ep_users_lookup') ?><?php if ($isShopOnly): ?> <?= __('apidocs.ep_users_lookup_shop') ?><?php endif; ?></td></tr>
        <?php if (!$isShopOnly): ?>
        <tr><td><code>v1/users/provision</code></td><td><?= __('apidocs.ep_users_provision') ?></td></tr>
        <?php endif; ?>
        <tr><td><code>v1/users/grant</code></td><td><?= __('apidocs.ep_users_grant') ?></td></tr>
        <tr><td><code>v1/users/revoke</code></td><td><?= __('apidocs.ep_users_revoke') ?></td></tr>
    </tbody>
</table>
</div>
<p><?= __('apidocs.users_identity') ?></p>
<p><?= __('apidocs.text_fields') ?></p>
<p><?= __('apidocs.server_clock', ['zone' => sanitize(date_default_timezone_get()), 'offset' => tzOffsetLabel(new DateTimeZone(date_default_timezone_get()))]) ?></p>
<?php if (!usersEnabled($cfg)): ?>
<div class="alert alert-warn show"><?= __('apidocs.users_off') ?></div>
<?php endif; ?>
<h3><code>v1/users/lookup</code></h3>
<?php $docCall('POST v1/users/lookup', ['login' => 'kasia'],
    ['ok' => true, 'found' => true, 'user' => ['id' => 7, 'username' => 'kasia', 'email' => $isShopOnly ? null : 'kasia@example.org', 'status' => 'active', 'created_at' => '2026-09-01 12:00:00'],
     'groups' => $exGroups, 'effective' => true, 'reason' => '', 'server_time' => $exNow]); ?>
<?php if (!$isShopOnly): ?>
<h3><code>v1/users/provision</code></h3>
<?php $docCall('POST v1/users/provision', ['username' => 'zosia', 'email' => 'zosia@example.org', 'group' => 'premium', 'duration' => '1m'],
    ['ok' => true, 'user_id' => 9, 'username' => 'zosia', 'password' => '3f9c1d…aZ9!', 'grant' => ['group' => 'premium', 'expires_at' => '2026-10-22 18:40:11'], 'server_time' => $exNow]); ?>
<p><?= __('apidocs.users_provision_note') ?></p>
<p><?= __('apidocs.err_provision') ?></p>
<?php endif; ?>
<?php endif; ?>

<?php if ($showShop): ?>
<h2><?= _h('apidocs.h_shop') ?></h2>
<p><?= __('apidocs.shop_intro') ?></p>
<ol class="apidocs-rules">
    <li><?= __('apidocs.shop_step1') ?></li>
    <li><?= __('apidocs.shop_step2') ?></li>
    <li><?= __('apidocs.shop_step3') ?></li>
    <li><?= __('apidocs.shop_step4') ?></li>
</ol>
<p><?= __('apidocs.shop_group') ?></p>
<?php $docCall('POST v1/users/grant', ['login' => 'kasia', 'group' => 'premium', 'duration' => '1m', 'order_id' => $exOrder, 'note' => 'order #412'], $exGranted); ?>
<div class="alert alert-info show"><?= __('apidocs.shop_retry') ?></div>
<?php $docCall('POST v1/users/grant', ['login' => 'kasia', 'group' => 'premium', 'duration' => '1m', 'order_id' => $exOrder], $exAgain); ?>
<p><?= __('apidocs.shop_effective') ?></p>
<p><?= __('apidocs.shop_permanent') ?></p>
<?php $docCall('POST v1/users/revoke', ['login' => 'kasia', 'group' => 'premium', 'order_id' => $exOrder],
    ['ok' => true, 'removed' => true, 'adjusted' => true, 'expires_at' => null, 'order_id' => $exOrder, 'order_state' => 'revoked', 'replayed' => false, 'server_time' => $exNow]); ?>
<p><?= __('apidocs.shop_errors') ?></p>
<?php endif; ?>

<?php if ($showFed): ?>
<h2><?= _h('apidocs.h_fed') ?></h2>
<p><?= __('apidocs.fed_intro') ?></p>
<div class="transparency-table-wrap">
<table class="transparency-table apidocs-table">
    <thead><tr><th><?= _h('apidocs.col_endpoint') ?></th><th><?= _h('apidocs.col_means') ?></th></tr></thead>
    <tbody>
        <tr><td><code>GET|POST v1/federation/ping</code></td><td><?= __('apidocs.ep_fed_ping') ?></td></tr>
        <tr><td><code>POST v1/federation/export</code></td><td><?= __('apidocs.ep_fed_export') ?></td></tr>
    </tbody>
</table>
</div>
<?php
$docCall('GET v1/federation/ping', null, ['ok' => true, 'server_time' => $exNow, 'node' => 'tracker.example.org', 'federation_enabled' => true, 'export_enabled' => true, 'export_files' => true,
    'export_max_batch' => fedExportMaxBatch($cfg), 'exportable_rows' => 120000, 'api_version' => 1, 'client' => 'Partner tracker']);
$docCall('POST v1/federation/export', ['since' => 0, 'after' => '', 'limit' => 2000, 'files' => true, 'gzip' => false],
    ['ok' => true, 'node' => 'tracker.example.org', 'server_time' => $exNow,
     'rows' => [['h' => $exHash, 'n' => 'Example release name', 's' => 734003200, 'fc' => 2, 'pl' => 1048576, 'sl' => [12, 3],
                 'seen' => ['f' => 1787000000, 'l' => 1789000000, 'c' => 40], 'mf' => 1789000000, 'mo' => 1788000000, 'files' => [['example.mkv', 734000000], ['readme.txt', 3200]]]],
     'next' => null, 'has_more' => false]);
?>
<p><?= __('apidocs.fed_export_body', ['max' => $docNum(fedExportMaxBatch($cfg))]) ?></p>
<?php if (!fedExportEnabled($cfg)): ?>
<div class="alert alert-warn show"><?= __('apidocs.fed_off') ?></div>
<?php endif; ?>
<?php endif; ?>

<h2><?= _h('apidocs.h_rules') ?></h2>
<ul class="apidocs-rules">
    <?php if ($showSubmit): ?>
    <li><?= __('apidocs.rule_idempotent') ?></li>
    <li><?= __('apidocs.rule_additive') ?></li>
    <?php endif; ?>
    <?php if ($showSubmit || $showAbuse): ?>
    <li><?= __('apidocs.rule_batch', ['n' => API_MAX_ITEMS]) ?></li>
    <?php endif; ?>
    <li><?= __($docPerMin > 0 || $docBytesDay > 0 ? 'apidocs.rule_limits' : 'apidocs.rule_limits_off',
               ['per_min' => $docPerMin > 0 ? $docNum($docPerMin) : '—', 'bytes' => $docBytesDay > 0 ? $docBytesText : '—']) ?></li>
    <li><?= __('apidocs.rule_errors', ['days' => $docBanText]) ?></li>
</ul>

<h2><?= _h('apidocs.h_curl') ?></h2>
<?php
if ($showSubmit) {
    $curlCmd = "curl -sS '" . $docApi . "v1/whitelist/ping' \\\n  -H 'Authorization: Bearer <key_id>.<secret>'";
    $curlNote = 'apidocs.curl_note_ping';
} elseif ($showUsers) {
    $curlCmd = "curl -sS -X POST '" . $docApi . "v1/users/lookup' \\\n  -H 'Authorization: Bearer <key_id>.<secret>' \\\n"
             . "  -H 'Content-Type: application/json' \\\n  --data '" . json_encode(['login' => 'kasia'], JSON_UNESCAPED_SLASHES) . "'";
    $curlNote = 'apidocs.curl_note_lookup';
} elseif ($showFed) {
    $curlCmd = "curl -sS '" . $docApi . "v1/federation/ping' \\\n  -H 'Authorization: Bearer <key_id>.<secret>'";
    $curlNote = 'apidocs.curl_note_ping';
} else {
    $curlCmd = "curl -sS -X POST '" . $docApi . "v1/blacklist/submit' \\\n  -H 'Authorization: Bearer <key_id>.<secret>' \\\n"
             . "  -H 'Content-Type: application/json' \\\n  --data '{\"items\": []}'";
    $curlNote = 'apidocs.curl_note_abuse';
}
?>
<pre class="apidocs-pre"><code><?= sanitize($curlCmd) ?></code></pre>
<p><?= __($curlNote) ?></p>

<p class="text-muted apidocs-foot"><?= __('apidocs.foot') ?></p>
