<div class="modal fade" id="settingsConfirmModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content bg-dark">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5"><i class="bi bi-shield-lock text-warning"></i> <?= _h('settings.confirm_title') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="text-light mb-3" style="font-size:0.9rem;" id="settings-confirm-body"></p>
                <form id="settings-confirm-form">
                    <div class="mb-3">
                        <label for="settings-confirm-password" class="form-label" style="font-size:0.85rem;color:#bbb;"><?= _h('a.wl.admin_password') ?></label>
                        <input type="text" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
                        <span class="pw-field"><input type="password" autocomplete="current-password" class="form-control bg-dark text-light border-secondary" id="settings-confirm-password" required><?= passwordEye() ?></span>
                    </div>
                    <div class="d-flex justify-content-center gap-2 mt-3">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                        <button type="submit" class="btn btn-warning btn-sm text-dark"><i class="bi bi-check-lg"></i> <?= _h('settings.confirm_submit') ?></button>
                    </div>
                </form>
                <div id="settings-confirm-alert" class="mt-2"></div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="langTextsModal" tabindex="-1" aria-labelledby="lang-texts-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable modal-lg">
        <div class="modal-content bg-dark text-light border-secondary">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5" id="lang-texts-title"><i class="bi bi-pencil"></i> <?= _h('settings.own_title') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <label for="lang-texts-q" class="form-label"><?= _h('settings.own_find') ?></label>
                <input type="search" id="lang-texts-q" class="form-control bg-dark text-light border-secondary" maxlength="500" autocomplete="off" placeholder="<?= _h('settings.own_find_ph') ?>">
                <small class="settings-hint d-block mt-1"><?= _h('settings.own_hint') ?></small>
                <p class="lt-count" id="lang-texts-count" role="status"></p>
                <div id="lang-texts-list"></div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="settingsHistoryModal" tabindex="-1" aria-labelledby="settings-history-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content bg-dark text-light border-secondary">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5" id="settings-history-title"><i class="bi bi-clock-history"></i> <?= _h('settings.history_title') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="settings-hint mb-3"><?= _h('settings.history_hint') ?></p>
                <div id="settings-history-list"></div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="settingsMovedModal" tabindex="-1" aria-labelledby="settings-moved-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bg-dark text-light border-secondary">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5" id="settings-moved-title"><i class="bi bi-people text-warning"></i> <?= _h('settings.moved_title') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="mb-3"><?= _h('settings.moved_body') ?></p>
                <div class="table-responsive">
                    <table class="table table-dark table-sm mb-0">
                        <thead><tr><th><?= _h('settings.moved_col_setting') ?></th><th><?= _h('settings.moved_col_theirs') ?></th><th><?= _h('settings.moved_col_mine') ?></th></tr></thead>
                        <tbody id="settings-moved-list"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer border-secondary">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="settings-moved-theirs"><?= _h('settings.moved_theirs') ?></button>
                <button type="button" class="btn btn-sm btn-warning text-dark" id="settings-moved-mine"><?= _h('settings.moved_mine') ?></button>
            </div>
        </div>
    </div>
</div>

<div class="toast-container position-fixed top-0 start-50 translate-middle-x p-3" id="toast-container" style="z-index: 1080;"></div>

