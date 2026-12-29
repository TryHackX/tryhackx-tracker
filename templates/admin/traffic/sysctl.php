<div class="wl-status-card nl-card" id="sysctl-card">
    <div class="wl-status-head">
        <h2 class="h6"><i class="bi bi-sliders2"></i> <?= _h('a.traffic.sy_head') ?> <span class="wl-status-updated" id="sy-updated"></span></h2>
        <div class="wl-status-actions">
            <a href="<?= $baseUrl ?>?action=settings#section-sysctl" class="btn btn-sm btn-outline-secondary" title="<?= _h('a.traffic.sy_settings_title') ?>"><i class="bi bi-gear"></i> <?= _h('a.head.settings') ?></a>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-sy-suggest" title="<?= _h('a.traffic.sy_suggest_title') ?>"><i class="bi bi-magic"></i> <?= _h('a.traffic.suggest') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-sy-preview" title="<?= _h('a.traffic.sy_preview_title') ?>"><i class="bi bi-eye"></i> <?= _h('a.traffic.sy_preview') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-sy-arm"><i class="bi bi-stopwatch"></i> <?= __('a.traffic.sy_arm') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-sy-discard" title="<?= _h('a.traffic.discard_title') ?>" disabled><i class="bi bi-eraser"></i> <?= _h('a.traffic.discard') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-warning" id="btn-sy-restore" title="<?= _h('a.traffic.sy_restore_title') ?>" disabled><i class="bi bi-arrow-counterclockwise"></i> <?= _h('a.traffic.sy_restore') ?></button>
        </div>
    </div>

    <div class="sy-armed d-hidden" id="sy-armed">
        <div class="sy-armed-head">
            <i class="bi bi-exclamation-triangle"></i>
            <span id="sy-armed-text" role="status"><?= _h('a.traffic.sy_armed_text') ?></span>
        </div>
        <div class="sy-countdown" id="sy-countdown"></div>
        <div class="sy-armed-keys" id="sy-armed-keys"></div>
        <div class="sy-armed-actions">
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-danger" id="btn-sy-revert"><i class="bi bi-arrow-counterclockwise"></i> <?= _h('a.traffic.sy_revert') ?></button>
            <span class="sy-armed-gap"></span>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-sy-confirm"><i class="bi bi-check2-circle"></i> <?= __('a.traffic.sy_keep') ?></button>
        </div>
    </div>

    <div class="sy-body" id="sy-grid">
        <div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= __('a.traffic.sy_reading') ?></div>
    </div>
    <div id="sy-notes"></div>
</div>

<div class="modal fade" id="syConfirmModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content bg-dark">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5"><i class="bi bi-shield-lock text-warning"></i> <span id="sy-modal-title"><?= _h('a.traffic.sy_modal_title') ?></span></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="text-light mb-2" style="font-size:0.9rem;" id="sy-modal-text"></p>
                <div class="nl-undo" id="sy-modal-undo"></div>
                <div id="sy-modal-warnings"></div>
                <form id="sy-confirm-form">
                    <div id="sy-modal-acks"></div>
                    <div class="mb-3">
                        <label class="form-label" style="font-size:0.85rem;color:#bbb;" for="sy-confirm-password"><?= _h('a.wl.admin_password') ?></label>
                        <input type="text" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
                        <span class="pw-field"><input type="password" class="form-control bg-dark text-light border-secondary" id="sy-confirm-password" autocomplete="current-password" required><?= passwordEye() ?></span>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal"><i class="bi bi-x-lg"></i> <?= _h('common.cancel') ?></button>
                        <button type="submit" class="btn btn-sm btn-outline-success" id="sy-confirm-ok"><i class="bi bi-check-lg"></i> <?= _h('a.traffic.confirm') ?></button>
                    </div>
                </form>
                <div id="sy-confirm-alert" class="mt-2"></div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="syPreviewModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content bg-dark">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5"><i class="bi bi-file-earmark-code"></i> <span id="sy-preview-title"><?= _h('a.traffic.sy_file_preview') ?></span></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body"><pre class="nl-preview" id="sy-preview-body"></pre></div>
        </div>
    </div>
</div>
