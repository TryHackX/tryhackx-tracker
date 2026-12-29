<div class="wl-status-card mt-3 d-hidden" id="tn-card">
    <div class="wl-status-head">
        <h2 class="h6"><i class="bi bi-activity"></i> <?= _h('a.traffic.tn_head') ?>
            <span class="wl-status-updated" id="tn-updated"></span></h2>
        <div class="wl-status-actions">
            <select class="form-select form-select-sm bg-dark text-light border-secondary tn-what" id="tn-what" title="<?= _h('a.traffic.tn_what_title') ?>">
                <option value="inbound"><?= _h('a.traffic.in_limit') ?></option>
                <option value="outbound"><?= _h('a.traffic.tn_outbound') ?></option>
                <option value="both"><?= _h('a.traffic.tn_both') ?></option>
            </select>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="tn-dry" title="<?= htmlspecialchars(html_entity_decode(__('a.traffic.tn_dry_title'), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8') ?>"><i class="bi bi-check2-circle"></i> <?= _h('a.traffic.tn_dry') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-warning" id="tn-start"><?= __('a.traffic.tn_start') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-danger d-hidden" id="tn-cancel"><?= _h('a.traffic.tn_cancel') ?></button>
        </div>
    </div>
    <div class="wl-status-grid" id="tn-grid"></div>
    <div id="tn-progress" class="tn-progress d-hidden"></div>
    <div id="tn-report" class="tn-report d-hidden"></div>
    <div class="nl-note nl-note-info" id="tn-note"></div>
</div>
