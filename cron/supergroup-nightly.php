<?php
/**
 * SalesDesk — nightly Super Group Dealerships stock job (0061).
 *
 * Run daily via crontab (02:40):
 *   40 2 * * * php /path/to/salesdesk/cron/supergroup-nightly.php >> /path/to/logs/supergroup-nightly.log 2>&1
 *
 * Reads Super Group's stock list (one page, ~2 200 cars) into supergroup_stock, then the car pages that are new, whose
 * photo links are about to expire, or that weren't read for 10 days (one at a time with a pause, for up to ~40 minutes;
 * the first full read of ~2 200 pages takes about three nights). Then refreshes every dealership with Super Group
 * import switched on, from its Super Group dealership and commissions; that also puts the renewed photo links on its
 * listings. Cars with no photos aren't listed. The work is in includes/supergroup.php and runs through sdCronRun()
 * (includes/cron.php), the same runner as Admin → Scheduled jobs → "Run now". A run that starts while the previous
 * one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('supergroup_nightly');
