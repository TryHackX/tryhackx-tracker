<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
require_once rtrim($argv[1] ?? $root, '/') . '/config/database.php';
foreach (['config/app.php', 'includes/functions.php', 'includes/schema.php', 'includes/schema/steps.php'] as $f) require_once $root . '/' . $f;

$all = schemaReportTexts(getDb(), false);
foreach ($all as [$table, $id, $column, $was, $is]) echo "$table #$id $column\n  - " . str_replace("\n", "\n    ", $was) . "\n  + " . str_replace("\n", "\n    ", $is) . "\n";
echo count($all) ? count($all) . " texts would change\n" : "nothing to change\n";
