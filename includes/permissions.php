<?php

function userPermissionList(bool $english = false): array {
    $list = [
        'index.view'     => 'See the search page and its menu item (the torrents need index.browse)',
        'index.browse'   => 'Browse the observed-hash index: the list on the search page, the Info panel and the torrents in favourites, lists and comments',
        'index.search'   => 'Search the index by name or hash on the search page (with index.browse)',
        'index.files'    => 'See file lists in index search results',
        'index.files_all' => 'Load the whole file list in index search results (beyond the first page)',
        'info.resize'    => 'Resize the Info panel (the size is kept in their browser)',
        'index.magnet'   => 'See info hashes / copy magnet links in index search results',
        'whitelist.view' => 'Browse the public whitelist page (whitelisted torrents also show up in search)',
        'whitelist.add'  => 'Register hashes on the whitelist (used when registration is set to "registered users")',
        'whitelist.request' => 'Ask for a torrent from the index to be put on the whitelist, or support such a request',
        'status.hash_check' => 'Ask the status page what this tracker knows about a hash (registered, banned, seen in the swarm, metadata, files)',
        'sounds.use'     => 'Pick a sound for what arrives (notifications, messages) on the Sounds tab of the account page',
        'stats.view'     => 'View the tracker statistics page',
        'stats.timeline' => 'See the statistics timeline chart',
        'home.stats'     => 'See the live stats widget on the home page',
        'rating.vote'     => 'Rate torrents up or down (needs ratings switched on in Settings)',
        'rating.public'   => 'Let their likes/ratings be shown on their public profile',
        'content.submit'  => 'Attach a source link and a description when registering a torrent',
        'content.propose' => 'Propose a rewrite of a description somebody else wrote',
        'content.view'    => 'See published descriptions and source links in the Info panel',
        'content.delete_own' => 'Delete a description they are the author of',
        'content.delete_any' => 'Delete anybody\'s published description from the Info panel',
        'content.public'  => 'Let the descriptions they wrote be listed on their public profile',
        'content.images'  => 'Upload pictures and put them into the descriptions they write',
        'images.public'   => 'Let the pictures they uploaded be shown as a gallery on their public profile',
        'images.upload'   => 'Upload pictures for messages, the shoutbox, their profile and their lists, where Settings allows them there',
        'images.link'     => 'Put a picture that is already public on this tracker (a description\'s poster) into a message, a shout, their profile or a list',
        'favourites.use'         => 'Keep a list of favourite torrents',
        'favourites.public'      => 'Let their favourites list be shown on their public profile',
        'favourites.view_others' => "See other people's profiles and favourite lists",
        'uploads.public'         => 'Let their registered torrents be shown on their public profile',
        'lists.use'    => 'Make lists of torrents and keep them',
        'lists.public' => 'Let their lists be shown on their public profile',
        'pm.send'        => 'Send private messages to other members',
        'pm.report'      => 'Report a message to the moderators',
        'friends.use'    => 'Follow other members, accept friend requests and share lists with friends',
        'directory.view' => 'Browse the member directory',
        'shout.view'     => 'Read the shoutbox',
        'shout.post'     => 'Write in the shoutbox',
        'shout.delete_own' => 'Delete their own shouts',
        'shout.moderate' => 'Delete anyone\'s shouts, and clear the shoutbox',
        'shout.edit_own' => 'Correct their own shouts for a while',
        'shout.edit_any' => 'Edit anyone\'s shout',
        'shout.upload_emote' => 'Upload emotes and stickers for the shoutbox',
        'shout.emote_auto' => 'Add emotes that are visible at once, without a moderator',
        'profile.avatar' => 'Set their own picture',
        'profile.cover'  => 'Set their own profile cover (drawn only while the account holds this)',
        'profile.bio'    => 'Write a description on their profile (shown only while the account holds this)',
        'comment.view'       => 'Read the comments under a torrent',
        'comment.post'       => 'Write comments under a torrent (a guest group holding this comments as "Guest", with a CAPTCHA every time)',
        'comment.reply'      => 'Reply to a comment (as deep as the thread may go — comments_reply_depth)',
        'comment.images'     => 'Put pictures into their comments, and upload them where Settings allows it',
        'comment.edit_own'   => 'Correct their own comments for a while (comment_edit_minutes)',
        'comment.delete_own' => 'Delete their own comments for a while (comment_delete_own_minutes)',
        'comment.moderate'   => 'Delete or edit anybody\'s comment with a reason, and release a guest\'s held comment',
        'content.report'     => 'Report a comment, a description or a shout to the moderators',
        'tags.add'           => 'Add tags to a torrent, and take back the ones they added',
        'tags.create'        => 'Create a new tag (a moderator approves it unless Settings says otherwise)',
        'tags.moderate'      => 'Remove anybody\'s tag or a wrong automatic one, and approve or reject new tags',
        'tags.favourite'     => 'Keep favourite tags (My tags) for quick filters',
        'tags.categorize'    => 'Suggest a category for a tag, or a new category',

        'panel.access'           => 'PANEL — open the admin panel at all (every other panel permission needs this)',
        'panel.reports.view'     => 'PANEL — see the Reports page and the appeals list',
        'panel.reports.status'   => 'PANEL — change a report\'s status, its notes and the names of its company and representative',
        'panel.reports.block'    => 'PANEL — block and unblock reported hashes',
        'panel.reports.email'    => 'PANEL — email a reporter and send review notifications',
        'panel.reports.archive'  => 'PANEL — archive, restore and delete reports',
        'panel.messages.view'   => 'PANEL — see reported private messages (only the reported line and the one before it)',
        'panel.messages.handle' => 'PANEL — close a message report, delete the message, warn, silence or ban its author',
        'panel.reports.comments.view'       => 'PANEL — see reported comments',
        'panel.reports.comments.handle'     => 'PANEL — act on reported comments (close, remove, warn, silence, ban the author)',
        'panel.reports.descriptions.view'   => 'PANEL — see reported torrent descriptions',
        'panel.reports.descriptions.handle' => 'PANEL — act on reported descriptions (close, remove, warn, silence, ban the author)',
        'panel.reports.shouts.view'         => 'PANEL — see reported shouts',
        'panel.reports.shouts.handle'       => 'PANEL — act on reported shouts (close, remove, warn, silence, ban the author)',
        'panel.reports.images.view'         => 'PANEL — see reported pictures',
        'panel.reports.images.handle'       => 'PANEL — act on reported pictures (close, remove and block the picture, warn, silence, ban the uploader)',
        'panel.reports.torrents.view'       => 'PANEL — see torrents reported from Info',
        'panel.reports.torrents.handle'     => 'PANEL — act on torrents reported from Info (close, ban the hash, warn the one who registered it)',
        'panel.appeals.resolve'  => 'PANEL — resolve and restore appeals',
        'panel.whitelist.view'   => 'PANEL — see the Whitelist and Index pages',
        'panel.whitelist.add'    => 'PANEL — register hashes, add them from the Index and decide members\' requests',
        'panel.whitelist.delete' => 'PANEL — delete whitelist and Index entries',
        'panel.whitelist.ban'    => 'PANEL — ban and unban hashes',
        'panel.whitelist.meta'   => 'PANEL — queue metadata fetches and refresh seeders',
        'panel.whitelist.content'=> 'PANEL — approve or reject descriptions, rewrites and partners\' submissions',
        'panel.users.view'       => 'PANEL — see the Users page',
        'panel.users.edit'       => 'PANEL — change a member\'s status and email verification, create accounts, remove a picture, a cover or a profile description; shows full email and IP addresses',
        'panel.users.notify'     => 'PANEL — send a member a notification, with a copy by email too',
        'panel.users.groups'     => 'PANEL — grant and revoke groups (never the admin group)',
        'panel.moderation.view'   => 'PANEL — see the Moderation page: restricted members, the warnings log, the automatic penalties',
        'panel.moderation.handle' => 'PANEL — lift a silence or a ban, revoke a warning, warn, silence or ban a member by hand',
        'panel.moderation.rules'  => 'PANEL — edit the automatic penalties (the ladder of warnings → silence or ban) and switch them on',
        'panel.moderation.clean'  => 'PANEL — take down everything a member has written in the last days in one go, and undo it (never what the staff wrote)',
        'panel.images.view'       => 'PANEL — see the Images page: every picture, who added it and where it is used',
        'panel.images.manage'     => 'PANEL — delete any picture, and retry or drop the copies waiting in the queue',
        'panel.tags.view'         => 'PANEL — see the Tags page and approve or reject new tags',
        'panel.tags.manage'       => 'PANEL — rename, recolour, hide, merge and delete tags',
        'panel.backups.view'     => 'PANEL — see the Backups page and the backup list (running, restoring and deleting stay with the owner)',
        'panel.traffic.view'     => 'PANEL — see the Traffic page (read-only; the controls stay with the owner)',
        'panel.audit.view'       => 'PANEL — read the audit log (who did what in the panel)',
        'panel.state.view'       => 'PANEL — see whether every part of the service works',
    ];
    if ($english) return $list;
    foreach ($list as $id => $en) {
        $key = 'perm.' . $id;
        $said = __($key);
        if ($said !== $key) $list[$id] = $said;
    }
    return $list;
}

