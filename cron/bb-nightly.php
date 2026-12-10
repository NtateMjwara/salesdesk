<?php
/**
 * SalesDesk — nightly BB Motor Group stock job (0060).
 *
 * Run daily via crontab (19:50):
 *   50 19 * * * php /path/to/salesdesk/cron/bb-nightly.php >> /path/to/logs/bb-nightly.log 2>&1
 *
 * Reads the list of BB's dealership sites from bbgroup.co.za/branches/, each site's used-car sitemap and (weekly) its
 * branch code, then the car pages that are new or changed (one at a time, with a pause, for up to about 55 minutes; the
 * first complete read of ~520 pages takes two nights), into bb_stock. Then refreshes every dealership with BB
 * import switched on, from its BB branch and commission. The work is in includes/bb.php and runs through sdCronRun()
 * (includes/cron.php), the same runner as Admin → Scheduled jobs → "Run now". A run that starts while the previous one
 * is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('bb_nightly');
