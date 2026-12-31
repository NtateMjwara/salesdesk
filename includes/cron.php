<?php
/**
 * SalesDesk — scheduled jobs (0028). One runner for every job, used by the scripts in cron/
 * (started by the server's crontab) and by Admin → Scheduled jobs ("Run now"), so both paths
 * run the same code, refuse to overlap, and are recorded in cron_runs.
 *
 * Mutators return [bool, string]. Guard: sdCronReady() (the cron_runs table). Before 0028 the
 * jobs still run; they just aren't recorded.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

/**
 * The jobs. 'every' is the expected gap between runs in minutes (used to warn when cron has
 * stopped); 'cron' is the crontab schedule shown on the admin page; 'lock' is a MySQL lock name.
 * 'long' jobs can take longer than a web request is allowed to (the host cuts requests off after
 * about a minute), so "Run now" starts them in the background (sdCronStartBackground()).
 */
const SD_CRON_JOBS = [
    'crm_alerts' => [
        'label'  => 'CRM alerts',
        'what'   => 'Untouched and gone-quiet lead alerts, follow-up reminders, the 08:00 morning summary on business days, and telling a dealership once when a car an importer marked sold still has open leads.',
        'script' => 'cron/crm-alerts.php',
        'cron'   => '0,15,30,45 * * * *',
        'when'   => 'Every 15 minutes',
        'every'  => 15,
        'lock'   => 'sd_crm_alerts',
        'log'    => 'crm-alerts.log',
    ],
    'billing_daily' => [
        'label'  => 'Billing (daily)',
        'what'   => 'Checks with Stitch on online payments and payouts whose notification never arrived, issues Enterprise invoices, lapses ended subscriptions, closes plan-downgrade windows and keeps network-only cars in step. Once the new pricing is live: adds any included listing credit a paid plan is due and keeps exec seats in step with each plan.',
        'script' => 'cron/billing-daily.php',
        'cron'   => '15 2 * * *',
        'when'   => 'Daily at 02:15',
        'every'  => 1440,
        'lock'   => 'sd_cron_billing_daily',
        'log'    => 'billing.log',
    ],
    'nudge_check' => [
        'label'  => 'Lead nudges (daily)',
        'what'   => 'Flags leads with no progress for 10 days to admins, and reminds dealerships once about a sales exec join request waiting 2 days. (Before the CRM is installed it also sends the 48-hour and 5-day dealer nudges.)',
        'script' => 'cron/nudge-check.php',
        'cron'   => '0 8 * * *',
        'when'   => 'Daily at 08:00',
        'every'  => 1440,
        'lock'   => 'sd_cron_nudge_check',
        'log'    => 'nudge.log',
    ],
    'popia_scrub' => [
        'label'  => 'POPIA clean-up (weekly)',
        'what'   => 'Clears buyer personal details from leads older than the retention period, deletes client locks that ran out and buyer accounts unused for 24 months, and clears old IP addresses (visitor records and car views after 90 days, the audit log after 12 months, failed sign-ins after 30 days).',
        'script' => 'cron/popia-scrub.php',
        'cron'   => '0 2 * * 0',
        'when'   => 'Sundays at 02:00',
        'every'  => 10080,
        'lock'   => 'sd_cron_popia_scrub',
        'log'    => 'popia.log',
    ],
    'motus_nightly' => [
        'label'  => 'Motus stock (nightly)',
        'what'   => 'Reads Motus Select\'s vehicle sitemap (Motus\'s used and demo cars, all brands) and the car pages that are new or not read for 5 days (one at a time, up to about 55 minutes; the first complete read of ~6 400 pages takes several nights), links the Motus dealerships SalesDesk already had by name, then refreshes every dealership with Motus import switched on: new cars added, prices updated, cars gone from the site marked sold. Before 0049 it runs the old weekly showroom refresh instead, on Mondays.',
        'script' => 'cron/motus-nightly.php',
        'cron'   => '10 4 * * *',
        'when'   => 'Daily at 04:10',
        'every'  => 1440,
        'lock'   => 'sd_cron_motus_nightly',
        'log'    => 'motus-nightly.log',
        'long'   => true,
    ],
    'westvaal_nightly' => [
        'label'  => 'Westvaal stock (nightly)',
        'what'   => 'Reads Westvaal Motor Group\'s used and demo stock pages and the car pages it hasn\'t read yet (branch, photos, features), then refreshes every dealership with Westvaal import switched on: new cars added, prices updated, cars gone from the site marked sold.',
        'script' => 'cron/westvaal-nightly.php',
        'cron'   => '30 1 * * *',
        'when'   => 'Daily at 01:30',
        'every'  => 1440,
        'lock'   => 'sd_cron_westvaal_nightly',
        'log'    => 'westvaal-nightly.log',
        'long'   => true,
    ],
    'hatfield_nightly' => [
        'label'  => 'Hatfield stock (nightly)',
        'what'   => 'Reads Hatfield Motor Group\'s new, used and demo stock (about 25 requests to the stock service their website uses), then refreshes every dealership with Hatfield import switched on: new cars added, prices updated, cars gone from the site marked sold.',
        'script' => 'cron/hatfield-nightly.php',
        'cron'   => '50 0 * * *',
        'when'   => 'Daily at 00:50',
        'every'  => 1440,
        'lock'   => 'sd_cron_hatfield_nightly',
        'log'    => 'hatfield-nightly.log',
        'long'   => true,
    ],
    'cfao_nightly' => [
        'label'  => 'CFAO stock (nightly)',
        'what'   => 'Reads CFAO Mobility\'s vehicle sitemaps and the car pages that are new or changed (one at a time, up to about 55 minutes; the first complete read takes several nights), then refreshes every dealership with CFAO import switched on: new cars added, prices updated, cars gone from the site marked sold.',
        'script' => 'cron/cfao-nightly.php',
        'cron'   => '10 23 * * *',
        'when'   => 'Daily at 23:10',
        'every'  => 1440,
        'lock'   => 'sd_cron_cfao_nightly',
        'log'    => 'cfao-nightly.log',
        'long'   => true,
    ],
    'ntt_nightly' => [
        'label'  => 'NTT stock (nightly)',
        'what'   => 'Reads NTT Motor Group\'s car list (WordPress\'s public feed) and the car pages that are new or changed (one at a time, up to about 55 minutes; the first complete read takes a couple of nights) and their dealerships\' addresses, then refreshes every dealership with NTT import switched on: new cars added, prices updated, cars gone from the site marked sold.',
        'script' => 'cron/ntt-nightly.php',
        'cron'   => '40 21 * * *',
        'when'   => 'Daily at 21:40',
        'every'  => 1440,
        'lock'   => 'sd_cron_ntt_nightly',
        'log'    => 'ntt-nightly.log',
        'long'   => true,
    ],
    'cmh_nightly' => [
        'label'  => 'CMH stock (nightly)',
        'what'   => 'Reads CMH Group\'s car list and every car\'s current price (WordPress\'s and WooCommerce\'s public feeds, about 40 requests), the car pages that are new or changed (one at a time, up to about 55 minutes; the first complete read of ~1 900 pages takes two or three nights) and the dealer list\'s addresses, then refreshes every dealership with CMH import switched on: new cars added, prices updated, cars gone from the site marked sold.',
        'script' => 'cron/cmh-nightly.php',
        'cron'   => '20 22 * * *',
        'when'   => 'Daily at 22:20',
        'every'  => 1440,
        'lock'   => 'sd_cron_cmh_nightly',
        'log'    => 'cmh-nightly.log',
        'long'   => true,
    ],
    'nmi_nightly' => [
        'label'  => 'NMI stock (nightly)',
        'what'   => 'Reads the car lists of MyWheels (NMI\'s used cars) and NMI\'s brand sites (new cars) from WordPress\'s public feeds, then the car pages never read and those not read for 3 days (one at a time, up to about 55 minutes; the first complete read of ~1 500 pages takes a night or two), then refreshes every dealership with NMI import switched on: new cars added, prices updated, cars gone from the sites marked sold.',
        'script' => 'cron/nmi-nightly.php',
        'cron'   => '50 20 * * *',
        'when'   => 'Daily at 20:50',
        'every'  => 1440,
        'lock'   => 'sd_cron_nmi_nightly',
        'log'    => 'nmi-nightly.log',
        'long'   => true,
    ],
    'alpine_nightly' => [
        'label'  => 'Alpine stock (nightly)',
        'what'   => 'Reads Alpine Motor Group\'s new, used and demo stock (about 3 requests to the iX stock service their website uses), then refreshes every dealership with Alpine import switched on: new cars added, prices updated, cars gone from the site marked sold, cars with no photos left out.',
        'script' => 'cron/alpine-nightly.php',
        'cron'   => '20 0 * * *',
        'when'   => 'Daily at 00:20',
        'every'  => 1440,
        'lock'   => 'sd_cron_alpine_nightly',
        'log'    => 'alpine-nightly.log',
        'long'   => true,
    ],
    'bb_nightly' => [
        'label'  => 'BB stock (nightly)',
        'what'   => 'Reads BB Motor Group\'s used cars from its dealership websites (each site\'s car list, then the car pages that are new or changed, one at a time with a pause, for up to about 55 minutes), then refreshes every dealership with BB import switched on: new cars added, prices updated, cars gone from the sites marked sold, cars with no photos left out.',
        'script' => 'cron/bb-nightly.php',
        'cron'   => '50 19 * * *',
        'when'   => 'Daily at 19:50',
        'every'  => 1440,
        'lock'   => 'sd_cron_bb_nightly',
        'log'    => 'bb-nightly.log',
        'long'   => true,
    ],
    'supergroup_nightly' => [
        'label'  => 'Super Group stock (nightly)',
        'what'   => 'Reads Super Group Dealerships\' stock list (one page), then the car pages that are new or whose photo links are about to expire (one at a time with a pause, up to about 40 minutes), then refreshes every dealership with Super Group import switched on: new cars added, prices and photo links updated, cars gone from the site marked sold, cars with no photos left out.',
        'script' => 'cron/supergroup-nightly.php',
        'cron'   => '40 2 * * *',
        'when'   => 'Daily at 02:40',
        'every'  => 1440,
        'lock'   => 'sd_cron_supergroup_nightly',
        'log'    => 'supergroup-nightly.log',
        'long'   => true,
    ],
    'smg_nightly' => [
        'label'  => 'SMG stock (nightly)',
        'what'   => 'Reads SMG\'s branch list and product feed (about 20 requests: every vehicle\'s price and photos), then the car pages that are new or not read for 14 days (one at a time with a pause, up to about 40 minutes), then refreshes every dealership with SMG import switched on: new cars added, prices updated, cars gone from the site marked sold. Only cars (no boats or motorbikes); cars with no photos left out.',
        'script' => 'cron/smg-nightly.php',
        'cron'   => '10 3 * * *',
        'when'   => 'Daily at 03:10',
        'every'  => 1440,
        'lock'   => 'sd_cron_smg_nightly',
        'log'    => 'smg-nightly.log',
        'long'   => true,
    ],
    'eastvaal_nightly' => [
        'label'  => 'Eastvaal stock (nightly)',
        'what'   => 'Reads Eastvaal Motor Group\'s car list from WordPress\'s public feed (about 10 requests), then the car pages that are new or changed (one at a time with a pause, cars at dealerships on SalesDesk first), then refreshes every dealership with Eastvaal import switched on: new cars added, prices updated, cars gone from the site marked sold, cars with no photos left out.',
        'script' => 'cron/eastvaal-nightly.php',
        'cron'   => '50 1 * * *',
        'when'   => 'Daily at 01:50',
        'every'  => 1440,
        'lock'   => 'sd_cron_eastvaal_nightly',
        'log'    => 'eastvaal-nightly.log',
        'long'   => true,
    ],
    'rola_nightly' => [
        'label'  => 'Rola stock (nightly)',
        'what'   => 'Reads Rola Motors\' stock list (one page), then the car pages that are new or whose photo links are about to expire (one at a time with a pause, cars at dealerships on SalesDesk first, up to about 40 minutes), then refreshes every dealership with Rola import switched on: new cars added, prices and photo links updated, cars gone from the site marked sold, cars with no photos left out.',
        'script' => 'cron/rola-nightly.php',
        'cron'   => '40 4 * * *',
        'when'   => 'Daily at 04:40',
        'every'  => 1440,
        'lock'   => 'sd_cron_rola_nightly',
        'log'    => 'rola-nightly.log',
        'long'   => true,
    ],
    'photo_links' => [
        'label'  => 'Photo links (hourly)',
        'what'   => 'Keeps the photos of imported cars showing. Renews photo links that have run out or are about to (Motus, Rola, Super Group), then opens the main photo of 15 cars per dealer group, going round all cars in turn. A photo that doesn\'t open is repaired, or its car page is read again that night. Superadmins get a notification and an email when a group\'s photos can\'t be repaired, or when any scheduled job stops working. Takes a few minutes at most.',
        'script' => 'cron/photo-links-hourly.php',
        'cron'   => '47 * * * *',
        'when'   => 'Every hour at :47',
        'every'  => 60,
        'lock'   => 'sd_cron_photo_links',
        'log'    => 'photo-links.log',
        'long'   => true,
    ],
    'broker_stock_weekly' => [
        'label'  => 'Broker stock email (weekly)',
        'what'   => 'Emails each broker the new cars of the past week at the dealerships they work with, and how many desk cars sold. Hourly on Mondays from 07:00: waits while an import is still running, sends up to 150 per run, and never emails a broker twice in a week.',
        'script' => 'cron/broker-stock-weekly.php',
        'cron'   => '0 7-17 * * 1',
        'when'   => 'Mondays, hourly 07:00–17:00',
        'every'  => 10080,
        'lock'   => 'sd_cron_broker_stock_weekly',
        'log'    => 'broker-stock-weekly.log',
        'long'   => true,
    ],
    'car_requests_daily' => [
        'label'  => 'Car requests (daily)',
        'what'   => 'Emails each buyer with a confirmed car request the new cars that match it (at most 6 per email, never the same car twice). Ends requests after 90 days and removes unconfirmed ones after 7 days.',
        'script' => 'cron/car-requests.php',
        'cron'   => '40 7 * * *',
        'when'   => 'Daily 07:40',
        'every'  => 1440,
        'lock'   => 'sd_cron_car_requests',
        'log'    => 'car-requests.log',
    ],
    'private_daily' => [
        'label'  => 'Private sellers (daily)',
        'what'   => 'Asks private sellers every 2 weeks whether their car is still for sale, hides cars with no answer after 7 days, ends dealership offers that ran out, and emails each dealership the new private cars taking offers in its province.',
        'script' => 'cron/private-sellers-daily.php',
        'cron'   => '20 9 * * *',
        'when'   => 'Daily at 09:20',
        'every'  => 1440,
        'lock'   => 'sd_cron_private_daily',
        'log'    => 'private-sellers.log',
    ],
    'reach_nightly' => [
        'label'  => 'Reach and broker tiers (nightly)',
        'what'   => 'Works out each broker’s reach (verified followers plus desk views) and leads over 90 days, and their Silver, Gold or Platinum badge. Sends verified accounts back for their 90-day check. Works out each broker’s tier (Bronze, Silver, Gold) from unique desk visitors and confirmed leads (followers are information for dealers only), with the monthly check on the 1st, and forgets desk visitors not seen for 180 days, the daily codes Analytics counts with, and expired lead confirmation codes. Once the new pricing is live, tiers replace the badges.',
        'script' => 'cron/reach-nightly.php',
        'cron'   => '20 3 * * *',
        'when'   => 'Daily 03:20',
        'every'  => 1440,
        'lock'   => 'sd_cron_reach',
        'log'    => 'reach.log',
    ],
    'pushes_hourly' => [
        'label'  => 'Paid listings (hourly)',
        'what'   => 'Renews paid listings whose 30 days are up (from the same credit), ends them when renewal is off, credit runs out or the car is no longer for sale, and lapses Elite paid listings not answered within 3 days (credit returned).',
        'script' => 'cron/pushes-hourly.php',
        'cron'   => '7 * * * *',
        'when'   => 'Every hour at :07',
        'every'  => 60,
        'lock'   => 'sd_cron_pushes',
        'log'    => 'pushes.log',
    ],
    'comms_hourly' => [
        'label'  => 'Communications (hourly)',
        'what'   => 'Sends scheduled announcements when their time comes, sends waiting announcement emails (up to 80 an hour, so the shared mail account isn’t overloaded), clears the name, address and source of broker invites older than 7 days, deletes message conversations with no new message in 2 years, deletes contact form messages 12 months after they were sent, and from 06:00 emails the morning reminder of private-car viewings booked for that day.',
        'script' => 'cron/comms-hourly.php',
        'cron'   => '27 * * * *',
        'when'   => 'Every hour at :27',
        'every'  => 60,
        'lock'   => 'sd_cron_comms',
        'log'    => 'comms.log',
        'long'   => true,
    ],
    'push_payouts_monthly' => [
        'label'  => 'Listing fee payouts (monthly)',
        'what'   => 'On the 1st, schedules a payout for every broker with R500 or more in listing fees earned by the end of last month (after the 10% fee). Smaller balances carry over; brokers without a bank account are reminded. Superadmins then pay them in Admin → Payouts.',
        'script' => 'cron/push-payouts-monthly.php',
        'cron'   => '40 5 1 * *',
        'when'   => 'Monthly, 1st at 05:40',
        'every'  => 44640,
        'lock'   => 'sd_cron_push_payouts',
        'log'    => 'push-payouts.log',
    ],
    'photo_thumbs' => [
        'label'  => 'Photo thumbnails',
        'what'   => 'Makes the small card copies (640 px WebP) of car photos uploaded by hand that don’t have one yet: photos uploaded before thumbnails existed, or whose copy failed. Imported and linked photos are left as they are. Then makes photo fingerprints for Admin’s private-car checks (every photo of a private car, the first two of other cars on sale; only a number is kept) and removes those of cars sold over 30 days ago. Runs for about three minutes and carries on the next night; Run now speeds up the first catch-up.',
        'script' => 'cron/car-thumbs.php',
        'cron'   => '50 3 * * *',
        'when'   => 'Daily at 03:50',
        'every'  => 1440,
        'lock'   => 'sd_cron_photo_thumbs',
        'log'    => 'car-thumbs.log',
    ],
];
const SD_CRON_KEEP_DAYS = 90;
const SD_CRON_OUTPUT_MAX = 60000;   // characters kept per run

