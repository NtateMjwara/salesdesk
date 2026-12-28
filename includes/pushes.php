<?php
/**
 * SalesDesk — Pushing cars to brokers' desks (paid distribution step 4, 0041).
 * Spec: docs/decisions/paid-distribution.md §Pushing.
 *
 *   - A dealership (anyone who can make changes in its workspace) or a sales exec picks desks and cars and pushes.
 *     Each car on each desk is one push at the desk's price per 30 days, paid from credit (includes/credit.php).
 *   - Pro desks (fixed 50c): the car goes straight onto the desk and is charged at once. The broker can't refuse.
 *     Caps: max_pushed_cars (25 000) and max_push_dealers (50 dealerships; execs count as their dealership).
 *   - Elite desks (push_control: own price): credit is held; the broker accepts (charged) or declines (released);
 *     no answer in SD_PUSH_ANSWER_DAYS → lapsed (released).
 *   - A car already on the desk (picked by the broker, or pushed) can't be pushed to it.
 *   - 30 days per period, renewed automatically from the same credit until the dealer/exec or the broker stops
 *     renewal, or the car stops being for sale. A placement is never cut short by the broker; no refunds, except the
 *     unused days when SalesDesk suspends the broker (0077, includes/push_credit_back.php).
 *   - A lead on a pushed placement earns that broker no commission (sdPushLockLead()).
 *   - Only after launch (sdPushLaunched()), only Business Pro / Enterprise (can_push).
 *
 * New pricing, phase 5 (0055; docs/decisions/pricing-model.md), once "New pricing live" is ticked:
 *   - The broker's tier is their plan: Silver = Pro's terms (fixed R0.50, can't refuse, 25 000 cars), Gold = Elite's
 *     (own price R0.50–R5, accepts each, 100 000 cars, listed first), Bronze none. No dealership limit on either.
 *   - Each listing records the terms it runs under (car_pushes.placed_tier). If the broker moves below them, or the
 *     dealership's plan no longer includes paid listings, it runs to the end of its 30 days and doesn't renew; listings
 *     still waiting for an answer are released (credit back) within the hour.
 *   - Brokers keep the full fee (sdPushFeePct() = 0). Dealers see prices and totals in credits (1 credit = R0.50).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/entitlements.php';
require_once __DIR__ . '/credit.php';
require_once __DIR__ . '/reach.php';
require_once __DIR__ . '/push_earnings.php';   // 0042: each paid period's fee and the broker's share

const SD_PUSH_PERIOD_DAYS   = 30;
const SD_PUSH_ANSWER_DAYS   = 3;
const SD_PUSH_MIN_PRICE     = 50;     // R0.50
const SD_PUSH_MAX_PRICE     = 5000;   // R50 (protects dealers from a mistyped price)
const SD_PUSH_MAX_PRICE_NEW = 500;    // R5 = 10 credits: Gold's most once the new pricing is live (Sfiso, 7 Dec 2026)
const SD_PUSH_MAX_BATCH     = 2000;   // pushes in one go
const SD_PUSH_RUN_LIMIT     = 2000;   // renewals per job run

function sdPushReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('car_pushes', 'push_periods', 'broker_push_prices') && sdBiPushReady() && sdCreditReady();
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

// ── Desks and prices ─────────────────────────────────────────

/** Is the new pricing live (broker tiers drive paid listings)? */
function sdPushTiersLive(): bool
{
    require_once __DIR__ . '/pricing_model.php';
    return sdNewPricingLive();
}

/** Has 0055 run (car_pushes.placed_tier)? */
function sdPushTierColumnReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('car_pushes', 'placed_tier');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The most a broker may charge per car per 30 days (cents): R5 once the new pricing is live, R50 before. */
function sdPushMaxPrice(): int
{
    return sdPushTiersLive() ? SD_PUSH_MAX_PRICE_NEW : SD_PUSH_MAX_PRICE;
}

/** What the two kinds of desk are called: Silver / Gold once live, Pro / Elite before. */
function sdPushDeskName(bool $chooses): string
{
    return sdPushTiersLive() ? ($chooses ? 'Gold' : 'Silver') : ($chooses ? 'Elite' : 'Pro');
}

/**
 * A listing price as the dealer sees it: "4 credits" once live (they pay from credit, 1 credit = R0.50), "R2" before.
 */
function sdPushCost(int $cents): string
{
    return sdCreditAmount($cents);
}

/**
 * The terms a broker's desk takes paid listings on: 2 = sets own price and accepts each (Gold / Elite), 1 = fixed price,
 * straight on (Silver / Pro), 0 = none (Bronze / Free). Remembered for the request (the hourly job asks per listing).
 */
function sdPushBrokerTerms(int $brokerUserId): int
{
    static $memo = [];
    return $memo[$brokerUserId] ??= (sdPushBrokerReceives($brokerUserId) ? (sdPushBrokerChooses($brokerUserId) ? 2 : 1) : 0);
}

/** 'silver' | 'gold' for terms 1 | 2 (what car_pushes.placed_tier records). */
function sdPushTermsTier(int $terms): ?string
{
    return [1 => 'silver', 2 => 'gold'][$terms] ?? null;
}

/** Can this broker's plan receive pushes? */
function sdPushBrokerReceives(int $brokerUserId): bool
{
    return entitlement('broker', $brokerUserId, 'max_pushed_cars') !== 0;
}

/** Is this broker on a plan that sets its own price and chooses its pushes (Elite)? */
function sdPushBrokerChooses(int $brokerUserId): bool
{
    return canDo('broker', $brokerUserId, 'push_control');
}

/** The broker's price per car per 30 days (cents): their own on Elite, else the fixed Pro price. */
function sdPushBrokerPrice(int $brokerUserId): int
{
    if (!sdPushBrokerChooses($brokerUserId)) {
        return SD_PUSH_FEE_CENTS;
    }
    $st = Database::getInstance()->prepare("SELECT price_cents FROM broker_push_prices WHERE user_id = ?");
    $st->execute([$brokerUserId]);
    $p = $st->fetchColumn();
    return $p !== false ? max(SD_PUSH_MIN_PRICE, min(sdPushMaxPrice(), (int) $p)) : SD_PUSH_FEE_CENTS;
}

/**
 * An Elite (Gold, once live) broker sets their price (R0.50–R50; R0.50–R5 once live). New pushes use it; placements
 * already running keep theirs (once live, capped at R5 when they renew).
 */
