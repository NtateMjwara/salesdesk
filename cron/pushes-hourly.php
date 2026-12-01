<?php
/**
 * SalesDesk — pushes, hourly (paid distribution step 4, 0041).
 *
 * Run every hour via crontab:
 *   7 * * * * php /path/to/salesdesk/cron/pushes-hourly.php >> /path/to/logs/pushes.log 2>&1
 *
 * Renews pushed cars whose 30 days are up, ends placements (renewal off, not enough credit, car no longer for sale,
 * broker or business no longer eligible) and lapses Elite pushes not answered in 3 days (credit returned). The work is
 * in includes/pushes.php and runs through sdCronRun() (includes/cron.php), like Admin → Scheduled jobs → "Run now".
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('pushes_hourly');
