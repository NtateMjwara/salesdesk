<?php
/**
 * SalesDesk — Public Car Detail Page  (v3)
 * Route: /cars-for-sale/{desk-slug}/{car-slug}/
 *        (via .htaccess → cars-for-sale/car-detail/index.php?desk_slug=…&car_slug=…)
 *
 * Attribution model v2 (unchanged):
 *   The desk slug is embedded in the URL path — every detail page is
 *   definitionally tied to a specific SalesDesk. No ?ref= is required
 *   for attribution, but it is still accepted and stored when present
 *   (e.g. from an externally shared broker link).
 *
 *   Resolution order on lead submit:
 *     1. ?ref={tracking_code} present + valid for this car+desk → use it
 *     2. No ref (or ref doesn't match desk) → derive salesdesk_id from
 *        desk_slug, use that desk's tracking_code for this car
 *     3. Desk doesn't have the car → 404 (the car is not on that desk)
 *
 * v4 (public UX/UI overhaul):
 *   UX-A  Layout rebuilt: title + key facts first, photo mosaic (desktop)
 *         / swipe carousel (mobile) opening a full-screen lightbox with
 *         keyboard + swipe (replaces window.open() on the raw image).
 *   UX-B  One scrolling page with a sticky section nav (Overview, Specs,
 *         Features, History, Finance, Seller) instead of hidden tabs;
 *         key-spec tiles and highlight badges up top.
 *   UX-C  Sticky price + enquiry card on desktop; on phones a sticky
 *         bottom bar (price, monthly, Enquire, WhatsApp) — previously the
 *         form sat below every other section, several screens down.
 *   UX-D  Enquiry form: 2-up name/phone, intent as tappable chips,
 *         inline validation, accessible success state.
 *   UX-E  Finance estimator gains term, balloon and rate controls.
 *   UX-F  No commission on this page for anyone (Sfiso, 2 Dec 2026; was
 *         shown to signed-in trade users). Brokers see it in the
 *         Marketplace; this page is the buyer's.
 *   UX-G  ALL inline <style>, <script>, style="" and onclick="" removed.
 *         Page CSS: assets/css/car-detail.css. Behaviour: public.js.
 *   DATA-3 "More from this dealer" no longer drops cars that aren't on a
 *         desk (links them via the platform route instead).
 *
 * CHANGES IN v3:
 *   DATA-1  Car SELECT expanded to pull every buyer-relevant column the
 *           schema already has (variant, VIN, engine/drivetrain specs,
 *           ownership/warranty/service data) — previously only a small
 *           subset was surfaced despite being in `cars`.
 *   DATA-2  New query joins car_feature_links → car_features so the
 *           listing shows the dealer's actual selected features,
 *           grouped by category, instead of nothing at all.
 *   UX-1    "Full specification" is now one tab inside a
 *           Specifications / Features / History & Warranty tab group
 *           (previously a single long spec table with no features and
 *           no ownership/warranty disclosure anywhere on the page).
 *   UX-2    Vehicle history & warranty tab surfaces previous owners,
 *           service history, service book, warranty + service plan
 *           expiry, and — legally significant in SA — an unmissable
 *           write-off disclosure banner when is_written_off = 1.
 *   UX-3    VIN is shown masked (last 6 characters only) for privacy;
 *           full VIN stays available to the dealer/broker off-listing.
 *   SEO-1   Added schema.org Vehicle JSON-LD so search engines get
 *           structured price/mileage/condition data.
 *   Everything from v2 (attribution, related cars, enquiry form, desk
 *   card, dealer card, finance estimator) is unchanged in behaviour.
 *
 * Security: no auth required. SQL fully parameterised.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once '../../includes/visitor.php';
require_once '../../includes/functions.php';
require_once '../../includes/session.php';
require_once '../../includes/desk-seo.php';
require_once '../../includes/vip_network.php';   // 4a: network-only cars
require_once '../../includes/enquiry.php';       // phase 3: WhatsApp enquiries go to the dealership side
require_once '../../includes/price_context.php'; // phase 3: price against similar cars on SalesDesk
require_once '../../includes/private_sellers.php'; // 0071: a private seller's car
require_once '../../includes/vehicle_taxonomy.php'; // condition labels

applyCachePolicy('public');

$pdo = Database::getInstance();

// ── Resolve slugs from URL ────────────────────────────────────
// MIGRATION 0012: desk_slug is now OPTIONAL. Route map:
//   /cars-for-sale/{desk-slug}/{car-slug}/  → desk_slug + car_slug both set
//   /cars-for-sale/car/{car-slug}/          → car_slug only (platform-attributed, no broker)
$deskSlug      = preg_replace('/[^a-z0-9\-]/', '', strtolower(trim($_GET['desk_slug'] ?? '')));
$carSlug       = preg_replace('/[^a-z0-9\-]/', '', strtolower(trim($_GET['car_slug']  ?? '')));
$isPlatformCar = ($deskSlug === '');

if (!$carSlug) {
    http_response_code(404);
    exit('Not found.');
}

if (!$isPlatformCar) {
    // ── v2 behaviour, unchanged: car detail only accessible through
    //    a desk that has the car in its inventory. ─────────────────
    $deskCarStmt = $pdo->prepare("
        SELECT
            bi.id               AS bi_id,
            bi.tracking_code    AS desk_tracking_code,
            bi.views            AS desk_views,
            bi.added_at,
            sd.id               AS salesdesk_id,
            sd.slug             AS desk_slug,
            sd.display_name     AS desk_name,
            sd.tagline          AS desk_tagline,
            sd.logo_url         AS desk_logo,
            sd.primary_colour   AS desk_colour,
            sd.is_active        AS desk_active,
            u.id                AS broker_user_id,
            p.first_name        AS broker_first,
            p.last_name         AS broker_last,
            p.avatar_url        AS broker_avatar,
            p.phone             AS broker_phone
        FROM salesdesks sd
        JOIN users u              ON u.id  = sd.user_id
        LEFT JOIN profiles p      ON p.user_id = u.id
        JOIN broker_inventory bi  ON bi.salesdesk_id = sd.id
        JOIN cars c               ON c.id = bi.car_id
        WHERE sd.slug   = ?
          AND c.slug    = ?
          AND sd.is_active = 1
        LIMIT 1
    ");
    $deskCarStmt->execute([$deskSlug, $carSlug]);
    $deskRow = $deskCarStmt->fetch();

    if (!$deskRow) {
        // 0076: the desk is offline (its broker is suspended) but the car may still be for sale: a link the broker shared
        // opens it on SalesDesk instead.
        $offStmt = $pdo->prepare("SELECT 1 FROM salesdesks WHERE slug = ? AND is_active = 0 LIMIT 1");
        $offStmt->execute([$deskSlug]);
        if ($offStmt->fetchColumn()) {
            header('Location: /cars-for-sale/car/' . rawurlencode($carSlug) . '/', true, 302);
            exit;
        }
        http_response_code(404);
        exit('This listing was not found or is no longer available on this desk.');
    }
} else {
    // ── Platform-attributed branch (migration 0012, v2) ─────────
    // No broker desk required — just an active dealer car. $deskRow
    // is still populated so downstream reads below don't need a
    // second isset() check on every field, but broker/desk identity
    // fields are real null, not a fictional "SalesDesk desk" — there
    // genuinely is no broker on this listing.
    $platformCarStmt = $pdo->prepare("
        SELECT c.id
        FROM cars c
        JOIN dealers d ON d.id = c.dealer_id
        WHERE c.slug = ? AND d.is_active = 1
        LIMIT 1
    ");
    $platformCarStmt->execute([$carSlug]);
    $platformCarId = (int) $platformCarStmt->fetchColumn();
    if (!$platformCarId) {
        http_response_code(404);
        exit('This listing was not found or has been removed.');
    }

    // 4a: a network-only car is never a platform listing. Send the buyer
    // to the network broker who listed it first, or 404 if none has.
    if (sdVipReady()) {
        $ex = $pdo->prepare("SELECT network_exclusive FROM cars WHERE id = ?");
        $ex->execute([$platformCarId]);
        if ((int) $ex->fetchColumn()) {
            $firstDesk = $pdo->prepare("
                SELECT sd.slug FROM broker_inventory bi JOIN salesdesks sd ON sd.id = bi.salesdesk_id
                WHERE bi.car_id = ? AND sd.is_active = 1 ORDER BY bi.added_at ASC LIMIT 1
            ");
            $firstDesk->execute([$platformCarId]);
            $toDesk = $firstDesk->fetchColumn();
            if ($toDesk) {
                header('Location: /cars-for-sale/' . rawurlencode((string) $toDesk) . '/' . rawurlencode($carSlug) . '/', true, 302);
                exit;
            }
            http_response_code(404);
            exit('This listing was not found or has been removed.');
        }
    }

    $deskRow = [
        'bi_id'               => null,
        'desk_tracking_code'  => null,
        'desk_views'          => 0,
        'added_at'            => null,
        'salesdesk_id'        => null,
        'desk_slug'           => null,
        'desk_name'           => null,
        'desk_tagline'        => null,
        'desk_logo'           => null,
        'desk_colour'         => null,
        'desk_active'         => null,
        'broker_user_id'      => null,
        'broker_first'        => null,
        'broker_last'         => null,
        'broker_avatar'       => null,
        'broker_phone'        => null,
    ];
}

// ── Load car ──────────────────────────────────────────────────
// DATA-1: expanded to surface every buyer-relevant column already
// present in the `cars` table (see db/schema_consolidated.sql).
$carStmt = $pdo->prepare("
    SELECT
        c.id, c.uuid, c.slug, c.make, c.model, c.variant, c.year, c.price,
        c.mileage, c.condition_type, c.body_type, c.colour, c.interior_colour,
        c.transmission, c.fuel_type, c.drivetrain, c.description,
        c.vin, c.mm_code,
        c.engine_capacity_cc, c.cylinders, c.induction, c.power_kw, c.torque_nm,
        c.gears, c.fuel_consumption_l100km, c.co2_emissions_gkm,
        c.previous_owners, c.service_history, c.has_service_book, c.is_written_off,
        c.doors, c.seats,
        c.warranty_type, c.warranty_expiry_date, c.warranty_expiry_km,
        c.service_plan_expiry_date, c.service_plan_expiry_km,
        c.vat_inclusive,
        c.commission_type, c.commission_value,
        c.image_urls, c.status, c.created_at, c.source_platform,
        d.id                    AS dealer_id,
        d.company_name          AS dealer_name,
        d.slug                  AS dealer_slug,
        d.verification_status   AS dealer_verification,
        d.brand_focus,
        a.city                  AS dealer_city,
        a.province               AS dealer_province,
        a.suburb                AS dealer_suburb,
        u_d.email               AS dealer_email
    FROM cars c
    JOIN dealers d  ON d.id  = c.dealer_id
    LEFT JOIN users u_d ON u_d.id = d.user_id  -- 0012: NULL for admin-managed dealerships
    LEFT JOIN addresses a ON a.id = d.address_id
    WHERE c.slug = ?
    LIMIT 1
");
$carStmt->execute([$carSlug]);
$car = $carStmt->fetch();

if (!$car) {
    http_response_code(404);
    exit('This listing was not found or has been removed.');
}

// 0071 (docs/decisions/private-sellers.md): a private seller's car. Buyers see it only once SalesDesk has approved it
// (and after it's sold); never on a broker's desk. The seller panel shows their first name and town, never a number.
$isPrivate  = sdIsPrivateCar($car);
$privSeller = $isPrivate ? sdPrivateCarSeller((int) $car['id']) : null;
if ($isPrivate && (!$privSeller || !in_array($privSeller['status'], ['live', 'sold'], true) || !$isPlatformCar)) {
    http_response_code(404);
    exit('This listing was not found or has been removed.');
}

// ── Visitor session ────────────────────────────────────────────
$visitor = initVisitorSession();
require_once __DIR__ . '/../../includes/broker_memory.php';   // 0081: the broker who brought the buyer

// ── Resolve active tracking code ──────────────────────────────
// Priority:
//   1. ?ref= present + valid for this exact car+desk combination
//   2. ?ref= present but belongs to a different desk → still store it
//      (the buyer may have followed a different broker's external link),
//      but canonical desk attribution comes from the URL path
//   3. No ?ref= → use the desk's own tracking code for this car
$refParam = trim($_GET['ref'] ?? '');
if ($refParam && !preg_match('/^[a-f0-9]{32}$/i', $refParam)) $refParam = '';

// null on the platform branch — there's no broker_inventory row to
// carry a tracking code. ?ref= from an externally shared broker link
// (handled just below) can still apply even on a platform-attributed
// page; it just has nothing desk-specific to fall back to when absent.
$activeTrackingCode = $deskRow['desk_tracking_code'];

if ($refParam) {
    // Check ref belongs to this car (any desk)
    $refStmt = $pdo->prepare("
        SELECT bi.id, bi.tracking_code, sd.slug AS ref_desk_slug, sd.id AS ref_desk_id
        FROM broker_inventory bi
        JOIN salesdesks sd ON sd.id = bi.salesdesk_id AND sd.is_active = 1
        WHERE bi.tracking_code = ? AND bi.car_id = ?
        LIMIT 1
    ");
    $refStmt->execute([$refParam, $car['id']]);
    $refRow = $refStmt->fetch();

    if ($refRow) {
        // Valid ref for this car — use it regardless of which desk it belongs to.
        // This honours the sharing broker's attribution even if the buyer
        // arrived at a different desk's URL.
        $activeTrackingCode = $refRow['tracking_code'];

        // Before 0081: kept on the visitor session, only if the buyer allowed it. Since then the page reports the
        // arrival and includes/broker_memory.php remembers the broker, for every car and page.
        if (!sdMemReady() && hasConsent('functional') && $refParam !== ($visitor['last_tracking_code'] ?? '')) {
            $pdo->prepare("
                UPDATE visitor_sessions SET last_tracking_code = ? WHERE id = ?
            ")->execute([$refParam, $visitor['id']]);
        }
    }
    // If ref was invalid/not found for this car, we silently fall back
    // to the desk tracking code — no error shown to the buyer.
}

// ── Record view ────────────────────────────────────────────────
recordCarView($visitor, (int)$car['id'], $activeTrackingCode);

// ── Wishlist state ─────────────────────────────────────────────
$isWishlisted = isCarWishlisted($visitor['id'], (int)$car['id']);

// ── Car features (DATA-2) ───────────────────────────────────────
// Pulls the dealer's actual selected features, grouped by category,
// from car_feature_links → car_features. Previously nothing from
// these two tables was ever shown to buyers.
$featStmt = $pdo->prepare("
    SELECT cf.category, cf.name, cf.slug, cf.is_popular
    FROM car_feature_links cfl
    JOIN car_features cf ON cf.id = cfl.feature_id
    WHERE cfl.car_id = ?
    ORDER BY cf.category ASC, cf.sort_order ASC, cf.name ASC
");
$featStmt->execute([(int)$car['id']]);
$featureRows = $featStmt->fetchAll();

$featuresByCategory = [];
foreach ($featureRows as $f) {
    $featuresByCategory[$f['category']][] = $f;
}
$totalFeatureCount = count($featureRows);

// Icons for feature category headers (falls back to a generic tag icon).
$categoryIcons = [
    'Safety'                        => 'fa-shield-halved',
    'Security'                      => 'fa-lock',
    'Comfort & Convenience'         => 'fa-couch',
    'Seating'                       => 'fa-chair',
    'Infotainment & Connectivity'   => 'fa-satellite-dish',
    'Exterior'                      => 'fa-car-side',
    'Performance & Driving'         => 'fa-gauge-high',
    'Off-Road & Utility'            => 'fa-mountain',
    'Electric & Hybrid'             => 'fa-bolt',
    'Lighting'                      => 'fa-lightbulb',
    'Driver Assistance (ADAS)'      => 'fa-robot',
    'Commercial Vehicle'            => 'fa-truck',
    'Luxury'                        => 'fa-gem',
    'Practical'                     => 'fa-box',
];

// ── Related cars (same dealer, same status, exclude current) ──
$relStmt = $pdo->prepare("
    SELECT
        c2.id, c2.slug AS car_slug, c2.make, c2.model, c2.variant, c2.year,
        c2.price, c2.mileage, c2.image_urls, c2.condition_type,
        c2.fuel_type, c2.transmission,
        c2.created_at
    FROM cars c2
    WHERE c2.dealer_id = ?
      AND c2.status    = 'active'
      AND " . sdPublicCarSql('c2') . "   -- 4a
      AND c2.id       != ?
    ORDER BY c2.created_at DESC
    LIMIT 4
");
$relStmt->execute([(int)$car['dealer_id'], (int)$car['id']]);
// SPEED (30 Nov 2026): the first desk to list each related car, looked up for these 4 cars only.
require_once __DIR__ . '/../../includes/listing-helpers.php';
$relatedCars = array_map(static function (array $c): array {
    $c['rel_desk_slug']     = $c['desk_slug'];
    $c['rel_tracking_code'] = $c['desk_tracking_code'];
    return $c;
}, sdAttachFirstDesks($pdo, $relStmt->fetchAll()));

// ── Dealer stats ───────────────────────────────────────────────
// SPEED: two counts, not a cars × leads join (which grew with both).
$statsStmt = $pdo->prepare("
    SELECT
        (SELECT COUNT(*) FROM cars  WHERE dealer_id = :d1 AND status = 'active') AS active_listings,
        (SELECT COUNT(*) FROM leads WHERE dealer_id = :d2)                       AS total_leads
");
$statsStmt->execute([':d1' => (int)$car['dealer_id'], ':d2' => (int)$car['dealer_id']]);
$dealerStats = $statsStmt->fetch();

// ── Desk stats ─────────────────────────────────────────────────
if (!$isPlatformCar) {
    // Dec 2026: the desk's enquiry and closed-deal counts are no longer shown (Sfiso, as on the desk page).
    $deskStatsStmt = $pdo->prepare("
        SELECT
            (SELECT COUNT(*) FROM broker_inventory WHERE salesdesk_id = :s1)                AS cars_on_desk,
            (SELECT COUNT(*) FROM broker_inventory bi JOIN cars c4 ON c4.id = bi.car_id AND c4.status = 'active'
              WHERE bi.salesdesk_id = :s2)                                                  AS active_cars
    ");
    $sid = (int)$deskRow['salesdesk_id'];
    $deskStatsStmt->execute([':s1' => $sid, ':s2' => $sid]);
    $deskStats = $deskStatsStmt->fetch();
} else {
    // No desk on the platform branch — the SalesDesk info card is
    // hidden entirely for platform cars in the markup below.
    $deskStats = ['active_cars' => 0];
}


// ── SEO-5: platform page steps aside when a desk carries the car ──
// Desks own their organic traffic. /cars-for-sale/car/{slug}/ stays
// usable (and still converts as a platform lead), but it's noindex
// whenever at least one live desk lists this car, so it never
// competes with the desks' own /cars-for-sale/{desk}/{car}/ pages.
$platformPageNoindex = false;
if ($isPlatformCar) {
    $onDeskStmt = $pdo->prepare("
        SELECT 1
        FROM broker_inventory bi
        JOIN salesdesks sd ON sd.id = bi.salesdesk_id AND sd.is_active = 1
        JOIN users u       ON u.id  = sd.user_id AND u.status = 'active'
        WHERE bi.car_id = ?
        LIMIT 1
    ");
    $onDeskStmt->execute([(int)$car['id']]);
    $platformPageNoindex = (bool) $onDeskStmt->fetchColumn();
}

// ── Page meta computations ────────────────────────────────────
$images    = json_decode($car['image_urls'] ?? '[]', true) ?: [];
$coverImg  = $images[0] ?? '';

$carNameOnly = "{$car['year']} {$car['make']} {$car['model']}";
$carTitle    = $carNameOnly . ($car['variant'] ? " {$car['variant']}" : '');
$priceDisp   = sdRand((float) $car['price']);
$monthlyEst  = estimateMonthlyPayment((float)$car['price']);
$monthlyDisp = sdRand($monthlyEst) . ' /mo';

$dealerLoc = implode(', ', array_filter([
    $car['dealer_suburb'], $car['dealer_city'], $car['dealer_province'],
]));


// Both already degrade safely when broker_first/last/desk_name are
// null (the ?: 'SD' / ?: $deskRow['desk_name'] fallbacks existed
// already) — but $deskRow['desk_name'] is ALSO null on the platform
// branch now, so brokerDisplayName would end up '' for a platform
// car. Guarded explicitly so the "Listed by / enquiry broker" chip
// (hidden entirely below via $isPlatformCar) never has to render an
// empty string if some other spot in the template reads it directly.
$brokerInitials = strtoupper(
    substr($deskRow['broker_first'] ?? '', 0, 1) .
    substr($deskRow['broker_last']  ?? '', 0, 1)
) ?: 'SD';
$brokerDisplayName = $isPlatformCar
    ? 'SalesDesk'
    : (trim(($deskRow['broker_first'] ?? '') . ' ' . ($deskRow['broker_last'] ?? '')) ?: $deskRow['desk_name']);

$conditionLabel = sdTaxConditionLabel($car['condition_type'] ?? null);   // includes/vehicle_taxonomy.php

// Canonical URL always uses desk slug in path (no ?ref=)
$siteUrl      = defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za';
$canonicalUrl = $isPlatformCar
    ? "{$siteUrl}/cars-for-sale/car/{$carSlug}/"
    : "{$siteUrl}/cars-for-sale/{$deskSlug}/{$carSlug}/";

// Share URL: canonical + tracking code if available
$shareUrl   = $activeTrackingCode
    ? "{$canonicalUrl}?ref={$activeTrackingCode}"
    : $canonicalUrl;
$shareTitle = "{$carTitle} — {$priceDisp}";

// ── SEO / OG ──────────────────────────────────────────────────
// SEO-1: desk pages → "{car} — {price} | {Desk} | SalesDesk" (Dec 2026: no organisation),
// suffixes dropped from the right when long. Platform pages unchanged.
$deskHasRealName = !$isPlatformCar && sdDeskHasRealName($deskRow['desk_name']);
$pageTitle = $isPlatformCar
    ? "{$carTitle} — {$priceDisp} | SalesDesk"
    : sdSeoTitle("{$carTitle} — {$priceDisp}", [
        $deskHasRealName ? $deskRow['desk_name'] : '',
        'SalesDesk',
    ], 70);
$ogTitle       = $shareTitle;
$carPlace      = implode(', ', array_filter([$car['dealer_city'], $car['dealer_province']]));
$sellerLabel   = $isPlatformCar
    ? 'SalesDesk'
    : $deskRow['desk_name'];
$ogDescription = mb_strimwidth(
    "{$carTitle} for sale" . ($carPlace ? " in {$carPlace}" : '')
    . " · {$priceDisp}"
    . ($car['mileage'] ? ' · ' . number_format((int)$car['mileage'], 0, '.', ' ') . ' km' : '')
    . ". {$conditionLabel}. Listed by {$sellerLabel}. Enquire on SalesDesk.",
    0, 160, '…'
);
$ogImage = $coverImg;
$metaRobotsNoindex = $platformPageNoindex;

$showBreadcrumb = true;
$breadcrumbBack = true;   // "Back" before "Home" (30 Nov 2026)
// SEO-3: desk pages → Find a SalesDesk › {Org | Independent brokers} › {Desk} › {car}
$breadcrumbs = $isPlatformCar
    ? [
        ['Cars for sale', '/cars-for-sale/'],
        [$car['make'],   '/cars-for-sale/?make=' . urlencode($car['make'])],
        ["{$carTitle}",  null],
    ]
    : [
        ['Find a SalesDesk', '/desks/'],
        [$deskRow['desk_name'], '/' . rawurlencode($deskRow['desk_slug']) . '/'],
        ["{$carTitle}", null],
    ];

$isAvailable = ($car['status'] === 'active');

// ── VIN — mask for public display; only the last 6 characters shown ──
// UX-3: full VIN is still stored/available to the dealer & broker, but a
// public listing has no reason to expose the full number.
$vinDisplay = null;
if (!empty($car['vin'])) {
    $vinLen     = strlen($car['vin']);
    $vinDisplay = $vinLen > 6
        ? str_repeat('•', $vinLen - 6) . substr($car['vin'], -6)
        : $car['vin'];
}

// ── Warranty / service-plan expiry formatting ─────────────────
function sd_format_expiry(?string $date, ?int $km): string
{
    $parts = [];
    if ($date) $parts[] = date('M Y', strtotime($date));
    if ($km)   $parts[] = number_format($km, 0, '.', ' ') . ' km';
    if (!$parts) return '—';
    return implode(' or ', $parts) . (count($parts) > 1 ? ' — whichever comes first' : '');
}
$warrantyDisplay    = sd_format_expiry($car['warranty_expiry_date'] ?? null, $car['warranty_expiry_km'] ?? null);
$servicePlanDisplay = sd_format_expiry($car['service_plan_expiry_date'] ?? null, $car['service_plan_expiry_km'] ?? null);

$warrantyTypeLabel = match($car['warranty_type'] ?? 'none') {
    'manufacturer' => "Manufacturer warranty",
    'extended'     => "Extended warranty",
    'dealer'       => "Dealer warranty",
    default        => "No warranty",
};

$serviceHistoryLabel = match($car['service_history'] ?? 'unknown') {
    'full'    => 'Full service history',
    'partial' => 'Partial service history',
    'none'    => 'No service history',
    default   => 'Service history unknown',
};

// ── CSRF token ────────────────────────────────────────────────
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION[CSRF_TOKEN_NAME])) {
    $_SESSION[CSRF_TOKEN_NAME] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION[CSRF_TOKEN_NAME];
// 0070: a buyer signed in to My SalesDesk gets the enquiry form filled in (no code needed with their own email).
require_once __DIR__ . '/../../includes/buyer_accounts.php';
$enqBuyer = empty($_SESSION['user_id']) ? sdBuyerCurrent() : null;
// 0073 (private sellers, phase 3): buyers message a private seller in My SalesDesk (numbers shared only by choice),
// can report the car, and see "was R ..." for 30 days after the seller lowers the price.
$privTalk = $privWas = $privThread = null;
$privMine = false;
if ($isPrivate && sdPrivatePhase3Ready()) {
    require_once __DIR__ . '/../../includes/private_messages.php';
    require_once __DIR__ . '/../../includes/private_tools.php';
    $privTalk   = true;
    $privWas    = sdPrivateWasPriceForCar((int) $car['id'], (float) $car['price']);
    $privMine   = $enqBuyer && (int) $enqBuyer['id'] === (int) ($privSeller['account_id'] ?? 0);
    $privThread = $enqBuyer && !$privMine ? sdPrivateThreadForBuyerCar((int) $enqBuyer['id'], (int) $car['id']) : null;
}
$privReported = $privTalk && isset($_GET['reported']);
$privFlash    = $privTalk && $enqBuyer ? (string) ($_SESSION['flash_error'] ?? '') : '';
if ($privFlash !== '') {
    unset($_SESSION['flash_error']);
}
// The sign-up sheet's small print names the broker whose desk this car page belongs to (lock at sign-up).
if (!$isPlatformCar && !empty($deskRow['salesdesk_id'])) {
    $buyerSignupDesk = ['id' => (int) $deskRow['salesdesk_id'], 'name' => (string) ($deskRow['desk_name'] ?? ''), 'slug' => $deskSlug,
                        'broker_id' => (int) sdMemDeskOwner((int) $deskRow['salesdesk_id'])];
}
// 0081: the broker who brought this buyer, when that isn't the desk on the page (the enquiry goes to them, so the consent
// line names them), or the desk to ask about when this browser doesn't say. Not on another broker's paid listing.
$sentByDesk   = null;
$broughtBy    = null;
if (!$isPrivate && sdMemReady()) {
    $pageDeskId = !$isPlatformCar ? (int) $deskRow['salesdesk_id'] : 0;
    require_once __DIR__ . '/../../includes/client_locks.php';
    if (!sdDeskPaidListing($pdo, $pageDeskId, (int) $car['id'])) {
        $broughtBy  = sdMemDeskForPage($buyerSignupDesk ?? null);
        $broughtBy  = $broughtBy && (int) $broughtBy['id'] !== $pageDeskId ? $broughtBy : null;
        $sentByDesk = $broughtBy === null && ($isPlatformCar || !sdMemPageArrival()) ? sdMemGuess($visitor) : null;
        $sentByDesk = $sentByDesk && (int) $sentByDesk['id'] !== $pageDeskId ? $sentByDesk : null;
    }
}

// ── Structured data (SEO-1, extended) ──────────────────────────
// ENHANCEMENT to the existing SEO-1 implementation: added `image`
// (was missing entirely — Google explicitly wants this for vehicle/
// product-style rich results), `brand` (in addition to the existing
// `manufacturer`, both are valid schema.org properties and different
// crawlers weight them differently), `bodyType`, `driveWheelConfiguration`,
// `itemCondition`, and a `seller.address` on the offer using the same
// dealer location fields $dealerLoc above already assembles. VIN is
// deliberately NOT included — it's masked for public display
// ($vinDisplay, computed below) and the masked/bulleted form would be
// meaningless (and slightly odd-looking) inside structured data.
$conditionSchemaMap = [
    'new'  => 'https://schema.org/NewCondition',
    'demo' => 'https://schema.org/RefurbishedCondition',
    'used' => 'https://schema.org/UsedCondition',
];

$vehicleJsonLd = [
    '@context'          => 'https://schema.org',
    '@type'             => 'Vehicle',
    'name'              => $carTitle,
    'image'             => !empty($images) ? array_values($images) : null,
    'vehicleModelDate'  => (string)$car['year'],
    'manufacturer'      => $car['make'],
    'brand'             => ['@type' => 'Brand', 'name' => $car['make']],
    'model'             => $car['model'],
    'bodyType'          => $car['body_type'] ?: null,
    'driveWheelConfiguration' => $car['drivetrain'] ?: null,
    'itemCondition'     => $conditionSchemaMap[$car['condition_type']] ?? null,
    'mileageFromOdometer' => $car['mileage'] ? [
        '@type' => 'QuantitativeValue',
        'value' => (int)$car['mileage'],
        'unitCode' => 'KMT',
    ] : null,
    'vehicleTransmission' => $car['transmission'] ?: null,
    'fuelType'            => $car['fuel_type'] ?: null,
    'color'               => $car['colour'] ?: null,
    'offers' => [
        '@type'         => 'Offer',
        'price'         => (float)$car['price'],
        'priceCurrency' => 'ZAR',
        'availability'  => $isAvailable ? 'https://schema.org/InStock' : 'https://schema.org/SoldOut',
        'url'           => $canonicalUrl,
        'seller'        => $isPrivate ? ['@type' => 'Person', 'name' => $privSeller['name']] : [
            '@type' => 'AutoDealer',
            'name'  => $car['dealer_name'],
        ],
        'availableAtOrFrom' => $dealerLoc ? [
            '@type'   => 'Place',
            'address' => [
                '@type'           => 'PostalAddress',
                'addressLocality' => $car['dealer_city'] ?? '',
                'addressRegion'   => $car['dealer_province'] ?? '',
                'addressCountry'  => 'ZA',
            ],
        ] : null,
    ],
];
$vehicleJsonLd['offers'] = array_filter($vehicleJsonLd['offers'], fn($v) => $v !== null);
$vehicleJsonLd = array_filter($vehicleJsonLd, fn($v) => $v !== null);

// ── v4 view-model ──────────────────────────────────────────────
require_once __DIR__ . '/../../views/partials/vehicle-card.php';

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$mileageDisp = $car['mileage'] !== null && $car['mileage'] !== ''
    ? number_format((int) $car['mileage'], 0, '.', ' ') . ' km' : null;

// Phase 3 (Sfiso, 30 Nov 2026): WhatsApp enquiries are saved as leads first, then open WhatsApp to the sales exec
// who works the car, or the dealer; never the broker. The number isn't in the page: the lead API returns the link.
$waContact = $isAvailable && !$isPrivate ? sdEnquiryWhatsAppContact((int) $car['id']) : null;   // 0071: private cars: no WhatsApp
$waWho     = $waContact === null ? '' : (
    $waContact['role'] === 'exec'
        ? trim(($waContact['first_name'] !== '' ? $waContact['first_name'] . ', ' : '') . 'sales executive at ' . $car['dealer_name'])
        : trim(($waContact['first_name'] !== '' ? $waContact['first_name'] . ' at ' : '') . $car['dealer_name'])
);

$sellerName = $isPrivate ? $privSeller['name'] : ($isPlatformCar ? $car['dealer_name'] : $deskRow['desk_name']);

// Key spec tiles (first 8 that have data)
$keyTiles = array_values(array_filter([
    $mileageDisp               ? ['fa-road',              'Mileage',      $mileageDisp] : null,
    ['fa-calendar',            'Year',         (string) $car['year']],
    $car['transmission']       ? ['fa-gear',              'Transmission', $car['transmission']] : null,
    $car['fuel_type']          ? [sdFuelIconClass($car['fuel_type']), 'Fuel', $car['fuel_type']] : null,
    $car['body_type']          ? ['fa-car-side',          'Body',         $car['body_type']] : null,
    $car['drivetrain']         ? ['fa-circle-nodes',      'Drivetrain',   $car['drivetrain']] : null,
    $car['engine_capacity_cc'] ? ['fa-gauge-high',        'Engine',       number_format((int) $car['engine_capacity_cc'] / 1000, 1) . ' L'] : null,
    $car['power_kw']           ? ['fa-bolt',              'Power',        (int) $car['power_kw'] . ' kW'] : null,
    $car['fuel_consumption_l100km'] ? ['fa-gas-pump',     'Consumption',  $car['fuel_consumption_l100km'] . ' L/100km'] : null,
    $car['seats']              ? ['fa-users',             'Seats',        (int) $car['seats']] : null,
    $car['colour']             ? ['fa-palette',           'Colour',       $car['colour']] : null,
]));
$keyTiles = array_slice($keyTiles, 0, 8);

// Highlights
$highlights = array_values(array_filter([
    $car['dealer_verification'] === 'verified' ? ['fa-circle-check', 'Verified dealer', 'good'] : null,
    ($car['service_history'] ?? '') === 'full' ? ['fa-file-circle-check', 'Full service history', 'good'] : null,
    !empty($car['has_service_book'])           ? ['fa-book', 'Service book', 'good'] : null,
    ($car['warranty_type'] ?? 'none') !== 'none' ? ['fa-shield-halved', $warrantyTypeLabel . ($car['warranty_expiry_date'] ? ' to ' . date('M Y', strtotime($car['warranty_expiry_date'])) : ''), 'good'] : null,
    $servicePlanDisplay !== '—'                ? ['fa-screwdriver-wrench', 'Service plan', 'good'] : null,
    $car['previous_owners'] !== null && (int) $car['previous_owners'] <= 1 && $car['condition_type'] !== 'new'
                                               ? ['fa-user', (int) $car['previous_owners'] === 0 ? 'No previous owners' : 'One previous owner', 'good'] : null,
    !empty($car['is_written_off'])             ? ['fa-triangle-exclamation', 'Insurance write-off', 'warn'] : null,
]));

// Spec rows (full table)
$specs = array_filter([
    ['Make',             $car['make']],
    ['Model',            $car['model']],
    ['Variant',          $car['variant'] ?: null],
    ['Year',             $car['year']],
    ['Condition',        $conditionLabel],
    ['Mileage',          $mileageDisp],
    ['Body type',        $car['body_type'] ?: null],
    ['Exterior colour',  $car['colour'] ?: null],
    ['Interior colour',  $car['interior_colour'] ?: null],
    ['Doors',            $car['doors'] ?: null],
    ['Seats',            $car['seats'] ?: null],
    ['Transmission',     $car['transmission'] ?: null],
    ['Gears',            $car['gears'] ?: null],
    ['Fuel type',        $car['fuel_type'] ?: null],
    ['Drivetrain',       $car['drivetrain'] ?: null],
    ['Engine capacity',  $car['engine_capacity_cc'] ? number_format((int) $car['engine_capacity_cc']) . ' cc' : null],
    ['Cylinders',        $car['cylinders'] ?: null],
    ['Induction',        $car['induction'] ? ucwords(str_replace('_', ' ', $car['induction'])) : null],
    ['Power',            $car['power_kw'] ? (int) $car['power_kw'] . ' kW' : null],
    ['Torque',           $car['torque_nm'] ? (int) $car['torque_nm'] . ' Nm' : null],
    ['Fuel consumption', $car['fuel_consumption_l100km'] ? $car['fuel_consumption_l100km'] . ' L/100km' : null],
    ['CO₂ emissions',    $car['co2_emissions_gkm'] ? (int) $car['co2_emissions_gkm'] . ' g/km' : null],
    ['VAT',              $isPrivate ? null : ($car['vat_inclusive'] ? 'VAT inclusive' : 'Second-hand goods scheme (margin VAT)')],
], fn($row) => $row[1] !== null && $row[1] !== '');

// Phase 3: how the price compares with similar cars on SalesDesk (null when there aren't enough of them).
$priceCtx = $isAvailable ? sdPriceContext($car) : null;
$sectionNav = array_filter([
    'overview' => 'Overview',
    'price'    => $priceCtx ? 'Price' : null,
    'specs'    => 'Specs',
    'features' => 'Features',
    'history'  => 'History',
    'finance'  => 'Finance',
    'seller'   => $isPrivate ? 'Sold by' : 'Seller',
]);

$galleryImages = array_values(array_filter($images, 'is_string'));
if ($galleryImages) {
    sdPreconnectFor($galleryImages[0]);   // the hero photo's host, connected early
}
$wishIds       = array_map('intval', getWishlistCarIds((int) $visitor['id']));

$assetVersion         = $assetVersion ?? date('Ymd');
require_once __DIR__ . '/../../includes/assets.php';   // CACHE-2: content-hash URLs, never a date
$extraCss             = ($coverImg ? '<link rel="preload" as="image" href="' . $e($coverImg) . '">' . "\n" : '')   // the cover photo first
                      . sdCssBundle('car', ['/assets/css/finance-estimator.css', '/assets/css/car-detail.css']) . "\n";   // one file (Dec 2026 audit)
$extraJs              = $isPrivate ? ['/assets/js/car-detail.js', '/assets/js/private-enquiry.js'] : ['/assets/js/car-detail.js'];   // phase 6: gallery, enquiry form, sticky bar, section nav (out of public.js)
$deskVisitId          = !$isPlatformCar ? (int) $deskRow['salesdesk_id'] : 0;   // 0053: a desk's car page counts towards its visitors
// 0074 Analytics: the view goes to the desk that would get the enquiry (a valid ?ref=, else the desk in the address).
$carViewId            = !$isPrivate && $isAvailable ? (int) $car['id'] : 0;
$carViewDesk          = (int) ($refRow['ref_desk_id'] ?? $deskRow['salesdesk_id'] ?? 0);
$includeBrowseCss     = false;
$bodyClass            = 'cd-page';

ob_start();
?>

<script type="application/ld+json">
<?= json_encode($vehicleJsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>
</script>

<div class="cd sd-container">

  <?php if (!$isAvailable): ?>
  <div class="pub-alert pub-alert--warn cd-banner" role="status">
    <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
    <span>This listing is currently <strong><?= $e($car['status']) ?></strong> — enquiries are paused.
      <a href="/cars-for-sale/?make=<?= urlencode($car['make']) ?>">See similar <?= $e($car['make']) ?> cars</a></span>
  </div>
  <?php endif; ?>

  <?php if (!empty($car['is_written_off'])): ?>
  <div class="pub-alert pub-alert--error cd-banner" role="note">
    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
    <span><strong>Insurance write-off disclosed.</strong> This vehicle was previously declared a write-off — see <a href="#history">History</a> before you proceed.</span>
  </div>
  <?php endif; ?>

  <!-- ══════════ HEADER ══════════ -->
  <header class="cd-head">
    <div class="cd-head__main">
      <div class="cd-head__tags">
        <span class="pub-badge <?= $car['condition_type'] === 'new' ? 'pub-badge-desk' : '' ?>"><?= $e($conditionLabel) ?></span>
        <?php if ($isAvailable): ?>
        <span class="pub-badge pub-badge-avail"><i class="fa-solid fa-circle" aria-hidden="true"></i> Available</span>
        <?php else: ?>
        <span class="pub-badge pub-badge-<?= $e($car['status']) ?>"><?= $e(ucfirst($car['status'])) ?></span>
        <?php endif; ?>
        <?php if ($isPrivate): ?>
        <span class="pub-badge"><i class="fa-solid fa-user" aria-hidden="true"></i> Private seller</span>
        <?php elseif ($car['dealer_verification'] === 'verified'): ?>
        <span class="pub-badge pub-badge-verified"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Verified dealer</span>
        <?php endif; ?>
      </div>

      <h1 class="cd-head__title">
        <?= $e($carNameOnly) ?>
        <?php if ($car['variant']): ?><span class="cd-head__variant"><?= $e($car['variant']) ?></span><?php endif; ?>
      </h1>

      <ul class="cd-head__facts">
        <?php if ($mileageDisp): ?><li><i class="fa-solid fa-road" aria-hidden="true"></i><?= $e($mileageDisp) ?></li><?php endif; ?>
        <?php if ($car['transmission']): ?><li><i class="fa-solid fa-gear" aria-hidden="true"></i><?= $e($car['transmission']) ?></li><?php endif; ?>
        <?php if ($car['fuel_type']): ?><li><i class="fa-solid <?= sdFuelIconClass($car['fuel_type']) ?>" aria-hidden="true"></i><?= $e($car['fuel_type']) ?></li><?php endif; ?>
        <?php if ($dealerLoc): ?><li><i class="fa-solid fa-location-dot" aria-hidden="true"></i><?= $e($dealerLoc) ?></li><?php endif; ?>
      </ul>

      <div class="cd-head__price">
        <strong><?= $e(sdRand((float) $car['price'])) ?></strong>
        <?php if ($privWas): ?><s class="cd-was">was <?= $e(sdRand($privWas)) ?></s><?php endif; ?>
        <a href="#finance">est. <span data-fin-mirror><?= $e(sdRand(round($monthlyEst))) ?></span> p/m</a>
      </div>
    </div>

    <div class="cd-head__actions">
      <button class="pub-btn pub-btn-ghost pub-btn-sm cd-save" type="button"
              data-wishlist="<?= (int) $car['id'] ?>" aria-pressed="<?= $isWishlisted ? 'true' : 'false' ?>"
              aria-label="<?= $isWishlisted ? 'Remove ' . $e($carNameOnly) . ' from saved cars' : 'Save ' . $e($carNameOnly) ?>">
        <i class="fa-<?= $isWishlisted ? 'solid' : 'regular' ?> fa-heart" aria-hidden="true"></i>
        <span data-wishlist-label><?= $isWishlisted ? 'Saved' : 'Save' ?></span>
      </button>
      <?php if ($isAvailable): ?>
      <button class="pub-btn pub-btn-ghost pub-btn-sm cd-compare" type="button" data-compare="<?= (int) $car['id'] ?>"
              data-compare-desk="<?= $isPlatformCar ? '' : $e($deskSlug) ?>" aria-pressed="false" aria-label="Compare <?= $e($carNameOnly) ?>">
        <i class="fa-solid fa-scale-balanced" aria-hidden="true"></i> <span data-compare-label>Compare</span>
      </button>
      <?php endif; ?>
      <button class="pub-btn pub-btn-ghost pub-btn-sm" type="button" data-share-open>
        <i class="fa-solid fa-arrow-up-from-bracket" aria-hidden="true"></i> Share
      </button>
    </div>
  </header>

  <!-- ══════════ GALLERY ══════════ -->
  <section class="cd-gallery<?= count($galleryImages) <= 1 ? ' cd-gallery--single' : '' ?>" aria-label="Photos"
           data-lightbox-images="<?= $e(json_encode($galleryImages, JSON_UNESCAPED_SLASHES)) ?>"
           data-lightbox-title="<?= $e($carTitle) ?>"
           data-carousel>
    <?php if ($galleryImages): ?>
    <div class="cd-gallery__track" data-carousel-track>
      <?php foreach ($galleryImages as $i => $src): ?>
      <button class="cd-gallery__item cd-gallery__item--<?= $i ?>" type="button" data-lightbox-open="<?= $i ?>"
              aria-label="Open photo <?= $i + 1 ?> of <?= count($galleryImages) ?>">
        <img src="<?= $e($src) ?>" alt="<?= $e($carTitle) ?> — photo <?= $i + 1 ?>"
             width="1200" height="800" decoding="async"
             loading="<?= $i === 0 ? 'eager' : 'lazy' ?>" <?= $i === 0 ? 'fetchpriority="high"' : '' ?>>
        <?php if ($i === 4 && count($galleryImages) > 5): ?>
        <span class="cd-gallery__more">+<?= count($galleryImages) - 5 ?> photos</span>
        <?php endif; ?>
      </button>
      <?php endforeach; ?>
    </div>
    <?php if (count($galleryImages) > 1): ?>
    <span class="cd-gallery__count" data-carousel-count aria-hidden="true">1 / <?= count($galleryImages) ?></span>
    <button class="pub-btn pub-btn-ghost pub-btn-sm cd-gallery__all" type="button" data-lightbox-open="0">
      <i class="fa-solid fa-images" aria-hidden="true"></i> All <?= count($galleryImages) ?> photos
    </button>
    <?php endif; ?>
    <?php else: ?>
    <div class="cd-gallery__empty"><i class="fa-solid fa-car-side" aria-hidden="true"></i><span>Photos coming soon</span></div>
    <?php endif; ?>
  </section>

  <div class="cd-layout">

    <!-- ══════════ MAIN ══════════ -->
    <div class="cd-main">

      <nav class="cd-subnav" aria-label="On this page" data-scrollspy>
        <?php foreach ($sectionNav as $id => $label): ?>
        <a href="#<?= $id ?>"><?= $label ?><?php if ($id === 'features' && $totalFeatureCount): ?> <span><?= $totalFeatureCount ?></span><?php endif; ?></a>
        <?php endforeach; ?>
      </nav>

      <!-- Overview -->
      <section class="cd-card" id="overview" aria-labelledby="cdOverviewTitle">
        <h2 class="cd-card__title" id="cdOverviewTitle">Overview</h2>

        <div class="cd-tiles">
          <?php foreach ($keyTiles as [$icon, $label, $value]): ?>
          <div class="cd-tile">
            <i class="fa-solid <?= $e($icon) ?>" aria-hidden="true"></i>
            <span class="cd-tile__label"><?= $e($label) ?></span>
            <span class="cd-tile__value"><?= $e($value) ?></span>
          </div>
          <?php endforeach; ?>
        </div>

        <?php if ($highlights): ?>
        <ul class="cd-highlights" aria-label="Highlights">
          <?php foreach ($highlights as [$icon, $label, $tone]): ?>
          <li class="cd-highlight cd-highlight--<?= $tone ?>"><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i><?= $e($label) ?></li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <?php if ($car['description']): ?>
        <div class="cd-desc">
          <h3 class="cd-card__subtitle">Seller’s description</h3>
          <div class="cd-desc__text is-clamped" id="descText" data-clamp><?= nl2br($e($car['description'])) ?></div>
          <button class="pub-link cd-desc__toggle" type="button" data-clamp-toggle="descText" aria-expanded="false" aria-controls="descText">
            <span>Read more</span> <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
          </button>
        </div>
        <?php endif; ?>
      </section>

      <?php if ($priceCtx): ?>
      <!-- Price context (phase 3): only with enough similar cars; "Good price" only when clearly under them -->
      <section class="cd-card cd-price" id="price" aria-labelledby="cdPriceTitle">
        <h2 class="cd-card__title" id="cdPriceTitle">How the price compares</h2>
        <?php if ($priceCtx['good']): ?>
        <p class="cd-price__verdict"><span class="cd-price__badge"><i class="fa-solid fa-tag" aria-hidden="true"></i> Good price</span>
          <?= $e(sdRand($priceCtx['below'])) ?> under the middle price of <?= (int) $priceCtx['count'] ?> similar cars on SalesDesk.</p>
        <?php else: ?>
        <p class="cd-price__verdict"><?= (int) $priceCtx['count'] ?> similar cars on SalesDesk are priced from
          <strong><?= $e(sdRand($priceCtx['min'])) ?></strong> to <strong><?= $e(sdRand($priceCtx['max'])) ?></strong>.</p>
        <?php endif; ?>

        <div class="cd-price__scale" aria-hidden="true">
          <span class="cd-price__track"></span>
          <span class="cd-price__mid cd-price__at--<?= (int) (round($priceCtx['median_pos'] / 5) * 5) ?>"></span>
          <span class="cd-price__marker cd-price__at--<?= (int) (round($priceCtx['position'] / 5) * 5) ?><?= $priceCtx['good'] ? ' is-good' : '' ?>">
            <span class="cd-price__marker-label">This car</span>
          </span>
        </div>
        <div class="cd-price__ends">
          <span><?= $e(sdRand(min($priceCtx['min'], $priceCtx['price']))) ?></span>
          <span>Middle <?= $e(sdRand($priceCtx['median'])) ?></span>
          <span><?= $e(sdRand(max($priceCtx['max'], $priceCtx['price']))) ?></span>
        </div>
        <p class="sr-only">This car is <?= $e(sdRand($priceCtx['price'])) ?>; the middle price of the similar cars is <?= $e(sdRand($priceCtx['median'])) ?>.</p>

        <h3 class="cd-card__subtitle">The most similar cars</h3>
        <ul class="cd-price__list">
          <?php foreach ($priceCtx['cars'] as $pc): ?>
          <li><a href="<?= $e($pc['url']) ?>">
            <span class="cd-price__car"><?= $e($pc['year'] . ' ' . $pc['model'] . ($pc['variant'] ? ' ' . $pc['variant'] : '')) ?></span>
            <span class="cd-price__km"><?= $pc['mileage'] !== null ? $e(number_format((int) $pc['mileage'], 0, '.', ' ') . ' km') : '' ?></span>
            <span class="cd-price__amt"><?= $e(sdRand((float) $pc['price'])) ?></span>
          </a></li>
          <?php endforeach; ?>
        </ul>
        <p class="cd-price__basis">Similar means: <?= $e($priceCtx['basis']) ?>. Prices are what these cars are listed for on
          SalesDesk today, not a valuation.</p>
      </section>
      <?php endif; ?>

      <!-- Specs -->
      <section class="cd-card" id="specs" aria-labelledby="cdSpecsTitle">
        <h2 class="cd-card__title" id="cdSpecsTitle">Specifications</h2>
        <dl class="cd-specs">
          <?php foreach ($specs as [$k, $v]): ?>
          <div class="cd-specs__row"><dt><?= $e($k) ?></dt><dd><?= $e($v) ?></dd></div>
          <?php endforeach; ?>
        </dl>
      </section>

      <!-- Features -->
      <section class="cd-card" id="features" aria-labelledby="cdFeatTitle">
        <h2 class="cd-card__title" id="cdFeatTitle">Features <?php if ($totalFeatureCount): ?><span class="cd-card__count"><?= $totalFeatureCount ?></span><?php endif; ?></h2>
        <?php if ($totalFeatureCount): ?>
        <div class="cd-feats">
          <?php foreach ($featuresByCategory as $category => $items): ?>
          <div class="cd-feat-group">
            <h3 class="cd-feat-group__title">
              <i class="fa-solid <?= $e($categoryIcons[$category] ?? 'fa-tag') ?>" aria-hidden="true"></i>
              <?= $e($category) ?> <span><?= count($items) ?></span>
            </h3>
            <ul class="cd-feat-list">
              <?php foreach ($items as $item): ?>
              <li><i class="fa-solid fa-check" aria-hidden="true"></i><?= $e($item['name']) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
          <?php endforeach; ?>
        </div>
        <?php else: ?>
        <p class="cd-muted-box"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
          The seller hasn’t listed detailed features yet — ask <?= $e($brokerDisplayName) ?> about specific options when you enquire.</p>
        <?php endif; ?>
      </section>

      <!-- History -->
      <section class="cd-card" id="history" aria-labelledby="cdHistTitle">
        <h2 class="cd-card__title" id="cdHistTitle">History &amp; warranty</h2>
        <?php if (!empty($car['is_written_off'])): ?>
        <div class="pub-alert pub-alert--error cd-hist-alert">
          <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
          <span><strong>Insurance write-off disclosed.</strong> Ask the dealer for the full assessment report before proceeding.</span>
        </div>
        <?php endif; ?>
        <dl class="cd-specs">
          <div class="cd-specs__row"><dt>Previous owners</dt><dd><?= $car['previous_owners'] !== null ? (int) $car['previous_owners'] : 'Not disclosed' ?></dd></div>
          <div class="cd-specs__row"><dt>Service history</dt><dd><?= $e($serviceHistoryLabel) ?></dd></div>
          <div class="cd-specs__row"><dt>Service book</dt><dd><?= !empty($car['has_service_book']) ? 'Present' : 'Not available' ?></dd></div>
          <div class="cd-specs__row"><dt>Warranty</dt><dd><?= $e($warrantyTypeLabel) ?></dd></div>
          <?php if (($car['warranty_type'] ?? 'none') !== 'none'): ?>
          <div class="cd-specs__row"><dt>Warranty expires</dt><dd><?= $e($warrantyDisplay) ?></dd></div>
          <?php endif; ?>
          <?php if ($servicePlanDisplay !== '—'): ?>
          <div class="cd-specs__row"><dt>Service plan expires</dt><dd><?= $e($servicePlanDisplay) ?></dd></div>
          <?php endif; ?>
          <?php if ($vinDisplay): ?>
          <div class="cd-specs__row"><dt>VIN</dt><dd class="cd-mono"><?= $e($vinDisplay) ?></dd></div>
          <?php endif; ?>
          <?php if ($car['mm_code']): ?>
          <div class="cd-specs__row"><dt>M&amp;M code</dt><dd class="cd-mono"><?= $e($car['mm_code']) ?></dd></div>
          <?php endif; ?>
        </dl>
        <p class="cd-note"><i class="fa-solid fa-circle-info" aria-hidden="true"></i>
          Ownership, warranty and service details are supplied by the dealer. Always ask for supporting documents before you buy.</p>
      </section>

      <!-- Finance -->
      <section class="cd-card" id="finance" aria-labelledby="cdFinTitle">
        <h2 class="cd-card__title" id="cdFinTitle">Finance estimate</h2>
        <div class="fin" data-finance="repay" data-price="<?= (float) $car['price'] ?>">
          <div class="fin__result">
            <div>
              <div class="fin__label">Estimated monthly repayment</div>
              <div class="fin__monthly"><span data-fin-result><?= $e(sdRand(round($monthlyEst))) ?></span> <small>p/m</small></div>
            </div>
            <div class="fin__meta">
              Loan amount <strong data-fin-loan>—</strong><br>
              Total cost <strong data-fin-total>—</strong>
            </div>
          </div>
          <div class="fin__grid">
            <div class="fin__row">
              <div class="fin__row-head"><label for="finDeposit">Deposit</label><output data-fin-deposit-out for="finDeposit">20%</output></div>
              <input type="range" id="finDeposit" min="0" max="50" step="5" value="20" data-fin-deposit>
            </div>
            <div class="fin__row">
              <div class="fin__row-head"><label for="finBalloon">Balloon payment</label><output data-fin-balloon-out for="finBalloon">None</output></div>
              <input type="range" id="finBalloon" min="0" max="40" step="5" value="0" data-fin-balloon>
            </div>
            <div class="fin__row">
              <div class="fin__row-head"><label for="finRate">Interest rate</label><output data-fin-rate-out for="finRate">13.25%</output></div>
              <input type="range" id="finRate" min="8" max="22" step="0.25" value="13.25" data-fin-rate>
            </div>
            <div class="fin__row">
              <div class="fin__row-head"><span id="finTermLbl">Term</span></div>
              <div class="pub-segment fin__terms" role="radiogroup" aria-labelledby="finTermLbl">
                <?php foreach ([36, 48, 60, 72] as $t): ?>
                <label class="pub-segment__opt"><input type="radio" name="fin_term" value="<?= $t ?>" data-fin-term <?= $t === 60 ? 'checked' : '' ?>><span><?= $t ?> mo</span></label>
                <?php endforeach; ?>
              </div>
            </div>
          </div>
          <p class="fin__note">Indicative only. Your bank sets the final rate based on your credit profile; the dealer can arrange a formal quote.</p>
        </div>
      </section>

      <!-- Seller -->
      <?php if ($isPrivate): ?>
      <section class="cd-card" id="seller" aria-labelledby="cdSellerTitle">
        <h2 class="cd-card__title" id="cdSellerTitle">Sold by</h2>
        <div class="pub-alert pub-alert--warn cd-private-warn" role="note">
          <i class="fa-solid fa-shield-halved" aria-hidden="true"></i>
          <span><strong>Never pay a deposit before you’ve seen the car and its papers.</strong> Meet somewhere public, check that
            the registration papers match the seller’s ID, and pay only by bank transfer once you’re sure.</span>
        </div>
        <div class="cd-sellers">
          <div class="cd-seller">
            <div class="cd-seller__head">
              <span class="cd-avatar"><?= $e(mb_strtoupper(mb_substr($privSeller['name'], 0, 1))) ?></span>
              <span class="cd-seller__id">
                <span class="cd-seller__role">Private seller</span>
                <span class="cd-seller__name"><?= $e($privSeller['name']) ?>, a private seller<?= $privSeller['town'] ? ' in ' . $e($privSeller['town']) : '' ?></span>
              </span>
            </div>
            <ul class="cd-private-checks">
              <li><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Email address confirmed</li>
              <li><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Car checked by SalesDesk</li>
            </ul>
            <?php if ($privTalk): ?>
            <p class="cd-seller__sub">Ask anything in Messages. Neither of you sees the other’s number until you choose to share it.</p>
            <?php else: ?>
            <p class="cd-seller__sub">Enquiries go through SalesDesk. The seller sees your name, number and email, and contacts you.</p>
            <?php endif; ?>
          </div>
        </div>
      </section>
      <?php else: ?>
      <section class="cd-card" id="seller" aria-labelledby="cdSellerTitle">
        <h2 class="cd-card__title" id="cdSellerTitle">Who you’ll deal with</h2>
        <div class="cd-sellers">

          <?php if (!$isPlatformCar): ?>
          <div class="cd-seller">
            <div class="cd-seller__head">
              <span class="cd-avatar">
                <?php if ($deskRow['broker_avatar']): ?>
                <img src="<?= $e($deskRow['broker_avatar']) ?>" alt="" width="52" height="52" loading="lazy">
                <?php else: ?><?= $e($brokerInitials) ?><?php endif; ?>
              </span>
              <span class="cd-seller__id">
                <span class="cd-seller__role">Your SalesDesk broker</span>
                <span class="cd-seller__name"><?= $e($deskRow['desk_name']) ?></span>
                <?php if ($brokerDisplayName !== $deskRow['desk_name']): ?>
                <span class="cd-seller__sub"><?= $e($brokerDisplayName) ?></span>
                <?php endif; ?>
              </span>
            </div>
            <div class="cd-seller__stats">
              <span><strong><?= (int) ($deskStats['active_cars'] ?? 0) ?></strong> listings</span>
            </div>
            <div class="cd-seller__actions">
              <a href="/<?= $e($deskRow['desk_slug']) ?>/" class="pub-btn pub-btn-ghost pub-btn-sm">View desk</a>
            </div>
          </div>
          <?php endif; ?>

          <div class="cd-seller">
            <div class="cd-seller__head">
              <span class="cd-avatar cd-avatar--dealer"><i class="fa-solid fa-building-user" aria-hidden="true"></i></span>
              <span class="cd-seller__id">
                <span class="cd-seller__role">Dealership</span>
                <span class="cd-seller__name"><?= $e($car['dealer_name']) ?>
                  <?php if ($car['dealer_verification'] === 'verified'): ?><i class="fa-solid fa-circle-check cd-verified" role="img" title="Verified dealer" aria-label="Verified dealer"></i><?php endif; ?>
                </span>
                <?php if ($dealerLoc): ?><span class="cd-seller__sub"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?= $e($dealerLoc) ?></span><?php endif; ?>
              </span>
            </div>
            <div class="cd-seller__stats">
              <span><strong><?= (int) ($dealerStats['active_listings'] ?? 0) ?></strong> cars for sale</span>
              <span><strong><?= (int) ($dealerStats['total_leads'] ?? 0) ?></strong> enquiries handled</span>
            </div>
            <div class="cd-seller__actions">
              <a href="/cars-for-sale/?dealer=<?= (int) $car['dealer_id'] ?>" class="pub-btn pub-btn-ghost pub-btn-sm">All cars from this dealer</a>
            </div>
          </div>

        </div>
      </section>
      <?php endif; ?>

    </div><!-- /cd-main -->

    <!-- ══════════ ASIDE: PRICE + ENQUIRY ══════════ -->
    <aside class="cd-aside" aria-label="Price and enquiry">
      <div class="cd-enquiry" id="enquiry">

        <div class="cd-enquiry__price-block">
          <div class="cd-enquiry__price"><?= $e(sdRand((float) $car['price'])) ?><?php if ($privWas): ?> <s class="cd-was">was <?= $e(sdRand($privWas)) ?></s><?php endif; ?></div>
          <a class="cd-enquiry__pm" href="#finance">
            est. <strong data-fin-mirror><?= $e(sdRand(round($monthlyEst))) ?></strong> p/m
            <i class="fa-solid fa-calculator" aria-hidden="true"></i>
          </a>
          <?php if ($priceCtx && $priceCtx['good']): ?>
          <a class="cd-price__badge cd-price__badge--link" href="#price"><i class="fa-solid fa-tag" aria-hidden="true"></i> Good price</a>
          <?php endif; ?>
        </div>

        <div class="cd-enquiry__body">
          <?php if ($isPrivate): ?>
          <div class="cd-enquiry__who">
            <span class="cd-avatar cd-avatar--sm"><?= $e(mb_strtoupper(mb_substr($privSeller['name'], 0, 1))) ?></span>
            <span><span class="cd-enquiry__who-label">Private seller<?= $privSeller['town'] ? ' in ' . $e($privSeller['town']) : '' ?></span><strong>Ask <?= $e($privSeller['name']) ?> about this car</strong></span>
          </div>
          <?php if (!$isAvailable): ?>
          <div class="pub-alert pub-alert--warn">
            <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
            <span>This car is sold.</span>
          </div>
          <a class="pub-btn pub-btn-primary pub-btn-full" href="/cars-for-sale/?make=<?= urlencode($car['make']) ?>">See similar cars</a>
          <?php elseif ($privTalk): ?>
          <?php if ($privFlash !== ''): ?><div class="pub-alert pub-alert--error" role="alert"><span><?= $e($privFlash) ?></span></div><?php endif; ?>
          <?php if ($privMine): ?>
          <p class="cd-msg__hint">This is your car. Buyers’ messages come to My cars.</p>
          <a class="pub-btn pub-btn-primary pub-btn-lg pub-btn-full" href="/account/?tab=cars#car-<?= (int) $privSeller['listing_id'] ?>">Go to My cars</a>
          <?php elseif ($privThread): ?>
          <p class="cd-msg__hint">You’re talking to <?= $e($privSeller['name']) ?> about this car in My SalesDesk.</p>
          <a class="pub-btn pub-btn-primary pub-btn-lg pub-btn-full" href="/account/?tab=messages&amp;t=<?= (int) $privThread['id'] ?>">
            <i class="fa-solid fa-comments" aria-hidden="true"></i> Open your messages<?= (int) $privThread['buyer_unread'] > 0 ? ' (' . (int) $privThread['buyer_unread'] . ' new)' : '' ?>
          </a>
          <?php elseif ($enqBuyer): ?>
          <form class="cd-form" method="post" action="/account/">
            <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrfToken) ?>">
            <input type="hidden" name="do" value="msg_start">
            <input type="hidden" name="car_id" value="<?= (int) $car['id'] ?>">
            <div class="pub-field">
              <label class="pub-form-label" for="pmBody">Message to <?= $e($privSeller['name']) ?></label>
              <textarea class="pub-form-input" id="pmBody" name="body" rows="3" maxlength="<?= SD_PMSG_MAX_LEN ?>" required>Hi <?= $e($privSeller['name']) ?>, is it still available?</textarea>
            </div>
            <button class="pub-btn pub-btn-primary pub-btn-lg pub-btn-full cd-form__submit" type="submit">
              <i class="fa-solid fa-comments" aria-hidden="true"></i> Message the seller
            </button>
            <p class="cd-msg__hint">Neither of you sees the other’s number until you choose to share it. Replies come to My SalesDesk → Messages, and by email.</p>
          </form>
          <?php else: ?>
          <p class="cd-msg__hint">Ask anything in Messages. Neither of you sees the other’s number until you choose to share it.</p>
          <button class="pub-btn pub-btn-primary pub-btn-lg pub-btn-full" type="button" data-buyer-signup data-buyer-signup-title="Sign in to message <?= $e($privSeller['name']) ?>">
            <i class="fa-solid fa-comments" aria-hidden="true"></i> Message the seller
          </button>
          <p class="cd-msg__hint">With a free My SalesDesk account: we email you a code, no password.</p>
          <?php endif; ?>
          <?php else: ?>
          <form class="cd-form" id="privateEnquiryForm" action="/api/private/enquire" method="post" novalidate data-private-enquiry>
            <input type="hidden" name="csrf_token" value="<?= $e($csrfToken) ?>">
            <input type="hidden" name="car_id" value="<?= (int) $car['id'] ?>">
            <p class="pub-alert pub-alert--error cd-enquiry__error" role="alert" hidden data-pe-error></p>
            <div class="pub-field">
              <label class="pub-form-label" for="peName">Your name</label>
              <input class="pub-form-input" type="text" id="peName" name="name" autocomplete="name" required maxlength="120"<?= $enqBuyer && !empty($enqBuyer['first_name']) ? ' value="' . $e($enqBuyer['first_name']) . '"' : '' ?>>
            </div>
            <div class="pub-field">
              <label class="pub-form-label" for="pePhone">Mobile number</label>
              <input class="pub-form-input" type="tel" id="pePhone" name="phone" inputmode="tel" autocomplete="tel" placeholder="082 000 0000" required<?= $enqBuyer && !empty($enqBuyer['phone']) ? ' value="' . $e($enqBuyer['phone']) . '"' : '' ?>>
            </div>
            <div class="pub-field">
              <label class="pub-form-label" for="peEmail">Email <small>(optional)</small></label>
              <input class="pub-form-input" type="email" id="peEmail" name="email" inputmode="email" autocomplete="email"<?= $enqBuyer ? ' value="' . $e($enqBuyer['email']) . '"' : '' ?>>
            </div>
            <div class="pub-field">
              <label class="pub-form-label" for="peMsg">Message</label>
              <textarea class="pub-form-input" id="peMsg" name="message" rows="3" maxlength="1000">Is it still available?</textarea>
            </div>
            <div class="pub-form-consent">
              <input type="checkbox" id="peConsent" name="consent" value="1" required>
              <label for="peConsent">Send my name, number and email to <?= $e($privSeller['name']) ?>, a private person, so they can contact me about this car.
                <a href="/privacy" target="_blank" rel="noopener">Privacy policy</a></label>
            </div>
            <button class="pub-btn pub-btn-primary pub-btn-lg pub-btn-full cd-form__submit" type="submit">
              <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send to <?= $e($privSeller['name']) ?>
            </button>
          </form>
          <div class="cd-success" tabindex="-1" hidden data-pe-success>
            <span class="cd-success__icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
            <h3 class="cd-success__title">Sent to <?= $e($privSeller['name']) ?></h3>
            <p><?= $e($privSeller['name']) ?> has your enquiry and will contact you.<?= $enqBuyer ? ' It’s in My SalesDesk → Enquiries too.' : '' ?></p>
            <a class="pub-link" href="/cars-for-sale/?make=<?= urlencode($car['make']) ?>">Keep browsing <?= $e($car['make']) ?> <i class="fa-solid fa-arrow-right"></i></a>
          </div>
          <?php endif; ?>
          <?php if ($privTalk): ?>
          <ul class="cd-trust">
            <li><i class="fa-solid fa-lock" aria-hidden="true"></i> Messages stay in SalesDesk, between you and the seller</li>
            <li><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Numbers are shared only if you each choose to</li>
          </ul>
          <?php if ($isAvailable && !$privMine): ?>
          <?php if ($privReported): ?>
          <div class="pub-alert pub-alert--success cd-report-done" id="report" role="status"><span><strong>Thanks, we’ll look at it.</strong>
            SalesDesk checks reports within one working day. If the car breaks our rules, it comes off SalesDesk.</span></div>
          <?php elseif ($enqBuyer): ?>
          <details class="cd-report" id="report">
            <summary class="cd-report__toggle"><i class="fa-solid fa-flag" aria-hidden="true"></i> Report this car</summary>
            <form class="cd-report__form" method="post" action="/account/">
              <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrfToken) ?>">
              <input type="hidden" name="do" value="report">
              <input type="hidden" name="car_id" value="<?= (int) $car['id'] ?>">
              <p class="cd-msg__hint">SalesDesk checks every report. The seller isn’t told who reported it.</p>
              <fieldset class="cd-report__reasons">
                <legend class="pub-form-label">What’s wrong?</legend>
                <?php $ri = 0; foreach (SD_PREPORT_REASONS['buyer'] as $rk => $rl): ?>
                <label class="cd-report__reason"><input type="radio" name="reason" value="<?= $e($rk) ?>"<?= $ri++ === 0 ? ' checked' : '' ?>> <?= $e($rl) ?></label>
                <?php endforeach; ?>
              </fieldset>
              <div class="pub-field">
                <label class="pub-form-label" for="rpDetail">More detail <small>(optional)</small></label>
                <textarea class="pub-form-input" id="rpDetail" name="detail" rows="2" maxlength="<?= SD_PREPORT_DETAIL_MAX ?>"></textarea>
              </div>
              <button class="pub-btn pub-btn-ghost pub-btn-full" type="submit">Send report</button>
            </form>
          </details>
          <?php else: ?>
          <button class="cd-report__toggle" type="button" data-buyer-signup data-buyer-signup-title="Sign in to report this car"><i class="fa-solid fa-flag" aria-hidden="true"></i> Report this car</button>
          <?php endif; ?>
          <?php endif; ?>
          <?php else: ?>
          <ul class="cd-trust">
            <li><i class="fa-solid fa-lock" aria-hidden="true"></i> Your details go only to this seller, for this car</li>
            <li><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> The seller’s number is never shown: they contact you</li>
          </ul>
          <?php endif; ?>
          <?php else: ?>
          <div class="cd-enquiry__who">
            <?php if (!$isPlatformCar): ?>
            <span class="cd-avatar cd-avatar--sm">
              <?php if ($deskRow['broker_avatar']): ?><img src="<?= $e($deskRow['broker_avatar']) ?>" alt="" width="36" height="36"><?php else: ?><?= $e($brokerInitials) ?><?php endif; ?>
            </span>
            <span><span class="cd-enquiry__who-label">Enquire with</span><strong><?= $e($deskRow['desk_name']) ?></strong></span>
            <?php else: ?>
            <span class="cd-avatar cd-avatar--sm cd-avatar--dealer"><i class="fa-solid fa-shop" aria-hidden="true"></i></span>
            <span><span class="cd-enquiry__who-label">Goes directly to</span><strong><?= $e($car['dealer_name']) ?></strong></span>
            <?php endif; ?>
          </div>

          <?php if (!$isAvailable): ?>
          <div class="pub-alert pub-alert--warn">
            <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
            <span>This car is <?= $e($car['status']) ?>. Enquiries are paused.</span>
          </div>
          <a class="pub-btn pub-btn-primary pub-btn-full" href="/cars-for-sale/?make=<?= urlencode($car['make']) ?>">See similar cars</a>
          <?php else: ?>

          <div class="pub-alert pub-alert--error cd-enquiry__error" id="enquiryGlobalError" role="alert" hidden>
            <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><span></span>
          </div>

          <form id="enquiryForm" class="cd-form" novalidate>
            <input type="hidden" name="csrf_token"    value="<?= $e($csrfToken) ?>">
            <input type="hidden" name="tracking_code" value="<?= $e((string) $activeTrackingCode) ?>">
            <?php if (!$isPlatformCar): ?>
            <input type="hidden" name="desk_slug"     value="<?= $e($deskSlug) ?>">
            <?php endif; ?>
            <input type="hidden" name="car_slug"      value="<?= $e($carSlug) ?>">
            <input type="hidden" name="channel"       value="form" data-enquiry-channel>

            <p class="cd-form__remembered" data-remembered hidden>
              <i class="fa-solid fa-user-check" aria-hidden="true"></i> Filled in from your last enquiry.
              <button type="button" class="pub-link" data-remembered-clear>Not you? Clear</button>
            </p>

            <div class="cd-form__grid">
              <div class="pub-field">
                <label class="pub-form-label" for="buyer_name">Name</label>
                <input class="pub-form-input" type="text" id="buyer_name" name="buyer_name"
                       autocomplete="name" required aria-describedby="nameError"<?= $enqBuyer && !empty($enqBuyer['first_name']) ? ' value="' . $e($enqBuyer['first_name']) . '"' : '' ?>>
                <div class="pub-form-error" id="nameError"></div>
              </div>
              <div class="pub-field">
                <label class="pub-form-label" for="buyer_phone">Phone</label>
                <input class="pub-form-input" type="tel" id="buyer_phone" name="buyer_phone"
                       inputmode="tel" autocomplete="tel" placeholder="082 000 0000" required aria-describedby="phoneError"<?= $enqBuyer && !empty($enqBuyer['phone']) ? ' value="' . $e($enqBuyer['phone']) . '"' : '' ?>>
                <div class="pub-form-error" id="phoneError"></div>
              </div>
            </div>

            <div class="pub-field">
              <label class="pub-form-label" for="buyer_email">Email <small>(optional)</small></label>
              <input class="pub-form-input" type="email" id="buyer_email" name="buyer_email"
                     autocomplete="email" inputmode="email" aria-describedby="emailError"<?= $enqBuyer ? ' value="' . $e($enqBuyer['email']) . '"' : '' ?>>
              <div class="pub-form-error" id="emailError"></div>
            </div>

            <fieldset class="pub-field cd-form__intent">
              <legend class="pub-form-label">When are you looking to buy? <small>(optional)</small></legend>
              <div class="cd-intent">
                <?php foreach (['within_30d' => 'This month', 'one_to_3mo' => '1–3 months', 'browsing' => 'Just looking'] as $val => $label): ?>
                <label class="cd-intent__opt">
                  <input type="radio" name="buyer_intent" value="<?= $val ?>">
                  <span><?= $label ?></span>
                </label>
                <?php endforeach; ?>
              </div>
            </fieldset>

            <details class="cd-form__msg">
              <summary><i class="fa-solid fa-plus" aria-hidden="true"></i> Add a message</summary>
              <label class="sr-only" for="buyer_message">Message</label>
              <textarea class="pub-form-input" id="buyer_message" name="buyer_message" rows="3"
                        placeholder="Is it still available? Can I book a test drive on Saturday?"></textarea>
            </details>

            <?php if ($sentByDesk): $sentById = 'enqSentBy'; $sentByWhat = 'enquire'; include __DIR__ . '/../../views/partials/sent-by.php'; endif; ?>

            <div class="pub-form-consent">
              <input type="checkbox" id="consent_given" name="consent_given" value="1" aria-describedby="consentError">
              <label for="consent_given">
                Share my details with the dealer<?= $broughtBy ? ' and ' . $e($broughtBy['name']) . ', the broker who sent you,' : ($isPlatformCar ? '' : ' and listing broker') ?> for this car.
                <a href="/privacy" target="_blank" rel="noopener">Privacy policy</a>
              </label>
            </div>
            <div class="pub-form-error" id="consentError"></div>

            <label class="cd-form__remember">
              <input type="checkbox" name="remember_me" value="1" checked data-remember-me>
              <span>Remember my details on this device</span>
            </label>

            <div class="cd-form__actions<?= $waContact ? ' has-wa' : '' ?>">
              <?php if ($waContact): ?>
              <button class="pub-btn pub-btn-whatsapp pub-btn-lg pub-btn-full cd-form__wa" type="submit" data-channel="whatsapp">
                <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Chat on WhatsApp
              </button>
              <?php endif; ?>
              <button class="pub-btn pub-btn-primary pub-btn-lg pub-btn-full cd-form__submit" id="enquirySubmit" type="submit" data-channel="form">
                <i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send enquiry
              </button>
            </div>
            <?php if ($waContact): ?>
            <p class="cd-form__wa-note">WhatsApp: your enquiry is saved first, then WhatsApp opens to <?= $e($waWho) ?>.</p>
            <?php endif; ?>
          </form>

          <div class="cd-success" id="enquirySuccess" tabindex="-1" hidden>
            <span class="cd-success__icon"><i class="fa-solid fa-check" aria-hidden="true"></i></span>
            <h3 class="cd-success__title">Enquiry sent</h3>
            <p data-success-form><?= $e($brokerDisplayName === 'SalesDesk' ? $car['dealer_name'] : $brokerDisplayName) ?> will contact you shortly. If you gave your email, a confirmation is on its way.</p>
            <p data-success-wa hidden>Your enquiry is saved. WhatsApp should open now; if it didn’t,
              <a class="pub-link" href="#" data-success-wa-link target="_blank" rel="noopener">open WhatsApp</a>.</p>
            <div class="cd-confirm" data-confirm-box hidden>
              <p class="cd-confirm__text">Please confirm it’s you: type the 6-digit code we emailed to <strong data-confirm-email></strong>, or press the button in that email.</p>
              <form class="cd-confirm__form" data-confirm-form novalidate>
                <label class="pub-form-label" for="confirmCode">Code from the email</label>
                <div class="cd-confirm__row">
                  <input class="pub-form-input cd-confirm__input" id="confirmCode" name="code" type="text" inputmode="numeric"
                         autocomplete="one-time-code" maxlength="7" aria-describedby="confirmMsg">
                  <button class="pub-btn pub-btn-primary" type="submit" data-confirm-go>Confirm</button>
                </div>
              </form>
              <p class="cd-confirm__msg" id="confirmMsg" data-confirm-msg role="status" aria-live="polite"></p>
              <button class="pub-btn pub-btn-ghost pub-btn-sm cd-confirm__resend" type="button" data-confirm-resend>Send a new code</button>
            </div>
            <div class="cd-trade" data-trade-box hidden>
              <p class="cd-trade__title"><i class="fa-solid fa-handshake" aria-hidden="true"></i> Got a car to trade in?</p>
              <p class="cd-trade__text">Tell us about it and <?= $e($car['dealer_name']) ?> can make you an offer. They see it first, for 48 hours. Then other dealerships near you can make offers too. No fees.</p>
              <div class="cd-trade__actions">
                <a class="pub-btn pub-btn-accent" href="/account/sell/" data-trade-link>Get offers for my car</a>
                <button class="pub-btn pub-btn-ghost" type="button" data-trade-no>No thanks</button>
              </div>
            </div>
            <a class="pub-link" href="/cars-for-sale/?make=<?= urlencode($car['make']) ?>">Keep browsing <?= $e($car['make']) ?> <i class="fa-solid fa-arrow-right"></i></a>
          </div>

          <?php endif; ?>

          <ul class="cd-trust">
            <li><i class="fa-solid fa-lock" aria-hidden="true"></i> Details only go to this car’s seller</li>
            <li><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> POPIA compliant · no cost to you</li>
          </ul>
          <?php endif; ?>
        </div>
      </div>
    </aside>

  </div><!-- /cd-layout -->

  <?php if (!empty($relatedCars)): ?>
  <section class="pub-section cd-related" aria-labelledby="cdRelTitle">
    <div class="pub-section__head">
      <div>
        <span class="pub-eyebrow">Same dealership</span>
        <h2 class="pub-section__title pub-section__title--sm" id="cdRelTitle">More from <?= $e($car['dealer_name']) ?></h2>
      </div>
      <a class="pub-btn pub-btn-ghost pub-section__link" href="/cars-for-sale/?dealer=<?= (int) $car['dealer_id'] ?>">View all <i class="fa-solid fa-arrow-right"></i></a>
    </div>
    <div class="vc-grid vc-grid--4">
      <?php foreach ($relatedCars as $rel) {
          $rel['desk_slug'] = $rel['rel_desk_slug'] ?? null;
          $relRef = ($activeTrackingCode && $activeTrackingCode !== ($rel['rel_tracking_code'] ?? null)) ? (string) $activeTrackingCode : '';
          echo sdVehicleCard($rel + ['dealer_name' => $car['dealer_name'], 'dealer_city' => $car['dealer_city'], 'dealer_province' => $car['dealer_province']], [
              'ref'        => $relRef,
              'wishlisted' => in_array((int) $rel['id'], $wishIds, true),
          ]);
      } ?>
    </div>
  </section>
  <?php endif; ?>

</div><!-- /cd -->

<?php if ($isAvailable): ?>
<!-- ══════════ STICKY MOBILE CTA ══════════ -->
<div class="cd-sticky" data-sticky-cta data-sticky-cta-target="#enquiry" data-sticky-cta-after=".cd-head">
  <div class="cd-sticky__price">
    <strong><?= $e(sdRand((float) $car['price'])) ?></strong>
    <span>est. <span data-fin-mirror><?= $e(sdRand(round($monthlyEst))) ?></span> p/m</span>
  </div>
  <?php if ($waContact): ?>
  <button class="pub-btn pub-btn-whatsapp pub-btn-icon" type="button" data-enquiry-focus data-enquiry-hide-on-success aria-label="Enquire on WhatsApp">
    <i class="fa-brands fa-whatsapp" aria-hidden="true"></i>
  </button>
  <?php endif; ?>
  <button class="pub-btn pub-btn-primary" type="button" data-enquiry-focus data-enquiry-hide-on-success>Enquire now</button>
</div>
<?php endif; ?>

<?php
$pageContent = ob_get_clean();
$layoutVariant = 'wide';
require_once '../../views/layout-public.php';
