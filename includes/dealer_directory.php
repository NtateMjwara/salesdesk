<?php
/**
 * SalesDesk — the public dealerships directory (19 Dec 2026, docs/decisions/dealerships-directory.md).
 *
 * /dealerships/                      every listed dealership, with search, filters and "Near me"
 * /dealerships/{province}/           the same, one province (indexable landing pages)
 * /dealerships/group/{group}/        one dealer group's dealerships
 * /dealerships/{dealer-slug}/        one dealership: address, directions and its cars
 * Homepage "Dealer groups" section   the six groups with the most cars (sdDirTopGroups())
 * /cars-for-sale/?dealer=…&group=…   a dealership's or a group's cars (includes/buyer_search.php)
 *
 * Who is listed: an active dealership (dealers.is_active = 1) with at least one car buyers can see. A dealership that's
 * offline until there's an agreement is never shown, and its page is a 404. No phone number or WhatsApp is shown
 * anywhere (CLAUDE.md "What buyers see"): buyers enquire on a car, which makes the lead.
 *
 * A dealer group is the importer that brings a dealership's cars in (dealer_importers.importer_key); dealerships
 * added by hand or by spreadsheet are "Independent". Group names are shown as text with an initials badge, never a
 * group's logo (Sfiso, 19 Dec 2026). Business accounts and networks stay out of public view (desk-org-seo.md).
 *
 * Everything here is public, non-personal and cached for 2 minutes (sdCache()); no migration is needed.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/car_thumbs.php';
require_once __DIR__ . '/vip_network.php';   // sdPublicCarSql(): network-only cars stay off public pages

/** Dealer groups: importer key => [public name, URL slug]. Spreadsheet (csv) dealerships are Independent. */
const SD_DIR_GROUPS = [
    'motus'      => ['Motus', 'motus'],
    'westvaal'   => ['Westvaal', 'westvaal'],
    'hatfield'   => ['Hatfield', 'hatfield'],
    'cfao'       => ['CFAO', 'cfao'],
    'ntt'        => ['NTT', 'ntt'],
    'cmh'        => ['CMH', 'cmh'],
    'nmi'        => ['NMI', 'nmi'],
    'alpine'     => ['Alpine', 'alpine'],
    'bb'         => ['BB', 'bb'],
    'supergroup' => ['Super Group', 'super-group'],
    'smg'        => ['SMG', 'smg'],
    'eastvaal'   => ['Eastvaal', 'eastvaal'],
    'rola'       => ['Rola', 'rola'],
];
const SD_DIR_INDEPENDENT = 'independent';
const SD_DIR_PER_PAGE    = 24;
const SD_DIR_CACHE_TTL   = 120;
/** "Cars in my budget": at least one car at or under this price. */
const SD_DIR_BUDGETS     = [150000 => 'Under R150 000', 250000 => 'Under R250 000', 400000 => 'Under R400 000', 600000 => 'Under R600 000'];
const SD_DIR_STOCK       = ['new' => 'New', 'used' => 'Used', 'demo' => 'Demo'];
const SD_DIR_SORTS       = ['most' => 'Most cars', 'az' => 'A–Z', 'new' => 'Newest stock', 'near' => 'Nearest'];

/** The tables the directory reads. */
function sdDirReady(): bool
{
    return sdSchemaHasTables('dealers', 'addresses', 'cars') && sdSchemaHas('dealers', 'slug', 'is_active');
}

function sdDirE(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** 12 345 */
function sdDirNum(int|float $n): string
{
    return number_format((float) $n, 0, '.', ' ');
}

/** "gauteng", "kwazulu-natal" */
function sdDirProvinceSlug(string $province): string
{
    return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($province)), '-');
}

/** Province name for a slug, or null. */
function sdDirProvinceFromSlug(string $slug): ?string
{
    require_once __DIR__ . '/vehicle_taxonomy.php';
    foreach (SD_TAX_PROVINCES as $p) {
        if (sdDirProvinceSlug($p) === $slug) {
            return $p;
        }
    }
    return null;
}