/** The cron_runs table (0028) is there. */
function sdCronReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('cron_runs');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** Do one job's work. Returns its log lines; throws on failure. */
function sdCronJobWork(string $job, string $operator): array
{
    $inc = __DIR__;
    switch ($job) {
        case 'crm_alerts':
            require_once $inc . '/crm.php';
            require_once $inc . '/lead_outcomes.php';   // 0057 audit: cars that sold with open leads
            // The watchdog runs from two jobs, so it still speaks up when one of them is the job that stopped.
            return array_merge(sdCrmAlertsRun(), sdCrmDigestRun(), sdSaleSoldCarNotices(), sdCronWatchdog());
        case 'billing_daily':
            require_once $inc . '/billing.php';
            require_once $inc . '/plan_grace.php';
            require_once $inc . '/vip_network.php';
            require_once $inc . '/invoicing.php';
            require_once $inc . '/stitch_payments.php';
            require_once $inc . '/plan_credit.php';   // 0052 (new pricing)
            require_once $inc . '/bank_statement.php';   // 0079 (with account_payments.php)
            require_once $inc . '/exec_seats.php';
            // Order matters: catch up on Stitch (missed webhooks, failed or cancelled card subscriptions), issue invoices and
            // flag overdue ones, then the lapse; then included credit and exec seats for whatever plans are left.
            return array_merge(sdStitchReconcilePayments(), sdStitchReconcileSubscriptions(), sdInvoiceDaily(), sdAccountsDaily(), sdBankLinesTidy(), sdBillingLapse(), sdGraceDaily(), sdVipDaily(),
                               sdPlanCreditDaily(), sdExecSeatsDaily());
        case 'nudge_check':
            require_once $inc . '/nudges.php';
            require_once $inc . '/exec_lifecycle.php';   // 0057 audit (C3): join requests waiting 2 days
            return array_merge(sdNudgeCheckRun(), sdExecRequestReminders());
        case 'popia_scrub':
            require_once $inc . '/popia.php';
            require_once $inc . '/client_locks.php';   // 0067: client locks that ran out
            require_once $inc . '/buyer_accounts.php'; // 0070: buyer accounts unused for 24 months
            require_once $inc . '/broker_memory.php';  // 0081: the broker who brought a buyer, after 90 days
            return array_merge(sdPopiaWeeklyJob($operator), sdClientLocksPrune(), sdMemPrune(), sdBuyerAccountsPrune(), sdPopiaClearOldIps());
        case 'motus_nightly':
            require_once $inc . '/motus_select.php';
            if (sdMotusSelectReady()) {
                return sdMotusSelectNightlyRun($operator);
            }
            // Before 0049: the old weekly refresh from each dealership's showroom address, on Mondays (or Run now).
            if ($operator === 'cron' && date('N') !== '1') {
                return ['Motus Select isn’t installed yet (run 0049 in Admin → Database updates). Until then the old Motus refresh runs on Mondays only.'];
            }
            require_once $inc . '/motus_weekly.php';
            return sdMotusWeeklyRun($operator);
        case 'westvaal_nightly':
            require_once $inc . '/westvaal.php';
            return sdWestvaalNightlyRun($operator);
        case 'hatfield_nightly':
            require_once $inc . '/hatfield.php';
            return sdHatfieldNightlyRun($operator);
        case 'cfao_nightly':
            require_once $inc . '/cfao.php';
            return sdCfaoNightlyRun($operator);
        case 'ntt_nightly':
            require_once $inc . '/ntt.php';
            return sdNttNightlyRun($operator);
        case 'cmh_nightly':
            require_once $inc . '/cmh.php';
            return sdCmhNightlyRun($operator);
        case 'nmi_nightly':
            require_once $inc . '/nmi.php';
            return sdNmiNightlyRun($operator);
        case 'alpine_nightly':
            require_once $inc . '/alpine.php';
            return sdAlpineNightlyRun($operator);
        case 'bb_nightly':
            require_once $inc . '/bb.php';
            return sdBbNightlyRun($operator);
        case 'supergroup_nightly':
            require_once $inc . '/supergroup.php';
            return sdSupergroupNightlyRun($operator);
        case 'smg_nightly':
            require_once $inc . '/smg.php';
            return sdSmgNightlyRun($operator);
        case 'eastvaal_nightly':
            require_once $inc . '/eastvaal.php';
            return sdEastvaalNightlyRun($operator);
        case 'rola_nightly':
            require_once $inc . '/rola.php';
            return sdRolaNightlyRun($operator);
        case 'photo_links':
            require_once $inc . '/photo_links.php';     // 0086
            return array_merge(sdCronWatchdog(), sdPhotoLinksRun());
        case 'broker_stock_weekly':
            require_once $inc . '/stock_digest.php';
            return sdStockDigestRun($operator);
        case 'car_requests_daily':
            require_once $inc . '/car_requests.php';
            return sdCarRequestsRun();
        case 'private_daily':
            require_once $inc . '/private_offers.php';   // 0072
            return sdPrivateDailyRun();
        case 'reach_nightly':
            require_once $inc . '/reach.php';
            require_once $inc . '/tiers.php';   // 0053: broker tiers (Bronze / Silver / Gold) and desk visitors
            require_once $inc . '/analytics.php';   // 0074: forget who was counted before today
            return array_merge(['Analytics: ' . sdAnPrune() . ' daily codes forgotten.'], sdReachRunNightly(), sdTierRunNightly());
        case 'pushes_hourly':
            require_once $inc . '/pushes.php';
            return sdPushesRun();
        case 'comms_hourly':
            require_once $inc . '/announcements.php';   // 0065: also loads comms.php
            require_once $inc . '/messages.php';        // 0066
            require_once $inc . '/contact.php';         // 0068
            require_once $inc . '/private_viewings.php'; // 0085
            return array_merge(sdAnnPublishDue(), sdAnnSendQueued(), sdCommsCleanupInvites(), sdMsgCleanupOld(), sdContactCleanupOld(),
                               sdPrivateViewingReminders());
        case 'push_payouts_monthly':
            require_once $inc . '/push_earnings.php';
            return sdPushPayoutsRunMonthly();
        case 'photo_thumbs':
            require_once $inc . '/car_thumbs.php';
            require_once $inc . '/private_checks.php';   // 0085: photo fingerprints
            return array_merge(sdCarThumbsBackfill(50.0), sdPhotoPrintsBackfill(120.0));
    }
    throw new InvalidArgumentException("Unknown job: {$job}");
}

