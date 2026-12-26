<?php
$viewer = currentUser($db);
$profile = profileOf($db, $cfg, $viewer, trim(strInput($_GET, 'name')));

if ($viewer === null && profilesEnabled($cfg)):
?>
<h1><?= _h('profile.h1') ?></h1>
<p><?= _h('profile.need_account') ?></p>
<p><a class="btn" href="<?= sanitize(userDoorUrl($baseUrl)) ?>"><?= _h('common.sign_in') ?></a>
<?php if (usersRegistrationEnabled($cfg)): ?> <a class="btn btn-secondary" href="<?= sanitize(userDoorUrl($baseUrl, 'register')) ?>"><?= _h('common.register') ?></a><?php endif; ?></p>
<?php
    return;
endif;
if ($profile === null):
?>
<h1><?= _h('profile.h1') ?></h1>
<p><?= _h('profile.not_found') ?></p>
<p><a class="btn btn-secondary" href="<?= $baseUrl ?>"><?= _h('common.back_home') ?></a></p>
<?php
    return;
endif;

$isSelf = (int)$profile['id'] === (int)$viewer['id'];
$asOthers = $isSelf && strInput($_GET, 'preview') === '1';
$ownView = $isSelf && !$asOthers;
$profileUrl = $baseUrl . '?action=u&name=' . rawurlencode((string)$profile['username']);
$shares = static fn(string $part): bool => profileShares($db, $cfg, $profile, $part, $isSelf ? 0 : (int)$viewer['id']);
$showFav = $ownView ? favPublicEnabled($cfg) : $shares('fav');
$showVotes = $ownView ? profileVotesEnabled($cfg) : $shares('votes');
$showDescs = $ownView ? profileDescsEnabled($cfg) : $shares('descs') && ($isSelf || userIdHasPermission($db, $cfg, (int)$viewer['id'], 'content.view'));
$showImages = $shares('images') || ($ownView && profileImagesContext($db, $cfg, $viewer)['enabled']);
$showUploads = $ownView ? uploadsPossible($cfg) && uploadsPublicEnabled($cfg) : $shares('uploads');
$seen = static function (string $part) use ($db, $cfg, $profile, $ownView, $shares, $baseUrl): string {
    if (!$ownView) return '';
    $how = $shares($part) ? (in_array($part, ['uploads', 'lists'], true) ? 'some' : 'yes')
         : ($part === 'lists' && (int)($profile['lists_public'] ?? 0) === 1 && listsMayShareFriends($db, $cfg, (int)$profile['id']) ? 'friends' : 'no');
    return ' <a class="profile-seen profile-seen-' . $how . '" href="' . $baseUrl . '?action=account#' . ($part === 'uploads' ? 'uploads' : 'acc-privacy') . '" title="' . _h('profile.seen_title') . '">'
         . '<i class="bi bi-' . ($how === 'no' ? 'eye-slash' : ($how === 'friends' ? 'people' : 'eye')) . '" aria-hidden="true"></i> ' . _h('profile.seen_' . $how) . '</a>';
};
$canMagnet = userCan($db, $cfg, 'index.magnet');
$profLists = listsContext($db, $cfg, $viewer);
$profPeople = peopleContext($db, $cfg, $viewer);
$profFav = favContext($db, $cfg, $viewer);
$profExtra = array_values(array_diff(announceUrls($cfg),
                                     array_filter([(string)($cfg['announce_url'] ?? ''), (string)($cfg['announce_url_https'] ?? '')])));
$mayFileSearch = userCan($db, $cfg, 'index.files');
$profState   = $profPeople['may_friend'] && !$isSelf ? friendState($db, (int)$viewer['id'], (int)$profile['id']) : 'none';
$profBlocked = !$isSelf && blockRow($db, (int)$viewer['id'], (int)$profile['id']) !== null;
$showLists = $profLists['enabled'] && ($ownView ? $profLists['may_use'] : $shares('lists'));
$bioHtml = profileBioFor($db, $cfg, $profile);
$bioEdit = $ownView && profileBioMayWrite($db, $cfg, $viewer);
?>
<input type="hidden" id="account-csrf" value="<?= $csrfToken ?>">
<?php if ($asOthers): ?>
<div class="alert alert-warn show" id="profile-preview"><?= _h('profile.preview_note') ?>
    <a class="btn btn-secondary btn-small" href="<?= sanitize($profileUrl) ?>"><?= _h('profile.preview_end') ?></a></div>
<?php endif; ?>

