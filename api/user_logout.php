<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
userSessionLogout($db);
jsonResponse(['success' => true]);
