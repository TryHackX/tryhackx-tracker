<?php
      $shoutFa = emojiFaContext($cfg);
      $shoutFaWant = (string)($cfg['shout_emoji_fa'] ?? 'off');
      $shoutFaStyle = (string)($cfg['shout_emoji_fa_style'] ?? '');
      $shoutFaScope = emojiFaScope($cfg);
      $shoutFaCat = !empty($shoutFa['available']) ? emojiFaCatalogInfo($shoutFa) : null; ?>
<div class="settings-section" id="section-emoji" data-group="emoji" data-title="<?= _h('settings.shout_emoji_heading') ?>">
    <h2 class="h5"><i class="bi bi-emoji-smile"></i> <?= _h('settings.shout_emoji_heading') ?></h2>
    <small class="settings-hint d-block mb-2"><?= __('settings.emoji_intro', ['url' => '#section-shout']) ?></small>
    <small class="settings-hint d-block mb-3"><?= __('settings.shout_emoji_sub') ?></small>
    <div id="admin-shout-emoji">
        <?php if (!empty($shoutFa['available'])): ?>
        <div class="row g-3">
            <?= settingChoice('shout_emoji_fa', 4, settingWordsFor('shout_emoji_fa'), vars: ['n' => count($shoutFa['faces'])]) ?>
            <div class="col-md-4" data-setting="shout_emoji_fa_style">
                <label class="form-label" for="set-shout_emoji_fa_style"><?= _h('settings.shout_emoji_fa_style') ?></label>
                <select class="form-select bg-dark text-light border-secondary" name="shout_emoji_fa_style" id="set-shout_emoji_fa_style">
                    <option value="" <?= $shoutFaStyle === '' ? 'selected' : '' ?>><?= _h('settings.shout_emoji_fa_style_site', ['style' => (string)($shoutFa['setup']['styles'][$shoutFa['setup']['style']]['label'] ?? 'Solid')]) ?></option>
                    <?php foreach ($shoutFa['setup']['styles'] as $fk => $fst): if ($fk === 'brands') continue; ?>
                    <option value="<?= sanitize((string)$fk) ?>" <?= $shoutFaStyle === (string)$fk ? 'selected' : '' ?>><?= sanitize((string)$fst['label']) ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="settings-hint"><?= __('settings.shout_emoji_fa_style_hint') ?></small>
            </div>
            <div class="col-md-4" data-setting="shout_emoji_fa_scope"<?= $shoutFaWant === 'off' ? ' hidden' : '' ?>>
                <label class="form-label" for="set-shout_emoji_fa_scope"><?= _h('settings.shout_emoji_fa_scope') ?></label>
                <select class="form-select bg-dark text-light border-secondary" name="shout_emoji_fa_scope" id="set-shout_emoji_fa_scope">
                    <?php foreach (EMOJI_FA_SCOPES as $fsc): ?>
                    <option value="<?= $fsc ?>" <?= $shoutFaScope === $fsc ? 'selected' : '' ?>><?= _h('settings.shout_emoji_fa_scope_' . $fsc) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($shoutFaCat !== null): ?>
                <?php
                      $shoutFaN = langNumber((int)$shoutFaCat['icons']); ?>
                <small class="settings-hint"><?= __('settings.shout_emoji_fa_scope_hint', ['n' => $shoutFaN, 'c' => (int)$shoutFaCat['categories']]) ?></small>
                <?php else: ?>
                <small class="settings-hint"><?= __('settings.shout_emoji_fa_scope_noindex') ?></small>
                <?php endif; ?>
            </div>
        </div>
        <?php else: ?>
        <small class="settings-hint d-block" data-setting="shout_emoji_fa"><i class="bi bi-info-circle"></i> <?= _h('settings.shout_emoji_fa_unavailable') ?></small>
        <?php endif; ?>
    </div>
</div>

