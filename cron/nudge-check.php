<?php
/**
 * SalesDesk — Lead Nudge Cron Job
 *
 * Run daily via crontab:
 *   0 8 * * * php /var/www/salesdesk/cron/nudge-check.php >> /var/log/salesdesk/nudge.log 2>&1
 *
 * What this does:
 *   Scans open leads (not closed/lost) and fires reminder nudges
 *   to the dealer when no progress has been made within:
 *     48 hours → email + in-app notification
 *     5 days   → email + in-app notification
 *     10 days  → admin flag only (no dealer email, per spec)
 *
 * Idempotency (D-06):
 *   nudges table has UNIQUE KEY (lead_id, nudge_type).
 *   We use INSERT IGNORE — if the row already exists the nudge
 *   was already sent and we silently skip. Zero risk of re-sending.
 *
 * Reads threshold hours from platform_config so they can be
 * changed without a code deploy.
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

sdCronCli('nudge_check');
