<!DOCTYPE html>
<html <?= langHtmlAttrs((string)($action ?? '')) ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= _h('a.index.title') ?> &mdash; <?= sanitize($cfg['site_name'] ?? 'Tracker') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <?= iconFontTag($cfg) ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/shared.css<?= assetVer('assets/css/shared.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/admin.css<?= assetVer('assets/css/admin.css') ?>">
    <link rel="icon" type="image/svg+xml" href="<?= $baseUrl ?>assets/img/favicon.svg">
    <link rel="icon" type="image/x-icon" href="<?= $baseUrl ?>assets/img/favicon.ico">
    <?= langJsBridge($baseUrl, ['js.', 'facts.tag.']) ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/detail-panel.css<?= assetVer('assets/css/detail-panel.css') ?>">
</head>
<body class="admin-body admin-hc wl-body"<?= panelRights($db, $cfg) ?> data-api-base="<?= $baseUrl ?>api.php?endpoint=" data-csrf="<?= $csrfToken ?>" data-can-ban="<?= panelCan($db, $cfg, 'panel.whitelist.ban') ? '1' : '0' ?>" data-near-pages="<?= max(1, min(20, (int)($cfg['admin_near_pages'] ?? 2))) ?>" data-login-path="<?= sanitize(adminLoginPath($cfg)) ?>" data-files-mode="<?= sanitize(indexFilesAdminMode($cfg)) ?>">
    <div class="admin-container admin-wide wl-page" role="main">
        <div class="admin-header">
            <h1 class="admin-title"><i class="bi bi-collection"></i> <?= _h('a.index.title') ?> <span class="idx-subtitle"><?= __('a.index.subtitle') ?></span></h1>
            <?php $current = 'admin-index'; include __DIR__ . '/_header_actions.php'; ?>
        </div>

        <div class="wl-status-card" id="idx-status-card">
            <div class="wl-status-head">
                <h2 class="h6"><i class="bi bi-collection"></i> <?= _h('a.index.status_head') ?> <span class="wl-status-updated" id="idx-status-updated"></span></h2>
                <div class="wl-status-actions">
                    <button <?= panelOnly('admin/index_poll_now') ?>type="button" class="btn btn-sm btn-outline-info" id="btn-idx-poll" title="<?= _h('a.index.poll_title') ?>"><i class="bi bi-cloud-download"></i> <?= _h('a.index.poll_now') ?></button>
                </div>
            </div>
            <div class="wl-status-grid" id="idx-status-grid">
                <div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= __('a.wl.status_loading') ?></div>
            </div>
            <p class="idx-note" id="idx-disabled-note" style="display:none"><?= __('a.index.disabled_note', ['url' => sanitize($baseUrl . '?action=settings#section-index')]) ?></p>
        </div>

        <div class="wl-status-card" id="idx-cov-card">
            <div class="wl-status-head">
                <h2 class="h6"><i class="bi bi-graph-up"></i> <?= _h('a.index.cov_head') ?> <span class="wl-status-updated" id="idx-cov-updated"></span></h2>
                <div class="wl-status-actions">
                    <div class="btn-group btn-group-sm" role="group" aria-label="<?= _h('a.index.range') ?>" id="idx-cov-ranges">
                        <button type="button" class="btn btn-outline-secondary" data-range="6h"><?= _h('a.index.r_6h') ?></button>
                        <button type="button" class="btn btn-outline-secondary active" data-range="24h"><?= _h('a.index.r_24h') ?></button>
                        <button type="button" class="btn btn-outline-secondary" data-range="7d"><?= _h('a.index.r_7d') ?></button>
                        <button type="button" class="btn btn-outline-secondary" data-range="2w"><?= _h('a.index.r_2w') ?></button>
                        <button type="button" class="btn btn-outline-secondary" data-range="1m"><?= _h('a.index.r_1m') ?></button>
                        <button type="button" class="btn btn-outline-secondary" data-range="all"><?= _h('a.index.r_all') ?></button>
                    </div>
                </div>
            </div>
            <p class="wl-small text-muted mb-2">
                <?= __('a.index.cov_intro') ?>
            </p>
            <div id="idx-cov-summary" class="wl-status-grid"></div>
            <div id="idx-cov-chart" class="idx-cov-chart"></div>
            <div id="idx-cov-note"></div>
        </div>

        <?php if (adminPageAllowed($db, $cfg, 'settings')): ?>
        <div class="wl-status-card" id="idx-disk-card">
            <div class="wl-status-head">
                <h2 class="h6"><i class="bi bi-hdd"></i> <?= _h('a.index.disk_head') ?></h2>
                <div class="wl-status-actions">
                    <button <?= panelOnly('admin/index_disk') ?>type="button" class="btn btn-sm btn-outline-info d-hidden" id="btn-idx-disk-start"><i class="bi bi-arrows-angle-contract"></i> <?= _h('a.index.disk_start') ?></button>
                    <button <?= panelOnly('admin/index_disk') ?>type="button" class="btn btn-sm btn-outline-danger d-hidden" id="btn-idx-disk-stop"><i class="bi bi-x-octagon"></i> <?= _h('a.index.disk_stop') ?></button>
                </div>
            </div>
            <p class="wl-small text-muted mb-2"><?= _h('a.index.disk_intro') ?></p>
            <div id="idx-disk-run" class="idx-disk-run d-hidden" role="status" aria-live="polite"></div>
            <div id="idx-disk-grid" class="wl-status-grid"></div>
        </div>
        <?php endif; ?>

        <div class="wl-status-card" id="idx-blk-card">
            <div class="wl-status-head">
                <h2 class="h6"><i class="bi bi-eye-slash"></i> <?= _h('a.index.blk_head') ?> <span class="wl-badge wl-b-warn d-hidden" id="idx-blk-n"></span></h2>
                <div class="wl-status-actions">
                    <div class="btn-group btn-group-sm" role="group" aria-label="<?= _h('a.index.blk_head') ?>" id="idx-blk-tabs">
                        <button type="button" class="btn btn-outline-secondary active" data-allowed="0"><?= _h('a.index.blk_hidden') ?></button>
                        <button type="button" class="btn btn-outline-secondary" data-allowed="1"><?= _h('a.index.blk_allowed') ?></button>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="idx-blk-toggle" aria-expanded="false" aria-controls="idx-blk-body"><i class="bi bi-chevron-down"></i> <?= _h('a.index.blk_show') ?></button>
                </div>
            </div>
            <?php if (($cfg['index_block_on'] ?? '1') !== '1'): ?><p class="wl-small text-warning mb-2"><?= _h('a.index.blk_off') ?></p><?php endif; ?>
            <p class="wl-small text-muted mb-2"><?= _h('a.index.blk_intro') ?></p>
            <div id="idx-blk-body" class="d-hidden"></div>
        </div>

        <div class="wl-view" id="view-index">
            <div class="admin-toolbar-card">
                <div class="toolbar-row">
                    <div class="toolbar-search">
                        <span class="toolbar-search-icon"><i class="bi bi-search"></i></span>
                        <div class="search-input-wrap">
                            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="idx-search" placeholder="<?= _h('a.index.search_ph') ?>" aria-label="<?= _h('a.index.search_ph') ?>">
                            <button type="button" class="search-clear-btn" id="idx-search-clear" title="<?= _h('search.clear') ?>"><i class="bi bi-x-lg"></i></button>
                        </div>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="idx-filter-meta" title="<?= _h('a.wl.f_meta_title') ?>">
                            <option value=""><?= _h('a.wl.meta_all') ?></option>
                            <option value="none"><?= _h('a.wl.meta_none') ?></option>
                            <option value="pending"><?= _h('a.wl.meta_pending') ?></option>
                            <option value="fetching"><?= _h('a.wl.meta_fetching') ?></option>
                            <option value="done"><?= _h('a.wl.meta_done') ?></option>
                            <option value="failed"><?= _h('a.wl.meta_failed') ?></option>
                        </select>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="idx-filter-life" title="<?= _h('a.index.f_life_title') ?>">
                            <option value=""><?= _h('a.index.l_all') ?></option>
                            <option value="grace"><?= _h('a.index.l_grace') ?></option>
                            <option value="protected"><?= _h('a.index.l_protected') ?></option>
                            <option value="promoted"><?= _h('a.index.l_promoted') ?></option>
                        </select>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="idx-filter-desc" title="<?= _h('js.wl.description') ?>">
                            <option value=""><?= _h('a.index.d_all') ?></option>
                            <option value="yes"><?= _h('a.index.d_yes') ?></option>
                        </select>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="idx-perpage" title="<?= _h('a.wl.f_perpage_title') ?>">
                            <?= perPageOptions($cfg, 'search.perpage') ?>
                        </select>
                    </div>
                    <div class="toolbar-right">
                        <div class="form-check form-check-inline wl-check m-0" title="<?= _h('a.wl.search_files_title') ?>">
                            <input class="form-check-input" type="checkbox" id="idx-search-files">
                            <label class="form-check-label" for="idx-search-files"><?= _h('search.files') ?></label>
                        </div>
                        <span id="idx-total" class="text-muted wl-total"></span>
                        <div class="btn-group wl-tool-dd" id="idx-meta-bulk-group">
                            <button <?= panelOnly('admin/index_fetch_meta') ?>type="button" class="btn btn-sm btn-outline-info dropdown-toggle" id="btn-idx-meta-bulk" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" title="<?= _h('a.index.meta_bulk_title') ?>"><i class="bi bi-cloud-download"></i> <?= _h('js.wl.fetch_metadata') ?></button>
                            <ul class="dropdown-menu dropdown-menu-end wl-dd-menu">
                                <li><span class="h6 dropdown-header"><?= __('a.wl.meta_dd_head') ?></span></li>
                                <li><button type="button" class="dropdown-item" data-meta-scope="missing"><i class="bi bi-dash-circle"></i> <?= _h('a.wl.meta_missing') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-scope="failed"><i class="bi bi-x-circle"></i> <?= _h('a.wl.meta_failed') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-scope="missing_failed"><i class="bi bi-plus-slash-minus"></i> <?= _h('a.wl.meta_missing_failed') ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><button type="button" class="dropdown-item" data-meta-page><i class="bi bi-file-earmark"></i> <?= _h('a.wl.meta_page') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-near><i class="bi bi-files"></i> <?= __('a.wl.meta_near', ['n' => max(1, min(20, (int)($cfg['admin_near_pages'] ?? 2)))]) ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><button type="button" class="dropdown-item" data-meta-scope="all"><i class="bi bi-arrow-repeat"></i> <?= _h('a.index.meta_all') ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><span class="h6 dropdown-header"><?= __('a.index.meta_first_seen') ?></span></li>
                                <li><button type="button" class="dropdown-item" data-meta-date="24"><i class="bi bi-clock-history"></i> <?= _h('a.wl.last_24h') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-date="168"><i class="bi bi-calendar-week"></i> <?= _h('a.wl.last_7d') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-date="336"><i class="bi bi-calendar-range"></i> <?= _h('a.wl.last_14d') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-date="custom"><i class="bi bi-calendar-event"></i> <?= __('a.wl.custom_range') ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><button type="button" class="dropdown-item text-danger" data-meta-cancel><i class="bi bi-x-octagon"></i> <?= __('a.index.meta_cancel') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-restore><i class="bi bi-arrow-counterclockwise"></i> <?= _h('a.wl.meta_restore') ?><small><?= _h('a.wl.meta_restore_title') ?></small></button></li>
                            </ul>
                        </div>
                        <div class="btn-group wl-tool-dd" id="idx-scrape-bulk-group">
                            <button <?= panelOnly('admin/index_scrape_bulk') ?>type="button" class="btn btn-sm btn-outline-info" id="btn-idx-scrape-bulk" title="<?= _h('a.index.scrape_title') ?>"><i class="bi bi-arrow-repeat"></i> <span id="idx-scrape-label"><?= _h('a.wl.scrape') ?></span></button>
                            <button <?= panelOnly('admin/index_scrape_bulk') ?>type="button" class="btn btn-sm btn-outline-info dropdown-toggle dropdown-toggle-split" id="btn-idx-scrape-caret" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false"><span class="visually-hidden"><?= _h('a.wl.scrape_more_title') ?></span></button>
                            <ul class="dropdown-menu dropdown-menu-end wl-dd-menu">
                                <li><span class="h6 dropdown-header"><?= __('a.wl.scrape_dd_head') ?></span></li>
                                <li><button type="button" class="dropdown-item" data-scrape-scope="page"><i class="bi bi-file-earmark"></i> <?= _h('a.wl.scrape_page') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-near><i class="bi bi-files"></i> <?= __('a.wl.scrape_near', ['n' => max(1, min(20, (int)($cfg['admin_near_pages'] ?? 2)))]) ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-scope="all"><i class="bi bi-collection"></i> <?= _h('a.index.all_rows') ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><span class="h6 dropdown-header"><?= __('a.index.first_seen') ?></span></li>
                                <li><button type="button" class="dropdown-item" data-scrape-date="24"><i class="bi bi-clock-history"></i> <?= _h('a.wl.last_24h') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-date="168"><i class="bi bi-calendar-week"></i> <?= _h('a.wl.last_7d') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-date="336"><i class="bi bi-calendar-range"></i> <?= _h('a.wl.last_14d') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-date="custom"><i class="bi bi-calendar-event"></i> <?= __('a.wl.custom_range') ?></button></li>
                            </ul>
                        </div>
                    </div>
                </div>
                <div class="idx-run d-hidden" id="idx-meta-run"><span id="idx-meta-run-text" role="status"></span> <button type="button" class="btn btn-sm btn-outline-warning" id="idx-meta-run-stop"><i class="bi bi-stop-circle"></i> <?= _h('a.index.run_stop') ?></button></div>
                <div class="sf-host" id="idx-filters" data-facts="1" data-desc="1" data-popular="<?= tagsPopularMax($cfg) ?>" data-kinds="<?= sanitize(json_encode(factsKinds($cfg))) ?>" data-catalog="<?= sanitize(json_encode(factsCatalog($cfg, $db))) ?>"></div>
                <div class="wl-bulkbar d-hidden" id="idx-bulkbar">
                    <span id="idx-sel-count"><?= _h('js.wl.selected_count', ['n' => 0]) ?></span>
                    <button <?= panelOnly('admin/index_promote') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-idx-promote"><i class="bi bi-arrow-up-circle"></i> <?= __('a.index.promote') ?></button>
                    <button <?= panelOnly('admin/index_fetch_meta') ?>type="button" class="btn btn-sm btn-outline-info" id="btn-idx-meta-sel"><i class="bi bi-cloud-download"></i> <?= _h('js.wl.fetch_metadata') ?></button>
                    <button <?= panelOnly('admin/index_delete') ?>type="button" class="btn btn-sm btn-outline-danger" id="btn-idx-delete"><i class="bi bi-trash"></i> <?= _h('common.delete') ?></button>
                    <?php if (panelCan($db, $cfg, 'panel.whitelist.ban')): ?><button type="button" class="btn btn-sm btn-outline-danger" id="btn-idx-ban"><i class="bi bi-slash-circle"></i> <?= _h('a.index.ban') ?></button><?php endif; ?>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-idx-clearsel"><?= _h('a.wl.clear') ?></button>
                </div>
            </div>

            <p class="text-warning wl-small mb-2 d-hidden" id="idx-files-note"></p>
            <div class="table-responsive">
                <table class="table table-dark table-hover dash-table wl-table<?= panelPicks('admin/index_promote', 'admin/index_fetch_meta', 'admin/index_delete', 'admin/whitelist_ban') ?>" id="idx-table">
                    <colgroup>
                        <col class="idx-c-check"><col class="idx-c-hash"><col class="idx-c-name"><col class="idx-c-size"><col class="idx-c-files"><col class="idx-c-sl"><col class="idx-c-seen"><col class="idx-c-dates"><col class="idx-c-meta"><col class="idx-c-actions">
                    </colgroup>
                    <thead><tr>
                        <th class="idx-th-check"><input type="checkbox" id="idx-check-all" title="<?= _h('a.wl.select_all_title') ?>"></th>
                        <th class="sortable" data-sort="hash"><button type="button" class="th-sort"><?= _h('js.wl.lbl_info_hash') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="name"><button type="button" class="th-sort"><?= _h('search.col_name') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="size"><button type="button" class="th-sort"><?= _h('search.col_size') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="files" title="<?= _h('a.index.col_files_title') ?>"><button type="button" class="th-sort"><?= _h('search.files_head') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="seeders"><button type="button" class="th-sort"><?= _h('search.col_sl') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="seen"><button type="button" class="th-sort"><?= _h('a.index.col_seen') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="last"><button type="button" class="th-sort"><?= _h('a.index.col_first_last') ?> <i class="bi bi-arrow-down sort-icon active" aria-hidden="true"></i></button></th>
                        <th class="sortable col-badge" data-sort="meta"><button type="button" class="th-sort"><?= _h('a.wl.col_meta') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="th-actions"><?= _h('a.wl.col_actions') ?></th>
                    </tr></thead>
                    <tbody id="idx-body"></tbody>
                </table>
            </div>
            <div class="admin-pagination" id="idx-pagination"></div>
        </div>
    </div>

    <div class="modal fade" id="idxModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-collection"></i> <?= _h('a.index.modal_title') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body" id="idx-modal-body"></div>
            </div>
        </div>
    </div>
    <?php $footerInPanel = true; include __DIR__ . '/../footer.php'; ?>

    <script<?= nonceAttr() ?>>if (window.LangSwap) window.LangSwap.mark();</script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script src="<?= $baseUrl ?>assets/js/passwords.js<?= assetVer('assets/js/passwords.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-common.js<?= assetVer('assets/js/admin-common.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-filetree.js<?= assetVer('assets/js/admin-filetree.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/ytplayer.js<?= assetVer('assets/js/ytplayer.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/magnetcard.js<?= assetVer('assets/js/magnetcard.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/lightbox.js<?= assetVer('assets/js/lightbox.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/filters.js<?= assetVer('assets/js/filters.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-index.js<?= assetVer('assets/js/admin-index.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-index-coverage.js<?= assetVer('assets/js/admin-index-coverage.js') ?>"></script>
    <?php if (adminPageAllowed($db, $cfg, 'settings')): ?>
    <script src="<?= $baseUrl ?>assets/js/admin-index-disk.js<?= assetVer('assets/js/admin-index-disk.js') ?>"></script>
    <?php endif; ?>
</body>
</html>
