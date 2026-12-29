<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/settings_catalog.php';
$src = fn(string $f): string => (string)@file_get_contents($root . '/' . $f);
$en = require $root . '/lang/en.php';
$pl = require $root . '/lang/pl.php';

$schema = schemaSource();
$overlay = $src('templates/partials/info_overlay.php');
$app = testScripts('app');

check('resizing is a right of its own, given to members once, and the panel offers it only with the switch on and the right held',
      str_contains($src('includes/permissions.php'), "'info.resize'    =>") && str_contains($schema, "schemaGrantOnce(\$db, 'v99_info_resize', ['member' => ['info.resize']]);")
      && str_contains($overlay, "data-resize=\"<?= (\$cfg['info_resize'] ?? '1') === '1' && userCan(\$db, \$cfg, 'info.resize') ? '1' : '0' ?>\""));
check('the fold the page is given is the setting, kept within bounds', str_contains($overlay, "data-fold=\"<?= max(0, min(5000, (int)(\$cfg['info_desc_fold'] ?? 640))) ?>\""));
check('a long description is folded only past the setting, with room to spare', str_contains($src('assets/js/filters.js'), 'd.scrollHeight > fold + 96')
      && str_contains($app, 'return infoDescFold > 0 ? foldDescription(d) : d;'));
check('YouTube plays inside the panel: its no-cookie player is allowed as a frame, and no link sends the reader to YouTube',
      str_contains(cspPolicy(['rt_youtube' => 'click'], 'public'), 'frame-src https://www.youtube-nocookie.com') && !str_contains($src('assets/js/ytplayer.js'), 'bi-box-arrow-up-right')
      && !isset($en['js.video.open']));

finish();