<div class="settings-section" id="section-emotes" data-group="emoji" data-title="<?= _h('settings.shout_emotes_manage') ?>">
    <h2 class="h5"><i class="bi bi-image"></i> <?= _h('settings.shout_emotes_manage') ?></h2>
    <small class="settings-hint d-block mb-3"><?= __('settings.shout_emotes_sub') ?></small>
    <div id="admin-emotes"
         data-max-kb="<?= (int)shoutEmoteMaxKb($cfg) ?>">
        <div class="row g-3">
            <?= settingSwitch('shout_emotes_enabled') ?>
            <?= settingSwitch('emotes_everywhere') ?>
            <?= settingSwitch('shout_stickers_enabled') ?>
            <?= settingSwitch('shout_emote_approval') ?>
            <?= settingNumber('shout_emote_max_kb') ?>
            <?= settingNumber('shout_emote_max_px') ?>
            <?= settingSwitch('shout_emote_member_svg') ?>
            <?= settingNumber('shout_emote_per_user') ?>
        </div>
        <div id="admin-emotes-waiting" class="admin-emotes-waiting mt-4" hidden></div>
        <div class="admin-emotes-head">
            <div class="form-label mb-0"><?= _h('settings.shout_emotes_list') ?></div>
            <span class="admin-emotes-count" id="admin-emotes-count" hidden></span>
        </div>
        <div id="admin-emotes-list" class="table-responsive mb-3"><span class="text-muted small"><?= _h('js.common.loading') ?></span></div>
        <div class="admin-emote-add">
            <h3 class="admin-emote-add-title h6"><i class="bi bi-plus-circle"></i> <?= _h('settings.shout_emotes_add_heading') ?></h3>
            <div class="ipl-drop ipl-drop-wide" id="admin-emote-drop">
                <i class="bi bi-file-earmark-image ipl-drop-icon"></i>
                <span class="ipl-drop-main"><u><?= _h('settings.shout_emote_drop_choose') ?></u> <?= _h('settings.fa_drop_or') ?></span>
                <span class="ipl-drop-sub"><?= _h('settings.shout_emote_drop_sub') ?></span>
                <input type="file" id="admin-emote-file" class="ipl-drop-input" accept=".svg,.png,.gif,.webp,image/svg+xml,image/png,image/gif,image/webp" aria-label="<?= _h('settings.shout_emote_drop_aria') ?>">
            </div>
            <div class="admin-emote-add-row">
                <input type="text" id="admin-emote-code" class="form-control form-control-sm bg-dark text-light border-secondary admin-emote-code-in"
                       maxlength="32" placeholder="<?= _h('settings.shout_emote_code_ph') ?>" aria-label="<?= _h('settings.shout_emote_code_label') ?>"
                       autocomplete="off" spellcheck="false">
                <input type="text" id="admin-emote-name" class="form-control form-control-sm bg-dark text-light border-secondary"
                       maxlength="60" placeholder="<?= _h('settings.shout_emote_name_ph') ?>" aria-label="<?= _h('settings.shout_emote_name_label') ?>"
                       autocomplete="off">
                <div class="form-check mb-0 admin-emote-stick-check">
                    <input class="form-check-input" type="checkbox" id="admin-emote-sticker">
                    <label class="form-check-label small" for="admin-emote-sticker"><?= _h('settings.shout_emote_sticker_label') ?></label>
                </div>
                <button type="button" class="btn btn-sm btn-info" id="admin-emote-upload"><i class="bi bi-plus-lg"></i> <?= _h('settings.sounds_upload') ?></button>
            </div>
        </div>
        <small class="settings-hint"><?= __('settings.shout_emotes_hint') ?></small>
    </div>
    <details class="gr-matrix-wrap mt-3" id="emote-matrix-wrap">
        <summary class="wl-small text-muted"><i class="bi bi-chevron-right gr-matrix-chev" aria-hidden="true"></i><?= _h('settings.emote_matrix_title') ?></summary>
        <small class="settings-hint d-block mt-2"><?= __('settings.shout_matrix_hint') ?></small>
        <div class="table-responsive mt-2"><table class="table table-dark table-sm gr-matrix" id="emote-matrix"></table></div>
    </details>
</div>