/** Group key (importer key or "independent") for a URL slug, or null. */
function sdDirGroupFromSlug(string $slug): ?string
{
    if ($slug === SD_DIR_INDEPENDENT) {
        return SD_DIR_INDEPENDENT;
    }
    foreach (SD_DIR_GROUPS as $key => [, $s]) {
        if ($s === $slug) {
            return $key;
        }
    }
    return null;
}

function sdDirGroupName(string $key): string
{
    return $key === SD_DIR_INDEPENDENT ? 'Independent' : (SD_DIR_GROUPS[$key][0] ?? $key);
}

function sdDirGroupSlug(string $key): string
{
    return $key === SD_DIR_INDEPENDENT ? SD_DIR_INDEPENDENT : (SD_DIR_GROUPS[$key][1] ?? $key);
}

/** Up to 4 letters for a badge: "TM" for Toyota Menlyn, "CMH", "SG" for Super Group, "MO" for Motus. */
function sdDirInitials(string $name): string
{
    $name = trim($name);
    if ($name !== '' && preg_match('/^[A-Z]{2,4}$/', $name)) {
        return $name;
    }
    $words = array_values(array_filter(preg_split('/[\s\-&]+/u', $name) ?: [], static fn($w) => $w !== '' && preg_match('/^\p{L}/u', $w)));
    if (count($words) >= 2) {
        return mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($words[1], 0, 1));
    }
    return mb_strtoupper(mb_substr($name, 0, 2));
}

/**
 * Every listed dealership, biggest first (cached 2 minutes). Each: id, slug, name, logo, verified, street, suburb,
 * town, province, postal, lat, lng, group, new, used, demo, total, from, newest (timestamp), brands[], photos[].
 *
 * @return list<array<string, mixed>>
 */
function sdDirAll(): array
{
    if (!sdDirReady()) {
        return [];
    }
    try {
        return (array) sdCache('dir_dealers_v1', SD_DIR_CACHE_TTL, static fn(): array => sdDirLoad());
    } catch (Throwable $e) {
        error_log('[SalesDesk dealerships] ' . $e->getMessage());
        return [];
    }
}

