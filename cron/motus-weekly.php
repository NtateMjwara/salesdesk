<?php
/**
 * SalesDesk — OLD weekly Motus refresh, kept so a crontab that still has its line keeps working.
 *
 * Since 0049 (6 Dec 2026) Motus stock comes from Motus Select every night: cron/motus-nightly.php, job "motus_nightly".
 * This file runs that same job. Replace the old crontab line
 *   0 4 * * 1 php /path/to/salesdesk/cron/motus-weekly.php …
 * with the one shown in Admin → Scheduled jobs (cron/motus-nightly.php, daily at 04:10), then this file can go.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('motus_nightly');
