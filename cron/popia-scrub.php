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
 *   The work is done by sdPopiaWeeklyJob() in includes/popia.php, the same routine the
 *   superadmin "Erase buyer data" action uses (Admin → Buyer data).
 *
 *   Cleared: buyer_name, buyer_phone, buyer_email, buyer_message, dealer_notes; and (0027 CRM)
 *   timeline notes, follow-up titles, typed-in lost reasons, notifications about the lead, and the
 *   notes field of its lead.status_changed audit entries. Text becomes "[removed]"; open follow-ups
 *   are cancelled. Audit entries themselves are never deleted.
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
 *   an older version can still have dealer notes, timeline notes, notifications or audit notes.
 *
 * The work itself lives in includes/ and runs through sdCronRun() (includes/cron.php), the same
 * runner as Admin → Scheduled jobs → "Run now". Each run is recorded in cron_runs (0028), and a
 * run that starts while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

sdCronCli('popia_scrub');
