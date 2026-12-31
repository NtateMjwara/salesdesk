<?php
/**
 * SalesDesk — private sellers, phase 2 (0072, Sfiso 25 Dec 2026, docs/decisions/private-sellers.md).
 *
 * 1. Still for sale? Every SD_PRIVATE_STILL_EVERY_DAYS a live car's seller is asked, by email (one-click answers,
 *    account/sell/still.php) and in My cars. No answer in SD_PRIVATE_STILL_ANSWER_DAYS: the car is hidden (status
 *    'hidden', off SalesDesk, nothing deleted) until the seller says it's still for sale. Hidden for
 *    SD_PRIVATE_HIDDEN_DAYS: removed (weekly clean-up).
 * 2. The seller's figures: views (14 days), saves, enquiries, dealership offers, dealerships that looked; and a hint
 *    when a car buyers see gets views but no enquiries (with the middle price of similar cars).
 * 3. Dealership offers. The seller chose "Buyers and dealership offers" or "Dealership offers only". Every dealership
 *    (principal, workspace admin with write access, or the dealership's verified sales execs) sees those cars in
 *    Private cars (app/dealer/private-cars.php, app/exec/private-cars.php): town and province, photos, details, asking
 *    price, never the seller. One open offer per dealership per car (it can be raised), standing 1, 3 or 7 days,
 *    subject to inspection. The seller accepts or declines. Accepting copies the seller's first name, mobile and
 *    registration number to that offer (and the dealership's name and street address go to the seller); the car is
 *    'reserved' (off SalesDesk) and other offers end. The dealership marks it bought (the car is sold) or fell through
 *    (it goes back on SalesDesk); the seller can say the same. The seller's details on an offer are cleared
 *    SD_PRIVATE_OFFER_KEEP_DAYS after the outcome. No fee (Sfiso: "Nothing for now"). Brokers never see private cars.
 *
 * Daily job (cron/private-sellers-daily.php, sdPrivateDailyRun()): ends offers that ran out, hides cars with no answer,
 * asks the question, and emails each dealership (principal, unless switched off) the new private cars in its province.
 */

require_once __DIR__ . '/private_sellers.php';

const SD_PRIVATE_STILL_EVERY_DAYS   = 14;
const SD_PRIVATE_STILL_ANSWER_DAYS  = 7;
const SD_PRIVATE_HIDDEN_DAYS        = 60;
const SD_PRIVATE_OFFER_DAYS         = [1, 3, 7];
const SD_PRIVATE_OFFER_DEFAULT_DAYS = 3;
const SD_PRIVATE_OFFER_KEEP_DAYS    = 30;
const SD_PRIVATE_OFFER_NOTE_MAX     = 300;
const SD_PRIVATE_NUDGE_VIEWS        = 50;   // views in 14 days with no enquiry before the hint shows
const SD_PRIVATE_STATS_DAYS         = 14;

/** Mail from private sellers' features (seller or dealership). One place, so tests can catch it. */
function sdPrivateMail(string $to, string $subject, string $body, string $footer): bool
{
    return sdBuyerMail($to, $subject, $body, $footer, null);
}

/** An orange email button. */
function sdPrivateMailButton(string $url, string $label): string
{
    $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    return '<p style="margin:0 0 16px;"><a href="' . $e($url) . '" style="display:inline-block;background:#f26b1d;color:#222;font-weight:700;padding:12px 20px;border-radius:999px;text-decoration:none;">' . $e($label) . '</a></p>';
}

/** The seller's email and first name for a listing, or null. */
function sdPrivateSellerContact(array $l): ?array
{
    if (empty($l['account_id'])) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT id, email, first_name, phone FROM buyer_accounts WHERE id = ?");
    $st->execute([(int) $l['account_id']]);
    return $st->fetch() ?: null;
}

/** "2021 Toyota Corolla Cross" */
function sdPrivateCarTitle(array $l): string
{
    return trim(($l['year'] ?? '') . ' ' . ($l['make'] ?? '') . ' ' . ($l['model'] ?? ''));
}

/** "ends tomorrow" / "ends in 3 days" / "ends today" */
function sdPrivateEndsText(string $expiresAt): string
{
    $days = (int) floor((strtotime($expiresAt) - time()) / 86400);
    return match (true) {
        $days <= 0 => 'ends today',
        $days === 1 => 'ends tomorrow',
        default => 'ends in ' . $days . ' days',
    };
}

// ── 1. Still for sale? ───────────────────────────────────────

