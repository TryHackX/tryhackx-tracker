<?php
$notice = $notice ?? 'body';
$sentence = 'maintenance.' . $notice;
$head = in_array($notice, ['failed', 'not_installed'], true) ? 'maintenance.failed_h1' : 'maintenance.h1';
$said = ['ref' => $ref ?? ''];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <?php if ($notice === 'restoring'): ?><meta http-equiv="refresh" content="15"><?php endif; ?>
    <title><?= htmlspecialchars(langFor('en', $head === 'maintenance.h1' ? 'maintenance.title' : $head), ENT_QUOTES, 'UTF-8') ?></title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
               background: #0f1117; color: #e6e6e6; font: 16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
        main { max-width: 32rem; padding: 2rem; text-align: center; }
        h1 { font-size: 1.6rem; margin: 0 0 1rem; }
        p { margin: 0 0 .75rem; overflow-wrap: anywhere; }
        p[lang="pl"] { color: #a8a8a8; }
        a { color: #4a9eff; }
        nav { margin-top: 1.5rem; display: flex; flex-wrap: wrap; gap: .5rem 1.5rem; justify-content: center; }
        progress { width: 100%; height: .6rem; margin: 1rem 0 .4rem; accent-color: #4a9eff; }
    </style>
</head>
<body>
    <main>
        <h1><?= htmlspecialchars(langFor('en', $head), ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars(langFor('en', $sentence, $said), ENT_QUOTES, 'UTF-8') ?></p>
        <p lang="pl"><?= htmlspecialchars(langFor('pl', $sentence, $said), ENT_QUOTES, 'UTF-8') ?></p>
        <?php if ($notice === 'restoring'): ?>
        <progress max="100" value="<?= (int)$restoring['percent'] ?>"></progress>
        <p><?= (int)$restoring['percent'] ?>%</p>
        <?php elseif ($notice === 'failed' || $notice === 'busy'): ?>
        <nav>
            <a href=""><?= htmlspecialchars(langFor('en', 'maintenance.again') . ' · ' . langFor('pl', 'maintenance.again'), ENT_QUOTES, 'UTF-8') ?></a>
        </nav>
        <?php endif; ?>
    </main>
</body>
</html>
