<?php
function pageContentConditions(array $cfg, ?PDO $db = null): array {
    $wl = trackerMode($cfg) === 'whitelist';
    $sched = scheduleEnabled($cfg);
    $users = usersEnabled($cfg);
    $index = indexEnabled($cfg);
    $langs = count(langEnabled($cfg));
    $on = fn(string $gate): bool => function_exists($gate) && (bool)$gate($cfg);
    $comments = $on('commentsEnabled');
    $content  = $on('contentEnabled');
    $shout    = $on('shoutEnabled');
    $pm       = $on('pmEnabled');
    $lists    = $on('listsEnabled');
    $bio      = $on('profileBioEnabled');
    $friends  = $on('friendsEnabled');
    $favs     = $on('favEnabled');
    $ratings  = $on('repEnabled');
    $backups  = $on('backupEnabled');
    $regOpen  = ($wl || $sched) && ($cfg['whitelist_public_enabled'] ?? '1') === '1';
    $api      = ($cfg['api_enabled'] ?? '0') === '1';
    $community = $comments || $content || $shout || $pm || $lists || $bio;
    $reportable = $comments || $content || $shout;
    $guestComments = false;
    if ($comments && $db) {
        try { $guestComments = !empty(userEffectivePermissions($db, null, $cfg)['comment.post']); } catch (\Throwable $e) {}
    }
    return [
        'whitelist'    => [$wl,    __('api.pages.cond_whitelist')],
        'open'         => [!$wl,   __('api.pages.cond_open')],
        'schedule'     => [$sched, __('api.pages.cond_schedule')],
        'registration' => [($wl || $sched) && ($cfg['whitelist_public_enabled'] ?? '1') === '1',
                                   __('api.pages.cond_registration')],
        'users'        => [$users, __('api.pages.cond_users')],
        'signup'       => [$users && usersRegistrationEnabled($cfg), __('api.pages.cond_signup')],
        'email_verify' => [$users && userEmailVerifyRequired($cfg), __('api.pages.cond_email_verify')],
        'index'        => [$index, __('api.pages.cond_index')],
        'search'       => [$index && $users && ($cfg['index_search_enabled'] ?? '1') === '1',
                                   __('api.pages.cond_search')],
        'stats'        => [($cfg['tracker_stats_enabled'] ?? '0') === '1', __('api.pages.cond_stats')],
        'donations'    => [($cfg['donations_enabled'] ?? '0') === '1', __('api.pages.cond_donations')],
        'contact'      => [($cfg['contact_visible'] ?? '1') === '1', __('api.pages.cond_contact')],
        'transparency' => [transparencyEnabled($cfg), __('api.pages.cond_transparency')],
        'report_names' => [reportNamesShown($cfg) === 'decided' && transparencyEnabled($cfg), __('api.pages.cond_report_names')],
        'report_names_blocked' => [reportNamesShown($cfg) !== 'none' && !(reportNamesShown($cfg) === 'decided' && transparencyEnabled($cfg)),
                                   __('api.pages.cond_report_names_blocked')],
        'languages'    => [$langs > 1, __('api.pages.cond_languages')],
        'ratings'      => [$ratings, __('api.pages.cond_ratings')],
        'descriptions' => [$content, __('api.pages.cond_descriptions')],
        'whitelist_or_schedule' => [$wl || $sched, __('api.pages.cond_whitelist_or_schedule')],
        'registration_members'  => [$regOpen && $users && ($cfg['whitelist_submit_mode'] ?? 'public') === 'users',
                                    __('api.pages.cond_registration_members')],
        'probe'        => [$regOpen && $on('wlProbeEnabled'), __('api.pages.cond_probe')],
        'index_kept'   => [$index && indexKeepSavedMode($cfg) !== 'off',
                           __('api.pages.cond_index_kept')],
        'twofa'        => [$users && $on('user2faFeatureEnabled'), __('api.pages.cond_twofa')],
        'email_cooldown' => [$users && userEmailChangeCooldownDays($cfg) > 0,
                             __('api.pages.cond_email_cooldown')],
        'account_alerts' => [$users && userAlertDays($cfg) > 0, __('api.pages.cond_account_alerts')],
        'self_delete' => [$users && accountDeleteDays($cfg) > 0, __('api.pages.cond_self_delete')],
        'account_export' => [accountExportOn($cfg), __('api.pages.cond_account_export')],
        'devices_idle' => [$users && userRememberIdleDays($cfg) > 0, __('api.pages.cond_devices_idle')],
        'profiles'     => [$on('profilesEnabled'), __('api.pages.cond_profiles')],
        'pictures'     => [$on('userAvatarsEnabled') || $on('userCoversEnabled'), __('api.pages.cond_pictures')],
        'bio'          => [$bio, __('api.pages.cond_bio')],
        'favourites'   => [$favs, __('api.pages.cond_favourites')],
        'lists'        => [$lists, __('api.pages.cond_lists')],
        'lists_public' => [$on('listsPublicEnabled'), __('api.pages.cond_lists_public')],
        'lists_friends' => [$on('listsFriendsEnabled'), __('api.pages.cond_lists_friends')],
        'saved'        => [$favs || $lists, __('api.pages.cond_saved')],
        'friends'      => [$friends, __('api.pages.cond_friends')],
        'directory'    => [$on('directoryEnabled'), __('api.pages.cond_directory')],
        'messages'     => [$pm, __('api.pages.cond_messages')],
        'trash'        => [$pm && pmTrashDays($cfg) > 0, __('api.pages.cond_trash')],
        'archive_returns' => [$pm && pmArchiveReturns($cfg), __('api.pages.cond_archive_returns')],
        'people'       => [$friends || $pm || $on('directoryEnabled'), __('api.pages.cond_people')],
        'comments'     => [$comments, __('api.pages.cond_comments')],
        'guest_comments' => [$guestComments, __('api.pages.cond_guest_comments')],
        'writing'      => [$comments || $content || $ratings, __('api.pages.cond_writing')],
        'shoutbox'     => [$shout, __('api.pages.cond_shoutbox')],
        'sounds'       => [$on('soundsEnabled'), __('api.pages.cond_sounds')],
        'community'    => [$community, __('api.pages.cond_community')],
        'auto_penalties' => [$community && ($cfg['auto_penalties_enabled'] ?? '0') === '1', __('api.pages.cond_auto_penalties')],
        'reportable'   => [$reportable, __('api.pages.cond_reportable')],
        'archives_kept' => [$on('archivesKeepDays'), __('api.pages.cond_archives_kept')],
        'report_words' => [$reportable || $pm, __('api.pages.cond_report_words')],
        'antispam'     => [$community && $on('antispamOn'), __('api.pages.cond_antispam')],
        'antispam_new' => [$community && $on('antispamOn') && antispamNewDays($cfg) > 0,
                           __('api.pages.cond_antispam_new')],
        'api'          => [$api, __('api.pages.cond_api')],
        'bridge'       => [$on('authBridgeEnabled'), __('api.pages.cond_bridge')],
        'federation'   => [$on('fedEnabled'), __('api.pages.cond_federation')],
        'audit'        => [($cfg['audit_enabled'] ?? '1') === '1', __('api.pages.cond_audit')],
        'audit_members' => [$users && ($cfg['audit_enabled'] ?? '1') === '1', __('api.pages.cond_audit_members')],
        'backups'      => [$backups, __('api.pages.cond_backups')],
        'backup_days'  => [$backups && backupKeepDays($cfg) > 0, __('api.pages.cond_backup_days')],
        'csp_reports'  => [$on('cspReportingOn'), __('api.pages.cond_csp_reports')],
        'captcha'      => [$on('captchaConfigured'), __('api.pages.cond_captcha')],
        'icons_cdn'    => [iconLibrary($cfg) === 'bootstrap'
                           || (iconFaSource($cfg) !== 'pack'), __('api.pages.cond_icons_cdn')],
        'images'       => [$content && richtextForeignMode($cfg) === 'show', __('api.pages.cond_images')],
        'images_click' => [$content && richtextForeignMode($cfg) === 'click', __('api.pages.cond_images_click')],
        'youtube'      => [in_array($cfg['rt_youtube'] ?? 'link', ['click', 'thumb'], true), __('api.pages.cond_youtube')],
        'youtube_thumb' => [($cfg['rt_youtube'] ?? 'link') === 'thumb', __('api.pages.cond_youtube_thumb')],
        'video_files'  => [($cfg['rt_video_files'] ?? '0') === '1', __('api.pages.cond_video_files')],
        'tags'         => [$on('tagsEnabled'), __('api.pages.cond_tags')],
        'requests'     => [$on('wlReqOn'), __('api.pages.cond_requests')],
        'report_days'  => [$pm && pmReportKeepDays($cfg) > 0, __('api.pages.cond_report_days')],
    ];
}

