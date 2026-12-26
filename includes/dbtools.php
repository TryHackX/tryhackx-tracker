<?php

function dbOneAtATime(PDO $db, string $what, callable $do): mixed {
    $name = $db->prepare("SELECT CONCAT('one:', MD5(CONCAT(DATABASE(), '|', ?)))");
    $name->execute([$what]);
    $lock = (string)$name->fetchColumn();
    $db->prepare("SELECT GET_LOCK(?, 10)")->execute([$lock]);
    try { return $do(); } finally { $db->prepare("SELECT RELEASE_LOCK(?)")->execute([$lock]); }
}

function likeEscape(string $s): string { return addcslashes($s, '\\%_'); }
function dbMissing(\Throwable $e): bool { return $e instanceof PDOException && in_array((string)$e->getCode(), ['42S02', '42S22'], true); }
