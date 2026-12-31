<?php
/**
 * SalesDesk — private sellers, phase 1 (0071, Sfiso 23 Dec 2026, docs/decisions/private-sellers.md).
 *
 * A private seller is a buyer account (0070) that also sells. Their email address is confirmed by the code they sign
 * in with; before their first car they give a mobile number (no SMS check), which buyers never see.
 * They can have SD_PRIVATE_MAX_CARS cars at a time (being checked, live or turned down). No fee.
 *
 * Every car is checked by SalesDesk (Admin → Private cars) before buyers see it. Editing a car sends it back for
 * checking. The registration number is required, never shown to buyers, and finds the same car listed twice.
 *
 * Where a private car lives: an ordinary `cars` row (source_platform 'private', commission 0, status 'paused' until
 * approved), so search, saved cars, compare, alerts and the sitemap work unchanged. Its dealer_id is a hidden dealers
 * row made for that one listing (company_name 'Private seller', the seller's town as its address,
 * dealers.private_account_id set). sdNotPrivateDealerSql() / sdNotPrivateCarSql() keep those rows out of the
 * dealership directory, dealership search, admin's dealership lists, brokers' Marketplace and the weekly stock email.
 *
 * Buyers enquire on the car (api/private/enquire.php): the enquiry goes to the seller in My SalesDesk and by email,
 * never as a lead. No commission, no broker, no client lock, no WhatsApp; the seller's number is never shown. When
 * the car is sold or removed, the buyers' details on its enquiries are cleared (POPIA).
 *
 * Phase 2 (0072, Sfiso 25 Dec 2026): the still-for-sale question every SD_PRIVATE_STILL_EVERY_DAYS (no answer in
 * SD_PRIVATE_STILL_ANSWER_DAYS: the car is 'hidden'), the seller's figures, and offers from dealerships
 * (includes/private_offers.php). The seller chooses the audience: buyers only, buyers and dealerships, or dealerships
 * only (the car is then never shown to buyers: cars.status stays 'paused'). An accepted offer makes the car 'reserved'.
 */

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/buyer_accounts.php';
require_once __DIR__ . '/buyer_mail.php';

const SD_PRIVATE_MAX_CARS       = 2;    // cars a seller can have at a time (being checked, live or turned down)
const SD_PRIVATE_PHOTOS_MIN     = 4;    // front, back, inside, dashboard
const SD_PRIVATE_PHOTOS_MAX     = 12;
const SD_PRIVATE_ENQ_PER_HOUR   = 10;   // enquiries from one IP address an hour
const SD_PRIVATE_DECLINE_MAX    = 500;
// Statuses that count towards the limit and stay in My cars (0072 adds hidden and reserved).
const SD_PRIVATE_OPEN           = ['pending', 'live', 'declined', 'hidden', 'reserved'];
const SD_PRIVATE_OPEN_SQL       = "'pending','live','declined','hidden','reserved'";
// Who sees the car (0072): buyers only, buyers and dealerships, or dealerships only.
const SD_PRIVATE_AUDIENCES      = ['buyers' => 'Buyers only', 'both' => 'Buyers and dealership offers', 'offers' => 'Dealership offers only'];

/** True once 0071 has run (and 0070, which it builds on). */
function sdPrivateReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdBuyerAccountsReady()
                && sdSchemaHasTables('private_listings', 'private_enquiries')
                && sdSchemaHas('dealers', 'private_account_id') && sdSchemaHas('buyer_accounts', 'seller_since');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** True once 0072 has run: the still-for-sale check, audiences and dealership offers. */
function sdPrivateOffersReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdPrivateReady() && sdSchemaHasTables('private_offers', 'private_dealer_views')
                && sdSchemaHas('private_listings', 'audience', 'still_due_at', 'dealers_told_at')
                && sdSchemaHas('dealers', 'private_cars_email');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** True once 0073 has run: messages, reports, counter-offers, lowering the price, the sold checklist, trade-ins. */
function sdPrivatePhase3Ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdPrivateOffersReady() && sdSchemaHasTables('private_threads', 'private_messages', 'private_reports')
                && sdSchemaHas('private_listings', 'price_before', 'checklist', 'trade_in_dealer_id', 'first_look_until')
                && sdSchemaHas('private_offers', 'counter_amount', 'counter_used');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * 0085 (phase 4): viewings, Did it sell on SalesDesk?, photo fingerprints and warning signs. Before the migration
 * the Sell your car page and its estimate still work; the rest stays as phase 3.
 */
function sdPrivatePhase4Ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdPrivatePhase3Ready() && sdSchemaHasTables('private_viewings', 'photo_prints')
                && sdSchemaHas('private_listings', 'sold_via') && sdSchemaHas('buyer_accounts', 'dealer_suggested_at');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** 0085: "Did it sell on SalesDesk?" answers when a seller takes a car off (private_listings.sold_via). For SalesDesk only. */
const SD_PRIVATE_SOLD_VIA = [
    'buyer'     => ['Yes, to a buyer I met on SalesDesk', 'Someone who messaged or enquired'],
    'dealer'    => ['Yes, to a dealership through SalesDesk', 'From an offer on SalesDesk'],
    'elsewhere' => ['I sold it somewhere else', 'Another site, a friend, a dealership directly'],
    'keep'      => ['I’m not selling it any more', 'You can list it again any time'],
];

/** The cars row's status for a listing: buyers see it only when it's live and not for dealerships only. */
function sdPrivateCarStatusFor(string $listingStatus, string $audience): string
{
    return $listingStatus === 'live' && $audience !== 'offers' ? 'active' : 'paused';
}

/** SQL: this dealers row is a real dealership, not a private seller's hidden row. */
function sdNotPrivateDealerSql(string $d = 'd'): string
{
    return sdPrivateReady() ? "{$d}.private_account_id IS NULL" : '1=1';
}

/** SQL: this car is dealership stock, not a private seller's car. */
function sdNotPrivateCarSql(string $c = 'c'): string
{
    return sdPrivateReady() ? "{$c}.source_platform <> 'private'" : '1=1';
}

/** Is this car row a private seller's car? */
function sdIsPrivateCar(array $car): bool
{
    return ($car['source_platform'] ?? '') === 'private';
}