function sdPushSetPrice(int $brokerUserId, string $rand): array
{
    if (!sdPushReady()) {
        return [false, 'Paid listings aren’t switched on yet.'];
    }
    if (!sdPushBrokerChooses($brokerUserId)) {
        return [false, 'Setting your own price comes with ' . sdPushDeskName(true) . '.'];
    }
    $cents = sdCreditParseRand($rand);
    if ($cents === null || $cents < SD_PUSH_MIN_PRICE || $cents > sdPushMaxPrice()) {
        return [false, 'Choose a price between ' . sdCreditMoney(SD_PUSH_MIN_PRICE) . ' and ' . sdCreditMoney(sdPushMaxPrice()) . ' per car.'];
    }
    $old = sdPushBrokerPrice($brokerUserId);
    Database::getInstance()->prepare("INSERT INTO broker_push_prices (user_id, price_cents) VALUES (?, ?) ON DUPLICATE KEY UPDATE price_cents = VALUES(price_cents)")
        ->execute([$brokerUserId, $cents]);
    writeAuditLog('push.price_set', 'user', $brokerUserId, ['price_cents' => $old], ['price_cents' => $cents], $brokerUserId);
    return [true, 'Your listing price is now ' . sdCreditMoney($cents) . ' per car per 30 days. Cars already on your desk keep the price they were listed at.'];
}

