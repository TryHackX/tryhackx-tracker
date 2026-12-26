<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
if (!file_exists($root . '/config/installed.lock')) { fwrite(STDERR, "not installed\n"); exit(0); }
require_once $root . '/includes/bootstrap.php';
siteLoad();
foreach (['sitestate', 'siteevents', 'retention', 'savedsearch'] as $f) require_once $root . '/includes/' . $f . '.php';

const JANITOR_WAIT = 120;

function janitorTurn(string $part, bool $wait): bool
{
    static $held = [];
    $h = @fopen(__DIR__ . '/../config/janitor_' . $part . '.lock', 'c');
    if (!$h) return true;
    $held[] = $h;
    if (flock($h, LOCK_EX | LOCK_NB)) return true;
    if (!$wait) return false;
    echo "another run is at work, waiting for it to end\n";
    for ($until = microtime(true) + JANITOR_WAIT; microtime(true) < $until; usleep(200000)) {
        if (flock($h, LOCK_EX | LOCK_NB)) return true;
    }
    return false;
}

function janitorSchema(PDO $db, array &$cfg, bool $say): ?string
{
    $was = (int)($cfg['schema_version'] ?? 0);
    if ($was >= TRACKER_SCHEMA_VERSION) { if ($say) echo "[schema] $was, nothing to do\n"; return null; }
    $start = microtime(true);
    ensureSchema($db, $cfg);
    $is = (int)($cfg['schema_version'] ?? 0);
    if ($is >= TRACKER_SCHEMA_VERSION) { echo sprintf('[schema] %d -> %d in %.1f s', $was, $is, microtime(true) - $start), "\n"; return null; }
    if (!schemaHeavyAllowed() && schemaDeferHeavy()) return null;
    $error = schemaRetryState()['error'] ?? 'another process is upgrading this database';
    echo "[schema] still $is, expected " . TRACKER_SCHEMA_VERSION . ": $error\n";
    return $error;
}