/**
 * Run a job: take its lock (skip if another run is busy), record the run, do the work, record the
 * outcome. $trigger is 'cron' or 'manual'. Returns [status, lines] where status is ok | failed | skipped.
 */
function sdCronRun(string $job, string $trigger = 'cron', ?int $actorId = null): array
{
    if (!isset(SD_CRON_JOBS[$job])) {
        return ['failed', ["Unknown job: {$job}"]];
    }
    $def   = SD_CRON_JOBS[$job];
    $pdo   = Database::getInstance();
    $stamp = static fn(string $m): string => '[' . date('Y-m-d H:i:s') . '] ' . $m;
    $lines = [$stamp($def['label'] . ': start' . ($trigger === 'manual' ? ' (Run now)' : ''))];
    $track = sdCronReady();
    $runId = null;

    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$def['lock']]);
    if (!(int) $lock->fetchColumn()) {
        $lines[] = $stamp('Another run of this job is still busy, so this one was skipped.');
        if ($track) {
            $pdo->prepare("
                INSERT INTO cron_runs (job, trigger_type, triggered_by_user_id, started_at, finished_at, status, output)
                VALUES (?, ?, ?, NOW(), NOW(), 'skipped', ?)
            ")->execute([$job, $trigger, $actorId, implode("\n", $lines)]);
        }
        return ['skipped', $lines];
    }

    if ($track) {
        $pdo->prepare("INSERT INTO cron_runs (job, trigger_type, triggered_by_user_id, started_at, status) VALUES (?, ?, ?, NOW(), 'running')")
            ->execute([$job, $trigger, $actorId]);
        $runId = (int) $pdo->lastInsertId();
        sdCronRecordFatal($runId);
    }

    $status = 'ok';
    try {
        $operator = $trigger === 'manual' && $actorId ? 'superadmin:' . $actorId : 'cron';
        foreach (sdCronJobWork($job, $operator) as $note) {
            $lines[] = $stamp('  ' . $note);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk cron ' . $job . '] ' . $e->getMessage());
        $lines[] = $stamp('  ERROR: ' . $e->getMessage());
        $status = 'failed';
    }
    $lines[] = $stamp($def['label'] . ': ' . ($status === 'ok' ? 'done' : 'failed'));

    try {
        if ($runId) {
            $out = implode("\n", $lines);
            if (mb_strlen($out) > SD_CRON_OUTPUT_MAX) {
                $out = mb_substr($out, 0, SD_CRON_OUTPUT_MAX) . "\n… (output cut short)";
            }
            $pdo->prepare("UPDATE cron_runs SET finished_at = NOW(), status = ?, output = ? WHERE id = ?")
                ->execute([$status, $out, $runId]);
            $pdo->prepare("DELETE FROM cron_runs WHERE job = ? AND started_at < NOW() - INTERVAL " . SD_CRON_KEEP_DAYS . " DAY")
                ->execute([$job]);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk cron ' . $job . '] could not record the run: ' . $e->getMessage());
    } finally {
        $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$def['lock']]);
    }
    return [$status, $lines];
}

