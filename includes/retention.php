<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/authbridge.php';
require_once __DIR__ . '/people.php';
require_once __DIR__ . '/content.php';
require_once __DIR__ . '/federation.php';
require_once __DIR__ . '/siteevents.php';

function retentionTick(PDO $db, array $cfg, ?int $now = null): array {
    $out = ['errors' => []];
    $steps = [
        'api_bans'       => fn() => apiBansPrune($db, $now),
        'bridge_tickets' => fn() => authHandoffPrune($db, $now),
        'login_attempts' => fn() => loginAttemptsPrune($cfg, $now),
        'rate_limits'    => fn() => rateLimitPrune($now),
        'reports'        => fn() => pmReportsPrune($db, $cfg, $now),
        'messages'       => fn() => pmMessagesPrune($db),
        'proposals'      => fn() => contentEditsPrune($db, $cfg, $now),
        'old_reports'    => fn() => autoArchiveOldReports($db, $cfg),
        'old_appeals'    => fn() => autoArchiveOldAppeals($db, $cfg),
        'sent_mails'     => fn() => pruneOldSentEmails($db, $cfg),
        'archived_people' => fn() => archivePeopleTick($db, $cfg),
        'fed_rejected'   => fn() => fedReviewPrune($db, $cfg),
        'panel_sessions' => fn() => panelSessionsPrune($db),
        'events'         => fn() => siteEventsPrune($db, $now),
    ];
    foreach ($steps as $name => $step) {
        $out[$name] = 0;
        try {
            $out[$name] = (int)$step();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $out['errors'][$name] = $e->getMessage();
        }
    }
    return $out;
}
