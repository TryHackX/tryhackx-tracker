<?php
$emOn = shoutEmotesEnabled($cfg);
$emHere = shoutEnabled($cfg) && $emOn && shoutMayView($db, $cfg);

if (!$emHere):
?>
<h1><?= _h('shout.emotes_h1') ?></h1>
<p><?= _h('shout.not_found') ?></p>
<p><a class="btn btn-secondary" href="<?= $baseUrl ?>"><?= _h('common.back_home') ?></a></p>
<?php
    return;
endif;

$emStickersOn = shoutStickersEnabled($cfg);
$emApproval = shoutEmoteApproval($cfg);
$emAuto = userCan($db, $cfg, 'shout.emote_auto');

$emMe    = usersEnabled($cfg) ? currentUser($db) : null;
$emMeId  = (int)($emMe['id'] ?? 0);
$emMayUp = $emMeId > 0 && userCan($db, $cfg, 'shout.upload_emote');

$emAll  = shoutEmotes($db, $cfg, $emMeId <= 0);
$emMine = [];
$emList = [];
$emSticks = [];
foreach ($emAll as $e) {
    $enabled = !isset($e['enabled']) || (int)$e['enabled'] === 1;
    if ($emMeId > 0 && (int)($e['uploaded_by'] ?? 0) === $emMeId) $emMine[] = $e;
    if (!$enabled) continue;
    if (!empty($e['is_sticker']) && $emStickersOn) $emSticks[] = $e;
    else $emList[] = $e;
}

$emNames = [];
$emPics = [];
$emWho = function (array $e) use ($db, $cfg, $baseUrl, &$emNames, &$emPics): string {
    $uid = (int)($e['uploaded_by'] ?? 0);
    if ($uid <= 0) return '';
    if (!array_key_exists($uid, $emNames)) {
        $u = userFindById($db, $uid);
        $emNames[$uid] = (string)($u['username'] ?? '');
        $emPics[$uid] = $u ? userAvatarHtml($u, 20, $baseUrl, 'avatar emote-av', $cfg) : '';
    }
    return $emNames[$uid];
};
$emPic = function (array $e) use (&$emPics): string { return $emPics[(int)($e['uploaded_by'] ?? 0)] ?? ''; };

$emChip = function (string $code) : void {
    ?><button type="button" class="emote-copy" data-emote-copy=":<?= sanitize($code) ?>:"
              title="<?= _h('js.shout.emote_copy_title') ?>">:<?= sanitize($code) ?>:</button><?php
};

$emCard = function (array $e, bool $sticker) use ($baseUrl, $emWho, $emPic, $emChip): void {
    $code = (string)($e['code'] ?? '');
    $name = (string)($e['name'] ?? $code);
    $who  = $emWho($e);
    ?>
    <div class="emote-card" data-id="<?= (int)($e['id'] ?? 0) ?>" data-code="<?= sanitize($code) ?>">
        <div class="emote-shot"><img class="<?= $sticker ? 'shout-sticker' : 'shout-emote' ?>" src="<?= sanitize(shoutEmoteUrl($e, $baseUrl)) ?>"
             alt="<?= sanitize(':' . $code . ':') ?>" title="<?= sanitize($name) ?>" loading="lazy"></div>
        <?php $emChip($code); ?>
        <span class="emote-name"><?= sanitize($name) ?></span>
        <?php if ($who !== ''): ?>
        <span class="emote-by text-muted"><?= __('shout.emote_by', ['name' =>
            '<a class="av-who" href="' . $baseUrl . '?action=u&amp;name=' . urlencode($who) . '">' . $emPic($e) . sanitize($who) . '</a>']) ?></span>
        <?php else: ?>
        <span class="emote-by text-muted"><?= _h('shout.emote_shipped') ?></span>
        <?php endif; ?>
    </div>
    <?php
};

$emMaxKb = max(8, min(512, (int)($cfg['shout_emote_max_kb'] ?? 64) ?: 64));
$emMaxPx = max(32, min(512, (int)($cfg['shout_emote_max_px'] ?? 128) ?: 128));
$emPer   = max(1, min(200, (int)($cfg['shout_emote_per_user'] ?? 20) ?: 20));
$emSvg   = shoutEmoteMemberSvg($cfg);
?>
<h1><?= _h('shout.emotes_h1') ?></h1>
<p class="emote-intro"><?= __('shout.emotes_intro') ?></p>
<input type="hidden" id="shout-csrf" value="<?= $csrfToken ?>">

