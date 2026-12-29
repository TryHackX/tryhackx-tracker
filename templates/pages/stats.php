<?php
if (($cfg['tracker_stats_enabled'] ?? '0') !== '1' || !userCan($db, $cfg, 'stats.view')) {
    pageRedirect($baseUrl);
    return;
}

$cacheData = readTrackerStatsCache();
$hasCache = $cacheData !== null;
$clock = trackerStatsClock($cfg, $cacheData, false);
$interval = $clock['every'];
$isCacheFresh = !$clock['old'];
$remainingSeconds = $clock['left'];
$isSilent = $hasCache && trackerStatsFailed($cacheData);
$showLoader = !$hasCache;

$torrents = $hasCache ? (int)$cacheData['torrents'] : 0;
$seeds = $hasCache ? (int)$cacheData['seeds'] : 0;
$leechers = $hasCache ? (int)$cacheData['leechers'] : 0;
$completed = $hasCache ? (int)$cacheData['completed'] : 0;
$peers = $hasCache ? (int)$cacheData['peers'] : 0;

$totalPeers = $peers ?: 1;
$seedPct = round(($seeds / $totalPeers) * 100);
$leechPct = round(($leechers / $totalPeers) * 100);

$peerLabelStyle = $cfg['tracker_stats_peer_label_style'] ?? 'percent';
if (!in_array($peerLabelStyle, ['percent', 'absolute', 'peers_card'], true)) {
    $peerLabelStyle = 'percent';
}
$peersFmt = langNumber($peers);
$seedsFmt = langNumber($seeds);
$leechFmt = langNumber($leechers);
if ($peerLabelStyle === 'percent') {
    $subSeeds = _h('stats.sub_pct', ['pct' => $seedPct]);
    $subLeech = _h('stats.sub_pct', ['pct' => $leechPct]);
} else {
    $subSeeds = _h('stats.sub_abs', ['peers' => $peersFmt]);
    $subLeech = _h('stats.sub_abs', ['peers' => $peersFmt]);
}
$subPeers = __('stats.sub_peers', ['leechers' => $leechFmt, 'seeds' => $seedsFmt]);

$uptimeString = $hasCache ? $cacheData['uptime_string'] : '0 sec';
$trackerId = $hasCache ? $cacheData['tracker_id'] : 'N/A';

$tcpAccept = $hasCache ? (int)$cacheData['connections']['tcp']['accept'] : 0;
$tcpAnnounce = $hasCache ? (int)$cacheData['connections']['tcp']['announce'] : 0;
$tcpScrape = $hasCache ? (int)$cacheData['connections']['tcp']['scrape'] : 0;
$livesyncCount = $hasCache ? (int)$cacheData['connections']['livesync'] : 0;

$udpConnect = $hasCache ? (int)$cacheData['connections']['udp']['connect'] : 0;
$udpAnnounce = $hasCache ? (int)$cacheData['connections']['udp']['announce'] : 0;
$udpScrape = $hasCache ? (int)$cacheData['connections']['udp']['scrape'] : 0;
$udpMismatch = $hasCache ? (int)$cacheData['connections']['udp']['mismatch'] : 0;

$udpCount = $udpConnect + $udpAnnounce + $udpScrape;
$tcpCount = $tcpAccept + $tcpAnnounce + $tcpScrape;
$totalConns = ($udpCount + $tcpCount) ?: 1;
$udpPct = round(($udpCount / $totalConns) * 100);
$tcpPct = 100 - $udpPct;
?>

