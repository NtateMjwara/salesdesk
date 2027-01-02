<?php
/**
 * SalesDesk — In-app migration runner  (0012–0056)
 *
 * WHY: pasting a migration into a web SQL tool (app/admin/database.php,
 * or phpMyAdmin on some hosts) sends the SQL in the request body. Hosting
 * firewalls (ModSecurity / Imunify360) read words like information_schema,
 * PREPARE or SELECT IF(...) as an SQL-injection attack and answer
 * "403 Forbidden" before PHP ever runs. This runner reads the migration
 * files from db/ on the server instead — the browser only sends the
 * migration's name — so there is nothing for the firewall to block.
 *
 * Only the files in SD_MIGRATIONS can be run. All are idempotent.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_MIGRATIONS = [
    '0012_admin_managed_dealers_orgs.sql'   => 'Admin-managed dealerships, dealer & organisation managers',
    '0013_desk_orgs_online_dealerships.sql' => 'Desk organisations as online dealerships (brands, agent approvals)',
    '0014_superadmin.sql'                   => 'Superadmin: users.is_superadmin + first superadmin (user #13)',
    '0015_dealer_workspace.sql'             => 'Dealer workspace: View / Operate access for admins on dealerships',
    '0016_money_controls.sql'               => 'Money controls: who closed each deal + four-eyes payouts',
    '0017_principal_dealerships.sql'        => 'Principal-owned dealerships: delegation, deal confirmation, listing holds',
    '0018_exec_invitations.sql'             => 'Unplaced sales execs: invitations to join a dealership',
    '0019_plans.sql'                        => 'Plans: catalogue, limits, subscriptions, custom limits (Free / Pro / Enterprise)',
    '0020_business_orgs.sql'                => 'Business orgs: every dealership gets its business account; old desk orgs removed',
    '0021_network_invites.sql'              => 'Business networks: businesses can invite brokers (Pro / Enterprise)',
    '0022_billing.sql'                      => 'Online billing: PayFast checkouts, payment notifications, subscription billing fields',
    '0023_plan_grace.sql'                   => 'Downgrade grace: 7-day windows, paused desk cars, paused dealership listings',
    '0024_vip_network.sql'                  => 'VIP perks 1: network-only stock and the network bonus (Pro / Enterprise businesses)',
    '0025_network_dashboard.sql'            => 'VIP perks 2: network announcements, business dashboard, network badge',
    '0026_business_billing.sql'             => 'Business billing: Business Pro pays online (PayFast), Enterprise is invoiced monthly (EFT)',
    '0027_crm.sql'                          => 'CRM: lead timeline, follow-up tasks, assignment to sales execs, untouched/stale alerts',
    '0028_cron_runs.sql'                    => 'Scheduled jobs: record each run for Admin → Scheduled jobs',
    '0029_dealer_importers.sql'             => 'Brand importers: switch Motus import on per dealership (and for its verified sales execs)',
    '0030_westvaal_stock.sql'               => 'Westvaal import: the nightly copy of Westvaal Motor Group\'s used and demo stock, by branch',
    '0031_broker_stock_emails.sql'          => 'Broker stock email: the Monday email of new cars to add to a desk, with opt-out',
    '0032_lead_commission_lock.sql'         => 'Car editing: each lead keeps the commission and price from when the buyer enquired',
    '0033_vehicle_vocabulary.sql'           => 'Vehicle names: one list of makes, models and body types; tidies every existing car',
    '0034_speed_indexes.sql'                => 'Speed: indexes for desk listings and newest cars (pages stay fast as imported stock grows)',
    '0035_enquiry_channel.sql'              => 'Buyer enquiries: record WhatsApp enquiries, and fast similar-car lookups for price context',
    '0036_car_requests.sql'                 => 'Car requests: buyers get an email when a matching car is listed (confirmed by email)',
    '0037_buyer_demand.sql'                 => 'Buyer demand: plan setting for the full report (paid plans) vs the top 3 (Free)',
    '0038_paid_distribution_plans.sql'      => 'Paid distribution step 1: the Elite plan (not offered yet), paid listing settings per plan, Enterprise R4 500',
    '0039_reach_badges.sql'                 => 'Paid distribution step 2: brokers\' social accounts and Silver / Gold / Platinum reach badges',
    '0040_push_credit.sql'                  => 'Paid distribution step 3: listing credit for businesses and execs (EFT top-ups, statements, exec limits)',
    '0041_pushes.sql'                       => 'Paid distribution step 4: placing paid listings on brokers\' desks (placements, renewals, no commission on paid listings)',
    '0042_push_payouts.sql'                 => 'Paid distribution step 5: brokers\' listing fee earnings (after the 10% fee) and monthly payouts from R500',
    '0043_stitch.sql'                       => 'Payments move to Stitch: pay invoices and top-ups online, monthly card subscriptions (PayFast kept for existing subscribers)',
    '0044_vehicle_detail_columns.sql'       => 'Vehicle details and import columns that no earlier migration file creates (already on the live database: changes nothing there)',
    '0045_westvaal_dealer_branches.sql'     => 'One Westvaal dealership per town: a dealership can hold several Westvaal branches (its departments); keeps each dealership\'s current branch',
    '0046_hatfield_stock.sql'               => 'Hatfield import: the nightly copy of Hatfield Motor Group\'s new, used and demo stock, and a separate commission for new cars',
    '0047_cfao_stock.sql'                   => 'CFAO import: the nightly copy of CFAO Mobility\'s new, used and demo cars, read from their car pages (dealerships start offline)',
    '0048_ntt_stock.sql'                    => 'NTT import: the nightly copy of NTT Motor Group\'s new, used and demo cars, and their dealerships\' addresses',
    '0049_motus_select.sql'                 => 'Motus import moves to Motus Select: a nightly copy of Motus\'s used and demo cars across all brands, picked by dealership',
    '0050_cmh_stock.sql'                    => 'CMH Group import: a nightly copy of CMH\'s used and demo cars (cmh.co.za), picked by dealership',
    '0051_pricing_model_plans.sql'          => 'New pricing, phase 1: Bronze / Silver / Gold broker tiers and the Elite dealer plan (not offered until the new pricing goes live), exec seats, included credit, top-up fees, tier qualifying numbers',
    '0052_pricing_dealer_plans.sql'         => 'New pricing, phase 2: included plan credit (once per paid period), top-up fees on credit invoices, exec seats (last in, first out); waits for the new pricing to go live',
    '0053_pricing_broker_tiers.sql'         => 'New pricing, phase 3: broker tiers (Bronze / Silver / Gold) worked out nightly, and unique desk visitors counted from now on; brokers see tiers once the new pricing goes live',
    '0054_pricing_verified_leads.sql'       => 'New pricing, phase 4: verified leads. Buyers who give an email confirm their enquiry with a code or button from now on; only confirmed leads not linked to the broker count towards tiers',
    '0055_pricing_paid_listings.sql'        => 'New pricing, phase 5: paid listings under broker tiers. Records the tier terms each paid listing runs under, so a broker who moves down keeps their listings to the end of the 30 days without renewing',
    '0056_social_signin.sql'                => 'New pricing, phase 9: brokers sign in to YouTube, TikTok, X, Facebook or Instagram so their follower count is read from the platform (one account counts for one broker only; no tokens kept)',
    '0057_roles_alignment.sql'              => 'Brokers, dealers and sales execs line up: execs can leave or be removed, cars paused when an exec stops working, execs ask the dealership to close, brokers ask about a lead',
    '0058_nmi_stock.sql'                    => 'NMI import: a nightly copy of NMI\'s used cars (MyWheels) and new cars (NMI\'s brand sites), picked by dealership',
    '0059_alpine_stock.sql'                 => 'Alpine import: the nightly copy of Alpine Motor Group\'s new, used and demo cars (iX stock service), picked by dealership',
    '0060_bb_stock.sql'                     => 'BB import: the nightly copy of BB Motor Group\'s used cars from its dealership sites, picked by BB branch',
    '0061_supergroup_stock.sql'             => 'Super Group import: the nightly copy of Super Group Dealerships\' new, used and demo cars, by dealership',
    '0062_smg_stock.sql'                    => 'SMG import: the nightly copy of SMG\'s new and used cars, by dealership',
    '0063_eastvaal_stock.sql'               => 'Eastvaal import: the nightly copy of Eastvaal Motor Group\'s new, used and demo cars, by dealership',
    '0064_communications.sql'               => 'Communications: admins allowed to send, broker invites (10 a day, one per address) and the do-not-contact list',
    '0065_communications_announcements.sql' => 'Communications part 2: announcements (banner, notification, email), the editable invite email, invites cleared after 7 days',
    '0066_communications_messages.sql' => 'Communications part 3: two-way messages between brokers, dealer principals, sales execs and the SalesDesk team',
    '0067_client_locks.sql' => 'Client locks: a buyer who confirmed an enquiry through a broker stays that broker’s client for 6 months',
    '0068_contact_messages.sql' => 'Contact page: messages sent from the /contact form, answered in Communications → Contact form and deleted after 12 months',
    '0069_rola_stock.sql'                   => 'Rola import: the nightly copy of Rola Motors\' new, used and demo cars, by dealership',
    '0070_buyer_accounts.sql' => 'Buyer accounts: My SalesDesk (sign in by emailed code, saved cars, alerts, enquiries); signing up on a broker’s desk makes the buyer their client',
    '0071_private_sellers.sql' => 'Private sellers: a buyer account can sell up to 2 cars (every car checked in Admin → Private cars); enquiries go to the seller',
    '0072_private_sellers_2.sql' => 'Private sellers, phase 2: the still-for-sale check every 2 weeks, sellers’ figures, and offers from dealerships (Private cars in the dealership portal)',
    '0073_private_sellers_3.sql' => 'Private sellers, phase 3: messages between buyers and sellers (numbers shared only by choice) with reports, counter-offers, lowering the price, the sold checklist, and trade-ins (48-hour first look for the dealership)',
    '0074_analytics.sql' => 'Analytics: counts how often each car is shown, opened and tapped, per desk, and where visitors come from (brokers, dealerships and sales execs)',
    '0075_suspensions.sql' => 'Suspensions: a suspended dealership goes offline, and only the cars that were on sale come back when it is reinstated',
    '0076_suspended_desks.sql' => 'Suspended brokers: their desk goes offline and comes back when they are reactivated',
    '0077_unused_listing_days.sql' => 'Paid listings: when a broker is suspended, the unused days of the listings on their desk are credited back to the dealership',
    '0078_site_visits.sql' => 'Admin analytics: counts visits to SalesDesk as a whole and where they come from (once a day per person, totals only)',
    '0079_account_payments.sql' => 'Payments by EFT: an account number for every business, sales exec and broker, payments recorded per account, bank statement upload and statements of account',
    '0080_dealer_prices.sql' => 'New dealer prices: Pro R10 000 a month with 10 000 listing credits, Elite R20 000 with 20 000 (from each business’s next invoice)',
    '0081_broker_memory.sql' => 'The broker who brought the buyer: remembered from the first link or desk they arrive through (30 days against other brokers, 90 days against SalesDesk), with proof on every lead',
    '0082_broker_connections.sql' => 'Buyers matched to their broker by internet connection when they carry on in another browser or device, without being asked',
    '0083_bank_encryption.sql' => 'Paying brokers: columns for encrypted bank account numbers (then turn it on in Admin → Payouts)',
    '0084_dealer_status.sql' => 'Deactivate and activate a dealership (separate from online / offline)',
    '0085_private_sellers_4.sql' => 'Private sellers, phase 4: viewings in conversations, Did it sell on SalesDesk?, photo fingerprints and warning signs for Admin',
    '0086_import_relist.sql' => 'Imported cars: a car that comes back to a dealer group’s site goes back on sale, including ones wrongly marked sold before',
];

/**
 * PHP steps that run right after a migration's SQL succeeds (same request).
 * file => [include path relative to includes/, function]. The function
 * receives the admin id and returns string[] notes for the log.
 */
