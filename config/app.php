<?php
define('ADMIN_PASSWORD_HASH', file_exists(__DIR__ . '/hash.txt') ? trim(file_get_contents(__DIR__ . '/hash.txt')) : '');