<?php $renderedAt = $hasCache ? (int)($cacheData['fetched_at'] ?? 0) : 0; ?>
<div id="stats-page-container" class="stats-page-container"
     data-interval="<?= $interval ?>"
     data-peer-label-style="<?= sanitize($peerLabelStyle) ?>"
     data-has-cache="<?= $hasCache ? '1' : '0' ?>" data-wait="<?= trackerStatsTimeout($cfg) + 35 ?>"
     data-cache-fresh="<?= $isCacheFresh ? '1' : '0' ?>"
     data-remaining-seconds="<?= $remainingSeconds ?>"
     data-failed="<?= $isSilent ? '1' : '0' ?>" data-late="<?= $hasCache && $clock['late'] ? '1' : '0' ?>"
     data-fetched-at="<?= $renderedAt ?>">
    <div class="stats-header">
        <h1><?= _h('stats.h1') ?></h1>
        <p class="stats-subtitle"><?= _h('stats.subtitle') ?></p>

        <?php
        $badgeClass = !$hasCache ? 'hidden' : ($isSilent ? 'warn' : ($isCacheFresh ? '' : 'syncing'));
        $beaconText = $isSilent ? 'js.app.stats_silent' : ($hasCache && !$isCacheFresh ? 'stats.beacon_sync' : 'stats.beacon_live');
        ?>
        <div class="stats-state">
            <div id="stats-live-badge" class="stats-live-badge <?= $badgeClass ?>">
                <span class="pulse-dot"></span>
                <span id="stats-beacon-text"><?= _h($beaconText) ?></span>
            </div>
            <small id="stats-hour" class="stats-hour"></small>
        </div>
    </div>

    <div id="stats-loader" class="stats-loader-container <?= $showLoader ? '' : 'hidden' ?>">
        <div class="loader-graphic">
            <div class="spinner-ring"></div>
            <div class="spinner-ring-inner"></div>
            <div class="loader-core"></div>
        </div>
        <div class="loader-text-wrap">
            <h2 id="stats-loader-title"><?= _h('stats.loader_title') ?></h2>
            <p id="stats-loader-subtitle"><?= _h('stats.loader_sub') ?></p>
        </div>
        
        <div class="skeleton-grid">
            <div class="skeleton-card"></div>
            <div class="skeleton-card"></div>
            <div class="skeleton-card"></div>
            <div class="skeleton-card"></div>
            <div class="skeleton-card"></div>
            <div class="skeleton-card"></div>
            <div class="skeleton-card"></div>
            <div class="skeleton-card"></div>
        </div>
    </div>

    <div id="stats-error" class="stats-error-container hidden" role="alert">
        <div class="error-icon">
            <svg xmlns="http://www.w3.org/2000/svg" width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="var(--error)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        </div>
        <h2><?= _h('stats.error_title') ?></h2>
        <p id="stats-error-msg"><?= _h('stats.error_msg') ?></p>
        <button id="btn-stats-retry" class="btn btn-secondary"><?= _h('stats.retry') ?></button>
    </div>

    <div id="stats-dashboard" class="stats-dashboard-content <?= $showLoader ? 'hidden' : '' ?>">
        
        <div class="metrics-grid">
            <div class="metric-card card-glow-accent">
                <div class="metric-icon accent-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22c5.523 0 10-4.477 10-10S17.523 2 12 2 2 6.477 2 12s4.477 10 10 10z"/><path d="M12 6v6l4 2"/></svg>
                </div>
                <div class="metric-info">
                    <h2 class="metric-label"><?= _h('stats.m_torrents') ?></h2>
                    <div class="metric-value font-mono" id="val-torrents"><?= langNumber($torrents) ?></div>
                    <span class="metric-sub"><?= _h('stats.m_torrents_sub') ?></span>
                </div>
            </div>

            <div class="metric-card card-glow-success">
                <div class="metric-icon success-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M17 5l-5-5-5 5M2 17h20"/></svg>
                </div>
                <div class="metric-info">
                    <h2 class="metric-label"><?= _h('stats.m_seeds') ?></h2>
                    <div class="metric-value font-mono text-success" id="val-seeds"><?= $seedsFmt ?></div>
                    <span class="metric-sub" id="sub-seeds"><?= $subSeeds ?></span>
                </div>
            </div>

            <?php if ($peerLabelStyle === 'peers_card'): ?>
            <div class="metric-card card-glow-warning">
                <div class="metric-icon warning-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                </div>
                <div class="metric-info">
                    <h2 class="metric-label"><?= _h('stats.m_peers') ?></h2>
                    <div class="metric-value font-mono text-warning" id="val-peers"><?= $peersFmt ?></div>
                    <span class="metric-sub" id="sub-peers"><?= $subPeers ?></span>
                </div>
            </div>
            <?php else: ?>
            <div class="metric-card card-glow-warning">
                <div class="metric-icon warning-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22V2M17 19l-5 5-5-5M2 7h20"/></svg>
                </div>
                <div class="metric-info">
                    <h2 class="metric-label"><?= _h('stats.m_leechers') ?></h2>
                    <div class="metric-value font-mono text-warning" id="val-leechers"><?= $leechFmt ?></div>
                    <span class="metric-sub" id="sub-leechers"><?= $subLeech ?></span>
                </div>
            </div>
            <?php endif; ?>

            <div class="metric-card card-glow-link">
                <div class="metric-icon link-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                </div>
                <div class="metric-info">
                    <h2 class="metric-label"><?= _h('stats.m_completed') ?></h2>
                    <div class="metric-value font-mono text-info" id="val-completed"><?= langNumber($completed) ?></div>
                    <span class="metric-sub"><?= _h('stats.m_completed_sub') ?></span>
                </div>
            </div>
        </div>

        <?php if (statsTimelineVisible($db, $cfg)): ?>
        <div class="card tl-card">
            <h3 class="card-title font-mono"><i class="bi bi-graph-up"></i> <?= _h('stats.tl_title') ?></h3>
            <p class="text-muted" style="font-size:0.8rem;margin:-0.25rem 0 0.75rem;"><?= _h('stats.tl_note', ['sec' => (int)statsTimelineInterval($cfg)]) ?></p>
            <div id="stats-timeline"<?= statsTimelineMountAttrs($cfg) ?>></div>
        </div>
        <?php endif; ?>

        <div class="dashboard-row">
            <div class="card flex-1">
                <h3 class="card-title font-mono"><i class="bi bi-cpu"></i> <?= _h('stats.sys_title') ?></h3>
                
                <table class="stats-table">
                    <tr>
                        <td><?= _h('stats.uptime') ?></td>
                        <td id="val-uptime" class="font-mono text-white"><?= sanitize($uptimeString) ?></td>
                    </tr>
                    <tr<?= ($hasCache && $trackerId === '') ? ' hidden' : '' ?>>
                        <td><?= _h('stats.tracker_id') ?></td>
                        <td id="val-tracker-id" class="font-mono"><?= sanitize($trackerId) ?></td>
                    </tr>
                    <tr<?= ($hasCache && trim((string)$cacheData['version']) === '') ? ' hidden' : '' ?>>
                        <td><?= _h('stats.version_check') ?></td>
                        <td id="val-version">
                            <?php if ($hasCache): ?>
                                <?php if (str_starts_with($cacheData['version'], 'http')): ?>
                                    <a href="<?= sanitize($cacheData['version']) ?>" target="_blank" class="status-link font-mono" style="font-size:0.75rem;"><?= _h('stats.git_commit') ?> <i class="bi bi-box-arrow-up-right"></i></a>
                                <?php else: ?>
                                    <?= sanitize($cacheData['version']) ?>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted"><?= _h('stats.analyzing') ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td><?= _h('stats.sync_loop') ?></td>
                        <td class="pos-relative">
                            <div class="countdown-bar-wrap">
                                <?php
                                $barClass = $isCacheFresh ? '' : 'syncing';
                                $barWidth = $isCacheFresh ? (($remainingSeconds / $interval) * 100) : 100;
                                $countdownTextStr = $isCacheFresh
                                    ? _h('js.app.next_update_in', ['n' => $remainingSeconds])
                                    : _h('stats.beacon_sync');
                                ?>
                                <div id="countdown-bar" class="countdown-bar <?= $barClass ?>" style="width: <?= $barWidth ?>%"></div>
                            </div>
                            <small class="text-muted" id="countdown-text"><?= $countdownTextStr ?></small>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="card flex-1">
                <h3 class="card-title font-mono"><i class="bi bi-hdd-network"></i> <?= _h('stats.proto_title') ?></h3>
                <p class="text-muted" style="font-size:0.8rem;margin:-0.25rem 0 0.75rem;"><?= _h('stats.proto_note') ?></p>
                <div class="swarm-bar-chart">
                    <div class="swarm-bar-labels">
                        <span><i class="swarm-key bar-udp"></i> UDP (<strong id="val-udp-pct"><?= $udpPct ?>%</strong>)</span>
                        <span><i class="swarm-key bar-tcp"></i> TCP (<strong id="val-tcp-pct"><?= $tcpPct ?>%</strong>)</span>
                    </div>
                    <div class="swarm-bar-visual">
                        <div id="bar-udp" class="bar-segment bar-udp" style="width: <?= $udpPct ?>%"></div>
                        <div id="bar-tcp" class="bar-segment bar-tcp" style="width: <?= $tcpPct ?>%"></div>
                    </div>
                </div>

                <div class="protocol-splits">
                    <div class="split-col">
                        <span class="protocol-title text-info"><?= _h('stats.udp_sockets') ?></span>
                        <div class="split-item">
                            <span><?= _h('stats.connects') ?></span>
                            <span class="font-mono text-white" id="val-udp-connect"><?= langNumber($udpConnect) ?></span>
                        </div>
                        <div class="split-item">
                            <span><?= _h('stats.announces') ?></span>
                            <span class="font-mono text-white" id="val-udp-announce"><?= langNumber($udpAnnounce) ?></span>
                        </div>
                        <div class="split-item">
                            <span><?= _h('stats.scrapes') ?></span>
                            <span class="font-mono text-white" id="val-udp-scrape"><?= langNumber($udpScrape) ?></span>
                        </div>
                        <div class="split-item">
                            <span><?= _h('stats.mismatches') ?></span>
                            <span class="font-mono text-warning" id="val-udp-mismatch"><?= langNumber($udpMismatch) ?></span>
                        </div>
                    </div>
                    
                    <div class="split-col">
                        <span class="protocol-title text-accent"><?= _h('stats.tcp_sockets') ?></span>
                        <div class="split-item">
                            <span><?= _h('stats.accepts') ?></span>
                            <span class="font-mono text-white" id="val-tcp-accept"><?= langNumber($tcpAccept) ?></span>
                        </div>
                        <div class="split-item">
                            <span><?= _h('stats.announces') ?></span>
                            <span class="font-mono text-white" id="val-tcp-announce"><?= langNumber($tcpAnnounce) ?></span>
                        </div>
                        <div class="split-item">
                            <span><?= _h('stats.scrapes') ?></span>
                            <span class="font-mono text-white" id="val-tcp-scrape"><?= langNumber($tcpScrape) ?></span>
                        </div>
                        <div class="split-item">
                            <span><?= _h('stats.live_syncs') ?></span>
                            <span class="font-mono text-success" id="val-tcp-sync"><?= langNumber($livesyncCount) ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card">
            <h3 class="card-title font-mono"><i class="bi bi-bar-chart-steps"></i> <?= _h('stats.heat_title') ?></h3>
            <p class="text-muted" style="font-size:0.8rem;margin-bottom:1rem;"><?= _h('stats.heat_note') ?></p>
            
            <div id="renew-heatmap" class="renew-heatmap">
                <?php if ($hasCache && !empty($cacheData['renew_intervals'])): ?>
                    <?php
                        $intervals = $cacheData['renew_intervals'];
                        $maxCount = max(array_column($intervals, 'count')) ?: 1;
                        foreach ($intervals as $item):
                            $level = 0;
                            $ratio = $item['count'] / $maxCount;
                            if ($item['count'] > 0) {
                                if ($ratio < 0.1) $level = 1;
                                elseif ($ratio < 0.4) $level = 2;
                                elseif ($ratio < 0.75) $level = 3;
                                else $level = 4;
                            }
                            $rawLabel = trim((string)$item['interval']);
                            $label = sanitize($rawLabel);
                            $countFormatted = langNumber((int)$item['count']);
                            $tooltipText = _h('js.app.interval_tooltip', ['interval' => $rawLabel, 'count' => $countFormatted]);
                    ?>
                        <div class="heat-block level-<?= $level ?>" role="img" aria-label="<?= $tooltipText ?>" data-tooltip="<?= $tooltipText ?>">
                            <span><?= $label ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php elseif (!$hasCache): ?>
                <?php else: ?>
                    <div class="heat-none"><?= _h('stats.heat_empty') ?></div>
                <?php endif; ?>
            </div>
            
            <div class="heatmap-legend">
                <span><?= _h('stats.legend_low') ?></span>
                <div class="legend-scale">
                    <span class="level-0"></span>
                    <span class="level-1"></span>
                    <span class="level-2"></span>
                    <span class="level-3"></span>
                    <span class="level-4"></span>
                </div>
                <span><?= _h('stats.legend_high') ?></span>
            </div>
        </div>

        <div id="debug-diagnostics-panel" class="card <?= ($hasCache && !empty($cacheData['http_errors'])) ? '' : 'hidden' ?>">
            <h3 class="card-title font-mono text-warning"><i class="bi bi-bug"></i> <?= _h('stats.http_title') ?></h3>
            <div class="transparency-table-wrap">
                <table class="transparency-table">
                    <thead>
                        <tr>
                            <th><?= _h('stats.http_status') ?></th>
                            <th><?= _h('stats.http_count') ?></th>
                            <th><?= _h('stats.http_severity') ?></th>
                        </tr>
                    </thead>
                    <tbody id="http-errors-body">
                        <?php if ($hasCache && !empty($cacheData['http_errors'])): ?>
                            <?php foreach ($cacheData['http_errors'] as $err): 
                                $code = sanitize($err['code']);
                                $count = langNumber((int)$err['count']);
                                $badgeClass = 'status-badge-sm status-badge ';
                                $severity = _h('stats.sev_low');
                                if (str_starts_with($code, '5')) {
                                    $badgeClass .= 'blocked';
                                    $severity = _h('stats.sev_critical');
                                } elseif (str_starts_with($code, '400')) {
                                    $badgeClass .= 'pending';
                                    $severity = _h('stats.sev_moderate');
                                } else {
                                    $badgeClass .= 'archived';
                                }
                            ?>
                                <tr>
                                    <td class="font-mono text-white"><?= $code ?></td>
                                    <td class="font-mono"><?= $count ?></td>
                                    <td><span class="<?= $badgeClass ?>"><?= $severity ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        
    </div>
</div>
