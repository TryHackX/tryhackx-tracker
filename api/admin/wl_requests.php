<?php
jsonResponse(['success' => true, 'manage' => ['add' => panelCan($db, $cfg, 'panel.whitelist.add'), 'remove' => panelCan($db, $cfg, 'panel.whitelist.delete')], 'on' => wlReqOn($cfg) || wlRemovalPerDay($cfg) > 0]
             + wlReqList($db, strInput($_GET, 'status', 'open'), (int)($_GET['page'] ?? 1)));
