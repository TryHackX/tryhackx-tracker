<?php
if (!userCan($db, $cfg, 'whitelist.view')) {
    echo '<h1>' . _h('nav.whitelist') . '</h1><p>' . _h('whitelist.need_account') . '</p>';
    echo '<p><a class="btn" href="' . sanitize(userDoorUrl($baseUrl)) . '">' . _h('common.sign_in') . '</a></p>';
    return;
}
$wlMode     = trackerMode($cfg) === 'whitelist';
$wlSched    = scheduleEnabled($cfg);
$wlReg      = $wlMode || $wlSched;
$wlPublic   = ($cfg['whitelist_public_enabled'] ?? '1') === '1';
$wlCaptcha  = captchaConfigured($cfg);
$wlUsersMode = ($cfg['whitelist_submit_mode'] ?? 'public') === 'users' && usersEnabled($cfg);
$wlMe        = $wlUsersMode ? currentUser($db) : null;
$wlUserOk    = $wlUsersMode && $wlMe !== null && userCan($db, $cfg, 'whitelist.add');
$wlMax      = max(1, (int)($cfg['whitelist_max_per_submission'] ?? 20));
$wlUdp      = trim((string)($cfg['announce_url'] ?? ''));
$wlHttp     = trim((string)($cfg['announce_url_https'] ?? ''));
$wlExtra    = array_values(array_diff(announceUrls($cfg),
                                      array_filter([$wlUdp, $wlHttp])));
