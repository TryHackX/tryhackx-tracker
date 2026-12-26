<?php
if (!shoutMayView($db, $cfg)) return;

$shoutLimit  = isset($shoutLimit) ? max(1, min(500, (int)$shoutLimit)) : shoutWidgetRows($cfg);
$shoutOnPage = !empty($shoutOnPage);
$shoutFmt    = shoutFormat($cfg);
$shoutMax    = shoutMaxChars($cfg);
$shoutCsrf   = $csrfToken ?? generateCsrfToken();

$shoutMe = usersEnabled($cfg) ? currentUser($db) : null;
$shoutMeRow = is_array($shoutMe) ? $shoutMe : [];
if (!isset($shoutMeRow['id'])) $shoutMeRow['id'] = 0;
$shoutMod    = $shoutMeRow['id'] > 0 && userIdHasPermission($db, $cfg, (int)$shoutMeRow['id'], 'shout.moderate');

$shoutLive   = shoutLiveSecondsFor($cfg, (int)$shoutMeRow['id'] <= 0);

$shoutWho = function (array $s) use ($baseUrl, $cfg): string {
    $name = (string)($s['user'] ?? '');
    $attrs = 'class="shout-who" title="' . sanitize($name) . '"';
    $pic = userAvatarHtml(['username' => $name, 'avatar' => (string)($s['avatar'] ?? '')], 20, $baseUrl, 'avatar shout-av', $cfg);
    return (int)($s['user_id'] ?? 0) > 0
        ? '<a ' . $attrs . ' href="' . $baseUrl . '?action=u&amp;name=' . urlencode($name) . '">' . $pic . sanitize($name) . '</a>'
        : '<span ' . $attrs . '>' . $pic . sanitize($name) . '</span>';
};

$shoutNow    = shoutClock($db)['now'];
$shoutList   = shoutRows($db, $cfg, $shoutMeRow, $shoutLimit);
$shoutNewest = $shoutList ? (int)$shoutList[count($shoutList) - 1]['id'] : 0;
$shoutOldest = $shoutList ? (int)$shoutList[0]['id'] : 0;
$shoutMore   = shoutHasOlder($db, $shoutOldest);
$shoutPin    = shoutPinned($db, $cfg, $shoutMeRow);

$shoutPost = shoutMayPost($db, $cfg, $shoutMe);
$shoutWhy  = '';
if (empty($shoutPost['ok'])) {
    $reason = (string)($shoutPost['reason'] ?? 'no_permission');
    if (!in_array($reason, ['disabled', 'login', 'no_permission', 'muted'], true)) $reason = 'no_permission';
    $shoutWhy = $reason === 'muted' ? mutedRefusal($shoutMe, $cfg)['message'] : __('shout.closed_' . $reason);
}
$shoutRules = shoutRules($cfg);
$shoutBoth  = shoutPlacement($cfg) === 'both';
$shoutOrder = shoutOrder($cfg);
$shoutTop   = $shoutOrder === 'top';

$shoutEdited = function (array $s, string $id = ''): string {
    if (empty($s['edited'])) return '';
    $mod = !empty($s['edited_mod']);
    $at = (string)($s['edited_at'] ?? '');
    return '<span class="shout-edited' . ($mod ? ' shout-edited-mod' : '') . '"'
         . ($id !== '' ? ' id="' . sanitize($id) . '"' : '')
         . ' title="' . _h($mod ? 'js.shout.edited_mod_title' : 'js.shout.edited_title', ['at' => $at]) . '"'
         . ' data-at="' . sanitize($at) . '">' . _h($mod ? 'js.shout.edited_mod' : 'js.shout.edited') . '</span>';
};

$shoutInActs = '<div class="shout-in-acts">'
    . '<button type="button" class="shout-emoji-btn" id="shout-emoji" aria-haspopup="dialog"'
    . ' aria-expanded="false" title="' . _h('js.shout.emoji') . '"'
    . ' aria-label="' . _h('js.shout.emoji') . '"><i class="bi bi-emoji-smile" aria-hidden="true"></i></button>'
    . '<button type="button" class="shout-send-btn" id="shout-send" title="' . _h('shout.send') . '">'
    . _h('shout.send') . '</button>'
    . '</div>';

