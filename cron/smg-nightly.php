<?php
/**
 * SalesDesk — nightly SMG stock job (0062).
 *
 * Run daily via crontab (03:10):
 *   10 3 * * * php /path/to/salesdesk/cron/smg-nightly.php >> /path/to/logs/smg-nightly.log 2>&1
 *
 * Reads SMG's branch list and WooCommerce's public product feed (~19 requests: every vehicle's price and photos) into
 * smg_stock, then the car pages that are new or weren't read for 14 days (one at a time with a pause, for up to ~40
 * minutes; the first full read of ~1 875 pages takes about a week). Then refreshes every dealership with SMG
 * import switched on, from its SMG branch and commissions. Only cars come in (no boats or motorbikes); cars with no
 * photos aren't listed. The work is in includes/smg.php and runs through sdCronRun() (includes/cron.php), the same
 * runner as Admin → Scheduled jobs → "Run now". A run that starts while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('smg_nightly');
