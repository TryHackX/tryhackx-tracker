<?php
$searchOn = indexEnabled($cfg) && ($cfg['index_search_enabled'] ?? '1') === '1';
$canView = $searchOn && userCan($db, $cfg, 'index.view');
$canBrowse = $canView && userCan($db, $cfg, 'index.browse');
$canSearch = $canBrowse && userCan($db, $cfg, 'index.search');
$canFiles = $canBrowse && userCan($db, $cfg, 'index.files');
$canMagnet = $canBrowse && userCan($db, $cfg, 'index.magnet');
$canWl = $canBrowse && userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
$canDesc = $canBrowse && userCan($db, $cfg, 'content.view') && ($cfg['wl_allow_description'] ?? '0') === '1';
$canShare = $canBrowse && ($cfg['search_share_enabled'] ?? '1') === '1';
$meUser = currentUser($db);
$favCtx = favContext($db, $cfg, $meUser);
require_once __DIR__ . '/../../includes/savedsearch.php';
$savedCount = $canBrowse && $meUser && savedSearchOn($cfg) ? savedSearchCount($db, (int)$meUser['id']) : null;
$repCol = repEnabled($cfg) && repShowInResults($cfg);
?>
<h1><?= _h('search.h1') ?></h1>

<?php if (!$searchOn): ?>
<p><?= __('search.disabled') ?></p>
<?php elseif (!$canBrowse): ?>
<?php if ($meUser === null): ?>
<p><?= _h('search.need_account') ?></p>
<p><a class="btn" href="<?= sanitize(userDoorUrl($baseUrl)) ?>"><?= _h('common.sign_in') ?></a>
<?php if (usersRegistrationEnabled($cfg)): ?> <a class="btn btn-secondary" href="<?= sanitize(userDoorUrl($baseUrl, 'register')) ?>"><?= _h('common.register') ?></a><?php endif; ?></p>
<?php elseif ($canView): ?>
<?php $needVerify = userEmailVerifyRequired($cfg) && !userIsEmailTrusted($db, (int)$meUser['id']); ?>
<p><?= __($needVerify ? 'search.need_verify' : 'search.no_search', ['url' => sanitize($baseUrl . '?action=account')]) ?></p>
<?php else: ?>
<p><?= __('search.no_access', ['url' => sanitize($baseUrl . '?action=account')]) ?></p>
<?php endif; ?>
<?php if ($canView): ?>
<div class="search-panel search-locked" aria-disabled="true">
    <div class="search-toolbar">
        <div class="search-box">
            <span class="search-box-icon" aria-hidden="true"><i class="bi bi-search" aria-hidden="true"></i></span>
            <input type="text" disabled placeholder="<?= _h('search.placeholder') ?>" aria-label="<?= _h('search.placeholder') ?>">
        </div>
    </div>
