<!DOCTYPE html>
<html <?= langHtmlAttrs((string)($action ?? '')) ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= _h('a.wl.title') ?> &mdash; <?= sanitize($cfg['site_name'] ?? 'Tracker') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <?= iconFontTag($cfg) ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/shared.css<?= assetVer('assets/css/shared.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/admin.css<?= assetVer('assets/css/admin.css') ?>">
    <link rel="icon" type="image/svg+xml" href="<?= $baseUrl ?>assets/img/favicon.svg">
    <link rel="icon" type="image/x-icon" href="<?= $baseUrl ?>assets/img/favicon.ico">
    <?= langJsBridge($baseUrl, ['js.', 'facts.tag.', 'api.wl.warn_', 'api.wl.path_', 'api.listfile.', 'api.schedule.helper_failed']) ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/detail-panel.css<?= assetVer('assets/css/detail-panel.css') ?>">
</head>
<?php $svcName = trim($cfg['opentracker_service_name'] ?? ''); ?>
<body class="admin-body admin-hc wl-body"<?= panelRights($db, $cfg) ?> data-api-base="<?= $baseUrl ?>api.php?endpoint=" data-csrf="<?= $csrfToken ?>" data-api-ban-days="<?= (int)($cfg['api_ban_days'] ?? 30) ?>" data-near-pages="<?= max(1, min(20, (int)($cfg['admin_near_pages'] ?? 2))) ?>" data-login-path="<?= sanitize(adminLoginPath($cfg)) ?>" data-bridge-on="<?= authBridgeEnabled($cfg) ? '1' : '0' ?>" data-files-mode="<?= sanitize(indexFilesAdminMode($cfg)) ?>">
    <div class="admin-container admin-wide wl-page" role="main">
        <div class="admin-header">
            <h1 class="admin-title"><i class="bi bi-list-check"></i> <?= _h('a.wl.title') ?></h1>
            <?php $current = 'admin-whitelist'; include __DIR__ . '/_header_actions.php'; ?>
        </div>

        <div class="wl-status-card" id="wl-status-card">
            <div class="wl-status-head">
                <h2 class="h6"><i class="bi bi-activity"></i> <?= _h('a.wl.status_head') ?> <span class="wl-status-updated" id="wl-status-updated"></span></h2>
                <div class="wl-status-actions">
                    <button <?= panelOnly('admin/whitelist_regenerate') ?>type="button" class="btn btn-sm btn-outline-info" id="btn-wl-regen" title="<?= _h('a.wl.regen_title') ?>"><i class="bi bi-file-earmark-arrow-down"></i> <?= _h('a.wl.regen') ?></button>
                    <button <?= panelOnly('admin/whitelist_import_blacklist') ?>type="button" class="btn btn-sm btn-outline-warning" id="btn-wl-import" title="<?= _h('a.wl.import_title') ?>"><i class="bi bi-box-arrow-in-down"></i> <?= __('js.wl.import_title') ?></button>
                    <button <?= panelOnly('admin/reload_tracker') ?>type="button" class="btn btn-sm btn-outline-success" id="btn-wl-reload" title="<?= _h('a.wl.reload_title') ?>"><i class="bi bi-arrow-clockwise"></i> <?= _h('a.wl.reload') ?></button>
                    <a href="<?= $baseUrl ?>?action=admin" class="btn btn-sm btn-outline-secondary" title="<?= _h('a.wl.restart_title') ?>"><i class="bi bi-bootstrap-reboot"></i> <?= _h('a.wl.restart') ?> <i class="bi bi-box-arrow-up-right wl-tab-ext" aria-hidden="true"></i></a>
                </div>
            </div>
            <div class="wl-status-grid" id="wl-status-grid">
                <div class="wl-status-loading"><span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> <?= __('a.wl.status_loading') ?></div>
            </div>
            <ul class="wl-warnings d-hidden" id="wl-status-warnings"></ul>
        </div>

        <div class="source-tabs"><div class="tab-row" id="wl-tabs" role="tablist">
            <button class="source-tab active" data-view="whitelist"><i class="bi bi-list-check"></i> <?= _h('a.wl.title') ?> <span id="tab-badge-whitelist" class="wl-tab-count"></span></button>
            <button class="source-tab" data-view="banned"><i class="bi bi-slash-circle"></i> <?= _h('a.wl.tab_banned') ?> <span id="tab-badge-banned" class="wl-tab-count"></span></button>
            <button <?= panelOnly('admin/fetch_api_clients') ?>class="source-tab" data-view="clients"><i class="bi bi-key"></i> <?= _h('a.wl.tab_clients') ?></button>
            <button <?= panelOnly('admin/fetch_api_bans') ?>class="source-tab" data-view="bans"><i class="bi bi-shield-x"></i> <?= _h('a.wl.tab_bans') ?></button>
            <button class="source-tab" data-view="requests"><i class="bi bi-inbox"></i> <?= _h('a.wl.tab_requests') ?> <span id="tab-badge-requests" class="wl-tab-count"></span></button>
            </div>
<?php if (panelCan($db, $cfg, 'panel.whitelist.content')):
    $wlWaiting = array_sum(queueMenu($db, $cfg)['admin-moderation'] ?? []); ?>
            <a class="source-tab" href="<?= $baseUrl ?>?action=admin-moderation#review"><i class="bi bi-eye"></i> <?= _h('a.wl.tab_review') ?> <span id="tab-badge-review" class="wl-tab-count"><?= $wlWaiting > 0 ? (int)$wlWaiting : '' ?></span> <i class="bi bi-box-arrow-up-right wl-tab-ext" aria-hidden="true"></i></a>
<?php endif; ?>
        </div>

        <div class="wl-view" id="view-whitelist">
            <div class="admin-toolbar-card">
                <div class="toolbar-row">
                    <div class="toolbar-search">
                        <span class="toolbar-search-icon"><i class="bi bi-search"></i></span>
                        <div class="search-input-wrap">
                            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="wl-search" placeholder="<?= _h(panelCan($db, $cfg, 'panel.users.edit') ? 'a.wl.wl_search_ph' : 'a.wl.wl_search_ph_no_ip') ?>" aria-label="<?= _h(panelCan($db, $cfg, 'panel.users.edit') ? 'a.wl.wl_search_ph' : 'a.wl.wl_search_ph_no_ip') ?>">
                            <button type="button" class="search-clear-btn" id="wl-search-clear" title="<?= _h('a.wl.clear_search') ?>"><i class="bi bi-x-lg"></i></button>
                        </div>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="wl-filter-source" title="<?= _h('js.wl.source') ?>">
                            <option value=""><?= _h('a.wl.src_all') ?></option>
                            <option value="web"><?= _h('a.wl.src_web') ?></option>
                            <option value="api"><?= _h('a.wl.src_api') ?></option>
                            <option value="admin"><?= _h('a.wl.src_admin') ?></option>
                            <option value="forum"><?= _h('a.wl.src_forum') ?></option>
                        </select>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="wl-filter-meta" title="<?= _h('a.wl.f_meta_title') ?>">
                            <option value=""><?= _h('a.wl.meta_all') ?></option>
                            <option value="none"><?= _h('a.wl.meta_none') ?></option>
                            <option value="pending"><?= _h('a.wl.meta_pending') ?></option>
                            <option value="fetching"><?= _h('a.wl.meta_fetching') ?></option>
                            <option value="done"><?= _h('a.wl.meta_done') ?></option>
                            <option value="failed"><?= _h('a.wl.meta_failed') ?></option>
                        </select>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="wl-perpage" title="<?= _h('a.wl.f_perpage_title') ?>">
                            <?= perPageOptions($cfg, 'a.wl.per_page') ?>
                        </select>
                        <button type="button" class="btn btn-sm wl-waiting-chip" id="wl-waiting" hidden></button>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="wl-filter-review" title="<?= _h('js.wl.lbl_review') ?>">
                            <option value=""><?= _h('a.wl.review_any') ?></option>
                            <option value="pending"><?= _h('a.wl.review_pending') ?></option>
                            <option value="approved"><?= _h('a.wl.review_approved') ?></option>
                            <option value="rejected"><?= _h('a.wl.review_rejected') ?></option>
                            <option value="none"><?= _h('a.wl.review_none') ?></option>
                        </select>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="wl-filter-content" title="<?= _h('js.wl.description') ?>">
                            <option value=""><?= _h('a.wl.content_any') ?></option>
                            <option value="approved"><?= _h('a.wl.content_approved') ?></option>
                            <option value="pending"><?= _h('a.wl.content_pending') ?></option>
                            <option value="rejected"><?= _h('a.wl.content_rejected') ?></option>
                            <option value="none"><?= _h('a.wl.content_none') ?></option>
                        </select>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="wl-filter-banned" title="<?= _h('a.wl.f_banned_title') ?>">
                            <option value="active"><?= _h('a.wl.st_active') ?></option>
                            <option value="banned"><?= _h('a.wl.st_banned') ?></option>
                            <option value="all"><?= _h('a.wl.st_both') ?></option>
                            <option value="dead"><?= _h('a.wl.st_dead') ?></option>
                        </select>
                    </div>
                    <div class="toolbar-right">
                        <div class="form-check form-check-inline wl-check m-0" title="<?= _h('a.wl.search_files_title') ?>">
                            <input class="form-check-input" type="checkbox" id="wl-search-files">
                            <label class="form-check-label" for="wl-search-files"><?= _h('a.wl.search_files') ?></label>
                        </div>
                        <div class="form-check form-switch wl-check m-0" title="<?= _h('a.wl.group_ip_title') ?>">
                            <input class="form-check-input" type="checkbox" role="switch" id="wl-group-ip">
                            <label class="form-check-label" for="wl-group-ip"><?= _h('a.wl.group_ip') ?></label>
                        </div>
                        <span id="wl-total" class="text-muted wl-total"></span>
                        <div class="btn-group wl-tool-dd" id="wl-meta-bulk-group">
                            <button <?= panelOnly('admin/whitelist_meta_queue') ?>type="button" class="btn btn-sm btn-outline-info dropdown-toggle" id="btn-wl-meta-bulk" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" title="<?= _h('a.wl.meta_bulk_title') ?>"><i class="bi bi-cloud-download"></i> <?= _h('js.wl.fetch_metadata') ?></button>
                            <ul class="dropdown-menu dropdown-menu-end wl-dd-menu">
                                <li><span class="h6 dropdown-header"><?= __('a.wl.meta_dd_head') ?></span></li>
                                <li><button type="button" class="dropdown-item" data-meta-scope="missing"><i class="bi bi-dash-circle"></i> <?= _h('a.wl.meta_missing') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-scope="failed"><i class="bi bi-x-circle"></i> <?= _h('a.wl.meta_failed') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-scope="missing_failed"><i class="bi bi-plus-slash-minus"></i> <?= _h('a.wl.meta_missing_failed') ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><button type="button" class="dropdown-item" data-meta-page><i class="bi bi-file-earmark"></i> <?= _h('a.wl.meta_page') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-near><i class="bi bi-files"></i> <?= __('a.wl.meta_near', ['n' => max(1, min(20, (int)($cfg['admin_near_pages'] ?? 2)))]) ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><button type="button" class="dropdown-item" data-meta-scope="all"><i class="bi bi-arrow-repeat"></i> <?= _h('a.wl.meta_all_refetch') ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><span class="h6 dropdown-header"><?= __('a.wl.meta_within_head') ?></span></li>
                                <li><button type="button" class="dropdown-item" data-meta-date="24"><i class="bi bi-clock-history"></i> <?= _h('a.wl.last_24h') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-date="168"><i class="bi bi-calendar-week"></i> <?= _h('a.wl.last_7d') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-date="336"><i class="bi bi-calendar-range"></i> <?= _h('a.wl.last_14d') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-date="custom"><i class="bi bi-calendar-event"></i> <?= __('a.wl.custom_range') ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><button type="button" class="dropdown-item text-danger" data-meta-cancel><i class="bi bi-x-octagon"></i> <?= __('a.wl.meta_cancel') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-meta-restore><i class="bi bi-arrow-counterclockwise"></i> <?= _h('a.wl.meta_restore') ?><small><?= _h('a.wl.meta_restore_title') ?></small></button></li>
                                <li><div class="dropdown-item-text wl-dd-note"><?= __('a.wl.meta_dd_note') ?></div></li>
                            </ul>
                        </div>
                        <div class="btn-group wl-tool-dd" id="wl-scrape-bulk-group">
                            <button <?= panelOnly('admin/whitelist_scrape_bulk') ?>type="button" class="btn btn-sm btn-outline-info" id="btn-wl-scrape-bulk" title="<?= _h('a.wl.scrape_title') ?>"><i class="bi bi-arrow-repeat"></i> <span id="wl-scrape-label"><?= _h('a.wl.scrape') ?></span></button>
                            <button <?= panelOnly('admin/whitelist_scrape_bulk') ?>type="button" class="btn btn-sm btn-outline-info dropdown-toggle dropdown-toggle-split" id="btn-wl-scrape-caret" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" title="<?= _h('a.wl.scrape_more_title') ?>"><span class="visually-hidden"><?= _h('a.wl.scrape_toggle') ?></span></button>
                            <ul class="dropdown-menu dropdown-menu-end wl-dd-menu">
                                <li><span class="h6 dropdown-header"><?= __('a.wl.scrape_dd_head') ?></span></li>
                                <li><button type="button" class="dropdown-item" data-scrape-scope="page"><i class="bi bi-file-earmark"></i> <?= _h('a.wl.scrape_page') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-near><i class="bi bi-files"></i> <?= __('a.wl.scrape_near', ['n' => max(1, min(20, (int)($cfg['admin_near_pages'] ?? 2)))]) ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-scope="stale"><i class="bi bi-hourglass-split"></i> <?= _h('a.wl.scrape_stale') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-scope="all"><i class="bi bi-collection"></i> <?= _h('a.wl.scrape_all') ?></button></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><span class="h6 dropdown-header"><?= __('a.wl.added_within') ?></span></li>
                                <li><button type="button" class="dropdown-item" data-scrape-date="24"><i class="bi bi-clock-history"></i> <?= _h('a.wl.last_24h') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-date="168"><i class="bi bi-calendar-week"></i> <?= _h('a.wl.last_7d') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-date="336"><i class="bi bi-calendar-range"></i> <?= _h('a.wl.last_14d') ?></button></li>
                                <li><button type="button" class="dropdown-item" data-scrape-date="custom"><i class="bi bi-calendar-event"></i> <?= __('a.wl.custom_range') ?></button></li>
                                <li><div class="dropdown-item-text wl-dd-note"><?= _h('a.wl.scrape_dd_note') ?></div></li>
                            </ul>
                        </div>
                        <button <?= panelOnly('admin/whitelist_add') ?>class="btn btn-sm btn-primary" id="btn-wl-add"><i class="bi bi-plus-lg"></i> <?= _h('a.wl.add_hashes') ?></button>
                    </div>
                </div>
                <div class="sf-host" id="wl-filters" data-facts="1" data-desc="1" data-popular="<?= tagsPopularMax($cfg) ?>" data-kinds="<?= sanitize(json_encode(factsKinds($cfg))) ?>" data-catalog="<?= sanitize(json_encode(factsCatalog($cfg, $db))) ?>"></div>
                <div class="wl-chips d-hidden" id="wl-chips"></div>
            </div>

            <div class="wl-bulk d-hidden" id="wl-bulk">
                <span class="wl-bulk-count" id="wl-bulk-count"><?= _h('js.wl.selected_count', ['n' => 0]) ?></span>
                <button <?= panelOnly('admin/whitelist_delete') ?>type="button" class="btn btn-sm btn-outline-danger" id="btn-bulk-delete"><i class="bi bi-trash"></i> <?= _h('common.delete') ?></button>
                <button <?= panelOnly('admin/whitelist_ban') ?>type="button" class="btn btn-sm btn-outline-warning" id="btn-bulk-ban"><i class="bi bi-slash-circle"></i> <?= _h('js.wl.ban') ?></button>
                <button <?= panelOnly('admin/whitelist_fetch_meta') ?>type="button" class="btn btn-sm btn-outline-info" id="btn-bulk-meta" title="<?= _h('a.wl.bulk_meta_title') ?>"><i class="bi bi-cloud-download"></i> <?= _h('js.wl.fetch_metadata') ?></button>
                <button <?= panelOnly('admin/whitelist_review') ?>type="button" class="btn btn-sm btn-outline-success" id="wl-approve"><i class="bi bi-check-lg"></i> <?= _h('a.wl.approve') ?></button>
                <button <?= panelOnly('admin/whitelist_review') ?>type="button" class="btn btn-sm btn-outline-danger" id="wl-reject"><i class="bi bi-x-lg"></i> <?= _h('a.wl.reject') ?></button>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="btn-bulk-clear"><i class="bi bi-x-lg"></i> <?= _h('a.wl.clear') ?></button>
            </div>

            <div class="table-responsive">
                <table class="table table-dark table-hover wl-table<?= panelPicks('admin/whitelist_delete', 'admin/whitelist_ban', 'admin/whitelist_fetch_meta', 'admin/whitelist_review') ?>" id="wl-table">
                    <colgroup>
                        <col class="wl-c-check"><col class="wl-c-id"><col class="wl-c-hash"><col class="wl-c-flex"><col class="wl-c-size"><col class="wl-c-files"><col class="wl-c-source"><col class="wl-c-ip"><col class="wl-c-meta"><col class="wl-c-sl"><col class="wl-c-date"><col class="wl-c-actions">
                    </colgroup>
                    <thead><tr>
                        <th class="wl-th-check"><input type="checkbox" class="form-check-input" id="wl-select-all" title="<?= _h('a.wl.select_all_title') ?>"></th>
                        <th class="sortable" data-sort="id"><button type="button" class="th-sort"><?= _h('a.wl.col_id') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="hash"><button type="button" class="th-sort"><?= _h('js.wl.lbl_info_hash') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="name"><button type="button" class="th-sort"><?= _h('js.wl.lbl_name') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="size"><button type="button" class="th-sort"><?= _h('js.wl.lbl_size') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="files" title="<?= _h('a.wl.col_files_title') ?>"><button type="button" class="th-sort"><?= _h('js.wl.files') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable col-badge" data-sort="source"><button type="button" class="th-sort"><?= _h('js.wl.source') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="ip"><button type="button" class="th-sort"><?= _h('js.wl.snap_ip') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable col-badge" data-sort="meta"><button type="button" class="th-sort"><?= _h('a.wl.col_meta') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="seeders" title="<?= _h('a.wl.col_sl_title') ?>"><button type="button" class="th-sort"><?= _h('a.wl.col_sl') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="date"><button type="button" class="th-sort"><?= _h('a.wl.col_date') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="th-actions wl-th-actions"><?= _h('a.wl.col_actions') ?></th>
                    </tr></thead>
                    <tbody id="wl-body"></tbody>
                </table>
            </div>
            <div class="admin-pagination" id="wl-pagination"></div>
        </div>

        <div class="wl-view d-hidden" id="view-requests">
            <div class="admin-toolbar-card">
                <div class="toolbar-row">
                    <div class="btn-group btn-group-sm" role="group" aria-label="<?= _h('a.wl.rq_filter') ?>" id="wr-status">
                        <button type="button" class="btn btn-outline-secondary active" data-status="open"><?= _h('a.wl.rq_open') ?></button>
                        <button type="button" class="btn btn-outline-secondary" data-status="approved"><?= _h('a.wl.rq_approved') ?></button>
                        <button type="button" class="btn btn-outline-secondary" data-status="rejected"><?= _h('a.wl.rq_rejected') ?></button>
                    </div>
                    <span class="text-muted wl-total" id="wr-total"></span>
                </div>
                <small class="settings-hint d-block mt-2"><?= _h('a.wl.rq_intro') ?></small>
            </div>
            <div id="wr-body"></div>
            <div class="admin-pagination" id="wr-pagination"></div>
        </div>

        <div class="wl-view d-hidden" id="view-banned">
            <div class="admin-toolbar-card">
                <div class="toolbar-row">
                    <div class="toolbar-search">
                        <span class="toolbar-search-icon"><i class="bi bi-search"></i></span>
                        <div class="search-input-wrap">
                            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="bn-search" placeholder="<?= _h('a.wl.bn_search_ph') ?>" aria-label="<?= _h('a.wl.bn_search_ph') ?>">
                            <button type="button" class="search-clear-btn" id="bn-search-clear" title="<?= _h('a.wl.clear_search') ?>"><i class="bi bi-x-lg"></i></button>
                        </div>
                    </div>
                    <div class="toolbar-right">
                        <span id="bn-total" class="text-muted wl-total"></span>
                        <button <?= panelOnly('admin/banned_add') ?>class="btn btn-sm btn-outline-danger" id="btn-bn-add"><i class="bi bi-slash-circle"></i> <?= _h('a.wl.ban_hashes') ?></button>
                    </div>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-dark table-hover wl-table" id="bn-table">
                    <colgroup>
                        <col class="wl-c-hash"><col class="wl-c-flex"><col class="wl-c-flex"><col class="wl-c-source"><col class="wl-c-date"><col class="wl-c-actions-2">
                    </colgroup>
                    <thead><tr>
                        <th class="sortable" data-sort="hash"><button type="button" class="th-sort"><?= _h('js.wl.lbl_info_hash') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th><?= _h('js.wl.lbl_name') ?></th>
                        <th class="sortable" data-sort="reason"><button type="button" class="th-sort"><?= _h('js.wl.snap_reason') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable col-badge" data-sort="source"><button type="button" class="th-sort"><?= _h('js.wl.source') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="date"><button type="button" class="th-sort"><?= _h('a.wl.col_date') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="th-actions wl-th-actions"><?= _h('a.wl.col_actions') ?></th>
                    </tr></thead>
                    <tbody id="bn-body"></tbody>
                </table>
            </div>
            <div class="admin-pagination" id="bn-pagination"></div>
        </div>

        <div class="wl-view d-hidden" id="view-clients">
            <div class="admin-toolbar-card">
                <div class="toolbar-row">
                    <div class="wl-toolbar-note text-muted"><i class="bi bi-info-circle"></i> <?= __('a.wl.cl_note') ?></div>
                    <div class="toolbar-right">
                        <span id="cl-total" class="text-muted wl-total"></span>
                        <button class="btn btn-sm btn-primary" id="btn-cl-create"><i class="bi bi-plus-lg"></i> <?= _h('a.wl.cl_create') ?></button>
                    </div>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-dark table-hover wl-table" id="cl-table">
                    <colgroup>
                        <col class="wl-c-flex"><col class="wl-c-scope"><col class="wl-c-keyid"><col class="wl-c-secret"><col class="wl-c-enabled"><col class="wl-c-date"><col class="wl-c-date"><col class="wl-c-ip"><col class="wl-c-num"><col class="wl-c-actions-4">
                    </colgroup>
                    <thead><tr>
                        <th><?= _h('a.wl.col_label') ?></th>
                        <th class="col-badge" title="<?= _h('a.wl.col_scope_title') ?>"><?= _h('a.wl.col_scope') ?></th>
                        <th><?= _h('js.wl.snap_key_id') ?></th>
                        <th><?= _h('a.wl.col_secret') ?></th>
                        <th class="col-badge"><?= _h('a.wl.col_enabled') ?></th>
                        <th><?= _h('js.wl.snap_created') ?></th>
                        <th><?= _h('a.wl.col_last_used') ?></th>
                        <th><?= _h('a.wl.col_last_ip') ?></th>
                        <th class="wl-num"><?= _h('a.wl.col_requests') ?></th>
                        <th class="th-actions wl-th-actions"><?= _h('a.wl.col_actions') ?></th>
                    </tr></thead>
                    <tbody id="cl-body"></tbody>
                </table>
            </div>
        </div>

        <div class="wl-view d-hidden" id="view-bans">
            <div class="admin-toolbar-card">
                <div class="toolbar-row">
                    <div class="toolbar-search">
                        <span class="toolbar-search-icon"><i class="bi bi-search"></i></span>
                        <div class="search-input-wrap">
                            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="ab-search" placeholder="<?= _h('a.wl.ab_search_ph') ?>" aria-label="<?= _h('a.wl.ab_search_ph') ?>">
                            <button type="button" class="search-clear-btn" id="ab-search-clear" title="<?= _h('a.wl.clear_search') ?>"><i class="bi bi-x-lg"></i></button>
                        </div>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="ab-status" aria-label="<?= _h('status.f_status') ?>">
                            <option value="active"><?= _h('a.wl.ab_active') ?></option>
                            <option value="all"><?= _h('a.wl.ab_all') ?></option>
                        </select>
                    </div>
                    <div class="toolbar-right">
                        <span id="ab-total" class="text-muted wl-total"></span>
                        <button class="btn btn-sm btn-outline-danger" id="btn-ab-add"><i class="bi bi-shield-x"></i> <?= _h('a.wl.ban_ip') ?></button>
                    </div>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-dark table-hover wl-table" id="ab-table">
                    <colgroup>
                        <col class="wl-c-ipv6"><col class="wl-c-bucket"><col class="wl-c-flex"><col class="wl-c-keyid"><col class="wl-c-flex"><col class="wl-c-date"><col class="wl-c-date"><col class="wl-c-date-lg"><col class="wl-c-actions-2">
                    </colgroup>
                    <thead><tr>
                        <th class="sortable" data-sort="ip"><button type="button" class="th-sort"><?= _h('js.wl.snap_ip') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th><?= _h('a.wl.col_bucket') ?></th>
                        <th class="sortable" data-sort="reason"><button type="button" class="th-sort"><?= _h('js.wl.snap_reason') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th><?= _h('js.wl.snap_key_id') ?></th>
                        <th><?= _h('js.wl.snap_endpoint') ?></th>
                        <th class="sortable" data-sort="date"><button type="button" class="th-sort"><?= _h('js.wl.snap_created') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th class="sortable" data-sort="expires"><button type="button" class="th-sort"><?= _h('js.wl.snap_expires') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                        <th><?= _h('a.wl.col_lifted') ?></th>
                        <th class="th-actions wl-th-actions"><?= _h('a.wl.col_actions') ?></th>
                    </tr></thead>
                    <tbody id="ab-body"></tbody>
                </table>
            </div>
            <div class="admin-pagination" id="ab-pagination"></div>
        </div>
    </div>

    <div class="modal fade" id="wlAddModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-plus-circle text-info"></i> <?= _h('a.wl.add_modal_title') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted wl-hint"><?= __('a.wl.add_modal_note') ?></p>
                    <textarea class="form-control bg-dark text-light border-secondary wl-textarea" id="wl-add-input" rows="6" aria-label="<?= _h('a.wl.add_modal_title') ?>" placeholder="magnet:?xt=urn:btih:...&#10;0123456789abcdef0123456789abcdef01234567"></textarea>
                    <div class="wl-small text-muted mt-1" id="wl-add-count" role="status"></div>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.close') ?></button>
                        <button type="button" class="btn btn-primary btn-sm" id="wl-add-submit"><i class="bi bi-plus-lg"></i> <?= _h('a.wl.add') ?></button>
                    </div>
                    <div id="wl-add-results" class="wl-results mt-3"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="bnAddModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-slash-circle text-danger"></i> <?= _h('a.wl.ban_hashes') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="text-muted wl-hint"><?= __('a.wl.bn_modal_note') ?></p>
                    <textarea class="form-control bg-dark text-light border-secondary wl-textarea" id="bn-add-input" rows="6" aria-label="<?= _h('a.wl.ban_hashes') ?>" placeholder="magnet:?xt=urn:btih:...&#10;0123456789abcdef0123456789abcdef01234567"></textarea>
                    <div class="wl-small text-muted mt-1" id="bn-add-count" role="status"></div>
                    <div class="mt-2">
                        <label class="form-label wl-label" for="bn-add-reason"><?= _h('js.wl.snap_reason') ?> <small class="text-muted"><?= _h('a.wl.optional') ?></small></label>
                        <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="bn-add-reason" maxlength="255" placeholder="<?= _h('js.wl.ban_reason_placeholder') ?>">
                    </div>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.close') ?></button>
                        <button type="button" class="btn btn-danger btn-sm" id="bn-add-submit"><i class="bi bi-slash-circle"></i> <?= _h('js.wl.ban') ?></button>
                    </div>
                    <div id="bn-add-alert" class="mt-2"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="wlDetailsModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-file-earmark-text"></i> <?= _h('a.wl.details_title') ?> <span id="wd-title-id" class="text-muted"></span></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body" id="wd-body"></div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="wlReloadModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-arrow-clockwise text-info"></i> <?= _h('a.wl.reload_modal_title') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="text-light mb-2" style="font-size:0.9rem;"><?= __('a.wl.reload_modal_note', ['svc' => sanitize($svcName !== '' ? $svcName : '<service>')]) ?></p>
                    <form id="wl-reload-form">
                        <div class="mb-3">
                            <label class="form-label" style="font-size:0.85rem;color:#bbb;" for="wl-reload-password"><?= _h('a.wl.admin_password') ?></label>
                            <input type="text" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
                            <span class="pw-field"><input type="password" class="form-control bg-dark text-light border-secondary" id="wl-reload-password" autocomplete="current-password" required><?= passwordEye() ?></span>
                        </div>
                        <div class="d-flex justify-content-center gap-2 mt-3">
                            <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                            <button type="submit" class="btn btn-info btn-sm text-dark"><i class="bi bi-arrow-clockwise"></i> <?= _h('a.wl.reload_now') ?></button>
                        </div>
                    </form>
                    <div id="wl-reload-alert" class="mt-2"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="tokenModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false">
        <div class="modal-dialog">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-key text-warning"></i> <span id="token-title"></span></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="wl-hint"><strong><?= _h('a.wl.col_label') ?>:</strong> <span id="token-label"></span> &nbsp; <strong><?= _h('js.wl.snap_key_id') ?>:</strong> <code id="token-keyid"></code></p>
                    <p class="text-warning wl-hint"><i class="bi bi-exclamation-triangle-fill"></i> <?= __('a.wl.token_warn') ?></p>
                    <div class="wl-copybox">
                        <code id="token-value" class="wl-copybox-code"></code>
                        <button type="button" class="btn btn-sm wl-copybox-btn" id="token-copy" title="<?= _h('a.wl.copy_token') ?>" aria-label="<?= _h('a.wl.copy_token') ?>"><i class="bi bi-clipboard"></i></button>
                    </div>
                    <div class="wl-hint mt-3"><?= _h('a.wl.cl_docs') ?></div>
                    <div class="wl-copybox">
                        <code id="token-docs" class="wl-copybox-code"></code>
                        <button type="button" class="btn btn-sm wl-copybox-btn" id="token-docs-copy" title="<?= _h('js.wl.cl_docs_copy') ?>" aria-label="<?= _h('js.wl.cl_docs_copy') ?>"><i class="bi bi-clipboard"></i></button>
                        <a class="btn btn-sm wl-copybox-btn" id="token-docs-open" href="#" target="_blank" rel="noopener noreferrer" title="<?= _h('a.wl.cl_docs_open') ?>" aria-label="<?= _h('a.wl.cl_docs_open') ?>"><i class="bi bi-box-arrow-up-right"></i></a>
                    </div>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('a.wl.token_done') ?></button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="clHeirModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-trash text-danger"></i> <?= _h('js.wl.delete_api_client') ?> <span class="text-info" id="cl-heir-name"></span></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="wl-hint"><?= _h('a.wl.cl_heir_intro') ?></p>
                    <ul class="wl-hint" id="cl-heir-uses"></ul>
                    <label class="form-label wl-label" for="cl-heir-to"><?= _h('a.wl.cl_heir_what') ?></label>
                    <select class="form-select form-select-sm bg-dark text-light border-secondary" id="cl-heir-to"></select>
                    <p class="wl-hint mt-2"><?= _h('a.wl.cl_heir_rotate') ?></p>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                        <button type="button" class="btn btn-danger btn-sm" id="cl-heir-go"><i class="bi bi-trash"></i> <?= _h('js.common.delete') ?></button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="clOptsModal" data-draft="all" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-key text-warning"></i> <span id="cl-opts-title"></span></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body cl-opts">
                    <div class="cl-field">
                        <label class="cl-label" for="cl-opts-label"><?= _h('a.wl.cl_label') ?></label>
                        <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="cl-opts-label" maxlength="100" placeholder="<?= _h('a.wl.cl_label_ph') ?>">
                    </div>
                    <div class="cl-field">
                        <label class="cl-label" for="cl-opts-scope"><?= _h('a.wl.col_scope') ?></label>
                        <select class="form-select form-select-sm bg-dark text-light border-secondary" id="cl-opts-scope">
                            <option value="whitelist"><?= _h('a.wl.cl_scope_wl') ?></option>
                            <option value="abuse"><?= _h('a.wl.cl_scope_abuse') ?></option>
                            <option value="users"><?= _h('a.wl.cl_scope_users') ?></option>
                            <option value="shop"><?= _h('a.wl.cl_scope_shop') ?></option>
                            <option value="federation"><?= _h('a.wl.cl_scope_fed') ?></option>
                            <option value="all"><?= _h('a.wl.cl_scope_all') ?></option>
                        </select>
                        <div class="cl-hint" id="cl-opts-scope-hint"><?= __('js.wl.cl_scope_hint') ?></div>
                    </div>

                    <div class="cl-can" id="cl-opts-can"></div>

                    <div class="cl-field">
                        <label class="cl-label" for="cl-opts-imgdomains"><?= _h('a.wl.cl_imgdomains') ?></label>
                        <textarea class="form-control form-control-sm bg-dark text-light border-secondary" id="cl-opts-imgdomains" rows="2" maxlength="1000" spellcheck="false" placeholder="<?= _h('a.wl.cl_imgdomains_ph') ?>"></textarea>
                        <div class="cl-hint"><?= _h('a.wl.cl_imgdomains_hint') ?></div>
                    </div>

                    <div id="cl-opts-submit-block" hidden>
                        <div class="cl-field">
                            <label class="cl-label" for="cl-opts-approve"><?= _h('a.wl.cl_approve') ?></label>
                            <select class="form-select form-select-sm bg-dark text-light border-secondary" id="cl-opts-approve">
                                <option value="auto"><?= _h('a.wl.cl_approve_auto') ?></option>
                                <option value="review"><?= _h('js.wl.cl_approve_rev') ?></option>
                            </select>
                            <div class="cl-hint" id="cl-opts-approve-hint"><?= __('a.wl.cl_approve_hint') ?></div>
                        </div>
                        <div class="cl-field">
                            <div class="cl-label"><?= _h('a.wl.cl_fields') ?></div>
                            <div class="form-check cl-check cl-check-fixed">
                                <input class="form-check-input" type="checkbox" id="cl-opts-f-hash" checked disabled>
                                <label class="form-check-label" for="cl-opts-f-hash"><?= _h('a.wl.cl_f_hash') ?> <code>magnet</code> / <code>hash</code>
                                    <span class="cl-always"><?= _h('a.wl.cl_f_always') ?></span></label>
                            </div>
                            <div class="form-check cl-check"><input class="form-check-input cl-opts-field" type="checkbox" id="cl-opts-f-name" value="name"><label class="form-check-label" for="cl-opts-f-name"><?= _h('a.wl.cl_f_name') ?> <code>name</code></label></div>
                            <div class="form-check cl-check"><input class="form-check-input cl-opts-field" type="checkbox" id="cl-opts-f-url" value="url"><label class="form-check-label" for="cl-opts-f-url"><?= _h('a.wl.cl_f_url') ?> <code>ref.url</code></label></div>
                            <div class="form-check cl-check"><input class="form-check-input cl-opts-field" type="checkbox" id="cl-opts-f-source_id" value="source_id"><label class="form-check-label" for="cl-opts-f-source_id"><?= _h('a.wl.cl_f_source_id') ?> <code>ref.post_id</code></label></div>
                            <div class="cl-hint"><?= __('a.wl.cl_fields_hint') ?></div>
                        </div>
                        <div class="cl-field">
                            <label class="cl-label" for="cl-opts-describe"><?= _h('a.wl.cl_describe') ?></label>
                            <select class="form-select form-select-sm bg-dark text-light border-secondary" id="cl-opts-describe">
                                <option value="off"><?= _h('a.wl.cl_describe_off') ?></option>
                                <option value="queue"><?= _h('a.wl.cl_describe_queue') ?></option>
                                <option value="publish"><?= _h('a.wl.cl_describe_publish') ?></option>
                            </select>
                            <div class="cl-hint"><?= __('a.wl.cl_describe_hint') ?></div>
                        </div>
                        <div class="cl-field" id="cl-opts-describe-accounts-field" hidden>
                            <label class="cl-label" for="cl-opts-describe-accounts"><?= _h('a.wl.cl_describe_accounts') ?></label>
                            <select class="form-select form-select-sm bg-dark text-light border-secondary" id="cl-opts-describe-accounts"></select>
                            <div class="cl-hint"><?= _h('a.wl.cl_describe_accounts_hint') ?></div>
                        </div>
                    </div>

                    <div id="cl-opts-abuse-block" hidden>
                        <div class="cl-field">
                            <label class="cl-label" for="cl-opts-abuse"><?= _h('a.wl.cl_abuse') ?></label>
                            <select class="form-select form-select-sm bg-dark text-light border-secondary" id="cl-opts-abuse">
                                <option value="review"><?= _h('a.wl.cl_abuse_rev') ?></option>
                                <option value="auto"><?= _h('a.wl.cl_abuse_auto') ?></option>
                            </select>
                            <div class="cl-hint" id="cl-opts-abuse-hint"><?= __('a.wl.cl_abuse_hint') ?></div>
                        </div>
                        <div class="cl-field">
                            <div class="cl-label"><?= _h('a.wl.cl_afields') ?></div>
                            <div class="form-check cl-check cl-check-fixed">
                                <input class="form-check-input" type="checkbox" id="cl-opts-af-hash" checked disabled>
                                <label class="form-check-label" for="cl-opts-af-hash"><?= _h('a.wl.cl_f_hash') ?> <code>magnet</code> / <code>hash</code>
                                    <span class="cl-always"><?= _h('a.wl.cl_f_always') ?></span></label>
                            </div>
                            <div class="form-check cl-check"><input class="form-check-input cl-opts-afield" type="checkbox" id="cl-opts-af-title" value="title"><label class="form-check-label" for="cl-opts-af-title"><?= _h('a.wl.cl_af_title') ?> <code>title</code></label></div>
                            <div class="form-check cl-check"><input class="form-check-input cl-opts-afield" type="checkbox" id="cl-opts-af-evidence" value="evidence_url"><label class="form-check-label" for="cl-opts-af-evidence"><?= _h('a.wl.cl_af_evidence') ?> <code>evidence_url</code></label></div>
                            <div class="form-check cl-check"><input class="form-check-input cl-opts-afield" type="checkbox" id="cl-opts-af-reason" value="reason"><label class="form-check-label" for="cl-opts-af-reason"><?= _h('a.wl.cl_af_reason') ?> <code>reason</code></label></div>
                            <div class="form-check cl-check"><input class="form-check-input cl-opts-afield" type="checkbox" id="cl-opts-af-reporter" value="reporter"><label class="form-check-label" for="cl-opts-af-reporter"><?= _h('a.wl.cl_af_reporter') ?> <code>reporter</code></label></div>
                            <div class="form-check cl-check"><input class="form-check-input cl-opts-afield" type="checkbox" id="cl-opts-af-statement" value="statement"><label class="form-check-label" for="cl-opts-af-statement"><?= _h('a.wl.cl_af_statement') ?> <code>statement</code></label></div>
                            <div class="cl-hint"><?= __('a.wl.cl_afields_hint') ?></div>
                        </div>
                    </div>

                    <div class="cl-note" id="cl-opts-bridge-note" hidden></div>

                    <div class="cl-field cl-field-last">
                        <div class="cl-label"><?= _h('a.wl.cl_docs') ?></div>
                        <div class="wl-copybox">
                            <code id="cl-opts-docs" class="wl-copybox-code"></code>
                            <button type="button" class="btn btn-sm wl-copybox-btn" id="cl-opts-docs-copy" title="<?= _h('js.wl.cl_docs_copy') ?>" aria-label="<?= _h('js.wl.cl_docs_copy') ?>"><i class="bi bi-clipboard"></i></button>
                            <a class="btn btn-sm wl-copybox-btn" id="cl-opts-docs-open" href="#" target="_blank" rel="noopener noreferrer" title="<?= _h('a.wl.cl_docs_open') ?>" aria-label="<?= _h('a.wl.cl_docs_open') ?>"><i class="bi bi-box-arrow-up-right"></i></a>
                        </div>
                        <div class="cl-hint"><?= __('a.wl.cl_docs_hint') ?></div>
                    </div>
                </div>
                <div class="modal-footer border-secondary">
                    <span class="wl-small text-danger me-auto" id="cl-opts-alert" role="alert"></span>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                    <button type="button" class="btn btn-primary btn-sm" id="cl-opts-save"><?= _h('common.save') ?></button>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="snapshotModal" tabindex="-1">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-shield-x text-danger"></i> <?= _h('a.wl.snapshot_title') ?> <span id="snapshot-title-id" class="text-muted"></span></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <div id="snapshot-meta" class="wl-kv wl-kv-cols mb-3"></div>
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="wl-label"><?= _h('a.wl.snapshot_label') ?></span>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="snapshot-copy"><i class="bi bi-clipboard"></i> <?= _h('a.wl.copy_json') ?></button>
                    </div>
                    <pre class="wl-pre" id="snapshot-pre"></pre>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-outline-warning btn-sm d-hidden" id="snapshot-lift"><i class="bi bi-unlock"></i> <?= _h('js.wl.lift_ban') ?></button>
                        <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.close') ?></button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="abAddModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-shield-x text-danger"></i> <?= _h('a.wl.ab_modal_title') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <form id="ab-add-form">
                        <div class="mb-2">
                            <label class="form-label wl-label" for="ab-add-ip"><?= _h('a.wl.ab_ip') ?></label>
                            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="ab-add-ip" required placeholder="<?= _h('a.wl.ab_ip_ph') ?>">
                        </div>
                        <div class="mb-2">
                            <label class="form-label wl-label" for="ab-add-days"><?= _h('a.wl.ab_days') ?></label>
                            <input type="number" class="form-control form-control-sm bg-dark text-light border-secondary" id="ab-add-days" min="1" max="3650" placeholder="30">
                        </div>
                        <div class="mb-2">
                            <label class="form-label wl-label" for="ab-add-reason"><?= _h('js.wl.snap_reason') ?> <small class="text-muted"><?= _h('a.wl.optional') ?></small></label>
                            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="ab-add-reason" maxlength="255">
                        </div>
                        <div class="d-flex justify-content-end gap-2 mt-3">
                            <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                            <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-shield-x"></i> <?= _h('a.wl.ban_ip') ?></button>
                        </div>
                    </form>
                    <div id="ab-add-alert" class="mt-2"></div>
                </div>
            </div>
        </div>
    </div>
    <?php $footerInPanel = true; include __DIR__ . '/../footer.php'; ?>

    <div class="toast-container position-fixed bottom-0 end-0 p-3" id="toast-container"></div>

    <script<?= nonceAttr() ?>>if (window.LangSwap) window.LangSwap.mark();</script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script src="<?= $baseUrl ?>assets/js/passwords.js<?= assetVer('assets/js/passwords.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-common.js<?= assetVer('assets/js/admin-common.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-filetree.js<?= assetVer('assets/js/admin-filetree.js') ?>"></script>
    <?= userAvatarScriptTag($baseUrl, $cfg) ?>
    <script src="<?= $baseUrl ?>assets/js/ytplayer.js<?= assetVer('assets/js/ytplayer.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/magnetcard.js<?= assetVer('assets/js/magnetcard.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/lightbox.js<?= assetVer('assets/js/lightbox.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/filters.js<?= assetVer('assets/js/filters.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/hash-input.js<?= assetVer('assets/js/hash-input.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-wl-core.js<?= assetVer('assets/js/admin-wl-core.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-wl-status.js<?= assetVer('assets/js/admin-wl-status.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-wl-requests.js<?= assetVer('assets/js/admin-wl-requests.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-wl-list.js<?= assetVer('assets/js/admin-wl-list.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-wl-details.js<?= assetVer('assets/js/admin-wl-details.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-wl-banned.js<?= assetVer('assets/js/admin-wl-banned.js') ?>"></script>
    <?php if (panelMay($db, $cfg, 'admin/fetch_api_clients')): ?>
    <script src="<?= $baseUrl ?>assets/js/admin-wl-api.js<?= assetVer('assets/js/admin-wl-api.js') ?>"></script>
    <?php endif; ?>
</body>
</html>