/** Ask the seller: a new one-click link, the answer due in 7 days, and the email. */
function sdPrivateStillAsk(array $l): void
{
    $token = bin2hex(random_bytes(24));
    Database::getInstance()->prepare("UPDATE private_listings SET still_asked_at = NOW(),
                                             still_due_at = NOW() + INTERVAL " . SD_PRIVATE_STILL_ANSWER_DAYS . " DAY, still_token = ?
                                      WHERE id = ?")
        ->execute([hash('sha256', $token), (int) $l['listing_id']]);
    $acc = sdPrivateSellerContact($l);
    if (!$acc) {
        return;
    }
    $stats = sdPrivateStats([$l])[(int) $l['listing_id']] ?? [];
    $e     = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $car   = sdPrivateCarTitle($l);
    $short = trim(($l['model'] ?? '') !== '' ? (string) $l['model'] : $car);
    $due   = date('j F', strtotime('+' . SD_PRIVATE_STILL_ANSWER_DAYS . ' days'));
    $link  = static fn(string $a) => sdSiteUrl('/account/sell/still?t=' . $token . '&a=' . $a);
    $btn   = static fn(string $url, string $label, bool $main) => '<p style="margin:0 0 10px;"><a href="' . $e($url) . '" style="display:block;text-align:center;'
        . ($main ? 'background:#f26b1d;color:#222;' : 'background:#fff;color:#1f1f1f;border:1px solid #d4d4d4;')
        . 'font-weight:700;padding:13px 20px;border-radius:999px;text-decoration:none;">' . $e($label) . '</a></p>';
    $facts = [];
    if (($l['audience'] ?? 'buyers') !== 'offers') {
        $facts[] = 'viewed <strong>' . (int) ($stats['views'] ?? 0) . ' times</strong>';
        $facts[] = 'saved by <strong>' . (int) ($stats['saves'] ?? 0) . ' people</strong>';
    }
    if (($l['audience'] ?? 'buyers') !== 'buyers') {
        $facts[] = 'dealerships made <strong>' . (int) ($stats['offers'] ?? 0) . ' offer' . ((int) ($stats['offers'] ?? 0) === 1 ? '' : 's') . '</strong>';
    }
    $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">Hi ' . $e($acc['first_name'] ?: 'there') . ', is your ' . $e($short) . ' still for sale?</h1>'
          . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 16px;">We check every 2 weeks, so buyers and dealerships only see cars they can buy.'
          . ($facts ? ' In the last ' . SD_PRIVATE_STATS_DAYS . ' days your ' . $e($car) . ' was ' . implode(', ', $facts) . '.' : '') . '</p>'
          . $btn($link('yes'), 'Yes, it’s still for sale', true)
          . $btn($link('sold'), 'It’s sold', false)
          . $btn($link('remove'), 'Take it off SalesDesk', false)
          . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:14px 0 0;">No answer by ' . $e($due) . ', and we hide your car until you tell us it’s still for sale. Nothing is deleted. You can also answer in My SalesDesk → My cars.</p>';
    sdPrivateMail((string) $acc['email'], 'Is your ' . $short . ' still for sale?', $body, 'You’re selling a car on SalesDesk.');
    writeAuditLog('private_car.still_asked', 'private_listing', (int) $l['listing_id'], null, null, null);
}

/** The listing a one-click link is for (only while its question is open), or null. */
function sdPrivateStillByToken(string $token): ?array
{
    if (!sdPrivateOffersReady() || !preg_match('/^[a-f0-9]{48}$/', $token)) {
        return null;
    }
    $st = Database::getInstance()->prepare(sdPrivateListingSelect() . "
        WHERE pl.still_token = ? AND pl.still_asked_at > NOW() - INTERVAL " . SD_PRIVATE_STILL_ANSWER_DAYS . " DAY
          AND pl.status IN ('live', 'reserved')");
    $st->execute([hash('sha256', $token)]);
    return $st->fetch() ?: null;
}

/**
 * The seller's answer: yes (still for sale: it stays, or comes back if hidden; on a reserved car the deal fell
 * through), sold, or remove. $by: 'seller' (signed in) or 'link'. Returns [ok, message].
 */
function sdPrivateStillAnswer(array $l, string $answer): array
{
    $id = (int) $l['listing_id'];
    $st = (string) $l['listing_status'];
    if (!in_array($st, ['live', 'hidden', 'reserved'], true) || empty($l['account_id'])) {
        return [false, 'This car isn’t on SalesDesk any more.'];
    }
    $pdo   = Database::getInstance();
    $short = trim((string) $l['model']) !== '' ? (string) $l['model'] : 'car';
    $clear = static fn() => $pdo->prepare("UPDATE private_listings SET still_due_at = NULL, still_token = NULL WHERE id = ?")->execute([$id]);
    if ($answer === 'yes') {
        if ($st === 'reserved') {
            $res = sdPrivateOfferFellThrough($id, 'seller');
            $clear();
            return $res[0] ? [true, 'Thanks. Your ' . $short . ' is back on SalesDesk.'] : $res;
        }
        $pdo->prepare("UPDATE private_listings SET status = 'live', still_confirmed_at = NOW(), still_due_at = NULL, still_token = NULL,
                              hidden_at = NULL WHERE id = ?")->execute([$id]);
        $pdo->prepare("UPDATE cars SET status = ? WHERE id = ?")
            ->execute([sdPrivateCarStatusFor('live', (string) $l['audience']), (int) $l['car_id']]);
        writeAuditLog('private_car.still_yes', 'private_listing', $id, ['status' => $st], ['status' => 'live'], null);
        $next = date('j F', strtotime('+' . SD_PRIVATE_STILL_EVERY_DAYS . ' days'));
        return [true, $st === 'hidden'
            ? 'Thanks. Your ' . $short . ' is back on SalesDesk, and we’ll ask again on ' . $next . '.'
            : 'Thanks. Your ' . $short . ' stays on SalesDesk, and we’ll ask again on ' . $next . '.'];
    }
    if ($answer === 'sold') {
        $res = sdPrivateSellerAction((int) $l['account_id'], $id, 'sold');
        $clear();
        return $res[0] ? [true, 'Congratulations on the sale. Your ' . $short . ' is off SalesDesk, and you can list another car.'] : $res;
    }
    if ($answer === 'remove') {
        if ($st === 'reserved') {
            sdPrivateOfferFellThrough($id, 'seller');
        }
        $res = sdPrivateSellerAction((int) $l['account_id'], $id, 'remove');
        $clear();
        return $res[0] ? [true, 'Your ' . $short . ' is off SalesDesk. Buyers and dealerships no longer see it.'] : $res;
    }
    return [false, 'Unknown answer.'];
}

/** Hide a live car whose question wasn't answered in time, and tell the seller. */
function sdPrivateHide(array $l): void
{
    $id  = (int) $l['listing_id'];
    $pdo = Database::getInstance();
    $pdo->prepare("UPDATE private_listings SET status = 'hidden', hidden_at = NOW(), still_due_at = NULL, still_token = NULL WHERE id = ?")
        ->execute([$id]);
    $pdo->prepare("UPDATE cars SET status = 'paused' WHERE id = ?")->execute([(int) $l['car_id']]);
    sdPrivateEndOpenOffers($id);
    writeAuditLog('private_car.hidden', 'private_listing', $id, ['status' => 'live'], ['status' => 'hidden'], null);
    $acc = sdPrivateSellerContact($l);
    if (!$acc) {
        return;
    }
    $e    = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $car  = sdPrivateCarTitle($l);
    $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">We’ve hidden your ' . $e($car) . '</h1>'
          . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">We didn’t hear whether it’s still for sale, so buyers and dealerships don’t see it for now. Nothing is deleted: tell us it’s still for sale in My cars and it’s back straight away.</p>'
          . sdPrivateMailButton(sdSiteUrl('/account/?tab=cars'), 'Go to My cars')
          . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0;">Hidden cars are taken off SalesDesk after ' . SD_PRIVATE_HIDDEN_DAYS . ' days.</p>';
    sdPrivateMail((string) $acc['email'], 'Your ' . $car . ' is hidden on SalesDesk', $body, 'You’re selling a car on SalesDesk.');
}

// ── 2. The seller's figures ──────────────────────────────────

/**
 * Figures per listing (keyed by listing id): views and enquiries in the last 14 days, saves, offers (made in the last
 * 14 days, or accepted), dealerships that looked in the last 14 days.
 */
function sdPrivateStats(array $listings): array
{
    $out = [];
    if (!$listings) {
        return $out;
    }
    $byCar = [];
    foreach ($listings as $l) {
        $out[(int) $l['listing_id']] = ['views' => 0, 'saves' => 0, 'enquiries' => 0, 'enquiries_recent' => 0, 'offers' => 0, 'dealers_seen' => 0];
        $byCar[(int) $l['car_id']] = (int) $l['listing_id'];
    }
    $pdo   = Database::getInstance();
    $cars  = array_keys($byCar);
    $lids  = array_values($byCar);
    $cIn   = implode(',', array_fill(0, count($cars), '?'));
    $lIn   = implode(',', array_fill(0, count($lids), '?'));
    $days  = SD_PRIVATE_STATS_DAYS;
    $add   = static function (string $sql, array $args, string $key, bool $byListing) use ($pdo, &$out, $byCar): void {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($args);
            foreach ($st->fetchAll() as $r) {
                $lid = $byListing ? (int) $r['k'] : ($byCar[(int) $r['k']] ?? 0);
                if (isset($out[$lid])) {
                    $out[$lid][$key] += (int) $r['n'];
                }
            }
        } catch (Throwable $e) {
            error_log('[SalesDesk private stats] ' . $e->getMessage());
        }
    };
    $add("SELECT car_id k, COUNT(*) n FROM car_views WHERE car_id IN ($cIn) AND viewed_at > NOW() - INTERVAL $days DAY GROUP BY car_id", $cars, 'views', false);
    $add("SELECT car_id k, COUNT(*) n FROM visitor_wishlist WHERE car_id IN ($cIn) GROUP BY car_id", $cars, 'saves', false);
    $add("SELECT car_id k, COUNT(*) n FROM buyer_saved_cars WHERE car_id IN ($cIn) GROUP BY car_id", $cars, 'saves', false);
    $add("SELECT listing_id k, COUNT(*) n FROM private_enquiries WHERE listing_id IN ($lIn) GROUP BY listing_id", $lids, 'enquiries', true);
    $add("SELECT listing_id k, COUNT(*) n FROM private_enquiries WHERE listing_id IN ($lIn) AND created_at > NOW() - INTERVAL $days DAY GROUP BY listing_id", $lids, 'enquiries_recent', true);
    if (sdPrivatePhase3Ready()) {   // 0073: buyers who wrote (one conversation each) count as enquiries
        $add("SELECT listing_id k, COUNT(*) n FROM private_threads WHERE listing_id IN ($lIn) GROUP BY listing_id", $lids, 'enquiries', true);
        $add("SELECT listing_id k, COUNT(*) n FROM private_threads WHERE listing_id IN ($lIn) AND created_at > NOW() - INTERVAL $days DAY GROUP BY listing_id", $lids, 'enquiries_recent', true);
    }
    if (sdPrivateOffersReady()) {
        $add("SELECT listing_id k, COUNT(*) n FROM private_offers WHERE listing_id IN ($lIn)
              AND (created_at > NOW() - INTERVAL $days DAY OR status IN ('accepted', 'bought')) GROUP BY listing_id", $lids, 'offers', true);
        $add("SELECT listing_id k, COUNT(*) n FROM private_dealer_views WHERE listing_id IN ($lIn)
              AND last_seen_at > NOW() - INTERVAL $days DAY GROUP BY listing_id", $lids, 'dealers_seen', true);
    }
    return $out;
}

/**
 * The hint on a car buyers see that gets views but no enquiries: null, or ['median' => float|null, 'count' => int].
 * Only once it has been live a week.
 */
function sdPrivateNudge(array $l, array $stats): ?array
{
    if ($l['listing_status'] !== 'live' || ($l['audience'] ?? 'buyers') === 'offers'
        || (int) ($stats['views'] ?? 0) < SD_PRIVATE_NUDGE_VIEWS || (int) ($stats['enquiries_recent'] ?? 0) > 0
        || strtotime((string) ($l['live_at'] ?? 'now')) > strtotime('-7 days')) {
        return null;
    }
    require_once __DIR__ . '/price_context.php';
    $ctx = sdPriceContext(['id' => (int) $l['car_id'], 'make' => $l['make'], 'model' => $l['model'], 'year' => $l['year'],
                           'price' => $l['price'], 'mileage' => $l['mileage'], 'condition_type' => 'used']);
    return ['median' => $ctx ? (float) $ctx['median'] : null, 'count' => $ctx ? (int) $ctx['count'] : 0];
}

// ── 3. Dealership offers ─────────────────────────────────────

/**
 * SQL: dealerships can see this car and make offers. 0073: a trade-in in its first look is only for the dealership the
 * buyer enquired with ($dealerId: the dealership looking; null: every dealership, e.g. counts and the daily email).
 */
function sdPrivateOfferableSql(string $pl = 'pl', ?int $dealerId = null): string
{
    $sql = "{$pl}.status = 'live' AND {$pl}.audience IN ('both', 'offers') AND {$pl}.account_id IS NOT NULL";
    if (sdPrivatePhase3Ready()) {
        $sql .= " AND ({$pl}.trade_in_dealer_id IS NULL OR ({$pl}.first_look_until IS NOT NULL AND {$pl}.first_look_until <= NOW())"
              . ($dealerId ? " OR {$pl}.trade_in_dealer_id = " . (int) $dealerId : '') . ")";
    }
    return $sql;
}

/** The dealership's province, or null. */
function sdPrivateDealerProvince(int $dealerId): ?string
{
    $st = Database::getInstance()->prepare("SELECT a.province FROM dealers d LEFT JOIN addresses a ON a.id = d.address_id WHERE d.id = ?");
    $st->execute([$dealerId]);
    $p = $st->fetchColumn();
    return $p ? (string) $p : null;
}

/** The SELECT for a car as a dealership sees it (no seller details). */
function sdPrivateDealerSelect(): string
{
    return "SELECT pl.id AS listing_id, pl.status AS listing_status, pl.audience, pl.finance_status, pl.live_at, pl.reviewed_at,
                   c.id AS car_id, c.make, c.model, c.variant, c.year, c.price, c.mileage, c.transmission, c.fuel_type, c.body_type,
                   c.colour, c.service_history, c.description, c.image_urls, a.city AS town, a.province,
                   (SELECT po.amount FROM private_offers po WHERE po.listing_id = pl.id AND po.dealer_id = ? AND po.status = 'open'
                     AND po.expires_at > NOW() ORDER BY po.id DESC LIMIT 1) AS my_offer,
                   (SELECT po.expires_at FROM private_offers po WHERE po.listing_id = pl.id AND po.dealer_id = ? AND po.status = 'open'
                     AND po.expires_at > NOW() ORDER BY po.id DESC LIMIT 1) AS my_offer_until,
                   (SELECT 1 FROM private_dealer_views v WHERE v.listing_id = pl.id AND v.dealer_id = ?) AS seen" . (sdPrivatePhase3Ready() ? ",
                   pl.trade_in_dealer_id, pl.trade_in_lead_id, pl.first_look_until, pl.price_before, pl.price_lowered_at,
                   (SELECT po.counter_amount FROM private_offers po WHERE po.listing_id = pl.id AND po.dealer_id = " . '?' . " AND po.status = 'open'
                     AND po.expires_at > NOW() ORDER BY po.id DESC LIMIT 1) AS my_counter" : '') . "
            FROM private_listings pl
            JOIN cars c ON c.id = pl.car_id
            JOIN dealers d ON d.id = c.dealer_id
            LEFT JOIN addresses a ON a.id = d.address_id";
}

/** The values for sdPrivateDealerSelect()'s placeholders. */
function sdPrivateDealerSelectArgs(int $dealerId): array
{
    return array_fill(0, sdPrivatePhase3Ready() ? 4 : 3, $dealerId);
}

/** Cars dealerships can make offers on, filtered: province, make, max_price. Newest first. */
function sdPrivateDealerCars(int $dealerId, array $f): array
{
    $p3   = sdPrivatePhase3Ready();
    $sql  = sdPrivateDealerSelect() . " WHERE " . sdPrivateOfferableSql('pl', $dealerId);
    $args = sdPrivateDealerSelectArgs($dealerId);
    if (!empty($f['province'])) {
        // 0073: the dealership's own trade-ins show whatever the province.
        $sql .= $p3 ? " AND (a.province = ? OR pl.trade_in_dealer_id = " . (int) $dealerId . ")" : " AND a.province = ?";
        $args[] = (string) $f['province'];
    }
    if (!empty($f['make'])) {
        $sql .= " AND c.make = ?";
        $args[] = (string) $f['make'];
    }
    if (!empty($f['max_price'])) {
        $sql .= " AND c.price <= ?";
        $args[] = (int) $f['max_price'];
    }
    $sql .= " ORDER BY " . ($p3 ? "(pl.trade_in_dealer_id = " . (int) $dealerId . " AND pl.first_look_until > NOW()) DESC, " : '')
          . "COALESCE(pl.still_confirmed_at, pl.reviewed_at) DESC, pl.id DESC LIMIT 100";
    $st = Database::getInstance()->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

/** One car a dealership can make an offer on, or null. */
function sdPrivateDealerCar(int $dealerId, int $listingId): ?array
{
    $st = Database::getInstance()->prepare(sdPrivateDealerSelect() . " WHERE pl.id = ? AND " . sdPrivateOfferableSql('pl', $dealerId));
    $st->execute(array_merge(sdPrivateDealerSelectArgs($dealerId), [$listingId]));
    return $st->fetch() ?: null;
}

/** Makes of the cars taking offers (the filter). */
function sdPrivateDealerMakes(): array
{
    return Database::getInstance()->query("SELECT DISTINCT c.make FROM private_listings pl JOIN cars c ON c.id = pl.car_id
                                           WHERE " . sdPrivateOfferableSql() . " ORDER BY c.make")->fetchAll(PDO::FETCH_COLUMN);
}

/** Cars taking offers in the dealership's province it hasn't opened yet (the menu badge). */
function sdPrivateNewForDealer(int $dealerId): int
{
    static $memo = [];
    if (isset($memo[$dealerId])) {
        return $memo[$dealerId];
    }
    if (!sdPrivateOffersReady() || $dealerId <= 0) {
        return $memo[$dealerId] = 0;
    }
    try {
        $st = Database::getInstance()->prepare("
            SELECT COUNT(*) FROM private_listings pl
            JOIN cars c ON c.id = pl.car_id JOIN dealers d ON d.id = c.dealer_id LEFT JOIN addresses a ON a.id = d.address_id
            WHERE " . sdPrivateOfferableSql('pl', $dealerId) . "
              AND (a.province = (SELECT a2.province FROM dealers d2 JOIN addresses a2 ON a2.id = d2.address_id WHERE d2.id = ?)"
              . (sdPrivatePhase3Ready() ? " OR pl.trade_in_dealer_id = " . (int) $dealerId : '') . ")
              AND NOT EXISTS (SELECT 1 FROM private_dealer_views v WHERE v.listing_id = pl.id AND v.dealer_id = ?)");
        $st->execute([$dealerId, $dealerId]);
        return $memo[$dealerId] = (int) $st->fetchColumn();
    } catch (Throwable) {
        return $memo[$dealerId] = 0;
    }
}

/** The dealership opened this car (the seller's "seen by" figure, and "New" goes). */
function sdPrivateMarkSeen(int $listingId, int $dealerId): void
{
    try {
        Database::getInstance()->prepare("INSERT INTO private_dealer_views (listing_id, dealer_id, first_seen_at, last_seen_at)
                                          VALUES (?, ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE last_seen_at = NOW()")
            ->execute([$listingId, $dealerId]);
    } catch (Throwable $e) {
        error_log('[SalesDesk private offers] seen: ' . $e->getMessage());
    }
}

/** The dealership's open offer on a car, or null. */
function sdPrivateMyOffer(int $dealerId, int $listingId): ?array
{
    $st = Database::getInstance()->prepare("SELECT * FROM private_offers WHERE dealer_id = ? AND listing_id = ? AND status = 'open'
                                            AND expires_at > NOW() ORDER BY id DESC LIMIT 1");
    $st->execute([$dealerId, $listingId]);
    return $st->fetch() ?: null;
}

/** Rand amount typed as "300 000" / "R300,000" / "300000.00" → whole rand. */
function sdPrivateParseAmount(string $raw): int
{
    $raw = preg_replace('/[.,]\d{1,2}$/', '', trim($raw));
    return (int) preg_replace('/\D/', '', (string) $raw);
}

/**
 * A dealership makes an offer, or raises its open one. Returns [ok, message].
 */
function sdPrivateMakeOffer(int $dealerId, int $userId, int $listingId, string $amountRaw, int $days, string $note): array
{
    if (!sdPrivateOffersReady() || $dealerId <= 0) {
        return [false, 'Offers aren’t open yet.'];
    }
    $l = sdPrivateDealerCar($dealerId, $listingId);
    if (!$l) {
        return [false, 'This car isn’t taking offers any more.'];
    }
    $amount = sdPrivateParseAmount($amountRaw);
    $price  = (int) round((float) $l['price']);
    if ($amount < 1000) {
        return [false, 'Please enter your offer in rand, e.g. 300 000.'];
    }
    if ($price > 0 && $amount > $price) {
        return [false, 'Your offer is more than the seller asks (' . sdRand($price) . '). Offer up to the asking price.'];
    }
    $days = in_array($days, SD_PRIVATE_OFFER_DAYS, true) ? $days : SD_PRIVATE_OFFER_DEFAULT_DAYS;
    $note = mb_substr(trim(strip_tags($note)), 0, SD_PRIVATE_OFFER_NOTE_MAX);
    $pdo  = Database::getInstance();
    $mine = sdPrivateMyOffer($dealerId, $listingId);
    if ($mine) {
        if ($amount <= (int) $mine['amount']) {
            return [false, 'Your offer stands at ' . sdRand($mine['amount']) . '. To change it, offer more.'];
        }
        $counter = sdPrivatePhase3Ready() && !empty($mine['counter_amount']) ? (int) round((float) $mine['counter_amount']) : 0;
        if ($counter > 0 && $amount >= $counter) {
            return [false, 'The seller would take ' . sdRand($counter) . '. To pay that, accept their counter-offer.'];
        }
        $pdo->prepare("UPDATE private_offers SET amount = ?, note = ?, user_id = ?, expires_at = NOW() + INTERVAL $days DAY WHERE id = ?")
            ->execute([$amount, $note !== '' ? $note : $mine['note'], $userId, (int) $mine['id']]);
        if ($counter > 0) {
            // A new offer answers the counter: the seller accepts or declines it (one counter per offer).
            $pdo->prepare("UPDATE private_offers SET counter_amount = NULL WHERE id = ?")->execute([(int) $mine['id']]);
        }
        $offerId = (int) $mine['id'];
        writeAuditLog('private_offer.raised', 'private_offer', $offerId, ['amount' => (int) $mine['amount']], ['amount' => $amount], $userId);
    } else {
        $pdo->prepare("INSERT INTO private_offers (listing_id, car_id, dealer_id, user_id, amount, note, status, expires_at, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, 'open', NOW() + INTERVAL $days DAY, NOW())")
            ->execute([$listingId, (int) $l['car_id'], $dealerId, $userId, $amount, $note !== '' ? $note : null]);
        $offerId = (int) $pdo->lastInsertId();
        writeAuditLog('private_offer.made', 'private_offer', $offerId, null, ['amount' => $amount, 'listing_id' => $listingId], $userId);
    }
    sdPrivateMarkSeen($listingId, $dealerId);
    sdPrivateOfferEmailSeller($listingId, $offerId, (bool) $mine);
    $until = date('j M', strtotime('+' . $days . ' days'));
    return [true, ($mine ? 'Offer raised to ' : 'Offer sent: ') . sdRand($amount) . ', standing until ' . $until . '. We’ll tell you when the seller answers.'];
}

/** Email the seller about a new (or raised) offer. */
function sdPrivateOfferEmailSeller(int $listingId, int $offerId, bool $raised): void
{
    $l = sdPrivateListing($listingId);
    $o = sdPrivateOfferRow($offerId);
    $acc = $l ? sdPrivateSellerContact($l) : null;
    if (!$l || !$o || !$acc) {
        return;
    }
    $e    = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $car  = sdPrivateCarTitle($l);
    $who  = $o['company_name'] . ($o['city'] ? ', ' . $o['city'] : '');
    $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">' . ($raised ? 'A dealership raised its offer' : 'A dealership made an offer') . ' on your ' . $e($car) . '</h1>'
          . '<p style="font-size:26px;font-weight:700;color:#0f172a;margin:0 0 4px;">' . $e(sdRand($o['amount'])) . '</p>'
          . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 6px;">' . $e($who) . ' · ' . $e(sdPrivateEndsText((string) $o['expires_at'])) . '</p>'
          . ($o['note'] ? '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">“' . $e($o['note']) . '”</p>' : '')
          . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">Every offer is subject to inspection. Accept or decline it in My SalesDesk. Accepting gives this dealership your first name, mobile number and registration number to book an inspection.</p>'
          . sdPrivateMailButton(sdSiteUrl('/account/?tab=cars'), 'See your offers');
    sdPrivateMail((string) $acc['email'], ($raised ? 'Offer raised: ' : 'New offer: ') . sdRand($o['amount']) . ' for your ' . ($l['model'] ?: $car), $body,
        'You’re selling a car on SalesDesk and chose to get offers from dealerships.');
}

/** An offer with its dealership's name and address. */
function sdPrivateOfferRow(int $offerId): ?array
{
    $st = Database::getInstance()->prepare("SELECT po.*, d.company_name, a.city, a.suburb, a.street_line1, a.province
                                            FROM private_offers po JOIN dealers d ON d.id = po.dealer_id
                                            LEFT JOIN addresses a ON a.id = d.address_id WHERE po.id = ?");
    $st->execute([$offerId]);
    return $st->fetch() ?: null;
}

/** The dealership's street address, as one line. */
function sdPrivateDealerAddress(array $o): string
{
    return implode(', ', array_filter([trim((string) ($o['street_line1'] ?? '')), trim((string) ($o['suburb'] ?? '')), trim((string) ($o['city'] ?? ''))]));
}

/**
 * The offers on a listing for the seller: open ones (highest first), then the rest. Each row gains 'is_open'
 * (still standing) and 'label' (what happened).
 */
function sdPrivateSellerOffers(int $listingId): array
{
    if (!sdPrivateOffersReady()) {
        return [];
    }
    $st = Database::getInstance()->prepare("SELECT po.*, d.company_name, a.city, a.suburb, a.street_line1
                                            FROM private_offers po JOIN dealers d ON d.id = po.dealer_id
                                            LEFT JOIN addresses a ON a.id = d.address_id
                                            WHERE po.listing_id = ? AND po.created_at > NOW() - INTERVAL 90 DAY
                                            ORDER BY (po.status = 'open' AND po.expires_at > NOW()) DESC, po.status = 'accepted' DESC,
                                                     po.amount DESC LIMIT 40");
    $st->execute([$listingId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['is_open'] = $r['status'] === 'open' && strtotime((string) $r['expires_at']) > time();
        $r['label']   = match (true) {
            $r['is_open'] => '',
            $r['status'] === 'open', $r['status'] === 'ended' => 'Ended',
            $r['status'] === 'declined' => 'You declined',
            $r['status'] === 'accepted' => 'Accepted',
            $r['status'] === 'bought' => 'Sold to them',
            $r['status'] === 'fell_through' => 'Fell through',
            default => '',
        };
    }
    unset($r);
    return $rows;
}

/** The accepted offer on a reserved listing, with the dealership. */
function sdPrivateAcceptedOffer(int $listingId): ?array
{
    $st = Database::getInstance()->prepare("SELECT id FROM private_offers WHERE listing_id = ? AND status = 'accepted' ORDER BY id DESC LIMIT 1");
    $st->execute([$listingId]);
    $id = (int) $st->fetchColumn();
    return $id ? sdPrivateOfferRow($id) : null;
}

/** Where a dealership user sees private cars: the dealer or exec portal. */
function sdPrivateDealerPage(?int $userId, string $query = ''): string
{
    $role = '';
    if ($userId) {
        $st = Database::getInstance()->prepare("SELECT role FROM users WHERE id = ?");
        $st->execute([$userId]);
        $role = (string) $st->fetchColumn();
    }
    return ($role === 'sales_exec' ? '/app/exec/private-cars' : '/app/dealer/private-cars') . $query;
}

/** Tell the person who made an offer (in the portal; by email when $mail). */
function sdPrivateTellDealer(array $o, string $title, string $body, bool $mail, string $query = '?view=sent'): void
{
    $uid = (int) ($o['user_id'] ?? 0);
    if ($uid <= 0) {
        return;
    }
    require_once __DIR__ . '/principal_controls.php';
    $link = sdPrivateDealerPage($uid, $query);
    sdNotify($uid, 'private_offer', $title, $body, ['link' => $link]);
    if ($mail) {
        $st = Database::getInstance()->prepare("SELECT email FROM users WHERE id = ? AND status = 'active'");
        $st->execute([$uid]);
        $email = (string) $st->fetchColumn();
        if ($email !== '') {
            $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            sdPrivateMail($email, $title, '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">' . $e($title) . '</h1>'
                . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">' . nl2br($e($body)) . '</p>'
                . sdPrivateMailButton(sdSiteUrl($link), 'Open Private cars'),
                'You made an offer on a private seller’s car on SalesDesk.');
        }
    }
}

/** An offer on one of the seller's cars, with its listing, or null. */
function sdPrivateOfferForSeller(int $accountId, int $offerId): ?array
{
    $st = Database::getInstance()->prepare("SELECT po.*, pl.status AS listing_status, pl.account_id, pl.reg_number AS listing_reg
                                            FROM private_offers po JOIN private_listings pl ON pl.id = po.listing_id
                                            WHERE po.id = ? AND pl.account_id = ?");
    $st->execute([$offerId, $accountId]);
    return $st->fetch() ?: null;
}

/** The seller accepts an offer. Returns [ok, message]. */
function sdPrivateAcceptOffer(int $accountId, int $offerId): array
{
    $o = sdPrivateOfferForSeller($accountId, $offerId);
    if (!$o || $o['status'] !== 'open' || strtotime((string) $o['expires_at']) <= time()) {
        return [false, 'That offer has ended.'];
    }
    if ($o['listing_status'] !== 'live') {
        return [false, 'Your car isn’t live, so offers can’t be accepted now.'];
    }
    if (sdPrivatePhase3Ready() && !empty($o['counter_amount'])) {
        return [false, 'You said you’d take ' . sdRand($o['counter_amount']) . '. Wait for the dealership to answer.'];
    }
    return sdPrivateAcceptCore($o, $accountId, null, 'seller');
}

/**
 * An offer is accepted: by the seller, or by the dealership accepting the seller's counter-offer ($amount: the counter).
 * The seller's first name, mobile and registration number go to that dealership; the car is reserved; other offers end.
 */
function sdPrivateAcceptCore(array $o, int $accountId, ?int $amount, string $by, ?int $actorId = null): array
{
    $offerId = (int) $o['id'];
    $st = Database::getInstance()->prepare("SELECT first_name, phone, email FROM buyer_accounts WHERE id = ?");
    $st->execute([$accountId]);
    $acc = $st->fetch() ?: [];
    $lid = (int) $o['listing_id'];
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $up = $pdo->prepare("UPDATE private_offers SET status = 'accepted', answered_at = NOW(), seller_name = ?, seller_phone = ?, reg_number = ?
                             WHERE id = ? AND status = 'open'");
        $up->execute([mb_substr((string) ($acc['first_name'] ?? ''), 0, 80), mb_substr((string) ($acc['phone'] ?? ''), 0, 30),
                      $o['listing_reg'], $offerId]);
        if ($amount !== null && $up->rowCount() === 1) {
            $pdo->prepare("UPDATE private_offers SET amount = ?, counter_amount = NULL WHERE id = ?")->execute([$amount, $offerId]);
            $o['amount'] = $amount;
        }
        if ($up->rowCount() !== 1) {
            $pdo->rollBack();
            return [false, 'That offer has ended.'];
        }
        $others = $pdo->prepare("SELECT id, user_id, amount FROM private_offers WHERE listing_id = ? AND status = 'open' AND id <> ?");
        $others->execute([$lid, $offerId]);
        $ended = $others->fetchAll();
        $pdo->prepare("UPDATE private_offers SET status = 'ended' WHERE listing_id = ? AND status = 'open' AND id <> ?")->execute([$lid, $offerId]);
        $pdo->prepare("UPDATE private_listings SET status = 'reserved', still_confirmed_at = NOW(), still_due_at = NULL, still_token = NULL WHERE id = ?")
            ->execute([$lid]);
        $pdo->prepare("UPDATE cars SET status = 'paused' WHERE id = ?")->execute([(int) $o['car_id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk private offers] accept: ' . $e->getMessage());
        return [false, 'Something went wrong. Please try again.'];
    }
    writeAuditLog('private_offer.accepted', 'private_offer', $offerId, null, ['listing_id' => $lid, 'by' => $by] + ($amount !== null ? ['counter' => $amount] : []), $actorId);
    $l   = sdPrivateListing($lid);
    $car = $l ? sdPrivateCarTitle($l) : 'the car';
    $row = sdPrivateOfferRow($offerId);
    foreach ($ended as $x) {
        sdPrivateTellDealer($x, 'Offer ended: ' . $car, ($by === 'dealer' ? 'The seller agreed a price with another dealership' : 'The seller accepted another dealership’s offer') . ' for the ' . $car . '.', false);
    }
    if ($by === 'dealer') {
        // The dealership accepted the seller's counter-offer: the seller is told by email.
        if (!empty($acc['email'])) {
            $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            $who = (string) ($row['company_name'] ?? 'The dealership');
            $addr = $row ? sdPrivateDealerAddress($row) : '';
            sdPrivateMail((string) $acc['email'], $who . ' accepted ' . sdRand((int) $o['amount']) . ' for your ' . ($l['model'] ?? $car),
                '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">' . $e($who) . ' accepted your counter-offer</h1>'
                . '<p style="font-size:26px;font-weight:700;color:#0f172a;margin:0 0 6px;">' . $e(sdRand((int) $o['amount'])) . '</p>'
                . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">They have your first name, mobile number and registration number, and will call you to book an inspection. Your car is off SalesDesk while they look at it. Nothing is final until you both sign.'
                . ($addr !== '' ? ' They’re at ' . $e($addr) . '.' : '') . '</p>'
                . sdPrivateMailButton(sdSiteUrl('/account/?tab=cars'), 'Go to My cars'),
                'You’re selling a car on SalesDesk and chose to get offers from dealerships.');
        }
        return [true, 'You accepted ' . sdRand((int) $o['amount']) . '. The seller’s details are in Accepted: call them to book an inspection.'];
    }
    sdPrivateTellDealer($o, 'Offer accepted: ' . $car,
        'The seller accepted your offer of ' . sdRand($o['amount']) . ' for the ' . $car . '. Call '
        . ($acc['first_name'] ?? 'them') . ' on ' . ($acc['phone'] ?? '') . ' to book an inspection. Registration number: '
        . ($o['listing_reg'] ?? '') . '. When it’s done, mark it bought or fell through in Private cars.', true, '?view=won');
    return [true, 'You accepted ' . sdRand($o['amount']) . ' from ' . ($row['company_name'] ?? 'the dealership')
        . '. They’ll call you to book an inspection. Your car is off SalesDesk while they look at it.'];
}

/** The seller declines an offer. Returns [ok, message]. */
function sdPrivateDeclineOffer(int $accountId, int $offerId): array
{
    $o = sdPrivateOfferForSeller($accountId, $offerId);
    if (!$o || $o['status'] !== 'open' || strtotime((string) $o['expires_at']) <= time()) {
        return [false, 'That offer has ended.'];
    }
    Database::getInstance()->prepare("UPDATE private_offers SET status = 'declined', answered_at = NOW() WHERE id = ? AND status = 'open'")
        ->execute([$offerId]);
    writeAuditLog('private_offer.declined', 'private_offer', $offerId, null, null, null);
    $l   = sdPrivateListing((int) $o['listing_id']);
    $car = $l ? sdPrivateCarTitle($l) : 'the car';
    sdPrivateTellDealer($o, 'Offer declined: ' . $car, 'The seller declined your offer of ' . sdRand($o['amount']) . ' for the ' . $car
        . '. While the car takes offers, you can make a new one.', false);
    return [true, 'Offer declined. The dealership is told.'];
}

/**
 * 0073: the seller counters an offer once: "I'd take R ___" (more than the offer, up to the asking price). The offer keeps
 * standing (at least another day), and the dealership accepts the counter or makes a new offer. Returns [ok, message].
 */
function sdPrivateCounterOffer(int $accountId, int $offerId, string $raw): array
{
    if (!sdPrivatePhase3Ready()) {
        return [false, 'Please accept or decline the offer.'];
    }
    $o = sdPrivateOfferForSeller($accountId, $offerId);
    if (!$o || $o['status'] !== 'open' || strtotime((string) $o['expires_at']) <= time()) {
        return [false, 'That offer has ended.'];
    }
    if ($o['listing_status'] !== 'live') {
        return [false, 'Your car isn’t live, so offers can’t be answered now.'];
    }
    if ((int) $o['counter_used'] === 1) {
        return [false, 'You’ve already countered this offer once. Accept or decline it.'];
    }
    $l      = sdPrivateListing((int) $o['listing_id']);
    $price  = $l ? (int) round((float) $l['price']) : 0;
    $amount = sdPrivateParseAmount($raw);
    $offer  = (int) round((float) $o['amount']);
    if ($amount <= $offer) {
        return [false, 'Your counter-offer has to be more than their ' . sdRand($offer) . '. To take that, accept the offer.'];
    }
    if ($price > 0 && $amount > $price) {
        return [false, 'Your counter-offer can be up to your asking price of ' . sdRand($price) . '.'];
    }
    Database::getInstance()->prepare("UPDATE private_offers SET counter_amount = ?, countered_at = NOW(), counter_used = 1,
                                             expires_at = GREATEST(expires_at, NOW() + INTERVAL 1 DAY)
                                      WHERE id = ? AND status = 'open' AND counter_used = 0")->execute([$amount, $offerId]);
    writeAuditLog('private_offer.countered', 'private_offer', $offerId, ['amount' => $offer], ['counter' => $amount], null);
    $car = $l ? sdPrivateCarTitle($l) : 'the car';
    sdPrivateTellDealer($o, 'Counter-offer: ' . sdRand($amount) . ' for the ' . $car,
        'The seller would take ' . sdRand($amount) . ' for the ' . $car . ' (you offered ' . sdRand($offer) . '). Accept it, or make a new offer while yours stands. The seller can’t counter again.',
        true, '?id=' . (int) $o['listing_id']);
    $row = sdPrivateOfferRow($offerId);
    return [true, 'You said you’d take ' . sdRand($amount) . '. ' . ($row['company_name'] ?? 'The dealership') . ' is told: they accept it or make a new offer.'];
}

/** 0073: the dealership accepts the seller's counter-offer. Returns [ok, message]. */
function sdPrivateAcceptCounter(int $dealerId, int $offerId, int $userId): array
{
    if (!sdPrivatePhase3Ready()) {
        return [false, 'Unknown action.'];
    }
    $st = Database::getInstance()->prepare("SELECT po.*, pl.status AS listing_status, pl.account_id, pl.reg_number AS listing_reg
                                            FROM private_offers po JOIN private_listings pl ON pl.id = po.listing_id
                                            WHERE po.id = ? AND po.dealer_id = ?");
    $st->execute([$offerId, $dealerId]);
    $o = $st->fetch();
    if (!$o || $o['status'] !== 'open' || empty($o['counter_amount']) || strtotime((string) $o['expires_at']) <= time()) {
        return [false, 'That counter-offer isn’t standing any more.'];
    }
    if ($o['listing_status'] !== 'live' || empty($o['account_id'])) {
        return [false, 'This car isn’t taking offers any more.'];
    }
    return sdPrivateAcceptCore($o, (int) $o['account_id'], (int) round((float) $o['counter_amount']), 'dealer', $userId);
}

/** The seller marked a reserved car sold: the accepted offer was bought. */
function sdPrivateAcceptedOfferBought(int $listingId, string $by): void
{
    if (!sdPrivateOffersReady()) {
        return;
    }
    $o = sdPrivateAcceptedOffer($listingId);
    if (!$o) {
        return;
    }
    Database::getInstance()->prepare("UPDATE private_offers SET status = 'bought', outcome_at = NOW() WHERE id = ?")->execute([(int) $o['id']]);
    writeAuditLog('private_offer.bought', 'private_offer', (int) $o['id'], null, ['by' => $by], null);
    if ($by === 'seller') {
        $l = sdPrivateListing($listingId);
        sdPrivateTellDealer($o, 'Sold to you: ' . ($l ? sdPrivateCarTitle($l) : 'private car'),
            'The seller marked the car sold to your dealership.', false, '?view=won');
    }
}

/**
 * The deal on a reserved car fell through ($by: 'seller' or 'dealer'): the car goes back on SalesDesk and the other side
 * is told. Returns [ok, message].
 */
function sdPrivateOfferFellThrough(int $listingId, string $by, ?int $actorId = null): array
{
    $l = sdPrivateListing($listingId);
    if (!$l || $l['listing_status'] !== 'reserved') {
        return [false, 'That car isn’t waiting on a dealership any more.'];
    }
    $o   = sdPrivateAcceptedOffer($listingId);
    $pdo = Database::getInstance();
    if ($o) {
        $pdo->prepare("UPDATE private_offers SET status = 'fell_through', outcome_at = NOW() WHERE id = ?")->execute([(int) $o['id']]);
    }
    $pdo->prepare("UPDATE private_listings SET status = 'live', still_confirmed_at = NOW(), still_due_at = NULL, still_token = NULL WHERE id = ?")
        ->execute([$listingId]);
    $pdo->prepare("UPDATE cars SET status = ? WHERE id = ?")->execute([sdPrivateCarStatusFor('live', (string) $l['audience']), (int) $l['car_id']]);
    writeAuditLog('private_offer.fell_through', 'private_offer', (int) ($o['id'] ?? 0), null, ['by' => $by, 'listing_id' => $listingId], $actorId);
    $car = sdPrivateCarTitle($l);
    if ($by === 'seller' && $o) {
        sdPrivateTellDealer($o, 'Deal fell through: ' . $car, 'The seller says the deal for the ' . $car . ' fell through. The car is back on SalesDesk.', false, '?view=won');
    } elseif ($by === 'dealer' && ($acc = sdPrivateSellerContact($l))) {
        $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        sdPrivateMail((string) $acc['email'], 'Your ' . $car . ' is back on SalesDesk',
            '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">The deal with ' . $e($o['company_name'] ?? 'the dealership') . ' fell through</h1>'
            . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">They marked it as fell through, so your ' . $e($car) . ' is back on SalesDesk.</p>'
            . sdPrivateMailButton(sdSiteUrl('/account/?tab=cars'), 'Go to My cars'),
            'You’re selling a car on SalesDesk.');
    }
    return [true, $by === 'dealer' ? 'Marked as fell through. The seller is told, and the car goes back on SalesDesk.'
                                   : 'Your car is back on SalesDesk. The dealership is told.'];
}

/** The dealership marks its accepted offer bought or fell through. Returns [ok, message]. */
function sdPrivateDealerOutcome(int $dealerId, int $offerId, string $what, int $userId): array
{
    $o = sdPrivateOfferRow($offerId);
    if (!$o || (int) $o['dealer_id'] !== $dealerId || $o['status'] !== 'accepted') {
        return [false, 'That offer isn’t waiting on you any more.'];
    }
    $lid = (int) $o['listing_id'];
    if ($what === 'fell') {
        return sdPrivateOfferFellThrough($lid, 'dealer', $userId);
    }
    if ($what !== 'bought') {
        return [false, 'Unknown action.'];
    }
    $l   = sdPrivateListing($lid);
    $pdo = Database::getInstance();
    $pdo->prepare("UPDATE private_offers SET status = 'bought', outcome_at = NOW() WHERE id = ?")->execute([$offerId]);
    if ($l && $l['listing_status'] === 'reserved') {
        $pdo->prepare("UPDATE cars SET status = 'sold', sold_at = NOW() WHERE id = ?")->execute([(int) $l['car_id']]);
        sdPrivateClose($lid, 'sold', 'dealer');   // 0085: sold to a dealership through SalesDesk
    }
    writeAuditLog('private_offer.bought', 'private_offer', $offerId, null, ['by' => 'dealer'], $userId);
    if ($l && ($acc = sdPrivateSellerContact($l))) {
        $e   = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $car = sdPrivateCarTitle($l);
        sdPrivateMail((string) $acc['email'], 'Your ' . $car . ' is sold',
            '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">Congratulations on the sale</h1>'
            . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">' . $e($o['company_name']) . ' marked your ' . $e($car)
            . ' as bought. It’s off SalesDesk, and you can list another car.</p>'
            . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0;">Hand over the car and its papers only once the money is in your account and has cleared.</p>',
            'You’re selling a car on SalesDesk.');
    }
    return [true, 'Marked as bought. The car comes off SalesDesk for good, and the seller is told.'];
}

/** The dealership's offers: 'sent' (all, last 90 days) or 'won' (accepted, and bought or fell through in the last 60 days). */
function sdPrivateDealerOffers(int $dealerId, string $view): array
{
    $where = $view === 'won'
        ? "po.status = 'accepted' OR (po.status IN ('bought', 'fell_through') AND po.outcome_at > NOW() - INTERVAL 60 DAY)"
        : "po.created_at > NOW() - INTERVAL 90 DAY";
    $st = Database::getInstance()->prepare("
        SELECT po.*, c.year, c.make, c.model, c.variant, c.mileage, c.price, c.image_urls, a.city AS town, a.province,
               pl.finance_status, pl.status AS listing_status
        FROM private_offers po
        JOIN private_listings pl ON pl.id = po.listing_id
        JOIN cars c ON c.id = po.car_id
        JOIN dealers d ON d.id = c.dealer_id
        LEFT JOIN addresses a ON a.id = d.address_id
        WHERE po.dealer_id = ? AND ($where)
        ORDER BY po.status = 'accepted' DESC, COALESCE(po.outcome_at, po.answered_at, po.updated_at) DESC LIMIT 200");
    $st->execute([$dealerId]);
    return $st->fetchAll();
}

/** Counts for the dealership's view switch. */
function sdPrivateDealerCounts(int $dealerId): array
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT
        (SELECT COUNT(*) FROM private_offers po WHERE po.dealer_id = ? AND po.created_at > NOW() - INTERVAL 90 DAY) AS sent,
        (SELECT COUNT(*) FROM private_offers po WHERE po.dealer_id = ? AND (po.status = 'accepted'
            OR (po.status IN ('bought', 'fell_through') AND po.outcome_at > NOW() - INTERVAL 60 DAY))) AS won");
    $st->execute([$dealerId, $dealerId]);
    $r = $st->fetch() ?: ['sent' => 0, 'won' => 0];
    return ['sent' => (int) $r['sent'], 'won' => (int) $r['won']];
}

/** The dealership's daily email of new private cars: on or off. Returns [ok, message]. */
function sdPrivateDealerEmailSet(int $dealerId, bool $on, int $userId): array
{
    Database::getInstance()->prepare("UPDATE dealers SET private_cars_email = ? WHERE id = ?")->execute([$on ? 1 : 0, $dealerId]);
    writeAuditLog('dealer.private_cars_email', 'dealer', $dealerId, null, ['on' => $on], $userId);
    return [true, $on ? 'You’ll get a daily email of new private cars in your province.' : 'The daily email of new private cars is off.'];
}

/** Is the dealership's daily email on? */
function sdPrivateDealerEmailOn(int $dealerId): bool
{
    $st = Database::getInstance()->prepare("SELECT private_cars_email FROM dealers WHERE id = ?");
    $st->execute([$dealerId]);
    return (int) $st->fetchColumn() === 1;
}

// ── Daily job and clean-up ───────────────────────────────────

/** cron/private-sellers-daily.php. Returns log lines. */
function sdPrivateDailyRun(): array
{
    if (!sdPrivateOffersReady()) {
        return ['Private sellers: database update 0072 not run yet; nothing to do.'];
    }
    $pdo   = Database::getInstance();
    $lines = [];

    // Offers that ran out.
    $n = $pdo->exec("UPDATE private_offers SET status = 'ended' WHERE status = 'open' AND expires_at <= NOW()");
    $lines[] = 'Offers ended (ran out): ' . (int) $n;

    // No answer in time: hide (a reserved car is already off SalesDesk: the question just lapses).
    $due = $pdo->query(sdPrivateListingSelect() . " WHERE pl.status IN ('live', 'reserved') AND pl.still_due_at IS NOT NULL
                                                    AND pl.still_due_at <= NOW() LIMIT 1000")->fetchAll();
    $hidden = 0;
    foreach ($due as $l) {
        if ($l['listing_status'] === 'live') {
            sdPrivateHide($l);
            $hidden++;
        } else {
            $pdo->prepare("UPDATE private_listings SET still_due_at = NULL, still_token = NULL WHERE id = ?")->execute([(int) $l['listing_id']]);
        }
    }
    $lines[] = 'Cars hidden (no answer): ' . $hidden;

    // Ask.
    $ask = $pdo->query(sdPrivateListingSelect() . " WHERE pl.status IN ('live', 'reserved') AND pl.still_due_at IS NULL
                         AND pl.account_id IS NOT NULL
                         AND COALESCE(pl.still_confirmed_at, pl.reviewed_at, pl.live_at) <= NOW() - INTERVAL " . SD_PRIVATE_STILL_EVERY_DAYS . " DAY
                         LIMIT 500")->fetchAll();
    foreach ($ask as $l) {
        sdPrivateStillAsk($l);
    }
    $lines[] = 'Sellers asked “still for sale?”: ' . count($ask);

    $lines = array_merge($lines, sdPrivateDealerDigest());
    if (sdPrivatePhase3Ready()) {   // 0073: conversations of cars off SalesDesk, idle ones, old reports
        require_once __DIR__ . '/private_messages.php';
        $lines = array_merge($lines, sdPrivateMessagesPrune());
    }
    return $lines;
}

/** Email each dealership's principal the private cars that started taking offers in its province. */
function sdPrivateDealerDigest(): array
{
    $pdo  = Database::getInstance();
    $cars = $pdo->query(sdPrivateListingSelect() . " WHERE " . sdPrivateOfferableSql() . " AND pl.dealers_told_at IS NULL
                         ORDER BY pl.id LIMIT 500")->fetchAll();
    if (!$cars) {
        return ['Dealerships emailed about new private cars: 0 (no new cars)'];
    }
    $byProv = [];
    foreach ($cars as $c) {
        if (!empty($c['province'])) {
            $byProv[(string) $c['province']][] = $c;
        }
    }
    $sent = 0;
    if ($byProv) {
        $in = implode(',', array_fill(0, count($byProv), '?'));
        $st = $pdo->prepare("SELECT d.id, d.company_name, u.email, a.province FROM dealers d
                             JOIN users u ON u.id = d.user_id AND u.status = 'active'
                             JOIN addresses a ON a.id = d.address_id
                             WHERE d.private_account_id IS NULL AND d.is_active = 1 AND d.private_cars_email = 1 AND a.province IN ($in)");
        $st->execute(array_keys($byProv));
        $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        foreach ($st->fetchAll() as $d) {
            $list = $byProv[(string) $d['province']] ?? [];
            if (!$list) {
                continue;
            }
            $rows = '';
            foreach (array_slice($list, 0, 10) as $c) {
                $rows .= '<li style="margin:0 0 8px;"><strong>' . $e(sdPrivateCarTitle($c) . ' ' . ($c['variant'] ?? '')) . '</strong><br>'
                       . $e(implode(' · ', array_filter([$c['mileage'] !== null ? number_format((int) $c['mileage'], 0, '.', ' ') . ' km' : '',
                                                          sdRand($c['price']), (string) $c['town']]))) . '</li>';
            }
            $more = count($list) > 10 ? '<p style="font-size:15px;color:#334155;margin:0 0 14px;">And ' . (count($list) - 10) . ' more.</p>' : '';
            $n    = count($list);
            $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">' . $n . ' new private car' . ($n === 1 ? '' : 's') . ' in ' . $e($d['province']) . '</h1>'
                  . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 12px;">Private sellers want offers from dealerships. Each car is checked by SalesDesk. Make an offer: if the seller accepts, you get their name, mobile and registration number to book an inspection. No fees.</p>'
                  . '<ul style="font-size:15px;color:#334155;line-height:1.5;margin:0 0 14px;padding-left:20px;">' . $rows . '</ul>' . $more
                  . sdPrivateMailButton(sdSiteUrl('/app/dealer/private-cars'), 'See them and make an offer')
                  . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0;">You can switch this daily email off on the Private cars page.</p>';
            if (sdPrivateMail((string) $d['email'], $n . ' new private car' . ($n === 1 ? '' : 's') . ' in ' . $d['province'], $body,
                    'You get this because ' . $d['company_name'] . ' is on SalesDesk.')) {
                $sent++;
            }
        }
    }
    $ids = array_map(static fn($c) => (int) $c['listing_id'], $cars);
    $pdo->prepare("UPDATE private_listings SET dealers_told_at = NOW() WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")")->execute($ids);
    return ['New private cars for dealerships: ' . count($cars) . '; dealerships emailed: ' . $sent];
}

/** Weekly clean-up (through sdPrivatePrune()): hidden too long → removed; sellers' details on old offers cleared. */
function sdPrivateOffersPrune(): array
{
    $pdo = Database::getInstance();
    $ids = $pdo->query("SELECT id, car_id FROM private_listings WHERE status = 'hidden'
                        AND hidden_at < NOW() - INTERVAL " . SD_PRIVATE_HIDDEN_DAYS . " DAY LIMIT 2000")->fetchAll();
    foreach ($ids as $l) {
        $pdo->prepare("UPDATE cars SET status = 'paused' WHERE id = ?")->execute([(int) $l['car_id']]);
        sdPrivateClose((int) $l['id'], 'removed');
        writeAuditLog('private_car.removed', 'private_listing', (int) $l['id'], null, ['by' => 'hidden_too_long'], null);
    }
    $n = $pdo->exec("UPDATE private_offers SET seller_name = NULL, seller_phone = NULL, reg_number = NULL, details_cleared_at = NOW()
                     WHERE details_cleared_at IS NULL AND (seller_phone IS NOT NULL OR reg_number IS NOT NULL OR seller_name IS NOT NULL)
                       AND ((outcome_at IS NOT NULL AND outcome_at < NOW() - INTERVAL " . SD_PRIVATE_OFFER_KEEP_DAYS . " DAY)
                            OR (status = 'accepted' AND answered_at < NOW() - INTERVAL 90 DAY))");
    return ['Private sellers: ' . count($ids) . ' car(s) hidden for ' . SD_PRIVATE_HIDDEN_DAYS . ' days removed, '
            . (int) $n . ' offer(s) with the seller’s details cleared.'];
}

// ── The Private cars page (dealer and exec) ─────────────────────

/** A verified sales exec's dealership id, or 0. */
function sdPrivateExecDealer(int $userId): int
{
    $st = Database::getInstance()->prepare("SELECT dealer_id FROM sales_executives WHERE user_id = ? AND verification_status = 'verified' LIMIT 1");
    $st->execute([$userId]);
    return (int) $st->fetchColumn();
}

/** What an offer shows the dealership: [label, pill tone]. */
function sdPrivateOfferState(array $o): array
{
    if ($o['status'] === 'open' && !empty($o['counter_amount']) && strtotime((string) $o['expires_at']) > time()) {
        return ['Counter-offer: ' . sdRand($o['counter_amount']), 'amber'];
    }
    return match ((string) $o['status']) {
        'open'         => strtotime((string) $o['expires_at']) > time() ? ['Waiting', 'amber'] : ['Ran out', 'grey'],
        'accepted'     => ['Accepted', 'green'],
        'declined'     => ['Declined', 'grey'],
        'bought'       => ['Bought', 'blue'],
        'fell_through' => ['Fell through', 'grey'],
        default        => ['Ended', 'grey'],
    };
}

/**
 * POST on the Private cars page: make or raise an offer, mark an accepted one bought or fell through, switch the daily
 * email. Sets the flash message and returns where to go next. $pd: dealer_id, user_id, self, can_write, can_email.
 */
function sdPrivateDealerHandlePost(array $pd): string
{
    $self = (string) $pd['self'];
    $do   = (string) ($_POST['do'] ?? '');
    $res  = [false, 'Unknown action.'];
    $back = $self;
    if (!sdPrivateOffersReady() || empty($pd['can_write'])) {
        $res = [false, 'You can look at these cars, but not make offers. Ask your dealer principal.'];
    } elseif ($do === 'offer') {
        $lid  = (int) ($_POST['listing_id'] ?? 0);
        $res  = sdPrivateMakeOffer((int) $pd['dealer_id'], (int) $pd['user_id'], $lid, (string) ($_POST['amount'] ?? ''),
                                   (int) ($_POST['days'] ?? 0), (string) ($_POST['note'] ?? ''));
        $back = $self . '?id=' . $lid;
        if (!$res[0]) {
            $_SESSION['pd_offer'] = ['id' => $lid, 'amount' => (string) ($_POST['amount'] ?? ''), 'note' => (string) ($_POST['note'] ?? ''), 'error' => $res[1]];
        }
    } elseif ($do === 'counter_accept') {
        $oid  = (int) ($_POST['offer_id'] ?? 0);
        $res  = sdPrivateAcceptCounter((int) $pd['dealer_id'], $oid, (int) $pd['user_id']);
        $back = $res[0] ? $self . '?view=won&offer=' . $oid : $self . '?id=' . (int) ($_POST['listing_id'] ?? 0);
    } elseif ($do === 'outcome') {
        $oid  = (int) ($_POST['offer_id'] ?? 0);
        $res  = sdPrivateDealerOutcome((int) $pd['dealer_id'], $oid, (string) ($_POST['what'] ?? ''), (int) $pd['user_id']);
        $back = $self . '?view=won&offer=' . $oid;
    } elseif ($do === 'email' && !empty($pd['can_email'])) {
        $res  = sdPrivateDealerEmailSet((int) $pd['dealer_id'], ($_POST['on'] ?? '') === '1', (int) $pd['user_id']);
    }
    $_SESSION[$res[0] ? 'flash_ok' : 'flash_error'] = $res[1];
    return $back;
}

/** Cars taking offers in a province (the "Near you" count), with the dealership's own trade-ins (0073). */
function sdPrivateDealerCarCount(?string $province, int $dealerId = 0): int
{
    $sql  = "SELECT COUNT(*) FROM private_listings pl JOIN cars c ON c.id = pl.car_id JOIN dealers d ON d.id = c.dealer_id
             LEFT JOIN addresses a ON a.id = d.address_id WHERE " . sdPrivateOfferableSql('pl', $dealerId ?: null);
    $args = [];
    if ($province) {
        $sql   .= $dealerId && sdPrivatePhase3Ready() ? " AND (a.province = ? OR pl.trade_in_dealer_id = " . (int) $dealerId . ")" : " AND a.province = ?";
        $args[] = $province;
    }
    $st = Database::getInstance()->prepare($sql);
    $st->execute($args);
    return (int) $st->fetchColumn();
}
