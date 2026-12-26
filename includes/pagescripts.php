<?php
function pageHasRoom(PDO $db, array $cfg, string $action): bool
{
    return shoutEnabled($cfg) && shoutMayView($db, $cfg)
        && ($action === 'shoutbox' || $action === 'emotes' || ($action === 'home' && shoutPlacement($cfg) !== 'page'));
}

function pageHasTexts(PDO $db, array $cfg, string $action, bool $custom = false): bool
{
    return $custom || in_array($action, ['home', 'info', 'tos', 'whitelist', 'search', 'u', 'account'], true) || pageHasRoom($db, $cfg, $action);
}

function pageScripts(PDO $db, array $cfg, string $action, ?array $user, array $here): array
{
    $info = in_array($action, ['search', 'u', 'account'], true);
    $room = pageHasRoom($db, $cfg, $action);
    $form = in_array($action, ['whitelist', 'login', 'register', 'reset', 'report', 'status', 'adminlogin'], true);
    $writes = $info || $room || $form || $user !== null;
    $texts = pageHasTexts($db, $cfg, $action, !empty($here['custom']));
    $editor = $info || $room || $action === 'whitelist';
    $own = $action === 'account' || $action === 'u';
    $lists = listsEnabled($cfg);
    return array_keys(array_filter([
        'app'              => true,
        'captcha'          => $writes,
        'antispam'         => $writes,
        'avatar'           => $info || $room || $user !== null,
        'emoji-data'       => $room,
        'emoji-picker'     => $room,
        'emoji-lazy'       => $editor && !$room,
        'lightbox'         => $texts,
        'ytplayer'         => $texts,
        'magnetcard'       => $texts,
        'filters'          => $info || $action === 'tags',
        'images-editor'    => $editor && (imagesMayUpload($db, $cfg, $user) || imagesPlacesFor($db, $cfg, $user) || commentImagesMayUpload($db, $cfg, $user)),
        'saved-searches'   => $action === 'search' && $user !== null,
        'hash-input'       => in_array($action, ['whitelist', 'report'], true) || ($own && $lists),
        'passwords'        => in_array($action, ['login', 'register', 'reset', 'account', 'adminlogin'], true),
        'app-forms'        => $form || $action === 'account',
        'app-hashes'       => in_array($action, ['whitelist', 'report', 'status', 'search'], true),
        'app-reports'      => in_array($action, ['report', 'status'], true),
        'app-transparency' => $action === 'transparency',
        'app-whitelist'    => $action === 'whitelist',
        'app-hashcheck'    => in_array($action, ['whitelist', 'status'], true),
        'app-stats'        => in_array($action, ['home', 'stats'], true),
        'app-texts'        => $texts,
        'app-editor'       => $editor,
        'app-account'      => in_array($action, ['login', 'register', 'reset', 'account'], true),
        'app-files'        => $info,
        'app-rating'       => $info,
        'app-info'         => $info,
        'app-credits'      => $info,
        'app-search'       => $action === 'search',
        'favourites'       => $info,
        'profile-tables'   => $own,
        'who'              => $info && in_array(true, whoSections($db, $cfg, $user), true),
        'list-picker'      => $info && $lists && $user !== null,
        'lists'            => $own && $lists,
        'list-edit'        => $own && $lists && $user !== null,
        'user-images'      => $own && profileImagesEnabled($cfg),
        'people'           => $own && (pmEnabled($cfg) || friendsEnabled($cfg) || directoryEnabled($cfg)),
        'inbox'            => $action === 'account' && pmEnabled($cfg),
        'sounds'           => soundsEnabled($cfg) && ($here['sounds'] || $action === 'account'),
        'mentions'         => $room || $here['comments'],
        'shoutbox'         => $room,
        'comment-count'    => $here['comments'],
        'comment-images'   => $here['comments'],
        'comments'         => $here['comments'],
        'reports'          => $here['reports'] && ($info || $room),
        'account-security' => $action === 'account',
        'media-editor'     => $here['media'],
        'profile-bio'      => $action === 'u' && profileBioEnabled($cfg),
        '../vendor/uplot/uPlot.iife.min' => $here['timeline'],
        'stats-timeline'   => $here['timeline'],
    ]));
}

function pageScriptTags(string $baseUrl, array $scripts): string
{
    $out = '';
    foreach ($scripts as $name) {
        $file = str_replace('assets/js/../', 'assets/', 'assets/js/' . $name . '.js');
        $more = $name === 'emoji-lazy' ? ' data-picker="' . sanitize(implode(' ', array_map(fn($f) => $baseUrl . $f . assetVer($f), ['assets/js/emoji-data.js', 'assets/js/emoji-picker.js']))) . '"' : '';
        $out .= '    <script src="' . sanitize($baseUrl) . $file . assetVer($file) . '"' . $more . "></script>\n";
    }
    return $out;
}
