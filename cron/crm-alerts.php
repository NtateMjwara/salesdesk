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

sdCronCli('crm_alerts');
