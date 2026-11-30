<?php
/**
 * SalesDesk — weekly stock email for brokers (0031).
 *
 * Run hourly on Mondays from 07:00 via crontab (after the Motus refresh at 04:00 and the
 * Westvaal stock at 01:30):
 *   0 7-17 * * 1 php /path/to/salesdesk/cron/broker-stock-weekly.php >> /path/to/logs/broker-stock-weekly.log 2>&1
 *
 * Each run waits for any import still running, emails up to SD_STOCK_DIGEST_PER_RUN brokers and
 * skips brokers already emailed this week, so the later runs finish the list and nobody gets two.
 * The work is in includes/stock_digest.php and runs through sdCronRun() (includes/cron.php), the same
 * runner as Admin → Scheduled jobs → "Run now". Each run is recorded in cron_runs (0028).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('broker_stock_weekly');
