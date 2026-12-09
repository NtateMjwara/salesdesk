<?php
/**
 * SalesDesk — reach badges, nightly (paid distribution step 2, 0039).
 *
 * Run daily at 03:20 via crontab:
 *   20 3 * * * php /path/to/salesdesk/cron/reach-nightly.php >> /path/to/logs/reach.log 2>&1
 *
 * Works out each broker's reach (verified followers + desk car views, 90 days) and leads, sets their Silver / Gold /
 * Platinum badge (one month's grace when it drops), and sends verified accounts back for their 90-day check.
 * Since 0053 it also works out each broker's tier (Bronze / Silver / Gold, includes/tiers.php): promotion the night a
 * broker qualifies on unique desk visitors or confirmed leads (followers never count since 9 Dec 2026), the monthly
 * check on the 1st, and the last follower audits from before then. Once the new pricing is live the tier
 * replaces the badge. The work
 * is in includes/reach.php and runs through sdCronRun() (includes/cron.php), the same runner as Admin → Scheduled jobs
 * → "Run now".
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('reach_nightly');
