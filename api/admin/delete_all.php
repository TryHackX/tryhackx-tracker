<?php
$stmt = $db->query("SELECT * FROM reports WHERE checked = 1");
$reports = $stmt->fetchAll();

if (empty($reports)) {
    auditSuppress();
    jsonResponse(['success' => true, 'archived' => 0]);
}

$count = 0;
foreach ($reports as $r) {
    if (archiveReport($db, $r)) $count++;
}

$ids = array_map('intval', array_column($reports, 'id'));
auditNote(['target_type' => 'report', 'target_id' => $ids[0], 'with' => ['n' => $count], 'detail' => ['ids' => array_slice($ids, 0, 200), 'n' => $count]]);
jsonResponse(['success' => true, 'archived' => $count]);
