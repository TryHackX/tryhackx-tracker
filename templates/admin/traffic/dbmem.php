<div class="wl-status-card nl-card" id="dbmem-card">
    <div class="wl-status-head">
        <h2 class="h6"><i class="bi bi-database-gear"></i> <?= _h('a.traffic.dm_head') ?> <span class="wl-status-updated" id="dm-updated"></span></h2>
        <div class="wl-status-actions">
            <a href="<?= $baseUrl ?>?action=settings#section-dbmem" class="btn btn-sm btn-outline-secondary" title="<?= _h('a.traffic.dm_settings_title') ?>"><i class="bi bi-gear"></i> <?= _h('a.traffic.dm_settings') ?></a>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-dm-reload" title="<?= _h('a.traffic.dm_reload_title') ?>"><i class="bi bi-arrow-clockwise"></i> <?= _h('a.traffic.dm_reload') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-dm-reset" title="<?= _h('a.traffic.discard_title') ?>" disabled><i class="bi bi-eraser"></i> <?= _h('a.traffic.discard') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-dm-apply" disabled><i class="bi bi-check2-circle"></i> <?= _h('a.traffic.ot_apply') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-danger" id="btn-dm-restart" disabled title="<?= _h('a.traffic.dm_restart_title') ?>"><i class="bi bi-bootstrap-reboot"></i> <?= _h('a.traffic.dm_restart') ?></button>
        </div>
    </div>
    <div class="sy-body" id="dm-grid">
        <div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= _h('a.traffic.dm_reading') ?></div>
    </div>
    <div id="dm-notes"></div>
</div>