/** @return list<array<string, mixed>> */
function sdDirLoad(): array
{
    $pdo  = Database::getInstance();
    require_once __DIR__ . '/private_sellers.php';   // 0071: private sellers aren't dealerships
    $pub  = "c.status = 'active' AND " . sdPublicCarSql('c') . ' AND ' . sdNotPrivateCarSql('c');
    // One pass over the public cars (one subquery, never a join of two growing tables: CLAUDE.md "Speed").
    $rows = $pdo->query("
        SELECT d.id, d.slug, d.company_name, d.logo_url, d.verification_status,
               a.street_line1, a.street_line2, a.suburb, a.city, a.province, a.postal_code, a.latitude, a.longitude,
               s.n_new, s.n_used, s.n_demo, s.price_from, s.newest
        FROM (SELECT c.dealer_id,
                     SUM(c.condition_type = 'new') AS n_new, SUM(c.condition_type = 'used') AS n_used,
                     SUM(c.condition_type = 'demo') AS n_demo, MIN(NULLIF(c.price, 0)) AS price_from,
                     MAX(c.created_at) AS newest
              FROM cars c WHERE {$pub} GROUP BY c.dealer_id) s
        JOIN dealers d ON d.id = s.dealer_id AND d.is_active = 1
        LEFT JOIN addresses a ON a.id = d.address_id
        WHERE d.slug IS NOT NULL AND d.slug <> '' AND " . sdNotPrivateDealerSql('d') . "

    ")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return [];
    }

    $groups = [];
    if (sdSchemaHasTables('dealer_importers')) {
        $keys = array_keys(SD_DIR_GROUPS);
        $st = $pdo->prepare("SELECT dealer_id, MIN(importer_key) FROM dealer_importers
                             WHERE importer_key IN (" . implode(',', array_fill(0, count($keys), '?')) . ") GROUP BY dealer_id");
        $st->execute($keys);
        $groups = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    $brands = [];
    foreach ($pdo->query("SELECT c.dealer_id, c.make, COUNT(*) AS n FROM cars c WHERE {$pub} AND c.make <> ''
                          GROUP BY c.dealer_id, c.make ORDER BY n DESC, c.make")->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $brands[(int) $b['dealer_id']][] = (string) $b['make'];
    }

    // The three newest cars with a photo, per dealership, for the card's photo strip.
    $photos = [];
    try {
        $ph = $pdo->query("SELECT dealer_id, image_urls FROM (
                SELECT c.dealer_id, c.image_urls, ROW_NUMBER() OVER (PARTITION BY c.dealer_id ORDER BY c.created_at DESC, c.id DESC) AS rn
                FROM cars c WHERE {$pub} AND c.image_urls IS NOT NULL AND c.image_urls NOT IN ('', '[]')) x
            WHERE rn <= 3");
        foreach ($ph->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $first = (json_decode((string) $p['image_urls'], true) ?: [])[0] ?? null;
            if (is_string($first) && $first !== '') {
                $photos[(int) $p['dealer_id']][] = (string) sdCarThumbUrl($first);
            }
        }
    } catch (Throwable) {
        // An old database without window functions: cards show drawn placeholders.
    }

    $out = [];
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        $n = (int) $r['n_new'];
        $u = (int) $r['n_used'];
        $m = (int) $r['n_demo'];
        $out[] = [
            'id' => $id, 'slug' => (string) $r['slug'], 'name' => (string) $r['company_name'],
            'logo' => (string) ($r['logo_url'] ?? ''), 'verified' => ($r['verification_status'] ?? '') === 'verified',
            'street' => trim(implode(', ', array_filter([(string) ($r['street_line1'] ?? ''), (string) ($r['street_line2'] ?? '')]))),
            'suburb' => (string) ($r['suburb'] ?? ''), 'town' => (string) ($r['city'] ?? ''),
            'province' => (string) ($r['province'] ?? ''), 'postal' => (string) ($r['postal_code'] ?? ''),
            'lat' => $r['latitude'] !== null ? (float) $r['latitude'] : null,
            'lng' => $r['longitude'] !== null ? (float) $r['longitude'] : null,
            'group' => (string) ($groups[$id] ?? SD_DIR_INDEPENDENT),
            'new' => $n, 'used' => $u, 'demo' => $m, 'total' => $n + $u + $m,
            'from' => $r['price_from'] !== null ? (int) $r['price_from'] : null,
            'newest' => $r['newest'] ? (int) strtotime((string) $r['newest']) : 0,
            'brands' => $brands[$id] ?? [], 'photos' => $photos[$id] ?? [],
        ];
    }
    usort($out, static fn($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['name'], $b['name']));
    return $out;
}

/** A listed dealership by its slug, or null (offline, no cars, or unknown). */
function sdDirFind(string $slug): ?array
{
    foreach (sdDirAll() as $d) {
        if ($d['slug'] === $slug) {
            return $d;
        }
    }
    return null;
}

/** "Menlyn, Pretoria" (suburb left out when it's the town). */
function sdDirPlace(array $d): string
{
    $parts = array_filter([$d['suburb'], $d['town']], static fn($v) => $v !== '');
    return implode(', ', array_unique($parts));
}

/** "52 new · 64 used · 12 demo" */
function sdDirMix(array $d): string
{
    $bits = [];
    foreach (SD_DIR_STOCK as $k => $label) {
        if ($d[$k] > 0) {
            $bits[] = sdDirNum($d[$k]) . ' ' . strtolower($label);
        }
    }
    return implode(' · ', $bits);
}

/** The dealership's full address on one line, for the page and Google Maps. */
function sdDirAddress(array $d): string
{
    return implode(', ', array_filter([$d['street'], $d['suburb'], $d['town'], $d['postal']], static fn($v) => $v !== ''));
}

/** Google Maps directions to the dealership (opens Google Maps; nothing of Google's is loaded on our page). */
function sdDirDirectionsUrl(array $d): string
{
    $to = ($d['lat'] !== null && $d['lng'] !== null)
        ? $d['lat'] . ',' . $d['lng']
        : $d['name'] . ', ' . sdDirAddress($d) . ', ' . $d['province'];
    return 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($to);
}

/** Kilometres between two points (great-circle). */
function sdDirKm(float $lat1, float $lng1, float $lat2, float $lng2): float
{
    $r = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($a)));
}

