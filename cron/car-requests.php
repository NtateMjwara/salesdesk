<?php
/**
 * SalesDesk — car requests digest (buyer experience phase 4, 0036).
 *
 * Run daily at 07:40 via crontab (after the night's imports):
 *   40 7 * * * php /path/to/salesdesk/cron/car-requests.php >> /path/to/logs/car-requests.log 2>&1
 *
 * Emails each buyer with a confirmed car request the newly listed cars that match it, ends requests after 90 days and
 * removes unconfirmed ones after 7. The work is in includes/car_requests.php and runs through sdCronRun()
 * (includes/cron.php), the same runner as Admin → Scheduled jobs → "Run now".
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('car_requests_daily');