function userGroupPresets(): array {
    return [
        'moderator' => [
            'label' => 'Moderator',
            'about' => 'Works the reports and the whitelist, warns, silences and bans members, removes pictures, removes and corrects other people\'s words. No settings, no backups, no log, no message queue.',
            'perms' => ['panel.access', 'panel.reports.view', 'panel.reports.status', 'panel.reports.block',
                        'panel.reports.email', 'panel.reports.archive', 'panel.appeals.resolve',
                        'panel.whitelist.view', 'panel.whitelist.add',
                        'panel.whitelist.ban', 'panel.whitelist.meta', 'panel.whitelist.content',
                        'panel.users.view', 'panel.users.notify',
                        'index.view', 'index.browse', 'index.search', 'index.files', 'index.magnet',
                        'whitelist.view', 'whitelist.add', 'whitelist.request', 'stats.view', 'stats.timeline', 'home.stats',
                        'rating.vote', 'content.submit', 'content.propose',
                        'content.view',
                        'content.delete_any',
                        'shout.view', 'shout.post', 'shout.delete_own', 'shout.moderate', 'shout.edit_any',
                        'comment.view', 'comment.post', 'comment.moderate', 'comment.reply',
                        'panel.reports.comments.view', 'panel.reports.comments.handle',
                        'panel.reports.descriptions.view', 'panel.reports.descriptions.handle',
                        'panel.reports.shouts.view', 'panel.reports.shouts.handle',
                        'panel.reports.images.view', 'panel.reports.images.handle',
                        'panel.reports.torrents.view', 'panel.reports.torrents.handle',
                        'panel.moderation.view', 'panel.moderation.handle',
                        'panel.images.view', 'panel.images.manage',
                        'tags.add', 'tags.create', 'tags.moderate', 'panel.tags.view', 'tags.favourite', 'tags.categorize', 'images.upload', 'images.link'],
        ],
        'reviewer' => [
            'label' => 'Content reviewer',
            'about' => 'Approves or rejects descriptions, rewrites and partners\' submissions; sees the whitelist, changes nothing else.',
            'perms' => ['panel.access', 'panel.whitelist.view', 'panel.whitelist.content'],
        ],
        'curator' => [
            'label' => 'Whitelist curator',
            'about' => 'Registers, bans and refreshes hashes. Never touches reports or users.',
            'perms' => ['panel.access', 'panel.whitelist.view', 'panel.whitelist.add', 'panel.whitelist.delete',
                        'panel.whitelist.ban', 'panel.whitelist.meta'],
        ],
        'auditor' => [
            'label' => 'Read-only auditor',
            'about' => 'Sees the reports, the whitelist, the members, the moderation, the backups, the traffic, the state of the service and the log, and can change nothing.',
            'perms' => ['panel.access', 'panel.reports.view', 'panel.whitelist.view', 'panel.users.view',
                        'panel.moderation.view', 'panel.backups.view', 'panel.traffic.view', 'panel.state.view', 'panel.audit.view'],
        ],
        'guest' => [
            'label' => 'Guest (anonymous visitors)',
            'about' => 'Reads the public statistics. The whitelist page, the search, the descriptions, the comments and anything that writes are the operator\'s to open.',
            'perms' => ['stats.view', 'stats.timeline', 'home.stats'],
        ],
        'member' => [
            'label' => 'Registered member',
            'about' => 'Every signed-in account, e-mail confirmed or not: the search page to look at. The features come with Member verified.',
            'perms' => ['stats.view', 'stats.timeline', 'home.stats', 'index.view'],
        ],
        'verified' => [
            'label' => 'Member verified',
            'about' => 'Accounts with a confirmed e-mail address: the public-site features, no panel at all.',
            'perms' => ['index.view', 'index.browse', 'index.search', 'index.files', 'index.files_all', 'index.magnet', 'info.resize', 'whitelist.view', 'whitelist.add', 'whitelist.request',
                        'stats.view', 'stats.timeline', 'home.stats', 'rating.vote', 'content.submit', 'content.propose', 'content.view',
                        'favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public',
                        'lists.use', 'lists.public',
                        'pm.send', 'pm.report', 'friends.use', 'directory.view', 'status.hash_check', 'sounds.use',
                        'shout.view', 'shout.post', 'shout.delete_own', 'shout.edit_own', 'profile.avatar', 'profile.bio',
                        'rating.public', 'content.delete_own', 'content.public', 'content.images', 'images.public',
                        'comment.view', 'comment.post', 'comment.edit_own', 'comment.delete_own', 'comment.reply',
                        'comment.images',
                        'content.report', 'tags.add', 'tags.create', 'tags.favourite', 'tags.categorize', 'images.upload', 'images.link'],
        ],
        'premium' => [
            'label' => 'Premium',
            'about' => 'The paid extras on top of an ordinary membership: a profile cover and emotes of their own.',
            'perms' => ['profile.cover', 'shout.upload_emote'],
        ],
    ];
}

