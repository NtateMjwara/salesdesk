<?php
/**
 * SalesDesk — CRM alerts (0027). Spec: docs/crm/spec.md §3.2, §3.4.
 *
 * Run every 15 minutes (CLI only):
 *   0,15,30,45 * * * * php /path/to/salesdesk/cron/crm-alerts.php >> /path/to/logs/crm-alerts.log 2>&1
 *
 *   • Untouched: a new lead nobody has contacted within 2 business hours
 *     (crm_untouched_business_hours) → whoever works it, or the dealership
 *     if it's unassigned; at 4 business hours the principal hears too.
 *   • Stale: an open lead with nothing logged for 5 days (crm_stale_days)
 *     → whoever works it. Sent during business hours only.
 *   • Follow-ups that fell due → their assignee (in-app + email).
 *   • From 08:00 on business days: one morning summary per dealership.
 *
 * Each alert is sent once per quiet period (lead_alerts / reminded_at), so
 * the job is safe to run as often as you like. Overlapping runs wait their
 * turn on a database lock.
 */

declare(strict_types=1);
ini_set('display_errors', '0');
error_reporting(E_ALL);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/crm.php';

$log = static function (string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
};

$pdo = Database::getInstance();
if (!(int) $pdo->query("SELECT GET_LOCK('sd_crm_alerts', 0)")->fetchColumn()) {
    $log('CRM alerts: another run is still busy, skipping.');
    exit(0);
}

$log('CRM alerts: start');
$status = 0;
try {
    foreach (array_merge(sdCrmAlertsRun(), sdCrmDigestRun()) as $note) {
        $log('  ' . $note);
    }
} catch (Throwable $e) {
    error_log('[SalesDesk crm-alerts] ' . $e->getMessage());
    $log('  ERROR: ' . $e->getMessage());
    $status = 1;
}
$pdo->query("SELECT RELEASE_LOCK('sd_crm_alerts')");
$log('CRM alerts: ' . ($status ? 'failed' : 'done'));
exit($status);
