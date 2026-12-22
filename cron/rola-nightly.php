<?php
/**
 * SalesDesk — nightly Rola Motors stock job (0069).
 *
 * Run daily via crontab (04:40):
 *   40 4 * * * php /path/to/salesdesk/cron/rola-nightly.php >> /path/to/logs/rola-nightly.log 2>&1
 *
 * Reads Rola's stock list (/cars-for-sale/, one page, ~1 060 cars) into rola_stock, then the car pages that are new,
 * whose photo links are about to expire, or that weren't read for 10 days (one at a time with a pause, cars at
 * dealerships on SalesDesk first; the first full read of ~1 060 pages takes about 45 minutes, so up to two nights).
 * Then refreshes every dealership with Rola import switched on, from its Rola dealership and commissions; that also
 * puts the renewed photo links on its listings. Cars with no photos aren't listed. The work is in includes/rola.php and
 * runs through sdCronRun() (includes/cron.php), the same runner as Admin → Scheduled jobs → "Run now". A run that
 * starts while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('rola_nightly');
