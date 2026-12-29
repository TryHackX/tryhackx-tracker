<?php
require_once __DIR__ . '/../../includes/settings_save.php';
jsonResponse(['success' => true, 'entries' => settingsHistory($db)]);
