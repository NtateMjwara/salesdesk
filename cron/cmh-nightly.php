<?php
/**
 * SalesDesk — nightly CMH Group stock job (0050).
 *
 * Run daily via crontab (22:20):
 *   20 22 * * * php /path/to/salesdesk/cron/cmh-nightly.php >> /path/to/logs/cmh-nightly.log 2>&1
 *
 * Reads CMH Group's car list from WordPress's public feed and every car's price from WooCommerce's store feed, then the
 * car pages that are new or changed (one at a time, with a pause, for up to about 55 minutes; the first complete read
 * of ~1 900 pages takes two or three nights), into cmh_stock, and the dealer list's addresses every 30 days. Then refreshes
 * every dealership with CMH import switched on, from its CMH dealership and commissions. The work is in includes/cmh.php and runs through sdCronRun() (includes/cron.php), the same
 * runner as Admin → Scheduled jobs → "Run now". A run that starts while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('cmh_nightly');
