<?php
/**
 * SalesDesk — push fee payouts, monthly (paid distribution step 5, 0042).
 *
 * Run on the 1st of every month via crontab:
 *   40 5 1 * * php /path/to/salesdesk/cron/push-payouts-monthly.php >> /path/to/logs/push-payouts.log 2>&1
 *
 * Schedules one payout per broker with R500 or more in push fees (after the 10% fee) earned by the end of last month.
 * Smaller balances carry over to next month; brokers without a bank account are reminded. Superadmins pay the
 * scheduled payouts by EFT in Admin → Payouts. The work is in includes/push_earnings.php and runs through sdCronRun()
 * (includes/cron.php), like Admin → Scheduled jobs → "Run now". Safe to run again: nothing is scheduled twice.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

@set_time_limit(0);
sdCronCli('push_payouts_monthly');
