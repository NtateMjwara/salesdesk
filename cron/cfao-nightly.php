<?php
/**
 * SalesDesk — nightly CFAO Mobility stock job (0047).
 *
 * Run daily via crontab (23:10):
 *   10 23 * * * php /path/to/salesdesk/cron/cfao-nightly.php >> /path/to/logs/cfao-nightly.log 2>&1
 *
 * Reads CFAO Mobility's vehicle sitemaps, then the car pages that are new or changed (one at a time, with a pause,
 * for up to about 55 minutes; the first complete read of ~6 100 pages takes several nights, each run carrying on where
 * the last stopped), into cfao_stock. Then refreshes every dealership with CFAO import switched on, from its CFAO
 * branch and commissions. The work is in includes/cfao.php and runs through sdCronRun() (includes/cron.php), the same
 * runner as Admin → Scheduled jobs → "Run now". A run that starts while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('cfao_nightly');
