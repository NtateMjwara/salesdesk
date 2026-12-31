<?php
/**
 * SalesDesk — photo links, hourly (0086, docs/decisions/photo-links.md).
 *
 * Run every hour via crontab:
 *   47 * * * * php /path/to/salesdesk/cron/photo-links-hourly.php >> /path/to/logs/photo-links.log 2>&1
 *
 * Keeps imported cars' photos showing: renews photo links that ran out or are about to (Motus, Rola, Super Group), opens
 * the main photo of a few cars per dealer group and repairs what it can, and tells superadmins when it can't or when any
 * scheduled job has stopped working. The work is in includes/photo_links.php and runs through sdCronRun()
 * (includes/cron.php), like Admin → Scheduled jobs → "Run now".
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('photo_links');
