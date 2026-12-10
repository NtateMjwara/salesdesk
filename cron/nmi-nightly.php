<?php
/**
 * SalesDesk — nightly NMI stock job (0058).
 *
 * Run daily via crontab (20:50):
 *   50 20 * * * php /path/to/salesdesk/cron/nmi-nightly.php >> /path/to/logs/nmi-nightly.log 2>&1
 *
 * Reads the car lists of MyWheels (NMI's used cars) and NMI's brand sites (new cars) from WordPress's public feeds, then
 * the car pages never read and those not read for 3 days (one at a time, with a pause, for up to about 55 minutes; the
 * first complete read of ~1 500 pages takes a night or two), into nmi_stock. Then refreshes every dealership with NMI
 * import switched on, from its NMI dealership and commissions. The work is in includes/nmi.php and runs through sdCronRun() (includes/cron.php), the same
 * runner as Admin → Scheduled jobs → "Run now". A run that starts while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('nmi_nightly');