</div>
<?php endif; ?>
<?php else: ?>
<p><?= __('search.intro', ['wl' => $canWl ? __('search.intro_wl') : '']) ?></p>
<?php if (!$canSearch): ?>
<p class="text-muted"><?= _h('search.browse_only') ?></p>
<?php endif; ?>
<input type="hidden" id="search-csrf" value="<?= $csrfToken ?>">
<form id="search-form" class="search-panel" novalidate
      data-can-files="<?= $canFiles ? '1' : '0' ?>" data-can-magnet="<?= $canMagnet ? '1' : '0' ?>"
      data-files-mode="<?= sanitize(indexFilesMode($cfg)) ?>" data-wait="<?= indexSearchBudget($cfg) + 15 ?>"
      data-fav="<?= $favCtx['may_use'] ? '1' : '0' ?>"
      data-announce="<?= sanitize($cfg['announce_url'] ?? '') ?>" data-announce-https="<?= sanitize($cfg['announce_url_https'] ?? '') ?>"
      <?php $sExtra = array_values(array_diff(announceUrls($cfg),
                                              array_filter([(string)($cfg['announce_url'] ?? ''), (string)($cfg['announce_url_https'] ?? '')]))); ?>
      data-announce-extra="<?= sanitize(implode(' ', $sExtra)) ?>"
      data-register="<?= whitelistFormOpen($db, $cfg) ? sanitize($baseUrl . '?action=whitelist') : '' ?>">
    <div class="search-toolbar">
        <div class="search-box">
            <button type="submit" class="search-box-icon ic-btn" aria-label="<?= _h('search.go') ?>" data-tip="<?= _h('search.go') ?>"<?= $canSearch ? '' : ' disabled' ?>><i class="bi bi-search" aria-hidden="true"></i></button>
            <input type="text" id="search-input" maxlength="200" enterkeyhint="search" autocapitalize="none" spellcheck="false" placeholder="<?= _h($canFiles ? 'search.placeholder_files' : 'search.placeholder') ?>" aria-label="<?= _h($canFiles ? 'search.placeholder_files' : 'search.placeholder') ?>" autocomplete="off"<?= $canSearch ? '' : ' disabled' ?>>
            <button type="button" class="search-clear ic-btn" id="search-clear" aria-label="<?= _h('search.clear') ?>" data-tip="<?= _h('search.clear') ?>" hidden><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
        <?php if ($canSearch): ?>
        <label class="search-check" title="<?= _h('search.best_title') ?>"><input type="checkbox" id="search-best" checked><span class="search-check-box" aria-hidden="true"></span> <?= _h('search.best') ?></label>
        <?php endif; ?>
        <?php if ($canFiles && $canSearch): ?>
        <label class="search-check" title="<?= _h('search.files_title') ?>"><input type="checkbox" id="search-files"><span class="search-check-box" aria-hidden="true"></span> <?= _h('search.files') ?></label>
        <?php endif; ?>
        <?php if ($canDesc): ?>
        <?php if ($canSearch): ?>
        <label class="search-check" title="<?= _h('search.in_desc_title') ?>"><input type="checkbox" id="search-in-desc"><span class="search-check-box" aria-hidden="true"></span> <?= _h('search.in_desc') ?></label>
        <?php endif; ?>
        <label class="search-check" title="<?= _h('search.desc_only_title') ?>"><input type="checkbox" id="search-desc"><span class="search-check-box" aria-hidden="true"></span> <?= _h('search.desc_only') ?></label>
        <?php endif; ?>
        <?php
        $wlSubmitOpen = trackerMode($cfg) === 'whitelist'
            || scheduleEnabled($cfg);
        if ($canWl && $wlSubmitOpen && userCan($db, $cfg, 'panel.whitelist.content')
            && (($cfg['wl_allow_description'] ?? '0') === '1' || ($cfg['wl_allow_source_url'] ?? '0') === '1')): ?>
        <select id="search-content" title="<?= _h('search.content_title') ?>">
            <option value="any"><?= _h('search.c_any') ?></option>
            <option value="not_rejected"><?= _h('search.c_not_rejected') ?></option>
            <option value="approved"><?= _h('search.c_approved') ?></option>
            <option value="approved_or_none"><?= _h('search.c_approved_or_none') ?></option>
            <option value="pending"><?= _h('search.c_pending') ?></option>
            <option value="none"><?= _h('search.c_none') ?></option>
            <option value="rejected"><?= _h('search.c_rejected') ?></option>
        </select>
        <?php endif; ?>
        <?php $sRep = repEnabled($cfg); ?>
        <select id="search-sortby" title="<?= _h('search.sortby_title') ?>" aria-label="<?= _h('search.sortby_title') ?>">
            <option value=""><?= _h('search.sortby_default') ?></option>
            <option value="year:desc"><?= _h('search.sortby_year_desc') ?></option>
            <option value="year:asc"><?= _h('search.sortby_year_asc') ?></option>
            <?php if ($canDesc): ?>
            <option value="imdb:desc"><?= _h('search.sortby_imdb') ?></option>
            <option value="filmweb:desc"><?= _h('search.sortby_filmweb') ?></option>
            <option value="desc:desc"><?= _h('search.sortby_desc') ?></option>
            <?php endif; ?>
            <?php if ($sRep): ?>
            <option value="rating:desc"><?= _h('search.sortby_rating') ?></option>
            <option value="votes:desc"><?= _h('search.sortby_votes') ?></option>
            <option value="steam:desc"><?= _h('search.sortby_steam') ?></option>
            <?php endif; ?>
        </select>
        <select id="search-perpage" title="<?= _h('search.perpage_title') ?>">
            <?php foreach ([15, 25, 50, 100, 200] as $sPer): ?>
            <option value="<?= $sPer ?>"<?= $sPer === 25 ? ' selected' : '' ?>><?= _h('search.perpage', ['n' => $sPer]) ?></option>
            <?php endforeach; ?>
        </select>
        <span class="search-total text-muted" id="search-total" role="status"></span>
<?php if ($canShare): ?>
        <button type="button" class="search-share share-btn" id="search-share" hidden
                title="<?= _h('search.share_view_title') ?>"><?= _h('search.share') ?></button>
