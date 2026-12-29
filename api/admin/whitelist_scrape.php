<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
if ($id < 1) {
    jsonResponse(['error' => __('api.common.invalid_id')], 400);
}

$stmt = $db->prepare("SELECT id, info_hash, scrape_seeders, scrape_leechers, scrape_completed, scraped_at FROM whitelist WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch();
if (!$row) {
    jsonResponse(['error' => __('api.common.not_found')], 404);
}

$scrape = null;
try {
    $scrape = scrapeOpenTracker($db, $cfg, $row, true);
} catch (\Throwable $e) {
    $scrape = null;
}

if (!$scrape) {
    $error = trim((string)($cfg['whitelist_scrape_url'] ?? '')) === '' ? __('api.wl.scrape_url_missing') : __('api.index.tracker_no_answer_2');
    jsonResponse(['success' => false, 'scrape' => null, 'error' => $error]);
}

jsonResponse(['success' => true, 'scrape' => $scrape]);