<?php
$profCover = userCoverFor($profile, $baseUrl, $cfg);
$profTopCls = 'profile-top';
if ($profCover !== null) {
    $profTopCls .= ' has-cover cv-overlay-' . userCoverOverlay($cfg) . ($profCover['zoom'] < 1 ? ' cv-zoomout' : '');
    echo userCoverStyleBlock('#profile-top', $profCover, $cfg);
}
?>
<div class="<?= sanitize($profTopCls) ?>" id="profile-top">
<?php if ($profCover !== null): ?>
<div class="cv-paint" aria-hidden="true"><div class="cv-shade"></div></div>
<?php endif; ?>
<div class="profile-head<?= ($bioHtml !== '' || $bioEdit) ? ' has-bio' : '' ?>">
    <?= userAvatarHtml($profile, 64, $baseUrl, 'profile-avatar', $cfg) ?>
    <div class="profile-head-main">
    <div class="profile-head-row">
    <h1 class="profile-name"><?= sanitize($profile['username']) ?></h1>
    <?php if (!empty($profile['created_at'])): ?>
    <span class="profile-since"><?= _h('profile.member_since', ['date' => userDisplayAt($profile['created_at'], currentUser($db), $cfg, 'Y-m-d')]) ?></span>
    <?php endif; ?>
    <?php if ($ownView): ?>
    <span class="profile-you"><?= _h('profile.this_is_you') ?></span>
    <a class="btn btn-secondary btn-small" id="profile-as-others" href="<?= sanitize($profileUrl . '&preview=1') ?>"><?= _h('profile.as_others') ?></a>
    <?php endif; ?>
    <?php if (!$isSelf && ($profPeople['may_message'] || $profPeople['may_friend'])): ?>
    <span class="profile-people" id="profile-people"
          data-user="<?= sanitize($profile['username']) ?>"
          data-state="<?= sanitize($profState) ?>"
          data-blocked="<?= $profBlocked ? '1' : '0' ?>"
          data-pm="<?= $profPeople['may_message'] ? '1' : '0' ?>"
          data-friends="<?= $profPeople['may_friend'] ? '1' : '0' ?>"
          data-block="<?= ($profPeople['may_message'] || $profPeople['may_friend']) ? '1' : '0' ?>"></span>
    <?php endif; ?>
    <?php if (($cfg['search_share_enabled'] ?? '1') === '1'): ?>
    <button type="button" class="btn btn-secondary btn-small profile-share js-profile-share" id="profile-share"
            data-user="<?= sanitize($profile['username']) ?>"
            title="<?= _h('profile.share_title') ?>"><?= _h('search.share') ?></button>
    <?php endif; ?>
    </div>
    <?php if ($bioHtml !== '' || $bioEdit): ?>
    <div class="profile-bio<?= $bioEdit ? ' is-editable' : '' ?>" id="profile-bio"
         <?php if ($bioEdit): ?>data-edit="1" data-max="<?= profileBioMax($cfg) ?>" data-cap="<?= profileBioSourceCap($cfg) ?>" data-pictures="<?= sanitize(implode(' ', [imagesBase($cfg), ...imagesBasesPast($cfg)])) ?>"
         data-source="<?= sanitize(profileBioClean((string)($profile['bio'] ?? ''))) ?>"<?= emojiPickerAttrs(emojiPickerData($db, $cfg, $baseUrl, 'bio')) ?><?php endif; ?>>
        <?php if ($bioEdit): ?>
        <span class="profile-bio-hint" id="profile-bio-hint" hidden><?= _h('profile.bio_edit_title') ?></span>
        <div class="profile-bio-text" id="profile-bio-text" dir="auto" role="button" tabindex="0"
             title="<?= _h('profile.bio_edit_title') ?>" aria-describedby="profile-bio-hint"<?= $bioHtml === '' ? ' hidden' : '' ?>><?= $bioHtml ?></div>
        <button type="button" class="profile-bio-ph" id="profile-bio-ph"<?= $bioHtml !== '' ? ' hidden' : '' ?>><?= _h('profile.bio_placeholder') ?></button>
        <?php else: ?>
        <div class="profile-bio-text" id="profile-bio-text" dir="auto" data-lang-keep><?= $bioHtml ?></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    </div>
</div>
</div>

<?php if (!$showFav && !$showVotes && !$showDescs && !$showUploads && !$showLists && !$showImages): ?>
<p class="text-muted"><?= _h('profile.nothing_shared') ?></p>
<?php endif; ?>