$shoutEmotesOn   = shoutEmotesEnabled($cfg);
$shoutStickersOn = $shoutEmotesOn && shoutStickersEnabled($cfg);

$shoutEmojiFiles = emojiDataFiles($baseUrl);
$shoutFaMode = emojiFaContext($cfg)['mode'];
$shoutFaVer  = $shoutFaMode !== 'off' ? emojiFaVersion($cfg) : '';
?>
<div id="shoutbox" class="shoutbox<?= $shoutOnPage ? ' shoutbox-page' : '' ?>"
     data-newest="<?= $shoutNewest ?>"
     data-oldest="<?= $shoutOldest ?>"
     data-now="<?= $shoutNow ?>"
     data-live="<?= $shoutLive ?>"
     data-max="<?= $shoutMax ?>"
     data-format="<?= sanitize($shoutFmt) ?>"
     data-may-moderate="<?= $shoutMod ? '1' : '0' ?>"
     data-me="<?= (int)$shoutMeRow['id'] ?>"
     data-emotes="<?= $shoutEmotesOn ? '1' : '0' ?>"
     data-stickers="<?= $shoutStickersOn ? '1' : '0' ?>"
     data-emoji-files="<?= sanitize((string)json_encode($shoutEmojiFiles, JSON_UNESCAPED_SLASHES)) ?>"
     data-emoji-fa="<?= sanitize($shoutFaMode) ?>"
     data-emoji-fa-v="<?= sanitize($shoutFaVer) ?>"
     data-order="<?= sanitize($shoutOrder) ?>"
     data-page="<?= $shoutOnPage ? '1' : '0' ?>"
     data-csrf="shout-csrf">
    <input type="hidden" id="shout-csrf" value="<?= $shoutCsrf ?>">
    <?php if (!empty($shoutPost['ok']) && !$shoutTop): ?>
    <a class="pm-sr skip-here" id="shout-skip" href="#shout-body"><?= _h('shout.skip_to_write') ?></a>
    <?php endif; ?>
    <div class="shout-head">
        <?php if ($shoutOnPage): ?>
        <h1 class="shout-title"><?= _h('shout.h1') ?></h1>
        <?php endif; ?>
        <?php if ($shoutEmotesOn): ?>
        <a class="shout-emotes-link" href="<?= $baseUrl ?>?action=emotes"><?= _h('shout.emotes_h1') ?></a>
        <?php endif; ?>
        <?php if ($shoutBoth && !$shoutOnPage): ?>
        <a class="shout-open" href="<?= sanitize(shoutNavUrl($cfg, $baseUrl)) ?>"><?= _h('shout.open_page') ?></a>
        <?php endif; ?>
        <?php
        ob_start(); ?>
        <button type="button" class="btn btn-secondary btn-small shout-older" id="shout-older"<?= $shoutMore ? '' : ' hidden' ?>><?= _h('shout.older') ?></button>
        <?php
        $shoutOlderHtml = (string)ob_get_clean();
        if (!$shoutTop) echo $shoutOlderHtml;
        ?>
        <button type="button" class="shout-refresh" id="shout-refresh"
                title="<?= _h('shout.refresh') ?>" aria-label="<?= _h('shout.refresh') ?>">
            <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
        </button>
    </div>
    <div class="shout-pinned" id="shout-pinned"<?= $shoutPin ? ' data-id="' . (int)$shoutPin['id'] . '"' : ' hidden' ?>>
        <?php if ($shoutPin): ?>
        <span class="shout-pin-icon" aria-hidden="true"><i class="bi bi-pin-angle-fill"></i></span>
        <?= $shoutWho($shoutPin) ?>
        <?= $shoutEdited($shoutPin, 'shout-pinned-ed') ?>
        <span class="shout-body rt-body"><?= $shoutPin['html'] ?? '' ?></span>
        <?php if ($shoutMod): ?>
        <button type="button" class="shout-unpin" title="<?= _h('js.shout.unpin_title') ?>" aria-label="<?= _h('js.shout.unpin') ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php ob_start(); ?>
    <div class="shout-list-wrap<?= $shoutTop ? ' shout-list-wrap-top' : '' ?>">
    <div class="shout-empty text-muted" id="shout-empty"<?= $shoutList ? ' hidden' : '' ?>><?= _h('shout.empty') ?></div>
    <p class="pm-sr" id="shout-list-keys"><?= _h('shout.list_keys') ?></p>
    <div class="shout-list" id="shout-list" tabindex="0" role="log" aria-live="polite" aria-relevant="additions" aria-label="<?= _h('shout.list_label') ?>" aria-describedby="shout-list-keys">
        <?php foreach ($shoutTop ? array_reverse($shoutList) : $shoutList as $s): ?>
        <div class="shout-row<?= !empty($s['own']) ? ' shout-row-own' : '' ?><?= !empty($s['mentions_me']) ? ' shout-row-mention' : '' ?><?= !empty($s['system']) ? ' shout-row-system' : '' ?>"
             id="shout-<?= (int)$s['id'] ?>"
             data-id="<?= (int)$s['id'] ?>" data-user="<?= sanitize((string)($s['user'] ?? '')) ?>">
            <?= $shoutWho($s) ?>
            <span class="shout-time" title="<?= sanitize((string)($s['at'] ?? '')) ?>"><?php if ((string)($s['day'] ?? '') !== ''): ?><span class="shout-dow" data-dow="<?= (int)($s['dow'] ?? 0) ?>"><?= sanitize((string)$s['day']) ?></span> <?php endif; ?><?= sanitize((string)($s['time'] ?? '')) ?></span>
            <?= $shoutEdited($s, 'shout-ed-' . (int)$s['id']) ?>
            <?php if (!empty($s['blocked'])): ?>
            <span class="shout-fold text-muted" id="shout-fold-<?= (int)$s['id'] ?>"><span><?= _h('js.shout.blocked') ?></span> <button type="button" class="shout-show" aria-expanded="false"><?= _h('js.shout.show') ?></button></span>
            <?php endif; ?>
            <span class="shout-body rt-body"<?= !empty($s['blocked']) ? ' hidden' : '' ?>><?= $s['html'] ?? '' ?></span>
            <?php $shoutPinOn = !empty($s['pinned']); ?>
            <?php $shoutRepOn = !empty($s['reported']); ?>
            <?php if ($shoutMod || !empty($s['editable']) || !empty($s['deletable']) || !empty($s['can_report'])):
                $shoutPinIcon = $shoutPinOn ? 'bi-pin-angle-fill' : 'bi-pin-angle';
                $shoutRepIcon = $shoutRepOn ? 'bi-flag-fill' : 'bi-flag';
                $shoutCtl = [];
                if (!empty($s['editable'])) {
                    $shoutCtl[] = '<button type="button" class="shout-edit" title="' . _h('js.shout.edit_title') . '" aria-label="' . _h('js.common.edit') . '"'
                        . ((int)($s['edit_left'] ?? 0) > 0 ? ' data-left="' . (int)$s['edit_left'] . '"' : '') . '><i class="bi bi-pencil" aria-hidden="true"></i></button>';
                }
                if ($shoutMod) {
                    $shoutCtl[] = '<button type="button" class="shout-pin' . ($shoutPinOn ? ' shout-pin-on' : '') . '" title="' . _h($shoutPinOn ? 'js.shout.unpin_title' : 'js.shout.pin_title')
                        . '" aria-label="' . _h($shoutPinOn ? 'js.shout.unpin' : 'js.shout.pin') . '"><i class="bi ' . $shoutPinIcon . '" aria-hidden="true"></i></button>';
                }
                if (!empty($s['deletable'])) {
                    $shoutCtl[] = '<button type="button" class="shout-del" title="' . _h('js.shout.delete_title') . '" aria-label="' . _h('common.delete') . '"'
                        . ((int)($s['del_left'] ?? 0) > 0 ? ' data-left="' . (int)$s['del_left'] . '"' : '') . '><i class="bi bi-trash" aria-hidden="true"></i></button>';
                }
                if (!empty($s['can_report'])) {
                    $shoutCtl[] = '<button type="button" class="shout-report' . ($shoutRepOn ? ' shout-report-on' : '') . '" title="' . _h($shoutRepOn ? 'js.shout.reported_title' : 'js.shout.report_title')
                        . '" aria-label="' . _h($shoutRepOn ? 'js.shout.reported' : 'js.shout.report') . '"' . ($shoutRepOn ? ' aria-pressed="true"' : '')
                        . '><i class="bi ' . $shoutRepIcon . '" aria-hidden="true"></i></button>';
                } ?>
            <span class="shout-ctl"><?= implode('', $shoutCtl) ?></span>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <button type="button" class="shout-jump" id="shout-jump" hidden title="<?= _h('js.shout.new_lines_title') ?>"><i class="bi <?= $shoutTop ? 'bi-arrow-up' : 'bi-arrow-down' ?>" aria-hidden="true"></i> <span class="shout-jump-text"><?= _h('js.shout.new_lines') ?></span> <span class="shout-jump-n"></span></button>
    </div>
    <?php
    $shoutListHtml = (string)ob_get_clean();
    if (!$shoutTop) echo $shoutListHtml;
    ?>

    <?php if ($shoutRules !== ''): ?>
    <p class="shout-rules text-muted"><?= sanitize($shoutRules) ?></p>
    <?php endif; ?>

    <?php if (empty($shoutPost['ok'])): ?>
    <div class="shout-closed"><?= sanitize($shoutWhy) ?></div>
    <?php else: ?>
    <div class="shout-compose">
        <?php if ($shoutFmt === 'plain'): ?>
        <div class="shout-input-wrap">
            <textarea id="shout-body" class="pm-input shout-input" rows="2" maxlength="<?= $shoutMax ?>" placeholder="<?= _h('shout.write_ph') ?>" aria-label="<?= _h('shout.write_ph') ?>"></textarea>
            <?= $shoutInActs ?>
        </div>
        <?php else: ?>
        <div class="rt-editor pm-editor shout-editor">
            <div class="rt-tabs">
                <button type="button" class="rt-tab active" data-rt="write"><?= _h('whitelist.write') ?></button>
                <button type="button" class="rt-tab" data-rt="preview"><?= _h('whitelist.preview') ?></button>
                <select id="shout-body-format" class="rt-format" title="<?= _h('whitelist.format_title') ?>">
                    <?php foreach (shoutFormatChoices($cfg) as $sbf): ?>
                    <option value="<?= sanitize($sbf) ?>"<?= $shoutFmt === $sbf ? ' selected' : '' ?>><?= richtextFormatLabel($sbf) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= richtextToolbar('shout-body', 'shout') ?>
                <span class="shout-count text-muted" id="shout-count"></span>
            </div>
            <div class="shout-input-wrap">
                <textarea id="shout-body" class="pm-input shout-input" rows="2" maxlength="<?= $shoutMax ?>" placeholder="<?= _h('shout.write_ph') ?>" aria-label="<?= _h('shout.write_ph') ?>"></textarea>
                <?= $shoutInActs ?>
            </div>
            <div class="rt-preview rt-body" id="shout-body-preview" hidden></div>
        </div>
        <?php endif; ?>
        <div class="shout-acts">
            <?php if ($shoutFmt !== 'plain'): ?>
            <details class="rt-syntax-fold">
                <summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i><?= _h('shout.syntax_help') ?></summary>
                <div class="form-hint" id="shout-body-syntax"></div>
            </details>
            <?php else: ?>
            <span class="shout-hint text-muted"><?= _h('shout.enter_hint') ?></span>
            <span class="shout-count text-muted" id="shout-count"></span>
            <?php endif; ?>
        </div>
        <?php if ($shoutFmt !== 'plain'): ?>
        <div class="form-hint" id="shout-body-help"></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="shout-note" id="shout-note" role="status"></div>
    <?php if ($shoutTop) { echo $shoutListHtml; echo $shoutOlderHtml; } ?>
</div>