function userConsentPermissions(): array {
    return ['content.public', 'favourites.public', 'lists.public', 'rating.public', 'uploads.public', 'images.public'];
}

function userIsConsentPermission(string $perm): bool { return in_array($perm, userConsentPermissions(), true); }

function userCapabilityPermissions(): array {
    return array_values(array_filter(array_keys(userPermissionList()), fn($p) => !userIsConsentPermission($p)));
}

function userPermissionsOrdered(array $ids): array {
    $want = array_flip(array_map('strval', $ids));
    return array_values(array_filter(array_keys(userPermissionList()), fn($k) => isset($want[$k])));
}

const USER_RECOMMENDED_SLUGS = ['guest', 'member', 'verified', 'premium', 'moderator', 'admin'];

function userGroupRecommended(string $slug): ?array {
    if (!in_array($slug, USER_RECOMMENDED_SLUGS, true)) return null;
    if ($slug === 'admin') return array_keys(userPermissionList());
    $p = userGroupPresets()[$slug]['perms'] ?? null;
    return is_array($p) ? userPermissionsOrdered($p) : null;
}

function userGroupRecommendedLabel(string $slug): array {
    if ($slug === 'admin') {
        return ['label' => 'Every registered permission',
                'about' => 'Every capability, which the Admin group holds by its blanket anyway, and the consent a person has to give.'];
    }
    $p = userGroupPresets()[$slug] ?? [];
    return ['label' => (string)($p['label'] ?? $slug), 'about' => (string)($p['about'] ?? '')];
}

