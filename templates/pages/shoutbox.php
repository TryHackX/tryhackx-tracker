<?php
$shoutInc = __DIR__ . '/../../includes/shout.php';
if (is_file($shoutInc)) require_once $shoutInc;

$shoutHere = shoutEnabled($cfg)
    && shoutPlacement($cfg) !== 'home'
    && shoutMayView($db, $cfg);

if (!$shoutHere):
?>
<h1><?= _h('shout.h1') ?></h1>
<p><?= _h('shout.not_found') ?></p>
<p><a class="btn btn-secondary" href="<?= $baseUrl ?>"><?= _h('common.back_home') ?></a></p>
<?php
    return;
endif;

$shoutLimit = shoutPageRows($cfg);
$shoutOnPage = true;
?>
<?php include __DIR__ . '/../partials/shoutbox_widget.php'; ?>
