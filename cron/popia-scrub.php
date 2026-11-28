<?php
/**
 * SalesDesk — POPIA Buyer Data Scrub Cron Job
 *
 * Run weekly via crontab (Sundays at 02:00):
 *   0 2 * * 0 php /var/www/salesdesk/cron/popia-scrub.php >> /var/log/salesdesk/popia.log 2>&1
 *
 * What this does:
 *   Clears buyer personal data from leads older than the POPIA retention period
 *   (platform_config.popia_retention_days, default 365 days per D-07).
 *   The work is done by sdPopiaRetentionRun() in includes/popia.php, the same routine the
 *   superadmin "Erase buyer data" action uses (Admin → Buyer data).
 *
 *   Cleared: buyer_name, buyer_phone, buyer_email, buyer_message, dealer_notes; and (0027 CRM)
 *   timeline notes, follow-up titles, typed-in lost reasons and notifications about the lead.
 *   Text becomes "[removed]"; open follow-ups are cancelled. audit_logs is never edited.
 *
 *   NOT deleted or changed:
 *     - lead row itself (attribution, financial records preserved)
 *     - broker_id, dealer_id, car_id (immutable attribution)
 *     - consent_given, consent_at (legal record of consent)
 *     - status, commission data (financial audit trail)
 *     - the type, outcome code and date of each timeline entry
 *
 *   Every run writes to popia_audit with record counts and timestamp.
 *
 * South African POPIA compliance note:
 *   This implements the "storage limitation" principle — personal data
 *   may not be retained longer than necessary for the purpose for which
 *   it was collected. The 365-day default covers the dealership's
 *   reasonable after-sale contact window. Legal team must confirm
 *   the exact retention period before go-live.
 *
 * Idempotency:
 *   Only leads that still hold buyer data are touched. Safe to re-run. The first run after
 *   this version is installed checks every lead past retention once, because leads cleared by
 *   the older job can still have dealer notes, timeline notes and notifications.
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
require_once $root . '/includes/popia.php';

$log = function (string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
};

$log('POPIA scrub started.');
$status = 0;

try {
    $retentionDays = getPlatformConfigInt('popia_retention_days', DEFAULT_POPIA_RETENTION_DAYS);
    if ($retentionDays < 30) {
        // A typo such as "0" would wipe every lead's buyer details. Refuse rather than guess.
        throw new RuntimeException("popia_retention_days is {$retentionDays}; refusing to run below 30 days.");
    }
    $log("Retention period: {$retentionDays} days.");

    $res = sdPopiaRetentionRun($retentionDays, $log);

    $summary = sdPopiaCountsText($res['counts']);
    $notes   = "Retention: {$retentionDays} days. Checked {$res['leads_checked']} lead(s) in {$res['batches']} batch(es)"
             . ($res['full_pass'] ? ' (first full check of old leads)' : '') . ". {$summary}.";
    sdPopiaRecordRun($res['leads_changed'], 'cron', $notes);
    $log("Scrub complete. {$notes}");

} catch (Throwable $e) {
    error_log('[SalesDesk popia-scrub] ' . $e->getMessage());
    echo '[FATAL] ' . $e->getMessage() . PHP_EOL;
    sdPopiaRecordRun(0, 'cron', 'FAILED: ' . mb_substr($e->getMessage(), 0, 200));
    $status = 1;
}

exit($status);
