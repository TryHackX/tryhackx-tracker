<?php

function stateFileWrite(string $file, array $state): bool {
    if (rateLimitWrite($file, $state)) return true;
    error_log('[state] ' . basename($file) . ' could not be written, so it says what it said before');
    return false;
}

function answerFile(string $name): string { return __DIR__ . '/../config/' . $name . '_cache.json'; }

function answerLocked(string $name, callable $work): void {
    $h = @fopen(__DIR__ . '/../config/' . $name . '_cache.lock', 'c');
    if ($h) @flock($h, LOCK_EX);
    try { $work(answerFile($name), json_decode((string)@file_get_contents(answerFile($name)), true) ?: []); }
    finally { if ($h) { @flock($h, LOCK_UN); @fclose($h); } }
}

function answerKept(string $name, string $about, int $ttl, callable $ask, bool $fresh = false, ?int $now = null): array {
    $now ??= time();
    $kept = $fresh ? [] : (json_decode((string)@file_get_contents(answerFile($name)), true) ?: []);
    $age = $now - (int)($kept['at'] ?? 0);
    if (isset($kept['v']) && ($kept['about'] ?? '') === $about && $age >= 0 && $age < $ttl) return ['cached' => true] + (array)$kept['v'];
    $began = microtime(true);
    $v = $ask();
    if (!empty($v['ok'])) answerLocked($name, static function (string $file, array $kept) use ($v, $about, $now, $began): void {
        if ((float)($kept['asked'] ?? 0) < $began) rateLimitWrite($file, ['at' => $now, 'asked' => $began, 'about' => $about, 'v' => $v]);
    });
    return ['cached' => false] + $v;
}

const HELPER_STATUS_TTL = 30;

function answerForget(string $name): void {
    answerLocked($name, static function (string $file): void {
        if (!rateLimitWrite($file, ['asked' => microtime(true)])) @unlink($file);
    });
}