function janitorHeavy(PDO $db, array &$cfg, bool $verbose): bool
{
    if (!janitorTurn('heavy', false)) { if ($verbose) echo "[heavy] the previous run is still going\n"; return true; }
    if ((int)($cfg['schema_version'] ?? 0) < TRACKER_SCHEMA_VERSION && ($verbose || !schemaRetryPaused(null, true))) {
        jobRun('schema', static function () use ($db, &$cfg): ?string {
            schemaHeavyAllowed(true);
            try { return janitorSchema($db, $cfg, false); } finally { schemaHeavyAllowed(false); }
        });
    }
    jobRun('blocks', static function () use ($db, $cfg): ?string {
        $bl = blocksTick($db, $cfg);
        if ($bl['joined']) echo "[blocks] {$bl['joined']} hashes that only the blacklist file knew are bans now\n";
        if ($bl['added']) echo "[blocks] {$bl['added']} bans added to the blacklist file\n";
        if ($bl['error'] !== null) echo "[blocks] error={$bl['error']}\n";
        return $bl['error'];
    });

    $hold = indexCompactRebuilding();
    if ($hold) echo "[compact] the main table is being rebuilt, the index waits\n";
    if (indexStateRead()['names_back_from'] !== null) { echo "[index] its names are being put back, the index waits\n"; return jobsStateSave('heavy'); }

    $on = !$hold && indexEnabled($cfg);
    if ($on) jobRun('index', static function () use ($db, $cfg, $verbose): ?string {
        $ix = indexTick($db, $cfg);
        if ($ix['error'] !== null || $ix['polled'] || $verbose) {
            echo sprintf('[index] polled=%s%s meta_queued=%d%s%s', $ix['polled'] ? 'yes' : 'no',
                $ix['poll'] ? ' (entries=' . (int)$ix['poll']['entries'] . ' kept=' . (int)$ix['poll']['kept'] . ($ix['poll']['truncated'] ? ' TRUNCATED' : '') . ' ms=' . (int)$ix['poll']['ms'] . ')' : '',
                (int)$ix['meta_queued'], $ix['prune'] ? ' pruned=' . (int)$ix['prune']['expired'] . '/' . (int)$ix['prune']['capped'] : '',
                $ix['error'] !== null ? ' error=' . $ix['error'] : ''), "\n";
        }
        return $ix['error'];
    });

    if ($on || (!$hold && indexCatalogBuilding($db))) jobRun('catalog', static function () use ($db, $verbose): ?string {
        $ct = indexCatalogTick($db);
        $cw = $ct['walk'] ?? null;
        if ($ct['error'] !== null || ($cw && $cw['passed']) || $verbose) {
            echo sprintf('[catalog] recent=%d walked=%d written=%d removed=%d%s ms=%d%s', (int)$ct['recent'],
                (int)($cw['rows'] ?? 0), (int)($cw['written'] ?? 0), (int)($cw['removed'] ?? 0),
                ($cw && $cw['passed']) ? ' PASS-COMPLETE' : '', (int)($cw['ms'] ?? 0),
                $ct['error'] !== null ? ' error=' . $ct['error'] : ''), "\n";
        }
        return $ct['error'];
    });
    if ($on) jobRun('counts', static function () use ($db, $verbose): void {
        if (indexCountsTick($db) && $verbose) echo "[index] the shared counts were refreshed\n";
    });

    jobRun('forumdescs', static function () use ($db, $cfg): void {
        if (($n = forumDescLimitsBackfill($db, $cfg)) > 0) echo "[forumdescs] record limits counted for $n imported descriptions\n";
    });

    jobRun('wlmeta', static function () use ($db, $cfg, $verbose): void {
        $n = whitelistMetaRetry($db, $cfg);
        if ($n > 0 && $verbose) echo "[wlmeta] asked for $n names again\n";
    });
    jobRun('wlprobe', static function () use ($db, $cfg): void {
        $wp = wlProbeTick($db, $cfg);
        if ($wp['passed'] || $wp['failed'] || $wp['deleted']) echo sprintf('[wlprobe] checked=%d passed=%d failed=%d deleted=%d', $wp['checked'], $wp['passed'], $wp['failed'], $wp['deleted']), "\n";
    });

    jobRun('wlmaint', static function () use ($db, $cfg): ?string {
        $wm = wlMaintTick($db, $cfg);
        if (($wm['refresh']['ran'] ?? false) || ($wm['dead']['ran'] ?? false) || $wm['error']) {
            echo sprintf('[wlmaint] scraped=%d dead_matched=%d marked=%d deleted=%d%s',
                (int)($wm['refresh']['scraped'] ?? 0), (int)($wm['dead']['matched'] ?? 0),
                (int)($wm['dead']['marked'] ?? 0), (int)($wm['dead']['deleted'] ?? 0),
                $wm['error'] ? ' error=' . $wm['error'] : ''), "\n";
        }
        return $wm['error'];
    });

    jobRun('imagecopies', static function () use ($db, $cfg, $verbose): ?string {
        $ir = imagesRemoteTick($db, $cfg);
        if ($ir['copied'] || $ir['failed'] || $ir['repaired'] || $ir['changed'] || $ir['error'] !== null || $verbose) {
            echo sprintf('[images] hosts=%d queued=%d copied=%d failed=%d rewritten=%d repaired=%d rechecked=%d changed=%d%s', $ir['hosts'], $ir['queued'],
                $ir['copied'], $ir['failed'], $ir['rewritten'], $ir['repaired'], $ir['rechecked'], $ir['changed'],
                $ir['error'] !== null ? ' error=' . $ir['error'] : ''), "\n";
        }
        return $ir['error'];
    });

    if (!$hold) jobRun('compact', static function () use ($db): void {
        $cp = indexCompactTick($db);
        if ($cp['dropped']) echo '[compact] index_hashes no longer has ', implode(', ', $cp['dropped']), "\n";
        if ($cp['state'] !== null) {
            $cs = $cp['state'];
            echo sprintf('[compact] %s -> %s copied=%d cursor=%d/%d%s%s', $cp['phase'], $cs['phase'] !== '' ? $cs['phase'] : 'end', $cs['copied'], $cs['cursor'], $cs['top'],
                $cs['error'] !== null ? ' error=' . $cs['error'] : '', $cs['busy'] ? ' (another process is at it)' : ''), "\n";
        }
    });

    return jobsStateSave('heavy');
}

