<?php
/**
 * SalesDesk — Communications, hourly (0065, docs/decisions/communications.md).
 *
 * Run every hour via crontab:
 *   27 * * * * php /path/to/salesdesk/cron/comms-hourly.php >> /path/to/logs/comms.log 2>&1
 *
 * Sends scheduled announcements when their time comes, sends waiting announcement emails (SD_COMMS_EMAILS_PER_HOUR
 * a run), clears the details of broker invites older than 7 days, deletes message conversations with no new message
 * in 2 years, and deletes contact form messages 12 months after they were sent (0068). The work is in
 * includes/announcements.php, includes/comms.php, includes/messages.php and includes/contact.php and runs through sdCronRun() (includes/cron.php), like Admin → Scheduled jobs → "Run now".
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('comms_hourly');