function pageContentValues(array $cfg, ?PDO $db = null): array {
    $int = fn(string $fn, int $fallback): int => function_exists($fn) ? (int)$fn($cfg) : $fallback;
    return [
        'index_grace_days'   => [$int('indexGraceDays', 3), __('api.pages.val_index_grace_days'), 'days'],
        'index_protect_days' => [$int('indexProtectDays', 10), __('api.pages.val_index_protect_days'), 'days'],
        'shout_keep_days'    => [$int('shoutKeepDays', 30), __('api.pages.val_shout_keep_days'), 'days'],
        'shout_keep_rows'    => [$int('shoutKeepRows', 2000), __('api.pages.val_shout_keep_rows'), ''],
        'pm_report_keep_days' => [$int('pmReportKeepDays', 180), __('api.pages.val_pm_report_keep_days'), 'days'],
        'pm_report_copy_days' => [$int('pmReportCopyDays', 90), __('api.pages.val_pm_report_copy_days'), 'days'],
        'images_unused_hours' => [$int('imagesUnusedHours', 48), __('api.pages.val_images_unused_hours'), ''],
        'archives_keep_days' => [$int('archivesKeepDays', 730), __('api.pages.val_archives_keep_days'), 'days'],
        'rep_ban_keep_days'  => [$int('repBanKeepDays', 90), __('api.pages.val_rep_ban_keep_days'), 'days'],
        'pm_trash_days'      => [$int('pmTrashDays', 30), __('api.pages.val_pm_trash_days'), 'days'],
        'pm_hidden_days'     => [$db !== null ? pmHiddenDays($db) : 30, __('api.pages.val_pm_hidden_days'), 'days'],
        'antispam_new_days'  => [$int('antispamNewDays', 3), __('api.pages.val_antispam_new_days'), 'days'],
        'audit_keep_days'    => [$int('auditKeepDays', 180), __('api.pages.val_audit_keep_days'), 'days'],
        'backup_keep_days'   => [$int('backupKeepDays', 30), __('api.pages.val_backup_keep_days'), 'days'],
        'email_change_days'  => [userEmailChangeCooldownDays($cfg), __('api.pages.val_email_change_days'), 'days'],
        'account_alert_days' => [userAlertDays($cfg), __('api.pages.val_account_alert_days'), 'days'],
        'account_delete_days' => [accountDeleteDays($cfg), 'days an account waits before it is deleted at its owner\'s wish', 'days'],
        'devices_idle_days'  => [userRememberIdleDays($cfg), __('api.pages.val_devices_idle_days'), 'days'],
        'cleanup_undo_days'  => [max(1, min(30, (int)($cfg['cleanup_undo_days'] ?? 7))), __('api.pages.val_cleanup_undo_days'), 'days'],
        'schedule_hours'     => [pageContentScheduleText($cfg), __('api.pages.val_schedule_hours'), ''],
    ];
}

