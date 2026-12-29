<div class="wl-status-card nl-card" id="net-card"
     data-net
     data-limit="<?= netlimitEnabled($cfg) ? '1' : '0' ?>"
     data-auto="<?= netlimitAutoEnabled($cfg) ? '1' : '0' ?>"
     data-pps="<?= (int)netlimitPps($cfg) ?>"
     data-burst="<?= (int)netlimitBurst($cfg) ?>"
     data-port="<?= (int)netlimitPort($cfg) ?>"
     data-min="<?= NET_PPS_MIN ?>" data-max="<?= NET_PPS_MAX ?>">
    <div class="wl-status-head">
        <h2 class="h6"><i class="bi bi-speedometer2"></i> <?= _h('a.traffic.net_head') ?> <span class="wl-status-updated" id="net-updated"><?= _h('a.traffic.net_meta', [
            'port' => (int)netlimitPort($cfg),
            'sec'  => (int)netlimitSampleSeconds($cfg),
            'keep' => (int)netlimitKeepDays($cfg),
        ]) ?></span></h2>
        <div class="wl-status-actions">
            <a href="<?= $baseUrl ?>?action=settings#section-netlimit" class="btn btn-sm btn-outline-secondary" title="<?= _h('a.traffic.net_settings_title') ?>"><i class="bi bi-gear"></i> <?= _h('a.head.settings') ?></a>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-danger" id="btn-net-panic" title="<?= _h('a.traffic.panic_title') ?>"><i class="bi bi-exclamation-octagon"></i> <?= __('a.traffic.panic') ?></button>
            <button type="button" class="btn btn-sm btn-outline-info" id="btn-net-toggle" aria-expanded="true" aria-controls="net-body"><i class="bi bi-chevron-up"></i> <span><?= _h('a.traffic.collapse') ?></span></button>
        </div>
    </div>
    <div id="net-body">
        <div class="wl-status-grid" id="net-grid">
            <div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= __('a.traffic.net_reading') ?></div>
        </div>
        <div id="net-notes"></div>

        <div class="nl-tune" id="net-tune">
            <div class="nl-tune-head">
                <span class="nl-tune-title"><?= _h('a.traffic.in_limit') ?></span>
                <span class="nl-tune-value"><input type="number" id="net-pps-input" class="form-control form-control-sm bg-dark text-light border-secondary" value="<?= (int)netlimitPps($cfg) ?>" min="<?= NET_PPS_MIN ?>" max="<?= NET_PPS_MAX ?>" step="1000" aria-label="<?= _h('a.traffic.pps_aria') ?>"> <span class="nl-unit">pps</span></span>
            </div>
            <div class="nl-slider-wrap">
                <input type="range" class="form-range nl-slider" id="net-pps-range" min="0" max="1000" value="0" aria-label="<?= _h('a.traffic.in_slider_aria') ?>">
                <div class="nl-scale" id="net-scale" aria-hidden="true"></div>
                <div class="nl-marks" id="net-marks" aria-hidden="true"></div>
            </div>
            <div class="nl-advice" id="net-advice"></div>
            <div class="nl-tune-actions">
                <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-net-suggest" title="<?= _h('a.traffic.suggest_title') ?>"><i class="bi bi-magic"></i> <?= _h('a.traffic.suggest') ?></button>
                <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-net-preview" title="<?= _h('a.traffic.preview_rules_title') ?>"><i class="bi bi-eye"></i> <?= _h('a.traffic.preview_rules') ?></button>
                <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-net-apply"><i class="bi bi-check2-circle"></i> <?= __('a.traffic.apply_limit') ?></button>
                <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-warning" id="btn-net-off"><i class="bi bi-x-circle"></i> <?= __('a.traffic.remove_limit') ?></button>
            </div>
        </div>

        <div class="nl-tune nl-tune-pending" id="net-egress-tune">
            <div class="nl-tune-head">
                <span class="nl-tune-title"><?= __('a.traffic.eg_title') ?></span>
                <span class="nl-tune-value"><input type="number" id="net-epps-input" class="form-control form-control-sm bg-dark text-light border-secondary" value="" placeholder="&mdash;" min="<?= NET_PPS_MIN ?>" max="<?= NET_PPS_MAX ?>" step="1000" aria-label="<?= _h('a.traffic.eg_pps_aria') ?>" disabled> <span class="nl-unit">pps</span></span>
            </div>
            <div class="nl-slider-wrap">
                <input type="range" class="form-range nl-slider" id="net-epps-range" min="0" max="1000" value="0" aria-label="<?= _h('a.traffic.eg_slider_aria') ?>" disabled>
                <div class="nl-scale" id="net-escale" aria-hidden="true"></div>
                <div class="nl-marks" id="net-emarks" aria-hidden="true"></div>
            </div>
            <div class="nl-advice" id="net-eadvice"><span class="nl-tune-waiting"><?= __('a.traffic.eg_waiting') ?></span></div>
            <div class="nl-tune-actions">
                <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-net-esuggest" title="<?= _h('a.traffic.eg_suggest_title') ?>" disabled><i class="bi bi-magic"></i> <?= _h('a.traffic.suggest') ?></button>
                <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-net-eapply" disabled><i class="bi bi-check2-circle"></i> <?= __('a.traffic.apply_budget') ?></button>
            </div>
        </div>

        <div class="nl-chart-head">
            <span class="nl-chart-title"><?= _h('a.traffic.chart_title') ?></span>
            <div class="nl-ranges" id="net-ranges" role="group" aria-label="<?= _h('a.traffic.chart_range_aria') ?>"></div>
        </div>
        <div class="nl-chart" id="net-chart"></div>
        <div class="nl-events" id="net-events" hidden>
            <h3 class="nl-events-h"><?= _h('a.traffic.events') ?></h3>
            <ol id="net-events-list"></ol>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="net-events-more" hidden></button>
        </div>
        <div id="net-ping-box" hidden>
            <div class="nl-chart-head"><span class="nl-chart-title"><?= _h('a.traffic.ping_title') ?></span></div>
            <div class="nl-chart" id="net-ping"></div>
        </div>
    </div>