<div class="modal fade" id="langDupModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bg-dark text-light">
            <div class="modal-header">
                <h2 class="modal-title h5"><i class="bi bi-files text-info"></i> <?= _h('settings.langdup_title') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="wl-small text-muted"><?= _h('settings.langdup_intro_before') ?> <strong id="ld-source">—</strong> <?= __('settings.langdup_intro_after') ?></p>
                <div class="mb-2">
                    <label class="form-label wl-small" for="ld-code"><?= _h('settings.langdup_code') ?></label>
                    <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary"
                           id="ld-code" maxlength="3" autocomplete="off" spellcheck="false" placeholder="de">
                    <div class="settings-hint"><?= __('settings.langdup_code_hint') ?></div>
                </div>
                <div class="alert alert-danger py-2 wl-small d-none" id="ld-msg"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                <button type="button" class="btn btn-sm btn-info" id="ld-submit"><?= _h('settings.langdup_submit') ?></button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="langUploadModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content bg-dark text-light">
            <div class="modal-header">
                <h2 class="modal-title h5"><i class="bi bi-translate text-info"></i> <?= _h('settings.langup_title') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <div class="lang-step">
                    <span class="lang-step-num">1</span>
                    <div class="lang-step-body">
                        <h3 class="h6"><?= _h('settings.langup_step1') ?></h3>
                        <p class="wl-small text-muted mb-0"><?= _h('settings.langup_step1_text') ?></p>
                    </div>
                </div>
                <div class="lang-step">
                    <span class="lang-step-num">2</span>
                    <div class="lang-step-body">
                        <h3 class="h6"><?= _h('settings.langup_step2') ?></h3>
                        <div class="lang-pick">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button"
                                        id="lu-pick" data-bs-toggle="dropdown" data-bs-auto-close="true" aria-expanded="false">
                                    <span id="lu-pick-label"><?= _h('settings.langup_pick') ?></span>
                                </button>
                                <ul class="dropdown-menu wl-dd-menu lang-dd-scroll" id="lu-menu" aria-labelledby="lu-pick"></ul>
                            </div>
                            <span class="wl-small text-muted"><?= _h('settings.langup_or_code') ?></span>
                            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary lang-code-input"
                                   id="lu-code" maxlength="3" autocomplete="off" spellcheck="false" placeholder="de" aria-label="<?= _h('settings.langup_or_code') ?>">
                        </div>
                        <div class="wl-small mt-1" id="lu-code-name"></div>
                    </div>
                </div>
                <div class="lang-step">
                    <span class="lang-step-num">3</span>
                    <div class="lang-step-body">
                        <h3 class="h6"><?= _h('settings.langup_step3') ?></h3>
                        <div class="ipl-drop" id="lu-drop">
                            <i class="bi bi-file-earmark-arrow-up ipl-drop-icon"></i>
                            <span class="ipl-drop-main"><u><?= _h('settings.langup_drop_choose') ?></u> <?= _h('settings.langup_drop_or') ?></span>
                            <span class="ipl-drop-sub"><?= _h('settings.langup_drop_sub') ?></span>
                            <input type="file" id="lu-file" class="ipl-drop-input" accept=".json,application/json" aria-label="<?= _h('settings.langup_drop_aria') ?>">
                        </div>
                        <div class="wl-small text-muted mt-1" id="lu-file-info"></div>
                        <fieldset class="lang-mode d-none" id="lu-mode">
                            <legend class="wl-small" id="lu-mode-now"></legend>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="lu-mode" id="lu-merge" value="merge" checked>
                                <label class="form-check-label" for="lu-merge"><?= _h('settings.langup_merge') ?></label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="lu-mode" id="lu-replace" value="replace">
                                <label class="form-check-label" for="lu-replace"><?= _h('settings.langup_replace') ?></label>
                            </div>
                            <small class="settings-hint"><?= _h('settings.langup_mode_hint') ?></small>
                        </fieldset>
                    </div>
                </div>
                <div class="alert alert-danger py-2 wl-small d-none" id="lu-msg"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal"><?= _h('settings.langup_cancel') ?></button>
                <button type="button" class="btn btn-sm btn-info" id="lu-submit"><?= _h('settings.langup_submit') ?></button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="homeLayoutModal" data-draft="off" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content bg-dark text-light">
            <div class="modal-header">
                <h2 class="modal-title h5"><i class="bi bi-grid-1x2 text-info"></i> <?= _h('settings.homelayout_title') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <div class="pc-note wl-small" id="hl-note"></div>
                <div class="hl-tagline">
                    <label class="form-label wl-small mb-1" for="hl-tagline"><?= _h('settings.homelayout_tagline') ?></label>
                    <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary"
                           id="hl-tagline" maxlength="80" spellcheck="false">
                </div>
                <div class="hl-list" id="hl-list"></div>
                <div class="alert alert-danger py-2 wl-small d-none mt-2" id="hl-error"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary me-auto" id="hl-reset">
                    <i class="bi bi-arrow-counterclockwise"></i> <?= _h('settings.homelayout_reset') ?>
                </button>
                <button type="button" class="btn btn-sm btn-outline-info" id="hl-add">
                    <i class="bi bi-plus-lg"></i> <?= _h('settings.homelayout_add') ?>
                </button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal"><?= _h('settings.homelayout_close') ?></button>
                <button type="button" class="btn btn-sm btn-info" id="hl-save"><?= _h('settings.homelayout_save') ?></button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="pageEditModal" data-draft="off" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered">
        <div class="modal-content bg-dark text-light">
            <div class="modal-header">
                <h2 class="modal-title h5"><i class="bi bi-file-earmark-text text-info"></i> <span id="pc-title"><?= _h('settings.pages_editor_title') ?></span></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <div class="pc-langs" id="pc-langs"></div>
                <div class="pc-serving wl-small" id="pc-serving"></div>
                <div class="pc-bar">
                    <div class="pc-bar-left">
                        <label class="form-label wl-small mb-0" for="pc-format"><?= _h('settings.pages_format') ?></label>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary" id="pc-format">
                            <option value="markdown"><?= _h('settings.pages_format_markdown') ?></option>
                            <option value="bbcode"><?= _h('settings.pages_format_bbcode') ?></option>
                            <option value="flarum">Flarum</option>
                        </select>
                    </div>
                    <div class="pc-bar-right">
                        <span class="wl-small text-muted" id="pc-count"></span>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="pc-restore">
                            <i class="bi bi-arrow-counterclockwise"></i> <?= _h('settings.pages_restore') ?>
                        </button>
                    </div>
                </div>
                <div class="pc-note wl-small" id="pc-note"></div>
                <div class="pc-placeholders" id="pc-placeholders" hidden></div>
                <div class="pc-lists">
                    <details class="pc-names" id="pc-markers"><summary></summary><p class="pc-note wl-small"><?= _h('settings.pages_markers_hint') ?></p><ul></ul></details>
                    <details class="pc-names" id="pc-values"><summary></summary><p class="pc-note wl-small"><?= _h('settings.pages_values_hint') ?></p><ul></ul></details>
                </div>
                <div class="pc-split">
                    <div class="pc-pane">
                        <div class="pc-pane-head" id="pc-body-head"><?= _h('settings.pages_your_text') ?></div>
                        <textarea class="form-control bg-dark text-light border-secondary pc-text" id="pc-body" spellcheck="false" aria-labelledby="pc-body-head"></textarea>
                    </div>
                    <div class="pc-pane">
                        <div class="pc-pane-head"><?= _h('settings.pages_preview') ?></div>
                        <?php $pcIcons = iconFontCss($cfg); ?>
                        <iframe class="pc-preview" id="pc-preview" title="<?= _h('settings.pages_preview_frame') ?>" sandbox="allow-same-origin"
                                data-css="<?= $baseUrl ?>assets/css/shared.css<?= assetVer('assets/css/shared.css') ?> <?= $baseUrl ?>assets/css/style.css<?= assetVer('assets/css/style.css') ?> <?= $baseUrl ?>assets/css/detail-panel.css<?= assetVer('assets/css/detail-panel.css') ?>"
                                data-icon-css="<?= sanitize($pcIcons['href']) ?>" data-icon-sri="<?= sanitize($pcIcons['integrity']) ?>"
                                data-base="<?= sanitize($baseUrl) ?>"></iframe>
                    </div>
                </div>
                <div class="alert alert-danger py-2 wl-small d-none mt-2" id="pc-error"></div>
            </div>
            <div class="modal-footer">
                <span class="wl-small text-muted me-auto" id="pc-saved"></span>
                <button type="button" class="btn btn-sm btn-outline-danger" id="pc-unpublish" hidden><?= _h('settings.pages_unpublish') ?></button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="pc-discard" hidden><?= _h('settings.pages_discard') ?></button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal"><?= _h('settings.pages_close') ?></button>
                <button type="button" class="btn btn-sm btn-outline-info" id="pc-draft"><?= _h('settings.pages_save_draft') ?></button>
                <button type="button" class="btn btn-sm btn-info" id="pc-publish"><?= _h('settings.pages_publish') ?></button>
            </div>
        </div>
    </div>
</div>
