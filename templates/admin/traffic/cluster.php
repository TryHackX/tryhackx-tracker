<div class="wl-status-card nl-card" id="cluster-card">
    <div class="wl-status-head">
        <h2 class="h6"><i class="bi bi-diagram-3"></i> <?= _h('a.traffic.cl_head') ?> <span class="wl-status-updated" id="cl-updated"></span></h2>
        <div class="wl-status-actions">
            <a href="<?= $baseUrl ?>?action=settings#section-cluster" class="btn btn-sm btn-outline-secondary"><i class="bi bi-gear"></i> <?= _h('a.head.settings') ?></a>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-cl-reload" title="<?= _h('a.traffic.cl_reload_title') ?>"><i class="bi bi-arrow-repeat"></i> <?= _h('a.traffic.cl_reload') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-cl-add"><i class="bi bi-plus-lg"></i> <?= __('a.traffic.cl_add') ?></button>
        </div>
    </div>
    <div class="sy-body" id="cl-body">
        <div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= __('a.traffic.cl_reading') ?></div>
    </div>
    <div id="cl-notes"></div>
</div>

<div class="modal fade" id="clAddModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content bg-dark">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5"><i class="bi bi-plus-circle text-success"></i> <?= _h('a.traffic.cl_modal_title') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="text-light mb-2" style="font-size:0.9rem;"><?= __('a.traffic.cl_note') ?></p>
                <form id="cl-add-form">
                    <div class="row g-2">
                        <div class="col-6">
                            <label for="cl-name" class="form-label" style="font-size:0.85rem;color:#bbb;"><?= _h('a.traffic.name') ?></label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="cl-name" maxlength="16" placeholder="edge-a" required>
                            <small class="settings-hint"><?= __('a.traffic.cl_name_hint') ?></small>
                        </div>
                        <div class="col-3">
                            <label for="cl-udp" class="form-label" style="font-size:0.85rem;color:#bbb;"><?= _h('a.traffic.cl_udp') ?></label>
                            <input type="number" class="form-control bg-dark text-light border-secondary" id="cl-udp" min="1024" max="65535" required>
                        </div>
                        <div class="col-3">
                            <label for="cl-tcp" class="form-label" style="font-size:0.85rem;color:#bbb;"><?= _h('a.traffic.cl_tcp') ?></label>
                            <input type="number" class="form-control bg-dark text-light border-secondary" id="cl-tcp" min="1024" max="65535" required>
                        </div>
                        <div class="col-6">
                            <label for="cl-affinity" class="form-label" style="font-size:0.85rem;color:#bbb;"><?= __('a.traffic.cl_affinity') ?></label>
                            <input type="text" class="form-control bg-dark text-light border-secondary" id="cl-affinity" placeholder="<?= _h('a.traffic.cl_affinity_ph') ?>">
                        </div>
                        <div class="col-6">
                            <label for="cl-workers" class="form-label" style="font-size:0.85rem;color:#bbb;"><?= __('a.traffic.cl_workers') ?></label>
                            <input type="number" class="form-control bg-dark text-light border-secondary" id="cl-workers" min="0" max="64" value="0">
                        </div>
                    </div>
                    <div id="cl-plan" class="mt-2"></div>
                    <div class="mb-3 mt-2">
                        <label class="form-label" style="font-size:0.85rem;color:#bbb;" for="cl-password"><?= _h('a.wl.admin_password') ?></label>
                        <input type="text" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
                        <span class="pw-field"><input type="password" class="form-control bg-dark text-light border-secondary" id="cl-password" autocomplete="current-password" required><?= passwordEye() ?></span>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal"><i class="bi bi-x-lg"></i> <?= _h('common.cancel') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-info" id="btn-cl-plan"><i class="bi bi-search"></i> <?= _h('a.traffic.cl_check') ?></button>
                        <button type="submit" class="btn btn-sm btn-outline-success" id="cl-add-ok"><i class="bi bi-check-lg"></i> <?= _h('a.traffic.cl_create') ?></button>
                    </div>
                </form>
                <div id="cl-add-alert" class="mt-2"></div>
            </div>
        </div>
    </div>
</div>
