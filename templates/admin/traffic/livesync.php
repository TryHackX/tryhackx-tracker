<div class="wl-status-card nl-card" id="livesync-card">
    <div class="wl-status-head">
        <h2 class="h6"><i class="bi bi-arrow-left-right"></i> <?= _h('a.traffic.ls_head') ?> <span class="wl-status-updated" id="ls-updated"></span></h2>
        <div class="wl-status-actions">
            <a href="<?= $baseUrl ?>?action=settings#section-livesync" class="btn btn-sm btn-outline-secondary"><i class="bi bi-gear"></i> <?= _h('a.head.settings') ?></a>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-secondary" id="btn-ls-plan"><i class="bi bi-eye"></i> <?= _h('whitelist.preview') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-ls-arm"><i class="bi bi-play-circle"></i> <?= __('a.traffic.ls_on') ?></button>
            <button <?= panelOnly('owner') ?>type="button" class="btn btn-sm btn-outline-warning" id="btn-ls-off"><i class="bi bi-stop-circle"></i> <?= __('a.traffic.ls_off') ?></button>
        </div>
    </div>
    <div class="sy-body" id="ls-body">
        <div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= __('a.traffic.ls_reading') ?></div>
    </div>
    <div id="ls-notes"></div>
</div>
