<!DOCTYPE html>
<html <?= langHtmlAttrs((string)($action ?? '')) ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= _h('a.reports.title') ?> &mdash; <?= sanitize($cfg['site_name'] ?? 'Tracker') ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous">
    <?= iconFontTag($cfg) ?>
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/shared.css<?= assetVer('assets/css/shared.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/admin.css<?= assetVer('assets/css/admin.css') ?>">
    <link rel="stylesheet" href="<?= $baseUrl ?>assets/css/detail-panel.css<?= assetVer('assets/css/detail-panel.css') ?>">
    <link rel="icon" type="image/svg+xml" href="<?= $baseUrl ?>assets/img/favicon.svg">
    <link rel="icon" type="image/x-icon" href="<?= $baseUrl ?>assets/img/favicon.ico">
    <?= langJsBridge($baseUrl) ?>
</head>
<body class="admin-body admin-hc"<?= panelRights($db, $cfg) ?> data-api-base="<?= $baseUrl ?>api.php?endpoint=" data-csrf="<?= $csrfToken ?>" data-login-path="<?= sanitize(adminLoginPath($cfg)) ?>">
    <div class="admin-container admin-wide" role="main">
        <?php $svcName = trim($cfg['opentracker_service_name'] ?? ''); ?>
        <div class="admin-header">
            <h1 class="admin-title"><i class="bi bi-flag"></i> <?= _h('a.reports.title') ?> <span class="idx-subtitle"><?= __('a.reports.subtitle') ?></span></h1>
            <?php $current = 'admin'; $navExtra = $svcName !== '' ? __DIR__ . '/_tracker_service.php' : null; include __DIR__ . '/_header_actions.php'; ?>
        </div>

        <?php
        $torrentTabs = panelCan($db, $cfg, 'panel.reports.view');
        $msgTab = pmEnabled($cfg) && panelCan($db, $cfg, 'panel.messages.view');
        $crKinds = array_keys(array_filter(contentReportPanelKinds($db, $cfg), fn($k) => $k['on']));
        $firstTab = $torrentTabs ? 'reports' : ($msgTab ? 'messages' : ($crKinds ? CONTENT_REPORT_KINDS[$crKinds[0]]['right'] : ''));
        ?>
        <?php if (adminPageAllowed($db, $cfg, 'settings') && ownerAccountProblem($db, $cfg) === 'foreign'): ?>
        <div class="alert alert-warning py-2 px-3" role="alert"><i class="bi bi-exclamation-triangle-fill"></i> <?= __('a.reports.owner_name_taken', ['name' => sanitize($cfg['admin_username'] ?? ''), 'url' => $baseUrl . '?action=settings#section-credentials']) ?></div>
        <?php endif; ?>
        <?php
        $upkeep = adminPageAllowed($db, $cfg, 'settings') ? upkeepProblems($cfg) : [];
        ?>
        <?php if ($upkeep): ?>
        <div class="alert alert-warning py-2 px-3" role="alert">
            <?php foreach ($upkeep as $line): ?><div><i class="bi bi-exclamation-triangle-fill"></i> <?= sanitize($line) ?></div><?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="source-tabs" role="tablist">
            <?php if ($torrentTabs): ?>
            <button class="source-tab active" data-source="reports"><i class="bi bi-inbox"></i> <?= _h('a.reports.tab_active') ?> <span id="reports-badge" class="appeals-count-badge d-hidden"></span></button>
            <button class="source-tab" data-source="archives"><i class="bi bi-archive"></i> <?= _h('a.reports.tab_archives') ?></button>
            <button class="source-tab" data-source="appeals"><i class="bi bi-megaphone"></i> <?= _h('a.reports.tab_appeals') ?> <span id="appeals-badge" class="appeals-count-badge d-hidden"></span></button>
            <button class="source-tab" data-source="appeal_archives"><i class="bi bi-archive"></i> <?= _h('a.reports.tab_appeal_archives') ?></button>
            <?php endif; ?>
            <?php if ($msgTab): ?>
            <button class="source-tab<?= $firstTab === 'messages' ? ' active' : '' ?>" data-source="messages"><i class="bi bi-chat-left-text"></i> <?= _h('a.reports.tab_messages') ?> <span id="msgrep-badge" class="appeals-count-badge d-hidden"></span></button>
            <?php endif; ?>
            <?php foreach ($crKinds as $k): ['right' => $src, 'icon' => $icon] = CONTENT_REPORT_KINDS[$k]; ?>
            <button class="source-tab<?= $firstTab === $src ? ' active' : '' ?>" data-source="<?= $src ?>" data-crep-kind="<?= $k ?>"><i class="bi <?= $icon ?>"></i> <?= _h('a.reports.tab_' . $src) ?> <span id="crep-badge-<?= $k ?>" class="appeals-count-badge d-hidden"></span></button>
            <?php endforeach; ?>
        </div>

        <div id="msgrep-view" class="d-hidden">
            <div class="admin-toolbar-card">
                <div class="toolbar-row">
                    <div class="toolbar-search">
                        <span class="toolbar-search-icon"><i class="bi bi-search"></i></span>
                        <div class="search-input-wrap">
                            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="msgrep-search" placeholder="<?= _h('a.reports.msg_search_ph') ?>" aria-label="<?= _h('a.reports.msg_search_ph') ?>">
                        </div>
                    </div>
                    <select class="form-select form-select-sm bg-dark text-light border-secondary w-auto" id="msgrep-status" aria-label="<?= _h('status.f_status') ?>">
                        <option value="open"><?= _h('status.b_pending') ?></option>
                        <option value="closed"><?= _h('status.b_checked') ?></option>
                        <option value="all"><?= _h('a.reports.f_all') ?></option>
                    </select>
                </div>
            </div>
            <div class="msgrep-note settings-hint"><?= __('js.msgrep.only_two') ?></div>
            <div id="msgrep-said" class="crep-said" aria-live="polite"></div>
            <div id="msgrep-list"></div>
            <div class="trans-pagination" id="msgrep-pagination"></div>
        </div>

        <?php if ($crKinds): ?>
        <div id="crep-view" class="d-hidden">
            <div class="admin-toolbar-card">
                <div class="toolbar-row crep-filters">
                    <div class="toolbar-search">
                        <span class="toolbar-search-icon"><i class="bi bi-search"></i></span>
                        <div class="search-input-wrap">
                            <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="crep-search" maxlength="100" placeholder="<?= _h('a.creport.search_ph') ?>" aria-label="<?= _h('a.creport.search_ph') ?>">
                        </div>
                    </div>
                    <select class="form-select form-select-sm bg-dark text-light border-secondary w-auto" id="crep-status" aria-label="<?= _h('js.reports.col_status') ?>">
                        <option value="open"><?= _h('status.b_pending') ?></option>
                        <option value="closed"><?= _h('status.b_checked') ?></option>
                        <option value="all"><?= _h('a.reports.f_all') ?></option>
                    </select>
                    <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary crep-name-in" id="crep-author" maxlength="64" placeholder="<?= _h('a.creport.author_ph') ?>" aria-label="<?= _h('a.creport.author_ph') ?>">
                    <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary crep-name-in" id="crep-reporter" maxlength="64" placeholder="<?= _h('a.creport.reporter_ph') ?>" aria-label="<?= _h('a.creport.reporter_ph') ?>">
                    <label class="crep-date"><span><?= _h('a.creport.from') ?></span> <input type="date" class="form-control form-control-sm bg-dark text-light border-secondary" id="crep-from"></label>
                    <label class="crep-date"><span><?= _h('a.creport.to') ?></span> <input type="date" class="form-control form-control-sm bg-dark text-light border-secondary" id="crep-to"></label>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="crep-clear"><i class="bi bi-x-lg"></i> <?= _h('a.creport.clear') ?></button>
                </div>
            </div>
            <div class="msgrep-note settings-hint crep-note"><?= _h('a.creport.note') ?></div>
            <div id="crep-said" class="crep-said" aria-live="polite"></div>
            <div id="crep-list"></div>
            <div class="trans-pagination" id="crep-pagination"></div>
        </div>
        <?php endif; ?>

        <div class="admin-toolbar-card<?= $torrentTabs ? '' : ' d-hidden' ?>" data-torrent-part>
            <div class="toolbar-row">
                <div class="toolbar-search">
                    <span class="toolbar-search-icon"><i class="bi bi-search"></i></span>
                    <div class="search-input-wrap">
                        <input type="text" class="form-control form-control-sm bg-dark text-light border-secondary" id="search-input" placeholder="<?= _h('a.reports.search_ph') ?>" aria-label="<?= _h('a.reports.search_ph') ?>">
                        <button type="button" class="search-clear-btn" id="search-clear" title="<?= _h('search.clear') ?>"><i class="bi bi-x-lg"></i></button>
                    </div>
                    <select class="form-select form-select-sm bg-dark text-light border-secondary toolbar-status-filter" id="filter-status" aria-label="<?= _h('status.f_status') ?>">
                        <option value="all"><?= _h('a.reports.f_all') ?></option>
                        <option value="pending"><?= _h('status.b_pending') ?></option>
                        <option value="reviewed"><?= _h('status.b_checked') ?></option>
                        <option value="blocked"><?= _h('status.b_blocked') ?></option>
                    </select>
                </div>
                <div class="toolbar-right">
                    <span id="total-count" class="text-muted"></span>
                    <?php if (panelCan($db, $cfg, 'panel.reports.archive')): ?>
                    <button class="btn btn-sm btn-outline-warning" id="btn-archive-all"><i class="bi bi-archive"></i> <?= _h('a.reports.archive_reviewed') ?></button>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="table-responsive<?= $torrentTabs ? '' : ' d-hidden' ?>" id="reports-table-card" data-torrent-part>
            <table class="table table-dark table-hover dash-table" id="reports-table">
                <colgroup id="reports-colgroup">
                    <col class="dash-c-id"><col class="dash-c-name"><col class="dash-c-flex"><col class="dash-c-flex"><col class="dash-c-flex"><col class="dash-c-flex"><col class="dash-c-hash"><col class="dash-c-ip"><col class="dash-c-status"><col class="dash-c-date"><col class="dash-c-actions">
                </colgroup>
                <thead><tr>
                    <th class="sortable" data-sort="id"><button type="button" class="th-sort"><?= _h('js.reports.col_id') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                    <th class="sortable" data-sort="name"><button type="button" class="th-sort"><?= _h('js.reports.col_name') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                    <th class="sortable" data-sort="email"><button type="button" class="th-sort"><?= _h('js.reports.col_email') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                    <th class="sortable" data-sort="company"><button type="button" class="th-sort"><?= _h('js.reports.col_company') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                    <th class="sortable" data-sort="representative"><button type="button" class="th-sort"><?= _h('js.reports.col_entity') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                    <th class="sortable" data-sort="object"><button type="button" class="th-sort"><?= _h('js.reports.col_object') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                    <th class="sortable" data-sort="hash"><button type="button" class="th-sort"><?= _h('js.reports.col_hash') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                    <th class="sortable" data-sort="ip"><button type="button" class="th-sort"><?= _h('js.reports.col_ip') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                    <th class="sortable col-badge" data-sort="blocked"><button type="button" class="th-sort"><?= _h('js.reports.col_status') ?> <i class="bi bi-arrow-down-up sort-icon" aria-hidden="true"></i></button></th>
                    <th class="sortable" data-sort="date"><button type="button" class="th-sort"><?= _h('js.reports.col_date') ?> <i class="bi bi-arrow-down sort-icon active" aria-hidden="true"></i></button></th>
                    <th class="th-actions"><?= _h('js.reports.col_actions') ?></th>
                </tr></thead>
                <tbody id="reports-body"></tbody>
            </table>
        </div>
        <div class="admin-pagination<?= $torrentTabs ? '' : ' d-hidden' ?>" id="pagination" data-torrent-part></div>
    </div>
    <?php $footerInPanel = true; include __DIR__ . '/../footer.php'; ?>

    <div class="modal fade" id="actionModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-file-earmark-text"></i> <?= _h('a.reports.m_title') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <div id="modal-report-info" class="mb-3"></div>
                    <div class="d-flex flex-wrap gap-2 mb-3 justify-content-center" id="modal-actions">
                        <button <?= panelOnly('admin/change_status') ?>class="btn btn-outline-info btn-sm" id="modal-review" style="display:none"></button>
                        <button <?= panelOnly('admin/block_hash') ?>class="btn btn-outline-danger btn-sm" id="modal-block"><i class="bi bi-slash-circle"></i> <?= _h('a.reports.m_block') ?></button>
                        <button <?= panelOnly('admin/unblock_hash') ?>class="btn btn-outline-info btn-sm" id="modal-unblock" style="display:none"><i class="bi bi-unlock"></i> <?= _h('a.reports.m_unblock') ?></button>
                        <button <?= panelOnly('admin/delete_report') ?>class="btn btn-outline-warning btn-sm" id="modal-archive"><i class="bi bi-archive"></i> <?= _h('a.reports.m_archive') ?></button>
                        <button <?= panelOnly('admin/restore_report') ?>class="btn btn-outline-success btn-sm" id="modal-restore" style="display:none"><i class="bi bi-arrow-counterclockwise"></i> <?= _h('a.reports.m_restore') ?></button>
                        <?php if (adminPageAllowed($db, $cfg, 'settings')): ?>
                        <button <?= panelOnly('admin/forget_person') ?>class="btn btn-outline-danger btn-sm" id="modal-forget" style="display:none"><i class="bi bi-person-x"></i> <?= _h('a.reports.forget') ?></button>
                        <?php endif; ?>
                        <button <?= panelOnly('admin/delete_permanently') ?>class="btn btn-outline-danger btn-sm" id="modal-delete-perm"><i class="bi bi-trash"></i> <?= _h('a.reports.m_delete_perm') ?></button>
                    </div>
                    <?php $rpEdit = panelCan($db, $cfg, 'panel.reports.status') ? '' : ' disabled'; ?>
                    <div class="mb-3 d-hidden" id="modal-choices">
                        <div class="form-check mb-1">
                            <input class="form-check-input" type="checkbox" id="modal-hide-public" data-report-choice="hide_public"<?= $rpEdit ?>>
                            <label class="form-check-label" for="modal-hide-public"><?= _h('a.reports.m_hide_public') ?></label>
                            <small class="settings-hint d-block"><?= _h('a.reports.m_hide_public_hint') ?></small>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="modal-no-mail" data-report-choice="no_mail"<?= $rpEdit ?>>
                            <label class="form-check-label" for="modal-no-mail"><?= _h('a.reports.m_no_mail') ?></label>
                            <small class="settings-hint d-block"><?= _h('a.reports.m_no_mail_hint') ?></small>
                        </div>
                    </div>
                    <div id="modal-blacklist-warning" class="mb-2" style="display:none"></div>
                    <hr class="border-secondary">
                    <div class="text-center" id="modal-email-section">
                        <h3 class="h6"><i class="bi bi-envelope"></i> <?= _h('a.reports.m_email_head') ?></h3>
                        <p class="email-hint"><?= _h('a.reports.m_email_hint') ?></p>
                    </div>
                    <div id="modal-email-rich"></div>
                    <div class="text-center mt-2">
                        <button <?= panelOnly('admin/send_email') ?>class="btn btn-primary btn-sm" id="modal-send-email"><i class="bi bi-send"></i> <?= _h('a.reports.m_send') ?></button>
                    </div>
                    <div id="modal-alert" class="mt-2"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="appealModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-megaphone"></i> <?= _h('a.reports.ap_title') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <div id="appeal-modal-info" class="mb-3"></div>
                    <div id="appeal-modal-actions" class="d-flex flex-wrap gap-2 mb-3 justify-content-center">
                        <button <?= panelOnly('admin/resolve_appeal') ?>class="btn btn-outline-success btn-sm" id="appeal-accept"><i class="bi bi-check-circle"></i> <?= _h('a.reports.ap_accept') ?></button>
                        <button <?= panelOnly('admin/resolve_appeal') ?>class="btn btn-outline-danger btn-sm" id="appeal-reject"><i class="bi bi-x-circle"></i> <?= _h('a.reports.ap_reject') ?></button>
                        <button <?= panelOnly('admin/restore_appeal') ?>class="btn btn-outline-warning btn-sm" id="appeal-restore" style="display:none"><i class="bi bi-arrow-counterclockwise"></i> <?= _h('a.reports.ap_restore') ?></button>
                        <?php if (adminPageAllowed($db, $cfg, 'settings')): ?>
                        <button <?= panelOnly('admin/forget_person') ?>class="btn btn-outline-danger btn-sm" id="appeal-forget" style="display:none"><i class="bi bi-person-x"></i> <?= _h('a.reports.forget') ?></button>
                        <?php endif; ?>
                    </div>
                    <div class="text-center mb-3 d-hidden" id="appeal-put-back-row">
                        <input class="form-check-input me-1" type="checkbox" id="appeal-put-back">
                        <label class="form-check-label" for="appeal-put-back"><span data-put-back="unblock"><?= _h('a.reports.put_back_block') ?></span><span data-put-back="block"><?= _h('a.reports.put_back_unblock') ?></span></label>
                    </div>
                    <hr class="border-secondary" id="appeal-response-hr">
                    <div class="text-center" id="appeal-response-header">
                        <h3 class="h6"><i class="bi bi-reply"></i> <?= _h('a.reports.ap_resp_head') ?></h3>
                    </div>
                    <div id="appeal-response-rich"></div>
                    <div id="appeal-modal-alert" class="mt-2"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="deletePermModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-trash text-danger"></i> <?= _h('a.reports.del_title') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="text-warning mb-3" style="font-size:0.9rem;"><?= __('a.reports.del_warn') ?></p>
                    <p class="text-warning mb-3 d-hidden" style="font-size:0.9rem;" id="del-some"></p>
                    <p class="text-warning mb-3 d-hidden" style="font-size:0.9rem;" id="del-appeals"></p>
                    <form id="delete-perm-form">
                        <div class="form-check mb-3 d-hidden" id="del-unblock-row">
                            <input class="form-check-input" type="checkbox" id="del-unblock">
                            <label class="form-check-label" for="del-unblock"><?= _h('a.reports.del_unblock') ?></label>
                            <small class="settings-hint d-block"><?= _h('a.reports.del_unblock_hint') ?> <span id="del-unblock-why"></span></small>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" style="font-size:0.85rem;color:#bbb;" for="del-password"><?= _h('a.wl.admin_password') ?></label>
                            <input type="text" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
                            <span class="pw-field"><input type="password" autocomplete="current-password" class="form-control bg-dark text-light border-secondary" id="del-password" required><?= passwordEye() ?></span>
                        </div>
                        <div class="mb-3">
                            <label for="del-reason" class="form-label" style="font-size:0.85rem;color:#bbb;"><?= __('a.reports.del_reason') ?></label>
                            <textarea class="form-control bg-dark text-light border-secondary" id="del-reason" rows="3" placeholder="<?= _h('a.reports.del_reason_ph') ?>"></textarea>
                        </div>
                        <div class="form-check mb-3" id="del-no-mail-row">
                            <input class="form-check-input" type="checkbox" id="del-no-mail">
                            <label class="form-check-label" for="del-no-mail"><?= _h('a.reports.m_no_mail') ?></label>
                        </div>
                        <div class="d-flex justify-content-center gap-2 mt-3">
                            <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                            <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-trash"></i> <?= _h('a.reports.del_confirm') ?></button>
                        </div>
                    </form>
                    <div id="del-modal-alert" class="mt-2"></div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($svcName !== ''): ?>
    <div class="modal fade" id="restartTrackerModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-arrow-clockwise text-warning"></i> <?= _h('a.reports.restart_title') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="text-light mb-2" style="font-size:0.9rem;"><?= __('a.reports.restart_body', ['svc' => sanitize($svcName)]) ?></p>
                    <div id="restart-warn-list" class="mb-2"></div>
                    <form id="restart-tracker-form">
                        <div class="mb-3">
                            <label class="form-label" style="font-size:0.85rem;color:#bbb;" for="restart-password"><?= _h('a.wl.admin_password') ?></label>
                            <input type="text" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
                            <span class="pw-field"><input type="password" autocomplete="current-password" class="form-control bg-dark text-light border-secondary" id="restart-password" required><?= passwordEye() ?></span>
                        </div>
                        <div class="d-flex justify-content-center gap-2 mt-3">
                            <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                            <button type="submit" class="btn btn-warning btn-sm text-dark"><i class="bi bi-arrow-clockwise"></i> <?= _h('a.reports.restart_now') ?></button>
                        </div>
                    </form>
                    <div id="restart-modal-alert" class="mt-2"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="reloadTrackerModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content bg-dark">
                <div class="modal-header border-secondary">
                    <h2 class="modal-title h5"><i class="bi bi-arrow-clockwise text-info"></i> <?= _h('a.reports.reload_title') ?></h2>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= _h('common.close') ?>"></button>
                </div>
                <div class="modal-body">
                    <p class="text-light mb-2" style="font-size:0.9rem;"><?= __('a.reports.reload_body', ['svc' => sanitize($svcName)]) ?></p>
                    <div id="reload-warn-list" class="mb-2"></div>
                    <form id="reload-tracker-form">
                        <div class="mb-3">
                            <label class="form-label" style="font-size:0.85rem;color:#bbb;" for="reload-password"><?= _h('a.wl.admin_password') ?></label>
                            <input type="text" value="<?= sanitize($cfg['admin_username'] ?? 'admin') ?>" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
                            <span class="pw-field"><input type="password" autocomplete="current-password" class="form-control bg-dark text-light border-secondary" id="reload-password" required><?= passwordEye() ?></span>
                        </div>
                        <div class="d-flex justify-content-center gap-2 mt-3">
                            <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal"><?= _h('common.cancel') ?></button>
                            <button type="submit" class="btn btn-info btn-sm text-dark"><i class="bi bi-arrow-clockwise"></i> <?= _h('a.reports.reload_now') ?></button>
                        </div>
                    </form>
                    <div id="reload-modal-alert" class="mt-2"></div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="toast-container position-fixed bottom-0 end-0 p-3" id="toast-container"></div>

    <script<?= nonceAttr() ?>>if (window.LangSwap) window.LangSwap.mark();</script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/js/bootstrap.bundle.min.js" integrity="sha384-FKyoEForCGlyvwx9Hj09JcYn3nv7wiPVlz7YYwJrWVcXK/BmnVDxM+D2scQbITxI" crossorigin="anonymous"></script>
    <script src="<?= $baseUrl ?>assets/js/passwords.js<?= assetVer('assets/js/passwords.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-common.js<?= assetVer('assets/js/admin-common.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-richfield.js<?= assetVer('assets/js/admin-richfield.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-reportdesk.js<?= assetVer('assets/js/admin-reportdesk.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-rp-core.js<?= assetVer('assets/js/admin-rp-core.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-rp-reports.js<?= assetVer('assets/js/admin-rp-reports.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-rp-appeals.js<?= assetVer('assets/js/admin-rp-appeals.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-tracker-service.js<?= assetVer('assets/js/admin-tracker-service.js') ?>"></script>
    <?php if ($msgTab || $crKinds): ?>
    <?= userAvatarScriptTag($baseUrl, $cfg) ?>
    <?php endif; ?>
    <?php if ($msgTab): ?>
    <script src="<?= $baseUrl ?>assets/js/admin-messages.js<?= assetVer('assets/js/admin-messages.js') ?>"></script>
    <?php endif; ?>
    <?php if ($crKinds): ?>
    <script src="<?= $baseUrl ?>assets/js/lightbox.js<?= assetVer('assets/js/lightbox.js') ?>"></script>
    <script src="<?= $baseUrl ?>assets/js/admin-contentreports.js<?= assetVer('assets/js/admin-contentreports.js') ?>"></script>
    <?php endif; ?>
</body>
</html>