/** "4.2 km", "118 km" */
function sdDirKmLabel(float $km): string
{
    return $km < 10 ? number_format($km, 1, '.', ' ') . ' km' : sdDirNum((int) round($km)) . ' km';
}

/** Can "Near me" sort anything? (Some dealerships have map coordinates.) */
function sdDirHasCoordinates(array $all): bool
{
    foreach ($all as $d) {
        if ($d['lat'] !== null && $d['lng'] !== null) {
            return true;
        }
    }
    return false;
}

/**
 * The filters from the query string. $lock: province or group fixed by the URL path.
 *
 * Within one filter any ticked choice matches (Motus or CFAO; Toyota or Ford; new or demo); filters combine.
 *
 * @return array{q:string,province:string,town:string,groups:list<string>,brands:list<string>,stock:list<string>,budget:int,sort:string,near:?array{0:float,1:float},page:int}
 */
function sdDirParams(array $get, array $lock = []): array
{
    $list = static fn($v): array => array_values(array_unique(array_filter(array_map(
        static fn($x) => mb_substr(trim((string) $x), 0, 60), is_array($v) ? $v : ($v === null || $v === '' ? [] : [$v])
    ), static fn($x) => $x !== '')));
    $near = null;
    if (preg_match('/^(-?\d{1,2}(?:\.\d{1,4})?),(-?\d{1,3}(?:\.\d{1,4})?)$/', (string) ($get['near'] ?? ''), $m)) {
        $lat = round((float) $m[1], 2);   // about a kilometre: never a home address
        $lng = round((float) $m[2], 2);
        if (abs($lat) <= 90 && abs($lng) <= 180) {
            $near = [$lat, $lng];
        }
    }
    $sort = (string) ($get['sort'] ?? '');
    $sort = isset(SD_DIR_SORTS[$sort]) ? $sort : ($near ? 'near' : 'most');
    if ($sort === 'near' && !$near) {
        $sort = 'most';
    }
    $groups = [];
    foreach (isset($lock['group']) ? [$lock['group']] : $list($get['group'] ?? []) as $g) {
        $key = ($g === SD_DIR_INDEPENDENT || isset(SD_DIR_GROUPS[$g])) ? $g : sdDirGroupFromSlug($g);
        if ($key !== null && !in_array($key, $groups, true)) {
            $groups[] = $key;
        }
    }
    $province = (string) ($lock['province'] ?? '');
    if ($province === '' && !empty($get['province'])) {
        $province = (string) (sdDirProvinceFromSlug(sdDirProvinceSlug((string) $get['province'])) ?? '');
    }
    return [
        'q'        => mb_substr(trim((string) ($get['q'] ?? '')), 0, 80),
        'province' => $province,
        'town'     => mb_substr(trim((string) ($get['town'] ?? '')), 0, 80),
        'groups'   => $groups,
        'brands'   => array_slice($list($get['brand'] ?? []), 0, 12),
        'stock'    => array_values(array_intersect(array_keys(SD_DIR_STOCK), $list($get['stock'] ?? []))),
        'budget'   => isset(SD_DIR_BUDGETS[(int) ($get['budget'] ?? 0)]) ? (int) $get['budget'] : 0,
        'sort'     => $sort,
        'near'     => $near,
        'page'     => max(1, min(500, (int) ($get['page'] ?? 1))),
    ];
}

