<?php
/**
 * SalesDesk — Cars Search API
 * GET /api/cars/search.php
 * T4 owns this file.
 *
 * Used by the broker marketplace and the hero search widget to browse
 * active dealer inventory. Rate-limited per architecture rules.
 *
 * Query params:
 *   q            string   optional  — search by make/model
 *   make         string   optional  — filter by make
 *   province     string   optional  — filter by dealer province
 *   body_type[]  array    optional  — filter by body style (e.g. SUV/4x4, Sedan)
 *   fuel_type[]  array    optional  — filter by fuel type (e.g. Electric, Diesel)
 *   condition    string   optional  — new|demo|used
 *   price_min    int      optional  — minimum price (R)
 *   price_max    int      optional  — maximum price (R)
 *   year_min     int      optional  — minimum year
 *   year_max     int      optional  — maximum year
 *   transmission[] array  optional  — whitelisted (UX-COUNT)
 *   drivetrain[]   array  optional  — whitelisted (UX-COUNT)
 *   mileage_min  int      optional  (UX-COUNT)
 *   mileage_max  int      optional  (UX-COUNT)
 *   comm_type    string   optional  fixed|percentage (trade accounts only)
 *   sort         string   optional  commission_desc (trade default)|newest (public default)|
 *                                   fewest_brokers (trade only)|price_asc|price_desc
 *   Commission fields and broker_count are returned to signed-in trade accounts only (Dec 2026).
 *   exclude_desk int      optional  — salesdesk_id to exclude already-added cars
 *   on_desk_only bool     optional  — 1 = only count/return cars that have been
 *                                     added to at least one broker's desk.
 *                                     See BUG-SEARCH-01 below for why this is
 *                                     opt-in rather than the default.
 *   count_only   bool     optional  1 = return only { total } (the live "Show N cars" count; Dec 2026)
 *   page         int      optional  default 1
 *   per_page     int      optional  max 24
 *
 * Response JSON:
 *   { cars: [...], total: int, page: int, per_page: int, pages: int }
 *
 * CHANGES FROM PREVIOUS VERSION:
 *   - Added body_type[] filter (array param, IN clause)
 *   - Added fuel_type[] filter (array param, IN clause)
 *   - Added condition filter (maps to c.condition_type)
 *   - Added price_min / price_max filters
 *   - Added year_min / year_max filters
 *   These additions are required by hero-search-widget.php v3 which sends
 *   these params to the live count endpoint (/api/cars/search.php?per_page=1).
 *
 *   - BUG-SEARCH-01 (this pass): hero-search-widget.php's live "Browse N
 *     cars" count was calling this endpoint with no desk-attribution
 *     filter at all, so it counted every active car from every active
 *     dealer — including cars that haven't been added to any broker's
 *     desk yet. The actual destination page, /c/, only ever shows cars
 *     that ARE on at least one desk (its `first_desk` subquery requires
 *     `first_desk.car_id IS NOT NULL`). So the hero widget's live count
 *     was always >= what /c/ would actually display once the user
 *     clicked through — the exact bug reported.
 *
 *     The fix is NOT a blanket change to this endpoint's default
 *     behavior: this file's own docblock states it's shared by the
 *     broker marketplace, which deliberately needs to see active cars
 *     that AREN'T on any desk yet (that's how a broker discovers new
 *     cars to add to their own desk in the first place). Filtering those
 *     out unconditionally would break that use case.
 *
 *     Instead, added an opt-in `on_desk_only=1` parameter. When present,
 *     both the count and fetch queries require the car to exist in
 *     broker_inventory. When absent (the default, unchanged from
 *     before), behavior is identical to what every other current
 *     consumer of this endpoint already relies on. hero-search-widget.php
 *     has been updated to send `on_desk_only=1` on its live-count calls.
 *
 *     The condition is added to the shared $where array both the count
 *     and fetch queries build from — not to one query and not the other
 *     — specifically to avoid re-introducing the class of bug already
 *     documented and fixed once in c/index.php (FIX-B there: count and
 *     fetch queries drifting out of sync on WHERE/JOIN structure).
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/response.php';
require_once '../../includes/database.php';
require_once __DIR__ . '/../../includes/vip_network.php';   // 4a: network-only cars stay off platform listings
require_once '../../includes/functions.php';
require_once '../../includes/session.php';

applyCachePolicy('api');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// ── Rate limit ─────────────────────────────────────────────────
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if (!checkApiRateLimit($ip, 'cars_search')) {
    http_response_code(429);
    echo json_encode(['error' => 'Too many requests.']);
    exit;
}

// ── Method guard ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

// ── Parse params ───────────────────────────────────────────────
$q           = trim($_GET['q']           ?? '');
$make        = trim($_GET['make']        ?? '');
$province    = trim($_GET['province']    ?? '');
// Dec 2026 (Sfiso): commission never leaves the server for the public. This endpoint answers anyone (the "Show N
// cars" counts on the homepage and Cars for sale call it), so the commission fields, broker counts, the commission
// filter and the commission / broker-count sorts are for signed-in trade accounts only; everyone else gets newest
// first and no commission data. (A sort by commission would still reveal which cars pay most.)
$isTradeViewer = !empty($_SESSION['user_id'])
    && in_array($_SESSION['user_role'] ?? '', ['broker', 'sales_exec', 'dealer', 'admin'], true);
$commType    = $isTradeViewer ? trim($_GET['comm_type'] ?? '') : '';
$sort        = trim($_GET['sort']        ?? ($isTradeViewer ? 'commission_desc' : 'newest'));
if (!$isTradeViewer && !in_array($sort, ['newest', 'price_asc', 'price_desc'], true)) {
    $sort = 'newest';
}
$excludeDesk = (int) ($_GET['exclude_desk'] ?? 0);
$onDeskOnly  = !empty($_GET['on_desk_only']); // BUG-SEARCH-01 fix
$page        = max(1, (int) ($_GET['page']     ?? 1));
$perPage     = min(24, max(1, (int) ($_GET['per_page'] ?? 12)));
$offset      = ($page - 1) * $perPage;

// New params added for hero-search-widget v3
$bodyTypes = [];
if (!empty($_GET['body_type'])) {
    $bodyTypes = array_values(array_filter(array_map('trim', (array) $_GET['body_type'])));
}

$fuelTypes = [];
if (!empty($_GET['fuel_type'])) {
    $fuelTypes = array_values(array_filter(array_map('trim', (array) $_GET['fuel_type'])));
}

$condition = '';
if (!empty($_GET['condition']) && in_array($_GET['condition'], ['new', 'demo', 'used'], true)) {
    $condition = $_GET['condition'];
}

$priceMin = isset($_GET['price_min']) && is_numeric($_GET['price_min'])
    ? (float) $_GET['price_min'] : null;
$priceMax = isset($_GET['price_max']) && is_numeric($_GET['price_max'])
    ? (float) $_GET['price_max'] : null;

$yearMin = isset($_GET['year_min']) && ctype_digit((string) $_GET['year_min'])
    ? (int) $_GET['year_min'] : null;
$yearMax = isset($_GET['year_max']) && ctype_digit((string) $_GET['year_max'])
    ? (int) $_GET['year_max'] : null;

// UX-COUNT (public UX/UI overhaul): the /cars-for-sale/ mobile filter
// sheet shows a live "Show N cars" count, so this endpoint must accept
// every filter that page has. Values are whitelisted with the same
// shared lists the browse page uses.
require_once __DIR__ . '/../../includes/filter-whitelists.php';
$transmissionsF = array_values(array_intersect(
    array_filter(array_map('trim', (array) ($_GET['transmission'] ?? []))), sdTransmissionWhitelist()
));
$drivetrainsF = array_values(array_intersect(
    array_filter(array_map('trim', (array) ($_GET['drivetrain'] ?? []))), sdDrivetrainWhitelist()
));
$mileageMin = isset($_GET['mileage_min']) && ctype_digit((string) $_GET['mileage_min'])
    ? (int) $_GET['mileage_min'] : null;
$mileageMax = isset($_GET['mileage_max']) && ctype_digit((string) $_GET['mileage_max'])
    ? (int) $_GET['mileage_max'] : null;

// Buyer search (phase 2): the typed words read the same way the browse pages read them, so a live count
// ("Show 12 cars") matches the page it leads to. Explicit filters win over words in q.
require_once __DIR__ . '/../../includes/buyer_search.php';
$searchX    = sdSearchExtraParams($_GET, $make);   // model, gearbox, 4x4, cab
$searchText = '';
if ($q !== '') {
    $parsed = sdSearchParse($q, 'sdSearchWordHasCars');
    $pp     = $parsed['params'];
    if ($make === '' && !empty($pp['make']))           $make = $pp['make'];
    if ($province === '' && !empty($pp['province']))   $province = $pp['province'];
    if ($condition === '' && !empty($pp['condition'])) $condition = $pp['condition'];
    foreach (['price_min' => 'priceMin', 'price_max' => 'priceMax', 'year_min' => 'yearMin', 'year_max' => 'yearMax', 'mileage_max' => 'mileageMax'] as $k => $var) {
        if (isset($pp[$k]) && $$var === null) $$var = $pp[$k];
    }
    $bodyTypes      = array_values(array_unique(array_merge($bodyTypes, $pp['body_type'] ?? [])));
    $fuelTypes      = array_values(array_unique(array_merge($fuelTypes, $pp['fuel_type'] ?? [])));
    $transmissionsF = array_values(array_unique(array_merge($transmissionsF, $pp['transmission'] ?? [])));
    $drivetrainsF   = array_values(array_unique(array_merge($drivetrainsF, $pp['drivetrain'] ?? [])));
    $searchX        = $searchX + array_intersect_key($pp, array_flip(['model', 'gearbox', 'drive', 'cab']));
    $searchText     = $parsed['text'];
    $q              = '';
}

// Current broker's salesdesk_id (if logged in as broker) — for on_desk flag
$currentSalesdeskId = 0;
if (!empty($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'broker') {
    $uid = (int) $_SESSION['user_id'];
    try {
        $pdo = Database::getInstance();
        $s   = $pdo->prepare("SELECT id FROM salesdesks WHERE user_id = ? LIMIT 1");
        $s->execute([$uid]);
        $currentSalesdeskId = (int) ($s->fetchColumn() ?: 0);
    } catch (Throwable) {}
}
if ($excludeDesk) {
    $currentSalesdeskId = $excludeDesk;
}

try {
    $pdo    = Database::getInstance();
    $where  = ["c.status = 'active' AND " . sdPublicCarSql('c') . "", "d.is_active = 1"];
    $params = [];

    // ── Search-only filters and the leftover search words (includes/buyer_search.php) ──
    [$searchW, $searchP] = sdSearchExtraWhere($searchX, $searchText, 'c');
    $where  = array_merge($where, $searchW);
    $params = array_merge($params, $searchP);

    // ── Make ───────────────────────────────────────────────────
    if ($make) {
        $where[]  = "c.make = ?";
        $params[] = $make;
    }

    // ── Province ───────────────────────────────────────────────
    if ($province) {
        $where[]  = "a.province = ?";
        $params[] = $province;
    }

    // ── Body type (array) ──────────────────────────────────────
    if (!empty($bodyTypes)) {
        $placeholders = implode(',', array_fill(0, count($bodyTypes), '?'));
        $where[]      = "c.body_type IN ($placeholders)";
        $params       = array_merge($params, $bodyTypes);
    }

    // ── Fuel type (array) ──────────────────────────────────────
    if (!empty($fuelTypes)) {
        $placeholders = implode(',', array_fill(0, count($fuelTypes), '?'));
        $where[]      = "c.fuel_type IN ($placeholders)";
        $params       = array_merge($params, $fuelTypes);
    }

    // ── Condition ──────────────────────────────────────────────
    if ($condition) {
        $where[]  = "c.condition_type = ?";
        $params[] = $condition;
    }

    // ── Sold by (0071): dealerships or private sellers ─────────
    require_once __DIR__ . '/../../includes/private_sellers.php';
    $soldBy = (string) ($_GET['seller'] ?? '');
    if (sdPrivateReady() && $soldBy === 'private') {
        $where[] = "c.source_platform = 'private'";
    } elseif (sdPrivateReady() && $soldBy === 'dealer') {
        $where[] = sdNotPrivateCarSql('c');
    }

    // ── Price range ────────────────────────────────────────────
    if ($priceMin !== null) {
        $where[]  = "c.price >= ?";
        $params[] = $priceMin;
    }
    if ($priceMax !== null) {
        $where[]  = "c.price <= ?";
        $params[] = $priceMax;
    }

    // ── Year range ─────────────────────────────────────────────
    if ($yearMin !== null) {
        $where[]  = "c.year >= ?";
        $params[] = $yearMin;
    }
    if ($yearMax !== null) {
        $where[]  = "c.year <= ?";
        $params[] = $yearMax;
    }

    // ── Transmission / drivetrain (array) + mileage (UX-COUNT) ──
    if (!empty($transmissionsF)) {
        $where[] = 'c.transmission IN (' . implode(',', array_fill(0, count($transmissionsF), '?')) . ')';
        $params  = array_merge($params, $transmissionsF);
    }
    if (!empty($drivetrainsF)) {
        $where[] = 'c.drivetrain IN (' . implode(',', array_fill(0, count($drivetrainsF), '?')) . ')';
        $params  = array_merge($params, $drivetrainsF);
    }
    if ($mileageMin !== null) { $where[] = 'c.mileage >= ?'; $params[] = $mileageMin; }
    if ($mileageMax !== null) { $where[] = 'c.mileage <= ?'; $params[] = $mileageMax; }

    // ── Commission type ────────────────────────────────────────
    if ($commType && in_array($commType, ['fixed', 'percentage'], true)) {
        $where[]  = "c.commission_type = ?";
        $params[] = $commType;
    }

    // ── BUG-SEARCH-01 fix: opt-in desk-attribution requirement ──
    // Added to $where (shared by both count and fetch queries below) so
    // the two can never drift out of sync on this condition — same
    // discipline as c/index.php's FIX-B.
    if ($onDeskOnly) {
        $where[] = "EXISTS (SELECT 1 FROM broker_inventory bi_chk WHERE bi_chk.car_id = c.id)";
    }

    $whereClause = 'WHERE ' . implode(' AND ', $where);

    // ── Sort ───────────────────────────────────────────────────
    $sortClause = match($sort) {
        'newest'          => 'c.created_at DESC',
        'fewest_brokers'  => 'broker_count ASC, c.created_at DESC',
        'price_asc'       => 'c.price ASC',
        'price_desc'      => 'c.price DESC',
        default           => 'commission_value_rand DESC, c.created_at DESC',
    };

    // Commission value in Rands for default sort
    $commSortExpr = "
        CASE c.commission_type
            WHEN 'fixed'      THEN c.commission_value
            WHEN 'percentage' THEN c.price * (c.commission_value / 100)
            ELSE 0
        END
    ";

    // ── Count for pagination ───────────────────────────────────
    $countParams = $params;
    $countSql    = "
        SELECT COUNT(DISTINCT c.id)
        FROM cars c
        JOIN dealers d    ON d.id = c.dealer_id
        LEFT JOIN addresses a ON a.id = d.address_id
        {$whereClause}
    ";
    // Perf (Dec 2026 audit): the live "Show N cars" button asks for count_only=1 on every filter change. Counts
    // are cached for a minute per filter set, and a count-only call stops here, before the sorted listing.
    require_once __DIR__ . '/../../includes/cache.php';
    $total = (int) sdCache('car_search_count_' . md5($whereClause . '|' . json_encode($countParams)), 60,
        static function () use ($pdo, $countSql, $countParams): int {
            $countStmt = $pdo->prepare($countSql);
            $countStmt->execute($countParams);
            return (int) $countStmt->fetchColumn();
        });

    if (!empty($_GET['count_only'])) {
        echo json_encode(['total' => $total], JSON_THROW_ON_ERROR);
        exit;
    }

    // ── Fetch page ─────────────────────────────────────────────
    // The desk placeholder (on_desk, in the SELECT list) comes before the WHERE placeholders, so its value goes
    // first. It used to go after them, which gave every filtered search an empty car list (Dec 2026 fix).
    $rowParams = array_merge([$currentSalesdeskId ?: 0], $params, [$perPage, $offset]);
    $sql = "
        SELECT
            c.id,
            c.uuid,
            c.slug,
            c.source_platform,
            c.make,
            c.model,
            c.year,
            c.price,
            c.mileage,
            c.condition_type,
            c.body_type,
            c.colour,
            c.transmission,
            c.fuel_type,
            c.commission_type,
            c.commission_value,
            ({$commSortExpr}) AS commission_value_rand,
            c.image_urls,
            c.created_at,
            d.id            AS dealer_id,
            d.company_name  AS dealer_name,
            d.slug          AS dealer_slug,
            d.verification_status AS dealer_verification,
            a.city          AS dealer_city,
            a.province      AS dealer_province,
            (SELECT COUNT(*) FROM broker_inventory bi WHERE bi.car_id = c.id) AS broker_count,
            CASE WHEN EXISTS (
                SELECT 1 FROM broker_inventory bi2
                WHERE bi2.car_id = c.id AND bi2.salesdesk_id = ?
            ) THEN 1 ELSE 0 END AS on_desk
        FROM cars c
        JOIN dealers d    ON d.id = c.dealer_id
        LEFT JOIN addresses a ON a.id = d.address_id
        {$whereClause}
        ORDER BY {$sortClause}
        LIMIT ? OFFSET ?
    ";

    $rowStmt = $pdo->prepare($sql);
    $rowStmt->execute($rowParams);
    $rows = $rowStmt->fetchAll();

    // ── Format output ──────────────────────────────────────────
    $cars = array_map(function (array $row) use ($isTradeViewer): array {
        $commDisplay = $row['commission_type'] === 'fixed'
            ? 'R ' . number_format((float) $row['commission_value'], 0, '.', ',')
            : number_format((float) $row['commission_value'], 1) . '%';

        $commRand = $row['commission_type'] === 'fixed'
            ? (float) $row['commission_value']
            : round((float)$row['price'] * ((float)$row['commission_value'] / 100), 2);

        $car = [
            'id'                    => (int)   $row['id'],
            'uuid'                  =>          $row['uuid'],
            'slug'                  =>          $row['slug'],
            'make'                  =>          $row['make'],
            'model'                 =>          $row['model'],
            'year'                  => (int)   $row['year'],
            'price'                 => (float) $row['price'],
            'price_display'         => 'R ' . number_format((float)$row['price'], 0, '.', ','),
            'mileage'               => $row['mileage'] ? (int) $row['mileage'] : null,
            'condition_type'        =>          $row['condition_type'],
            'body_type'             =>          $row['body_type'],
            'colour'                =>          $row['colour'],
            'transmission'          =>          $row['transmission'],
            'fuel_type'             =>          $row['fuel_type'],
            'image_urls'            => json_decode($row['image_urls'] ?? '[]', true) ?: [],
            'dealer_id'             => (int)   $row['dealer_id'],
            'dealer_name'           =>          $row['dealer_name'],
            'dealer_slug'           =>          $row['dealer_slug'],
            'dealer_verified'       =>          $row['dealer_verification'] === 'verified',
            'dealer_city'           =>          $row['dealer_city'],
            'dealer_province'       =>          $row['dealer_province'],
            'on_desk'               =>          (bool)((int)$row['on_desk']),
            'private_seller'        =>          ($row['source_platform'] ?? '') === 'private',   // 0071
        ];
        // Trade accounts only (see the top of this file). A private seller's car has no commission and can't go on a desk.
        if ($isTradeViewer && ($row['source_platform'] ?? '') !== 'private') {
            $car += [
                'commission_type'       =>          $row['commission_type'],
                'commission_value'      => (float) $row['commission_value'],
                'commission_value_rand' =>          $commRand,
                'commission_display'    =>          $commDisplay,
                'broker_count'          => (int)   $row['broker_count'],
            ];
        }
        return $car;
    }, $rows);

    echo json_encode([
        'cars'     => $cars,
        'total'    => $total,
        'page'     => $page,
        'per_page' => $perPage,
        'pages'    => (int) ceil($total / $perPage),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

} catch (Throwable $e) {
    error_log('[SalesDesk cars/search] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Search temporarily unavailable.']);
}
