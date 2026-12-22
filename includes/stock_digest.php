<?php
/**
 * SalesDesk — weekly stock email for brokers (0031).
 *
 * Every Monday, after the Motus and Westvaal imports, each broker gets one email listing the cars
 * that came in over the past week at the dealerships they work with, which they haven't put on their
 * desk yet, plus how many of their desk cars sold (sold cars already drop off the public desk, see
 * broker/index.php, which only shows active cars). The same list lands in their in-app notifications.
 *
 * "Dealerships they work with" = dealerships with a car on their desk now or before (sold cars stay
 * in broker_inventory, paused ones in broker_inventory_parked), plus the dealerships of every
 * business whose network they're a verified member of. A broker with none of these (new brokers) gets
 * "new on the Marketplace" instead: the week's new cars from every dealership. Network-only cars
 * follow the Marketplace rule.
 *
 * Opt-out: Settings → Emails, the link in every email (no login needed), or the mail app's own
 * unsubscribe button (List-Unsubscribe one-click, api/email/stock-unsubscribe.php).
 *
 * Runs from cron/broker-stock-weekly.php through includes/cron.php (job broker_stock_weekly):
 * hourly on Mondays 07:00–17:00. Each run waits while an import job is still busy, sends at most
 * SD_STOCK_DIGEST_PER_RUN emails (shared hosts cap mail per hour), and skips brokers already
 * emailed in the last 6 days, so later runs pick up where the last one stopped and nobody gets two.
 *
 * Guard: sdStockDigestReady(). Mutators return [bool, string].
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/pricing_model.php';   // phase 6: sdNetworksRetired()

const SD_STOCK_DIGEST_PER_RUN     = 150;   // emails per run; the rest go in the next hourly run
const SD_STOCK_DIGEST_CARS_SHOWN  = 20;    // cars listed in one email
const SD_STOCK_DIGEST_PER_DEALER  = 5;     // cars listed per dealership
const SD_STOCK_DIGEST_IMPORT_LOCKS = ['sd_cron_motus_nightly', 'sd_cron_westvaal_nightly', 'sd_cron_hatfield_nightly', 'sd_cron_cfao_nightly', 'sd_cron_ntt_nightly', 'sd_cron_cmh_nightly', 'sd_cron_nmi_nightly', 'sd_cron_alpine_nightly', 'sd_cron_bb_nightly', 'sd_cron_supergroup_nightly', 'sd_cron_smg_nightly', 'sd_cron_eastvaal_nightly', 'sd_cron_rola_nightly'];

/** The broker_stock_emails table (0031) is there. */
function sdStockDigestReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('broker_stock_emails');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** Whether a table exists (for tables from other features' migrations). */
function sdStockDigestHasTable(string $table): bool
{
    static $seen = [];
    if (!isset($seen[$table])) {
        try {
            $seen[$table] = sdSchemaHas($table);
        } catch (Throwable) {
            $seen[$table] = false;
        }
    }
    return $seen[$table];
}

/**
 * A broker's email settings, creating the row (with its unsubscribe token) the first time.
 *
 * @return array{opted_out:bool, token:string, last_sent_at:?string}|null  null before 0031
 */
function sdStockDigestPrefs(int $userId): ?array
{
    if (!sdStockDigestReady() || $userId <= 0) {
        return null;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("INSERT IGNORE INTO broker_stock_emails (user_id, unsubscribe_token) VALUES (?, ?)")
        ->execute([$userId, bin2hex(random_bytes(16))]);
    $s = $pdo->prepare("SELECT opted_out, unsubscribe_token, last_sent_at FROM broker_stock_emails WHERE user_id = ?");
    $s->execute([$userId]);
    $r = $s->fetch();
    if (!$r) {
        return null;
    }
    return ['opted_out' => (bool) $r['opted_out'], 'token' => (string) $r['unsubscribe_token'], 'last_sent_at' => $r['last_sent_at']];
}

/** The broker an unsubscribe link belongs to: [user_id, email, first_name, opted_out] or null. */
function sdStockDigestByToken(string $token): ?array
{
    if (!sdStockDigestReady() || !preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT b.user_id, b.opted_out, u.email, p.first_name
        FROM broker_stock_emails b
        JOIN users u         ON u.id = b.user_id
        LEFT JOIN profiles p ON p.user_id = b.user_id
        WHERE b.unsubscribe_token = ?
    ");
    $s->execute([$token]);
    $r = $s->fetch();
    return $r ?: null;
}

/**
 * Turn the weekly email off ($off = true) or back on. $via: settings | email_link | one_click.
 * Audited as stock_email.opted_out / stock_email.opted_in.
 *
 * @return array{0:bool, 1:string}
 */
function sdStockDigestSetOptOut(int $userId, bool $off, string $via): array
{
    $prefs = sdStockDigestPrefs($userId);
    if ($prefs === null) {
        return [false, 'Weekly stock emails aren’t switched on yet. Please try again later.'];
    }
    if ($prefs['opted_out'] === $off) {
        return [true, $off ? 'Weekly stock emails are already off.' : 'Weekly stock emails are already on.'];
    }
    Database::getInstance()->prepare("UPDATE broker_stock_emails SET opted_out = ?, opted_out_at = " . ($off ? 'NOW()' : 'NULL') . " WHERE user_id = ?")
        ->execute([$off ? 1 : 0, $userId]);
    writeAuditLog($off ? 'stock_email.opted_out' : 'stock_email.opted_in', 'user', $userId,
        ['opted_out' => $prefs['opted_out']], ['opted_out' => $off, 'via' => $via], $userId);
    return [true, $off
        ? 'Done. You won’t get the weekly new-stock email any more. You can turn it back on in Settings → Emails.'
        : 'Done. You’ll get the new-stock email every Monday morning.'];
}

/** Dealerships the broker works with (see the file comment). */
function sdStockDigestDealerIds(int $userId, int $deskId): array
{
    $pdo  = Database::getInstance();
    $sql  = "SELECT c.dealer_id FROM broker_inventory bi JOIN cars c ON c.id = bi.car_id WHERE bi.salesdesk_id = ?";
    $args = [$deskId];
    if (sdStockDigestHasTable('broker_inventory_parked')) {
        $sql   .= " UNION SELECT c.dealer_id FROM broker_inventory_parked bp JOIN cars c ON c.id = bp.car_id WHERE bp.salesdesk_id = ?";
        $args[] = $deskId;
    }
    $s = $pdo->prepare($sql);
    $s->execute($args);
    $ids = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));

    // Businesses whose network the broker is in (0020/0021).
    try {
        require_once __DIR__ . '/vip_network.php';
        $orgs = function_exists('sdBrokerVerifiedOrgIdsFresh') && !sdNetworksRetired() ? sdBrokerVerifiedOrgIdsFresh($userId) : [];   // phase 6
        if ($orgs) {
            $q = $pdo->prepare("SELECT id FROM dealers WHERE organization_id IN (" . implode(',', array_fill(0, count($orgs), '?')) . ")");
            $q->execute($orgs);
            $ids = array_merge($ids, array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)));
        }
    } catch (Throwable) {
        // before 0020 there are no business networks
    }
    return array_values(array_unique($ids));
}

