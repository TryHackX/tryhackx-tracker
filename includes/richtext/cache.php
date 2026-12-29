<?php

const RICHTEXT_CACHE_MIN_CHARS = 20000;
const RICHTEXT_CACHE_KEEP_DAYS = 14;
const RICHTEXT_CACHE_MAX_ROWS = 3000;

function richtextCacheKey(string $text, string $format, array $cfg, bool $signedIn): string {
    $keep = [];
    foreach ($cfg as $k => $v) {
        if (is_scalar($v) && preg_match('/^(?:rt_|link_|site_url$|shout_emoji|icon_|fa_)/', (string)$k)) $keep[(string)$k] = (string)$v;
    }
    ksort($keep);
    return hash('sha256', implode("\n", [TRACKER_VERSION, $format, langCurrent(),
                                          $signedIn ? '1' : '0', richtextMagnetCan($cfg) ? '1' : '0', json_encode($keep), $text]));
}

function richtextRenderCached(PDO $db, ?string $text, string $format, array $cfg, bool $signedIn): string {
    $text = (string)$text;
    if (strlen($text) < RICHTEXT_CACHE_MIN_CHARS) return richtextRender($text, $format, $cfg, $signedIn);
    $key = richtextCacheKey($text, $format, $cfg, $signedIn);
    try {
        $st = $db->prepare("SELECT html, used_at < NOW() - INTERVAL 1 DAY AS old FROM render_cache WHERE k = ?");
        $st->execute([$key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $html = $row ? @gzinflate((string)$row['html']) : false;
        if (is_string($html)) {
            if ((int)$row['old'] === 1) $db->prepare("UPDATE render_cache SET used_at = NOW() WHERE k = ?")->execute([$key]);
            return $html;
        }
    } catch (\Throwable $e) {
        return richtextRender($text, $format, $cfg, $signedIn);
    }
    $html = richtextRender($text, $format, $cfg, $signedIn);
    try {
        $db->prepare("INSERT INTO render_cache (k, html, used_at) VALUES (?, ?, NOW())
                      ON DUPLICATE KEY UPDATE html = VALUES(html), used_at = NOW()")->execute([$key, gzdeflate($html, 6)]);
    } catch (\Throwable $e) {
        error_log('[richtext] a long description was not stored in the render cache: ' . $e->getMessage());
    }
    return $html;
}

function richtextCachePrune(PDO $db): int {
    try {
        $gone = (int)$db->exec("DELETE FROM render_cache WHERE used_at < NOW() - INTERVAL " . RICHTEXT_CACHE_KEEP_DAYS . " DAY");
        $limit = (int)$db->query("SELECT COUNT(*) FROM render_cache")->fetchColumn() - RICHTEXT_CACHE_MAX_ROWS;
        if ($limit > 0) $gone += (int)$db->exec("DELETE FROM render_cache ORDER BY used_at ASC LIMIT " . $limit);
        return $gone;
    } catch (\Throwable $e) {
        error_log('[richtext] the render cache was not pruned: ' . $e->getMessage());
        return 0;
    }
}
