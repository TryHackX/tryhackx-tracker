<div class="wl-status-card nl-card" id="ot-card">
    <div class="wl-status-head">
        <h2 class="h6"><i class="bi bi-cpu"></i> <?= __('a.traffic.ot_head') ?> <span class="wl-status-updated" id="ot-updated"></span></h2>
        <div class="wl-status-actions">
            <a href="<?= $baseUrl ?>?action=settings#section-ot-perf" class="btn btn-sm btn-outline-secondary" title="<?= _h('a.traffic.ot_settings_title') ?>"><i class="bi bi-gear"></i> <?= _h('a.head.settings') ?></a>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-ot-preview" title="<?= _h('a.traffic.ot_preview_title') ?>"><i class="bi bi-eye"></i> <?= _h('a.traffic.ot_preview') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-ot-apply"><i class="bi bi-check2-circle"></i> <?= __('a.traffic.ot_apply') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-warning" id="btn-ot-workers"><i class="bi bi-diagram-3"></i> <?= __('a.traffic.ot_workers') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-danger" id="btn-ot-restart" title="<?= _h('a.traffic.ot_restart_title') ?>"><i class="bi bi-bootstrap-reboot"></i> <?= __('a.traffic.ot_restart') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-ot-reset" title="<?= _h('a.traffic.ot_reset_title') ?>"><i class="bi bi-trash"></i> <?= __('a.traffic.ot_reset') ?></button>
        </div>
    </div>
    <div class="wl-status-grid" id="ot-grid">
        <div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= __('a.traffic.ot_reading') ?></div>
    </div>
    <div id="ot-notes"></div>
</div>

<div class="modal fade" id="otConfirmModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content bg-dark">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5"><i class="bi bi-shield-lock text-warning"></i> <span id="ot-modal-title"><?= _h('a.traffic.ot_modal_title') ?></span></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="text-light mb-2" style="font-size:0.9rem;" id="ot-modal-text"></p>
                <div class="nl-undo" id="ot-modal-undo"></div>
                <form id="ot-confirm-form">
                    <div class="mb-2 d-hidden" id="ot-workers-row">
                        <label for="ot-workers-input" class="form-label" style="font-size:0.85rem;color:#bbb;"><?= _h('a.traffic.ot_workers_label') ?></label>
                        <input type="number" class="form-control bg-dark text-light border-secondary" id="ot-workers-input" min="1" max="64" value="4">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" style="font-size:0.85rem;color:#bbb;" for="ot-confirm-password"><?= _h('a.wl.admin_password') ?></label>
                        <input type="text" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
                        <span class="pw-field"><input type="password" class="form-control bg-dark text-light border-secondary" id="ot-confirm-password" autocomplete="current-password" required><?= passwordEye() ?></span>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal"><i class="bi bi-x-lg"></i> <?= _h('common.cancel') ?></button>
                        <button type="submit" class="btn btn-sm btn-outline-success" id="ot-confirm-ok"><i class="bi bi-check-lg"></i> <?= _h('a.traffic.confirm') ?></button>
                    </div>
                </form>
                <div id="ot-confirm-alert" class="mt-2"></div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="otPreviewModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content bg-dark">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5"><i class="bi bi-file-earmark-code"></i> <span id="ot-preview-title"><?= _h('a.traffic.ot_dropin_preview') ?></span></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <pre class="nl-preview" id="ot-preview-body"></pre>
            </div>
        </div>
    </div>
</div>
