<?php
$meUser = currentUser($db);
if ($meUser === null):
?>
<h1><?= _h('account.h1') ?></h1>
<p><?= _h('account.not_signed') ?></p>
<p><a class="btn" href="<?= sanitize(userDoorUrl($baseUrl)) ?>"><?= _h('common.sign_in') ?></a></p>
<?php
    return;
endif;
$accHasEmail = trim((string)($meUser['email'] ?? '')) !== '';
$accVerified = (int)$meUser['email_verified'] === 1;
$accLinkSent = $accHasEmail && !$accVerified && userVerifyPending($db, (int)$meUser['id']);
$accNoPass = (int)($meUser['pass_set'] ?? 1) === 0;
$npUser = $meUser;
$accRestricted = userEmailVerifyRequired($cfg) && !($accHasEmail && $accVerified) && !userIsAdminGroup($db, (int)$meUser['id']);
$accPending = userEmailChangeState($db, $meUser);
$accCooldownDays = userEmailChangeCooldownDays($cfg);
$accFav = favContext($db, $cfg, $meUser);
$accVotes = profileVotesContext($db, $cfg, $meUser);
$accDescs = profileDescsContext($db, $cfg, $meUser);
$accImages = profileImagesContext($db, $cfg, $meUser);
$accLists = listsContext($db, $cfg, $meUser);
$accPeople = peopleContext($db, $cfg, $meUser);
$accIncoming = 0;
if ($accPeople['may_friend']) {
    $st = $db->prepare("SELECT COUNT(*) FROM user_friends f JOIN users u ON u.id = f.user_id WHERE f.friend_id = ? AND f.status = 'pending' AND " . userActiveSql('u'));
    $st->execute([(int)$meUser['id']]);
    $accIncoming = (int)$st->fetchColumn();
}
$mayFileSearch = userCan($db, $cfg, 'index.files');
$accSounds = soundsEnabled($cfg) && userCan($db, $cfg, 'sounds.use');
$accUnread = userUnreadCount($db, (int)$meUser['id']);
$accThen = $accRestricted ? [...array_map(static fn($g) => (int)$g['id'], userGroups($db, (int)$meUser['id'])),
                             (int)$db->query("SELECT id FROM user_groups WHERE slug = 'verified'")->fetchColumn()] : [];
$accWhyNot = static fn(string $perm, string $else): string => array_intersect($accThen, userGroupIdsWithPermission($db, $perm))
    ? __('account.needs_verify', ['url' => $accHasEmail ? '#acc-card-profile' : '#acc-new-email']) : __($else, ['perm' => $perm]);
if ($accRestricted && $accVotes['enabled']) {
    $st = $db->prepare("SELECT 1 FROM hash_votes WHERE voter_type = 'user' AND voter_key = ? LIMIT 1");
    $st->execute([(string)$meUser['id']]);
    if (!$st->fetchColumn()) $accVotes = ['enabled' => false, 'may_publish' => false, 'publish_blocked' => false, 'public_ok' => false] + $accVotes;
}
?>
<div class="account-head">
    <h1><?= __('account.h1_named', ['user' => '<span class="av-who">'
        . userAvatarHtml($meUser, 32, $baseUrl, 'avatar acc-h1-av js-avatar-me', $cfg)
        . sanitize($meUser['username']) . '</span>']) ?></h1>
    <div class="account-head-acts">
        <?php if (profilesEnabled($cfg)): ?>
        <?php if (($cfg['search_share_enabled'] ?? '1') === '1'): ?>
        <button type="button" class="btn btn-secondary js-profile-share" data-user="<?= sanitize((string)$meUser['username']) ?>"
                title="<?= _h('profile.share_title') ?>"><?= _h('search.share') ?></button>
        <?php endif; ?>
        <a class="btn btn-secondary" href="<?= $baseUrl ?>?action=u&amp;name=<?= urlencode((string)$meUser['username']) ?>"><?= _h('account.open_profile') ?></a>
        <?php endif; ?>
        <button type="button" class="btn btn-secondary" id="account-logout"><?= _h('common.sign_out') ?></button>
    </div>
