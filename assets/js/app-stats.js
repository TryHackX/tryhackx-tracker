(function () {
    'use strict';
    const App = window.App;
    const { escHtml } = App;

    let statsCountdownTimer = null;
    let statsPollTimer = null;
    let statsHomePollTimer = null;
    let statsInFlight = false;
    let statsHomeInFlight = false;
    let statsSyncBackoff = 0;
    let statsHomeSyncBackoff = 0;
    let statsLastRenderedAt = 0;
    let statsHomeLastRenderedAt = 0;
    let statsSyncingUiTimer = null;
    let statsHomeSyncingUiTimer = null;
    const SYNCING_UI_DEFER_MS = 400;
    let statsLoadingTexts = [
        { title: t.key('js.app.stats_load1_title'), sub: t.key('js.app.stats_load1_sub') },
        { title: t.key('js.app.stats_load2_title'), sub: t.key('js.app.stats_load2_sub') },
        { title: t.key('js.app.stats_load3_title'), sub: t.key('js.app.stats_load3_sub') },
        { title: t.key('js.app.stats_load4_title'), sub: t.key('js.app.stats_load4_sub') }
    ];
    let statsLoadingCycleIndex = 0;
    let statsLoadingCycleTimer = null;

    function syncPollDelayMs(iteration) {
        const base = 2000;
        const cap = 8000;
        return Math.min(cap, base * Math.pow(2, Math.max(0, iteration)));
    }

    function whenSeen(work) {
        if (!document.hidden) work();
        else document.addEventListener('visibilitychange', () => whenSeen(work), { once: true });
    }

    function statsHour(at) {
        const d = new Date(at * 1000), two = (n) => String(n).padStart(2, '0'), hour = two(d.getHours()) + ':' + two(d.getMinutes());
        return d.toDateString() === new Date().toDateString() ? hour : d.getFullYear() + '-' + two(d.getMonth() + 1) + '-' + two(d.getDate()) + ' ' + hour;
    }

    const STATS_STATES = { live: 'js.app.live_syncing', sync: 'js.app.syncing_swarms', silent: 'js.app.stats_silent', stuck: 'js.app.stats_stuck' };
    function statsMark(el, state) {
        if (state === 'sync' && el.classList.contains('warn')) return false;
        el.classList.toggle('syncing', state === 'sync');
        el.classList.toggle('warn', state === 'silent' || state === 'stuck');
        return true;
    }

    function initTrackerStats() {
        const statsContainer = document.getElementById('stats-page-container');
        const homeWidget = document.getElementById('home-stats-widget');

        if (statsContainer) {
            const hasCache = statsContainer.dataset.hasCache === '1';
            const cacheFresh = statsContainer.dataset.cacheFresh === '1';
            const remainingSeconds = parseInt(statsContainer.dataset.remainingSeconds || '0');
            statsLastRenderedAt = parseInt(statsContainer.dataset.fetchedAt || '0') || 0;

            if (hasCache) {
                stopStatsLoadingAnimation();
                document.getElementById('stats-loader')?.classList.add('hidden');
                document.getElementById('stats-error')?.classList.add('hidden');
                document.getElementById('stats-dashboard')?.classList.remove('hidden');
                statsSay(statsContainer.dataset.failed === '1' ? 'silent' : (cacheFresh ? 'live' : 'sync'), { late: statsContainer.dataset.late === '1' });
                if (cacheFresh) {
                    startStatsCountdown(Math.max(1, remainingSeconds));
                } else {
                    loadStatsFull();
                }
            } else {
                startStatsLoadingAnimation();
                loadStatsFull(true, true);
            }

            const retryBtn = document.getElementById('btn-stats-retry');
            if (retryBtn) {
                retryBtn.addEventListener('click', () => {
                    statsLoader();
                    statsSyncBackoff = 0;
                    loadStatsFull(true, true);
                });
            }
        } else if (homeWidget) {
            const hasCache = homeWidget.dataset.hasCache === '1';
            const cacheFresh = homeWidget.dataset.cacheFresh === '1';
            const remainingSeconds = parseInt(homeWidget.dataset.remainingSeconds || '0');
            statsHomeLastRenderedAt = parseInt(homeWidget.dataset.fetchedAt || '0') || 0;

            homeStatsSay(homeWidget.dataset.failed === '1' ? 'silent' : (cacheFresh ? 'live' : 'sync'));
            if (!hasCache || !cacheFresh) loadStatsHome(!hasCache);
            else homeStatsLater(Math.max(1, remainingSeconds) * 1000);
        }
    }

    function statsLoader() {
        document.getElementById('stats-error')?.classList.add('hidden');
        document.getElementById('stats-loader')?.classList.remove('hidden');
        startStatsLoadingAnimation();
    }

    function startStatsLoadingAnimation() {
        clearInterval(statsLoadingCycleTimer);
        statsLoadingCycleIndex = 0;
        const titleEl = document.getElementById('stats-loader-title');
        const subEl = document.getElementById('stats-loader-subtitle');
        
        if (titleEl && subEl) {
            titleEl.textContent = statsLoadingTexts[0].title;
            subEl.textContent = statsLoadingTexts[0].sub;
            
            statsLoadingCycleTimer = setInterval(() => {
                statsLoadingCycleIndex = (statsLoadingCycleIndex + 1) % statsLoadingTexts.length;
                titleEl.style.opacity = 0;
                subEl.style.opacity = 0;
                
                setTimeout(() => {
                    titleEl.textContent = statsLoadingTexts[statsLoadingCycleIndex].title;
                    subEl.textContent = statsLoadingTexts[statsLoadingCycleIndex].sub;
                    titleEl.style.opacity = 1;
                    subEl.style.opacity = 1;
                }, 300);
            }, 2200);
        }
    }

    function stopStatsLoadingAnimation() {
        clearInterval(statsLoadingCycleTimer);
    }

    function statsSay(state, answer = {}) {
        const badge = document.getElementById('stats-live-badge'), hour = document.getElementById('stats-hour');
        badge.classList.remove('hidden');
        badge.title = answer.last_fetch_error || '';
        if (statsMark(badge, state)) document.getElementById('stats-beacon-text').textContent = t.key(STATS_STATES[state]);
        const warned = badge.classList.contains('warn');
        hour.textContent = t.key('js.app.stats_as_of', { time: statsHour(statsLastRenderedAt) });
        if (warned || answer.late !== undefined) hour.classList.toggle('warn', warned || answer.late);
    }

    function statsBarSyncing() {
        const bar = document.getElementById('countdown-bar'), text = document.getElementById('countdown-text');
        if (bar) {
            bar.style.transition = 'none';
            bar.style.width = '100%';
            bar.classList.add('syncing');
        }
        if (text) text.textContent = t.key('js.app.syncing_swarms');
    }

    function statsLater(ms, forceSync = false) {
        clearTimeout(statsPollTimer);
        statsPollTimer = setTimeout(() => whenSeen(() => {
            if (!statsLastRenderedAt) statsLoader();
            loadStatsFull(forceSync);
        }), ms);
    }

    async function loadStatsFull(forceSync = false, isFirstLoad = false) {
        const container = document.getElementById('stats-page-container');
        if (!container || statsInFlight) return;

        clearInterval(statsCountdownTimer);
        clearTimeout(statsPollTimer);
        clearTimeout(statsSyncingUiTimer);

        statsSyncingUiTimer = setTimeout(() => {
            statsBarSyncing();
            if (statsLastRenderedAt) statsSay('sync');
        }, SYNCING_UI_DEFER_MS);

        const fetchStartTime = Date.now();
        const url = APP_BASE + 'api.php?endpoint=tracker_stats&source=stats' + (forceSync ? '' : '&stale_ok=1');
        statsInFlight = true;
        let json = null, denied = false;
        try {
            const res = await siteFetch(url, {}, Number(container.dataset.wait) || undefined);
            denied = res.status === 403;
            json = await res.json();
        } catch (e) { }
        statsInFlight = false;
        clearTimeout(statsSyncingUiTimer);

        const minLoadingMs = json && json.min_loading_ms !== undefined ? parseInt(json.min_loading_ms) : 1000;
        setTimeout(() => {
            stopStatsLoadingAnimation();
            const coming = json && (json.syncing_in_background || json.sync_required);
            if (!json || !json.success) {
                if (coming) { statsLater(syncPollDelayMs(statsSyncBackoff++), json.sync_required); return; }
                if (statsLastRenderedAt && !denied) statsSay('stuck');
                else showStatsError((json && json.error) || t.key(json ? 'js.app.stats_server_error' : 'js.app.stats_net_error'));
                statsLater(10000);
                return;
            }

            document.getElementById('stats-loader').classList.add('hidden');
            document.getElementById('stats-error').classList.add('hidden');
            document.getElementById('stats-dashboard').classList.remove('hidden');
            renderStatsDashboard(json);
            statsSay(json.fetch_error ? 'silent' : (coming ? 'sync' : 'live'), json);
            if (coming) statsBarSyncing();
            if (json.syncing_in_background) {
                statsLater(syncPollDelayMs(statsSyncBackoff++));
                return;
            }
            statsSyncBackoff = 0;
            if (json.sync_required) loadStatsFull(true);
            else startStatsCountdown(json.remaining_seconds);
        }, isFirstLoad ? Math.max(0, minLoadingMs - (Date.now() - fetchStartTime)) : 0);
    }

    function showStatsError(msg) {
        document.getElementById('stats-loader').classList.add('hidden');
        document.getElementById('stats-dashboard').classList.add('hidden');
        document.getElementById('stats-live-badge')?.classList.add('hidden');
        
        const bar = document.getElementById('countdown-bar');
        if (bar) {
            bar.classList.remove('syncing');
            bar.style.width = '0%';
        }
        
        const errEl = document.getElementById('stats-error');
        const msgEl = document.getElementById('stats-error-msg');
        if (errEl && msgEl) {
            msgEl.textContent = msg;
            errEl.classList.remove('hidden');
        }
    }

    function renderStatsDashboard(res) {
        const at = parseInt(res.fetched_at || 0) || 0;
        if (at > 0 && at === statsLastRenderedAt) {
            return;
        }
        if (at > 0) statsLastRenderedAt = at;

        const container = document.getElementById('stats-page-container');
        const peerStyle = (container && container.dataset.peerLabelStyle) || 'percent';

        animateNumber('val-torrents', res.torrents);
        animateNumber('val-seeds', res.seeds);
        animateNumber('val-completed', res.completed);
        if (document.getElementById('val-leechers')) animateNumber('val-leechers', res.leechers);
        if (document.getElementById('val-peers')) animateNumber('val-peers', res.peers);

        const totalPeers = res.peers || 1;
        const seedPct = Math.round((res.seeds / totalPeers) * 100);
        const leechPct = Math.round((res.leechers / totalPeers) * 100);
        const peersFmt = t.num(Number(res.peers));
        const seedsFmt = t.num(Number(res.seeds));
        const leechFmt = t.num(Number(res.leechers));

        const subSeedsEl = document.getElementById('sub-seeds');
        const subLeechEl = document.getElementById('sub-leechers');
        const subPeersEl = document.getElementById('sub-peers');
        if (peerStyle === 'percent') {
            if (subSeedsEl) subSeedsEl.textContent = t.key('js.app.pct_of_total_peers', {pct: seedPct});
            if (subLeechEl) subLeechEl.textContent = t.key('js.app.pct_of_total_peers', {pct: leechPct});
        } else {
            if (subSeedsEl) subSeedsEl.textContent = t.key('js.app.of_peers', {peers: peersFmt});
            if (subLeechEl) subLeechEl.textContent = t.key('js.app.of_peers', {peers: peersFmt});
        }
        if (subPeersEl) subPeersEl.textContent = t.key('js.app.leech_seed_summary', {leechers: leechFmt, seeds: seedsFmt});
        
        document.getElementById('val-uptime').textContent = res.uptime_string;
        const trackerIdEl = document.getElementById('val-tracker-id');
        trackerIdEl.textContent = res.tracker_id || t.key('js.app.na');
        trackerIdEl.closest('tr').hidden = !res.tracker_id;

        const versionEl = document.getElementById('val-version');
        versionEl.closest('tr').hidden = !res.version;
        // The tracker's answer is not trusted: an address in it is a link only when it is http or https.
        versionEl.textContent = '';
        if (res.version && /^https?:\/\//i.test(res.version)) {
            const a = document.createElement('a');
            a.href = res.version;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            a.className = 'status-link font-mono';
            a.style.fontSize = '0.75rem';
            a.innerHTML = t.html('js.app.git_commit') + ' <i class="bi bi-box-arrow-up-right"></i>';
            versionEl.appendChild(a);
        } else {
            versionEl.textContent = res.version || t.key('js.app.na');
        }
        
        const udpCount = res.connections.udp.connect + res.connections.udp.announce + res.connections.udp.scrape;
        const tcpCount = res.connections.tcp.accept + res.connections.tcp.announce + res.connections.tcp.scrape;
        const totalConns = (udpCount + tcpCount) || 1;
        const udpPct = Math.round((udpCount / totalConns) * 100);
        const tcpPct = 100 - udpPct;
        
        document.getElementById('val-udp-pct').textContent = udpPct + '%';
        document.getElementById('val-tcp-pct').textContent = tcpPct + '%';
        
        const barUdp = document.getElementById('bar-udp');
        const barTcp = document.getElementById('bar-tcp');
        if (barUdp && barTcp) {
            barUdp.style.width = udpPct + '%';
            barTcp.style.width = tcpPct + '%';
        }
        
        document.getElementById('val-udp-connect').textContent = t.num(res.connections.udp.connect);
        document.getElementById('val-udp-announce').textContent = t.num(res.connections.udp.announce);
        document.getElementById('val-udp-scrape').textContent = t.num(res.connections.udp.scrape);
        document.getElementById('val-udp-mismatch').textContent = t.num(res.connections.udp.mismatch);

        document.getElementById('val-tcp-accept').textContent = t.num(res.connections.tcp.accept);
        document.getElementById('val-tcp-announce').textContent = t.num(res.connections.tcp.announce);
        document.getElementById('val-tcp-scrape').textContent = t.num(res.connections.tcp.scrape);
        document.getElementById('val-tcp-sync').textContent = t.num(res.connections.livesync);
        
        renderRenewHeatmap(res.renew_intervals || []);
        
        const debugPanel = document.getElementById('debug-diagnostics-panel');
        const errorsBody = document.getElementById('http-errors-body');
        if (debugPanel && errorsBody) {
            if (res.http_errors && res.http_errors.length > 0) {
                debugPanel.classList.remove('hidden');
                errorsBody.innerHTML = res.http_errors.map(err => {
                    let badgeClass = 'status-badge-sm status-badge ';
                    let severity = 'js.app.severity_low';
                    if (err.code.startsWith('5')) {
                        badgeClass += 'blocked';
                        severity = 'js.app.severity_critical';
                    } else if (err.code.startsWith('400')) {
                        badgeClass += 'pending';
                        severity = 'js.app.severity_moderate';
                    } else {
                        badgeClass += 'archived';
                    }
                    return `<tr>
                    <td class="font-mono text-white">${escHtml(err.code)}</td>
                    <td class="font-mono">${escHtml(t.num(err.count))}</td>
                    <td><span class="${badgeClass}">${t.html(severity)}</span></td>
                </tr>`;
                }).join('');
            } else {
                debugPanel.classList.add('hidden');
            }
        }
    }

    function renderRenewHeatmap(intervals) {
        const container = document.getElementById('renew-heatmap');
        if (!container) return;
        
        if (intervals.length === 0) {
            container.innerHTML = '<div class="heat-none">' + t.html('js.app.no_heat_profile') + '</div>';
            return;
        }
        
        const maxCount = Math.max(...intervals.map(i => i.count)) || 1;
        
        container.innerHTML = intervals.map(item => {
            let level = 0;
            const ratio = item.count / maxCount;
            if (item.count > 0) {
                if (ratio < 0.1) level = 1;
                else if (ratio < 0.4) level = 2;
                else if (ratio < 0.75) level = 3;
                else level = 4;
            }

            const label = escHtml(item.interval);
            return `<div class="heat-block level-${level}" role="img"${t.ah({'data-tooltip': 'js.app.interval_tooltip', 'aria-label': 'js.app.interval_tooltip'}, {interval: item.interval, count: t.num(item.count)})}>
            <span>${label}</span>
        </div>`;
        }).join('');
    }

    function animateNumber(id, endVal) {
        const el = document.getElementById(id);
        if (!el) return;

        const startVal = parseInt(el.textContent.replace(/\D/g, ''), 10) || 0;
        if (startVal === endVal) {
            el.textContent = t.num(endVal);
            return;
        }
        
        const duration = 800;
        const startTime = performance.now();
        
        function update(now) {
            const elapsed = now - startTime;
            const progress = Math.min(elapsed / duration, 1);
            const ease = progress * (2 - progress);
            const current = Math.floor(startVal + (endVal - startVal) * ease);
            el.textContent = t.num(current);

            if (progress < 1) {
                requestAnimationFrame(update);
            } else {
                el.textContent = t.num(endVal);
            }
        }
        requestAnimationFrame(update);
    }

    function startStatsCountdown(seconds) {
        clearInterval(statsCountdownTimer);

        const bar = document.getElementById('countdown-bar');
        const text = document.getElementById('countdown-text');
        const container = document.getElementById('stats-page-container');

        const fullInterval = container ? Math.max(1, parseInt(container.dataset.interval) || seconds) : seconds;

        if (bar) {
            bar.classList.remove('syncing');
        }

        if (bar) {
            const startPct = Math.max(0, Math.min(100, (seconds / fullInterval) * 100));
            bar.style.transition = 'none';
            bar.style.width = startPct + '%';
            // Reading the width makes the browser draw the reset before the new transition begins.
            void bar.offsetWidth;
            bar.style.transition = `width ${seconds}s linear`;
            bar.style.width = '0%';
        }

        if (text) text.textContent = t.key('js.app.next_update_in', {n: seconds});

        const totalTime = seconds * 1000;
        const startTime = performance.now();

        statsCountdownTimer = setInterval(() => {
            const elapsed = performance.now() - startTime;
            const currentRemaining = Math.max(0, Math.ceil(seconds - (elapsed / 1000)));
            if (text) text.textContent = t.key('js.app.next_update_in', {n: currentRemaining});

            if (elapsed >= totalTime) {
                clearInterval(statsCountdownTimer);
                statsBarSyncing();
                whenSeen(() => loadStatsFull(true));
            }
        }, 250);
    }

    function renderHomeStats(json) {
        const widget = document.getElementById('home-stats-widget');
        if (!widget) return;

        widget.querySelector('.home-stats-skeleton')?.classList.add('hidden');
        widget.querySelector('.home-stats-content')?.classList.remove('hidden');

        const at = parseInt(json.fetched_at || 0) || 0;
        if (at > 0 && at === statsHomeLastRenderedAt) {
            return;
        }
        if (at > 0) statsHomeLastRenderedAt = at;

        document.getElementById('home-val-torrents').textContent = t.num(json.torrents);
        document.getElementById('home-val-seeds').textContent = t.num(json.seeds);
        const homeLe = document.getElementById('home-val-leechers');
        if (homeLe) homeLe.textContent = t.num(json.leechers);
        const homePe = document.getElementById('home-val-peers');
        if (homePe) homePe.textContent = t.num(Number(json.peers));
        document.getElementById('home-val-completed').textContent = t.num(json.completed);
        document.getElementById('home-val-uptime').textContent = json.uptime_string;
    }

    function homeStatsSay(state) {
        const beacon = document.querySelector('.home-stat-beacon'), note = document.getElementById('home-stats-note');
        if (!beacon || !statsMark(beacon, state)) return;
        beacon.title = t.key(STATS_STATES[state]);
        note.hidden = !beacon.classList.contains('warn');
        note.replaceChildren(...(statsHomeLastRenderedAt ? [t.key(STATS_STATES[state]), ' · ', t.key('js.app.stats_as_of', { time: statsHour(statsHomeLastRenderedAt) })] : [t.key('js.app.stats_none')]));
    }

    function homeStatsLater(ms, forceSync = false) {
        clearTimeout(statsHomePollTimer);
        statsHomePollTimer = setTimeout(() => whenSeen(() => loadStatsHome(forceSync)), ms);
    }

    async function loadStatsHome(forceSync = false) {
        const widget = document.getElementById('home-stats-widget');
        if (!widget || statsHomeInFlight) return;

        clearTimeout(statsHomePollTimer);
        clearTimeout(statsHomeSyncingUiTimer);
        statsHomeSyncingUiTimer = setTimeout(() => homeStatsSay('sync'), SYNCING_UI_DEFER_MS);

        const url = APP_BASE + 'api.php?endpoint=tracker_stats&source=home' + (forceSync ? '' : '&stale_ok=1');
        statsHomeInFlight = true;
        let json = null;
        try {
            const res = await siteFetch(url, {}, Number(widget.dataset.wait) || undefined);
            json = await res.json();
        } catch (e) { }
        statsHomeInFlight = false;
        clearTimeout(statsHomeSyncingUiTimer);

        const good = json && json.success, coming = json && (json.syncing_in_background || json.sync_required);
        if (good) renderHomeStats(json);
        if (good || !coming) homeStatsSay(good ? (json.fetch_error ? 'silent' : (coming ? 'sync' : 'live')) : 'stuck');
        if (good && json.sync_required) { statsHomeSyncBackoff = 0; loadStatsHome(true); return; }
        if (coming) { homeStatsLater(syncPollDelayMs(statsHomeSyncBackoff++), json.sync_required); return; }
        statsHomeSyncBackoff = 0;
        homeStatsLater(good ? Math.max(1, json.remaining_seconds) * 1000 : 15000);
    }

    document.addEventListener('DOMContentLoaded', () => {
        initTrackerStats();
    });
})();
