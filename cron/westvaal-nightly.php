<?php
/**
 * SalesDesk — nightly Westvaal Motor Group stock job.
 *
 * Run daily via crontab (01:30):
 *   30 1 * * * php /path/to/salesdesk/cron/westvaal-nightly.php >> /path/to/logs/westvaal-nightly.log 2>&1
 *
 * Reads Westvaal's used and demo stock pages and the car pages it hasn't read yet into westvaal_stock (0030), then
 * refreshes every dealership with Westvaal import switched on from its last import's branch and commission. The
 * first run reads about 900 car pages (roughly 20 minutes); later runs only read new cars. The work is in
 * includes/westvaal.php and runs through sdCronRun() (includes/cron.php), the same runner as
 * Admin → Scheduled jobs → "Run now". A run that starts while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('westvaal_nightly');