/** Dealerships matching the filters, sorted; each gains 'km' when sorted by distance. */
function sdDirFilter(array $all, array $f): array
{
    $q = mb_strtolower($f['q']);
    $words = $q === '' ? [] : array_filter(preg_split('/\s+/u', $q) ?: []);
    $out = [];
    foreach ($all as $d) {
        if ($words) {
            $hay = mb_strtolower(implode(' ', [$d['name'], sdDirGroupName($d['group']), $d['suburb'], $d['town'], $d['province'], implode(' ', $d['brands'])]));
            foreach ($words as $w) {
                if (!str_contains($hay, $w)) {
                    continue 2;
                }
            }
        }
        if ($f['province'] !== '' && $d['province'] !== $f['province']) continue;
        if ($f['town'] !== '' && mb_strtolower($d['town']) !== mb_strtolower($f['town'])) continue;
        if ($f['groups'] && !in_array($d['group'], $f['groups'], true)) continue;
        if ($f['brands'] && !array_intersect(array_map('mb_strtolower', $f['brands']), array_map('mb_strtolower', $d['brands']))) continue;
        if ($f['stock'] && !array_filter($f['stock'], static fn($k) => $d[$k] > 0)) continue;
        if ($f['budget'] && ($d['from'] === null || $d['from'] > $f['budget'])) continue;
        if ($f['near']) {
            $d['km'] = ($d['lat'] !== null && $d['lng'] !== null) ? sdDirKm($f['near'][0], $f['near'][1], $d['lat'], $d['lng']) : null;
        }
        $out[] = $d;
    }
    $sort = $f['sort'];
    usort($out, static function ($a, $b) use ($sort): int {
        return match ($sort) {
            'az'   => strcasecmp($a['name'], $b['name']),
            'new'  => $b['newest'] <=> $a['newest'],
            'near' => (($a['km'] ?? INF) <=> ($b['km'] ?? INF)) ?: strcasecmp($a['name'], $b['name']),
            default => $b['total'] <=> $a['total'] ?: strcasecmp($a['name'], $b['name']),
        };
    });
    return $out;
}

/**
 * The directory's address for a set of filters: /dealerships/, /dealerships/{province}/ or /dealerships/group/{g}/,
 * then the rest as a query string. $set replaces keys. The page number is dropped unless $set gives one.
 */
function sdDirUrl(array $f, array $set = [], bool $groupPath = false): string
{
    $f = array_replace($f, ['page' => 1], $set);
    if ($groupPath && $f['groups']) {
        $path = '/dealerships/group/' . sdDirGroupSlug($f['groups'][0]) . '/';
        $qs = ['province' => $f['province'] !== '' ? sdDirProvinceSlug($f['province']) : null];
    } else {
        $path = '/dealerships/' . ($f['province'] !== '' ? sdDirProvinceSlug($f['province']) . '/' : '');
        $qs = ['group' => $f['groups'] ? array_map('sdDirGroupSlug', $f['groups']) : null];
    }
    $qs += [
        'q'      => $f['q'] !== '' ? $f['q'] : null,
        'town'   => $f['town'] !== '' ? $f['town'] : null,
        'brand'  => $f['brands'] ?: null,
        'stock'  => $f['stock'] ?: null,
        'budget' => $f['budget'] ?: null,
        'sort'   => $f['sort'] !== 'most' && $f['sort'] !== 'near' ? $f['sort'] : null,
        'near'   => $f['near'] ? $f['near'][0] . ',' . $f['near'][1] : null,
        'page'   => ($f['page'] ?? 1) > 1 ? $f['page'] : null,
    ];
    $qs = array_filter($qs, static fn($v) => $v !== null && $v !== []);
    // brand[]=Toyota, not brand[0]=Toyota: the same address the form makes.
    return $path . ($qs ? '?' . preg_replace('/%5B\d+%5D=/', '%5B%5D=', http_build_query($qs)) : '');
}