<div id="profile-body"
     data-user="<?= sanitize($profile['username']) ?>"
     data-self="<?= $ownView ? '1' : '0' ?>"
     data-preview="<?= $asOthers ? '1' : '0' ?>"
     data-fav="<?= $showFav ? '1' : '0' ?>"
     data-uploads="<?= $showUploads ? '1' : '0' ?>"
     data-lists="<?= $showLists ? '1' : '0' ?>"
     data-magnet="<?= $canMagnet ? '1' : '0' ?>"
     data-may-publish="<?= $profFav['uploads_pub'] ? '1' : '0' ?>"
     data-share="<?= ($cfg['search_share_enabled'] ?? '1') === '1' ? '1' : '0' ?>"
     data-announce="<?= sanitize($cfg['announce_url'] ?? '') ?>"
     data-announce-https="<?= sanitize($cfg['announce_url_https'] ?? '') ?>"
     data-announce-extra="<?= sanitize(implode(' ', $profExtra)) ?>">
    <?php if ($showFav): ?>
    <section class="profile-section" id="profile-fav">
        <h2><?= _h('profile.favourites') ?><?= $seen('fav') ?></h2>
        <div class="profile-toolbar">
            <input type="text" class="profile-search" id="pf-fav-search" maxlength="120" placeholder="<?= _h('profile.search_ph') ?>" aria-label="<?= _h('profile.search_ph') ?>" autocomplete="off">
            <select id="pf-fav-sort" title="<?= _h('profile.sort') ?>">
                <option value="added:desc"><?= _h('profile.sort_added') ?></option>
                <option value="name:asc"><?= _h('profile.sort_name') ?></option>
                <option value="size:desc"><?= _h('profile.sort_size') ?></option>
                <option value="seeders:desc"><?= _h('profile.sort_seeders') ?></option>
            </select>
            <?php if ($mayFileSearch): ?>
            <label class="search-check" title="<?= _h('search.files_title') ?>"><input type="checkbox" id="pf-fav-files" checked><span class="search-check-box" aria-hidden="true"></span> <?= _h('search.files') ?></label>
            <?php endif; ?>
            <span class="profile-total" id="pf-fav-total"></span>
        </div>
        <div class="profile-list" id="pf-fav-list"></div>
        <div class="trans-pagination" id="pf-fav-pager"></div>
    </section>
    <?php endif; ?>

    <?php if ($showVotes): ?>
    <section class="profile-section" id="profile-votes">
        <h2><span id="profile-votes-heading"><?= _h('profile.votes_' . repMode($cfg)) ?></span><?= $seen('votes') ?></h2>
        <?php $pvUser = (string)$profile['username']; $pvSelf = $ownView; $pvExtra = $profExtra; include __DIR__ . '/../partials/votes_section.php'; ?>
    </section>
    <?php endif; ?>

    <?php if ($showDescs): ?>
    <section class="profile-section" id="profile-descs">
        <h2><span id="profile-descs-heading"><?= _h('profile.descriptions') ?></span><?= $seen('descs') ?></h2>
        <?php $pdUser = (string)$profile['username']; $pdSelf = $ownView; $pdExtra = $profExtra; include __DIR__ . '/../partials/descs_section.php'; ?>
    </section>
    <?php endif; ?>

    <?php if ($showImages): ?>
    <section class="profile-section" id="profile-images">
        <h2><?= _h('profile.images') ?><?= $seen('images') ?></h2>
        <div class="ug-root" data-user="<?= sanitize((string)$profile['username']) ?>" data-own="0"></div>
    </section>
    <?php endif; ?>

    <?php if ($showUploads): ?>
    <section class="profile-section" id="profile-uploads">
        <h2><?= _h('profile.uploads') ?><?= $seen('uploads') ?></h2>
        <div class="profile-toolbar">
            <input type="text" class="profile-search" id="pf-up-search" maxlength="120" placeholder="<?= _h('profile.search_ph') ?>" aria-label="<?= _h('profile.search_ph') ?>" autocomplete="off">
            <?php if ($ownView): ?>
            <select id="pf-up-status" title="<?= _h('profile.status') ?>">
                <option value=""><?= _h('profile.status_any') ?></option>
                <option value="live"><?= _h('profile.status_live') ?></option>
                <option value="waiting"><?= _h('profile.status_waiting') ?></option>
                <option value="refused"><?= _h('profile.status_refused') ?></option>
                <option value="blocked"><?= _h('profile.status_blocked') ?></option>
            </select>
            <?php endif; ?>
            <select id="pf-up-sort" title="<?= _h('profile.sort') ?>">
                <option value="added:desc"><?= _h('profile.sort_added') ?></option>
                <option value="name:asc"><?= _h('profile.sort_name') ?></option>
                <option value="size:desc"><?= _h('profile.sort_size') ?></option>
                <option value="seeders:desc"><?= _h('profile.sort_seeders') ?></option>
            </select>
            <span class="profile-total" id="pf-up-total"></span>
        </div>
        <div class="profile-list" id="pf-up-list"></div>
        <div class="trans-pagination" id="pf-up-pager"></div>
    </section>
    <?php endif; ?>

    <?php if ($showLists): ?>
    <section class="profile-section" id="profile-lists">
        <h2><?= _h('profile.lists') ?><?= $seen('lists') ?></h2>
        <div class="profile-toolbar">
            <input type="text" class="profile-search" id="pl-search" maxlength="80" placeholder="<?= _h('lists.search_ph') ?>" aria-label="<?= _h('lists.search_ph') ?>" autocomplete="off">
            <span class="profile-total" id="pl-total"></span>
        </div>
        <div class="lists-cards" id="pl-cards"></div>
    </section>
    <?php endif; ?>
</div>
<?php if ($showLists && $ownView) include __DIR__ . '/../partials/list_edit.php'; ?>

<?php include __DIR__ . '/../partials/info_overlay.php'; ?>
