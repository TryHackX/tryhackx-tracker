<?php
require_once __DIR__ . '/../../includes/settings_catalog.php';
require_once __DIR__ . '/../../includes/settings_save.php';
jsonResponse(settingsCatalogPayload() + ['defaults' => settingsDefaults()]);
