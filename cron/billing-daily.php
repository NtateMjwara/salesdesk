<?php
/**
 * SalesDesk — Daily billing housekeeping  (plans Phase 3)
 *
 * Run once a day (cPanel → Cron Jobs), e.g. 02:15:
 *   15 2 * * * php /home/USER/public_html/cron/billing-daily.php >> /home/USER/logs/billing.log 2>&1
 *
 * What it does:
 *   • 0026 (includes/invoicing.php → sdInvoiceDaily()): invoiced businesses
 *     get next month's invoice a week before it starts (emailed with EFT
 *     details); overdue invoices mark the plan past due and remind the
 *     business and superadmins
 * Then (includes/billing.php → sdBillingLapse()):
 *   • subscriptions past their paid-through date → back to Free
 *     (row removed, audited as plan.changed, the broker gets a notice)
 *   • unfinished PayFast checkouts older than 2 days → expired
 *   • 3b (includes/plan_grace.php → sdGraceDaily()): accounts over a plan
 *     limit get a 7-day window; when it ends, extra desk cars are paused
 *     (parked, never deleted) and extra Enterprise dealerships stop adding
 *     new cars; parked cars come back as soon as there's room
 *   • 4a (includes/vip_network.php → sdVipDaily()): network-only cars are
 *     in force only while their business has VIP perks; desk rows of
 *     brokers outside the network are paused, and come back when allowed
 *
 * Plan access already stops at the paid-through date without this job
 * (sdSubscriptionGrants checks the date on every request); the job tidies
 * up and tells people. Safe to run more than once a day.
 *
 * The work itself lives in includes/ and runs through sdCronRun() (includes/cron.php), the same
 * runner as Admin → Scheduled jobs → "Run now". Each run is recorded in cron_runs (0028), and a
 * run that starts while the previous one is still busy is skipped.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/functions.php';
require_once $root . '/includes/cron.php';

sdCronCli('billing_daily');
