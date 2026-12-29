<?php
$accAvOn = userAvatarsEnabled($cfg);
$accCvOn = userCoversEnabled($cfg);
if ($accAvOn || $accCvOn):
    $accMedia = userMediaEditorState($db, $cfg, $meUser, $baseUrl);
    $accMayAv = $accAvOn && userIdHasPermission($db, $cfg, (int)$meUser['id'], 'profile.avatar');
    $accMayCv = $accCvOn && userIdHasPermission($db, $cfg, (int)$meUser['id'], 'profile.cover');
    $accCvGroups = [];
    if ($accCvOn && !$accMayCv) {
        $accCvIds = userGroupIdsWithPermission($db, 'profile.cover');
        foreach ($db->query("SELECT id, slug, name FROM user_groups ORDER BY priority DESC, name")->fetchAll(PDO::FETCH_ASSOC) as $accG) {
            if (in_array((int)$accG['id'], $accCvIds, true) && !in_array((string)$accG['slug'], ['admin', 'guest'], true)) {
                $accCvGroups[] = userGroupSaid($accG)['name'];
            }
        }
    }
    $accCover = $accCvOn ? userCoverFor($meUser, $baseUrl, $cfg) : null;
    $accMaxKb = (int)floor(userMediaMaxBytes($cfg) / 1024);
    $accMedia['avatar'] += ['url64' => userAvatarUrl($meUser, 32, $baseUrl, $cfg), 'url128' => userAvatarUrl($meUser, 64, $baseUrl, $cfg)];
    $accMedia['cover'] += ['css' => $accCover !== null ? userCoverCssVars($accCover) : '', 'is_default' => $accCover !== null && !empty($accCover['default'])];
?>
<script type="application/json" id="acc-media-data"<?= nonceAttr() ?>><?= json_encode($accMedia + [
    'max_bytes' => userMediaMaxBytes($cfg), 'cover_h' => userCoverHeight($cfg), 'cover_hm' => userCoverHeightMobile($cfg),
    'desk_w' => USER_COVER_DESKTOP_W, 'phone_w' => USER_COVER_PHONE_W,
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_SLASHES) ?></script>
<?php endif; ?>
