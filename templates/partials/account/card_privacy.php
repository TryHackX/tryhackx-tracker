<?php
$accFavHas = $accFav['may_use'] || (int)($meUser['fav_listed'] ?? 0) === 1;
$accMode = '_' . $accVotes['mode'];
$accVotesOpen = $accVotes['may_publish'] || $accVotes['publish_blocked'];
$accSwitches = [
    'fav_public'     => ['fav_public', ($accFav['may_use'] && ($accFav['may_publish'] || $accFav['publish_blocked'])) || ($accFav['public_ok'] && (int)($meUser['fav_public'] ?? 0) === 1), $accFav['publish_blocked'] ? ['favourites.public', 'needs_grant'] : null],
    'fav_listed'     => ['fav_listed', $accFav['who_ok'] && $accFavHas, null],
    'votes_public'   => ['votes_public', $accVotesOpen, $accVotes['publish_blocked'] ? ['rating.public', 'needs_grant'] : null],
    'votes_listed'   => ['votes_listed', $accVotesOpen && whoVotesEnabled($cfg), null],
    'descs_public'   => ['descriptions_public', $accDescs['may_publish'] || $accDescs['publish_blocked'], $accDescs['publish_blocked'] ? ['content.public', 'needs_grant'] : null],
    'images_public'  => ['images_public', $accImages['may_publish'] || $accImages['publish_blocked'], $accImages['publish_blocked'] ? ['images.public', 'needs_grant'] : null],
    'credit_public'  => ['content_credit_public', $accDescs['credit_ok'], null],
    'lists_public'   => ['lists_public', ($accLists['may_use'] && ($accLists['may_publish'] || $accLists['publish_blocked'])) || ($accLists['public_ok'] && (int)($meUser['lists_public'] ?? 0) === 1),
                         $accLists['publish_blocked'] ? ['lists.public', $accLists['may_friends'] ? 'lists_friends_only' : 'needs_grant'] : null],
    'profile_listed' => ['profile_listed', $accPeople['directory'], null],
];
$accSwitches = array_filter($accSwitches, static fn(array $one): bool => (bool)$one[1]);
if ($accSwitches || $accPeople['pm']):
?>
<section class="account-card acc-card acc-privacy-block" id="acc-privacy">
    <h2><?= _h('account.fav_privacy') ?></h2>
    <p class="acc-card-desc"><?= _h('account.card_privacy_desc') ?></p>
    <?php foreach ($accSwitches as $accK => [$accColumn, , $accNeeds]): $accSaid = str_starts_with($accK, 'votes_') ? $accMode : ''; ?>
    <label class="search-check acc-check"><input type="checkbox" id="acc-<?= strtr($accK, '_', '-') ?>"<?= (int)($meUser[$accColumn] ?? ($accK === 'credit_public' ? 1 : 0)) === 1 ? ' checked' : '' ?>><span class="search-check-box" aria-hidden="true"></span>
        <span><?= _h('account.' . $accK . '_label' . $accSaid) ?></span></label>
    <p class="text-muted acc-verify-note"><?= __('account.' . $accK . '_hint' . $accSaid) ?></p>
    <?php if ($accK === 'descs_public' || $accK === 'images_public'): ?>
    <p class="acc-perm-warn acc-name-hidden"<?= $accDescs['name_hidden'] ? '' : ' hidden' ?>><?= __('account.' . $accK . '_name_hidden') ?></p>
    <?php endif; ?>
    <?php if ($accNeeds): ?>
    <p class="acc-perm-warn"><?= $accWhyNot($accNeeds[0], 'account.' . $accNeeds[1]) ?></p>
    <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($accPeople['pm']): ?>
    <div class="acc-pm-who">
        <label class="cl-label" for="acc-pm-who"><?= _h('account.pm_who_label') ?></label>
        <select id="acc-pm-who" class="profile-search acc-pm-select">
            <option value=""<?= ($meUser['pm_who'] ?? null) === null ? ' selected' : '' ?>><?= __('account.pm_who_default', ['what' => _h('account.pm_who_' . $accPeople['who_default'])]) ?></option>
            <option value="all"<?= ($meUser['pm_who'] ?? null) === 'all' ? ' selected' : '' ?>><?= _h('account.pm_who_all') ?></option>
            <option value="friends"<?= ($meUser['pm_who'] ?? null) === 'friends' ? ' selected' : '' ?>><?= _h('account.pm_who_friends') ?></option>
            <option value="nobody"<?= ($meUser['pm_who'] ?? null) === 'nobody' ? ' selected' : '' ?>><?= _h('account.pm_who_nobody') ?></option>
        </select>
        <p class="text-muted acc-verify-note"><?= __('account.pm_who_hint') ?></p>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
