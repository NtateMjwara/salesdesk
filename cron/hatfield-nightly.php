<?php
/**
 * SalesDesk — nightly Hatfield Motor Group stock job (0046).
 *
 * Run daily via crontab (00:50):
 *   50 0 * * * php /path/to/salesdesk/cron/hatfield-nightly.php >> /path/to/logs/hatfield-nightly.log 2>&1
 *
 * Reads Hatfield's new, used and demo stock from the stock service their website uses into hatfield_stock, then
 * refreshes every dealership with Hatfield import switched on, from its Hatfield dealership and commissions. About
 * 25 requests, a few minutes in all. The work is in includes/hatfield.php and runs through sdCronRun()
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
sdCronCli('hatfield_nightly');
