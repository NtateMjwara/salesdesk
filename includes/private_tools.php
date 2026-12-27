<?php
/**
 * SalesDesk — private sellers, phase 3 (0073, Sfiso 27 Dec 2026, docs/decisions/private-sellers.md):
 * lowering the price, the sold checklist and trade-ins. (Messages and reports: includes/private_messages.php;
 * counter-offers: includes/private_offers.php.)
 *
 * Lower the price. On a live car, the seller types a lower price: it changes straight away, with no new check (a higher
 * price, or any other change, still goes through Edit and is checked again). Buyers see "was R ..." for 30 days. When
 * buyers can see the car, buyers who saved it (signed-in accounts) and buyers whose car alerts match it at the new price
 * are emailed, at most once a week per car.
 *
 * Sold checklist. On a sold car, five things to do before the handover; the seller ticks them off. A guide, not legal
 * advice. No agreement of sale (Sfiso: "we are not getting involved that far").
 *
 * Trade-in. After a buyer enquires on a dealership's car, "Got a car to trade in?" takes them to List your car with
 * that enquiry: the car is for dealership offers only, and the dealership they enquired with sees it alone for
 * SD_PRIVATE_FIRST_LOOK_HOURS from SalesDesk's check (Sfiso: "48Hr before other dealerships see it"); then every
 * dealership can make offers. It counts towards the seller's 2 cars like any other.
 */

require_once __DIR__ . '/private_offers.php';

const SD_PRIVATE_FIRST_LOOK_HOURS = 48;
const SD_PRIVATE_TRADE_DAYS       = 30;   // an enquiry can lead to a trade-in for this long
const SD_PRIVATE_WAS_DAYS         = 30;   // buyers see "was R ..." this long after a price drop
const SD_PRIVATE_PRICE_TELL_DAYS  = 7;    // buyers are emailed about a car's price drop at most this often
const SD_PRIVATE_PRICE_TELL_MAX   = 100;  // emails per drop (saved + alerts)
const SD_PRIVATE_CHECKLIST = [
    1  => ['Change of ownership.', 'Fill in the change of ownership form (NCO) with the buyer, and take it to the licensing office within 21 days.'],
    2  => ['Still paying it off?', 'Get the bank’s settlement letter, and have the buyer pay the bank first.'],
    4  => ['The money.', 'Wait until the payment has cleared in your account, not just a proof of payment.'],
    8  => ['Keys and papers.', 'Hand over the registration papers, the service book and every key.'],
    16 => ['Your insurance.', 'Cancel it only once the car is no longer yours.'],
];

// ── Lower the price ──────────────────────────────────────────

/** "was R 139 900": the price before a drop in the last 30 days, or null. */
function sdPrivateWasPrice(array $l, float $price): ?float
{
    if (empty($l['price_before']) || empty($l['price_lowered_at'])) {
        return null;
    }
    if (strtotime((string) $l['price_lowered_at']) < strtotime('-' . SD_PRIVATE_WAS_DAYS . ' days')) {
        return null;
    }
    return (float) $l['price_before'] > $price ? (float) $l['price_before'] : null;
}

