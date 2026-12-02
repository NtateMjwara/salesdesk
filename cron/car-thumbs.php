<?php
/**
 * SalesDesk — photo thumbnails (Dec 2026 front-end audit, finding 2).
 *
 * Run once a day via crontab, e.g. 03:50:
 *   50 3 * * * php /path/to/salesdesk/cron/car-thumbs.php >> /path/to/logs/car-thumbs.log 2>&1
 *
 * Makes the 640 px WebP card copies of hand-uploaded car photos that don't have one yet (photos from before
 * thumbnails existed, or whose copy failed at upload). Imported and linked photos are left alone. The work is in
 * includes/car_thumbs.php and runs through sdCronRun() (includes/cron.php), like Admin → Scheduled jobs → "Run now".
 * Each run stops after about 50 seconds; run it again until it reports every photo done. Safe to run any time.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

sdCronCli('photo_thumbs');