/**
 * When PHP itself ends a run (out of memory, out of time, a fatal error), nothing after it runs and the run would stay
 * "running" with no reason. This writes the reason on the run. A process the host kills outright can't be caught: that
 * shows as "Stopped before finishing" (sdCronHealth() 'stopped').
 */
function sdCronRecordFatal(int $runId): void
{
    register_shutdown_function(static function () use ($runId): void {
        $e = error_get_last();
        if (!$e || !in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }
        try {
            Database::getInstance()->prepare("
                UPDATE cron_runs SET finished_at = NOW(), status = 'failed', output = ? WHERE id = ? AND status = 'running'
            ")->execute(['[' . date('Y-m-d H:i:s') . '] ERROR: PHP stopped the job. ' . mb_substr($e['message'], 0, 1000)
                . ' (' . basename($e['file']) . ', line ' . $e['line'] . ')', $runId]);
        } catch (Throwable) {
            // the database went away with it: the run then shows as stopped before finishing
        }
    });
}

/**
 * The script was started by the server's cron (or from a shell), not by a web request. Many cPanel
 * hosts run cron commands with the CGI build of PHP (`php` there is php-cgi), so PHP_SAPI alone
 * isn't enough: a CGI run without a request method is a command-line run too.
 */
function sdCronIsCommandLine(): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }
    return str_starts_with(PHP_SAPI, 'cgi') && empty($_SERVER['REQUEST_METHOD']) && empty($_SERVER['GATEWAY_INTERFACE']);
}

