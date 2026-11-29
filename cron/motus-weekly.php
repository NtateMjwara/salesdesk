<?php
/**
 * SalesDesk — weekly Motus stock refresh.
 *
 * Run weekly via crontab (Mondays at 04:00):
 *   0 4 * * 1 php /path/to/salesdesk/cron/motus-weekly.php >> /path/to/logs/motus-weekly.log 2>&1
 *
 * Re-imports stock for every active dealership with Motus import switched on, with the settings of its
 * own last Motus import (showroom page, branch name, commission for new cars). The work is in
 * includes/motus_weekly.php and runs through sdCronRun() (includes/cron.php), the same runner as
 * Admin → Scheduled jobs → "Run now". Each run is recorded in cron_runs (0028); a run that starts while
 * the previous one is still busy is skipped. Each dealership refreshed is audited as
 * vehicle_import.scheduled.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('motus_weekly');