function userGroupRecommendedPlan(array $group, bool $consent = false): ?array {
    $slug = (string)($group['slug'] ?? '');
    $rec = userGroupRecommended($slug);
    if ($rec === null) return null;
    $held = userPermissionsOrdered(array_keys(userGroupPermissions($group['permissions'] ?? null)));
    $isAdmin = $slug === 'admin';
    $missing = array_values(array_diff($rec, $held));
    $consentAdd = $isAdmin ? array_values(array_filter($missing, 'userIsConsentPermission')) : [];
    $add = ($isAdmin && !$consent) ? array_values(array_diff($missing, $consentAdd)) : $missing;
    $remove = array_values(array_diff($held, $rec));
    if ($isAdmin) $remove = array_values(array_filter($remove, 'userIsConsentPermission'));
    return ['slug' => $slug, 'recommended' => $rec, 'held' => $held, 'add' => $add, 'remove' => $remove,
            'consent_add' => $consentAdd, 'consent' => $isAdmin && $consent];
}

function userGroupApplyRecommended(PDO $db, int $groupId, string $mode, bool $consent = false, ?array $expect = null): array {
    if (!in_array($mode, ['add', 'reset'], true)) return ['error' => 'bad_mode'];
    $st = $db->prepare("SELECT * FROM user_groups WHERE id = ?");
    $st->execute([$groupId]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) return ['error' => 'not_found'];
    $plan = userGroupRecommendedPlan($g, $consent);
    if ($plan === null) return ['error' => 'no_recommended'];
    $add = $plan['add'];
    $remove = $mode === 'reset' ? $plan['remove'] : [];
    if ($expect !== null) {
        $norm = function ($ids): array {
            $ids = array_values(array_unique(array_filter(is_array($ids) ? $ids : [], 'is_string')));
            sort($ids);
            return $ids;
        };
        $sameAdd = $norm($expect['add'] ?? []) === $norm($add);
        $sameRemove = $mode !== 'reset' || $norm($expect['remove'] ?? []) === $norm($remove);
        if (!$sameAdd || !$sameRemove) return ['error' => 'changed', 'plan' => $plan];
    }
    if (!$add && !$remove) return ['changed' => false, 'added' => [], 'removed' => [], 'plan' => $plan, 'group' => $g];
    if ((string)$g['slug'] === 'admin') {
        foreach ($remove as $p) if (!userIsConsentPermission($p)) return ['error' => 'admin_capability', 'plan' => $plan];
    }
    $cur = json_decode((string)$g['permissions'], true);
    if (!is_array($cur)) $cur = [];
    foreach ($add as $p) $cur[$p] = true;
    foreach ($remove as $p) unset($cur[$p]);
    $json = $cur ? json_encode($cur, JSON_UNESCAPED_SLASHES) : '{}';
    $up = $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ? AND permissions <=> ?");
    $up->execute([$json, $groupId, $g['permissions']]);
    if ($up->rowCount() !== 1) {
        $st->execute([$groupId]);
        $now = $st->fetch(PDO::FETCH_ASSOC);
        return ['error' => 'changed', 'plan' => $now ? userGroupRecommendedPlan($now, $consent) : null];
    }
    userPermissionsForget();
    $g['permissions'] = $json;
    return ['changed' => true, 'added' => $add, 'removed' => $remove, 'plan' => userGroupRecommendedPlan($g, $consent), 'group' => $g];
}

