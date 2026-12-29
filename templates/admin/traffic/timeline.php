<div class="wl-status-card tl-card" id="wl-timeline-card">
    <div class="wl-status-head">
        <h2 class="h6"><i class="bi bi-graph-up"></i> <?= _h('a.traffic.tl_head') ?> <span class="wl-status-updated"><?= _h('a.traffic.tl_meta', [
            'sec'  => (int)statsTimelineInterval($cfg),
            'raw'  => (int)statsTimelineRawDays($cfg),
            'keep' => (int)statsTimelineKeepDays($cfg),
            'vis'  => statsTimelinePublic($cfg) ? __('a.traffic.tl_public') : __('a.traffic.tl_admins'),
        ]) ?></span></h2>
        <div class="wl-status-actions">
            <a href="<?= $baseUrl ?>?action=settings#section-timeline" class="btn btn-sm btn-outline-secondary" title="<?= _h('a.traffic.tl_settings_title') ?>"><i class="bi bi-gear"></i> <?= _h('a.head.settings') ?></a>
            <button type="button" class="btn btn-sm btn-outline-info" id="btn-tl-toggle" data-tl-collapse="wl-timeline" aria-expanded="true" aria-controls="wl-timeline"><i class="bi bi-chevron-up"></i> <span><?= _h('a.traffic.collapse') ?></span></button>
        </div>
    </div>
    <div id="wl-timeline"<?= statsTimelineMountAttrs($cfg, true) ?>></div>
</div>
