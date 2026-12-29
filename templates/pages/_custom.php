<?php
$__pcBody = pageContentResolveMarkers((string)($customPage['body'] ?? ''), $cfg, $db);
$__pcFormat = (string)($customPage['format'] ?? 'markdown');
?>
<div class="rt rt-page">
<?= richtextRender($__pcBody, $__pcFormat, richtextVideoCfg($cfg), richtextViewerSignedIn($db)) ?>
</div>
