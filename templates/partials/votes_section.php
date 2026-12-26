<?php
$pvMode  = repMode($cfg);
$pvStars = $pvMode === 'stars';
$pvFav   = favStarShown($db, $cfg) && ($pvSelf || userCan($db, $cfg, 'index.magnet'));
$pvWho   = $pvSelf ? 'self' : 'other';
$pvOwnLabel = __('votes.col_own_' . $pvMode . '_' . $pvWho);
$pvHead = static fn(string $id, string $col, string $sort, string $label, string $title = '', bool $on = false): string =>
    '<th id="' . $id . '" data-col="' . $col . '" aria-sort="' . ($on ? 'descending' : 'none') . '">'
    . '<button type="button" class="pv-sort" data-sort="' . $sort . '"' . ($title !== '' ? ' title="' . sanitize($title) . '"' : '') . '>'
    . sanitize($label) . '&nbsp;'
    . ($on ? '<i class="bi bi-arrow-down search-sort-icon active" aria-hidden="true"></i>'
           : '<i class="bi bi-arrow-down-up search-sort-icon" aria-hidden="true"></i>')
    . '</button></th>';
?>
<div class="pv-section" id="votes-section"
     data-user="<?= sanitize((string)$pvUser) ?>"
     data-self="<?= $pvSelf ? '1' : '0' ?>"
     data-mode="<?= sanitize($pvMode) ?>"
     data-min="<?= (int)repMinVotes($cfg) ?>"
     data-magnet="<?= userCan($db, $cfg, 'index.magnet') ? '1' : '0' ?>"
     data-announce="<?= sanitize($cfg['announce_url'] ?? '') ?>"
     data-announce-https="<?= sanitize($cfg['announce_url_https'] ?? '') ?>"
     data-announce-extra="<?= sanitize(implode(' ', (array)($pvExtra ?? []))) ?>">
    <div class="profile-toolbar pv-toolbar">
        <input type="text" class="profile-search" id="pv-search" maxlength="<?= (int)PROFILE_VOTES_SEARCH_MAX ?>" placeholder="<?= _h('profile.search_ph') ?>" aria-label="<?= _h('profile.search_ph') ?>" autocomplete="off">
        <?php if (!empty($mayFileSearch)): ?>
        <label class="search-check" title="<?= _h('search.files_title') ?>"><input type="checkbox" id="pv-files" checked><span class="search-check-box" aria-hidden="true"></span> <?= _h('search.files') ?></label>
        <?php endif; ?>
        <span class="profile-total" id="pv-total"></span>
    </div>
    <div class="profile-toolbar pv-filters" id="pv-filters">
        <?php if ($pvStars): ?>
        <span class="pv-range" id="pv-own-range">
            <label class="pv-range-label" for="pv-own-min"><?= sanitize($pvOwnLabel) ?></label>
            <select id="pv-own-min" title="<?= _h('votes.range_from') ?>">
                <?php foreach (profileVotesStarSteps(1) as $pvV => $pvL): ?>
                <option value="<?= (int)$pvV ?>"<?= $pvV === 1 ? ' selected' : '' ?>><?= sanitize($pvL) ?></option>
                <?php endforeach; ?>
            </select>
            <label class="pv-range-to" for="pv-own-max"><?= _h('votes.range_to') ?></label>
            <select id="pv-own-max" title="<?= _h('votes.range_to_title') ?>">
                <?php foreach (profileVotesStarSteps(1) as $pvV => $pvL): ?>
                <option value="<?= (int)$pvV ?>"<?= $pvV === 10 ? ' selected' : '' ?>><?= sanitize($pvL) ?></option>
                <?php endforeach; ?>
            </select>
        </span>
        <span class="pv-range" id="pv-avg-range">
            <label class="pv-range-label" for="pv-avg-min" title="<?= _h('votes.avg_title') ?>"><?= _h('votes.avg') ?></label>
            <select id="pv-avg-min" title="<?= _h('votes.range_from') ?>">
                <?php foreach (profileVotesStarSteps(0) as $pvV => $pvL): ?>
                <option value="<?= (int)$pvV * 50 ?>"<?= $pvV === 0 ? ' selected' : '' ?>><?= sanitize($pvL) ?></option>
                <?php endforeach; ?>
            </select>
            <label class="pv-range-to" for="pv-avg-max"><?= _h('votes.range_to') ?></label>
            <select id="pv-avg-max" title="<?= _h('votes.range_to_title') ?>">
                <?php foreach (profileVotesStarSteps(0) as $pvV => $pvL): ?>
                <option value="<?= (int)$pvV * 50 ?>"<?= $pvV === 10 ? ' selected' : '' ?>><?= sanitize($pvL) ?></option>
                <?php endforeach; ?>
            </select>
        </span>
        <?php else: ?>
        <span class="pv-range" id="pv-vote-range">
            <label class="pv-range-label" for="pv-vote"><?= sanitize($pvOwnLabel) ?></label>
            <select id="pv-vote">
                <option value="all" selected><?= _h('votes.vote_all') ?></option>
                <option value="up"><?= _h('votes.vote_up') ?></option>
                <option value="down"><?= _h('votes.vote_down') ?></option>
            </select>
        </span>
        <span class="pv-range" id="pv-count-range">
            <label class="pv-range-label" for="pv-min-votes" title="<?= _h('votes.min_votes_title') ?>"><?= _h('votes.min_votes') ?></label>
            <input type="number" class="profile-search pv-number" id="pv-min-votes" min="0" max="<?= (int)PROFILE_VOTES_MIN_VOTES_MAX ?>" step="1" value="0" inputmode="numeric" title="<?= _h('votes.min_votes_title') ?>">
        </span>
        <?php endif; ?>
    </div>
    <div class="pf-empty pv-msg" id="pv-msg"><?= _h('common.loading') ?></div>
    <div class="pv-wrap" id="pv-wrap" hidden>
        <table class="transparency-table pv-table pv-mode-<?= sanitize($pvMode) ?>" id="pv-table">
            <colgroup>
                <col class="pv-c-name"><col class="pv-c-size"><col class="pv-c-sl"><col class="pv-c-own"><col class="pv-c-score"><col class="pv-c-votes"><col class="pv-c-date"><col class="pv-c-acts<?= $pvFav ? ' pv-c-acts-fav' : '' ?>">
            </colgroup>
            <thead><tr>
                <?= $pvHead('pv-h-name', 'name', 'name', __('search.col_name')) ?>
                <?= $pvHead('pv-h-size', 'size', 'size', __('search.col_size')) ?>
                <?= $pvHead('pv-h-sl', 'sl', 'seeders', __('search.col_sl'), __('search.col_sl_title')) ?>
                <?= $pvHead('pv-h-own', 'own', 'own', $pvOwnLabel) ?>
                <?= $pvHead('pv-h-score', 'score', 'score', __('votes.col_score_' . $pvMode), __('votes.col_score_' . $pvMode . '_title')) ?>
                <?= $pvHead('pv-h-votes', 'votes', 'votes', __('votes.col_votes'), __('votes.col_votes_title')) ?>
                <?= $pvHead('pv-h-date', 'date', 'date', __('votes.col_date_' . $pvMode), __('votes.col_date_title'), true) ?>
                <th id="pv-h-acts" data-col="acts"><span class="pv-sr"><?= _h('votes.col_actions') ?></span></th>
            </tr></thead>
            <tbody id="pv-body"></tbody>
        </table>
    </div>
    <div class="trans-pagination" id="pv-pager"></div>
</div>