/**
 * Entry point for the scripts in cron/: command line only, prints the log and exits 0 (ok/skipped)
 * or 1 (failed). `--run-now=<user id>` is how "Run now" starts a long job in the background
 * (sdCronSpawn()); the run is then recorded as that superadmin's Run now.
 */
function sdCronCli(string $job): never
{
    if (!sdCronIsCommandLine()) {
        http_response_code(404);
        exit;
    }
    ini_set('display_errors', '0');
    error_reporting(E_ALL);
    @set_time_limit(0);
    $trigger = 'cron';
    $actorId = null;
    foreach (array_slice((array) ($_SERVER['argv'] ?? []), 1) as $arg) {
        if (preg_match('/^--run-now=([1-9]\d{0,9})$/', (string) $arg, $m)) {
            $trigger = 'manual';
            $actorId = (int) $m[1];
            sdCronInBackground(true);
        }
    }
    [$status, $lines] = sdCronRun($job, $trigger, $actorId);
    echo implode(PHP_EOL, $lines), PHP_EOL;
    exit($status === 'failed' ? 1 : 0);
}

/**
 * Whether this run was started in the background by "Run now" (set once, read by the jobs that
 * size their work to the time they have, like the Westvaal crawl).
 */
function sdCronInBackground(?bool $set = null): bool
{
    static $on = false;
    if ($set !== null) {
        $on = $set;
    }
    return $on;
}

