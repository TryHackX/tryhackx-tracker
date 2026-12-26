<div class="acc-pane" id="acc-pane-overview" role="tabpanel" aria-labelledby="acc-tab-overview">
<div class="acc-flow">
<?php
$accSides = ['left' => [], 'right' => []];
if (userAvatarsEnabled($cfg)) $accSides[accountPictureSide($cfg)][] = 'avatar';
if (userCoversEnabled($cfg)) $accSides[accountCoverSide($cfg)][] = 'cover';
foreach (['standing', 'profile', ...(array_filter($accSides) ? ['media'] : []), ...$accSides['left'], 'mail', 'groups', 'prefs', 'privacy', ...$accSides['right'], 'bridge'] as $accCard) include __DIR__ . "/card_$accCard.php";
?>
</div>
<?php include __DIR__ . '/card_security.php'; ?>
</div>