/** Registration number as compared: letters and digits only, upper case. */
function sdPrivateRegKey(string $reg): string
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $reg));
}

// ── The seller's mobile number ───────────────────────────────
// No SMS (Sfiso, 23 Dec 2026: "We are not going to use SMS as yet, use emails"). The seller's email address is
// confirmed by the code they sign in with; the mobile number is asked for once, kept for SalesDesk to call the seller
// about a car, and never shown to buyers.

/** A South African mobile number as people write it (082 555 1234), or null when it isn't one. */
function sdPrivatePhoneNumber(string $phone): ?string
{
    $d = preg_replace('/\D/', '', $phone);
    if (str_starts_with($d, '27') && strlen($d) === 11) {
        $d = substr($d, 2);
    } elseif (str_starts_with($d, '0') && strlen($d) === 10) {
        $d = substr($d, 1);
    }
    // SA mobiles start 6, 7 or 8 after the leading 0.
    return preg_match('/^[678]\d{8}$/', $d) ? '0' . substr($d, 0, 2) . ' ' . substr($d, 2, 3) . ' ' . substr($d, 5) : null;
}

/** Does this account still need to give a mobile number before listing? */
function sdPrivatePhoneNeeded(array $account): bool
{
    return empty($account['phone']) || sdPrivatePhoneNumber((string) $account['phone']) === null;
}

/** Save the seller's mobile number (once, before the first car). Returns [ok, message]. */
function sdPrivatePhoneSave(array $account, string $phone): array
{
    $num = sdPrivatePhoneNumber($phone);
    if ($num === null) {
        return [false, 'Please enter a South African mobile number, e.g. 082 555 1234.'];
    }
    $id = (int) $account['id'];
    Database::getInstance()->prepare("UPDATE buyer_accounts SET phone = ?, seller_since = COALESCE(seller_since, NOW()) WHERE id = ?")
        ->execute([$num, $id]);
    writeAuditLog('seller.phone_saved', 'buyer_account', $id, null, null, null);
    sdBuyerCurrent(true);
    return [true, 'Your mobile number is saved.'];
}

// ── The seller's cars ────────────────────────────────────────

/** The SELECT for a listing with its car. */
function sdPrivateListingSelect(): string
{
    return "SELECT pl.*, pl.id AS listing_id, pl.status AS listing_status,
                   c.id AS car_id, c.slug AS car_slug, c.make, c.model, c.variant, c.year, c.price, c.mileage, c.transmission,
                   c.fuel_type, c.body_type, c.condition_type, c.colour, c.service_history, c.description, c.image_urls, c.status AS car_status,
                   c.dealer_id, a.city AS town, a.province,
                   (SELECT COUNT(*) FROM private_enquiries pe WHERE pe.listing_id = pl.id) AS enquiry_count
            FROM private_listings pl
            JOIN cars c         ON c.id = pl.car_id
            JOIN dealers d      ON d.id = c.dealer_id
            LEFT JOIN addresses a ON a.id = d.address_id";
}