function janitorHeavyStart(array $cfg, bool $verbose): bool
{
    if (netlimitCommand($cfg) === '' || !trackerExecAvailable()) return false;
    $r = netlimitRun($cfg, ['janitor-heavy-start', __FILE__]);
    if (!empty($r['ok'])) { if ($verbose) echo "[heavy] started as its own unit\n"; return true; }
    if (!empty($r['json']['active'])) { if ($verbose) echo "[heavy] the previous run is still going\n"; return true; }
    if ($verbose) echo '[heavy] inline: ' . (string)($r['error'] ?? 'helper unavailable') . "\n";
    return false;
}

[, $opts] = cliArguments($argv, ['-v', '--migrate', '--heavy'], 0, 'usage: php tools/janitor.php [-v] [--migrate|--heavy]');
$verbose = isset($opts['v']);
$migrate = isset($opts['migrate']);
$heavy = isset($opts['heavy']);

if (backupGate() !== null) {
    echo "[backup] a copy is being loaded into the database, everything else waits\n";
    exit(0);
}
try {
    $db  = getDb();
    $cfg = getSettings($db);
    langInit($cfg);
} catch (\Throwable $e) {
    fwrite(STDERR, '[janitor] ' . $e->getMessage() . "\n");
    exit(1);
}

if ($migrate) {
    schemaHeavyAllowed(true);
    exit(janitorSchema($db, $cfg, true) === null ? 0 : 1);
}
if ($heavy) exit(janitorHeavy($db, $cfg, $verbose) ? 0 : 1);
if (!janitorTurn('tick', $verbose)) {
    if ($verbose) { fwrite(STDERR, 'the other run is still going after ' . JANITOR_WAIT . " s\n"); exit(1); }
    exit(0);
}

jobRun('schema', static function () use ($db, &$cfg, $verbose): ?string {
    if ($verbose) schemaHeavyAllowed(true);
    try { return janitorSchema($db, $cfg, false); } finally { schemaHeavyAllowed(false); }
});
jobRun('clock', static function () use ($db): void { dbClockPublish($db); });
$namesBack = false;
jobRun('names', static function () use ($db, $cfg, &$namesBack): void {
    $namesBack = indexNamesFromCatalog($db, $cfg);
    if ($namesBack) echo "[index] its names are being put back from the catalogue\n";
});

$before = whitelistStateRead();
$switched = false;
jobRun('schedule', static function () use ($db, &$cfg, &$switched): ?string {
    $sched = scheduleApply($db, $cfg);
    $switched = $sched['changed'];
    if ($sched['changed'] || !$sched['ok']) {
        echo sprintf('[schedule] %s %s→%s%s%s', $sched['ok'] ? 'switched' : 'FAILED', $sched['from'], $sched['to'] ?? '?',
            $sched['error'] ? ' error=' . $sched['error'] : '', $sched['notes'] ? ' notes=' . implode(' | ', $sched['notes']) : ''), "\n";
    }
    return $sched['ok'] ? null : (string)$sched['error'];
});
jobRun('mode', static function () use ($cfg, $verbose): void {
    $agree = scheduleModeAgreement($cfg, true);
    if ($agree['stopped']) echo "[mode] the tracker is NOT RUNNING\n";
    elseif ($agree['known'] && $agree['match'] === false) echo sprintf('[mode] MISMATCH: the panel says %s, the tracker is running %s', $agree['panel'], $agree['actual']), "\n";
    elseif (!$agree['known'] && $agree['error'] !== null && $verbose) echo '[mode] could not read the running mode: ' . $agree['error'], "\n";
});
jobRun('whitelist', static function () use ($db, $cfg): void { whitelistJanitor($db, $cfg); });
jobRun('cluster', static function () use ($cfg): ?string {
    $cl = otClusterTick($cfg);
    if ($cl['did'] !== null) {
        echo sprintf('[cluster] %s reloaded=%d failed=%d%s', $cl['did'], $cl['reloaded'], $cl['failed'],
            $cl['error'] !== null ? ' error=' . $cl['error'] : ''), "\n";
    }
    return $cl['error'];
});
jobRun('ping', static function () use ($db, $cfg, $verbose): void {
    $p = trackerPingTick($db, $cfg);
    if ($verbose && $p !== null) echo '[ping] ' . $p['where'] . ($p['ok'] ? " answered in {$p['ms']} ms" : " did not answer ({$p['error']}), {$p['misses']} in a row") . "\n";
});