/** Groups with their dealerships, cars, provinces, brands and photos; biggest first. */
function sdDirGroups(array $all): array
{
    $g = [];
    foreach ($all as $d) {
        $k = $d['group'];
        $g[$k] ??= ['key' => $k, 'name' => sdDirGroupName($k), 'slug' => sdDirGroupSlug($k), 'dealers' => 0, 'cars' => 0, 'provinces' => [], 'brands' => [], 'photos' => []];
        $g[$k]['dealers']++;
        $g[$k]['cars'] += $d['total'];
        if ($d['province'] !== '') {
            $g[$k]['provinces'][$d['province']] = ($g[$k]['provinces'][$d['province']] ?? 0) + $d['total'];
        }
        foreach ($d['brands'] as $i => $b) {
            $g[$k]['brands'][$b] = ($g[$k]['brands'][$b] ?? 0) + (count($d['brands']) - $i);
        }
        foreach ($d['photos'] as $p) {
            if (count($g[$k]['photos']) < 3) {
                $g[$k]['photos'][] = $p;
            }
        }
    }
    foreach ($g as &$row) {
        arsort($row['provinces']);
        arsort($row['brands']);
        $row['provinces'] = array_keys($row['provinces']);
        $row['brands'] = array_keys($row['brands']);
    }
    unset($row);
    $g = array_values($g);
    usort($g, static fn($a, $b) => $b['cars'] <=> $a['cars']);
    return $g;
}

/** "Gauteng, Western Cape, KwaZulu-Natal +4" */
function sdDirListMore(array $items, int $show = 3): string
{
    $more = count($items) - $show;
    return implode(', ', array_slice($items, 0, $show)) . ($more > 0 ? ' +' . $more : '');
}

/** The homepage's dealer groups: the six named groups with the most cars (Independent isn't a group). */
function sdDirTopGroups(int $n = 6): array
{
    return array_slice(array_values(array_filter(sdDirGroups(sdDirAll()), static fn($g) => $g['key'] !== SD_DIR_INDEPENDENT)), 0, $n);
}

/** Every brand stocked by the listed dealerships, A–Z. */
function sdDirBrands(array $all): array
{
    $b = [];
    foreach ($all as $d) {
        foreach ($d['brands'] as $x) {
            $b[$x] = true;
        }
    }
    $b = array_keys($b);
    natcasesort($b);
    return array_values($b);
}

/**
 * One dealership's cars for its page: newest first or by price, filtered by condition, model and price.
 * Returns [cars (with first desk), total matching, models in stock].
 */
function sdDirDealerCars(int $dealerId, array $f, int $limit = 12): array
{
    require_once __DIR__ . '/listing-helpers.php';
    $pdo = Database::getInstance();
    $w = ["c.dealer_id = ?", "c.status = 'active'", sdPublicCarSql('c')];
    $v = [$dealerId];
    if (isset(SD_DIR_STOCK[$f['cond'] ?? ''])) { $w[] = 'c.condition_type = ?'; $v[] = $f['cond']; }
    if (($f['model'] ?? '') !== '')            { $w[] = 'c.model = ?';          $v[] = $f['model']; }
    if (($f['max'] ?? 0) > 0)                  { $w[] = 'c.price <= ?';         $v[] = (int) $f['max']; }
    $where = implode(' AND ', $w);
    $order = match ($f['sort'] ?? 'new') { 'lo' => 'c.price ASC, c.id DESC', 'hi' => 'c.price DESC, c.id DESC', default => 'c.created_at DESC, c.id DESC' };

    $st = $pdo->prepare("SELECT COUNT(*) FROM cars c WHERE {$where}");
    $st->execute($v);
    $total = (int) $st->fetchColumn();

    $st = $pdo->prepare("SELECT c.id, c.slug AS car_slug, c.make, c.model, c.variant, c.year, c.price, c.mileage,
                                c.condition_type, c.body_type, c.fuel_type, c.transmission, c.drivetrain, c.image_urls
                         FROM cars c WHERE {$where} ORDER BY {$order} LIMIT " . max(1, min(48, $limit)));
    $st->execute($v);
    $cars = sdAttachFirstDesks($pdo, $st->fetchAll(PDO::FETCH_ASSOC));

    $st = $pdo->prepare("SELECT c.model, COUNT(*) FROM cars c WHERE c.dealer_id = ? AND c.status = 'active' AND " . sdPublicCarSql('c') . "
                         AND c.model <> '' GROUP BY c.model ORDER BY c.model");
    $st->execute([$dealerId]);
    return [$cars, $total, $st->fetchAll(PDO::FETCH_KEY_PAIR)];
}
