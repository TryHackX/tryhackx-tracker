<?php
try { $status = indexStatus($db, $cfg); }
catch (\Throwable $e) { jsonResponse(['error' => __('api.db_unavailable')], 503); }
jsonResponse($status);