jobRun('netlimit', static function () use ($db, &$cfg, $verbose): ?string {
    $nl = netlimitTick($db, $cfg);
    if ($nl['enabled'] && ($nl['error'] !== null || $nl['auto'] !== null || $nl['panic'] !== null || $nl['persisted'] || $verbose)) {
        echo sprintf('[netlimit] sampled=%s%s%s%s pruned=%d%s', $nl['sampled'] ? 'yes' : 'no',
            $nl['auto'] ? ' auto=' . $nl['auto']['action'] . '→' . (int)$nl['auto']['pps'] . 'pps (' . $nl['auto']['reason'] . ')' : '',
            ($nl['panic'] ? ' panic=' . ($nl['panic']['ok'] ? 'over' : 'NOT over') : '') . (isset($nl['guard']) ? ' guard=' . ($nl['guard']['ok'] ? 'loaded again' : 'failed') : ''),
            $nl['persisted'] ? ' saved=ruleset' : '', (int)$nl['pruned'],
            $nl['error'] !== null ? ' error=' . $nl['error'] : ''), "\n";
    }
    return $nl['error'];
});
jobRun('iplists', static function () use ($db, $cfg, $verbose): ?string {
    $il = ipListJanitor($db, $cfg);
    if ($il['loaded'] !== null || $il['refreshed'] || $il['failed'] || $verbose) {
        echo sprintf('[iplists] %s refreshed=%d failed=%d entries=%d reloaded=%s%s', !$il['on'] ? 'off' : ($il['waiting'] ? 'waiting' : 'on'),
            $il['refreshed'], $il['failed'], $il['lines'], $il['loaded'] ? 'yes' : 'no', $il['error'] !== null ? ' error=' . $il['error'] : ''), "\n";
    }
    return $il['error'];
});
jobRun('opentracker', static function () use ($cfg): ?string {
    $ot = otTick($cfg);
    if ($ot['pending'] || $ot['error'] !== null) {
        echo sprintf('[opentracker] pending=yes applied=%s%s', $ot['applied'] ? 'yes' : 'no',
            $ot['error'] !== null ? ' error=' . $ot['error'] : ''), "\n";
    }
    return $ot['error'];
});
jobRun('sysctl', static function () use ($cfg): ?string {
    $sy = sysctlTick($cfg);
    if ($sy['did'] !== null) {
        echo sprintf('[sysctl] %s ok=%s%s%s', $sy['did'], $sy['ok'] ? 'yes' : 'no',
            $sy['reverted'] ? ' reverted=yes' : '',
            $sy['error'] !== null ? ' error=' . $sy['error'] : ''), "\n";
    }
    return $sy['error'];
});
jobRun('dbmem', static function () use ($cfg): ?string {
    $dm = dbmemTick($cfg);
    if ($dm['did'] !== null) {
        echo sprintf('[dbmem] %s ok=%s%s', $dm['did'], $dm['ok'] ? 'yes' : 'no', $dm['error'] !== null ? ' error=' . $dm['error'] : ''), "\n";
    }
    return $dm['error'];
});
jobRun('tuner', static function () use ($cfg): ?string {
    $reap = tunerReap($cfg);
    $owed = !empty($reap['reaped']) && $reap['rc'] !== null && !$reap['restored'];
    if (!empty($reap['reaped'])) echo '[tuner] a run had stopped without finishing', $reap['rc'] === null ? '' : ($owed ? '; the limit from before it is NOT back yet' : '; the limit from before it is back'), "\n";
    if (!empty(tunerSpawn($cfg)['started'])) echo "[tuner] started a requested run\n";
    return $owed ? $reap['out'] : null;
});
jobRun('timeline', static function () use ($db, $cfg, $verbose): ?string {
    $tl = statsTimelineTick($db, $cfg);
    if ($tl['enabled'] && ($tl['error'] !== null || $verbose)) {
        echo sprintf('[timeline] sampled=%s source=%s rollup5m=%d rollup1h=%d%s%s', $tl['sampled'] ? 'yes' : 'no', $tl['source'] ?? '-',
            (int)($tl['rollup']['5m'] ?? 0), (int)($tl['rollup']['1h'] ?? 0),
            $tl['prune'] ? ' pruned=' . (int)$tl['prune']['raw'] . '/' . (int)$tl['prune']['5m'] : '',
            $tl['error'] !== null ? ' error=' . $tl['error'] : ''), "\n";
    }
    return $tl['error'];
});
$heavyHere = false;
jobRun('heavy', static function () use ($cfg, $verbose, $namesBack, &$heavyHere): void {
    if (!$namesBack) $heavyHere = !janitorHeavyStart($cfg, $verbose);
});
jobRun('backup', static function () use ($db, $cfg, $verbose): ?string {
    if (backupAfterRestore($db)) echo "[backup] the database was restored\n";
    $bk = backupTick($db, $cfg);
    if ($bk['enabled'] && ($bk['error'] !== null || $bk['started'] || $bk['mailed'] || $verbose)) {
        echo sprintf('[backup] started=%s%s%s%s', $bk['started'] ? 'yes' : 'no',
            $bk['id'] ? ' id=' . $bk['id'] : '', $bk['mailed'] ? ' mailed=yes' : '', $bk['error'] !== null ? ' error=' . $bk['error'] : ''), "\n";
    }
    return $bk['error'];
});

