<?php
const JOBS_LATE_AFTER = 300;
const JOBS_FAILS_TOLD = 3;

function jobsStateFile(): string { return __DIR__ . '/../config/janitor_state.json'; }

function jobsStateRead(): array {
    $s = is_file(jobsStateFile()) ? json_decode((string)@file_get_contents(jobsStateFile()), true) : null;
    return is_array($s) ? $s : [];
}

function jobsRan(?string $job = null, ?string $error = null, bool $take = false): array {
    static $ran = [];
    if ($job !== null) $ran[$job] = $error ?? $ran[$job] ?? null;
    $out = $ran;
    if ($take) $ran = [];
    return $out;
}

function jobRun(string $name, callable $job): void {
    try {
        $error = $job();
    } catch (\Throwable $e) {
        $error = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
        if (defined('STDERR')) fwrite(STDERR, "[$name] error=$error\n"); else error_log("[$name] $error");
        $db = $GLOBALS['db'] ?? null;
        if ($db instanceof PDO && $db->inTransaction()) $db->rollBack();
    }
    jobsRan($name, is_string($error) && $error !== '' ? $error : null);
}

function jobsFromVisits(PDO $db, array $cfg): void {
    $s = jobsStateRead();
    if (time() - max((int)($s['tick']['at'] ?? 0), (int)($s['visits']['at'] ?? 0)) < 86400) return;
    jobRun('old_reports', static function () use ($db, $cfg): void { autoArchiveOldReports($db, $cfg); });
    jobRun('old_appeals', static function () use ($db, $cfg): void { autoArchiveOldAppeals($db, $cfg); });
    jobRun('sent_mails', static function () use ($db, $cfg): void { pruneOldSentEmails($db, $cfg); });
    jobsStateSave('visits');
}

function jobsStateSave(string $part, ?int $now = null): bool {
    $now ??= time();
    $ran = jobsRan(null, null, true);
    $lock = @fopen(__DIR__ . '/../config/janitor_state.lock', 'c');
    if ($lock) @flock($lock, LOCK_EX);
    try {
        $state = jobsStateRead();
        $failed = array_filter($state[$part]['failed'] ?? [], static fn(array $f): bool => $now - (int)($f['last'] ?? 0) < 86400);
        foreach ($ran as $job => $error) {
            if ($error === null) { unset($failed[$job]); continue; }
            $failed[$job] = ['times' => (int)($failed[$job]['times'] ?? 0) + 1, 'last' => $now, 'error' => mb_substr($error, 0, 300)];
        }
        $state[$part] = ['at' => $now, 'failed' => $failed];
        stateFileWrite(jobsStateFile(), $state);
    } finally {
        if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
    }
    return array_filter($ran, 'is_string') === [];
}

function jobsLabel(string $job): string { return langHas('api.jobs.job_' . $job) ? __('api.jobs.job_' . $job) : $job; }

function jobsProblems(?int $now = null): array {
    $now ??= time();
    $state = jobsStateRead();
    $at = (int)($state['tick']['at'] ?? 0);
    $out = [];
    if ($at === 0) $out[] = __('api.jobs.never');
    elseif ($now - $at > JOBS_LATE_AFTER) $out[] = __('api.jobs.late', ['age' => formatUptime($now - $at)]);
    foreach ($state as $part) {
        foreach ($part['failed'] ?? [] as $job => $f) {
            if ($job === 'schema') continue;
            if ((int)$f['times'] >= JOBS_FAILS_TOLD) $out[] = __('api.jobs.failing', ['job' => jobsLabel((string)$job), 'times' => (int)$f['times'], 'error' => (string)$f['error']]);
        }
    }
    return $out;
}

function upkeepProblems(array $cfg): array {
    $p = schemaProblem($cfg);
    $out = [];
    if ($p !== null) {
        $about = ['have' => $p['have'], 'want' => $p['want'], 'error' => (string)$p['error']];
        $out[] = $p['error'] === null ? __('api.jobs.schema_waits', $about) : __('api.jobs.schema_failed', $about);
    }
    $held = imagesSweepHeld($cfg);
    if ($held !== null) $out[] = __('api.jobs.images_held', ['n' => $held['n'], 'of' => $held['of']]);
    $mail = mailProblem();
    if ($mail !== null) $out[] = $mail;
    return array_merge($out, jobsProblems());
}