/** Another run of this job holds its lock right now (it's busy, on this server, from any process). */
function sdCronLockBusy(string $job): bool
{
    if (!isset(SD_CRON_JOBS[$job])) {
        return false;
    }
    try {
        $s = Database::getInstance()->prepare('SELECT IS_FREE_LOCK(?)');
        $s->execute([SD_CRON_JOBS[$job]['lock']]);
        return (string) $s->fetchColumn() === '0';
    } catch (Throwable) {
        return false;
    }
}

/**
 * Superadmin "Run now" from the admin page. The page checks requireSuperadmin(), CSRF and step-up.
 * Audited as cron.run_now.
 */
function sdCronRunNow(string $job, int $actorId): array
{
    if (!isset(SD_CRON_JOBS[$job])) {
        return [false, 'Unknown job. Nothing was run.'];
    }
    @set_time_limit(600);
    ignore_user_abort(true);   // finish the job even if the browser gives up waiting
    [$status, $lines] = sdCronRun($job, 'manual', $actorId);
    writeAuditLog('cron.run_now', 'cron', 0, null, ['job' => $job, 'status' => $status], $actorId);
    $label = SD_CRON_JOBS[$job]['label'];
    return match ($status) {
        'ok'      => [true,  "{$label} ran. Its log is below."],
        'skipped' => [false, "{$label} is already running (probably started by the server's cron). Try again in a minute."],
        default   => [false, "{$label} failed. The error is in its log below."],
    };
}

/**
 * The command-line PHP on this server, for the crontab lines and for starting jobs in the background.
 * The web PHP (PHP-FPM, LiteSpeed) can't run scripts, so look for the `php` that sits next to it:
 * on cPanel that's the same PHP version as the site (e.g. /opt/cpanel/ea-php82/root/usr/bin/php).
 * Returns null when none is found (the crontab lines then just say `php`).
 */