function pageContentValueText($v, string $unit = ''): string {
    if (is_int($v)) return $unit === 'days' ? pageContentDays($v) : (string)$v;
    return trim((string)preg_replace('/[\[\]<>*_`\\\\]/u', '', (string)$v));
}

function pageContentDays(int $n, ?string $lang = null): string {
    $key = $n === 1 ? 'info.days_one' : 'info.days_many';
    return $lang !== null ? langFor($lang, $key, ['n' => $n]) : __($key, ['n' => $n]);
}

function pageContentScheduleText(array $cfg, ?string $lang = null): string {
    return scheduleDescribeText($cfg, $lang);
}

function pageContentResolveMarkers(string $text, array $cfg, ?PDO $db = null, ?array &$unknown = null): string {
    if (strpos($text, '[[') === false) return $text;
    $conds = pageContentConditions($cfg, $db);
    $unknown = [];
    $re = '/\[\[(if|ifnot):([a-z_]+)\]\]((?:[^\[]++|\[(?!\[(?:if|ifnot):|\[\/if\]\]))*+)\[\[\/if\]\](\r?\n)?/';
    for ($pass = 0; $pass < 24; $pass++) {
        $n = 0;
        $subject = $text;
        $text = preg_replace_callback($re, function ($m) use ($conds, &$unknown, $subject) {
            $name = $m[2][0];
            if (!isset($conds[$name])) { $unknown[] = $name; $on = false; }
            else $on = (bool)$conds[$name][0];
            if ($m[1][0] === 'ifnot') $on = !$on;
            $after = isset($m[4]) && $m[4][1] >= 0 ? $m[4][0] : '';
            $at = $m[0][1];
            $ownLines = $at === 0 || $subject[$at - 1] === "\n";
            if ($on) {
                $inner = preg_replace('/^\r?\n|\r?\n$/', '', $m[3][0]) ?? $m[3][0];
                if ($inner === '' && $ownLines) return '';
                return $inner . $after;
            }
            return $ownLines ? '' : $after;
        }, $text, -1, $n, PREG_OFFSET_CAPTURE);
        if ($text === null) {
            error_log('[pages] the conditions of a text could not be read (' . preg_last_error_msg() . '), nothing of it is shown');
            return '';
        }
        if (!$n) break;
    }
    $text = preg_replace('/\[\[(?:if|ifnot):[a-z_]+\]\]|\[\[\/if\]\]/', '', $text) ?? $text;
    if (strpos($text, '[[value:') !== false) {
        $vals = pageContentValues($cfg, $db);
        $text = preg_replace_callback('/\[\[value:([a-z_]+)\]\]/', function ($m) use ($vals, &$unknown) {
            if (!isset($vals[$m[1]])) { $unknown[] = 'value:' . $m[1]; return ''; }
            return pageContentValueText($vals[$m[1]][0], $vals[$m[1]][2] ?? '');
        }, $text) ?? $text;
    }
    $unknown = array_values(array_unique($unknown));
    return $text;
}
