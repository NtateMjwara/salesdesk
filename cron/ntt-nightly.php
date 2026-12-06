<?php
/**
 * SalesDesk — nightly NTT Motor Group stock job (0048).
 *
 * Run daily via crontab (21:40):
 *   40 21 * * * php /path/to/salesdesk/cron/ntt-nightly.php >> /path/to/logs/ntt-nightly.log 2>&1
 *
 * Reads NTT Motor Group's car list from WordPress's public feed, then the car pages that are new or changed (one at a
 * time, with a pause, for up to about 55 minutes; the first complete read of ~2 400 pages takes a couple of nights),
 * into ntt_stock, and dealership addresses every 30 days. Then refreshes every dealership with NTT import switched on,
 * from its NTT dealership and commissions. The work is in includes/ntt.php and runs through sdCronRun() (includes/cron.php), the same
 * runner as Admin → Scheduled jobs → "Run now". A run that starts while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('ntt_nightly');