function userGroupRecommendedAudit(array $group, string $mode, bool $consent, array $added, array $removed): array {
    $slug = (string)($group['slug'] ?? '');
    return [
        'action'      => 'group.recommend',
        'target_type' => 'group',
        'target_id'   => $slug,
        'say'         => 'group.recommend.' . ($mode === 'reset' ? 'reset' : 'fill'),
        'with'        => ['group' => $slug, 'added' => count($added), 'removed' => count($removed)],
        'detail'      => ['group' => $slug, 'id' => (int)($group['id'] ?? 0), 'mode' => $mode, 'consent' => $consent,
                          'added' => array_values($added), 'removed' => array_values($removed)],
    ];
}

function userIsPanelPermission(string $perm): bool { return str_starts_with($perm, 'panel.'); }

function userGroupOpensPanel(array $group): bool {
    if ((string)($group['slug'] ?? '') === 'admin') return true;
    foreach (array_keys(userGroupPermissions($group['permissions'] ?? null)) as $p) if (userIsPanelPermission($p)) return true;
    return false;
}

function userGroupNotForKeys(array $cfg, array $group): string {
    if (userGroupOpensPanel($group)) return 'A group that carries panel access can only be changed by the site owner.';
    if (!empty($group['is_default']) || in_array($group['slug'], ['guest', 'member', 'verified', usersDefaultGroupSlug($cfg)], true)) {
        return 'Every account has this group from the start: a key can neither grant nor take it.';
    }
    return '';
}