const SD_MIGRATION_POST = [
    '0020_business_orgs.sql' => ['business.php', 'sdBackfillBusinessOrgs'],
    '0027_crm.sql'           => ['crm.php', 'sdCrmBackfill'],
    '0029_dealer_importers.sql' => ['imports.php', 'sdImportersBackfill'],
    '0033_vehicle_vocabulary.sql' => ['vehicle_vocab.php', 'sdVocabBackfillMigration'],
    '0067_client_locks.sql' => ['client_locks.php', 'sdClientLocksBackfill'],
    '0079_account_payments.sql' => ['account_payments.php', 'sdAccountsBackfill'],
    '0080_dealer_prices.sql' => ['pricing_golive.php', 'sdDealerPricesNotice'],
    '0086_import_relist.sql' => ['import_sold.php', 'sdImportSoldBackfill'],
];

/**
 * Split a .sql file into statements: honours '…', "…", `…` quoting,
 * -- / # line comments and block comments, and drops empty statements.
 */
function sdSplitSql(string $sql): array
{
    $out = [];
    $buf = '';
    $len = strlen($sql);
    $quote = null;

    for ($i = 0; $i < $len; $i++) {
        $c    = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';

        if ($quote !== null) {
            $buf .= $c;
            if ($c === '\\' && $quote !== '`') {          // escaped char inside a string
                $buf .= $next;
                $i++;
            } elseif ($c === $quote) {
                if ($next === $quote) {                     // doubled quote ('')
                    $buf .= $next;
                    $i++;
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        if ($c === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
            $end = strpos($sql, "\n", $i);
            $i   = $end === false ? $len : $end;
            $buf .= "\n";
            continue;
        }
        if ($c === '#') {
            $end = strpos($sql, "\n", $i);
            $i   = $end === false ? $len : $end;
            $buf .= "\n";
            continue;
        }
        if ($c === '/' && $next === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $i   = $end === false ? $len : $end + 1;
            $buf .= ' ';
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $quote = $c;
            $buf  .= $c;
            continue;
        }
        if ($c === ';') {
            if (trim($buf) !== '') {
                $out[] = trim($buf);
            }
            $buf = '';
            continue;
        }
        $buf .= $c;
    }
    if (trim($buf) !== '') {
        $out[] = trim($buf);
    }
    return $out;
}

/**
 * Run one bundled migration.
 *
 * @return array{ok:bool, statements:int, notes:array, error:string, failed_sql:string}
 */
function sdRunMigration(string $file, int $adminId): array
{
    if (!array_key_exists($file, SD_MIGRATIONS)) {
        return ['ok' => false, 'statements' => 0, 'notes' => [], 'error' => 'Unknown migration.', 'failed_sql' => ''];
    }
    $path = dirname(__DIR__) . '/db/' . $file;
    if (!is_readable($path)) {
        return ['ok' => false, 'statements' => 0, 'notes' => [],
                'error' => "db/{$file} is missing on the server — upload it with the other files.", 'failed_sql' => ''];
    }

    $pdo   = Database::getInstance();
    $notes = [];
    $count = 0;
    @set_time_limit(300);

    foreach (sdSplitSql((string) file_get_contents($path)) as $stmt) {
        try {
            if (preg_match('/^(SELECT|SHOW)\b/i', $stmt)) {
                foreach ($pdo->query($stmt)->fetchAll(PDO::FETCH_NUM) as $row) {
                    $notes[] = implode(' ', $row);
                }
            } else {
                $pdo->exec($stmt);
            }
            $count++;
        } catch (Throwable $e) {
            sdSchemaForget();   // part of it may have run
            error_log("[SalesDesk migration {$file}] " . $e->getMessage() . ' — ' . mb_substr($stmt, 0, 300));
            writeAuditLog('db.migration_failed', 'database', 0, null,
                ['file' => $file, 'error' => $e->getMessage(), 'statement' => mb_substr($stmt, 0, 500)], $adminId);
            return ['ok' => false, 'statements' => $count, 'notes' => $notes,
                    'error' => $e->getMessage(), 'failed_sql' => mb_substr($stmt, 0, 600)];
        }
    }

    // Post-SQL PHP step (e.g. 0020 creates a business org per dealership).
    if (isset(SD_MIGRATION_POST[$file])) {
        [$inc, $fn] = SD_MIGRATION_POST[$file];
        try {
            require_once __DIR__ . '/' . $inc;
            foreach ((array) $fn($adminId) as $n) {
                $notes[] = (string) $n;
            }
        } catch (Throwable $e) {
            error_log("[SalesDesk migration {$file} post-step] " . $e->getMessage());
            writeAuditLog('db.migration_failed', 'database', 0, null,
                ['file' => $file, 'error' => 'post-step: ' . $e->getMessage()], $adminId);
            return ['ok' => false, 'statements' => $count, 'notes' => $notes,
                    'error' => 'The SQL ran, but the follow-up step failed: ' . $e->getMessage()
                             . ' — run the migration again to retry it.', 'failed_sql' => ''];
        }
    }

    sdSchemaForget();   // the tables changed: feature readiness checks look again (includes/schema.php)
    writeAuditLog('db.migration_run', 'database', 0, null, ['file' => $file, 'statements' => $count], $adminId);
    return ['ok' => true, 'statements' => $count, 'notes' => $notes, 'error' => '', 'failed_sql' => ''];
}


// ============================================================
// RESET & REINSTALL 0013  (keeps your data)
//
// Removes everything 0013 added — the organisation catalogue columns and
// the agent-approval columns/indexes — then runs 0012 and 0013 again from
// scratch and puts the saved values back. Use it when a database was left
// in an odd state by earlier attempts (hand-added columns, half-run SQL).
//
// Values are snapshotted into sd_reinstall_snapshot BEFORE anything is
// dropped. If a reinstall is interrupted, the next one reuses that
// snapshot instead of taking a new one from the half-dropped tables.
// ============================================================

function sdColumnExists(PDO $pdo, string $table, string $col): bool
{
    $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $s->execute([$table, $col]);
    return (bool) $s->fetchColumn();
}

/**
 * @return array{ok:bool, steps:array, error:string}
 */
function sdReinstall0013(int $adminId): array
{
    $pdo   = Database::getInstance();
    $steps = [];

    // 0020: orgs are business accounts now — re-installing the old desk-org
    // migrations would trim brokers to one network and re-add old rules.
    if (sdColumnExists($pdo, 'dealers', 'organization_id')) {
        return ['ok' => false, 'steps' => [],
                'error' => 'Not available any more: since 0020, organisations are business accounts and the old desk-org reset would undo that.'];
    }
    $step  = function (string $label, callable $fn) use (&$steps) {
        $fn();
        $steps[] = $label;
    };

    try {
        // ── 1. Snapshot (or reuse an unfinished one) ─────────────
        $pdo->exec("CREATE TABLE IF NOT EXISTS sd_reinstall_snapshot (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            payload     LONGTEXT     NOT NULL,
            finished    TINYINT(1)   NOT NULL DEFAULT 0,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pending = $pdo->query("SELECT id, payload FROM sd_reinstall_snapshot WHERE finished = 0 ORDER BY id DESC LIMIT 1")->fetch();
        if ($pending) {
            $snapId = (int) $pending['id'];
            $snap   = json_decode($pending['payload'], true);
            $steps[] = 'Re-using the snapshot from an earlier, unfinished reset.';
        } else {
            $orgCols = array_values(array_filter(['brands', 'description', 'agent_car_limit', 'accepting_applications'],
                fn($c) => sdColumnExists($pdo, 'organizations', $c)));
            $memCols = array_values(array_filter(['status', 'verified_by', 'verified_at', 'rejection_reason'],
                fn($c) => sdColumnExists($pdo, 'organization_members', $c)));
            $snap = [
                'orgs'    => $pdo->query('SELECT id' . ($orgCols ? ', ' . implode(', ', $orgCols) : '') . ' FROM organizations')->fetchAll(),
                'members' => $pdo->query('SELECT id' . ($memCols ? ', ' . implode(', ', $memCols) : '') . ' FROM organization_members')->fetchAll(),
            ];
            $pdo->prepare("INSERT INTO sd_reinstall_snapshot (payload) VALUES (?)")
                ->execute([json_encode($snap, JSON_UNESCAPED_UNICODE)]);
            $snapId  = (int) $pdo->lastInsertId();
            $steps[] = 'Saved ' . count($snap['orgs']) . ' organisation(s) and ' . count($snap['members']) . ' membership(s).';
        }

        // ── 2. Remove what 0013 added ────────────────────────────
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

        // Any foreign key on the approval columns (whatever it's called).
        $fks = $pdo->query("
            SELECT DISTINCT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'organization_members'
              AND COLUMN_NAME IN ('status','verified_by','verified_at','rejection_reason','updated_at')
              AND REFERENCED_TABLE_NAME IS NOT NULL
        ")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($fks as $fk) {
            $step("Dropped foreign key {$fk}", fn() => $pdo->exec("ALTER TABLE organization_members DROP FOREIGN KEY `{$fk}`"));
        }
        foreach (['uq_orgmem_one_org', 'idx_orgmem_status'] as $idx) {
            $has = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                                AND TABLE_NAME = 'organization_members' AND INDEX_NAME = '{$idx}'")->fetchColumn();
            if ($has) {
                $step("Dropped index {$idx}", fn() => $pdo->exec("ALTER TABLE organization_members DROP INDEX `{$idx}`"));
            }
        }
        foreach (['status', 'verified_by', 'verified_at', 'rejection_reason', 'updated_at'] as $c) {
            if (sdColumnExists($pdo, 'organization_members', $c)) {
                $step("Dropped organization_members.{$c}", fn() => $pdo->exec("ALTER TABLE organization_members DROP COLUMN `{$c}`"));
            }
        }
        foreach (['brands', 'description', 'agent_car_limit', 'accepting_applications'] as $c) {
            if (sdColumnExists($pdo, 'organizations', $c)) {
                $step("Dropped organizations.{$c}", fn() => $pdo->exec("ALTER TABLE organizations DROP COLUMN `{$c}`"));
            }
        }
        if ($pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'")->fetchColumn()) {
            $pdo->exec("DELETE FROM schema_migrations WHERE name LIKE '0013%'");
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        // ── 3. Run 0012 and 0013 again ───────────────────────────
        foreach (['0012_admin_managed_dealers_orgs.sql', '0013_desk_orgs_online_dealerships.sql'] as $file) {
            $res = sdRunMigration($file, $adminId);
            if (!$res['ok']) {
                return ['ok' => false, 'steps' => $steps,
                        'error' => "db/{$file} failed: {$res['error']}" . ($res['failed_sql'] ? "\n\n" . $res['failed_sql'] : '')
                                 . "\n\nYour data is safe in sd_reinstall_snapshot — fix the error and run the reset again."];
            }
            $steps[] = "Ran db/{$file} ({$res['statements']} statements).";
        }

        // ── 4. Put the values back ───────────────────────────────
        $updOrg = $pdo->prepare("
            UPDATE organizations
            SET brands = ?, description = ?, agent_car_limit = ?, accepting_applications = ?
            WHERE id = ?
        ");
        foreach ($snap['orgs'] as $o) {
            $brands = isset($o['brands']) && is_array(json_decode((string) $o['brands'], true)) ? $o['brands'] : null;
            $limit  = isset($o['agent_car_limit']) && $o['agent_car_limit'] !== '' && $o['agent_car_limit'] !== null
                ? max(1, min(500, (int) $o['agent_car_limit'])) : null;
            $desc   = isset($o['description']) && trim((string) $o['description']) !== '' ? (string) $o['description'] : null;
            $accept = array_key_exists('accepting_applications', $o) && $o['accepting_applications'] !== null
                ? ((int) $o['accepting_applications'] ? 1 : 0) : 1;
            $updOrg->execute([$brands, $desc, $limit, $accept, (int) $o['id']]);
        }
        $steps[] = 'Restored brands, descriptions, car limits and application settings.';

        $updMem = $pdo->prepare("
            UPDATE organization_members
            SET status = ?, verified_by = ?, verified_at = ?, rejection_reason = ?
            WHERE id = ?
        ");
        $restoredMembers = 0;
        foreach ($snap['members'] as $m) {
            if (!array_key_exists('status', $m)) {
                continue; // approval columns didn't exist before — 0013 just made everyone an approved agent
            }
            $status = in_array($m['status'], ['pending', 'verified', 'rejected', 'suspended'], true) ? $m['status'] : 'verified';
            $updMem->execute([
                $status,
                !empty($m['verified_by']) ? (int) $m['verified_by'] : null,
                $m['verified_at'] ?? null,
                $m['rejection_reason'] ?? null,
                (int) $m['id'],
            ]);
            $restoredMembers++;
        }
        $steps[] = $restoredMembers
            ? "Restored approval status for {$restoredMembers} membership(s)."
            : 'Existing members are approved agents.';

        $pdo->prepare("UPDATE sd_reinstall_snapshot SET finished = 1 WHERE id = ?")->execute([$snapId]);
        writeAuditLog('db.reinstall_0013', 'database', 0, null, ['steps' => $steps], $adminId);
        return ['ok' => true, 'steps' => $steps, 'error' => ''];

    } catch (Throwable $e) {
        try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (Throwable) {}
        error_log('[SalesDesk reinstall 0013] ' . $e->getMessage());
        return ['ok' => false, 'steps' => $steps,
                'error' => $e->getMessage() . "\n\nYour data is safe in sd_reinstall_snapshot — run the reset again once the error is fixed."];
    }
}
