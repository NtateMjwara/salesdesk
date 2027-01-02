<?php
/**
 * SalesDesk — Eastvaal Motor Group stock  (0063, brand importer "eastvaal")
 *
 * Eastvaal Motor Group (www.eastvaal.co.za: 13 dealerships in Mpumalanga, North West and Gauteng: Witbank, Middelburg,
 * Secunda, Bethal, Potchefstroom, Edenvale) runs its site on WordPress built by webeng, like NTT's; robots.txt allows
 * everything. Decided with Sfiso, 11 Dec 2026 (docs/decisions/brand-importers.md, "Eastvaal Motor Group"): build it now,
 * new, used and demo cars, same as Alpine. Built from the SMG importer's structure (Alpine's line) with NTT's way of
 * reading a webeng site. How it reads the site:
 *
 *   1. WordPress's public feed (/wp-json/wp/v2/): the dealer terms (Eastvaal's 13 dealerships), the condition terms
 *      (new, used, demo), the dealership pages (54 brand pages, each under a dealer term) and the car list (used-cars,
 *      100 a request, ~7 requests, with each car's dealership, condition and when it last changed).
 *   2. Each car's own page: price, year, mileage, specs, features, dealer comments, stock number and photos (on
 *      cdn.cmscloud.co.za). Only pages that are new or changed since they were last read (and each again after
 *      SD_EASTVAAL_RECHECK_DAYS), one at a time with a pause; a car is imported once its page has been read.
 *   3. One dealership page per dealer term (every SD_EASTVAAL_ADDRESS_DAYS): its address and map position.
 *
 * A car is gone after two complete car-list reads without it. Never stored: the dealerships' phone numbers.
 * Guard: sdEastvaalReady() (0063).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_EASTVAAL_SITE         = 'https://www.eastvaal.co.za';
const SD_EASTVAAL_PHOTO_HOST   = 'https://cdn.cmscloud.co.za/stock-images/';
const SD_EASTVAAL_USER_AGENT   = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_EASTVAAL_FEED_PAGE    = 100;
const SD_EASTVAAL_MAX_PAGES    = 40;
const SD_EASTVAAL_PAUSE_US     = 1_000_000;    // between requests
const SD_EASTVAAL_RECHECK_DAYS = 14;           // read each car's page again this often
const SD_EASTVAAL_MAX_ATTEMPTS = 5;            // failed page reads in a row before a car's page is left alone
const SD_EASTVAAL_ADDRESS_DAYS = 30;           // read a dealership's address again this often
const SD_EASTVAAL_GONE_AFTER   = 2;            // complete reads in a row without a car before it counts as gone
const SD_EASTVAAL_FRESH_HOURS  = 72;           // a dealership import only marks cars sold if the copy is this fresh
const SD_EASTVAAL_REF_PREFIX   = 'eastvaal:';  // vehicle_imports.source_ref = 'eastvaal:<dealer term id>'
const SD_EASTVAAL_DEMO_MAX_KM  = 30000;        // a "demo" with more than this is imported as used (EastvaalImporter)

/** The 0063 tables and the new-car commission columns exist. */
function sdEastvaalReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('eastvaal_branches', 'eastvaal_stock', 'eastvaal_crawls', 'eastvaal_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * One request to www.eastvaal.co.za: WordPress's standard feed (/wp-json/wp/v2/: never webeng's private endpoint), a car
 * page (/used-car/…/) or a dealership page (/dealership/…/). Redirects aren't followed.
 * @return array{code:int, body:?string, error:string, total:?int}
 */
function sdEastvaalFetch(string $path): array
{
    $out = ['code' => 0, 'body' => null, 'error' => '', 'total' => null];
    if (!preg_match('~^/(wp-json/wp/v2/(used-cars|condition|dealer|dealerships)\?[a-z0-9_=&,%]+|(used-car|dealership)/[a-z0-9-]+/)$~i', $path)) {
        $out['error'] = 'Not an Eastvaal address SalesDesk reads.';
        return $out;
    }
    $json  = str_starts_with($path, '/wp-json/');
    $total = null;
    $ch = curl_init(SD_EASTVAAL_SITE . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => SD_EASTVAAL_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXFILESIZE    => 20 * 1024 * 1024,
        CURLOPT_HTTPHEADER     => [$json ? 'Accept: application/json' : 'Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                                   'Accept-Language: en-ZA,en;q=0.9'],
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$total): int {
            if (stripos($line, 'x-wp-total:') === 0) {
                $total = (int) trim(substr($line, 11));
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    $out['code']  = $code;
    $out['total'] = $total;
    if (!is_string($body) || $err !== '' || $code < 200 || $code >= 300) {
        $out['error'] = $err !== '' ? $err : "HTTP {$code}";
        return $out;
    }
    $out['body'] = $body;
    return $out;
}

/** Trimmed, decoded string or null. */
function sdEastvaalStr(mixed $v, int $max = 255): ?string
{
    if (!is_scalar($v)) {
        return null;
    }
    $s = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $v), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '', " \u{200B}");
    return $s !== '' ? mb_substr($s, 0, $max) : null;
}

/** "EV Motors, Herman Street, Meadowdale, Germiston, South Africa" → street, city, province, postal code (as for NTT). */
function sdEastvaalParseAddress(string $raw): array
{
    require_once __DIR__ . '/admin_scope.php';
    $parts = array_values(array_filter(array_map('trim', explode(',', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'))), static fn($p) => $p !== ''));
    $province = $postal = $city = null;
    $parts = array_values(array_filter($parts, static fn($p) => strcasecmp($p, 'South Africa') !== 0));
    foreach ($parts as $i => $p) {
        foreach (SD_PROVINCES as $known) {
            if (strcasecmp(str_replace('-', ' ', $known), str_replace('-', ' ', $p)) === 0) {
                $province = $known;
                unset($parts[$i]);
                continue 2;
            }
        }
        if (preg_match('/^\d{4}$/', $p)) {
            $postal = $p;
            unset($parts[$i]);
        }
    }
    $parts = array_values($parts);
    if (count($parts) >= 2) {
        $city = array_pop($parts);
    }
    $street = trim((string) preg_replace('/&\s*,\s*/', '& ', implode(', ', $parts)));
    return ['street' => $street !== '' ? mb_substr($street, 0, 120) : null, 'city' => $city !== null ? mb_substr($city, 0, 80) : null,
            'province' => $province, 'postal_code' => $postal];
}

/**
 * Eastvaal's street addresses start with the business's name ("NISSAN Eastvaal Motors, Moses Kotane Street", "EV
 * Motors, Herman Street, Meadowdale") and sometimes end in "&": the name goes when the first part has no number and no
 * street word, and the "&" goes.
 */
function sdEastvaalTidyStreet(?string $street): ?string
{
    $parts = array_values(array_filter(array_map(static fn($p) => trim($p, " \t&"), explode(',', (string) $street)), static fn($p) => $p !== ''));
    $streetWord = '/\d|\b(street|str|st|road|rd|avenue|ave|drive|dr|cnr|corner|crescent|way|lane|boulevard|blvd|highway|close)\b/i';
    if (count($parts) > 1 && !preg_match($streetWord, $parts[0])) {
        array_shift($parts);
    }
    $out = trim(implode(', ', $parts));
    return $out !== '' ? mb_substr($out, 0, 120) : null;
}

/** A dealership page's address and map position (schema.org AutomotiveBusiness), or null. */
function sdEastvaalParseDealershipPage(string $html): ?array
{
    if (!preg_match_all('~<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $ld)) {
        return null;
    }
    foreach ($ld[1] as $j) {
        $o = json_decode($j, true);
        if (!is_array($o) || !str_contains(json_encode($o['@type'] ?? ''), 'Automotive')) {
            continue;
        }
        // Brackets hold brand lists with commas ("Eastvaal Motors Middelburg Multi (Kia, Hyundai, Haval/ GWM), Morkel Street").
        $a   = sdEastvaalParseAddress((string) preg_replace('/\s*\([^)]*\)/', '', (string) ($o['address']['streetAddress'] ?? '')));
        $loc = trim((string) ($o['address']['addressLocality'] ?? ''));
        $pc  = trim((string) ($o['address']['postalCode'] ?? ''));
        $lat = is_numeric($o['geo']['latitude'] ?? null) ? round((float) $o['geo']['latitude'], 6) : null;
        $lng = is_numeric($o['geo']['longitude'] ?? null) ? round((float) $o['geo']['longitude'], 6) : null;
        return [
            'street'      => sdEastvaalTidyStreet($a['street']),
            'city'        => $a['city'] ?? ($loc !== '' ? mb_substr($loc, 0, 80) : null),
            'postal_code' => $a['postal_code'] ?? (preg_match('/^\d{4}$/', $pc) ? $pc : null),
            'latitude'    => $lat !== null && $lat != 0.0 && abs($lat) <= 90 ? $lat : null,
            'longitude'   => $lng !== null && $lng != 0.0 && abs($lng) <= 180 ? $lng : null,
        ];
    }
    return null;
}

/**
 * The variant line repeats the model at its start ("2 MAZDA2 1.5 INDIVIDUAL PLUS / HAZUMI A/T 5DR" for a MAZDA 2,
 * "H2/JOLION JOLION 1.5T CITY PLUS 7DCT" for a HAVAL JOLION): those leading words are dropped.
 */
function sdEastvaalVariant(?string $variant, string $make, string $model): ?string
{
    $words = preg_split('/\s+/u', trim((string) $variant)) ?: [];
    $name  = mb_strtolower(str_replace(' ', '', $make . $model));
    $bare  = mb_strtolower(str_replace(' ', '', (string) preg_replace('/^' . preg_quote($make, '/') . '\s*/i', '', $model)));
    // A leading word that is part of the make and model ("2", "MAZDA2"), or holds the model ("H2/JOLION" for JOLION).
    while (count($words) > 1 && $name !== ''
        && (str_contains($name, mb_strtolower($words[0])) || (mb_strlen($bare) >= 3 && str_contains(mb_strtolower($words[0]), $bare)))) {
        array_shift($words);
    }
    $v = trim(implode(' ', $words));
    return $v !== '' ? mb_substr($v, 0, 150) : null;
}

/**
 * Read a car page: the schema.org Car (price, colour, body), the specification list ("Make:", "Model:", "Mileage:",
 * "Year:", "Fuel Type:", "Transmission:", "Colour:", "Engine:", "Power:", "Doors:", "Seats:", "Drivetrain:", "Stock
 * Number:"), the variant line under the title, the features, the dealer comments and the gallery photos (the
 * "unloaded-gallery-image" slides that aren't thumbnails). @return array{ok:bool, error:string, row:?array}
 */
function sdEastvaalParseCarPage(string $html): array
{
    $car = null;
    if (preg_match_all('~<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $ld)) {
        foreach ($ld[1] as $j) {
            $o = json_decode($j, true);
            if (is_array($o) && in_array('Car', (array) ($o['@type'] ?? []), true)) {
                $car = $o;
            }
        }
    }
    if ($car === null) {
        return ['ok' => false, 'error' => 'No car details on the page (the page layout may have changed, or the car has gone).', 'row' => null];
    }
    $spec = [];
    if (preg_match_all('~<span class="text-gray-500 text-sm">\s*([^<:]+):\s*</span>\s*<span class="[^"]*font-bold[^"]*">(.*?)</span>~s', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as [, $label, $value]) {
            $spec[strtolower(trim($label))] ??= sdEastvaalStr($value, 255);
        }
    }
    $make  = $spec['make'] ?? sdEastvaalStr($car['brand']['name'] ?? null, 80);
    $model = $spec['model'] ?? null;
    $variantRaw = preg_match('~<h1[^>]*>[^<]*</h1>\s*<p class="text-gray-500[^"]*">(.*?)</p>~s', $html, $v) ? sdEastvaalStr($v[1], 200) : null;
    if ($make !== null && $model === null) {
        // Some pages leave the model out (11 Dec 2026: 11 of 654, e.g. "HYUNDAI PALISADE R2.2 7 Seater Elite 8AT"): take it
        // from the car's name. The vehicle names split a model they know; otherwise the first word is the model.
        $name = sdEastvaalStr(preg_replace('/^' . preg_quote($make, '/') . '\s+/i', '', (string) ($car['name'] ?? '')), 200) ?? $variantRaw;
        $half = $name !== null ? preg_split('/\s+/u', $name) ?: [] : [];
        if (count($half) >= 4 && count($half) % 2 === 0
            && implode(' ', array_slice($half, 0, count($half) / 2)) === implode(' ', array_slice($half, count($half) / 2))) {
            $name = implode(' ', array_slice($half, 0, count($half) / 2));          // "X Y X Y" → "X Y"
        }
        $words = $name !== null ? preg_split('/\s+/u', $name) ?: [] : [];
        if ($words) {
            require_once __DIR__ . '/vehicle_vocab.php';
            $known = sdVocabReady() ? sdVocabNormalise($make, implode(' ', $words), '') : null;
            if ($known !== null && $known['model_known']) {
                $model = $known['model'];
                $variantRaw = $known['variant'] !== '' ? $known['variant'] : null;
            } else {
                $model = array_shift($words);
                $variantRaw = $words ? implode(' ', $words) : null;
            }
        }
    }
    if ($make === null || $model === null) {
        return ['ok' => false, 'error' => 'The page has no make or model (the page layout may have changed).', 'row' => null];
    }
    // The model often starts with the make ("MAZDA 2" for a MAZDA): keep what follows when there's something left.
    if (stripos($model, $make . ' ') === 0 && mb_strlen($model) > mb_strlen($make) + 1) {
        $model = trim(mb_substr($model, mb_strlen($make) + 1));
    }
    $num   = static fn(?string $s): ?int => ($d = preg_replace('/\D/', '', (string) $s)) !== '' && $d !== null ? (int) $d : null;
    $year  = $num($spec['year'] ?? null) ?? (int) ($car['modelDate'] ?? 0);
    $km    = $num($spec['mileage'] ?? null);
    $price = is_numeric($car['offers']['price'] ?? null) && (float) $car['offers']['price'] > 0 ? round((float) $car['offers']['price'], 2) : null;
    $eng   = (string) ($spec['engine'] ?? '');
    $cc    = preg_match('/(\d+(?:\.\d+)?)\s*L\b/i', $eng, $e) ? (int) round((float) $e[1] * 1000) : (preg_match('/(\d{3,5})\s*cc/i', $eng, $e) ? (int) $e[1] : null);
    $kw    = $num($spec['power'] ?? null);
    $doors = $num($spec['doors'] ?? null) ?? (int) ($car['numberOfDoors'] ?? 0);
    $seats = $num($spec['seats'] ?? null);
    $body  = $spec['body type'] ?? null;
    if ($body === null || strcasecmp($body, 'Uncategorised') === 0) {
        // "Hatchback 5-door 4X2" → "Hatchback" (the vehicle names map these)
        $config = (string) ($car['vehicleConfiguration'] ?? '');
        $body = $config !== '' ? sdEastvaalStr(preg_replace('/\s*\d+-door\b.*$/i', '', $config), 60) : null;
    }
    if ($body !== null && stripos($body, 'uncategori') !== false) {
        $body = null;                                                    // Eastvaal's placeholder, not a body type
    }
    $stock = (string) ($spec['stock number'] ?? '');
    $stock = $stock !== '' ? (string) array_slice(explode('|', $stock), -1)[0] : '';

    $features = [];
    if (preg_match('~>Features</h3>(.*?)<h3~s', $html, $f)
        && preg_match_all('~<div class="flex items-center text-gray-600[^"]*">(.*?)</div>~s', $f[1], $items)) {
        foreach ($items[1] as $it) {
            if (($t = sdEastvaalStr(preg_replace('~<svg\b.*?</svg>~s', '', $it), 80)) !== null) {
                $features[] = $t;
            }
        }
    }
    $comments = null;
    if (preg_match('~>Dealer Comments</h3>(.*?)(?:<hr\b|<h3\b)~s', $html, $c)) {
        $comments = trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", $c[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: null;
    }
    $images = [];
    if (preg_match_all('/<img\b[^>]*>/i', $html, $imgs)) {
        foreach ($imgs[0] as $tag) {
            if (!str_contains($tag, 'unloaded-gallery-image') || preg_match('/alt="[^"]*thumb\s*"/i', $tag)
                || !preg_match('/\bsrc="([^"]+)"/', $tag, $src)) {
                continue;
            }
            $u = html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (str_starts_with($u, SD_EASTVAAL_PHOTO_HOST) && strlen($u) <= 500 && !in_array($u, $images, true)) {
                $images[] = $u;
            }
        }
    }
    return ['ok' => true, 'error' => '', 'row' => [
        'stock_no'     => $stock !== '' ? mb_substr($stock, 0, 60) : null,
        'make'         => mb_substr($make, 0, 80),
        'model'        => mb_substr($model, 0, 100),
        'variant'      => sdEastvaalVariant($variantRaw, $make, (string) ($spec['model'] ?? $model)),
        'year'         => $year >= 1950 && $year <= 2100 ? $year : null,
        'price'        => $price,
        'mileage'      => $km !== null && $km < 2_000_000 ? $km : null,
        'colour'       => $spec['colour'] ?? sdEastvaalStr($car['color'] ?? null, 80),
        'fuel_type'    => isset($spec['fuel type']) ? mb_substr($spec['fuel type'], 0, 40) : null,
        'transmission' => isset($spec['transmission']) ? mb_substr($spec['transmission'], 0, 40) : null,
        'drive'        => isset($spec['drivetrain']) ? mb_substr($spec['drivetrain'], 0, 40) : null,
        'body_type'    => $body,
        'engine_cc'    => $cc !== null && $cc > 300 && $cc < 20000 ? $cc : null,
        'power_kw'     => $kw !== null && $kw > 0 && $kw < 2000 ? $kw : null,
        'doors'        => $doors > 0 && $doors < 10 ? $doors : null,
        'seats'        => $seats !== null && $seats > 0 && $seats < 60 ? $seats : null,
        'features'     => $features ? mb_substr(implode(', ', $features), 0, 4000) : null,
        'description'  => $comments !== null ? mb_substr($comments, 0, 8000) : null,
        'image_urls'   => json_encode(array_slice($images, 0, 60), JSON_UNESCAPED_SLASHES),
    ]];
}

/** SQL condition for cars that can be imported: page read, at a dealership, still on Eastvaal's site. */
function sdEastvaalImportableSql(string $alias = ''): string
{
    $a = $alias !== '' ? $alias . '.' : '';
    return "{$a}gone_at IS NULL AND {$a}detail_fetched_at IS NOT NULL AND {$a}branch_id IS NOT NULL AND {$a}department IS NOT NULL";
}

/** The path of a feed request. */
function sdEastvaalFeedPath(string $route, array $query): string
{
    return '/wp-json/wp/v2/' . $route . '?' . http_build_query($query);
}

/**
 * The nightly read until $deadline: terms, dealership pages, the car list, car pages, then addresses. $fetch is
 * injectable for tests (fn(string $path): array shaped like sdEastvaalFetch). @return list<string> log lines
 */
function sdEastvaalCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdEastvaalFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO eastvaal_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM eastvaal_crawls WHERE id = {$crawlId}")->fetchColumn();
    $json = static function (string $path) use ($fetch): ?array {
        $r = $fetch($path);
        if ($r['body'] === null && $r['code'] !== 404) {           // one retry, a little later
            usleep(5 * SD_EASTVAAL_PAUSE_US);
            $r = $fetch($path);
        }
        $d = $r['body'] !== null ? json_decode($r['body'], true) : null;
        return is_array($d) ? ['data' => $d, 'total' => $r['total']] : null;
    };

    // ── 1. Terms: conditions and dealerships; one dealership page per dealership (for its address) ──
    $conds = [];
    foreach (($json(sdEastvaalFeedPath('condition', ['per_page' => 100, '_fields' => 'id,slug']))['data'] ?? []) as $c) {
        $slug = strtolower((string) ($c['slug'] ?? ''));
        $conds[(int) ($c['id'] ?? 0)] = match (true) {
            str_contains($slug, 'demo') => 'demo',
            str_contains($slug, 'new')  => 'new',
            str_contains($slug, 'used') => 'used',
            default                     => null,
        };
    }
    usleep(SD_EASTVAAL_PAUSE_US);
    $dealers = $json(sdEastvaalFeedPath('dealer', ['per_page' => 100, '_fields' => 'id,name,slug']))['data'] ?? [];
    usleep(SD_EASTVAAL_PAUSE_US);
    $pages = $json(sdEastvaalFeedPath('dealerships', ['per_page' => 100, '_fields' => 'id,link,dealer']))['data'] ?? [];
    $pageFor = [];
    foreach ($pages as $p) {
        $link = (string) ($p['link'] ?? '');
        foreach ((array) ($p['dealer'] ?? []) as $termId) {
            if (preg_match('~^' . preg_quote(SD_EASTVAAL_SITE, '~') . '/dealership/[a-z0-9-]+/$~i', $link)) {
                $pageFor[(int) $termId] = $link;                  // the feed lists newest first: the oldest page wins
            }
        }
    }
    $up = $pdo->prepare("
        INSERT INTO eastvaal_branches (branch_id, name, slug, page_url, first_seen_at, last_seen_at) VALUES (?, ?, ?, ?, NOW(), NOW())
        ON DUPLICATE KEY UPDATE name = VALUES(name), slug = VALUES(slug), page_url = COALESCE(VALUES(page_url), page_url), last_seen_at = NOW()
    ");
    foreach ($dealers as $d) {
        $id = (int) ($d['id'] ?? 0);
        $name = sdEastvaalStr($d['name'] ?? null, 150);
        if ($id > 0 && $name !== null) {
            $up->execute([$id, $name, sdEastvaalStr($d['slug'] ?? null, 150), $pageFor[$id] ?? null]);
        }
    }
    if (!$conds || !$dealers) {
        $lines[] = 'Couldn’t read Eastvaal’s condition or dealership list; using what was read before.';
        $conds = $conds ?: [];
    }

    // ── 2. The car list: dealership, condition, last change ──
    $up = $pdo->prepare("
        INSERT INTO eastvaal_stock (post_id, branch_id, url, title, department, source_modified, first_seen_at, last_seen_at, missed_reads, gone_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE branch_id = VALUES(branch_id), url = VALUES(url), title = VALUES(title),
            department = COALESCE(VALUES(department), department), source_modified = VALUES(source_modified),
            last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
    ");
    $seen = [];
    $reported = 0;
    $complete = false;
    for ($page = 1; $page <= SD_EASTVAAL_MAX_PAGES; $page++) {
        if (microtime(true) >= $deadline) {
            $lines[] = "Out of time after {$page} page(s) of the car list.";
            break;
        }
        usleep(SD_EASTVAAL_PAUSE_US);
        $res = $json(sdEastvaalFeedPath('used-cars', ['per_page' => SD_EASTVAAL_FEED_PAGE, 'page' => $page, 'orderby' => 'id',
                                                       'order' => 'asc', '_fields' => 'id,link,modified_gmt,title,condition,dealer']));
        if ($res === null) {
            $lines[] = "Couldn’t read page {$page} of Eastvaal’s car list. The copy is incomplete this run.";
            break;
        }
        $reported = max($reported, (int) ($res['total'] ?? 0));
        foreach ($res['data'] as $v) {
            $id   = (int) ($v['id'] ?? 0);
            $link = (string) ($v['link'] ?? '');
            if ($id <= 0 || isset($seen[$id]) || !preg_match('~^' . preg_quote(SD_EASTVAAL_SITE, '~') . '/used-car/[a-z0-9-]+/$~i', $link)) {
                continue;
            }
            $dept = null;
            foreach ((array) ($v['condition'] ?? []) as $cid) {
                $dept ??= $conds[(int) $cid] ?? null;
            }
            $mod = (string) ($v['modified_gmt'] ?? '');
            $seen[$id] = true;
            $terms = array_values((array) ($v['dealer'] ?? []));         // a few cars have no dealership: never imported
            $up->execute([$id, $terms ? ((int) $terms[0] ?: null) : null, mb_substr($link, 0, 500),
                          sdEastvaalStr($v['title']['rendered'] ?? null, 255), $dept,
                          preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $mod) ? str_replace('T', ' ', substr($mod, 0, 19)) : null]);
        }
        if (count($res['data']) < SD_EASTVAAL_FEED_PAGE) {
            $complete = true;
            break;
        }
    }
    $total = count($seen);
    $lines[] = "Car list: {$total} car(s)" . ($reported ? " (the feed reported {$reported})" : '') . '.';

    $nc = $pdo->prepare("SELECT COUNT(*) FROM eastvaal_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();

    // ── 3. Cars not on the list: missed after a complete read that found most of the stock; gone at the second ──
    $gone   = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM eastvaal_stock WHERE gone_at IS NULL")->fetchColumn();
    if ($complete && $total > 0 && $total >= 0.5 * $active && ($reported === 0 || $total >= 0.9 * $reported)) {
        $pdo->prepare("UPDATE eastvaal_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ?")
            ->execute([$started]);
        $g = $pdo->prepare("UPDATE eastvaal_stock SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?");
        $g->execute([SD_EASTVAAL_GONE_AFTER]);
        $gone = $g->rowCount();
        $lines[] = "{$newCars} new car(s) on the site, {$gone} gone from it.";
    } else {
        $complete = false;
        $lines[] = "{$newCars} new car(s). Nothing marked gone, because the car list wasn’t read in full.";
    }

    // ── 4. Car pages (cars at dealerships on SalesDesk first) ──
    ['read' => $read, 'failed' => $failed, 'left' => $left] = sdEastvaalReadPages($deadline, null, $fetch);
    $lines[] = "Read {$read} car page(s)" . ($failed ? ", {$failed} failed" : '') . ($left ? ", {$left} left for the next run" : '') . '.';

    // ── 5. Addresses: one dealership page per dealership, every SD_EASTVAAL_ADDRESS_DAYS ──
    $due = $pdo->query("
        SELECT branch_id, page_url FROM eastvaal_branches
        WHERE page_url IS NOT NULL AND (address_read_at IS NULL OR address_read_at < NOW() - INTERVAL " . SD_EASTVAAL_ADDRESS_DAYS . " DAY)
    ")->fetchAll();
    $setAddr = $pdo->prepare("
        UPDATE eastvaal_branches SET street_line1 = ?, city = ?, postal_code = ?, latitude = ?, longitude = ?, address_read_at = NOW()
        WHERE branch_id = ?
    ");
    $addresses = 0;
    foreach ($due as $b) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_EASTVAAL_PAUSE_US);
        $r = $fetch((string) parse_url((string) $b['page_url'], PHP_URL_PATH));
        $a = $r['body'] !== null ? sdEastvaalParseDealershipPage($r['body']) : null;
        if ($a !== null) {
            $setAddr->execute([$a['street'], $a['city'], $a['postal_code'], $a['latitude'], $a['longitude'], $b['branch_id']]);
            $addresses++;
        }
    }
    if ($addresses) {
        $lines[] = "Read {$addresses} dealership address(es).";
    }

    $pdo->prepare("
        UPDATE eastvaal_crawls SET finished_at = NOW(), complete = ?, listed = ?, reported = ?, new_cars = ?, gone_cars = ?,
               pages_read = ?, pages_failed = ?, pages_left = ?, note = ?
        WHERE id = ?
    ")->execute([$complete ? 1 : 0, $total, $reported, $newCars, $gone, $read, $failed, $left,
                 mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM eastvaal_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/**
 * Read the car pages that are due until $deadline: cars at Eastvaal dealerships listed on SalesDesk first, and within
 * each group new cars, then cars changed since their page was read, then pages not read for SD_EASTVAAL_RECHECK_DAYS.
 * $branchIds limits it to those dealerships (used when they're added on SalesDesk). @return array{read:int, failed:int, left:int}
 */
function sdEastvaalReadPages(float $deadline, ?array $branchIds = null, ?callable $fetch = null): array
{
    $fetch ??= 'sdEastvaalFetch';
    $pdo  = Database::getInstance();
    $only = '';
    $args = [SD_EASTVAAL_MAX_ATTEMPTS];
    if ($branchIds !== null) {
        $branchIds = array_values(array_unique(array_filter(array_map('intval', $branchIds), static fn($i) => $i > 0)));
        if (!$branchIds) {
            return ['read' => 0, 'failed' => 0, 'left' => 0];
        }
        $only = ' AND s.branch_id IN (' . implode(',', array_fill(0, count($branchIds), '?')) . ')';
        $args = array_merge($args, $branchIds);
    }
    $q = $pdo->prepare("
        SELECT s.post_id, s.url FROM eastvaal_stock s
        LEFT JOIN eastvaal_dealer_branches b ON b.branch_id = s.branch_id
        WHERE s.gone_at IS NULL AND s.detail_attempts < ?{$only}
          AND (s.detail_fetched_at IS NULL
               OR (s.source_modified IS NOT NULL AND (s.detail_modified IS NULL OR s.source_modified > s.detail_modified))
               OR s.detail_fetched_at < NOW() - INTERVAL " . SD_EASTVAAL_RECHECK_DAYS . " DAY)
        ORDER BY b.branch_id IS NULL, s.detail_fetched_at IS NOT NULL, s.detail_fetched_at, s.first_seen_at
        LIMIT 5000
    ");
    $q->execute($args);
    $cols = ['stock_no', 'make', 'model', 'variant', 'year', 'price', 'mileage', 'colour', 'fuel_type', 'transmission', 'drive',
             'body_type', 'engine_cc', 'power_kw', 'doors', 'seats', 'features', 'description', 'image_urls'];
    $save = $pdo->prepare("
        UPDATE eastvaal_stock SET " . implode(', ', array_map(static fn($c) => "`{$c}` = ?", $cols)) . ",
               detail_fetched_at = NOW(), detail_modified = source_modified, detail_attempts = 0, detail_error = NULL
        WHERE post_id = ?
    ");
    $fail = $pdo->prepare("UPDATE eastvaal_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE post_id = ?");
    $due = $q->fetchAll();
    $read = $failed = 0;
    foreach ($due as $i => $car) {
        if (microtime(true) >= $deadline) {
            break;
        }
        if ($i > 0) {
            usleep(SD_EASTVAAL_PAUSE_US);
        }
        $r = $fetch((string) parse_url((string) $car['url'], PHP_URL_PATH));
        if ($r['body'] === null) {
            $failed++;
            $fail->execute([mb_substr($r['code'] === 404 ? 'The car’s page is gone (404).' : $r['error'], 0, 255), $car['post_id']]);
            continue;
        }
        $p = sdEastvaalParseCarPage($r['body']);
        if (!$p['ok']) {
            $failed++;
            $fail->execute([mb_substr($p['error'], 0, 255), $car['post_id']]);
            continue;
        }
        $save->execute([...array_map(static fn($c) => $p['row'][$c], $cols), $car['post_id']]);
        $read++;
    }
    return ['read' => $read, 'failed' => $failed, 'left' => max(0, count($due) - $read - $failed)];
}

/**
 * Eastvaal's dealerships with at least one car that can be imported, with the address from their dealership page.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, street:?string,
 *              city:?string, postal_code:?string, lat:?float, lng:?float}>
 */
function sdEastvaalBranches(): array
{
    if (!sdEastvaalReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT s.branch_id, b.name, b.street_line1, b.city, b.postal_code, b.latitude, b.longitude, COUNT(*) AS cars,
               SUM(s.department = 'new') AS n_new, SUM(s.department = 'used') AS n_used, SUM(s.department = 'demo') AS n_demo
        FROM eastvaal_stock s LEFT JOIN eastvaal_branches b ON b.branch_id = s.branch_id
        WHERE " . sdEastvaalImportableSql('s') . "
        GROUP BY s.branch_id, b.name, b.street_line1, b.city, b.postal_code, b.latitude, b.longitude
        ORDER BY b.name
    ")->fetchAll();
    return array_map(static fn($r) => [
        'client_id'   => (int) $r['branch_id'],
        'name'        => (string) ($r['name'] ?: 'Eastvaal dealership ' . $r['branch_id']),
        'cars'        => (int) $r['cars'],
        'new'         => (int) $r['n_new'],
        'used'        => (int) $r['n_used'],
        'demo'        => (int) $r['n_demo'],
        'province'    => sdEastvaalProvince((string) $r['city'], (string) $r['postal_code']),
        'street'      => $r['street_line1'] !== null ? (string) $r['street_line1'] : null,
        'city'        => $r['city'] !== null ? (string) $r['city'] : null,
        'postal_code' => $r['postal_code'] !== null ? (string) $r['postal_code'] : null,
        'lat'         => $r['latitude'] !== null ? (float) $r['latitude'] : null,
        'lng'         => $r['longitude'] !== null ? (float) $r['longitude'] : null,
    ], $rows);
}

/** Province of an Eastvaal dealership from its town (their towns: Mpumalanga, North West, Gauteng). */
function sdEastvaalProvince(string $city, string $postal = ''): ?string
{
    $c = mb_strtolower($city);
    return match (true) {
        $c === ''                                                                     => null,
        (bool) preg_match('/witbank|emalahleni|middelburg|secunda|bethal|ermelo|nelspruit|mbombela|trichardt/', $c) => 'Mpumalanga',
        (bool) preg_match('/potchefstroom|klerksdorp|rustenburg|mahikeng/', $c)      => 'North West',
        (bool) preg_match('/germiston|edenvale|johannesburg|pretoria|meadowdale|benoni|boksburg/', $c) => 'Gauteng',
        default                                                                       => null,
    };
}

/** Names for Eastvaal dealer term ids. @return array<int,string> */
function sdEastvaalBranchNames(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
    if (!$ids || !sdEastvaalReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT branch_id, name FROM eastvaal_branches WHERE branch_id IN ({$ph})");
    $s->execute($ids);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$id, $name]) {
        $out[(int) $id] = (string) $name;
    }
    foreach ($ids as $id) {
        $out[$id] ??= 'Eastvaal dealership ' . $id;
    }
    return $out;
}

/**
 * How fresh the copy is.
 * @return array{ready:bool, last_run:?array, last_complete:?string, fresh:bool, cars:int, new:int, used:int, demo:int, listed:int, read:int, waiting:int}
 */
function sdEastvaalStatus(): array
{
    $out = ['ready' => sdEastvaalReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0, 'listed' => 0, 'read' => 0, 'waiting' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM eastvaal_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM eastvaal_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_EASTVAAL_FRESH_HOURS * 3600;
    $c = $pdo->query("
        SELECT COUNT(*) AS cars, SUM(department = 'new') AS n, SUM(department = 'used') AS u, SUM(department = 'demo') AS d
        FROM eastvaal_stock WHERE " . sdEastvaalImportableSql())->fetch();
    $out['cars'] = (int) ($c['cars'] ?? 0);
    $out['new']  = (int) ($c['n'] ?? 0);
    $out['used'] = (int) ($c['u'] ?? 0);
    $out['demo'] = (int) ($c['d'] ?? 0);
    $l = $pdo->query("SELECT COUNT(*) AS l, SUM(detail_fetched_at IS NOT NULL) AS r FROM eastvaal_stock WHERE gone_at IS NULL")->fetch();
    $out['listed']  = (int) ($l['l'] ?? 0);
    $out['read']    = (int) ($l['r'] ?? 0);
    $out['waiting'] = $out['listed'] - $out['read'];
    return $out;
}

/** The Eastvaal dealership a SalesDesk dealership lists, or null. */
function sdEastvaalDealerBranch(int $dealerId): ?int
{
    if (!sdEastvaalReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT branch_id FROM eastvaal_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/**
 * Another SalesDesk dealership already listing this Eastvaal dealership, with Eastvaal import still switched on for
 * it (offline ones included). One each way, so the same cars are never listed twice.
 * @return array{id:int, company_name:string}|null
 */
function sdEastvaalBranchClaimedBy(int $clientId, int $exceptDealerId): ?array
{
    if (!sdEastvaalReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM eastvaal_dealer_branches hb
        JOIN dealers d ON d.id = hb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'eastvaal'
        WHERE hb.branch_id = ? AND hb.dealer_id <> ?
        LIMIT 1
    ");
    $s->execute([$clientId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/**
 * Record which Eastvaal dealership a SalesDesk dealership lists (replacing its previous one; the importer then marks
 * the previous one's cars sold). A link held by a dealership with Eastvaal switched off moves here (callers check
 * sdEastvaalBranchClaimedBy first). Audited when it changes.
 */
function sdEastvaalLinkBranch(int $dealerId, int $clientId, ?int $actorId): void
{
    if (!sdEastvaalReady() || $clientId <= 0) {
        return;
    }
    $before = sdEastvaalDealerBranch($dealerId);
    if ($before === $clientId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM eastvaal_dealer_branches WHERE dealer_id = ? OR branch_id = ?")->execute([$dealerId, $clientId]);
    $pdo->prepare("INSERT INTO eastvaal_dealer_branches (branch_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$clientId, $dealerId, $actorId]);
    writeAuditLog('dealer.eastvaal_branch', 'dealer', $dealerId, ['branch_id' => $before],
        ['branch_id' => $clientId, 'name' => sdEastvaalBranchNames([$clientId])[$clientId] ?? null], $actorId);
}

/**
 * Commission for a dealership's new Eastvaal cars: 'used' (used and demo) and 'new' (brand-new), each
 * ['type' => fixed|percentage, 'value' => float] or null when it has none yet.
 * @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}}
 */
function sdEastvaalDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdEastvaalReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'eastvaal'
    ");
    $s->execute([$dealerId]);
    if ($r = $s->fetch()) {
        if ((float) $r['default_commission_value'] > 0) {
            $out['used'] = ['type' => (string) $r['default_commission_type'], 'value' => (float) $r['default_commission_value']];
        }
        if ((float) $r['new_commission_value'] > 0) {
            $out['new'] = ['type' => (string) $r['new_commission_type'], 'value' => (float) $r['new_commission_value']];
        }
    }
    return $out;
}

/** Remember a dealership's two Eastvaal commissions (for its new cars from the nightly job). */
function sdEastvaalSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdEastvaalReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'eastvaal'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/**
 * Check a commission pair. @return string '' if fine, else the message to show.
 */
function sdEastvaalCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. Eastvaal’s stock doesn’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/**
 * Dealerships the nightly job refreshes: Eastvaal switched on (offline ones too, so their stock is current when they
 * go live), with their Eastvaal dealership and commissions.
 * @return list<array{dealer_id:int, company_name:string, client_id:?int, commission:array}>
 */
function sdEastvaalRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdEastvaalReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'eastvaal'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id'    => (int) $d['id'],
        'company_name' => (string) $d['company_name'],
        'client_id'    => sdEastvaalDealerBranch((int) $d['id']),
        'commission'   => sdEastvaalDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read the stock, then refresh each dealership. Returns log lines; throws when nothing worked. */
function sdEastvaalNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdEastvaalReady()) {
        return ['Eastvaal stock isn’t installed yet: run 0063 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/EastvaalImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdEastvaalCrawl($deadline - min(900, $budget * 0.4));   // the refreshes write a lot of cars: leave them time

    $status  = sdEastvaalStatus();
    $targets = sdEastvaalRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has Eastvaal import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['client_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs one Eastvaal import first (to pick its Eastvaal dealership and both commissions).";
            continue;
        }
        try {
            $r = (new EastvaalImporter())->sync($t['dealer_id'], (string) $t['client_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed, %d not listed (no photos)%s.', $name,
                $r['imported'], $r['updated'], $r['marked_sold'], $r['failed'], $r['skipped'], $r['removed'] ? ", {$r['removed']} deleted (no photos)" : '') . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'eastvaal', 'branch_id' => $t['client_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read in the last ' . SD_EASTVAAL_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, listed AS found, pages_read FROM eastvaal_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['found'] === 0 && (int) $last['pages_read'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read Eastvaal’s site. Listings were left as they were.");
    }
    return $lines;
}