jobRun('users', static function () use ($db, $cfg, $verbose): ?string {
    $us = usersTick($db, $cfg);
    if ($us['enabled'] && ($us['error'] !== null || $us['expired'] || $us['warned'] || $verbose)) {
        echo sprintf('[users] expired=%d warned=%d pruned=%d%s', (int)$us['expired'], (int)$us['warned'], (int)$us['pruned'],
            $us['error'] !== null ? ' error=' . $us['error'] : ''), "\n";
    }
    return $us['error'];
});
jobRun('bulkmail', static function () use ($db, $cfg, $verbose): void {
    $bm = bulkTick($db, $cfg);
    if ($bm['sent'] || $bm['failed'] || $bm['skipped'] || $verbose) echo sprintf('[bulkmail] sent=%d failed=%d skipped=%d left=%d', $bm['sent'], $bm['failed'], $bm['skipped'], $bm['left']), "\n";
    bulkPrune($db);
});
jobRun('cleanup', static function () use ($db, $cfg): void {
    require_once dirname(__DIR__) . '/includes/cleanup.php';
    $steps = cleanupTick($db, $cfg);
    if ($steps > 0) echo "[cleanup] steps=$steps\n";
});
jobRun('mailretry', static function () use ($db, $cfg): void {
    $sent = mailRetryTick($db, $cfg);
    if ($sent > 0) echo "[mailretry] sent=$sent\n";
});
jobRun('pm', static function () use ($db, $cfg, $verbose): void {
    $tp = pmTypingPrune($db);
    if ($tp > 0 && $verbose) echo "[pm] pruned $tp stale typing rows\n";
    $pt = pmTrashPurgeExpired($db, $cfg);
    if ($pt['purged'] > 0 || $verbose) echo sprintf('[pm] trash purged=%d (older than %d days, %d statements)', $pt['purged'], pmTrashDays($cfg), $pt['batches']), "\n";
});

