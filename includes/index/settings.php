<?php

function indexEnabled(array $cfg): bool { return (($cfg['index_enabled'] ?? '0') === '1'); }
function indexSourceUrl(array $cfg): string { return trim((string)($cfg['index_source_url'] ?? 'http://127.0.0.1:6969/scrape')); }
function indexPollMinutes(array $cfg): int { return max(5, min(1440, (int)($cfg['index_poll_minutes'] ?? 30) ?: 30)); }
function indexMinSeeders(array $cfg): int { return max(0, min(100000, (int)($cfg['index_min_seeders'] ?? 1))); }
function indexMaxRows(array $cfg): int { return max(10, min(10000000, (int)($cfg['index_max_rows'] ?? 200000) ?: 200000)); }
function indexGraceDays(array $cfg): int { return max(1, min(90, (int)($cfg['index_grace_days'] ?? 3) ?: 3)); }
function indexProtectDays(array $cfg): int { return max(1, min(365, (int)($cfg['index_protect_days'] ?? 10) ?: 10)); }

function indexKeepSavedMode(array $cfg): string
{
    $v = (string)($cfg['index_keep_saved'] ?? 'off');
    return in_array($v, ['off', 'forever', 'extend'], true) ? $v : 'off';
}

function indexKeepSavedDays(array $cfg): int
{
    return max(1, min(3650, (int)($cfg['index_keep_saved_days'] ?? 90) ?: 90));
}

function indexMetaDailyBudget(array $cfg): int { return max(0, min(1000000, (int)($cfg['index_meta_daily_budget'] ?? 500))); }
function indexMetaRetryDaily(array $cfg): int { return max(0, min(50000, (int)($cfg['index_meta_retry_daily'] ?? 5000))); }
function indexMetaAutoQueue(array $cfg): bool { return (($cfg['index_meta_auto_queue'] ?? '0') === '1'); }

const IDX_POLL_BUDGET_MIN = 5;
const IDX_POLL_BUDGET_MAX = 300;

function indexPollBudget(array $cfg): int {
    return max(IDX_POLL_BUDGET_MIN, min(IDX_POLL_BUDGET_MAX, (int)($cfg['index_poll_budget'] ?? 45) ?: 45));
}

const META_MAX_FILES_MAX = 50000;

function indexMetaMaxFiles(array $cfg): ?int {
    $v = trim((string)($cfg['meta_max_files'] ?? ''));
    if ($v === '' || !ctype_digit($v)) return null;
    return max(1, min(META_MAX_FILES_MAX, (int)$v));
}

const IDX_FILES_MODES = ['scroll', 'button', 'all'];
const IDX_FILES_BATCH_MIN = 100;
const IDX_FILES_BATCH_MAX = 5000;
const IDX_FILES_MAX_HARD = 20000;
const IDX_FILES_ADMIN_BATCH_MAX = 20000;
const IDX_FILES_ADMIN_MAX_HARD = 1000000;
const IDX_FILES_ADMIN_MAX_DEFAULT = 100000;

function indexFilesMode(array $cfg): string {
    $m = (string)($cfg['index_files_mode'] ?? 'scroll');
    return in_array($m, IDX_FILES_MODES, true) ? $m : 'scroll';
}

function indexFilesBatch(array $cfg): int { return max(IDX_FILES_BATCH_MIN, min(IDX_FILES_BATCH_MAX, (int)($cfg['index_files_batch'] ?? 2000) ?: 2000)); }
function indexFilesMax(array $cfg): int { return max(indexFilesBatch($cfg), min(IDX_FILES_MAX_HARD, (int)($cfg['index_files_max'] ?? 20000) ?: 20000)); }

function indexFilesAdminMode(array $cfg): string {
    $m = (string)($cfg['index_files_admin_mode'] ?? 'button');
    return in_array($m, IDX_FILES_MODES, true) ? $m : 'button';
}

function indexFilesAdminBatch(array $cfg): int { return max(IDX_FILES_BATCH_MIN, min(IDX_FILES_ADMIN_BATCH_MAX, (int)($cfg['index_files_admin_batch'] ?? 5000) ?: 5000)); }
function indexFilesAdminMax(array $cfg): int { return max(indexFilesAdminBatch($cfg), min(IDX_FILES_ADMIN_MAX_HARD, (int)($cfg['index_files_admin_max'] ?? IDX_FILES_ADMIN_MAX_DEFAULT) ?: IDX_FILES_ADMIN_MAX_DEFAULT)); }
function indexSearchBudget(array $cfg): int { return max(10, min(300, (int)($cfg['search_time_budget'] ?? 60) ?: 60)); }