/** The seller's cars on My cars: open ones, and sold ones from the last 30 days. */
function sdPrivateListings(int $accountId): array
{
    $st = Database::getInstance()->prepare(sdPrivateListingSelect() . "
        WHERE pl.account_id = ?
          AND (pl.status IN (" . SD_PRIVATE_OPEN_SQL . ") OR (pl.status = 'sold' AND pl.closed_at > NOW() - INTERVAL 30 DAY))
        ORDER BY FIELD(pl.status, 'declined', 'hidden', 'reserved', 'live', 'pending', 'sold'), pl.created_at DESC");
    $st->execute([$accountId]);
    return $st->fetchAll();
}

/** Cars that count towards the limit: being checked, live or turned down. */
function sdPrivateOpenCount(int $accountId): int
{
    $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM private_listings WHERE account_id = ? AND status IN (" . SD_PRIVATE_OPEN_SQL . ")");
    $st->execute([$accountId]);
    return (int) $st->fetchColumn();
}

/** One of the seller's listings (any status), or null when it isn't theirs. */
function sdPrivateListingForSeller(int $accountId, int $listingId): ?array
{
    $st = Database::getInstance()->prepare(sdPrivateListingSelect() . " WHERE pl.id = ? AND pl.account_id = ?");
    $st->execute([$listingId, $accountId]);
    return $st->fetch() ?: null;
}

/** A listing by id (admin). */
function sdPrivateListing(int $listingId): ?array
{
    $st = Database::getInstance()->prepare(sdPrivateListingSelect() . " WHERE pl.id = ?");
    $st->execute([$listingId]);
    return $st->fetch() ?: null;
}

/** The enquiries on one listing, newest first. */
function sdPrivateEnquiriesFor(int $listingId): array
{
    $st = Database::getInstance()->prepare("SELECT * FROM private_enquiries WHERE listing_id = ? ORDER BY created_at DESC, id DESC LIMIT 200");
    $st->execute([$listingId]);
    return $st->fetchAll();
}

/** The form's values for a listing (editing), or empty ones for a new car. */
function sdPrivateFormValues(?array $l): array
{
    $l = $l ?? [];
    return [
        'reg_number'      => (string) ($l['reg_number'] ?? ''),
        'make'            => (string) ($l['make'] ?? ''),
        'model'           => (string) ($l['model'] ?? ''),
        'variant'         => (string) ($l['variant'] ?? ''),
        'year'            => (string) ($l['year'] ?? ''),
        'mileage'         => isset($l['mileage']) ? (string) $l['mileage'] : '',
        'price'           => isset($l['price']) ? (string) (int) $l['price'] : '',
        'transmission'    => (string) ($l['transmission'] ?? ''),
        'fuel_type'       => (string) ($l['fuel_type'] ?? ''),
        'body_type'       => (string) ($l['body_type'] ?? ''),
        'colour'          => (string) ($l['colour'] ?? ''),
        'province'        => (string) ($l['province'] ?? ''),
        'town'            => (string) ($l['town'] ?? ''),
        'description'     => (string) ($l['description'] ?? ''),
        'service_history' => (string) ($l['service_history'] ?? 'unknown'),
        'finance_status'  => (string) ($l['finance_status'] ?? 'paid_off'),
        'audience'        => (string) ($l['audience'] ?? 'both'),
        'photos'          => json_decode((string) ($l['image_urls'] ?? '[]'), true) ?: [],
    ];
}

/**
 * Save a new car or an edit, and send it for checking. $post is the form, $files $_FILES['photos'].
 * Returns [ok, message, values (to show the form again), listingId].
 */
function sdPrivateSave(array $account, ?int $listingId, array $post, array $files): array
{
    require_once __DIR__ . '/car_listing.php';
    require_once __DIR__ . '/vehicle_taxonomy.php';
    $pdo       = Database::getInstance();
    $accountId = (int) $account['id'];
    $existing  = $listingId ? sdPrivateListingForSeller($accountId, $listingId) : null;
    if ($listingId && (!$existing || !in_array($existing['listing_status'], ['pending', 'live', 'declined', 'hidden'], true))) {
        return [false, $existing && $existing['listing_status'] === 'reserved'
            ? 'You accepted a dealership’s offer on this car. If the deal falls through, you can change it again.'
            : 'That car can’t be changed any more.', sdPrivateFormValues(null), 0];
    }
    if (!$existing && sdPrivateOpenCount($accountId) >= SD_PRIVATE_MAX_CARS) {
        return [false, 'You have ' . SD_PRIVATE_MAX_CARS . ' cars on SalesDesk. Mark one sold or remove it to list another.', sdPrivateFormValues(null), 0];
    }
    if (sdPrivatePhoneNeeded($account)) {
        return [false, 'Please give your mobile number first.', sdPrivateFormValues(null), 0];
    }

    [$d, $err] = sdCarParseDetails($post + ['condition' => 'used']);
    $v = sdPrivateFormValues($existing);
    $v = array_merge($v, [
        'reg_number'      => mb_substr(strtoupper(trim((string) ($post['reg_number'] ?? ''))), 0, 16),
        'make'            => $d['make'], 'model' => $d['model'], 'variant' => $d['variant'],
        'year'            => $d['year'] ? (string) $d['year'] : '',
        'mileage'         => $d['mileage'] !== null ? (string) $d['mileage'] : '',
        'price'           => $d['price'] > 0 ? (string) (int) $d['price'] : '',
        'transmission'    => $d['transmission'], 'fuel_type' => $d['fuel_type'], 'body_type' => $d['body_type'], 'colour' => $d['colour'],
        'description'     => mb_substr($d['description'], 0, 3000),
        'province'        => in_array($post['province'] ?? '', SD_TAX_PROVINCES, true) ? (string) $post['province'] : '',
        'town'            => mb_substr(trim(strip_tags((string) ($post['town'] ?? ''))), 0, 80),
        'service_history' => in_array($post['service_history'] ?? '', ['full', 'partial', 'none', 'unknown'], true) ? (string) $post['service_history'] : 'unknown',
        'finance_status'  => ($post['finance_status'] ?? '') === 'financed' ? 'financed' : 'paid_off',
        'audience'        => isset(SD_PRIVATE_AUDIENCES[$post['audience'] ?? '']) ? (string) $post['audience'] : 'both',
    ]);
    $offersOn = sdPrivateOffersReady();
    // Photos kept: the car's own (editing) and those this browser uploaded on an earlier try that came back with an
    // error (remembered in the session, so they aren't lost), less any the seller took off, in their order.
    $pendingKey = 'sd_sell_photos_' . (int) $listingId;
    $pending    = array_values(array_filter((array) ($_SESSION[$pendingKey] ?? []), 'is_string'));
    $remove     = array_map('strval', (array) ($post['remove_photos'] ?? []));
    $kept       = array_values(array_filter(array_unique(array_merge($v['photos'], $pending)),
                                            static fn($u) => !in_array((string) $u, $remove, true)));
    $v['photos'] = $kept;
    $regKey = sdPrivateRegKey($v['reg_number']);
    $year   = (int) $v['year'];

    if ($err !== null) {
        return [false, $err, $v, 0];
    }
    if (strlen($regKey) < 4 || strlen($regKey) > 10) {
        return [false, 'Please enter the car’s registration number as it is on the number plate.', $v, 0];
    }
    if ($year < 1950 || $year > (int) date('Y') + 1) {
        return [false, 'Please check the year.', $v, 0];
    }
    if ($d['mileage'] === null) {
        return [false, 'Please fill in the mileage.', $v, 0];
    }
    if (!in_array($v['transmission'], sdTaxTransmissions(), true)) {
        return [false, 'Please choose the gearbox.', $v, 0];
    }
    if ($v['fuel_type'] !== '' && !in_array($v['fuel_type'], sdTaxFuelTypes(), true)) {
        $v['fuel_type'] = '';
    }
    if ($v['province'] === '' || $v['town'] === '') {
        return [false, 'Please choose the province and type the town where buyers can see the car.', $v, 0];
    }
    if (empty($post['own_it'])) {
        return [false, 'Please confirm the car is yours to sell and what you wrote is true.', $v, 0];
    }
    $dupe = $pdo->prepare("SELECT COUNT(*) FROM private_listings WHERE reg_key = ? AND status IN (" . SD_PRIVATE_OPEN_SQL . ") AND id <> ?");
    $dupe->execute([$regKey, (int) $listingId]);
    if ((int) $dupe->fetchColumn() > 0) {
        return [false, 'A car with this registration number is already on SalesDesk. If it’s yours and you didn’t list it, please contact us.', $v, 0];
    }
    [$newUrls, $upErr] = sdCarSaveUploads($files, count($kept), SD_PRIVATE_PHOTOS_MAX);
    $photos = array_merge($kept, $newUrls);
    $v['photos'] = $photos;
    $_SESSION[$pendingKey] = array_values(array_diff($photos, sdPrivateFormValues($existing)['photos']));
    if ($upErr !== '' && !$newUrls && count($photos) < SD_PRIVATE_PHOTOS_MIN) {
        return [false, $upErr, $v, 0];
    }
    if (count($photos) < SD_PRIVATE_PHOTOS_MIN) {
        return [false, 'Please add at least ' . SD_PRIVATE_PHOTOS_MIN . ' photos: the front, the back, the inside and the dashboard showing the mileage.', $v, 0];
    }

    $pdo->beginTransaction();
    try {
        if ($existing) {
            $pdo->prepare("UPDATE addresses a JOIN dealers d ON d.address_id = a.id SET a.city = ?, a.province = ? WHERE d.id = ?")
                ->execute([$v['town'], $v['province'], (int) $existing['dealer_id']]);
            $pdo->prepare("UPDATE cars SET make = ?, model = ?, variant = ?, year = ?, price = ?, mileage = ?, transmission = ?, fuel_type = ?,
                                  body_type = ?, colour = ?, service_history = ?, description = ?, image_urls = ?, status = 'paused'
                           WHERE id = ?")
                ->execute([$v['make'], $v['model'], $v['variant'] ?: null, $year, (float) $v['price'], (int) $v['mileage'],
                           $v['transmission'] ?: null, $v['fuel_type'] ?: null, $v['body_type'] ?: null, $v['colour'] ?: null,
                           $v['service_history'], $v['description'] ?: null, json_encode($photos), (int) $existing['car_id']]);
            $pdo->prepare("UPDATE private_listings SET reg_number = ?, reg_key = ?, finance_status = ?, status = 'pending', decline_reason = NULL,
                                  submitted_at = NOW(), reviewed_at = NULL, reviewed_by = NULL WHERE id = ?")
                ->execute([$v['reg_number'], $regKey, $v['finance_status'], (int) $listingId]);
            if ($offersOn) {
                // Back for checking: any open offers end (the car may have changed), and the question waits.
                $pdo->prepare("UPDATE private_listings SET audience = ?, still_due_at = NULL, still_token = NULL, hidden_at = NULL WHERE id = ?")
                    ->execute([$v['audience'], (int) $listingId]);
                sdPrivateEndOpenOffers((int) $listingId);
            }
            $id = (int) $listingId;
            writeAuditLog('private_car.edited', 'private_listing', $id, ['status' => $existing['listing_status']], ['status' => 'pending'], null);
        } else {
            $pdo->prepare("INSERT INTO addresses (province, city, created_at) VALUES (?, ?, NOW())")->execute([$v['province'], $v['town']]);
            $addressId = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO dealers (uuid, user_id, private_account_id, company_name, slug, address_id, verification_status, is_active, created_at)
                           VALUES (?, NULL, ?, 'Private seller', ?, ?, 'unverified', 1, NOW())")
                ->execute([generateUuidV4(), $accountId, 'private-' . bin2hex(random_bytes(6)), $addressId]);
            $dealerId = (int) $pdo->lastInsertId();
            $base = trim(substr(preg_replace('/[^a-z0-9]+/', '-', strtolower($year . '-' . $v['make'] . '-' . $v['model'])), 0, 80), '-');
            $slug = $base . '-' . bin2hex(random_bytes(3));
            $pdo->prepare("INSERT INTO cars (uuid, dealer_id, slug, make, model, variant, year, price, mileage, condition_type, body_type, colour,
                                             transmission, fuel_type, service_history, vat_inclusive, source_platform, description,
                                             commission_type, commission_value, image_urls, status, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'used', ?, ?, ?, ?, ?, 0, 'private', ?, 'fixed', 0, ?, 'paused', NOW())")
                ->execute([generateUuidV4(), $dealerId, $slug, $v['make'], $v['model'], $v['variant'] ?: null, $year, (float) $v['price'],
                           (int) $v['mileage'], $v['body_type'] ?: null, $v['colour'] ?: null, $v['transmission'] ?: null,
                           $v['fuel_type'] ?: null, $v['service_history'], $v['description'] ?: null, json_encode($photos)]);
            $carId = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO private_listings (car_id, account_id, reg_number, reg_key, finance_status, status, submitted_at, created_at)
                           VALUES (?, ?, ?, ?, ?, 'pending', NOW(), NOW())")
                ->execute([$carId, $accountId, $v['reg_number'], $regKey, $v['finance_status']]);
            $id = (int) $pdo->lastInsertId();
            if ($offersOn) {
                $pdo->prepare("UPDATE private_listings SET audience = ? WHERE id = ?")->execute([$v['audience'], $id]);
            }
            $pdo->prepare("UPDATE buyer_accounts SET seller_since = COALESCE(seller_since, NOW()) WHERE id = ?")->execute([$accountId]);
            writeAuditLog('private_car.submitted', 'private_listing', $id, null, ['car_id' => $carId], null);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk private sellers] save failed: ' . $e->getMessage());
        return [false, 'Your car couldn’t be saved. Please try again.', $v, 0];
    }
    unset($_SESSION[$pendingKey]);
    $msg = 'Sent to SalesDesk for checking.' . ($upErr !== '' ? ' (' . $upErr . ')' : '');
    return [true, $msg, $v, $id];
}

/**
 * Close the listing: buyers' details on its enquiries are cleared, and so is the registration number.
 * 0085: $via is the seller's answer to "Did it sell on SalesDesk?" (buyer | dealer | elsewhere | keep), and open
 * viewings end (a buyer with one booked is told).
 */
function sdPrivateClose(int $listingId, string $status, ?string $via = null): void
{
    $pdo = Database::getInstance();
    $pdo->prepare("UPDATE private_listings SET status = ?, closed_at = NOW(), reg_number = NULL WHERE id = ?")->execute([$status, $listingId]);
    if (sdPrivatePhase4Ready()) {
        if ($via !== null && in_array($via, ['buyer', 'dealer', 'elsewhere', 'keep'], true)) {
            $pdo->prepare("UPDATE private_listings SET sold_via = ? WHERE id = ?")->execute([$via, $listingId]);
        }
        require_once __DIR__ . '/private_viewings.php';
        sdPrivateViewingsEnd($listingId);
    }
    $pdo->prepare("UPDATE private_enquiries SET buyer_name = NULL, buyer_phone = NULL, buyer_email = NULL, buyer_message = NULL,
                          phone_key = NULL, cleared_at = NOW()
                   WHERE listing_id = ? AND cleared_at IS NULL")->execute([$listingId]);
    sdPrivateEndOpenOffers($listingId);
    if (sdPrivatePhase3Ready()) {
        // 0073: its conversations close and shared numbers are cleared (deleted 30 days later by the daily job).
        $pdo->prepare("UPDATE private_threads SET status = 'closed', closed_reason = COALESCE(closed_reason, 'car_closed'),
                              buyer_phone = NULL, seller_phone = NULL WHERE listing_id = ?")->execute([$listingId]);
    }
}

/** Open offers on a listing end (it was sold, removed, hidden, sent back for checking or another offer was accepted). */
function sdPrivateEndOpenOffers(int $listingId): void
{
    if (!sdPrivateOffersReady()) {
        return;
    }
    Database::getInstance()->prepare("UPDATE private_offers SET status = 'ended' WHERE listing_id = ? AND status = 'open'")
        ->execute([$listingId]);
}

/**
 * The seller marks a car sold or removes it. Returns [ok, message].
 * 0085: $via is their answer to "Did it sell on SalesDesk?" (buyer | dealer | elsewhere | keep).
 */
function sdPrivateSellerAction(int $accountId, int $listingId, string $action, ?string $via = null): array
{
    $l = sdPrivateListingForSeller($accountId, $listingId);
    if (!$l || !in_array($l['listing_status'], SD_PRIVATE_OPEN, true)) {
        return [false, 'That car isn’t on SalesDesk any more.'];
    }
    $pdo = Database::getInstance();
    if ($action === 'sold') {
        if (!in_array($l['listing_status'], ['live', 'hidden', 'reserved'], true)) {
            return [false, 'Only a live car can be marked sold. Remove it instead.'];
        }
        if ($l['listing_status'] === 'reserved') {
            require_once __DIR__ . '/private_offers.php';
            sdPrivateAcceptedOfferBought($listingId, 'seller');
        }
        $pdo->prepare("UPDATE cars SET status = 'sold', sold_at = NOW() WHERE id = ?")->execute([(int) $l['car_id']]);
        sdPrivateClose($listingId, 'sold', $l['listing_status'] === 'reserved' ? 'dealer' : $via);
        writeAuditLog('private_car.sold', 'private_listing', $listingId, null, $via ? ['sold_via' => $via] : null, null);
        return [true, 'Marked sold. It comes off SalesDesk now, and you can list another car.'];
    }
    if ($action === 'remove') {
        if ($l['listing_status'] === 'reserved') {
            return [false, 'You accepted a dealership’s offer on this car. Say whether it sold or fell through first.'];
        }
        $pdo->prepare("UPDATE cars SET status = 'paused' WHERE id = ?")->execute([(int) $l['car_id']]);
        sdPrivateClose($listingId, 'removed', $via);
        writeAuditLog('private_car.removed', 'private_listing', $listingId, null, ['by' => 'seller'] + ($via ? ['sold_via' => $via] : []), null);
        return [true, 'Removed from SalesDesk.'];
    }
    return [false, 'Unknown action.'];
}

/** Called when a buyer account is deleted: its open cars come off SalesDesk. */
function sdPrivateOnAccountDelete(int $accountId): void
{
    if (!sdPrivateReady()) {
        return;
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT id, car_id FROM private_listings WHERE account_id = ? AND status IN (" . SD_PRIVATE_OPEN_SQL . ")");
    $st->execute([$accountId]);
    foreach ($st->fetchAll() as $l) {
        $pdo->prepare("UPDATE cars SET status = 'paused' WHERE id = ?")->execute([(int) $l['car_id']]);
        sdPrivateClose((int) $l['id'], 'removed');
    }
}

// ── What buyers see ──────────────────────────────────────────

/** The seller panel on a private car's page: first name and town. Null when not a live private car. */
function sdPrivateCarSeller(int $carId): ?array
{
    if (!sdPrivateReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("
        SELECT pl.id AS listing_id, pl.status, pl.account_id, ba.first_name, a.city AS town, a.province
        FROM private_listings pl
        JOIN cars c ON c.id = pl.car_id
        JOIN dealers d ON d.id = c.dealer_id
        LEFT JOIN addresses a ON a.id = d.address_id
        LEFT JOIN buyer_accounts ba ON ba.id = pl.account_id
        WHERE pl.car_id = ?");
    $st->execute([$carId]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $r['name'] = trim((string) $r['first_name']) !== '' ? (string) $r['first_name'] : 'The seller';
    return $r;
}

/**
 * A buyer's enquiry on a private car. $in: name, phone, email, message, consent. Returns [ok, message, seller name].
 */
function sdPrivateEnquire(int $carId, array $in, ?int $buyerAccountId): array
{
    $seller = sdPrivateCarSeller($carId);
    if (!$seller || $seller['status'] !== 'live') {
        return [false, 'This car isn’t for sale any more.', ''];
    }
    $name    = mb_substr(trim(strip_tags((string) ($in['name'] ?? ''))), 0, 120);
    $phone   = trim((string) ($in['phone'] ?? ''));
    $email   = mb_strtolower(trim((string) ($in['email'] ?? '')));
    $message = mb_substr(trim(strip_tags((string) ($in['message'] ?? ''))), 0, 1000);
    $digits  = preg_replace('/\D/', '', $phone);
    if ($name === '') {
        return [false, 'Please enter your name.', ''];
    }
    if (strlen($digits) < 9 || strlen($digits) > 15) {
        return [false, 'Please enter a valid mobile number.', ''];
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return [false, 'Please check your email address, or leave it empty.', ''];
    }
    if (empty($in['consent'])) {
        return [false, 'Please tick the box to send your details to the seller.', ''];
    }
    $pdo      = Database::getInstance();
    $phoneKey = hash('sha256', 'phone:' . substr($digits, -9));
    $st = $pdo->prepare("SELECT COUNT(*) FROM private_enquiries WHERE car_id = ? AND phone_key = ? AND created_at > NOW() - INTERVAL 1 DAY");
    $st->execute([$carId, $phoneKey]);
    if ((int) $st->fetchColumn() > 0) {
        return [false, 'You’ve already sent ' . $seller['name'] . ' an enquiry about this car today. They’ll be in touch.', ''];
    }
    if (!sdBuyerEmailAllowed('private_enquiry', SD_PRIVATE_ENQ_PER_HOUR)) {
        return [false, 'That’s a lot of enquiries from here. Please try again in an hour.', ''];
    }
    $pdo->prepare("INSERT INTO private_enquiries (listing_id, car_id, buyer_account_id, buyer_name, buyer_phone, buyer_email, buyer_message,
                                                  phone_key, consent_at, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())")
        ->execute([(int) $seller['listing_id'], $carId, $buyerAccountId, $name, mb_substr($phone, 0, 30), $email ?: null, $message ?: null, $phoneKey]);
    $enqId = (int) $pdo->lastInsertId();
    sdPrivateNotifySeller((int) $seller['listing_id'], ['name' => $name, 'phone' => $phone, 'email' => $email, 'message' => $message]);
    return [true, 'Sent to ' . $seller['name'] . '.', (string) $seller['name']];
}

/** Email the seller about a new enquiry (the buyer agreed to share their details with them). */
function sdPrivateNotifySeller(int $listingId, array $b): void
{
    $l = sdPrivateListing($listingId);
    if (!$l || empty($l['account_id'])) {
        return;
    }
    $st = Database::getInstance()->prepare("SELECT email, first_name FROM buyer_accounts WHERE id = ?");
    $st->execute([(int) $l['account_id']]);
    $acc = $st->fetch();
    if (!$acc) {
        return;
    }
    $e    = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $car  = trim($l['year'] . ' ' . $l['make'] . ' ' . $l['model']);
    $url  = sdSiteUrl('/account/?tab=cars');
    $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">A buyer is asking about your ' . $e($car) . '</h1>'
          . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 6px;"><strong>' . $e($b['name']) . '</strong>'
          . ' · ' . $e($b['phone']) . ($b['email'] !== '' ? ' · ' . $e($b['email']) : '') . '</p>'
          . ($b['message'] !== '' ? '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">“' . nl2br($e($b['message'])) . '”</p>' : '')
          . '<p style="margin:0 0 16px;"><a href="' . $e($url) . '" style="display:inline-block;background:#f26b1d;color:#222;font-weight:700;padding:12px 20px;border-radius:999px;text-decoration:none;">See it in My SalesDesk</a></p>'
          . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0;">Stay safe: meet in daylight, somewhere public, and hand over the car and its papers only once the money has cleared in your account.</p>';
    sdBuyerMail((string) $acc['email'], 'New enquiry: ' . $car, $body,
        'You’re selling a car on SalesDesk. The buyer agreed to share their details with you for this car only.', null);
}

/** The buyer's own enquiries on private cars (My SalesDesk → Enquiries): car, "Private seller", date, still for sale. */
function sdPrivateBuyerEnquiries(int $accountId): array
{
    if (!sdPrivateReady()) {
        return [];
    }
    $st = Database::getInstance()->prepare("
        SELECT pe.id, pe.created_at, c.year, c.make, c.model, c.variant, c.slug AS car_slug, c.status AS car_status,
               'Private seller' AS dealer_name, NULL AS desk_slug, 1 AS is_private
        FROM private_enquiries pe JOIN cars c ON c.id = pe.car_id
        WHERE pe.buyer_account_id = ?
        ORDER BY pe.created_at DESC LIMIT 50");
    $st->execute([$accountId]);
    return $st->fetchAll();
}

// ── Admin → Private cars ─────────────────────────────────────

/** Counts for the view switch: pending, live, declined, closed. */
function sdPrivateAdminCounts(): array
{
    $out = ['pending' => 0, 'live' => 0, 'declined' => 0, 'closed' => 0];
    if (!sdPrivateReady()) {
        return $out;
    }
    foreach (Database::getInstance()->query("SELECT status, COUNT(*) n FROM private_listings GROUP BY status")->fetchAll() as $r) {
        $k = in_array($r['status'], ['sold', 'removed'], true) ? 'closed' : (in_array($r['status'], ['hidden', 'reserved'], true) ? 'live' : $r['status']);
        $out[$k] += (int) $r['n'];
    }
    return $out;
}

/** The list for a view, with the seller. */
function sdPrivateAdminList(string $view, string $q = ''): array
{
    $statuses = match ($view) {
        'live' => ['live', 'hidden', 'reserved'], 'declined' => ['declined'], 'closed' => ['sold', 'removed'], default => ['pending'],
    };
    $in   = implode(',', array_fill(0, count($statuses), '?'));
    $args = $statuses;
    $sql  = "SELECT pl.*, pl.id, pl.status, pl.submitted_at, pl.closed_at, pl.reg_key, c.year, c.make, c.model, c.variant, c.price, c.mileage,
                    a.city AS town, ba.first_name, ba.email
             FROM private_listings pl
             JOIN cars c ON c.id = pl.car_id
             JOIN dealers d ON d.id = c.dealer_id
             LEFT JOIN addresses a ON a.id = d.address_id
             LEFT JOIN buyer_accounts ba ON ba.id = pl.account_id
             WHERE pl.status IN ($in)";
    if ($q !== '') {
        $sql .= " AND (CONCAT_WS(' ', c.make, c.model, c.variant, a.city, ba.first_name, ba.email) LIKE ? OR pl.reg_key = ?)";
        $args[] = '%' . $q . '%';
        $args[] = sdPrivateRegKey($q);
    }
    $sql .= $view === 'pending' ? " ORDER BY pl.submitted_at ASC" : " ORDER BY COALESCE(pl.closed_at, pl.reviewed_at, pl.submitted_at) DESC";
    $sql .= " LIMIT 200";
    $st = Database::getInstance()->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

/**
 * What admin should check on a listing: the same registration number elsewhere, the seller's mobile, their other cars.
 * Returns a list of [level 'ok' | 'warn', text].
 */
function sdPrivateAdminFlags(array $l): array
{
    $pdo   = Database::getInstance();
    $flags = [];
    $st = $pdo->prepare("SELECT pl.status, pl.closed_at, pl.created_at FROM private_listings pl WHERE pl.reg_key = ? AND pl.id <> ? ORDER BY pl.id DESC LIMIT 3");
    $st->execute([(string) $l['reg_key'], (int) $l['listing_id']]);
    $same = $st->fetchAll();
    if ($same) {
        foreach ($same as $s) {
            $flags[] = ['warn', 'This registration number was listed before by a private seller (' . $s['status'] . ', '
                . date('j M Y', strtotime((string) ($s['closed_at'] ?? $s['created_at']))) . ').'];
        }
    } elseif ((string) $l['reg_key'] !== '') {
        $flags[] = ['ok', 'This registration number hasn’t been listed by a private seller before.'];
    }
    // Dealer cars carry no registration number: a dealership car with the same make, model, year and nearly the same
    // mileage may be the advert this one was copied from.
    if ($l['mileage'] !== null && $l['mileage'] !== '') {
        $st = $pdo->prepare("SELECT d.company_name, a.city FROM cars c JOIN dealers d ON d.id = c.dealer_id
                             LEFT JOIN addresses a ON a.id = d.address_id
                             WHERE c.status = 'active' AND c.source_platform <> 'private' AND c.make = ? AND c.model = ?
                               AND c.year = ? AND c.mileage BETWEEN ? AND ? LIMIT 1");
        $km = (int) $l['mileage'];
        $st->execute([(string) $l['make'], (string) $l['model'], (int) $l['year'], max(0, $km - 1000), $km + 1000]);
        if ($twin = $st->fetch()) {
            $flags[] = ['warn', 'A dealership lists a car like this one (same year, within 1 000 km): ' . $twin['company_name']
                . ($twin['city'] ? ' in ' . $twin['city'] : '') . '. Check the photos aren’t copied from it.'];
        }
    }
    $acc = null;
    if (!empty($l['account_id'])) {
        $st = $pdo->prepare("SELECT * FROM buyer_accounts WHERE id = ?");
        $st->execute([(int) $l['account_id']]);
        $acc = $st->fetch() ?: null;
    }
    if ($acc) {
        $flags[] = ['ok', 'Email address ' . $acc['email'] . ' confirmed: the seller signs in with a code sent to it.'];
        $st = $pdo->prepare("SELECT COUNT(*) FROM private_listings WHERE account_id = ? AND id <> ?");
        $st->execute([(int) $acc['id'], (int) $l['listing_id']]);
        $n = (int) $st->fetchColumn();
        $flags[] = ['ok', $n === 0 ? 'The seller’s first car on SalesDesk.' : 'The seller has listed ' . $n . ' other car' . ($n === 1 ? '' : 's') . ' before.'];
    } else {
        $flags[] = ['warn', 'The seller’s account was deleted.'];
    }
    // Copy text that asks for a deposit or an "urgent" sale: common in scams.
    if (preg_match('/\b(deposit|urgent|overseas|courier|shipping|western union)\b/i', (string) $l['description'])) {
        $flags[] = ['warn', 'The description mentions a deposit, an urgent sale, overseas or shipping: common in scams.'];
    }
    return $flags;
}

/** Approve a car: it goes live and the seller is emailed. Returns [ok, message]. */
function sdPrivateApprove(int $listingId, int $adminId): array
{
    $l = sdPrivateListing($listingId);
    if (!$l || $l['listing_status'] !== 'pending') {
        return [false, 'That car isn’t waiting to be checked any more.'];
    }
    $pdo = Database::getInstance();
    $pdo->prepare("UPDATE private_listings SET status = 'live', reviewed_at = NOW(), reviewed_by = ?, live_at = COALESCE(live_at, NOW()) WHERE id = ?")
        ->execute([$adminId, $listingId]);
    if (sdPrivateOffersReady()) {
        $pdo->prepare("UPDATE private_listings SET still_confirmed_at = NOW(), still_due_at = NULL, still_token = NULL, hidden_at = NULL WHERE id = ?")
            ->execute([$listingId]);
    }
    $pdo->prepare("UPDATE cars SET status = ? WHERE id = ?")
        ->execute([sdPrivateCarStatusFor('live', (string) ($l['audience'] ?? 'buyers')), (int) $l['car_id']]);
    writeAuditLog('private_car.approved', 'private_listing', $listingId, null, null, $adminId);
    sdPrivateEmailSeller($l, 'live', '');
    if (sdPrivatePhase3Ready() && !empty($l['trade_in_dealer_id'])) {
        // 0073: a trade-in's 48-hour first look starts now, and the dealership is told.
        require_once __DIR__ . '/private_tools.php';
        sdPrivateTradeStart($listingId);
        return [true, 'Approved: the seller has been emailed, and the dealership they enquired with has it to themselves for 48 hours.'];
    }
    return [true, 'Approved: it’s live, and the seller has been emailed.'];
}

/** Turn down a car being checked, or take down a live one. The seller is told the reason. Returns [ok, message]. */
function sdPrivateDecline(int $listingId, int $adminId, string $reason): array
{
    $reason = trim(strip_tags($reason));
    if (mb_strlen($reason) < 5) {
        return [false, 'Please write the reason: the seller is told it.'];
    }
    $reason = mb_substr($reason, 0, SD_PRIVATE_DECLINE_MAX);
    $l = sdPrivateListing($listingId);
    if (!$l || !in_array($l['listing_status'], ['pending', 'live', 'hidden'], true)) {
        return [false, $l && $l['listing_status'] === 'reserved'
            ? 'The seller accepted a dealership’s offer on this car. Wait for the outcome.' : 'That car can’t be turned down now.'];
    }
    $pdo = Database::getInstance();
    $pdo->prepare("UPDATE private_listings SET status = 'declined', decline_reason = ?, reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
        ->execute([$reason, $adminId, $listingId]);
    $pdo->prepare("UPDATE cars SET status = 'paused' WHERE id = ?")->execute([(int) $l['car_id']]);
    sdPrivateEndOpenOffers($listingId);
    writeAuditLog('private_car.declined', 'private_listing', $listingId, ['status' => $l['listing_status']], ['reason' => $reason], $adminId);
    sdPrivateEmailSeller($l, 'declined', $reason);
    return [true, $l['listing_status'] !== 'pending' ? 'Taken down. The seller has been emailed the reason.' : 'Turned down. The seller has been emailed the reason.'];
}

/** Tell the seller their car is live, or why it was turned down. */
function sdPrivateEmailSeller(array $l, string $what, string $reason): void
{
    if (empty($l['account_id'])) {
        return;
    }
    $st = Database::getInstance()->prepare("SELECT email FROM buyer_accounts WHERE id = ?");
    $st->execute([(int) $l['account_id']]);
    $email = (string) $st->fetchColumn();
    if ($email === '') {
        return;
    }
    $e   = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $car = trim($l['year'] . ' ' . $l['make'] . ' ' . $l['model']);
    if ($what === 'live') {
        $url  = sdSiteUrl('/cars-for-sale/car/' . rawurlencode((string) $l['car_slug']) . '/');
        $aud  = (string) ($l['audience'] ?? 'buyers');
        $who  = ['buyers' => 'buyers can see it now. Enquiries come to My SalesDesk and to this email address.',
                 'both'   => 'buyers and dealerships can see it now. Buyers’ enquiries and dealerships’ offers come to My SalesDesk and to this email address.',
                 'offers' => 'dealerships near you can see it now and make offers (buyers don’t see it). Offers come to My SalesDesk and to this email address.'][$aud] ?? '';
        if ($aud === 'offers') {
            $url = sdSiteUrl('/account/?tab=cars');
        }
        if (sdPrivatePhase3Ready() && !empty($l['trade_in_dealer_id'])) {
            // 0073: a trade-in: the dealership the buyer enquired with sees it first.
            $dn = Database::getInstance()->prepare("SELECT company_name FROM dealers WHERE id = ?");
            $dn->execute([(int) $l['trade_in_dealer_id']]);
            $who = ((string) $dn->fetchColumn() ?: 'The dealership you enquired with') . ' can see it now and make an offer. It’s theirs alone for 48 hours; then other dealerships near you can make offers too (buyers don’t see it). Offers come to My SalesDesk and to this email address.';
        }
        $subj = 'Your ' . $car . ' is live on SalesDesk';
        $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">Your ' . $e($car) . ' is live</h1>'
              . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">We’ve checked it, and ' . $e($who) . '</p>'
              . '<p style="margin:0 0 16px;"><a href="' . $e($url) . '" style="display:inline-block;background:#f26b1d;color:#222;font-weight:700;padding:12px 20px;border-radius:999px;text-decoration:none;">' . ($aud === 'offers' ? 'Go to My cars' : 'See your car') . '</a></p>';
    } else {
        $url  = sdSiteUrl('/account/?tab=cars');
        $subj = 'Your ' . $car . ' needs a change';
        $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">Your ' . $e($car) . ' isn’t live</h1>'
              . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 6px;">We checked it, and it can’t go live as it is:</p>'
              . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;"><strong>' . nl2br($e($reason)) . '</strong></p>'
              . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">You can change it in My SalesDesk and send it again, or reply to this email.</p>'
              . '<p style="margin:0 0 16px;"><a href="' . $e($url) . '" style="display:inline-block;background:#f26b1d;color:#222;font-weight:700;padding:12px 20px;border-radius:999px;text-decoration:none;">Go to My cars</a></p>';
    }
    sdBuyerMail($email, $subj, $body, 'You’re selling a car on SalesDesk.', null);
}

/** A mobile number with its middle hidden: 082 ··· 1234. */
function sdPrivateMaskPhone(string $phone): string
{
    $d = preg_replace('/\D/', '', $phone);
    if (str_starts_with($d, '27') && strlen($d) === 11) {
        $d = '0' . substr($d, 2);
    }
    return strlen($d) >= 7 ? substr($d, 0, 3) . ' ··· ' . substr($d, -4) : '···';
}

/** Is this car id a private seller's car? */
function sdIsPrivateCarId(int $carId): bool
{
    if (!sdPrivateReady()) {
        return false;
    }
    $st = Database::getInstance()->prepare("SELECT source_platform FROM cars WHERE id = ?");
    $st->execute([$carId]);
    return $st->fetchColumn() === 'private';
}

/**
 * Weekly clean-up (cron popia_scrub, through sdBuyerAccountsPrune()): a car left
 * "not live" (turned down) for SD_PRIVATE_DECLINED_DAYS is removed (its registration number and buyers' details
 * cleared). Returns log lines.
 */
const SD_PRIVATE_DECLINED_DAYS = 90;
function sdPrivatePrune(): array
{
    if (!sdPrivateReady()) {
        return [];
    }
    $pdo   = Database::getInstance();
    // Buyers' details on a car that stays listed are cleared after the same time as dealership enquiries (POPIA).
    $days  = function_exists('getPlatformConfigInt')
        ? getPlatformConfigInt('popia_retention_days', defined('DEFAULT_POPIA_RETENTION_DAYS') ? (int) DEFAULT_POPIA_RETENTION_DAYS : 365) : 365;
    $old   = $pdo->exec("UPDATE private_enquiries SET buyer_name = NULL, buyer_phone = NULL, buyer_email = NULL, buyer_message = NULL,
                                phone_key = NULL, cleared_at = NOW()
                         WHERE cleared_at IS NULL AND created_at < NOW() - INTERVAL " . max(30, (int) $days) . " DAY");
    $ids   = $pdo->query("SELECT id, car_id FROM private_listings WHERE status = 'declined'
                          AND reviewed_at < NOW() - INTERVAL " . SD_PRIVATE_DECLINED_DAYS . " DAY LIMIT 2000")->fetchAll();
    foreach ($ids as $l) {
        $pdo->prepare("UPDATE cars SET status = 'paused' WHERE id = ?")->execute([(int) $l['car_id']]);
        sdPrivateClose((int) $l['id'], 'removed');
    }
    $out = ['Private sellers: ' . count($ids) . ' car(s) not live for '
            . SD_PRIVATE_DECLINED_DAYS . ' days removed, ' . (int) $old . ' old enquiry detail(s) cleared.'];
    if (sdPrivateOffersReady()) {
        require_once __DIR__ . '/private_offers.php';
        $out = array_merge($out, sdPrivateOffersPrune());
    }
    return $out;
}
