<?php
function metaOrderSelectors(): array {
    return ['oldest', 'newest', 'seeders', 'seen', 'completed', 'random'];
}

function metaOrderModes(): array {
    return array_merge(metaOrderSelectors(), ['mix']);
}

function metaOrderMixKeys(): array {
    return array_merge(['whitelist'], metaOrderSelectors());
}

function metaOrderDefaultMix(): array {
    return ['whitelist' => 0, 'oldest' => 0, 'newest' => 15, 'seeders' => 70,
            'seen' => 0, 'completed' => 0, 'random' => 15];
}

function metaOrderModeLabels(): array {
    return [
        'oldest'    => __('settings.meta_mode_oldest'),
        'newest'    => __('settings.meta_mode_newest'),
        'seeders'   => __('settings.meta_mode_seeders'),
        'seen'      => __('settings.meta_mode_seen'),
        'completed' => __('settings.meta_mode_completed'),
        'random'    => __('settings.meta_mode_random'),
        'mix'       => __('settings.meta_mode_mix'),
    ];
}

function metaOrderShareLabels(): array {
    return [
        'whitelist' => __('settings.meta_share_whitelist'),
        'seeders'   => __('settings.meta_share_seeders'),
        'newest'    => __('settings.meta_share_newest'),
        'seen'      => __('settings.meta_share_seen'),
        'completed' => __('settings.meta_share_completed'),
        'random'    => __('settings.meta_mode_random'),
        'oldest'    => __('settings.meta_share_oldest'),
    ];
}

function metaOrderIndexes(): array {
    return [
        'oldest'    => 'idx_index_meta',
        'newest'    => 'idx_index_meta',
        'seeders'   => 'idx_index_meta_seed',
        'seen'      => 'idx_index_meta_seen',
        'completed' => 'idx_index_meta_completed',
        'random'    => null,
        'whitelist' => null,
    ];
}

/** @return array{0:string,1:array<string,int>} */
function metaOrderNormalise(string $mode, array $shares): array {
    $mode = strtolower(trim($mode));
    if (!in_array($mode, metaOrderModes(), true)) $mode = 'oldest';

    $names = metaOrderMixKeys();
    $sh = [];
    foreach ($names as $nm) {
        $raw = $shares[$nm] ?? 0;
        $sh[$nm] = is_numeric($raw) ? max(0, min(100, (int)$raw)) : 0;
    }
    $sum = array_sum($sh);
    if ($sum <= 0) return [$mode, metaOrderDefaultMix()];
    if ($sum === 100) return [$mode, $sh];

    $scaled = [];
    foreach ($names as $nm) $scaled[$nm] = (int)floor($sh[$nm] * 100 / $sum);
    $rest = 100 - array_sum($scaled);
    $biggest = $names[0];
    foreach ($names as $nm) if ($scaled[$nm] > $scaled[$biggest]) $biggest = $nm;
    $scaled[$biggest] += $rest;
    $out = [];
    foreach ($names as $nm) $out[$nm] = $scaled[$nm];
    return [$mode, $out];
}

/** @return array<string,bool> */
function metaOrderAvailable(PDO $db): array {
    $have = [];
    try {
        $st = $db->prepare("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'index_hashes'");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $n) $have[(string)$n] = true;
    } catch (\Throwable $e) {
        return array_fill_keys(metaOrderMixKeys(), true);
    }
    $out = [];
    foreach (metaOrderIndexes() as $sel => $idx) $out[$sel] = ($idx === null) || isset($have[$idx]);
    return $out;
}
