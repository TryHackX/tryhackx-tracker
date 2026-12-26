<?php

function indexScrapeMany(PDO $db, array $cfg, array $rows, float $budget = WL_SCRAPE_BULK_BUDGET): array {
    $out = ['scraped' => 0, 'requests' => 0, 'failed' => 0, 'processed' => 0, 'truncated' => false, 'last_id' => null, 'error' => null];
    $base = trim((string)($cfg['whitelist_scrape_url'] ?? ''));
    if ($base === '' || !preg_match('#^https?://#i', $base)) { $out['error'] = __('api.wl.scrape_url_missing'); return $out; }
    $items = [];
    foreach ($rows as $r) { $h = strtolower((string)($r['info_hash'] ?? '')); if (isValidInfoHash($h)) $items[] = $h; }
    if (!$items) return $out;
    $deadline = microtime(true) + max(1.0, $budget);
    $sep = str_contains($base, '?') ? '&' : '?';
    foreach (array_chunk($items, WL_SCRAPE_BATCH) as $batch) {
        if (microtime(true) >= $deadline) { $out['truncated'] = true; break; }
        $qs = [];
        foreach ($batch as $h) $qs[] = 'info_hash=' . rawurlencode(hex2bin($h));
        $out['requests']++; $out['processed'] += count($batch); $out['last_id'] = $batch[count($batch) - 1];
        $body = whitelistHttpGet($base . $sep . implode('&', $qs), 4);
        $files = $body !== null ? parseScrapeReply($body) : null;
        if ($files === null) {
            $out['failed']++;
            if ($out['scraped'] === 0 && $out['failed'] >= 2) { $out['error'] = __('api.index.tracker_no_answer_2'); break; }
            continue;
        }
        $db->beginTransaction();
        try {
            $counts = [];
            foreach ($batch as $h) $counts[$h] = $files[$h] ?? ['seeders' => 0, 'leechers' => 0, 'completed' => 0];
            indexSwarmStore($db, $counts);
            $db->commit();
            $out['scraped'] += count($counts);
        } catch (\Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
    if ($out['error'] === null && $out['requests'] > 0 && $out['scraped'] === 0 && $out['failed'] === $out['requests']) $out['error'] = __('api.index.tracker_no_answer_2');
    return $out;
}

function indexScrapeOne(PDO $db, array $cfg, string $hash): ?array {
    $hash = strtolower(trim($hash));
    $f = scrapeOpenTracker($db, $cfg, ['info_hash' => $hash], true);
    if ($f !== null) indexSwarmStore($db, [$hash => $f]);
    return $f;
}

function indexSwarmStore(PDO $db, array $counts): void {
    $st = $db->prepare("UPDATE index_hashes SET last_seeders = ?, last_leechers = ?, last_completed = ?, peak_seeders = GREATEST(peak_seeders, ?) WHERE info_hash = ?");
    foreach ($counts as $hash => $f) $st->execute([$f['seeders'], $f['leechers'], $f['completed'], $f['seeders'], $hash]);
    indexCatalogSync($db, array_keys($counts), false);
}