function sdCronPhpBinary(): ?string
{
    static $found = false;
    if ($found !== false) {
        return $found;
    }
    $candidates = [];
    if (PHP_BINARY !== '' && preg_match('/^php(\d[\d.]*)?$/', basename(PHP_BINARY))) {
        $candidates[] = PHP_BINARY;
    }
    $candidates[] = PHP_BINDIR . '/php';
    $ver = PHP_MAJOR_VERSION . PHP_MINOR_VERSION;
    $candidates[] = '/opt/cpanel/ea-php' . $ver . '/root/usr/bin/php';
    $candidates[] = '/opt/alt/php' . $ver . '/usr/bin/php';
    $candidates[] = '/usr/local/bin/php';
    $candidates[] = '/usr/bin/php';
    $found = null;
    foreach ($candidates as $c) {
        try {
            if (@is_file($c) && @is_executable($c)) {
                $found = $c;
                break;
            }
        } catch (Throwable) {
            // open_basedir can refuse to look; try the next one
        }
    }
    return $found;
}

/** Folder the crontab lines write their logs to (next to the site, not inside it). */
function sdCronLogDir(): string
{
    $root = realpath(__DIR__ . '/..') ?: dirname(__DIR__);
    return dirname($root) . '/logs';
}

/**
 * Start a long job as its own command-line process (the same script the server's cron runs), so it
 * isn't tied to the web request. Needs exec() and a command-line PHP; many shared hosts allow both,
 * some don't. Returns true once the new process has recorded its run (checked for a few seconds).
 */
function sdCronSpawn(string $job, int $actorId): bool
{
    $php = sdCronPhpBinary();
    if ($php === null || !function_exists('exec') || !sdCronReady()) {
        return false;
    }
    $pdo    = Database::getInstance();
    $before = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM cron_runs')->fetchColumn();
    $root   = realpath(__DIR__ . '/..') ?: dirname(__DIR__);
    $logDir = sdCronLogDir();
    $log    = (@is_dir($logDir) && @is_writable($logDir)) ? $logDir . '/' . SD_CRON_JOBS[$job]['log'] : '/dev/null';
    $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($root . '/' . SD_CRON_JOBS[$job]['script'])
         . ' ' . escapeshellarg('--run-now=' . $actorId)
         . ' >> ' . escapeshellarg($log) . ' 2>&1 < /dev/null &';
    try {
        $out = [];
        $code = 0;
        @exec($cmd, $out, $code);
    } catch (Throwable) {
        return false;
    }
    $check = $pdo->prepare("SELECT id FROM cron_runs WHERE id > ? AND job = ? AND trigger_type = 'manual' LIMIT 1");
    for ($i = 0; $i < 16; $i++) {          // up to 8 seconds
        usleep(500000);
        $check->execute([$before, $job]);
        if ($check->fetchColumn()) {
            return true;
        }
    }
    return false;
}

/**
 * "Run now" for a long job. Tries to start it as its own process; returns [ok, message, detach].
 * When that isn't possible, detach is true: the page then answers the browser straight away and
 * carries on with the job itself (sdCronRunDetached()). Audited as cron.run_now.
 */
function sdCronStartBackground(string $job, int $actorId): array
{
    if (!isset(SD_CRON_JOBS[$job])) {
        return [false, 'Unknown job. Nothing was run.', false];
    }
    $label = SD_CRON_JOBS[$job]['label'];
    if (sdCronLockBusy($job)) {
        return [false, "{$label} is already running. Its result shows here when it’s done.", false];
    }
    $spawned = sdCronSpawn($job, $actorId);
    writeAuditLog('cron.run_now', 'cron', 0, null, ['job' => $job, 'status' => 'started',
        'how' => $spawned ? 'process' : 'detached'], $actorId);
    return [true, "{$label} has started in the background. You can leave this page: the result shows here when it’s done.", !$spawned];
}

/**
 * Answer the browser now with a redirect to $location, and let this PHP process carry on afterwards (for work
 * longer than the host lets a web request run). The session is closed first so the person can keep using
 * SalesDesk meanwhile; set any flash message before calling. Works on PHP-FPM (fastcgi_finish_request) and
 * LiteSpeed (litespeed_finish_request); elsewhere the response is flushed with Connection: close, which most
 * servers honour.
 */
function sdRespondThenContinue(string $location): void
{
    ignore_user_abort(true);
    @set_time_limit(0);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    while (ob_get_level()) {
        ob_end_clean();
    }
    @ini_set('zlib.output_compression', '0');
    header('Location: ' . $location, true, 303);
    header('Connection: close');
    header('Content-Length: 0');
    flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }
}

/** Run now for a long job when it can't get its own process: answer the browser, then run it here. */
function sdCronRunDetached(string $job, int $actorId, string $location): never
{
    sdRespondThenContinue($location);
    sdCronInBackground(true);
    sdCronRun($job, 'manual', $actorId);
    exit;
}