/**
 * What goes in one broker's email.
 *
 * @return array{new: array<int, array>, new_total:int, dealers:int, sold:int, scope:string}
 *         scope = mine (their dealerships) | marketplace (they have none yet: every dealership)
 *         new = rows (id, car_slug, make, model, variant, year, price, mileage, condition_type,
 *         commission_type, commission_value, image_urls, dealer_id, dealer_name, dealer_city), newest first
 */
function sdStockDigestForBroker(int $userId, int $deskId, string $since): array
{
    $pdo     = Database::getInstance();
    $dealers = sdStockDigestDealerIds($userId, $deskId);
    $out     = ['new' => [], 'new_total' => 0, 'dealers' => 0, 'sold' => 0, 'scope' => $dealers ? 'mine' : 'marketplace'];

    // Desk cars that sold this week (they've already left the public desk).
    $s = $pdo->prepare("
        SELECT COUNT(*) FROM broker_inventory bi JOIN cars c ON c.id = bi.car_id
        WHERE bi.salesdesk_id = ? AND c.status = 'sold' AND c.sold_at >= ?
    ");
    $s->execute([$deskId, $since]);
    $out['sold'] = (int) $s->fetchColumn();

    // No dealerships yet (no desk cars, no network): what's new on the whole Marketplace instead.
    require_once __DIR__ . '/vip_network.php';
    [$netSql, $netArgs] = sdMarketplaceNetworkSql($userId);   // network-only cars: members only
    $dealerSql = $dealers ? 'c.dealer_id IN (' . implode(',', array_fill(0, count($dealers), '?')) . ')' : '1=1';
    $park = sdStockDigestHasTable('broker_inventory_parked')
        ? 'AND NOT EXISTS (SELECT 1 FROM broker_inventory_parked bp WHERE bp.car_id = c.id AND bp.salesdesk_id = ?)'
        : '';
    $args = array_merge($dealers, [$since, $deskId], $park ? [$deskId] : [], $netArgs);
    $s = $pdo->prepare("
        SELECT c.id, c.slug AS car_slug, c.make, c.model, c.variant, c.year, c.price, c.mileage, c.condition_type,
               c.commission_type, c.commission_value, c.image_urls,
               d.id AS dealer_id, d.company_name AS dealer_name, a.city AS dealer_city
        FROM cars c
        JOIN dealers d        ON d.id = c.dealer_id AND d.is_active = 1
        LEFT JOIN addresses a ON a.id = d.address_id
        WHERE {$dealerSql}
          AND c.status = 'active'
          AND c.created_at >= ?
          AND NOT EXISTS (SELECT 1 FROM broker_inventory bi WHERE bi.car_id = c.id AND bi.salesdesk_id = ?)
          {$park}
          AND {$netSql}
        ORDER BY c.created_at DESC, c.id DESC
        LIMIT 500
    ");
    $s->execute($args);
    $out['new']       = $s->fetchAll();
    $out['new_total'] = count($out['new']);
    $out['dealers']   = count(array_unique(array_column($out['new'], 'dealer_id')));
    return $out;
}

/** The commission a broker would earn on a car, in rand. */
function sdStockDigestCommission(array $car): float
{
    return $car['commission_type'] === 'percentage'
        ? (float) $car['price'] * (float) $car['commission_value'] / 100
        : (float) $car['commission_value'];
}

/** Is an import job busy right now? Returns its lock name or null. */
function sdStockDigestImportBusy(): ?string
{
    $s = Database::getInstance()->prepare('SELECT IS_FREE_LOCK(?)');
    foreach (SD_STOCK_DIGEST_IMPORT_LOCKS as $lock) {
        $s->execute([$lock]);
        if ((string) $s->fetchColumn() === '0') {
            return $lock;
        }
    }
    return null;
}

/**
 * The scheduled job. Returns log lines (no buyer data; brokers by user id only).
 */
function sdStockDigestRun(string $operator = 'cron'): array
{
    if (!sdStockDigestReady()) {
        return ['Migration 0031 hasn’t run yet, so no emails were sent (opt-outs can’t be honoured without it).'];
    }
    if ($busy = sdStockDigestImportBusy()) {
        return ['An import is still running (' . $busy . '). No emails sent; the next hourly run will try again.'];
    }
    require_once __DIR__ . '/mailer.php';
    $pdo = Database::getInstance();

    // Brokers with a live desk, not opted out, not emailed in the last 6 days.
    $brokers = $pdo->query("
        SELECT u.id AS user_id, u.email, p.first_name, sd.id AS desk_id, sd.display_name,
               b.last_sent_at, b.unsubscribe_token
        FROM users u
        JOIN salesdesks sd           ON sd.user_id = u.id AND sd.is_active = 1
        LEFT JOIN profiles p         ON p.user_id = u.id
        LEFT JOIN broker_stock_emails b ON b.user_id = u.id
        WHERE u.role = 'broker' AND u.status = 'active'
          AND COALESCE(b.opted_out, 0) = 0
          AND (b.last_sent_at IS NULL OR b.last_sent_at < NOW() - INTERVAL 6 DAY)
        ORDER BY u.id
    ")->fetchAll();

    $sent = $nothing = $failed = 0;
    $weekAgo = date('Y-m-d H:i:s', strtotime('-7 days'));
    $lines   = [count($brokers) . ' broker(s) due an email this week.'];
    $mark    = $pdo->prepare("UPDATE broker_stock_emails SET last_sent_at = NOW(), last_new_cars = ? WHERE user_id = ?");
    $notify  = $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta) VALUES (?, 'stock_update', ?, ?, ?)");

    foreach ($brokers as $br) {
        if ($sent >= SD_STOCK_DIGEST_PER_RUN) {
            $lines[] = 'Reached ' . SD_STOCK_DIGEST_PER_RUN . ' emails for this run; the next hourly run sends the rest.';
            break;
        }
        $uid   = (int) $br['user_id'];
        $since = $br['last_sent_at'] && $br['last_sent_at'] > $weekAgo ? $br['last_sent_at'] : $weekAgo;
        try {
            $d = sdStockDigestForBroker($uid, (int) $br['desk_id'], $since);
            if ($d['new_total'] === 0 && $d['sold'] === 0) {
                $nothing++;
                continue;
            }
            $prefs = sdStockDigestPrefs($uid);
            if (!$prefs || $prefs['opted_out']) {
                continue;
            }
            $ok = sendBrokerStockUpdateEmail((string) $br['email'], (string) ($br['first_name'] ?? ''), $d, $prefs['token']);
            if (!$ok) {
                $failed++;
                $lines[] = "Broker #{$uid}: the email couldn’t be sent (see the PHP error log); will retry next run.";
                continue;
            }
            $mark->execute([min($d['new_total'], 65535), $uid]);
            $title = $d['new_total'] > 0
                ? $d['new_total'] . ' new car' . ($d['new_total'] === 1 ? '' : 's') . ' you can add to your desk'
                : $d['sold'] . ' of your desk car' . ($d['sold'] === 1 ? '' : 's') . ' sold this week';
            $body = $d['new_total'] > 0
                ? ($d['scope'] === 'marketplace'
                    ? 'New on the Marketplace this week, from ' . $d['dealers'] . ' dealership' . ($d['dealers'] === 1 ? '' : 's') . '.'
                    : 'From ' . $d['dealers'] . ' dealership' . ($d['dealers'] === 1 ? '' : 's') . ' you work with, added this week.')
                : 'Sold cars come off your desk automatically.';
            if ($d['new_total'] > 0 && $d['sold'] > 0) {
                $body .= ' ' . $d['sold'] . ' of your desk cars sold and came off your desk.';
            }
            $notify->execute([$uid, $title, $body, json_encode(['link' => '/app/broker/inventory?tab=market&sort=newest'])]);
            $sent++;
        } catch (Throwable $e) {
            $failed++;
            error_log('[SalesDesk stock digest] broker ' . $uid . ': ' . $e->getMessage());
            $lines[] = "Broker #{$uid}: failed ({$e->getMessage()}).";
        }
    }
    $lines[] = "Sent {$sent}, nothing new for {$nothing}, failed {$failed}.";
    return $lines;
}
