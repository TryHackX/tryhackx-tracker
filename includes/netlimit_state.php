<?php

function netlimitStateFile(): string     { return __DIR__ . '/../config/net_state.json'; }
function netlimitStateLockFile(): string { return __DIR__ . '/../config/net_state.lock'; }

function netlimitStateDefaults(): array {
    return [
        'live'          => ['ts' => 0, 'counters' => [], 'egress' => [], 'pps' => [], 'epps' => []],
        'sample'        => ['ts' => 0, 'counters' => []],
        'auto'          => ['over' => 0, 'under' => 0, 'last_move_at' => 0, 'last_move' => null, 'note' => ''],
        'panic'         => ['until' => 0, 'restore_pps' => 0, 'restore_enabled' => 0, 'restore_mode' => ''],
        'status'        => null, 'status_at' => 0,
        'manual_rules'  => null, 'manual_at' => 0,
        'last_error'    => null, 'last_error_at' => 0, 'last_ok_at' => 0,
        'apply_error'   => null,
        'persist_deferred' => false, 'unpersist_deferred' => false,
        'loaded_boxes'  => '', 'guard_at' => 0, 'guard_mailed' => false,
        'last_apply_at' => 0, 'last_apply_pps' => 0, 'last_apply_source' => '',
        'last_prune_at' => 0, 'last_tick_at' => 0,
        'tcp_prev'      => null, 'tcp_retrans_now' => null,
    ];
}

function netlimitStateRead(): array {
    $f = netlimitStateFile();
    $data = [];
    if (is_file($f)) {
        $raw = @file_get_contents($f);
        $data = $raw ? (json_decode($raw, true) ?: []) : [];
    }
    return array_replace_recursive(netlimitStateDefaults(), is_array($data) ? $data : []);
}

function netlimitStateUpdate(callable $fn): array {
    $lockH = @fopen(netlimitStateLockFile(), 'c');
    if ($lockH) @flock($lockH, LOCK_EX);
    try {
        $state = netlimitStateRead();
        $r = $fn($state);
        if ($r !== false) {
            stateFileWrite(netlimitStateFile(), $state);
        }
        return $state;
    } finally {
        if ($lockH) { @flock($lockH, LOCK_UN); @fclose($lockH); }
    }
}
