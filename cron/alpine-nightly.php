<?php
/**
 * SalesDesk — nightly Alpine Motor Group stock job (0059).
 *
 * Run daily via crontab (00:20):
 *   20 0 * * * php /path/to/salesdesk/cron/alpine-nightly.php >> /path/to/logs/alpine-nightly.log 2>&1
 *
 * Reads Alpine's new, used and demo stock from the stock service their website uses into alpine_stock, then
 * refreshes every dealership with Alpine import switched on, from its Alpine dealership and commissions. About
 * 3 requests, under a minute in all. Cars with no photos aren't listed. The work is in includes/alpine.php and runs through sdCronRun()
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
sdCronCli('alpine_nightly');
