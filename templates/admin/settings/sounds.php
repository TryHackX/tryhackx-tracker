<div class="settings-section" id="section-sounds" data-group="sounds" data-title="<?= _h('settings.sounds_heading') ?>">
    <h2 class="h5"><i class="bi bi-volume-up"></i> <?= _h('settings.sounds_heading') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.sounds_intro') ?></small>
    <?php
    $sndLib = soundLibrary($db, $baseUrl);
    $sndShipped = []; $sndOwn = [];
    foreach ($sndLib as $sndE) { if (!empty($sndE['custom'])) $sndOwn[] = $sndE; else $sndShipped[] = $sndE; }
    usort($sndOwn, fn(array $a, array $b): int => strcasecmp((string)$a['name'], (string)$b['name']));
    $sndOptions = function (string $cur) use ($sndShipped, $sndOwn): string {
        $opt = fn(array $e): string => '<option value="' . sanitize((string)$e['id']) . '"'
            . ($cur === $e['id'] ? ' selected' : '') . '>' . sanitize((string)$e['name']) . '</option>';
        $html = '<option value=""' . ($cur === '' ? ' selected' : '') . '>' . _h('settings.sounds_none') . '</option>';
        if ($sndShipped) $html .= '<optgroup label="' . _h('settings.sounds_group_shipped') . '">' . implode('', array_map($opt, $sndShipped)) . '</optgroup>';
        if ($sndOwn) $html .= '<optgroup label="' . _h('settings.sounds_group_own') . '" data-sound-own>' . implode('', array_map($opt, $sndOwn)) . '</optgroup>';
        return $html;
    };
    $sound = static fn(string $kind, string $hint = 'sounds_default_hint'): string => settingSound($kind, $sndOptions((string)($cfg['sound_default_' . $kind] ?? '')), $hint);
    ?>
    <div class="row g-3">
        <?= settingSwitch('sounds_enabled', label: 'sounds_heading') ?>
        <?= $sound('notification') ?>
        <?= $sound('message_friend') ?>
        <?= $sound('message') ?>
        <?php if (shoutEnabled($cfg)): ?>
        <?= $sound('shout_friend') ?>
        <?= $sound('shout') ?>
        <?= $sound('mention') ?>
        <?php endif; ?>
        <?php if (commentsEnabled($cfg)): ?>
        <?= $sound('comment', 'sounds_default_comment_hint') ?>
        <?= $sound('comment_mention') ?>
        <?= $sound('comment_reply') ?>
        <?php endif; ?>
    </div>
    <div class="mt-4" id="admin-sounds" data-max-bytes="<?= (int)SOUNDS_MAX_BYTES ?>" data-max-count="<?= (int)SOUNDS_MAX_CUSTOM ?>">
        <div class="admin-sounds-head">
            <div class="form-label mb-0"><?= _h('settings.sounds_custom') ?></div>
            <span class="admin-sounds-count" id="admin-sounds-count" hidden></span>
        </div>
        <div id="admin-sounds-list" class="mb-3"><span class="text-muted small"><?= _h('js.common.loading') ?></span></div>
        <div class="admin-sound-add">
            <h3 class="admin-sound-add-title h6"><i class="bi bi-plus-circle"></i> <?= _h('settings.sounds_add_heading') ?></h3>
            <div class="ipl-drop ipl-drop-wide" id="admin-sound-drop">
                <i class="bi bi-file-earmark-music ipl-drop-icon"></i>
                <span class="ipl-drop-main"><u><?= _h('settings.sounds_drop_choose') ?></u> <?= _h('settings.fa_drop_or') ?></span>
                <span class="ipl-drop-sub"><?= _h('settings.sounds_drop_sub') ?></span>
                <input type="file" id="admin-sound-file" class="ipl-drop-input" accept=".mp3,.ogg,.wav,audio/mpeg,audio/ogg,audio/wav" aria-label="<?= _h('settings.sounds_drop_aria') ?>">
            </div>
            <div class="admin-sound-add-row">
                <input type="text" id="admin-sound-name" class="form-control form-control-sm bg-dark text-light border-secondary"
                       maxlength="<?= (int)SOUNDS_NAME_MAX ?>" placeholder="<?= _h('settings.sounds_name_ph') ?>"
                       aria-label="<?= _h('settings.sounds_name_label') ?>" autocomplete="off" spellcheck="false">
                <button type="button" class="btn btn-sm btn-info" id="admin-sound-upload"><i class="bi bi-plus-lg"></i> <?= _h('settings.sounds_upload') ?></button>
            </div>
        </div>
        <small class="settings-hint"><?= __('settings.sounds_custom_hint') ?></small>
    </div>
</div>
