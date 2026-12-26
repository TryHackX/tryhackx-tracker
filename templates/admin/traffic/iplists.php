<div class="wl-status-card nl-card" id="iplists-card" data-iplists
     data-ttl="<?= (int)($cfg['net_lists_ttl_default'] ?? IPLIST_TTL_DEFAULT) ?>"
     data-max="<?= IPLIST_MAX_TOTAL ?>">
    <div class="wl-status-head">
        <h2 class="h6"><i class="bi bi-shield-slash"></i> <?= _h('a.traffic.ipl_head') ?> <span class="wl-status-updated" id="ipl-updated"></span></h2>
        <div class="wl-status-actions">
            <a href="<?= $baseUrl ?>?action=settings#section-iplists" class="btn btn-sm btn-outline-secondary" title="<?= _h('a.traffic.ipl_settings_title') ?>"><i class="bi bi-gear"></i> <?= _h('a.head.settings') ?></a>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-info" id="btn-ipl-add"><i class="bi bi-plus-lg"></i> <?= _h('a.traffic.ipl_add') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-warning" id="btn-ipl-push" title="<?= _h('a.traffic.ipl_push_title') ?>"><i class="bi bi-upload"></i> <?= __('a.traffic.ipl_push') ?></button>
        </div>
    </div>
    <div id="iplists-body">
        <p class="wl-small text-muted mb-2"><?= __('a.traffic.ipl_intro', [
            'url' => sanitize($baseUrl . '?action=settings#section-netlimit'),
        ]) ?></p>
        <div id="ipl-list"><div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= __('a.traffic.ipl_reading') ?></div></div>
        <div id="ipl-notes"></div>
    </div>
</div>

<div class="modal fade" id="iplAddModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content bg-dark text-light">
            <div class="modal-header">
                <h2 class="modal-title h5"><i class="bi bi-shield-plus text-info"></i> <span id="ipl-modal-title"><?= _h('a.traffic.ipl_modal_title') ?></span></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <div class="mb-2">
                    <label for="ipl-name" class="form-label wl-small"><?= _h('a.traffic.name') ?></label>
                    <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="ipl-name" maxlength="64" placeholder="<?= _h('a.traffic.ipl_name_ph') ?>">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label for="ipl-kind" class="form-label wl-small"><?= _h('a.traffic.ipl_kind') ?></label>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary" id="ipl-kind">
                            <option value="block"><?= _h('a.traffic.ipl_block') ?></option>
                            <option value="allow"><?= __('a.traffic.ipl_allow') ?></option>
                        </select>
                    </div>
                    <div class="col-6" id="ipl-mode-wrap">
                        <label for="ipl-mode" class="form-label wl-small"><?= _h('a.traffic.ipl_when') ?></label>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary" id="ipl-mode">
                            <option value="hard"><?= _h('a.traffic.ipl_always') ?></option>
                            <option value="soft"><?= _h('a.traffic.ipl_soft') ?></option>
                        </select>
                    </div>
                </div>
                <div class="mb-2">
                    <label for="ipl-source" class="form-label wl-small"><?= _h('a.traffic.ipl_source') ?></label>
                    <select class="form-select form-select-sm bg-dark text-light border-secondary" id="ipl-source">
                        <option value="url"><?= _h('a.traffic.ipl_src_url') ?></option>
                        <option value="manual"><?= _h('a.traffic.ipl_src_manual') ?></option>
                    </select>
                </div>
                <div class="mb-2" id="ipl-url-wrap">
                    <label for="ipl-url" class="form-label wl-small"><?= _h('a.traffic.ipl_url') ?></label>
                    <input type="url" class="form-control form-control-sm bg-dark text-light border-secondary" id="ipl-url"
                           maxlength="500" placeholder="https://www.ipdeny.com/ipblocks/data/countries/cn.zone">
                    <div class="mt-2">
                        <label for="ipl-ttl" class="form-label wl-small"><?= _h('a.traffic.ipl_ttl') ?></label>
                        <input type="number" class="form-control form-control-sm bg-dark text-light border-secondary" id="ipl-ttl"
                               min="<?= IPLIST_TTL_MIN ?>" max="<?= IPLIST_TTL_MAX ?>" step="15" value="<?= (int)($cfg['net_lists_ttl_default'] ?? IPLIST_TTL_DEFAULT) ?>">
                    </div>
                </div>
                <div class="mb-2 d-none" id="ipl-text-wrap">
                    <label for="ipl-file" class="form-label wl-small"><?= __('a.traffic.ipl_upload') ?></label>
                    <div class="ipl-drop" id="ipl-drop">
                        <i class="bi bi-file-earmark-arrow-up ipl-drop-icon"></i>
                        <span class="ipl-drop-main"><?= __('a.traffic.ipl_drop_main') ?></span>
                        <span class="ipl-drop-sub"><?= __('a.traffic.ipl_drop_sub') ?></span>
                        <input type="file" id="ipl-file" class="ipl-drop-input" aria-label="<?= _h('a.traffic.ipl_drop_aria') ?>"
                               accept=".txt,.zone,.list,.cidr,text/plain">
                    </div>
                    <label for="ipl-text" class="form-label wl-small mt-2"><?= __('a.traffic.ipl_paste') ?></label>
                    <textarea class="form-control form-control-sm bg-dark text-light border-secondary" id="ipl-text" rows="6"
                              placeholder="1.2.3.0/24&#10;2001:db8::/32&#10;<?= _h('a.traffic.ipl_text_ph') ?>"></textarea>
                    <div class="ipl-preview d-none" id="ipl-preview"></div>
                </div>
                <div class="alert alert-danger py-2 wl-small d-none" id="ipl-error"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                <button type="button" class="btn btn-sm btn-info" id="ipl-save"><?= _h('a.traffic.ipl_save') ?></button>
            </div>
        </div>
    </div>
</div>