jobRun('antispam', static function () use ($db, $cfg, $verbose): void {
    $n = antispamPrune($db, $cfg);
    if ($n > 0 && $verbose) echo "[antispam] pruned $n idle rows\n";
});
jobRun('retention', static function () use ($db, $cfg, $verbose): ?string {
    $rt = retentionTick($db, $cfg);
    $errors = implode(' | ', array_map(fn($k, $v) => $k . ': ' . $v, array_keys($rt['errors']), $rt['errors']));
    if ($errors !== '' || $rt['archived_people'] > 0 || $verbose) {
        unset($rt['errors']);
        echo '[retention]', implode('', array_map(fn($k, $n) => " $k=$n", array_keys($rt), $rt)), $errors !== '' ? ' errors=' . $errors : '', "\n";
    }
    return $errors;
});
jobRun('shout', static function () use ($db, $cfg, $verbose): void {
    $sh = shoutPrune($db, $cfg);
    if ($sh['by_age'] || $sh['by_count'] || $verbose) echo sprintf('[shout] pruned=%d/%d', (int)$sh['by_age'], (int)$sh['by_count']), "\n";
});
jobRun('audit', static function () use ($db, $cfg, $verbose): void {
    $n = auditPrune($db, $cfg);
    if ($n > 0 && $verbose) echo "[audit] pruned $n rows\n";
});
jobRun('csp', static function () use ($db, $cfg, $verbose): void {
    $n = cspPrune($db, $cfg);
    if ($n > 0 && $verbose) echo "[csp] pruned $n violation rows\n";
});
jobRun('richtext', static function () use ($db, $cfg, $verbose): void {
    $n = richtextCachePrune($db);
    if ($n > 0 && $verbose) echo "[richtext] pruned $n cached descriptions\n";
    richtextMagnetClicksPrune($db, $cfg);
});
jobRun('images', static function () use ($db, $cfg, $verbose): void {
    $n = imagesSweep($db, $cfg);
    if ($n > 0 && $verbose) echo "[images] removed $n unused pictures\n";
    $n = imagesTilesTick($db, $cfg);
    if ($n > 0 && $verbose) echo "[images] made $n small copies\n";
});
jobRun('facts', static function () use ($db, $cfg, $verbose): void {
    if (factsMode($cfg) !== 'desc_name') return;
    if (($cfg['name_facts_cursor'] ?? '') !== 'done' || ($cfg['name_facts_ver'] ?? '1') !== (string)FACTS_NAME_VERSION) {
        $r = factsNameTick($db, $cfg);
        if ($r['read'] > 0 && $verbose) echo "[facts] read {$r['read']} names\n";
    } elseif (time() - (int)($cfg['name_facts_wl_at'] ?? 0) >= 600) {
        factsNameWhitelist($db);
    }
});
if (!$namesBack && time() - (int)($cfg['facts_ticked_at'] ?? 0) >= 600) {
    jobRun('facts', static function () use ($db, $cfg, $verbose): void {
        setSettings($db, ['facts_ticked_at' => (string)time()]);
        whitelistNamelessTick($db, $cfg);
        $moved = contentHomesTick($db, $cfg);
        if ($moved > 0 && $verbose) echo "[facts] $moved descriptions followed their torrents\n";
        $n = factsTick($db);
        if ($n > 0 && $verbose) echo "[facts] read $n descriptions\n";
        factsCountsTick($db, $cfg);
    });
    jobRun('tags', static function () use ($db, $cfg): void {
        tagsUsesTick($db);
        tagsForumReconcile($db, $cfg);
    });
    jobRun('wlrequests', static function () use ($db, $cfg): void { wlReqTick($db, $cfg); });
    jobRun('ratings', static function () use ($db, $cfg, $verbose): void {
        [$gone, $back] = repUpkeepTick($db, $cfg);
        if (($gone || $back) && $verbose) echo "[ratings] deleted of $gone banned torrents, counted again on $back that came back\n";
    });
}
jobRun('thumbs', static function () use ($db, $cfg, $verbose): void {
    $th = thumbsTick($db, $cfg);
    if (($th['read'] > 0 || $th['gone'] > 0 || $th['made'] > 0) && $verbose) echo "[thumbs] read {$th['read']} descriptions, made {$th['made']} lost files again, removed {$th['gone']}\n";
});
jobRun('favbells', static function () use ($db, $cfg, $verbose): void {
    $n = favBellTick($db, $cfg);
    if ($n > 0 && $verbose) echo "[favbells] $n members told that a torrent is shared again\n";
});
jobRun('savedsearch', static function () use ($db, $cfg, $verbose): void {
    $n = savedSearchTick($db, $cfg);
    if ($n > 0 && $verbose) echo "[savedsearch] $n torrents for searches members have saved\n";
});
jobRun('picture_files', static function () use ($db, $cfg, $verbose): void {
    $n = pictureFilesTick($db, $cfg);
    if ($n > 0 && $verbose) echo "[images] took away $n files of pictures that are hidden or do not fit\n";
});
jobRun('listfile', static function () use ($db, $cfg, $verbose): void {
    if (whitelistFileAlarm($db, $cfg) && $verbose) echo "[listfile] the owner was told that it cannot be written\n";
});
jobRun('icon_files', static function () use ($cfg, $verbose): void {
    $s = iconSmallTick($cfg);
    if ($s !== null && ($verbose || isset($s['error']))) echo isset($s['error']) ? "[icons] no small files: {$s['error']}\n" : "[icons] {$s['files']} small files, {$s['bytes']} bytes in place of {$s['instead_of']}\n";
});
jobRun('events', static function () use ($db, $cfg, $verbose): void {
    $n = siteEventsTick($db, $cfg);
    if ($n > 0 && $verbose) echo "[events] $n written\n";
});
jobRun('state', static function () use ($db, $cfg, $verbose): void {
    $s = siteStateTick($db, $cfg, null, $verbose);
    if ($s !== null && $verbose) echo "[state] {$s['level']}: {$s['fail']} not working, {$s['warn']} to look at\n";
});
jobRun('state_mail', static function () use ($db, $cfg, $verbose): void {
    if (siteStateWeekMail($db, $cfg) && $verbose) echo "[state] the weekly mail went out\n";
});
jobRun('digest', static function () use ($db, $cfg, $verbose): void {
    $dg = digestTick($db, $cfg);
    if ($dg['enabled'] && ($dg['sent'] || ($dg['skipped'] !== null && $dg['skipped'] !== 'not_due') || $verbose)) {
        echo sprintf('[digest] sent=%s waiting=%d%s', $dg['sent'] ? 'yes' : 'no', (int)$dg['total'],
            $dg['skipped'] !== null ? ' skipped=' . $dg['skipped'] : ''), "\n";
    }
});
jobRun('livesync', static function () use ($cfg): void { livesyncTick($cfg); });

$after = whitelistStateRead();
if ($verbose || $before['pending_reload'] || $before['regen_needed'] || $switched) {
    echo sprintf('mode=%s schedule=%s pending_reload=%s regen_needed=%s last_reload_ok=%s fail_count=%d count=%d',
        trackerMode($cfg), scheduleEnabled($cfg) ? ('on desired=' . (scheduleDesiredMode($cfg) ?? 'invalid')) : 'off',
        $after['pending_reload'] ? 'yes' : 'no', $after['regen_needed'] ? 'yes' : 'no',
        $after['last_reload_ok'] === null ? 'n/a' : ($after['last_reload_ok'] ? 'yes' : 'no'), (int)$after['fail_count'], (int)$after['count']), "\n";
}
$fine = jobsStateSave('tick');
if ($heavyHere) $fine = janitorHeavy($db, $cfg, $verbose) && $fine;
exit($fine ? 0 : 1);
