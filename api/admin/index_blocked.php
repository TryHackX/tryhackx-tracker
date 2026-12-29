<?php
jsonResponse(['success' => true, 'on' => ($cfg['index_block_on'] ?? '1') === '1'] + indexBlockedList($db, ($_GET['allowed'] ?? '0') === '1', (int)($_GET['page'] ?? 1)));