/** Latest runs per job: ['crm_alerts' => [rows…], …], newest first. */
function sdCronRecentRuns(int $perJob = 10): array
{
    $out = array_fill_keys(array_keys(SD_CRON_JOBS), []);
    if (!sdCronReady()) {
        return $out;
    }
    $stmt = Database::getInstance()->prepare("
        SELECT r.id, r.trigger_type, r.started_at, r.finished_at, r.status, r.output,
               TIMESTAMPDIFF(SECOND, r.started_at, COALESCE(r.finished_at, NOW())) AS seconds,
               u.email AS by_email
        FROM cron_runs r LEFT JOIN users u ON u.id = r.triggered_by_user_id
        WHERE r.job = ? ORDER BY r.started_at DESC, r.id DESC LIMIT " . max(1, $perJob));
    foreach (array_keys(SD_CRON_JOBS) as $job) {
        $stmt->execute([$job]);
        $out[$job] = $stmt->fetchAll();
    }
    return $out;
}

/**
 * Health of a job from its runs: 'never' (no run recorded), 'stopped' (the latest run ended without finishing: the
 * host ended the process; it used to count as 'ok'), 'failed' (last finished run failed),
 * 'late' (no run started by cron within 2.5× the expected gap: the server's cron has probably
 * stopped or was never set up), or 'ok'.
 */
function sdCronHealth(string $job, array $runs): string
{
    if (!$runs) {
        return 'never';
    }
    foreach ($runs as $r) {
        if ($r['status'] === 'skipped') {
            continue;
        }
        if ($r['status'] === 'running' && !sdCronLockBusy($job)) {
            return 'stopped';
        }
        break;
    }
    foreach ($runs as $r) {
        if (in_array($r['status'], ['ok', 'failed'], true)) {
            if ($r['status'] === 'failed') {
                return 'failed';
            }
            break;
        }
    }
    $lastCron = null;
    foreach ($runs as $r) {
        if ($r['trigger_type'] === 'cron') {
            $lastCron = strtotime((string) $r['started_at']);
            break;
        }
    }
    $limit = (int) round(SD_CRON_JOBS[$job]['every'] * 60 * 2.5);
    return ($lastCron === null || time() - $lastCron > $limit) ? 'late' : 'ok';
}

/**
 * The jobs that need someone: stopped before finishing, failed, or no longer started by the server's cron. Jobs that
 * have never run aren't listed (they may not be set up on purpose). @return list<array{job:string, label:string, why:string}>
 */
function sdCronProblems(): array
{
    if (!sdCronReady()) {
        return [];
    }
    $out = [];
    foreach (sdCronRecentRuns(10) as $job => $runs) {
        $why = match (sdCronHealth($job, $runs)) {
            'stopped' => 'starts but is stopped before it finishes',
            'failed'  => 'failed on its last run',
            'late'    => 'isn’t being started by the server',
            default   => null,
        };
        if ($why !== null) {
            $good = null;
            foreach ($runs as $r) {
                if ($r['status'] === 'ok') {
                    $good = $r['started_at'];
                    break;
                }
            }
            $out[] = ['job' => $job, 'label' => SD_CRON_JOBS[$job]['label'],
                      'why' => $why . ($good ? ' (last worked ' . date('j M', strtotime((string) $good)) . ')' : '')];
        }
    }
    return $out;
}

/**
 * Tell superadmins about jobs that stopped working, at most once a day while it lasts (31 Dec 2026: the stock jobs
 * hadn't finished for a week and only this page would have said so). @return list<string> log lines
 */
function sdCronWatchdog(): array
{
    try {
        $problems = sdCronProblems();
        if (!$problems) {
            return [];
        }
        $n    = count($problems);
        $list = implode('; ', array_map(static fn($p) => "{$p['label']} {$p['why']}", $problems)) . '.';
        $told = sdCronTellSuperadmins('job_alert', $n === 1 ? 'A scheduled job needs attention' : "{$n} scheduled jobs need attention",
            $list . ' Until it’s fixed, prices, photos and sold cars can be out of date.', '/app/admin/cron', 'Open Scheduled jobs', 24);
        return ["Jobs needing attention: {$list}" . ($told ? " Told {$told} superadmin(s)." : '')];
    } catch (Throwable $e) {
        error_log('[SalesDesk cron watchdog] ' . $e->getMessage());
        return [];
    }
}

/**
 * A notification and an email to every active superadmin. With $quietHours, someone told about this type within that
 * time isn't told again. @return int superadmins told
 */
function sdCronTellSuperadmins(string $type, string $title, string $body, string $link, string $cta, int $quietHours = 0): int
{
    if (!sdSchemaHas('users', 'is_superadmin')) {
        return 0;
    }
    require_once __DIR__ . '/mailer.php';
    $pdo    = Database::getInstance();
    $people = $pdo->query("
        SELECT u.id, u.email, p.first_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id
        WHERE u.role = 'admin' AND u.status = 'active' AND u.is_superadmin = 1
    ")->fetchAll();
    $recent = $pdo->prepare('SELECT 1 FROM notifications WHERE user_id = ? AND type = ? AND created_at > NOW() - INTERVAL ? HOUR LIMIT 1');
    $insert = $pdo->prepare('INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, ?, ?, ?, ?, NOW())');
    $told   = 0;
    foreach ($people as $u) {
        if ($quietHours > 0) {
            $recent->execute([(int) $u['id'], $type, $quietHours]);
            $already = $recent->fetchColumn() !== false;
            $recent->closeCursor();
            if ($already) {
                continue;
            }
        }
        $insert->execute([(int) $u['id'], $type, mb_substr($title, 0, 150), $body, json_encode(['link' => $link], JSON_UNESCAPED_SLASHES)]);
        try {
            sendCrmAlertEmail((string) $u['email'], (string) ($u['first_name'] ?? ''), 'SalesDesk: ' . $title, $title, $body, SITE_URL . $link, $cta);
        } catch (Throwable $e) {
            error_log('[SalesDesk cron] alert email failed: ' . $e->getMessage());
        }
        $told++;
    }
    return $told;
}