/** A desk's live push counts: pushes on it (pending + active) and dealerships pushing to it. */
function sdPushDeskCounts(int $deskId): array
{
    $st = Database::getInstance()->prepare("SELECT COUNT(*) AS cars, COUNT(DISTINCT dealer_id) AS dealers
                                            FROM car_pushes WHERE salesdesk_id = ? AND status IN ('pending','active')");
    $st->execute([$deskId]);
    $r = $st->fetch();
    return ['cars' => (int) $r['cars'], 'dealers' => (int) $r['dealers']];
}

/**
 * Desks dealers can push to: active desks of brokers whose plan receives pushes. Elite first, then by reach.
 * $f: province, badge (silver|gold|platinum = that level or higher), elite (bool), q (name).
 */
function sdPushDirectory(array $f = [], int $limit = 200): array
{
    if (!sdPushReady()) {
        return [];
    }
    $w = ["sd.is_active = 1", "u.role = 'broker'", "u.status = 'active'"];
    $v = [];
    if (!empty($f['q'])) {
        $w[] = "(sd.display_name LIKE ? OR CONCAT(COALESCE(p.first_name,''),' ',COALESCE(p.last_name,'')) LIKE ?)";
        array_push($v, '%' . $f['q'] . '%', '%' . $f['q'] . '%');
    }
    if (!empty($f['province'])) {
        $w[] = 'a.province = ?';
        $v[] = (string) $f['province'];
    }
    $st = Database::getInstance()->prepare("
        SELECT sd.id AS desk_id, sd.slug, sd.display_name, sd.user_id,
               TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS broker_name,
               a.city, a.province,
               COALESCE(r.level, 'none') AS level, COALESCE(r.reach, 0) AS reach, COALESCE(r.leads_90, 0) AS leads_90,
               COALESCE(r.verified_followers, 0) AS followers
        FROM salesdesks sd
        JOIN users u ON u.id = sd.user_id
        LEFT JOIN profiles p ON p.user_id = sd.user_id
        LEFT JOIN addresses a ON a.id = p.address_id
        LEFT JOIN broker_reach r ON r.user_id = sd.user_id
        WHERE " . implode(' AND ', $w) . "
        ORDER BY COALESCE(r.reach, 0) DESC, sd.id ASC
        LIMIT 2000
    ");
    $st->execute($v);
    $out = [];
    $minRank = isset(SD_REACH_LEVELS[$f['badge'] ?? '']) ? sdReachLevelRank((string) $f['badge']) : 0;
    $rows    = $st->fetchAll();
    // New pricing (0053): the broker's tier replaces the reach badge once live.
    $tiers   = [];
    if (sdNewPricingLive()) {
        require_once __DIR__ . '/tiers.php';
        if (sdTiersReady() && $rows) {
            $ids = array_map(static fn($d) => (int) $d['user_id'], $rows);
            $tq  = Database::getInstance()->prepare("SELECT user_id, tier, visitors_90, leads_90, followers FROM broker_tiers WHERE user_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
            $tq->execute($ids);
            $tiers = $tq->fetchAll(PDO::FETCH_UNIQUE);
        }
    }
    foreach ($rows as $d) {
        $uid = (int) $d['user_id'];
        if (sdNewPricingLive()) {
            $d['tier']          = (string) ($tiers[$uid]['tier'] ?? 'bronze');
            $d['visitors_90']   = (int) ($tiers[$uid]['visitors_90'] ?? 0);
            $d['tier_leads_90'] = (int) ($tiers[$uid]['leads_90'] ?? 0);
            // Verified followers (signed in, or checked by SalesDesk): extra information for the dealership or exec
            // choosing desks. They never move a tier (Sfiso, 9 Dec 2026). Only this list shows them, never buyers.
            $d['followers']     = (int) ($tiers[$uid]['followers'] ?? 0);
            $d['level'] = 'none';
            if ($minRank > 0 && sdTierRank($d['tier']) < min($minRank, 2)) {
                continue;
            }
        }
        if (!sdPushBrokerReceives($uid)) {
            continue;
        }
        $d['elite'] = sdPushBrokerChooses($uid);
        if (!empty($f['elite']) && !$d['elite']) {
            continue;
        }
        if ($minRank > 0 && !isset($d['tier']) && sdReachLevelRank((string) $d['level']) < $minRank) {
            continue;
        }
        $d['price_cents']  = sdPushBrokerPrice($uid);
        $d['max_cars']     = entitlement('broker', $uid, 'max_pushed_cars');
        $d['max_dealers']  = entitlement('broker', $uid, 'max_push_dealers');
        $d['counts']       = sdPushDeskCounts((int) $d['desk_id']);
        $d['full']         = $d['max_cars'] !== null && $d['counts']['cars'] >= $d['max_cars'];
        $out[] = $d;
    }
    // Gold (Elite) desks first. Then, once live, by the tier's numbers (unique visitors, then leads); before, by reach.
    $key = sdPushTiersLive()
        ? static fn($d) => [(int) $d['elite'], (int) ($d['visitors_90'] ?? 0), (int) ($d['tier_leads_90'] ?? 0), -(int) $d['desk_id']]
        : static fn($d) => [(int) $d['elite'], (int) $d['reach'], -(int) $d['desk_id']];
    usort($out, static fn($a, $b) => $key($b) <=> $key($a));
    return array_slice($out, 0, max(1, $limit));
}

// ── Who is pushing ───────────────────────────────────────────

/**
 * The pusher's context: dealership, business, and the credit accounts they may pay from.
 * Dealer workspace: anyone who can make changes pays from the business's credit (no limit).
 * Exec: their own credit, and the business's when the business allows it (monthly limit).
 *
 * @return array{user_id:int, dealer_id:int, org_id:?int, role:string, accounts:array<int,array{id:int,label:string,spendable:int}>}|null
 */
function sdPushContext(string $role, int $userId, ?int $dealerId = null): ?array
{
    if (!sdPushReady()) {
        return null;
    }
    if ($role === 'exec') {
        $ctx = sdCreditExecContext($userId);
        if (!$ctx) {
            return null;
        }
        $dealerId = $ctx['dealer_id'];
        $orgId    = $ctx['org_id'];
    } else {
        $orgId = $dealerId ? sdDealerOrgId($dealerId) : null;
    }
    if (!$dealerId) {
        return null;
    }
    $accounts = [];
    if ($orgId) {
        $biz = sdCreditAccount('organization', $orgId, true);
        $sp  = sdCreditSpendable($biz, $userId);
        if ($role !== 'exec' || sdCreditExecAccess((int) $biz['id'], $userId)) {
            $accounts[(int) $biz['id']] = ['id' => (int) $biz['id'], 'label' => 'Business credit (' . sdCreditOwnerName('organization', $orgId) . ')', 'spendable' => $sp];
        }
    }
    if ($role === 'exec') {
        $own = sdCreditAccount('exec', $userId, true);
        $accounts[(int) $own['id']] = ['id' => (int) $own['id'], 'label' => 'Your own credit', 'spendable' => sdCreditSpendable($own, $userId)];
    }
    return ['user_id' => $userId, 'dealer_id' => (int) $dealerId, 'org_id' => $orgId, 'role' => $role, 'accounts' => $accounts];
}

/** The dealership's cars that can be pushed (for sale), newest first; optional search. */
function sdPushDealerCars(int $dealerId, string $q = '', int $limit = 200): array
{
    $w = ['c.dealer_id = ?', "c.status = 'active'"];
    $v = [$dealerId];
    if ($q !== '') {
        $w[] = "(c.make LIKE ? OR c.model LIKE ? OR CONCAT(c.year, ' ', c.make, ' ', c.model) LIKE ?)";
        array_push($v, "%{$q}%", "%{$q}%", "%{$q}%");
    }
    $st = Database::getInstance()->prepare("SELECT c.id, c.year, c.make, c.model, c.variant, c.price, c.body_type FROM cars c
                                            WHERE " . implode(' AND ', $w) . " ORDER BY c.created_at DESC, c.id DESC LIMIT " . max(1, min(1000, $limit)));
    $st->execute($v);
    return $st->fetchAll();
}

// ── Preview and push ─────────────────────────────────────────

/**
 * Work out what a push would do, without doing it.
 *
 * @return array{ok:bool, message:string, desks:list<array>, total_pushes:int, total_cents:int, skipped:int}
 */
function sdPushPreview(array $ctx, array $deskIds, array $carIds): array
{
    $out = ['ok' => false, 'message' => '', 'desks' => [], 'total_pushes' => 0, 'total_cents' => 0, 'skipped' => 0];
    if (!sdPushLaunched()) {
        $out['message'] = 'Paid listings aren’t live yet.';
        return $out;
    }
    if (!sdCreditOrgCanPush($ctx['org_id'])) {
        $out['message'] = 'Placing paid listings on brokers comes with ' . sdCreditPushPlansText() . '.';
        return $out;
    }
    $deskIds = array_values(array_unique(array_filter(array_map('intval', $deskIds))));
    $carIds  = array_values(array_unique(array_filter(array_map('intval', $carIds))));
    if (!$deskIds || !$carIds) {
        $out['message'] = 'Choose at least one desk and one car.';
        return $out;
    }
    if (count($deskIds) * count($carIds) > SD_PUSH_MAX_BATCH) {
        $out['message'] = 'That’s more than ' . number_format(SD_PUSH_MAX_BATCH, 0, '.', ' ') . ' paid listings in one go. Please place them in smaller batches.';
        return $out;
    }
    $pdo = Database::getInstance();
    // Only this dealership's cars that are for sale.
    $in  = implode(',', array_fill(0, count($carIds), '?'));
    $st  = $pdo->prepare("SELECT id FROM cars WHERE dealer_id = ? AND status = 'active' AND id IN ({$in})");
    $st->execute(array_merge([$ctx['dealer_id']], $carIds));
    $mine = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $tt   = $pdo->prepare("SELECT id, CONCAT_WS(' ', year, make, model) FROM cars WHERE id IN ({$in})");
    $tt->execute($carIds);
    $title = $tt->fetchAll(PDO::FETCH_KEY_PAIR);
    $name  = static fn(int $id): string => (string) ($title[$id] ?? 'Car #' . $id);
    foreach ($deskIds as $deskId) {
        $d = $pdo->prepare("SELECT sd.id, sd.user_id, sd.display_name, sd.is_active FROM salesdesks sd JOIN users u ON u.id = sd.user_id AND u.role = 'broker' AND u.status = 'active' WHERE sd.id = ?");
        $d->execute([$deskId]);
        $desk = $d->fetch();
        $line = ['desk_id' => $deskId, 'name' => $desk['display_name'] ?? 'Desk #' . $deskId, 'cars' => [], 'skipped' => [], 'price_cents' => 0, 'elite' => false, 'problem' => ''];
        if (!$desk || !(int) $desk['is_active'] || !sdPushBrokerReceives((int) $desk['user_id'])) {
            $line['problem'] = 'This desk can’t take paid listings right now.';
            $out['desks'][] = $line;
            continue;
        }
        $uid = (int) $desk['user_id'];
        $line['elite']       = sdPushBrokerChooses($uid);
        $line['price_cents'] = sdPushBrokerPrice($uid);
        $counts   = sdPushDeskCounts($deskId);
        $maxCars  = entitlement('broker', $uid, 'max_pushed_cars');
        $maxDeal  = entitlement('broker', $uid, 'max_push_dealers');
        $dealerOn = $pdo->prepare("SELECT 1 FROM car_pushes WHERE salesdesk_id = ? AND dealer_id = ? AND status IN ('pending','active') LIMIT 1");
        $dealerOn->execute([$deskId, $ctx['dealer_id']]);
        if (!$dealerOn->fetchColumn() && $maxDeal !== null && $counts['dealers'] >= $maxDeal) {
            $line['problem'] = 'This desk already takes paid listings from ' . $maxDeal . ' dealerships, its most.';
            $out['desks'][] = $line;
            continue;
        }
        $onDesk = $pdo->prepare("SELECT car_id FROM broker_inventory WHERE salesdesk_id = ? AND car_id IN ({$in})
                                 UNION SELECT car_id FROM car_pushes WHERE salesdesk_id = ? AND status IN ('pending','active') AND car_id IN ({$in})");
        $onDesk->execute(array_merge([$deskId], $carIds, [$deskId], $carIds));
        $taken = array_map('intval', $onDesk->fetchAll(PDO::FETCH_COLUMN));
        $room  = $maxCars === null ? PHP_INT_MAX : max(0, $maxCars - $counts['cars']);
        foreach ($carIds as $cid) {
            if (!in_array($cid, $mine, true)) {
                $line['skipped'][] = [$name($cid), 'not one of your cars for sale'];
            } elseif (in_array($cid, $taken, true)) {
                $line['skipped'][] = [$name($cid), 'already on this desk'];
            } elseif ($room <= 0) {
                $line['skipped'][] = [$name($cid), 'the desk is full'];
            } else {
                $line['cars'][] = $cid;
                $room--;
            }
        }
        $out['total_pushes'] += count($line['cars']);
        $out['total_cents']  += count($line['cars']) * $line['price_cents'];
        $out['skipped']      += count($line['skipped']);
        $out['desks'][] = $line;
    }
    $out['ok'] = $out['total_pushes'] > 0;
    if (!$out['ok']) {
        $out['message'] = 'Nothing can be listed: every car is already on those desks, or the desks are full.';
    }
    return $out;
}

/**
 * Push: for each desk and car in the preview, charge (Pro) or hold (Elite) from the chosen account. Stops when credit
 * runs out. Returns [ok, message].
 */
function sdPushCreate(array $ctx, array $deskIds, array $carIds, int $accountId): array
{
    if (!isset($ctx['accounts'][$accountId])) {
        return [false, 'Choose which credit to pay from.'];
    }
    $pv = sdPushPreview($ctx, $deskIds, $carIds);
    if (!$pv['ok']) {
        return [false, $pv['message']];
    }
    $pdo  = Database::getInstance();
    $done = 0;
    $held = 0;
    $short = 0;
    $spent = 0;
    foreach ($pv['desks'] as $line) {
        if (!$line['cars']) {
            continue;
        }
        $d = $pdo->prepare("SELECT user_id, display_name FROM salesdesks WHERE id = ?");
        $d->execute([$line['desk_id']]);
        $desk = $d->fetch();
        $brokerId = (int) $desk['user_id'];
        $deskDone = 0;
        // 0055: once live, record the tier terms the listing is placed under.
        $tierCol = sdPushTiersLive() && sdPushTierColumnReady();
        $tier    = sdPushTermsTier($line['elite'] ? 2 : 1);
        foreach ($line['cars'] as $carId) {
            $pdo->prepare("INSERT INTO car_pushes (car_id, dealer_id, salesdesk_id, broker_user_id, pushed_by, account_id, price_cents, status, pushed_at" . ($tierCol ? ', placed_tier' : '') . ")
                           VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', NOW()" . ($tierCol ? ', ?' : '') . ")")
                ->execute(array_merge([$carId, $ctx['dealer_id'], $line['desk_id'], $brokerId, $ctx['user_id'], $accountId, $line['price_cents']], $tierCol ? [$tier] : []));
            $pushId = (int) $pdo->lastInsertId();
            $note   = sdPushCarTitle($carId) . ' → ' . $desk['display_name'];
            if ($line['elite']) {
                [$ok, , $holdId] = sdCreditHold($accountId, $line['price_cents'], $ctx['user_id'], 'push', $pushId, $note);
                if (!$ok) {
                    $pdo->prepare("DELETE FROM car_pushes WHERE id = ?")->execute([$pushId]);
                    $short++;
                    continue;
                }
                $pdo->prepare("UPDATE car_pushes SET hold_id = ? WHERE id = ?")->execute([$holdId, $pushId]);
                $held++;
            } else {
                [$ok, , $ledgerId] = sdCreditCharge($accountId, $line['price_cents'], $ctx['user_id'], 'push', $pushId, $note);
                if (!$ok) {
                    $pdo->prepare("DELETE FROM car_pushes WHERE id = ?")->execute([$pushId]);
                    $short++;
                    continue;
                }
                sdPushActivate($pushId, sdPushLedgerSplit((int) $ledgerId));
                $done++;
            }
            $spent += $line['price_cents'];
            $deskDone++;
        }
        if ($deskDone) {
            sdPushNotifyBroker($brokerId, $line['elite'], $deskDone, (int) $ctx['dealer_id']);
        }
    }
    writeAuditLog('push.created', 'dealer', (int) $ctx['dealer_id'], null,
        ['by' => $ctx['user_id'], 'account' => $accountId, 'on_desk' => $done, 'waiting' => $held, 'not_enough_credit' => $short, 'cents' => $spent], $ctx['user_id']);
    if ($done + $held === 0) {
        return [false, 'Not enough credit for these paid listings. Top up, then try again.'];
    }
    $parts = [];
    if ($done) { $parts[] = $done . ' car' . ($done === 1 ? '' : 's') . ' on ' . sdPushDeskName(false) . ' desks now'; }
    if ($held) { $parts[] = $held . ' waiting for ' . sdPushDeskName(true) . ' brokers to accept (credit set aside)'; }
    $msg = 'Listed: ' . implode('; ', $parts) . '. ' . sdPushCost($spent) . ' for 30 days.';
    if ($short) { $msg .= ' ' . $short . ' not listed: not enough credit.'; }
    if ($pv['skipped']) { $msg .= ' ' . $pv['skipped'] . ' skipped (already on the desk or desk full).'; }
    return [true, $msg];
}

/** "2021 Toyota Hilux" */
function sdPushCarTitle(int $carId): string
{
    $st = Database::getInstance()->prepare("SELECT CONCAT_WS(' ', year, make, model) FROM cars WHERE id = ?");
    $st->execute([$carId]);
    return (string) ($st->fetchColumn() ?: 'Car #' . $carId);
}

/** Bought vs promotional split of a direct charge's ledger row. */
function sdPushLedgerSplit(int $ledgerId): array
{
    $st = Database::getInstance()->prepare("SELECT -paid_delta AS paid, -promo_delta AS promo FROM credit_ledger WHERE id = ?");
    $st->execute([$ledgerId]);
    $r = $st->fetch();
    return ['paid' => (int) ($r['paid'] ?? 0), 'promo' => (int) ($r['promo'] ?? 0)];
}

/** Put a pushed car on the desk for its first 30 days and record the paid period. */
function sdPushActivate(int $pushId, array $split): void
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT * FROM car_pushes WHERE id = ?");
    $st->execute([$pushId]);
    $p = $st->fetch();
    $pdo->prepare("INSERT INTO broker_inventory (salesdesk_id, car_id, tracking_code, views, added_at, push_id) VALUES (?, ?, ?, 0, NOW(), ?)")
        ->execute([(int) $p['salesdesk_id'], (int) $p['car_id'], bin2hex(random_bytes(16)), $pushId]);
    $invId = (int) $pdo->lastInsertId();
    $pdo->prepare("UPDATE car_pushes SET status = 'active', inventory_id = ?, period_start = NOW(), period_end = NOW() + INTERVAL " . SD_PUSH_PERIOD_DAYS . " DAY,
                   responded_at = COALESCE(responded_at, NOW()) WHERE id = ?")->execute([$invId, $pushId]);
    $st->execute([$pushId]);
    $p = $st->fetch();
    sdPushRecordPeriod($p, $split);
}

function sdPushRecordPeriod(array $p, array $split): void
{
    // 0042: the broker's earnings (price minus the 10% fee) are fixed with the period. Before 0042 runs, 0042's own
    // backfill works them out.
    if (sdPushEarningsReady()) {
        [$fee, $net] = sdPushFeeSplit((int) $p['price_cents']);
        Database::getInstance()->prepare("INSERT INTO push_periods (push_id, broker_user_id, period_start, period_end, price_cents, paid_cents, promo_cents, fee_cents, net_cents, created_at)
                                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
            ->execute([(int) $p['id'], (int) $p['broker_user_id'], $p['period_start'], $p['period_end'], (int) $p['price_cents'], $split['paid'], $split['promo'], $fee, $net]);
        return;
    }
    Database::getInstance()->prepare("INSERT INTO push_periods (push_id, broker_user_id, period_start, period_end, price_cents, paid_cents, promo_cents, created_at)
                                      VALUES (?, ?, ?, ?, ?, ?, ?, NOW())")
        ->execute([(int) $p['id'], (int) $p['broker_user_id'], $p['period_start'], $p['period_end'], (int) $p['price_cents'], $split['paid'], $split['promo']]);
}

function sdPushNotifyBroker(int $brokerId, bool $elite, int $n, int $dealerId): void
{
    $st = Database::getInstance()->prepare("SELECT company_name FROM dealers WHERE id = ?");
    $st->execute([$dealerId]);
    $dealer = (string) ($st->fetchColumn() ?: 'A dealership');
    $title = $elite ? $dealer . ' wants to list ' . $n . ' car' . ($n === 1 ? '' : 's') . ' on your desk'
                    : $dealer . ' placed ' . $n . ' paid listing' . ($n === 1 ? '' : 's') . ' on your desk';
    $body  = $elite ? 'Accept or decline within ' . SD_PUSH_ANSWER_DAYS . ' days. You earn your listing price for each car you accept.'
                    : 'They’re on your desk for 30 days. You earn the listing fee; no commission on these cars.';
    try {
        Database::getInstance()->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'push', ?, ?, ?, NOW())")
            ->execute([$brokerId, $title, $body, json_encode(['link' => '/app/broker/pushes'])]);
    } catch (Throwable) {
    }
}

// ── Broker answers (Elite) ───────────────────────────────────

function sdPushFind(int $pushId): ?array
{
    $st = Database::getInstance()->prepare("SELECT * FROM car_pushes WHERE id = ?");
    $st->execute([$pushId]);
    return $st->fetch() ?: null;
}

/** An Elite broker accepts a pending push: the held credit is charged and the car goes on the desk. */
function sdPushAccept(int $pushId, int $brokerId): array
{
    $p = sdPushFind($pushId);
    if (!$p || (int) $p['broker_user_id'] !== $brokerId || $p['status'] !== 'pending') {
        return [false, 'That paid listing isn’t waiting for you.'];
    }
    $car = Database::getInstance()->prepare("SELECT status FROM cars WHERE id = ?");
    $car->execute([(int) $p['car_id']]);
    if ($car->fetchColumn() !== 'active') {
        sdPushClose($p, 'lapsed', 'The car is no longer for sale');
        return [false, 'That car is no longer for sale, so the paid listing was cancelled and the dealer’s credit returned.'];
    }
    // 0055: once live, only a Gold desk accepts, and only while the dealership's plan includes paid listings.
    if (sdPushTiersLive() && ($why = sdPushPendingBlocker($p)) !== null) {
        sdPushClose($p, 'lapsed', $why);
        return [false, str_replace('The broker moved', 'You moved', $why) . ', so this paid listing was cancelled and the dealer’s credit returned.'];
    }
    $hold = Database::getInstance()->prepare("SELECT paid_cents, promo_cents FROM credit_holds WHERE id = ?");
    $hold->execute([(int) $p['hold_id']]);
    $h = $hold->fetch();
    [$ok, $msg] = sdCreditCaptureHold((int) $p['hold_id'], $brokerId);
    if (!$ok) {
        return [false, $msg];
    }
    sdPushActivate($pushId, ['paid' => (int) ($h['paid_cents'] ?? 0), 'promo' => (int) ($h['promo_cents'] ?? 0)]);
    writeAuditLog('push.accepted', 'push', $pushId, ['status' => 'pending'], ['status' => 'active'], $brokerId);
    return [true, sdPushCarTitle((int) $p['car_id']) . ' is on your desk for 30 days.'];
}

/** An Elite broker declines: the dealer's held credit goes back. */
function sdPushDecline(int $pushId, int $brokerId): array
{
    $p = sdPushFind($pushId);
    if (!$p || (int) $p['broker_user_id'] !== $brokerId || $p['status'] !== 'pending') {
        return [false, 'That paid listing isn’t waiting for you.'];
    }
    sdPushClose($p, 'declined', 'Declined by the broker', $brokerId);
    return [true, 'Declined. The dealer’s credit has been returned.'];
}

/** Accept every pending push from one dealership (one charge per car). */
function sdPushAcceptAllFrom(int $dealerId, int $brokerId): array
{
    $st = Database::getInstance()->prepare("SELECT id FROM car_pushes WHERE broker_user_id = ? AND dealer_id = ? AND status = 'pending' ORDER BY id");
    $st->execute([$brokerId, $dealerId]);
    $ok = $no = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        sdPushAccept((int) $id, $brokerId)[0] ? $ok++ : $no++;
    }
    return [$ok > 0, $ok . ' car' . ($ok === 1 ? '' : 's') . ' accepted' . ($no ? '; ' . $no . ' couldn’t be (no longer for sale)' : '') . '.'];
}

/** Close a pending push (declined / lapsed: credit released) or end an active one (the desk row comes off). */
function sdPushClose(array $p, string $to, string $reason, ?int $actorId = null): void
{
    $pdo = Database::getInstance();
    if ($p['status'] === 'pending' && $p['hold_id']) {
        sdCreditReleaseHold((int) $p['hold_id'], $actorId);
    }
    if ($p['status'] === 'active') {
        $pdo->prepare("DELETE FROM broker_inventory WHERE push_id = ?")->execute([(int) $p['id']]);
    }
    $pdo->prepare("UPDATE car_pushes SET status = ?, ended_at = NOW(), end_reason = ?, responded_at = COALESCE(responded_at, NOW()) WHERE id = ?")
        ->execute([$to, mb_substr($reason, 0, 160), (int) $p['id']]);
    writeAuditLog('push.' . $to, 'push', (int) $p['id'], ['status' => $p['status']], ['status' => $to, 'reason' => $reason], $actorId);
}

// ── Moving down (new pricing, phase 5, 0055) ─────────────────

/** "Gold" / "Silver" / "Bronze" for a broker's current terms (the tier names, once live). */
function sdPushTermsLabel(int $terms): string
{
    return [2 => 'Gold', 1 => 'Silver'][$terms] ?? 'Bronze';
}

/**
 * Once live: why a listing still waiting for the broker's answer can no longer be accepted (the broker is no longer
 * Gold, or the dealership's plan no longer includes paid listings), or null. Its credit then goes back.
 */
function sdPushPendingBlocker(array $p): ?string
{
    if (!sdPushTiersLive()) {
        return null;
    }
    $terms = sdPushBrokerTerms((int) $p['broker_user_id']);
    if ($terms < 2) {
        return 'The broker moved down to ' . sdPushTermsLabel($terms);
    }
    if (!sdPushDealerCanPush((int) $p['dealer_id'])) {
        return 'The dealership’s plan no longer includes paid listings';
    }
    return null;
}

/**
 * Why a running listing won't renew at the end of its 30 days although renewal is on, or null:
 *   - the desk is offline (its broker is suspended, 0076);
 *   - the broker's plan no longer takes paid listings (once live: moved down to Bronze);
 *   - once live, the broker moved below the tier it was placed under (Gold → Silver ends Gold listings);
 *   - the dealership's plan no longer includes paid listings (e.g. dropped to Free).
 */
function sdPushRenewBlocker(array $p): ?string
{
    $on = Database::getInstance()->prepare('SELECT is_active FROM salesdesks WHERE id = ?');
    $on->execute([(int) $p['salesdesk_id']]);
    if (!(int) $on->fetchColumn()) {
        return 'The broker’s desk is offline';
    }
    $live  = sdPushTiersLive();
    $terms = sdPushBrokerTerms((int) $p['broker_user_id']);
    if ($terms === 0) {
        return $live ? 'The broker moved down to Bronze' : 'The broker’s plan no longer takes paid listings';
    }
    if ($live && !empty($p['placed_tier']) && $terms < ($p['placed_tier'] === 'gold' ? 2 : 1)) {
        return 'The broker moved down to ' . sdPushTermsLabel($terms);
    }
    if (!sdPushDealerCanPush((int) $p['dealer_id'])) {
        return 'The dealership’s plan no longer includes paid listings';
    }
    return null;
}

/** Can this dealership's business still place paid listings? Remembered for the request. */
function sdPushDealerCanPush(int $dealerId): bool
{
    static $memo = [];
    return $memo[$dealerId] ??= sdCreditOrgCanPush(sdDealerOrgId($dealerId));
}

/**
 * The price a running listing renews at. Before go-live: its own. Once live, on the desk's current terms: Silver
 * R0.50; Gold its own price, at most R5 (a listing placed before go-live at more comes down to R5).
 */
function sdPushRenewPrice(array $p): int
{
    $price = (int) $p['price_cents'];
    if (!sdPushTiersLive()) {
        return $price;
    }
    return sdPushBrokerTerms((int) $p['broker_user_id']) >= 2 ? min($price, sdPushMaxPrice()) : SD_PUSH_FEE_CENTS;
}

// ── Renewal on/off ───────────────────────────────────────────

/**
 * Stop (or resume) automatic renewal. $side 'dealer' (anyone in the pushing dealership's workspace / the pusher) or
 * 'broker' (the desk's broker). The car stays for the 30 days already paid.
 */
function sdPushSetRenew(int $pushId, string $side, bool $renew, int $actorId, ?int $dealerId = null): array
{
    $p = sdPushFind($pushId);
    if (!$p || $p['status'] !== 'active') {
        return [false, 'That paid listing isn’t running.'];
    }
    if ($side === 'broker' && (int) $p['broker_user_id'] !== $actorId) {
        return [false, 'That paid listing isn’t on your desk.'];
    }
    if ($side === 'dealer' && (int) $p['dealer_id'] !== (int) $dealerId) {
        return [false, 'That paid listing isn’t one of your dealership’s.'];
    }
    if ($renew && $p['renew_stopped_by'] !== null && $p['renew_stopped_by'] !== $side) {
        return [false, $side === 'dealer' ? 'The broker stopped this one renewing; only they can turn it back on.' : 'The dealer stopped this one renewing; only they can turn it back on.'];
    }
    Database::getInstance()->prepare("UPDATE car_pushes SET renew = ?, renew_stopped_by = ? WHERE id = ?")
        ->execute([$renew ? 1 : 0, $renew ? null : $side, $pushId]);
    writeAuditLog($renew ? 'push.renew_on' : 'push.renew_off', 'push', $pushId, ['renew' => (int) $p['renew']], ['renew' => $renew ? 1 : 0, 'by' => $side], $actorId);
    $until = date('j M Y', strtotime((string) $p['period_end']));
    return [true, $renew ? 'It renews automatically again on ' . $until . '.' : 'It won’t renew. It stays on the desk until ' . $until . '.'];
}

// ── Lists ────────────────────────────────────────────────────

/** Pushes for a dealership, or for one desk's broker. $status: 'pending' | 'active' | 'ended' (everything else). */
function sdPushList(string $by, int $id, string $status, int $limit = 200): array
{
    if (!sdPushReady()) {
        return [];
    }
    $col = $by === 'dealer' ? 'p.dealer_id' : 'p.broker_user_id';
    $st  = match ($status) {
        'pending' => "p.status = 'pending'",
        'active'  => "p.status = 'active'",
        default   => "p.status IN ('declined','lapsed','ended')",
    };
    $q = Database::getInstance()->prepare("
        SELECT p.*, CONCAT_WS(' ', c.year, c.make, c.model) AS car_title, c.price AS car_price,
               sd.display_name AS desk_name, d.company_name,
               TRIM(CONCAT(COALESCE(pr.first_name, ''), ' ', COALESCE(pr.last_name, ''))) AS pusher_name
        FROM car_pushes p
        JOIN cars c ON c.id = p.car_id
        JOIN salesdesks sd ON sd.id = p.salesdesk_id
        JOIN dealers d ON d.id = p.dealer_id
        LEFT JOIN profiles pr ON pr.user_id = p.pushed_by
        WHERE {$col} = ? AND {$st}
        ORDER BY " . ($status === 'active' ? 'p.period_end ASC' : 'p.id DESC') . " LIMIT " . max(1, min(1000, $limit))
    );
    $q->execute([$id]);
    $rows = $q->fetchAll();
    // Running listings that won't renew although renewal is on (the broker moved down, or the dealership's plan no
    // longer includes paid listings): the lists say so, with the date they come off.
    foreach ($rows as &$r) {
        $r['renew_blocker'] = $status === 'active' && (int) $r['renew'] ? sdPushRenewBlocker($r) : null;
        $r['renew_price']   = $status === 'active' ? sdPushRenewPrice($r) : (int) $r['price_cents'];   // once live: on the desk's current terms
    }
    unset($r);
    return $rows;
}

function sdPushCounts(string $by, int $id): array
{
    $out = ['pending' => 0, 'active' => 0, 'ended' => 0];
    if (!sdPushReady()) {
        return $out;
    }
    $col = $by === 'dealer' ? 'dealer_id' : 'broker_user_id';
    $st  = Database::getInstance()->prepare("SELECT status, COUNT(*) FROM car_pushes WHERE {$col} = ? GROUP BY status");
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $s => $n) {
        $out[in_array($s, ['pending', 'active'], true) ? $s : 'ended'] += (int) $n;
    }
    return $out;
}

// ── Leads on pushed placements ───────────────────────────────

/** Called after a lead locks its commission: on a pushed placement, that broker earns no commission. */
function sdPushLockLead(int $leadId): void
{
    if (!sdPushReady()) {
        return;
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT bi.push_id FROM leads l JOIN broker_inventory bi ON bi.salesdesk_id = l.salesdesk_id AND bi.car_id = l.car_id
                          WHERE l.id = ? AND bi.push_id IS NOT NULL LIMIT 1");
    $st->execute([$leadId]);
    $pushId = $st->fetchColumn();
    if (!$pushId) {
        return;
    }
    $bonus = sdSchemaHas('leads', 'network_bonus_value');
    $pdo->prepare("UPDATE leads SET push_id = ?, locked_commission_type = 'fixed', locked_commission_value = 0" . ($bonus ? ', network_bonus_value = NULL, network_bonus_type = NULL' : '') . " WHERE id = ?")
        ->execute([(int) $pushId, $leadId]);
}

// ── The hourly job ───────────────────────────────────────────

/**
 * Lapse unanswered Elite pushes (credit back), end placements whose car is no longer for sale, and renew placements
 * whose 30 days are up (or end them when renewal is off, the broker or business can no longer take part, or there's
 * not enough credit). Once live (0055) also releases waiting listings the broker can no longer accept, ends listings
 * whose broker moved below their tier, and renews on the desk's current terms. Returns log lines.
 */
function sdPushesRun(): array
{
    if (!sdPushReady()) {
        return ['Paid listings: database update 0041 not run yet; nothing to do.'];
    }
    $pdo = Database::getInstance();
    $n = ['lapsed' => 0, 'gone' => 0, 'renewed' => 0, 'ended' => 0, 'released' => 0];

    foreach ($pdo->query("SELECT * FROM car_pushes WHERE status = 'pending' AND pushed_at < NOW() - INTERVAL " . SD_PUSH_ANSWER_DAYS . " DAY LIMIT " . SD_PUSH_RUN_LIMIT)->fetchAll() as $p) {
        sdPushClose($p, 'lapsed', 'The broker didn’t answer within ' . SD_PUSH_ANSWER_DAYS . ' days');
        $n['lapsed']++;
    }
    // 0077: listings still running on a suspended broker's desk end, with credit for the days not shown.
    require_once __DIR__ . '/push_credit_back.php';
    [$unusedN, $unusedCents] = sdPushCreditUnusedSweep();
    // 0055: once live, listings waiting for a broker who is no longer Gold (or from a dealership whose plan no longer
    // includes paid listings) are released straight away: credit back.
    if (sdPushTiersLive()) {
        foreach ($pdo->query("SELECT * FROM car_pushes WHERE status = 'pending' LIMIT " . SD_PUSH_RUN_LIMIT)->fetchAll() as $p) {
            if (($why = sdPushPendingBlocker($p)) !== null) {
                sdPushClose($p, 'lapsed', $why);
                $n['released']++;
            }
        }
    }
    foreach ($pdo->query("SELECT p.* FROM car_pushes p JOIN cars c ON c.id = p.car_id WHERE p.status = 'active' AND c.status <> 'active' LIMIT " . SD_PUSH_RUN_LIMIT)->fetchAll() as $p) {
        sdPushClose($p, 'ended', 'The car is no longer for sale');
        $n['gone']++;
    }
    // Rows whose car or desk row disappeared (e.g. a deleted car).
    foreach ($pdo->query("SELECT p.* FROM car_pushes p LEFT JOIN cars c ON c.id = p.car_id WHERE p.status = 'active' AND c.id IS NULL LIMIT " . SD_PUSH_RUN_LIMIT)->fetchAll() as $p) {
        sdPushClose($p, 'ended', 'The car was removed');
        $n['gone']++;
    }

    foreach ($pdo->query("SELECT * FROM car_pushes WHERE status = 'active' AND period_end <= NOW() ORDER BY period_end LIMIT " . SD_PUSH_RUN_LIMIT)->fetchAll() as $p) {
        $why = null;
        if (!(int) $p['renew']) {
            $why = $p['renew_stopped_by'] === 'broker' ? 'Renewal stopped by the broker' : 'Renewal stopped by the dealer';
        } else {
            $why = sdPushRenewBlocker($p);
        }
        if ($why === null) {
            // 0055: once live, the listing renews on the desk's current terms (price and tier).
            $price = sdPushRenewPrice($p);
            [$ok, , $ledgerId] = sdCreditCharge((int) $p['account_id'], $price, (int) $p['pushed_by'], 'push', (int) $p['id'],
                'Renewal: ' . sdPushCarTitle((int) $p['car_id']));
            if ($ok) {
                $tier = sdPushTiersLive() && sdPushTierColumnReady() ? sdPushTermsTier(sdPushBrokerTerms((int) $p['broker_user_id'])) : null;
                $pdo->prepare("UPDATE car_pushes SET period_start = period_end, period_end = period_end + INTERVAL " . SD_PUSH_PERIOD_DAYS . " DAY, price_cents = ?"
                    . ($tier !== null ? ', placed_tier = ?' : '') . " WHERE id = ?")
                    ->execute(array_merge([$price], $tier !== null ? [$tier] : [], [(int) $p['id']]));
                if ($price !== (int) $p['price_cents']) {
                    writeAuditLog('push.repriced', 'push', (int) $p['id'], ['price_cents' => (int) $p['price_cents']], ['price_cents' => $price, 'why' => 'new pricing terms'], null);
                }
                $p2 = sdPushFind((int) $p['id']);
                sdPushRecordPeriod($p2, sdPushLedgerSplit((int) $ledgerId));
                $n['renewed']++;
                continue;
            }
            $why = 'Not enough credit to renew';
        }
        sdPushClose($p, 'ended', $why);
        $n['ended']++;
    }
    return ["Paid listings: {$n['renewed']} renewed, {$n['ended']} ended at the end of their 30 days, {$n['gone']} ended (car no longer for sale), {$n['lapsed']} lapsed (no answer)"
        . ($n['released'] ? ", {$n['released']} released (the broker moved down or the dealership's plan changed)" : '')
        . ($unusedN ? ", {$unusedN} ended on suspended brokers' desks (" . sdCreditMoney($unusedCents) . ' credited back for unused days)' : '') . '.'];
}

// ── The Push cars page (dealer and exec) ─────────────────────

/**
 * Handles the Push cars page for a dealership workspace or an exec: POST (review / push / renewal) and the state the
 * view (views/partials/push/page.php) needs. Redirects after a change (POST/redirect/GET).
 */
function sdPushPage(?array $ctx, bool $canAct, string $self, string $creditPath): array
{
    $ready    = sdPushReady();
    $launched = sdPushLaunched();
    $canPush  = $ready && $ctx !== null && sdCreditOrgCanPush($ctx['org_id']);
    $ids      = static fn($v): array => array_values(array_unique(array_filter(array_map('intval', is_array($v) ? $v : []))));
    $pp = ['self' => $self, 'ctx' => $ctx, 'can_act' => $canAct, 'ready' => $ready, 'launched' => $launched, 'can_push' => $canPush,
           'view' => 'push', 'step' => 'desks', 'filters' => [], 'desks' => [], 'chosen' => [], 'cars' => [], 'car_q' => '', 'preselect' => [],
           'review' => null, 'review_desks' => [], 'review_cars' => [], 'list' => [], 'counts' => ['pending' => 0, 'active' => 0, 'ended' => 0],
           'csrf' => generateCSRFToken(), 'credit_path' => $creditPath, 'wind_down' => false];
    if (!$canPush || !$launched) {
        // A dealership whose plan no longer includes paid listings (e.g. dropped to Free) still sees the ones it has
        // running, read-only: they stay to the end of their 30 days and don't renew.
        if ($ready && $launched && $ctx !== null && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            $pp['counts'] = sdPushCounts('dealer', $ctx['dealer_id']);
            if ($pp['counts']['active'] + $pp['counts']['pending'] > 0) {
                $view            = (string) ($_GET['view'] ?? '');
                $pp['wind_down'] = true;
                $pp['can_act']   = false;
                $pp['view']      = in_array($view, ['active', 'pending', 'ended'], true) ? $view : 'active';
                $pp['list']      = sdPushList('dealer', $ctx['dealer_id'], $pp['view']);
            }
        }
        return $pp;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        validateCSRF();
        $action = (string) ($_POST['action'] ?? '');
        if (!$canAct) {
            $_SESSION['flash_error'] = 'Only people who can make changes in this dealership’s workspace can place paid listings.';
            redirect($self);
        }
        if ($action === 'review') {
            $pp['review_desks'] = $ids($_POST['desks'] ?? []);
            $pp['review_cars']  = $ids($_POST['cars'] ?? []);
            $rv = sdPushPreview($ctx, $pp['review_desks'], $pp['review_cars']);
            if (!$rv['ok']) {
                $_SESSION['flash_error'] = $rv['message'];
                redirect($self . '?step=cars&' . http_build_query(['desks' => $pp['review_desks']]));
            }
            $pp['review'] = $rv;
            $pp['step']   = 'review';
            $pp['counts'] = sdPushCounts('dealer', $ctx['dealer_id']);
            return $pp;                                       // nothing changes: show the review
        }
        if ($action === 'push') {
            [$ok, $msg] = sdPushCreate($ctx, $ids($_POST['desks'] ?? []), $ids($_POST['cars'] ?? []), (int) ($_POST['account_id'] ?? 0));
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
            redirect($self . ($ok ? '?view=active' : ''));
        }
        if ($action === 'renew_off' || $action === 'renew_on') {
            [$ok, $msg] = sdPushSetRenew((int) ($_POST['push_id'] ?? 0), 'dealer', $action === 'renew_on', $ctx['user_id'], $ctx['dealer_id']);
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
            redirect($self . '?view=active');
        }
        redirect($self);
    }

    $pp['counts'] = sdPushCounts('dealer', $ctx['dealer_id']);
    $view = (string) ($_GET['view'] ?? 'push');
    if (in_array($view, ['active', 'pending', 'ended'], true)) {
        $pp['view'] = $view;
        $pp['list'] = sdPushList('dealer', $ctx['dealer_id'], $view);
        return $pp;
    }
    $deskIds = $ids($_GET['desks'] ?? []);
    if (($_GET['step'] ?? '') === 'cars' && $deskIds) {
        $all = [];
        foreach (sdPushDirectory([], 5000) as $d) {
            $all[(int) $d['desk_id']] = $d;
        }
        $pp['chosen'] = array_values(array_filter(array_map(static fn($id) => $all[$id] ?? null, $deskIds)));
        if ($pp['chosen']) {
            $pp['step']  = 'cars';
            $pp['car_q'] = mb_substr(trim((string) ($_GET['car_q'] ?? '')), 0, 60);
            $pp['cars']  = sdPushDealerCars($ctx['dealer_id'], $pp['car_q']);
            return $pp;
        }
    }
    $pp['preselect'] = $deskIds;
    $pp['filters'] = [
        'q'        => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 60),
        'province' => (string) ($_GET['province'] ?? ''),
        'badge'    => (string) ($_GET['badge'] ?? ''),
        'elite'    => ($_GET['elite'] ?? '') === '1' ? '1' : '',
    ];
    $pp['desks'] = sdPushDirectory($pp['filters']);
    return $pp;
}