<div id="emotes-page" class="emotes-page">

    <h2 class="section-heading-spaced"><?= _h('shout.emotes_h1') ?> <span class="text-muted emote-count">(<?= count($emList) ?>)</span></h2>
    <div class="emote-grid" id="emote-list">
        <?php if (!$emList): ?>
        <p class="emote-empty text-muted"><?= _h('shout.emotes_none') ?></p>
        <?php endif; ?>
        <?php foreach ($emList as $e) $emCard($e, false); ?>
    </div>

    <?php if ($emStickersOn): ?>
    <h2 class="section-heading-spaced"><?= _h('js.shout.tab_stickers') ?> <span class="text-muted emote-count">(<?= count($emSticks) ?>)</span></h2>
    <p class="form-hint"><?= _h('shout.stickers_hint') ?></p>
    <div class="emote-grid emote-grid-big" id="emote-stickers">
        <?php if (!$emSticks): ?>
        <p class="emote-empty text-muted"><?= _h('shout.emotes_none') ?></p>
        <?php endif; ?>
        <?php foreach ($emSticks as $e) $emCard($e, true); ?>
    </div>
    <?php endif; ?>

    <?php if ($emMayUp): ?>
    <h2 class="section-heading-spaced"><?= _h('shout.emote_add_head') ?></h2>
    <div class="emote-upload" id="emote-upload" data-max-kb="<?= $emMaxKb ?>">
        <div class="emote-drop" id="emote-drop" tabindex="0" role="button" aria-label="<?= _h('shout.emote_drop_aria') ?>">
            <i class="bi bi-file-earmark-image emote-drop-icon" aria-hidden="true"></i>
            <span class="emote-drop-main"><u><?= _h('js.shout.drop_choose') ?></u> <?= _h('js.shout.drop_or') ?></span>
            <span class="emote-drop-sub"><?= __('shout.emote_drop_sub', ['kinds' => $emSvg ? 'SVG, PNG, GIF, WebP' : 'PNG, GIF, WebP', 'kb' => $emMaxKb, 'px' => $emMaxPx]) ?></span>
            <input type="file" tabindex="-1" id="emote-file" class="emote-drop-input" accept="<?= $emSvg ? '.svg,image/svg+xml,' : '' ?>.png,.gif,.webp,image/png,image/gif,image/webp" aria-label="<?= _h('shout.emote_drop_aria') ?>">
        </div>
        <div class="emote-fields">
            <div class="form-group">
                <label for="emote-code"><?= _h('shout.emote_code') ?></label>
                <input type="text" id="emote-code" maxlength="32" autocomplete="off" spellcheck="false" placeholder="flame">
                <div class="form-hint"><?= _h('shout.emote_code_hint') ?></div>
            </div>
            <div class="form-group">
                <label for="emote-name"><?= _h('shout.emote_name') ?></label>
                <input type="text" id="emote-name" maxlength="60" autocomplete="off" placeholder="<?= _h('shout.emote_name_ph') ?>">
                <div class="form-hint"><?= _h('shout.emote_name_hint') ?></div>
            </div>
        </div>
        <div class="emote-acts">
            <?php if ($emStickersOn): ?>
            <label class="search-check emote-stick-check"><input type="checkbox" id="emote-sticker"><span class="search-check-box" aria-hidden="true"></span>
                <span><?= _h('shout.emote_is_sticker') ?></span></label>
            <?php endif; ?>
            <button type="button" class="btn btn-small" id="emote-send"><?= _h('shout.emote_upload') ?></button>
            <span class="emote-note" id="emote-note" role="status"></span>
        </div>
        <p class="form-hint emote-limits"><?= __('shout.emote_limits', ['kb' => $emMaxKb, 'px' => $emMaxPx, 'n' => $emPer]) ?><?php
            if ($emApproval && !$emAuto): ?> <?= _h('shout.emote_approval_note') ?><?php
            elseif ($emApproval): ?> <?= _h('shout.emote_approval_skip') ?><?php endif;
            if ($emStickersOn): ?> <?= _h('shout.emote_is_sticker_hint') ?><?php endif; ?></p>
    </div>
    <?php endif; ?>

    <?php if ($emMayUp || $emMine): ?>
    <h2 class="section-heading-spaced"><?= _h('shout.emote_mine_head') ?> <span class="text-muted emote-count">(<?= count($emMine) . ($emMayUp ? '/' . $emPer : '') ?>)</span></h2>
    <?php if (!$emMayUp): ?>
    <p class="form-hint"><?= _h('shout.emote_mine_only') ?> <span class="emote-note" id="emote-note" role="status"></span></p>
    <?php endif; ?>
    <div class="emote-grid" id="emote-mine">
        <?php if (!$emMine): ?>
        <p class="emote-empty text-muted"><?= _h('shout.emote_mine_none') ?></p>
        <?php endif; ?>
        <?php foreach ($emMine as $e): ?>
        <?php $emOff = isset($e['enabled']) && (int)$e['enabled'] !== 1;
              $emWait = !empty($e['waiting']); ?>
        <div class="emote-card" data-id="<?= (int)($e['id'] ?? 0) ?>" data-code="<?= sanitize((string)($e['code'] ?? '')) ?>">
            <div class="emote-shot"><img class="<?= !empty($e['is_sticker']) ? 'shout-sticker' : 'shout-emote' ?>" src="<?= sanitize(shoutEmoteUrl($e, $baseUrl)) ?>"
                 alt="<?= sanitize(':' . (string)($e['code'] ?? '') . ':') ?>" loading="lazy"></div>
            <?php $emChip((string)($e['code'] ?? '')); ?>
            <span class="emote-name"><?= sanitize((string)($e['name'] ?? '')) ?></span>
            <?php if ($emWait): ?>
            <span class="emote-wait" title="<?= _h('js.shout.emote_waiting_hint') ?>"><?= _h('js.shout.emote_waiting') ?></span>
            <?php elseif ($emOff): ?>
            <span class="emote-off"><?= _h('shout.emote_disabled') ?></span>
            <?php endif; ?>
            <button type="button" class="emote-del" data-id="<?= (int)($e['id'] ?? 0) ?>"><?= _h('common.delete') ?></button>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <p class="emote-back"><a class="btn btn-secondary btn-small" href="<?= sanitize(shoutNavUrl($cfg, $baseUrl)) ?>"><?= _h('shout.open_page') ?></a></p>
</div>
