<?php
jsonResponse(['success' => true, 'manage' => panelCan($db, $cfg, 'panel.tags.manage')] + tagsAdminList($db, [
    'status'   => strInput($_GET, 'status'),
    'q'        => mb_substr(strInput($_GET, 'q'), 0, 40),
    'cat'      => strInput($_GET, 'cat'),
    'sort'     => strInput($_GET, 'sort', 'uses'),
    'page'     => (int)($_GET['page'] ?? 1),
    'per_page' => (int)($_GET['per_page'] ?? 50),
]));
