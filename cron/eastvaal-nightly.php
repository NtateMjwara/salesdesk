<?php
/**
 * SalesDesk — nightly Eastvaal stock job (0063).
 *
 * Run daily via crontab (01:50):
 *   50 1 * * * php /path/to/salesdesk/cron/eastvaal-nightly.php >> /path/to/logs/eastvaal-nightly.log 2>&1
 *
 * Reads Eastvaal's dealer and condition lists and car list from WordPress's public feed (~10 requests) into
 * eastvaal_stock, then the car pages that are new, changed or not read for 14 days (one at a time with a pause; cars at
 * dealerships on SalesDesk first; the first full read of ~650 pages takes about half an hour), then one dealership page
 * per dealership for its address (monthly). Then refreshes every dealership with Eastvaal import switched on, from its
 * Eastvaal dealership and commissions. Cars with no photos aren't listed. The work is in includes/eastvaal.php and runs
 * through sdCronRun() (includes/cron.php), the same runner as Admin → Scheduled jobs → "Run now". A run that starts
 * while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('eastvaal_nightly');