function userGroupRev(array $group): string {
    $perms = userPermissionsOrdered(array_keys(userGroupPermissions($group['permissions'] ?? null)));
    return substr(hash('sha256', json_encode([(string)$group['slug'], (string)$group['name'], (string)$group['description'], (string)$group['color'],
                                              (int)$group['priority'], (int)$group['is_default'], $perms])), 0, 16);
}

function userLegacyDefault(string $perm): bool {
    if (userIsPanelPermission($perm)) return false;
    if ($perm === 'rating.public') return false;
    if (in_array($perm, ['content.public', 'content.delete_own', 'content.delete_any', 'content.report', 'content.images', 'images.public', 'images.upload', 'images.link'], true)) return false;
    if (str_starts_with($perm, 'rating.') || str_starts_with($perm, 'content.')) return true;
    if (str_starts_with($perm, 'favourites.') || str_starts_with($perm, 'uploads.')
        || str_starts_with($perm, 'sounds.') || str_starts_with($perm, 'status.')
        || str_starts_with($perm, 'shout.') || str_starts_with($perm, 'profile.')
        || str_starts_with($perm, 'comment.') || str_starts_with($perm, 'tags.')) return false;
    return !str_starts_with($perm, 'index.');
}

function userGroupBySlug(PDO $db, string $slug): ?array {
    $st = $db->prepare("SELECT * FROM user_groups WHERE slug = ?");
    $st->execute([trim($slug)]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    return $g ?: null;
}

function userGroupPermissions(?string $json): array {
    $p = json_decode((string)$json, true);
    if (!is_array($p)) return [];
    $out = [];
    $known = userPermissionList();
    foreach ($p as $k => $v) { if (isset($known[$k]) && $v) $out[$k] = true; }
    return $out;
}

function userGroups(PDO $db, int $userId): array {
    $memo = &userGroupsMemoRef();
    if (isset($memo[$userId])) return $memo[$userId];
    $st = $db->prepare(
        "SELECT g.id, g.slug, g.name, g.description, g.color, g.priority, g.is_default, g.is_system, g.permissions,
                m.granted_at, m.expires_at, m.granted_by, m.note
         FROM user_group_members m JOIN user_groups g ON g.id = m.group_id
         WHERE m.user_id = ? AND m.granted_at <= NOW() AND (m.expires_at IS NULL OR m.expires_at >= NOW())");
    $st->execute([$userId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    usort($rows, static fn(array $a, array $b): int => ((int)$b['priority'] <=> (int)$a['priority'])
        ?: strcmp(mb_strtolower((string)$a['name'], 'UTF-8'), mb_strtolower((string)$b['name'], 'UTF-8')));
    return $memo[$userId] = $rows;
}

function &userGroupsMemoRef(): array {
    static $memo = [];
    return $memo;
}

function userGroupsAll(PDO $db, int $userId): array {
    $st = $db->prepare(
        "SELECT g.slug, g.name, g.color, m.id AS member_id, m.group_id, m.granted_at, m.expires_at, m.granted_by, m.note,
                (m.granted_at <= NOW() AND (m.expires_at IS NULL OR m.expires_at >= NOW())) AS active
         FROM user_group_members m JOIN user_groups g ON g.id = m.group_id
         WHERE m.user_id = ? ORDER BY g.priority DESC, g.name");
    $st->execute([$userId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) { $r['member_id'] = (int)$r['member_id']; $r['group_id'] = (int)$r['group_id']; $r['active'] = (bool)$r['active']; }
    return $rows;
}

const USER_GROUPS_SEEDED = [
    'guest'     => ['Guest', 'Permissions of anonymous (not signed-in) visitors.'],
    'member'    => ['Member', 'Default group for newly registered users.'],
    'verified'  => ['Member verified', 'Members whose e-mail address is confirmed (every account while the e-mail check is off): added when they open the link from the mail, or by hand.'],
    'premium'   => ['Premium', 'Granted by hand or bought: a profile cover and emotes of their own, on top of an ordinary membership. Uploads still wait for a moderator.'],
    'moderator' => ['Moderator', 'Works the queues: reports, appeals, the whitelist and submitted descriptions. Settings, backups, the machine controls and anything needing the owner password stay out of reach.'],
    'admin'     => ['Admin', 'Site administrators — members pass every permission check.'],
];

function userGroupSaid(array $group, ?string $lang = null): array {
    $slug = (string)($group['slug'] ?? '');
    foreach (['name', 'description'] as $i => $field) {
        if (!isset($group[$field]) || $group[$field] !== (USER_GROUPS_SEEDED[$slug][$i] ?? null)) continue;
        $key = 'groups.' . $field . '_' . $slug;
        $group[$field] = $lang === null ? __($key) : langFor($lang, $key);
    }
    return $group;
}

function userGroupsForPartner(PDO $db, int $userId): array {
    return array_map(static fn(array $g): array => [
        'slug' => (string)$g['slug'], 'name' => (string)$g['name'],
        'granted_at' => $g['granted_at'], 'expires_at' => $g['expires_at'], 'active' => (bool)$g['active'],
    ], userGroupsAll($db, $userId));
}

function &userPermCacheRef(): array {
    static $cache = [];
    return $cache;
}

function &userKnownRef(): array {
    static $known = [];
    return $known;
}

function userPermissionsForget(int $userId = 0): void {
    $cache = &userPermCacheRef();
    $groups = &userGroupsMemoRef();
    $known = &userKnownRef();
    $known = [];
    if ($userId <= 0) { $cache = []; $groups = []; return; }
    unset($groups[$userId]);
    foreach (array_keys($cache) as $k) {
        if ((string)$k === (string)$userId || str_starts_with((string)$k, $userId . '|')) unset($cache[$k]);
    }
}

function userEffectivePermissions(PDO $db, ?int $userId, ?array $cfg = null): array {
    $cache = &userPermCacheRef();
    $gate = $cfg !== null && userEmailVerifyRequired($cfg);
    $trusted = ($gate && $userId) ? userIsEmailTrusted($db, $userId) : true;
    $key = (string)($userId ?? 0) . ($gate ? ($trusted ? '|vt' : '|vu') : '');
    if (isset($cache[$key])) return $cache[$key];
    $groupPerms = function (string $slug) use ($db): array {
        $g = userGroupBySlug($db, $slug);
        return $g ? userGroupPermissions($g['permissions']) : [];
    };
    $perms = [];
    if ($userId) {
        $groups = userGroups($db, $userId);
        $isAdmin = false;
        foreach ($groups as $g) if ($g['slug'] === 'admin') { $isAdmin = true; break; }
        if ($isAdmin) {
            $perms = array_fill_keys(array_keys(userPermissionList()), true);
        } elseif ($gate && !$trusted) {
            $base = usersDefaultGroupSlug($cfg);
            $hasBase = false;
            foreach ($groups as $g) {
                if ($g['slug'] !== $base && (int)$g['is_default'] !== 1) continue;
                $hasBase = true;
                $perms += userGroupPermissions($g['permissions']);
            }
            if (!$hasBase) $perms = $groupPerms('guest');
        } else {
            foreach ($groups as $g) $perms += userGroupPermissions($g['permissions']);
        }
    } else {
        $perms = $groupPerms('guest');
    }
    return $cache[$key] = $perms;
}

function userIsEmailTrusted(PDO $db, int $userId): bool {
    $known = &userKnownRef();
    if (isset($known['trusted'][$userId])) return $known['trusted'][$userId];
    $st = $db->prepare("SELECT 1 FROM users WHERE id = ? AND email_verified = 1 AND TRIM(COALESCE(email, '')) <> ''");
    $st->execute([$userId]);
    return $known['trusted'][$userId] = (bool)$st->fetchColumn();
}

function userEmailCheckOff(array $cfg): bool {
    return ($cfg['users_require_email_verify'] ?? '1') !== '1';
}

const USER_VERIFIED_FOR_GOOD = " ON DUPLICATE KEY UPDATE granted_at = LEAST(granted_at, NOW()), expires_at = NULL, warned_at = NULL, granted_by = 'system', note = VALUES(note)";

function userSyncVerifiedGroup(PDO $db, int $userId, ?array $cfg = null): void {
    userPermissionsForget($userId);
    $g = userGroupBySlug($db, 'verified');
    if (!$g) return;
    $cfg ??= getSettings($db);
    $trusted = userIsEmailTrusted($db, $userId);
    if ($trusted || userEmailCheckOff($cfg)) {
        $db->prepare("INSERT INTO user_group_members (user_id, group_id, granted_by, note) VALUES (?, ?, 'system', ?)" . USER_VERIFIED_FOR_GOOD)
           ->execute([$userId, (int)$g['id'], $trusted ? 'e-mail confirmed' : 'e-mail check off']);
    } else {
        $db->prepare("DELETE FROM user_group_members WHERE user_id = ? AND group_id = ? AND granted_by = 'system'")
           ->execute([$userId, (int)$g['id']]);
    }
}

function userSyncVerifiedGroupAll(PDO $db, array $cfg): void {
    $g = userGroupBySlug($db, 'verified');
    if (!$g) return;
    $gid = (int)$g['id'];
    if (!userEmailCheckOff($cfg)) {
        $db->prepare("DELETE m FROM user_group_members m JOIN users u ON u.id = m.user_id
                      WHERE m.group_id = ? AND m.granted_by = 'system' AND NOT (TRIM(COALESCE(u.email, '')) <> '' AND u.email_verified = 1)")
           ->execute([$gid]);
    }
    $db->prepare("INSERT INTO user_group_members (user_id, group_id, granted_by, note)
                  SELECT u.id, ?, 'system', 'e-mail confirmed' FROM users u WHERE TRIM(COALESCE(u.email, '')) <> '' AND u.email_verified = 1" . USER_VERIFIED_FOR_GOOD)
       ->execute([$gid]);
    if (userEmailCheckOff($cfg)) {
        $db->prepare("INSERT INTO user_group_members (user_id, group_id, granted_by, note)
                      SELECT u.id, ?, 'system', 'e-mail check off' FROM users u" . USER_VERIFIED_FOR_GOOD)->execute([$gid]);
    }
    userPermissionsForget();
}

function userIsAdminGroup(PDO $db, int $userId): bool {
    foreach (userGroups($db, $userId) as $g) if ($g['slug'] === 'admin') return true;
    return false;
}

function userIsRootAdmin(array $user, array $cfg): bool {
    $owner = (int)($cfg['owner_user_id'] ?? 0);
    return $owner > 0 && (int)($user['id'] ?? 0) === $owner;
}

function userCan(PDO $db, array $cfg, string $perm): bool {
    if (isLoggedIn()) {
        $via = (int)($_SESSION['admin_via_user'] ?? 0);
        if ($via <= 0) return true;
        if (userIsAdminGroup($db, $via)) return true;
        return userIdHasPermission($db, $cfg, $via, $perm);
    }
    if (!usersEnabled($cfg)) return userLegacyDefault($perm);
    $u = currentUser($db);
    $perms = userEffectivePermissions($db, $u ? (int)$u['id'] : null, $cfg);
    return !empty($perms[$perm]);
}

function userIdHasPermission(PDO $db, array $cfg, int $userId, string $perm): bool {
    if (!usersEnabled($cfg)) return userLegacyDefault($perm);
    if ($userId <= 0) return false;
    $perms = userEffectivePermissions($db, $userId, $cfg);
    return !empty($perms[$perm]);
}

function userHasPanelAccess(PDO $db, int $userId): bool {
    $cfg = $GLOBALS['cfg'] ?? null;
    $p = userEffectivePermissions($db, $userId, is_array($cfg) ? $cfg : null);
    return !empty($p['panel.access']);
}

function panelCan(PDO $db, array $cfg, string $perm): bool {
    if (empty($_SESSION['loggedin'])) return false;
    if (panelIsOwner($db)) return true;
    $p = userEffectivePermissions($db, (int)$_SESSION['admin_via_user'], $cfg);
    return !empty($p[$perm]);
}

function panelIsOwner(PDO $db): bool {
    $viaUser = (int)($_SESSION['admin_via_user'] ?? 0);
    return !empty($_SESSION['loggedin']) && ($viaUser <= 0 || userIsAdminGroup($db, $viaUser));
}

function panelMayTouchAccount(PDO $db, array $cfg, array $user): bool {
    return panelIsOwner($db) || !(userIsRootAdmin($user, $cfg) || moderationIsStaff($db, (int)$user['id']));
}
