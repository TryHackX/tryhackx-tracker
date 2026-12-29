<?php
$view = strInput($_GET, 'view', 'list');

if ($view === 'used') {
    $id = (int)($_GET['id'] ?? 0);
    $used = [];
    foreach (imagesWhereUsed($db, $id) as $u) {
        $hash = (string)$u['hash'];
        $u['name'] = $hash !== '' ? commentTorrentName($db, $hash) : '';
        if ($u['kind'] === 'comment') $u['link'] = commentLink($hash, (int)$u['id']);
        elseif ($hash !== '') $u['link'] = '?action=search&hash=' . $hash;
        elseif (in_array($u['kind'], IMAGES_PLACE_SOURCES, true)) $u['link'] = imagesPlaceLink((string)$u['kind']);
        else $u['link'] = '?action=' . rawurlencode((string)($u['page'] ?? ''));
        $used[] = $u;
    }
    jsonResponse(['success' => true, 'id' => $id, 'used' => $used, 'total' => imagesRefsCount($db, $id)]);
}

if ($view === 'queue') {
    jsonResponse(['success' => true, 'summary' => imagesPanelSummary($db), 'hosts' => imagesRemoteHosts($db), 'may_manage' => panelCan($db, $cfg, 'panel.images.manage')]
        + imagesRemoteList($db, strInput($_GET, 'status', 'pending'), (int)($_GET['page'] ?? 1)));
}

jsonResponse(['success' => true, 'summary' => imagesPanelSummary($db), 'hosts' => imagesRemoteHosts($db),
              'held' => imagesSweepHeld($cfg), 'readdress' => ($cfg['images_readdress'] ?? '0') === '1',
              'may_manage' => panelCan($db, $cfg, 'panel.images.manage')] + imagesPanelList($db, $cfg, $_GET));