/** The "was" price for a car page (by car id), or null. */
function sdPrivateWasPriceForCar(int $carId, float $price): ?float
{
    if (!sdPrivatePhase3Ready()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT price_before, price_lowered_at FROM private_listings WHERE car_id = ?");
    $st->execute([$carId]);
    $l = $st->fetch();
    return $l ? sdPrivateWasPrice($l, $price) : null;
}

/** Signed-in buyers who saved the car (not the seller): [account id => email]. */
function sdPrivatePriceSavers(array $l): array
{
    $st = Database::getInstance()->prepare("SELECT ba.id, ba.email FROM buyer_saved_cars s JOIN buyer_accounts ba ON ba.id = s.account_id
                                            WHERE s.car_id = ? AND ba.id <> ? LIMIT " . SD_PRIVATE_PRICE_TELL_MAX);
    $st->execute([(int) $l['car_id'], (int) $l['account_id']]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[(int) $r['id']] = (string) $r['email'];
    }
    return $out;
}

/** Confirmed car alerts (car_requests) the car matches at $price. */
function sdPrivatePriceAlerts(array $l, float $price): array
{
    require_once __DIR__ . '/car_requests.php';
    if (!sdCarRequestsReady()) {
        return [];
    }
    // The same rules as the daily alerts (sdCarRequestMatches()), the other way round: which alerts this car matches.
    $st = Database::getInstance()->prepare("
        SELECT r.* FROM car_requests r
        WHERE r.status = 'active' AND r.email IS NOT NULL AND r.email <> '' AND (r.expires_at IS NULL OR r.expires_at > NOW())
          AND (r.body_type IS NULL OR r.body_type = '' OR r.body_type = ?)
          AND (r.condition_type IS NULL OR r.condition_type = '' OR r.condition_type = ?)
          AND (r.price_min IS NULL OR r.price_min = 0 OR r.price_min <= ?) AND (r.price_max IS NULL OR r.price_max = 0 OR r.price_max >= ?)
          AND (r.province IS NULL OR r.province = '' OR r.province = ?)
        ORDER BY r.id LIMIT 2000");
    $st->execute([(string) ($l['body_type'] ?? ''), (string) ($l['condition_type'] ?? 'used'), (int) $price, (int) $price, (string) ($l['province'] ?? '')]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        if (!empty($r['make'])) {
            $vars = array_map('mb_strtolower', sdVocabMakeVariants((string) $r['make']));
            if (!in_array(mb_strtolower((string) $l['make']), $vars, true)) {
                continue;
            }
            if (!empty($r['model'])) {
                $m = mb_strtolower((string) $r['model']);
                $c = mb_strtolower((string) $l['model']);
                if ($c !== $m && !str_starts_with($c, $m . ' ')) {
                    continue;
                }
            }
        }
        $out[] = $r;
        if (count($out) >= SD_PRIVATE_PRICE_TELL_MAX) {
            break;
        }
    }
    return $out;
}

/** The middle price of similar cars on SalesDesk (for the Lower the price form): ['median' => float|null, 'count' => int]. */
function sdPrivateSimilarMedian(array $l): array
{
    require_once __DIR__ . '/price_context.php';
    $ctx = sdPriceContext(['id' => (int) $l['car_id'], 'make' => $l['make'], 'model' => $l['model'], 'year' => $l['year'],
                           'price' => $l['price'], 'mileage' => $l['mileage'], 'condition_type' => 'used']);
    return ['median' => $ctx ? (float) $ctx['median'] : null, 'count' => $ctx ? (int) $ctx['count'] : 0];
}

/** Who a price drop would reach now: ['saved' => n, 'alerts' => n]. Nobody for a car buyers don't see. */
function sdPrivatePriceReach(array $l): array
{
    if (!sdPrivatePhase3Ready() || ($l['audience'] ?? 'buyers') === 'offers') {
        return ['saved' => 0, 'alerts' => 0];
    }
    return ['saved' => count(sdPrivatePriceSavers($l)), 'alerts' => count(sdPrivatePriceAlerts($l, (float) $l['price'] - 1))];
}

/** The seller lowers the price of a live car. Returns [ok, message]. */
function sdPrivateLowerPrice(int $accountId, int $listingId, string $raw): array
{
    if (!sdPrivatePhase3Ready()) {
        return [false, 'Please change the price with Edit.'];
    }
    $l = sdPrivateListingForSeller($accountId, $listingId);
    if (!$l || $l['listing_status'] !== 'live') {
        return [false, 'Only a live car’s price can be lowered here. Use Edit.'];
    }
    $old = (int) round((float) $l['price']);
    $new = sdPrivateParseAmount($raw);
    if ($new < 1000) {
        return [false, 'Please type the new price in rand, e.g. 129 900.'];
    }
    if ($new >= $old) {
        return [false, 'That isn’t lower than ' . sdRand($old) . '. To raise the price, use Edit: the car is checked again.'];
    }
    if ($new < (int) floor($old / 2)) {
        return [false, 'That’s less than half of ' . sdRand($old) . '. Please check the price, or use Edit.'];
    }
    $pdo = Database::getInstance();
    $pdo->prepare("UPDATE cars SET price = ? WHERE id = ?")->execute([$new, (int) $l['car_id']]);
    $keepBefore = !empty($l['price_before']) && !empty($l['price_lowered_at'])
        && strtotime((string) $l['price_lowered_at']) > strtotime('-' . SD_PRIVATE_WAS_DAYS . ' days');
    $pdo->prepare("UPDATE private_listings SET price_before = ?, price_lowered_at = NOW() WHERE id = ?")
        ->execute([$keepBefore ? $l['price_before'] : $old, $listingId]);
    writeAuditLog('private_car.price_lowered', 'private_listing', $listingId, ['price' => $old], ['price' => $new], null);

    $told = 0;
    $tellable = ($l['audience'] ?? 'buyers') !== 'offers'
        && (empty($l['price_notified_at']) || strtotime((string) $l['price_notified_at']) < strtotime('-' . SD_PRIVATE_PRICE_TELL_DAYS . ' days'));
    if ($tellable) {
        $l['price'] = $new;
        $told = sdPrivatePriceTell($l, $keepBefore ? (float) $l['price_before'] : (float) $old, (float) $new);
        $pdo->prepare("UPDATE private_listings SET price_notified_at = NOW() WHERE id = ?")->execute([$listingId]);
    }
    return [true, 'Price lowered to ' . sdRand($new) . '.'
        . ($told > 0 ? ' We’re emailing ' . $told . ' buyer' . ($told === 1 ? '' : 's') . ' who saved it or whose alerts match.'
                     : (($l['audience'] ?? 'buyers') === 'offers' ? ' Dealerships see the new price.' : ''))];
}

/** Email the buyers who saved the car and those whose alerts match. Returns how many were emailed. */
function sdPrivatePriceTell(array $l, float $was, float $now): int
{
    $e      = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $car    = trim($l['year'] . ' ' . $l['make'] . ' ' . $l['model'] . ' ' . ($l['variant'] ?? ''));
    $url    = sdSiteUrl('/cars-for-sale/car/' . rawurlencode((string) $l['car_slug']) . '/');
    $head   = static fn(string $lead) => '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">Price lowered: ' . $e($car) . '</h1>'
        . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 8px;">' . $lead . '</p>'
        . '<p style="font-size:26px;font-weight:700;color:#0f172a;margin:0 0 2px;">' . $e(sdRand($now)) . '</p>'
        . '<p style="font-size:14px;color:#64748b;margin:0 0 16px;">was ' . $e(sdRand($was)) . ' · private seller' . (!empty($l['town']) ? ' in ' . $e($l['town']) : '') . '</p>'
        . sdPrivateMailButton($url, 'See the car');
    $sent = [];
    foreach (sdPrivatePriceSavers($l) as $email) {
        $k = mb_strtolower($email);
        if (isset($sent[$k])) {
            continue;
        }
        if (sdBuyerMail($email, 'Price lowered: ' . $car, $head('A car you saved on SalesDesk is cheaper now.'),
                'You saved this car in My SalesDesk. Remove it from your saved cars to stop hearing about it.', null)) {
            $sent[$k] = true;
        }
    }
    $mark = Database::getInstance()->prepare("INSERT IGNORE INTO car_request_matches (request_id, car_id, sent_at) VALUES (?, ?, NOW())");
    foreach (sdPrivatePriceAlerts($l, $now) as $r) {
        $k = mb_strtolower((string) $r['email']);
        if (isset($sent[$k]) || count($sent) >= SD_PRIVATE_PRICE_TELL_MAX) {
            continue;
        }
        $manage = sdSiteUrl('/car-requests/?t=' . $r['token']);
        $oneClk = sdSiteUrl('/api/email/car-request-unsubscribe.php?t=' . $r['token']);
        $body   = $head('It matches your car alert: ' . $e(sdCarRequestLabel($r)) . '.')
                . '<p style="font-size:12px;color:#94a3b8;line-height:1.6;margin:0;"><a href="' . $e($manage) . '" style="color:#64748b;">Change or stop this alert</a></p>';
        if (sdBuyerMail((string) $r['email'], 'Price lowered: ' . $car, $body,
                'You asked SalesDesk to email you about cars like this. <a href="' . $e($manage) . '" style="color:#94a3b8;">Stop these emails</a>.', $oneClk)) {
            $sent[$k] = true;
            $mark->execute([(int) $r['id'], (int) $l['car_id']]);
        }
    }
    return count($sent);
}

// ── Sold checklist ───────────────────────────────────────────

/** Save the ticks on a sold car. $ticked: the bits ticked. Returns [ok, message]. */
function sdPrivateChecklistSave(int $accountId, int $listingId, array $ticked): array
{
    if (!sdPrivatePhase3Ready()) {
        return [false, 'Please try again soon.'];
    }
    $l = sdPrivateListingForSeller($accountId, $listingId);
    if (!$l || $l['listing_status'] !== 'sold') {
        return [false, 'That car isn’t marked sold.'];
    }
    $mask = 0;
    foreach ($ticked as $b) {
        $b = (int) $b;
        if (isset(SD_PRIVATE_CHECKLIST[$b])) {
            $mask |= $b;
        }
    }
    Database::getInstance()->prepare("UPDATE private_listings SET checklist = ? WHERE id = ?")->execute([$mask, $listingId]);
    $done = 0;
    foreach (array_keys(SD_PRIVATE_CHECKLIST) as $b) {
        $done += ($mask & $b) ? 1 : 0;
    }
    return [true, $done === count(SD_PRIVATE_CHECKLIST) ? 'All done. Enjoy the sale.' : 'Saved: ' . $done . ' of ' . count(SD_PRIVATE_CHECKLIST) . ' done.'];
}

// ── Trade-ins ────────────────────────────────────────────────

/** Remember in this browser that it just enquired (the trade-in link works for this browser and the buyer's account). */
function sdPrivateTradeRemember(int $leadId): void
{
    if (session_status() !== PHP_SESSION_ACTIVE || $leadId <= 0) {
        return;
    }
    $list = (array) ($_SESSION['sd_trade_leads'] ?? []);
    $list[$leadId] = time();
    arsort($list);
    $_SESSION['sd_trade_leads'] = array_slice($list, 0, 10, true);
}

/** The trade-in link after an enquiry on a dealership's car (null when trade-ins aren't open). */
function sdPrivateTradeLink(int $leadId): ?string
{
    return sdPrivatePhase3Ready() && $leadId > 0 ? '/account/sell/?trade=' . $leadId : null;
}

/**
 * The enquiry a trade-in comes from, if this buyer may use it: it was made in this browser or with this account (or its
 * email), in the last 30 days, on a real dealership's car. Returns the lead with dealer_name and car title, or null.
 */
function sdPrivateTradeLead(int $leadId, ?array $account): ?array
{
    if (!sdPrivatePhase3Ready() || $leadId <= 0) {
        return null;
    }
    $st = Database::getInstance()->prepare("
        SELECT l.id, l.dealer_id, l.buyer_email, l.buyer_account_id, l.assigned_user_id, l.created_at, l.buyer_name,
               c.year, c.make, c.model, c.source_platform, d.company_name AS dealer_name, d.private_account_id, d.is_active
        FROM leads l JOIN cars c ON c.id = l.car_id JOIN dealers d ON d.id = l.dealer_id
        WHERE l.id = ? AND l.created_at > NOW() - INTERVAL " . SD_PRIVATE_TRADE_DAYS . " DAY");
    $st->execute([$leadId]);
    $lead = $st->fetch();
    if (!$lead || $lead['private_account_id'] !== null || (int) $lead['is_active'] !== 1 || $lead['source_platform'] === 'private') {
        return null;
    }
    $mine = isset($_SESSION['sd_trade_leads'][$leadId])
        || ($account && (int) $lead['buyer_account_id'] === (int) $account['id'])
        || ($account && (string) $lead['buyer_email'] !== '' && sdBuyerEmailKey((string) $lead['buyer_email']) === sdBuyerEmailKey((string) $account['email']));
    if (!$mine) {
        return null;
    }
    $lead['car'] = trim($lead['year'] . ' ' . $lead['make'] . ' ' . $lead['model']);
    return $lead;
}

/** Enquiries the signed-in buyer can still turn into a trade-in (My SalesDesk → Enquiries): [lead id => true]. */
function sdPrivateTradeableLeads(array $account): array
{
    if (!sdPrivatePhase3Ready()) {
        return [];
    }
    $st = Database::getInstance()->prepare("
        SELECT l.id FROM leads l JOIN cars c ON c.id = l.car_id JOIN dealers d ON d.id = l.dealer_id
        WHERE l.buyer_account_id = ? AND l.created_at > NOW() - INTERVAL " . SD_PRIVATE_TRADE_DAYS . " DAY
          AND d.private_account_id IS NULL AND d.is_active = 1 AND c.source_platform <> 'private'
          AND NOT EXISTS (SELECT 1 FROM private_listings pl WHERE pl.trade_in_lead_id = l.id)");
    $st->execute([(int) $account['id']]);
    return array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
}

/** Mark a new listing as a trade-in from this enquiry. */
function sdPrivateTradeAttach(int $listingId, array $lead): void
{
    Database::getInstance()->prepare("UPDATE private_listings SET trade_in_dealer_id = ?, trade_in_lead_id = ?, audience = 'offers' WHERE id = ?")
        ->execute([(int) $lead['dealer_id'], (int) $lead['id'], $listingId]);
    writeAuditLog('private_car.trade_in', 'private_listing', $listingId, null, ['lead_id' => (int) $lead['id'], 'dealer_id' => (int) $lead['dealer_id']], null);
}

/**
 * At SalesDesk's check (sdPrivateApprove): a trade-in's first look starts, and the dealership is told (the principal by
 * email and in the portal, and the person working the enquiry in the portal).
 */
function sdPrivateTradeStart(int $listingId): void
{
    if (!sdPrivatePhase3Ready()) {
        return;
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT trade_in_dealer_id, trade_in_lead_id, first_look_until FROM private_listings WHERE id = ?");
    $st->execute([$listingId]);
    $t = $st->fetch();
    if (!$t || empty($t['trade_in_dealer_id']) || !empty($t['first_look_until'])) {
        return;
    }
    $pdo->prepare("UPDATE private_listings SET first_look_until = NOW() + INTERVAL " . SD_PRIVATE_FIRST_LOOK_HOURS . " HOUR WHERE id = ?")
        ->execute([$listingId]);
    $l = sdPrivateListing($listingId);
    $d = $pdo->prepare("SELECT d.company_name, d.user_id, u.email FROM dealers d LEFT JOIN users u ON u.id = d.user_id AND u.status = 'active' WHERE d.id = ?");
    $d->execute([(int) $t['trade_in_dealer_id']]);
    $dealer = $d->fetch();
    if (!$l || !$dealer) {
        return;
    }
    $lead = null;
    if (!empty($t['trade_in_lead_id'])) {
        $q = $pdo->prepare("SELECT l.id, l.buyer_name, l.assigned_user_id, c.year, c.make, c.model FROM leads l JOIN cars c ON c.id = l.car_id WHERE l.id = ?");
        $q->execute([(int) $t['trade_in_lead_id']]);
        $lead = $q->fetch() ?: null;
    }
    require_once __DIR__ . '/principal_controls.php';
    $car   = sdPrivateCarTitle($l);
    $buyer = $lead ? trim((string) $lead['buyer_name']) : '';
    $about = $lead ? trim($lead['year'] . ' ' . $lead['make'] . ' ' . $lead['model']) : '';
    $title = 'Trade-in for you first: ' . $car;
    $body  = ($buyer !== '' ? $buyer : 'A buyer') . ($about !== '' ? ', who enquired about the ' . $about . ',' : '')
           . ' wants offers on their ' . $car . '. Only your dealership sees it for ' . SD_PRIVATE_FIRST_LOOK_HOURS
           . ' hours; then other dealerships can make offers too.';
    $q = '?id=' . $listingId;
    if (!empty($dealer['user_id'])) {
        sdNotify((int) $dealer['user_id'], 'private_trade_in', $title, $body, ['link' => '/app/dealer/private-cars' . $q]);
    }
    if ($lead && !empty($lead['assigned_user_id']) && (int) $lead['assigned_user_id'] !== (int) $dealer['user_id']) {
        sdNotify((int) $lead['assigned_user_id'], 'private_trade_in', $title, $body, ['link' => sdPrivateDealerPage((int) $lead['assigned_user_id'], $q)]);
    }
    if (!empty($dealer['email'])) {
        $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        sdPrivateMail((string) $dealer['email'], $title,
            '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">' . $e($title) . '</h1>'
            . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 6px;">' . $e(implode(' · ', array_filter([
                $l['mileage'] !== null ? number_format((int) $l['mileage'], 0, '.', ' ') . ' km' : '', 'they’d like ' . sdRand($l['price']), (string) $l['town']]))) . '</p>'
            . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">' . $e($body) . ' Checked by SalesDesk. No fees.</p>'
            . sdPrivateMailButton(sdSiteUrl('/app/dealer/private-cars' . $q), 'See it and make an offer'),
            'You get this because a buyer who enquired with ' . $dealer['company_name'] . ' wants to trade in their car.');
    }
}

/** For the dealership's own trade-in: the enquiry it came from (the buyer's first name and the car), or null. */
function sdPrivateTradeLeadInfo(int $leadId, int $dealerId): ?array
{
    if ($leadId <= 0) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT l.id, l.buyer_name, c.year, c.make, c.model, c.variant
                                            FROM leads l JOIN cars c ON c.id = l.car_id WHERE l.id = ? AND l.dealer_id = ?");
    $st->execute([$leadId, $dealerId]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $r['first'] = trim((string) strtok(trim((string) $r['buyer_name']), ' ')) ?: 'The buyer';
    $r['car']   = trim($r['year'] . ' ' . $r['make'] . ' ' . $r['model'] . ' ' . ($r['variant'] ?? ''));
    return $r;
}

/** A trade-in's first look for the dealership viewing it: hours left, or 0 when it's over or not theirs. */
function sdPrivateFirstLookHours(array $l, int $dealerId): int
{
    if (empty($l['first_look_until']) || (int) ($l['trade_in_dealer_id'] ?? 0) !== $dealerId) {
        return 0;
    }
    $left = strtotime((string) $l['first_look_until']) - time();
    return $left > 0 ? (int) ceil($left / 3600) : 0;
}