</div>
<input type="hidden" id="account-csrf" value="<?= $csrfToken ?>">
<?php if ($accRestricted): ?>
<div class="alert alert-error show"><?= __('account.restricted', [
    'hint' => __($accLinkSent ? 'account.restricted_has' : ($accHasEmail ? 'account.restricted_unsent' : 'account.restricted_none')),
]) ?></div>
<?php endif; ?>
<?php if ($accPending !== null): ?>
<div class="alert alert-success show" id="acc-pending-box"><?= __('account.pending', [
        'email' => $accPending['pending_email'] === '' ? __('account.pending_removal') : sanitize($accPending['pending_email']),
        'stage' => __($accPending['stage'] === 'old' ? 'account.stage_current' : 'account.stage_new'),
    ]) ?>
    <button type="button" class="btn btn-secondary btn-small" id="acc-cancel-echange"><?= _h('account.cancel_change') ?></button></div>
<?php endif; ?>

<?php
$accPanes = [
    'overview'      => [true, 'account.tab_overview'],
    'notifications' => [true, 'account.notifications', 'acc-unread-badge', (string)$accUnread],
    'favourites'    => [$accFav['may_use'], 'account.tab_favourites'],
    'votes'         => [$accVotes['enabled'], 'account.tab_votes_' . $accVotes['mode']],
    'descriptions'  => [$accDescs['enabled'], 'account.tab_descriptions'],
    'images'        => [$accImages['enabled'], 'account.tab_images'],
    'uploads'       => [$accFav['uploads'], 'account.tab_uploads'],
    'lists'         => [$accLists['may_use'], 'account.tab_lists'],
    'messages'      => [$accPeople['may_message'], 'account.tab_messages', 'pm-unread', (string)$accPeople['unread']],
    'people'        => [$accPeople['may_friend'], 'account.tab_people', 'pe-incoming', $accIncoming ? (string)$accIncoming : ''],
    'members'       => [$accPeople['may_directory'], 'people.dir_h1'],
    'sounds'        => [$accSounds, 'account.tab_sounds'],
];
$accPanes = array_filter($accPanes, static fn(array $one): bool => (bool)$one[0]);
?>
<div class="rt-tabs acc-tabs" id="acc-tabs" role="tablist" aria-label="<?= _h('account.tabs_label') ?>">
    <?php foreach ($accPanes as $accPane => $accTab): $accFirst = $accPane === 'overview'; ?>
    <button type="button" class="rt-tab<?= $accFirst ? ' active' : '' ?>" id="acc-tab-<?= $accPane ?>" data-pane="<?= $accPane ?>" role="tab" aria-selected="<?= $accFirst ? 'true' : 'false' ?>" aria-controls="acc-pane-<?= $accPane ?>"><?= _h($accTab[1]) ?><?php if (isset($accTab[2])): ?>
        <span class="pm-unread-badge" id="<?= $accTab[2] ?>"<?= $accTab[3] > 0 ? '' : ' hidden' ?>><?= $accTab[3] ?></span><?php endif; ?></button>
    <?php endforeach; ?>
</div>

<?php
$accExtra = array_values(array_diff(announceUrls($cfg),
                                    array_filter([(string)($cfg['announce_url'] ?? ''), (string)($cfg['announce_url_https'] ?? '')])));
foreach (['overview', 'favourites', 'votes', 'descriptions', 'images', 'uploads', 'notifications', 'lists', 'messages', 'people', 'members', 'sounds'] as $accPane) {
    if (isset($accPanes[$accPane])) include __DIR__ . "/../partials/account/pane_$accPane.php";
}
include __DIR__ . '/../partials/info_overlay.php';
