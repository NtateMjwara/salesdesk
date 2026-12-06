<?php
/**
 * SalesDesk — nightly Motus stock job, from Motus Select (0049).
 *
 * Run daily via crontab (04:10):
 *   10 4 * * * php /path/to/salesdesk/cron/motus-nightly.php >> /path/to/logs/motus-nightly.log 2>&1
 *
 * Reads Motus Select's vehicle sitemap (Motus's used and demo cars across all brands), then the car pages that are new
 * or haven't been read for 5 days (one at a time, with a pause, for up to about 55 minutes; the first complete read of
 * ~6 400 pages takes several nights), into motus_stock. Links the Motus dealerships SalesDesk already had to their
 * Motus Select dealership by name, then refreshes every dealership with Motus import switched on, from its Motus Select
 * dealership and commissions. The work is in includes/motus_select.php and runs through sdCronRun()
 * (includes/cron.php), the same runner as Admin → Scheduled jobs → "Run now". A run that starts while the previous one
 * is still busy is skipped. Before 0049 has run, it runs the old weekly showroom refresh instead, on Mondays.
 * Replaces cron/motus-weekly.php (which now runs this same job, for servers whose crontab still has the old line).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('motus_nightly');