$wlCount = null;
if ($wlReg) {
    $wlState = whitelistStateRead();
    if (!empty($wlState['generated_at']) && empty($wlState['regen_needed'])) {
        $wlCount = max(0, (int)($wlState['count'] ?? 0));
    } elseif (isset($db)) {
        try { $wlCount = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE " . WL_SERVED_SQL)->fetchColumn(); } catch (Throwable $e) { $wlCount = null; }
    }
}
$wlSchedNotice = '';
if ($wlSched) {
    $wlNext = scheduleNextChange($cfg);
    $wlSchedNotice = __('whitelist.sched_notice', [
        'hours'   => sanitize(scheduleDescribeText($cfg)),
        'mode'    => __($wlMode ? 'home.mode_whitelist' : 'home.mode_open'),
        'next'    => $wlNext ? __('whitelist.sched_next', [
                        'at' => sanitize(scheduleFormatLocalText($cfg, $wlNext)),
                        'tz' => sanitize(scheduleTimezone($cfg)),
                     ]) : '.',
        'pending' => $wlMode ? '' : __('whitelist.sched_pending'),
    ]);
}
?>
<h1><?= _h('whitelist.h1') ?></h1>

<?php if (!$wlReg): ?>
<p><?= __('whitelist.open_mode') ?></p>
<p><?= __('whitelist.open_see', ['url' => sanitize($baseUrl . '?action=info')]) ?></p>
<?php elseif ($wlPublic && $wlUsersMode && !$wlUserOk): ?>
<?php if ($wlSchedNotice !== ''): ?><div class="wl-schedule-notice"><?= $wlSchedNotice ?></div><?php endif; ?>
<p><?= __('whitelist.users_only', ['hours' => $wlSched ? __('whitelist.only_hours') : '']) ?></p>
<?php if ($wlMe === null): ?>
<p><a class="btn" href="<?= sanitize(userDoorUrl($baseUrl)) ?>"><?= _h('common.sign_in') ?></a>
<?php if (usersRegistrationEnabled($cfg)): ?> <a class="btn btn-secondary" href="<?= sanitize(userDoorUrl($baseUrl, 'register')) ?>"><?= _h('common.create_account') ?></a><?php endif; ?></p>
<?php else: ?>
<p><?= __('whitelist.no_access', ['url' => sanitize($baseUrl . '?action=account')]) ?></p>
<?php endif; ?>
<?php if ($wlCount !== null): ?>
<p class="wl-count"><?= __($wlCount === 1 ? 'whitelist.count_one' : 'whitelist.count_many',
                             ['n' => langNumber($wlCount)]) ?></p>
<?php endif; ?>
<?php include __DIR__ . '/../partials/hash_check.php'; ?>
<?php elseif (!$wlPublic || (!$wlUsersMode && !$wlCaptcha)): ?>
<?php if ($wlSchedNotice !== ''): ?><div class="wl-schedule-notice"><?= $wlSchedNotice ?></div><?php endif; ?>
<p><?= __('whitelist.closed', [
    'hours' => $wlSched ? __('whitelist.only_hours') : '',
    'why'   => !$wlCaptcha ? __('whitelist.no_captcha') : '',
]) ?></p>
<?php if ($wlCount !== null): ?>
<p class="wl-count"><?= __($wlCount === 1 ? 'whitelist.count_one' : 'whitelist.count_many',
                             ['n' => langNumber($wlCount)]) ?></p>
<?php endif; ?>
<?php include __DIR__ . '/../partials/hash_check.php'; ?>
<?php else: ?>
<?php if ($wlSchedNotice !== ''): ?><div class="wl-schedule-notice"><?= $wlSchedNotice ?></div><?php endif; ?>
<?php if ($wlUsersMode): ?>
<p><?= __('whitelist.signed_in_as', [
    'hours' => $wlSched ? __('whitelist.only_hours') : '',
    'user'  => sanitize($wlMe['username']),
]) ?></p>
<?php else: ?>
<p><?= __('whitelist.anon', [
    'hours'   => $wlSched ? __('whitelist.only_hours') : '',
    'captcha' => __(captchaProvider($cfg) === 'recaptcha_v3' ? 'whitelist.captcha_v3' : 'whitelist.captcha_std'),
]) ?></p>
<?php endif; ?>
<?php if ($wlCount !== null): ?>
<p class="wl-count"><?= __($wlCount === 1 ? 'whitelist.count_one' : 'whitelist.count_many',
                             ['n' => langNumber($wlCount)]) ?></p>
<?php endif; ?>
<ul class="wl-rules">
    <?php if (($cfg['whitelist_require_tracker'] ?? '0') === '1'): ?>
    <li><?= __('whitelist.rule_tracker', [
        'url' => sanitize($wlUdp ?: $wlHttp),
        'alt' => ($wlUdp && $wlHttp) ? __('whitelist.rule_tracker_alt') : '',
    ]) ?></li>
    <?php endif; ?>
    <li><?= __('whitelist.rule_max', ['n' => $wlMax]) ?></li>
    <li><?= _h($wlUsersMode ? 'whitelist.rule_ip_user' : 'whitelist.rule_ip_anon') ?></li>
    <li><?= __('whitelist.rule_remove') ?></li>
    <li><?= __('whitelist.rule_serve') ?></li>
</ul>

<div id="wl-alert" class="alert"></div>

<form id="wl-form" novalidate data-captcha-first="<?= captchaConfigured($cfg) && (($cfg['whitelist_submit_mode'] ?? 'public') !== 'users' || !usersEnabled($cfg)) ? 'always' : '0' ?>">
    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
    <div class="form-group">
        <label for="wl-input"><?= _h('whitelist.input_label') ?> <small class="form-hint">— <span id="wl-counter"><?= _h('js.app.wl_count_valid', ['n' => 0]) ?></span></small></label>
        <textarea id="wl-input" name="input" rows="6" maxlength="<?= $wlMax * 2100 ?>" data-max="<?= $wlMax ?>" placeholder="magnet:?xt=urn:btih:a1b2c3d4e5f6…&#10;a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2"></textarea>
        <div class="error-msg"><?= _h('whitelist.input_err') ?></div>
    </div>
<?php
    $wlSrcOn  = ($cfg['wl_allow_source_url'] ?? '0') === '1';
    $wlDescOn = ($cfg['wl_allow_description'] ?? '0') === '1';
    $wlFormats = richtextFormats($cfg);
    $wlReview = ($cfg['wl_content_review'] ?? '1') === '1';
    $wlMe = usersEnabled($cfg) ? currentUser($db) : null;
    $wlPubOn = $wlMe !== null && uploadsPublicEnabled($cfg) && userIdHasGrantedPermission($db, $cfg, (int)$wlMe['id'], 'uploads.public');
?>
<?php if ($wlPubOn): ?>
    <div class="form-group wl-visibility">
        <label class="search-check acc-check"><input type="checkbox" id="wl-public" name="submitter_public"><span class="search-check-box" aria-hidden="true"></span>
            <span><?= _h('whitelist.public_label') ?></span></label>
        <div class="form-hint"><?= __('whitelist.public_hint', ['url' => sanitize($baseUrl . '?action=u&name=' . rawurlencode($wlMe['username']))]) ?></div>
    </div>
<?php endif; ?>
<?php if ($wlSrcOn || $wlDescOn): ?>
    <div class="wl-extra">
        <p class="wl-extra-head"><?= __('whitelist.extra_head') ?></p>
        <?php if ($wlSrcOn): ?>
        <div class="form-group">
            <label for="wl-source"><?= _h('whitelist.source') ?> <small class="form-hint"><?= _h('whitelist.source_hint') ?></small></label>
            <input type="url" id="wl-source" name="source_url" maxlength="500" placeholder="https://example.org/torrents/12345">
            <div class="form-hint"><?= __('whitelist.source_note') ?></div>
        </div>
        <?php endif; ?>
        <?php if ($wlDescOn): ?>
        <div class="form-group">
            <label for="wl-desc"><?= _h('whitelist.desc') ?></label>
            <div class="rt-editor">
                <div class="rt-tabs">
                    <button type="button" class="rt-tab active" data-rt="write"><?= _h('whitelist.write') ?></button>
                    <button type="button" class="rt-tab" data-rt="preview"><?= _h('whitelist.preview') ?></button>
                    <span class="rt-counter" id="wl-desc-count"></span>
                    <?php if (count($wlFormats) > 1): ?>
                    <select id="wl-desc-format" name="description_format" class="rt-format" title="<?= _h('whitelist.format_title') ?>">
                        <?php foreach ($wlFormats as $wlf): ?>
                        <option value="<?= sanitize($wlf) ?>"><?= richtextFormatLabel($wlf) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php else: ?>
                    <input type="hidden" id="wl-desc-format" name="description_format" value="<?= sanitize($wlFormats[0]) ?>">
                    <span class="rt-format-fixed"><?= richtextFormatLabel($wlFormats[0]) ?></span>
                    <?php endif; ?>
                </div>
                <?= richtextToolbar('wl-desc', 'full', emojiPickerButton($db, $cfg, $baseUrl, 'description', 'wl-desc-emoji')) ?>
                <textarea id="wl-desc" name="description" rows="6" data-limit="<?= (int)richtextMaxChars($cfg) ?>" placeholder="<?= _h('whitelist.desc_ph') ?>"></textarea>
                <div class="rt-preview rt-body" id="wl-desc-preview" hidden></div>
            </div>
            <?php if (imagesMayUpload($db, $cfg, $wlMe)): ?>
            <?php $imgFor = 'wl-desc'; include __DIR__ . '/../partials/images_bar.php'; ?>
            <?php endif; ?>
            <details class="rt-syntax-fold">
    <summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i><?= _h('rt.syntax_help') ?></summary>
    <div class="form-hint" id="wl-desc-syntax"></div>
</details>
            <div class="form-hint" id="wl-desc-help"></div>
        </div>
        <?php endif; ?>
        <?php if ($wlReview): ?>
        <p class="form-hint"><?= __('whitelist.review_note') ?></p>
        <?php endif; ?>
        <p class="form-hint wl-desc-public" id="wl-desc-public"><?= contentPublicLine($wlMe, $baseUrl) ?></p>
    </div>
<?php endif; ?>
    <div class="form-center">
        <button type="submit" class="btn" id="wl-submit"><?= _h('whitelist.submit') ?></button>
    </div>
</form>

<div id="wl-probe" class="wl-probe" hidden>
    <h2><?= _h('whitelist.probe_head') ?></h2>
    <p class="form-hint" id="wl-probe-note" role="status"></p>
    <ul class="wl-probe-list" id="wl-probe-list"></ul>
</div>

<div id="wl-results" class="wl-results" hidden>
    <h2><?= _h('common.result') ?></h2>
    <div id="wl-results-list"></div>
</div>

<?php if ($wlUdp !== '' || $wlHttp !== ''): ?>
<h2 class="section-heading-spaced"><?= _h('whitelist.announce_head') ?></h2>
<p><?= __('whitelist.announce_note') ?></p>
<div class="code-block pos-relative">
    <button type="button" class="copy-btn ic-btn" data-copy="wl-announce-copy" aria-label="<?= _h('home.announce_copy') ?>" data-tip="<?= _h('home.announce_copy') ?>"><i class="bi bi-copy" aria-hidden="true"></i></button>
    <?php if ($wlHttp !== ''): ?><div class="label"><?= stripos($wlHttp, 'https://') === 0 ? 'HTTPS' : 'HTTP' ?></div><code><?= sanitize($wlHttp) ?></code><?php endif; ?>
    <?php if ($wlUdp !== ''): ?><div class="label label-top">UDP</div><code><?= sanitize($wlUdp) ?></code><?php endif; ?>
    <?php foreach ($wlExtra as $eu): ?><div class="label label-top">EXTRA</div><code><?= sanitize($eu) ?></code><?php endforeach; ?>
    <span id="wl-announce-copy" class="announce-hidden"><?= trim(implode(PHP_EOL, array_filter(array_merge([sanitize($wlHttp), sanitize($wlUdp)], array_map('sanitize', $wlExtra))))) ?></span>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../partials/hash_check.php'; ?>
<?php endif; ?>