</div>

<div class="modal fade" id="netConfirmModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content bg-dark">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5"><i class="bi bi-shield-lock text-warning"></i> <span id="net-modal-title"><?= _h('a.traffic.net_modal_title') ?></span></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="text-light mb-2" style="font-size:0.9rem;" id="net-modal-text"></p>
                <div class="nl-undo" id="net-modal-undo"></div>
                <form id="net-confirm-form">
                    <div class="mb-3">
                        <label class="form-label" style="font-size:0.85rem;color:#bbb;" for="net-confirm-password"><?= _h('a.wl.admin_password') ?></label>
                        <input type="text" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
                        <span class="pw-field"><input type="password" class="form-control bg-dark text-light border-secondary" id="net-confirm-password" autocomplete="current-password" required><?= passwordEye() ?></span>
                    </div>
                    <div class="d-flex justify-content-end gap-2">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal"><i class="bi bi-x-lg"></i> <?= _h('common.cancel') ?></button>
                        <button type="submit" class="btn btn-sm btn-outline-success" id="net-confirm-ok"><i class="bi bi-check-lg"></i> <?= _h('a.traffic.confirm') ?></button>
                    </div>
                </form>
                <div id="net-confirm-alert" class="mt-2"></div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="netPreviewModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content bg-dark">
            <div class="modal-header border-secondary">
                <h2 class="modal-title h5"><i class="bi bi-eye text-info"></i> <?= _h('a.traffic.rules_preview') ?></h2>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="text-light mb-2" style="font-size:0.85rem;"><?= __('a.traffic.rules_preview_note', ['file' => '<span id="net-preview-file" class="text-info"></span>']) ?></p>
                <pre class="nl-preview" id="net-preview-body"></pre>
            </div>
        </div>
    </div>
</div>
