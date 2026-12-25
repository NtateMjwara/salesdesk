<?php
/**
 * SalesDesk — private sellers, daily (phase 2, 0072).
 *
 * Run daily at 09:20 via crontab:
 *   20 9 * * * php /path/to/salesdesk/cron/private-sellers-daily.php >> /path/to/logs/private-sellers.log 2>&1
 *
 * Asks private sellers every 2 weeks whether their car is still for sale (hides it after 7 days with no answer), ends
 * dealership offers that ran out, and emails each dealership the new private cars taking offers in its province.
 * The work is in includes/private_offers.php and runs through sdCronRun() (includes/cron.php), the same runner as
 * Admin → Scheduled jobs → "Run now".
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('private_daily');
