<div class="wl-status-card">
    <div class="wl-status-head"><h2 class="h6"><i class="bi bi-speedometer2"></i> <?= _h('a.traffic.nothing_head') ?></h2></div>
    <div class="wl-status-grid">
        <div class="wl-kv-item">
            <div class="wl-kv-label"><?= _h('a.traffic.tl_head') ?></div>
            <div class="wl-kv-value"><span class="wl-small text-muted"><?= __('a.traffic.off_tl', [
                'url' => sanitize($baseUrl . '?action=settings#section-timeline'),
            ]) ?></span></div>
        </div>
        <div class="wl-kv-item">
            <div class="wl-kv-label"><?= _h('a.traffic.net_head') ?></div>
            <div class="wl-kv-value"><span class="wl-small text-muted"><?= __('a.traffic.off_net', [
                'url' => sanitize($baseUrl . '?action=settings#section-netlimit'),
            ]) ?></span></div>
        </div>
    </div>
</div>