<?php endif; ?>
<?php if ($savedCount !== null): ?>
        <button type="button" class="search-share share-btn" id="search-save" aria-pressed="false" hidden></button>
<?php endif; ?>
        <p class="search-hint text-muted" id="search-hint" role="status" hidden></p>
    </div>
    <?php $sFacts = $canDesc || (factsMode($cfg) === 'desc_name'); ?>
    <?php $sMe = usersEnabled($cfg) ? currentUser($db) : null;
    $sFavs = ($sMe && $sFacts && userCan($db, $cfg, 'tags.favourite')) ? tagsFavChips($db, tagsFavList($db, (int)$sMe['id'])) : []; ?>
    <div class="sf-host" id="search-filters" data-facts="<?= $sFacts ? '1' : '0' ?>" data-desc="<?= $canDesc ? '1' : '0' ?>" data-rep="<?= repEnabled($cfg) ? '1' : '0' ?>" data-wl="<?= $canWl ? '1' : '0' ?>" data-favs="<?= sanitize(json_encode($sFavs)) ?>" data-popular="<?= tagsPopularMax($cfg) ?>" data-kinds="<?= sanitize(json_encode(factsKinds($cfg))) ?>" data-catalog="<?= sanitize(json_encode($sFacts ? factsCatalog($cfg, $db) : [])) ?>"></div>
</form>
<?php if ($savedCount !== null): ?>
<details class="rt-collapse search-saved" id="search-saved"<?= $savedCount ? '' : ' hidden' ?>>
    <summary><i class="bi bi-chevron-right disc-chev" aria-hidden="true"></i><span><?= _h('js.saved.heading', ['n' => $savedCount]) ?></span></summary>
    <div class="rt-body" id="search-saved-list"><?= _h('js.common.loading') ?></div>
</details>
<?php endif; ?>
<div id="search-alert" class="alert"></div>
<div class="transparency-table-wrap">
    <table class="transparency-table search-table" id="search-table" role="table" hidden>
        <colgroup>
            <col class="search-c-name"><col class="search-c-size"><col class="search-c-sl"><?= $repCol ? '<col class="search-c-rep">' : '' ?><col class="search-c-seen"><?= $canMagnet ? '<col class="search-c-actions' . ($favCtx['may_use'] ? ' search-c-actions-fav' : '') . '">' : '' ?>
        </colgroup>
        <thead role="rowgroup"><tr role="row">
            <th role="columnheader" class="search-sortable" data-sort="name"><button type="button" class="th-sort"><?= _h('search.col_name') ?> <i class="bi bi-arrow-down-up search-sort-icon" aria-hidden="true"></i></button></th>
            <th role="columnheader" class="search-sortable" data-sort="size"><button type="button" class="th-sort"><?= _h('search.col_size') ?> <i class="bi bi-arrow-down-up search-sort-icon" aria-hidden="true"></i></button></th>
            <th role="columnheader" class="search-sortable" data-sort="seeders" title="<?= _h('search.col_sl_title') ?>"><button type="button" class="th-sort"><?= _h('search.col_sl') ?> <i class="bi bi-arrow-down-up search-sort-icon" aria-hidden="true"></i></button></th>
            <?php if ($repCol): ?>
            <th role="columnheader" title="<?= _h('search.col_rating_title') ?>"><?= _h('search.col_rating') ?></th>
            <?php endif; ?>
            <th role="columnheader" class="search-sortable" data-sort="last"><button type="button" class="th-sort"><?= _h('search.col_last') ?> <i class="bi bi-arrow-down-up search-sort-icon" aria-hidden="true"></i></button></th><?= $canMagnet ? '<th role="columnheader" class="search-c-none"><span class="pm-sr">' . _h('search.col_actions') . '</span></th>' : '' ?>
        </tr></thead>
        <tbody id="search-body" role="rowgroup"></tbody>
    </table>
</div>
<div class="trans-pagination search-pagination" id="search-pagination"></div>
<p class="text-muted search-note" id="search-note" role="status" hidden></p>
<?php include __DIR__ . '/../partials/info_overlay.php'; ?>

<?php if ($canFiles): ?>
<div class="files-overlay" id="files-overlay" hidden>
    <div class="files-box" role="dialog" aria-modal="true" aria-labelledby="files-title">
        <div class="files-head">
            <h2 id="files-title"><?= _h('search.files_head') ?></h2>
            <button type="button" class="files-close" id="files-close" title="<?= _h('common.close') ?>" aria-label="<?= _h('common.close') ?>"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
        </div>
        <div class="files-body" id="files-body"></div>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>
