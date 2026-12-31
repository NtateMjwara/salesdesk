<?php
/**
 * SalesDesk — Motus import from Motus Select  (0049, brand importer "motus")
 *
 * Until 0049 a Motus dealership typed its brand site's showroom address and a weekly job refreshed it
 * (MotusApiImporter, includes/motus_weekly.php). Sfiso, 6 Dec 2026: configure Motus like the other brand importers, from
 * Motus Select (www.motusselect.co.za; motus.cars now goes there), Motus's group-wide used and demo marketplace: ~6 400
 * cars at Motus dealerships across all brands (VW, Toyota, Hyundai, Kia, Renault, Ford, Audi, Mercedes-Benz…, Motus
 * Select outlets and getWorth). docs/decisions/brand-importers.md, "Motus Select".
 *
 *   1. The vehicle sitemap (/sitemap/vehicles.xml): every car page (used and demo). Its dates change nightly for most
 *      cars, so they can't say which cars changed.
 *   2. Each car's own page: its embedded record (price, VIN, stock number, specs, features, photos, dealership with
 *      address and map position) and the description. New cars first, then the cars read longest ago (each about every
 *      SD_MS_RECHECK_DAYS days), one at a time with a pause, until the run's time is up. So a price change can take a
 *      few days to show; a car that leaves the site leaves the sitemap and is caught after two reads.
 *   3. Photos: Motus's photo store needs a signed token on every photo address (one token for the whole store), with an
 *      end date. sdMotusSelectRenewPhotos() keeps the newest one on every stored Motus photo address: at the start of
 *      this job, and every hour in the photo links job (includes/photo_links.php), so photos don't depend on this long
 *      job finishing (they broke on 31 Dec 2026 when it hadn't).
 *
 * robots.txt allows ordinary crawlers (it blocks named AI crawlers, its /api/, /search/, /filter/ and /_next/data/,
 * which are never used). Never stored: the dealerships' staff emails and phone numbers, reviews.
 *
 * One SalesDesk dealership per Motus Select dealership (motus_dealer_branches). Existing Motus dealerships (from the
 * showroom-address importer) are linked automatically by name and keep their cars: MotusSelectImporter carries them
 * over by stock number. Guard: sdMotusSelectReady() (0049); before it, the old importer and weekly job carry on.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_MS_SITE         = 'https://www.motusselect.co.za';
const SD_MS_PHOTO_HOST   = 'https://motusselectprodzrs.blob.core.windows.net/';
const SD_MS_USER_AGENT   = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_MS_PAUSE_US     = 1_000_000;
const SD_MS_RECHECK_DAYS = 5;            // re-read each car's page about this often (prices, photos)
const SD_MS_MAX_ATTEMPTS = 5;
const SD_MS_GONE_AFTER   = 2;
const SD_MS_FRESH_HOURS  = 72;
const SD_MS_TOKEN_DAYS   = 3;            // look for a new photo token once the current one has this many days left
const SD_MS_REF_PREFIX   = 'motus-select:';  // vehicle_imports.source_ref = 'motus-select:<dealership id>'

/** The 0049 tables and the two commission columns exist. */
function sdMotusSelectReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('motus_stock', 'motus_crawls', 'motus_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** GET a page on Motus Select (never its API, search, filter or Next.js data addresses; no redirects followed). */
function sdMotusSelectFetch(string $url): array
{
    $path = (string) parse_url($url, PHP_URL_PATH);
    if (!str_starts_with($url, SD_MS_SITE . '/') || preg_match('~^/(api|search|filter|sort|_next/data)(/|$)~', $path)) {
        return ['code' => 0, 'body' => null, 'error' => 'Not a Motus Select page SalesDesk reads.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => SD_MS_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXFILESIZE    => 8 * 1024 * 1024,
        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xml;q=0.9', 'Accept-Language: en-ZA,en;q=0.9'],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if (!is_string($body) || $err !== '' || $code < 200 || $code >= 300) {
        return ['code' => $code, 'body' => null, 'error' => $err !== '' ? $err : "HTTP {$code}"];
    }
    return ['code' => $code, 'body' => $body, 'error' => ''];
}

/** "…/2025-renault-kwid-10-life-meebba00500864292" → "meebba00500864292" (the VIN), else the whole slug. */
function sdMotusSelectStockKey(string $url): ?string
{
    $slug = strtolower(rawurldecode((string) basename(rtrim((string) parse_url($url, PHP_URL_PATH), '/'))));
    if (!preg_match('/^[a-z0-9][a-z0-9._+-]{2,189}$/', $slug)) {        // "+" appears ("evolution+")
        return null;
    }
    $last = (string) substr((string) strrchr('-' . $slug, '-'), 1);
    return preg_match('/^[a-hj-npr-z0-9]{17}$/', $last) && preg_match('/\d/', $last) ? $last : $slug;
}

/** The car pages in the vehicle sitemap. @return array<string, array{url:string, listing:string, lastmod:?string}> */
function sdMotusSelectParseSitemap(string $xml): array
{
    $out = [];
    preg_match_all('~<url>(.*?)</url>~s', $xml, $urls);
    foreach ($urls[1] as $u) {
        if (!preg_match('~<loc>\s*(https://www\.motusselect\.co\.za/(used|demo)-cars/[^<\s]+)\s*</loc>~', $u, $loc)) {
            continue;
        }
        $key = sdMotusSelectStockKey($loc[1]);
        if ($key === null) {
            continue;
        }
        $lastmod = preg_match('~<lastmod>\s*(\d{4}-\d\d-\d\d)(?:T(\d\d:\d\d:\d\d))?~', $u, $lm) ? $lm[1] . ' ' . ($lm[2] ?? '00:00:00') : null;
        $out[$key] = ['url' => html_entity_decode($loc[1], ENT_QUOTES | ENT_XML1, 'UTF-8'), 'listing' => $loc[2], 'lastmod' => $lastmod];
    }
    return $out;
}

/** The JSON object starting at $start in $s (string-aware brace matching), decoded, or null. */
function sdMotusSelectJsonAt(string $s, int $start): ?array
{
    $len = strlen($s);
    $depth = 0;
    $inStr = false;
    for ($i = $start; $i < $len; $i++) {
        $c = $s[$i];
        if ($inStr) {
            if ($c === '\\') {
                $i++;
            } elseif ($c === '"') {
                $inStr = false;
            }
            continue;
        }
        if ($c === '"') {
            $inStr = true;
        } elseif ($c === '{') {
            $depth++;
        } elseif ($c === '}' && --$depth === 0) {
            $o = json_decode(substr($s, $start, $i - $start + 1), true);
            return is_array($o) ? $o : null;
        }
    }
    return null;
}

/** "Cnr Jan Smuts &, Loizides St, Bardene, Boksburg, 1459" → street, suburb, city, postal code. */
function sdMotusSelectSplitAddress(string $raw): array
{
    $skip  = ['south africa', 'gauteng', 'western cape', 'eastern cape', 'northern cape', 'free state', 'kwazulu-natal', 'kwazulu natal',
              'kzn', 'limpopo', 'mpumalanga', 'north west', 'north-west'];   // the province is stored on its own
    $raw   = (string) preg_replace('/&\s*,\s*/', '& ', $raw);       // "Cnr Zastron &, Aliwal St" is one street
    $parts = [];
    foreach (array_map('trim', explode(',', $raw)) as $p) {
        if ($p !== '' && !in_array(mb_strtolower($p), $skip, true) && !in_array(mb_strtolower($p), array_map('mb_strtolower', $parts), true)) {
            $parts[] = $p;                                              // no repeats ("Edenvale, Edenvale")
        }
    }
    $postal = null;
    foreach ($parts as $i => $p) {
        if (preg_match('/^\d{4}$/', $p)) {
            $postal = $p;
            unset($parts[$i]);
        }
    }
    $parts  = array_values($parts);
    $city   = count($parts) >= 2 ? array_pop($parts) : null;
    $suburb = count($parts) >= 2 ? array_pop($parts) : null;
    $street = trim(implode(', ', $parts));
    return ['street' => $street !== '' ? mb_substr($street, 0, 120) : null, 'suburb' => $suburb, 'city' => $city, 'postal_code' => $postal];
}

/**
 * Read a car page: the car's record in the page's embedded data (and its description chunk), with the offer price of
 * its schema.org data as a fallback. @return array{ok:bool, error:string, row:?array, token:?string}
 */
function sdMotusSelectParseCarPage(string $html): array
{
    preg_match_all('/self\.__next_f\.push\(\[1,"((?:[^"\\\\]++|\\\\.)*+)"\]\)/s', $html, $chunks);
    $data = '';
    foreach ($chunks[1] as $c) {
        $d = json_decode('"' . $c . '"');
        if (is_string($d)) {
            $data .= $d;
        }
    }
    if (!preg_match('/\{"id":\d+,"name":"(?:[^"\\\\]|\\\\.)*","price":/', $data, $m, PREG_OFFSET_CAPTURE)) {
        return ['ok' => false, 'error' => 'No car record on the page (the page layout may have changed).', 'row' => null, 'token' => null];
    }
    $v = sdMotusSelectJsonAt($data, (int) $m[0][1]);
    $dl = $v['dealership']['data'] ?? null;
    if ($v === null || !is_array($dl) || (int) ($dl['id'] ?? 0) <= 0) {
        return ['ok' => false, 'error' => 'The car record had no dealership (the page layout may have changed).', 'row' => null, 'token' => null];
    }
    $at   = static fn(array $node, string ...$path) => array_reduce($path, static fn($c, $k) => is_array($c) ? ($c[$k] ?? null) : null, $node);
    $name = static fn($rel) => is_array($rel) ? ($rel['data']['attributes']['name'] ?? null) : null;
    $str  = static fn($x, int $max = 255): ?string => is_scalar($x) && trim((string) $x) !== '' ? mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $x) ?? ''), 0, $max) : null;

    $description = null;
    $ref = is_string($v['description'] ?? null) ? $v['description'] : '';
    if (preg_match('/^\$([0-9a-f]+)$/', $ref, $r) && preg_match('/(?:^|\n)' . preg_quote($r[1], '/') . ':T([0-9a-f]+),/', $data, $t, PREG_OFFSET_CAPTURE)) {
        $text = trim(substr($data, $t[0][1] + strlen($t[0][0]), hexdec($t[1][0])));
        $json = $text !== '' && $text[0] === '"' ? json_decode($text) : null;      // the chunk is often a quoted string
        $description = trim(is_string($json) ? $json : $text) ?: null;
    } elseif ($ref !== '' && $ref[0] !== '$') {
        $description = trim($ref);
    }

    $gen    = $at($v, 'vehicle_general_detail', 'data', 'attributes') ?? [];
    $body   = $at($v, 'vehicle_body_detail', 'data', 'attributes') ?? [];
    $engine = $at($v, 'vehicle_engine_detail', 'data', 'attributes') ?? [];
    $fuel   = $at($v, 'vehicle_fuel_detail', 'data', 'attributes') ?? [];
    $feat   = $at($v, 'vehicle_feature_detail', 'data', 'attributes', 'features') ?? [];
    $imgs   = $at($v, 'vehicle_image', 'data', 'attributes', 'images', 'data') ?? [];
    $da     = $dl['attributes'] ?? [];

    $images = [];
    $token  = null;
    usort($imgs, static fn($a, $b) => strnatcmp((string) ($a['attributes']['name'] ?? ''), (string) ($b['attributes']['name'] ?? '')));
    foreach ((array) $imgs as $img) {
        $u = $img['attributes']['formats']['large']['url'] ?? ($img['attributes']['url'] ?? null);
        if (is_string($u) && str_starts_with($u, SD_MS_PHOTO_HOST) && !in_array($u, $images, true)) {
            $images[] = $u;
            $token ??= (string) parse_url($u, PHP_URL_QUERY) ?: null;
        }
    }
    $features = [];
    foreach ((array) $feat as $f) {
        $n = is_array($f) ? $str($f['name'] ?? null, 120) : null;
        if ($n !== null && strtolower((string) ($f['value'] ?? '')) !== 'no') {
            $features[] = mb_strtoupper(mb_substr($n, 0, 1)) . mb_substr($n, 1);
        }
    }
    $range   = $str($name($gen['range'] ?? null), 100) ?? $str($name($gen['model'] ?? null), 100);
    $variant = $str($gen['model_derivative'] ?? null, 150);
    if ($variant !== null && $range !== null && stripos($variant, $range . ' ') === 0) {
        $variant = trim(mb_substr($variant, mb_strlen($range))) ?: null;     // "Kwid 1.0 Life" → "1.0 Life"
    }
    $price = is_numeric($v['price'] ?? null) && (float) $v['price'] > 0 ? round((float) $v['price'], 2) : null;
    if ($price === null && preg_match('/"@type":"Offer"[^}]*"price":"?(\d+(?:\.\d+)?)/', $html, $op)) {
        $price = (float) $op[1] > 0 ? round((float) $op[1], 2) : null;
    }
    $vin   = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($v['vin'] ?? '')));
    $odo   = $gen['odometer_reading'] ?? null;
    $year  = (int) ($gen['model_year'] ?? 0);
    $cc    = (int) ($engine['engine_capacity'] ?? 0);
    $kw    = (int) round((float) ($engine['power'] ?? 0));
    $doors = (int) ($body['doors'] ?? 0);
    $seats = (int) ($body['seats'] ?? 0);
    $lat   = $da['location']['coordinates']['lat'] ?? null;
    $lng   = $da['location']['coordinates']['lng'] ?? null;
    $cond  = match (strtolower((string) ($v['car_type'] ?? ''))) { 'used' => 'used', 'demo' => 'demo', 'new' => 'new', default => null };
    require_once __DIR__ . '/admin_scope.php';
    $prov  = null;
    foreach (SD_PROVINCES as $known) {
        if (strcasecmp(str_replace('-', ' ', $known), str_replace('-', ' ', trim((string) ($da['province'] ?? '')))) === 0) {
            $prov = $known;
        }
    }
    return ['ok' => true, 'error' => '', 'token' => $token, 'row' => [
        'vehicle_id'         => (int) ($v['id'] ?? 0) ?: null,
        'dealership_id'      => (int) $dl['id'],
        'dealership_name'    => $str($da['name'] ?? null, 150),
        'dealership_slug'    => $str($da['slug'] ?? null, 150),
        'dealership_address' => $str($da['address'] ?? null, 255),
        'province'           => $prov,
        'dealership_lat'     => is_numeric($lat) && abs((float) $lat) <= 90 && (float) $lat != 0.0 ? round((float) $lat, 6) : null,
        'dealership_lng'     => is_numeric($lng) && abs((float) $lng) <= 180 && (float) $lng != 0.0 ? round((float) $lng, 6) : null,
        'condition_type'     => $cond,
        'make'               => $str($name($gen['make'] ?? null), 80),
        'model'              => $range,
        'variant'            => $variant,
        'year'               => $year >= 1950 && $year <= 2100 ? $year : null,
        'price'              => $price,
        'mileage'            => is_numeric($odo) && (int) $odo >= 0 ? (int) $odo : null,
        'colour'             => $str($name($body['color'] ?? null), 60),
        'fuel_type'          => $str($name($fuel['fuel_type'] ?? null), 40),
        'transmission'       => $str($engine['gearshift'] ?? null, 40) ?? $str($name($gen['transmission_type'] ?? null), 40),
        'drive'              => $str($body['driven_wheels'] ?? null, 20),
        'body_type'          => $str($name($body['body_type'] ?? null), 60),
        'engine_cc'          => $cc > 300 && $cc < 20000 ? $cc : null,
        'doors'              => $doors > 0 && $doors < 10 ? $doors : null,
        'seats'              => $seats > 0 && $seats < 60 ? $seats : null,
        'power_kw'           => $kw > 0 && $kw < 2000 ? $kw : null,
        'vin'                => strlen($vin) === 17 ? $vin : null,
        'stock_number'       => $str($v['stock_number'] ?? null, 60),
        'mm_code'            => $str($v['mmcode'] ?? null, 20),
        'description'        => $description !== null ? mb_substr($description, 0, 8000) : null,
        'features'           => json_encode(array_values(array_unique($features)), JSON_UNESCAPED_UNICODE),
        'image_urls'         => json_encode($images, JSON_UNESCAPED_SLASHES),
    ]];
}

/** When a photo token stops working (its se= time), or 0 when it doesn't say. */
function sdMotusSelectTokenExpiry(string $token): int
{
    parse_str($token, $q);
    return isset($q['se']) && is_string($q['se']) ? (int) strtotime($q['se']) : 0;
}

/** SQL: the token on the first photo of a row's image_urls ('' when it has none). */
function sdMotusSelectTokenSql(): string
{
    $first = "JSON_UNQUOTE(JSON_EXTRACT(image_urls, '$[0]'))";
    return "IF(LOCATE('?', {$first}) > 0, SUBSTRING_INDEX({$first}, '?', -1), '')";
}

/** The photo tokens on stored Motus photo addresses ('cars' = listings, else the copy). @return list<string> */
function sdMotusSelectStoredTokens(bool $listings): array
{
    $from = $listings ? "cars WHERE source_platform = 'motus' AND LOCATE(?, image_urls) > 0" : 'motus_stock WHERE LOCATE(?, image_urls) > 0';
    $s = Database::getInstance()->prepare('SELECT DISTINCT ' . sdMotusSelectTokenSql() . " AS token FROM {$from}");
    $s->execute([SD_MS_PHOTO_HOST]);
    return array_values(array_filter($s->fetchAll(PDO::FETCH_COLUMN), static fn($t) => is_string($t) && $t !== ''));
}

/**
 * Put this photo token on every stored Motus photo address (the copy and the listed cars), whatever token each has now.
 * A listing's "updated" time stays as it is. @return int listed cars updated
 */
function sdMotusSelectSwapPhotoToken(?string $new): int
{
    if ($new === null || $new === '') {
        return 0;
    }
    $pdo   = Database::getInstance();
    $stock = $pdo->prepare('UPDATE motus_stock SET image_urls = REPLACE(image_urls, ?, ?) WHERE LOCATE(?, image_urls) > 0');
    foreach (sdMotusSelectStoredTokens(false) as $old) {
        if ($old !== $new) {
            $stock->execute([$old, $new, $old]);
        }
    }
    $cars = $pdo->prepare("
        UPDATE cars SET image_urls = REPLACE(image_urls, ?, ?), source_image_urls = REPLACE(source_image_urls, ?, ?), updated_at = updated_at
        WHERE source_platform = 'motus' AND LOCATE(?, image_urls) > 0
    ");
    $n = 0;
    foreach (sdMotusSelectStoredTokens(true) as $old) {
        if ($old !== $new) {
            $cars->execute([$old, $new, $old, $new, $old]);
            $n += $cars->rowCount();
        }
    }
    return $n;
}

/**
 * This token opens photos of cars other than the one it came from: tried on up to 3 cars from different ends of the
 * stock. If Motus ever gives each photo its own token, this says no, and nothing is swapped.
 */
function sdMotusSelectTokenOpens(string $token): bool
{
    require_once __DIR__ . '/photo_links.php';
    $pdo  = Database::getInstance();
    $sql  = "SELECT JSON_UNQUOTE(JSON_EXTRACT(image_urls, '$[0]')) FROM cars WHERE source_platform = 'motus' AND status IN ('active', 'paused')
             AND LOCATE('" . SD_MS_PHOTO_HOST . "', image_urls) > 0 ORDER BY id ";
    $urls = array_merge($pdo->query($sql . 'LIMIT 1')->fetchAll(PDO::FETCH_COLUMN), $pdo->query($sql . 'DESC LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
    $urls = array_values(array_unique(array_map(static fn($u) => strtok((string) $u, '?') . '?' . $token, $urls)));
    $opens = array_filter(sdPhotosOpen($urls), static fn($o) => $o === true);
    return $urls !== [] && count($opens) >= min(2, count($urls));       // one car's own photo may be gone
}

/**
 * Keep Motus's photos showing: when the token on any listed car has run out, is about to, or isn't the newest one known,
 * find the newest (first in our own copy, which a nightly job may have filled before it was stopped; else on a few of
 * Motus Select's car pages), try it on real photos, then put it on every Motus photo. A handful of requests at most.
 * $force: photos were found broken, so look for a new token anyway. $fetch is injectable for tests.
 *
 * @return array{cars:int, note:string}
 */
function sdMotusSelectRenewPhotos(bool $force = false, ?callable $fetch = null): array
{
    if (!sdMotusSelectReady()) {
        return ['cars' => 0, 'note' => 'Motus: nothing to renew (0049 hasn’t run).'];
    }
    $fetch ??= 'sdMotusSelectFetch';
    $listed = sdMotusSelectStoredTokens(true);
    if (!$listed) {
        return ['cars' => 0, 'note' => 'Motus: no listed cars with Motus photos.'];
    }
    $soon   = time() + SD_MS_TOKEN_DAYS * 86400;
    $newest = static function (array $tokens): ?string {
        usort($tokens, static fn($a, $b) => sdMotusSelectTokenExpiry($b) <=> sdMotusSelectTokenExpiry($a));
        return $tokens[0] ?? null;
    };
    $best = $newest(array_merge($listed, sdMotusSelectStoredTokens(false)));
    if (!$force && $listed === [$best] && sdMotusSelectTokenExpiry($best) > $soon) {
        return ['cars' => 0, 'note' => 'Motus: photo token fine, valid until ' . date('j M Y', sdMotusSelectTokenExpiry($best)) . '.'];
    }
    if ($force || sdMotusSelectTokenExpiry((string) $best) <= $soon) {
        $q = Database::getInstance()->query("SELECT url FROM motus_stock WHERE gone_at IS NULL AND detail_fetched_at IS NOT NULL
                                             ORDER BY last_seen_at DESC, detail_fetched_at DESC LIMIT 6");
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $i => $url) {
            if ($i > 0) {
                usleep(SD_MS_PAUSE_US);
            }
            $page = $fetch((string) $url);
            $seen = $page['body'] !== null ? sdMotusSelectParseCarPage($page['body'])['token'] : null;
            if ($seen !== null) {
                $best = $force ? $seen : $newest([$seen, (string) $best]);
                break;
            }
        }
    }
    $until = sdMotusSelectTokenExpiry((string) $best);
    if ($listed === [$best]) {
        return ['cars' => 0, 'note' => $until > time()
            ? 'Motus: photo token valid until ' . date('j M Y, H:i', $until) . '; Motus has no newer one yet.'
            : 'Motus: the photo token has run out and Motus has no newer one yet. Tried again next hour.'];
    }
    if (!sdMotusSelectTokenOpens((string) $best)) {
        return ['cars' => 0, 'note' => 'Motus: found another photo token, but photos don’t open with it, so nothing was changed.'];
    }
    $n = sdMotusSelectSwapPhotoToken($best);
    return ['cars' => $n, 'note' => "Motus: new photo token (valid until " . date('j M Y', $until) . ") put on {$n} listed car(s)."];
}

/** The nightly read: the vehicle sitemap, then car pages (new first, then oldest) until $deadline. */
function sdMotusSelectCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdMotusSelectFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $prevToken = $pdo->query("SELECT photo_token FROM motus_crawls WHERE photo_token IS NOT NULL ORDER BY id DESC LIMIT 1")->fetchColumn() ?: null;
    $pdo->exec("INSERT INTO motus_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM motus_crawls WHERE id = {$crawlId}")->fetchColumn();

    // ── 1. The vehicle sitemap ──
    $res = $fetch(SD_MS_SITE . '/sitemap/vehicles.xml');
    if ($res['body'] === null) {
        usleep(5 * SD_MS_PAUSE_US);
        $res = $fetch(SD_MS_SITE . '/sitemap/vehicles.xml');
    }
    $listed   = $res['body'] !== null ? sdMotusSelectParseSitemap($res['body']) : [];
    $complete = $res['body'] !== null && $listed !== [];
    if (!$complete) {
        $lines[] = 'Couldn’t read Motus Select’s vehicle sitemap (' . ($res['error'] ?: 'no cars in it') . '). Car pages already queued are still read.';
    }
    $up = $pdo->prepare("
        INSERT INTO motus_stock (stock_key, url, listing, source_lastmod, first_seen_at, last_seen_at, missed_reads, gone_at)
        VALUES (?, ?, ?, ?, NOW(), NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE url = VALUES(url), listing = VALUES(listing), source_lastmod = VALUES(source_lastmod),
                                last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
    ");
    foreach ($listed as $key => $p) {
        $up->execute([$key, mb_substr($p['url'], 0, 500), $p['listing'], $p['lastmod']]);
    }
    $nc = $pdo->prepare("SELECT COUNT(*) FROM motus_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();
    $lines[] = count($listed) . " used and demo car pages in Motus Select’s sitemap ({$newCars} new).";

    // ── 2. Cars that left ──
    $gone   = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM motus_stock WHERE gone_at IS NULL")->fetchColumn();
    if ($complete && count($listed) >= 0.5 * $active) {
        $pdo->prepare("UPDATE motus_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ?")->execute([$started]);
        $g = $pdo->prepare("UPDATE motus_stock SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?");
        $g->execute([SD_MS_GONE_AFTER]);
        $gone = $g->rowCount();
    } elseif ($complete) {
        $complete = false;
        $lines[] = 'The sitemap listed only ' . count($listed) . " cars against {$active} in the copy, so nothing was marked gone.";
    }

    // ── 3. Car pages: new ones first, then the ones read longest ago ──
    $q = $pdo->prepare("
        SELECT stock_key, url FROM motus_stock
        WHERE gone_at IS NULL AND detail_attempts < ?
          AND (detail_fetched_at IS NULL OR detail_fetched_at < NOW() - INTERVAL " . SD_MS_RECHECK_DAYS . " DAY)
        ORDER BY detail_fetched_at IS NOT NULL, detail_fetched_at, first_seen_at
        LIMIT 8000
    ");
    $q->execute([SD_MS_MAX_ATTEMPTS]);
    $cols = ['vehicle_id', 'dealership_id', 'dealership_name', 'dealership_slug', 'dealership_address', 'province',
             'dealership_lat', 'dealership_lng', 'condition_type', 'make', 'model', 'variant', 'year', 'price', 'mileage',
             'colour', 'fuel_type', 'transmission', 'drive', 'body_type', 'engine_cc', 'doors', 'seats', 'power_kw', 'vin',
             'stock_number', 'mm_code', 'description', 'features', 'image_urls'];
    $save = $pdo->prepare("
        UPDATE motus_stock SET " . implode(', ', array_map(static fn($c) => "`{$c}` = ?", $cols)) . ",
               detail_fetched_at = NOW(), detail_attempts = 0, detail_error = NULL
        WHERE stock_key = ?
    ");
    $fail    = $pdo->prepare("UPDATE motus_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE stock_key = ?");
    $goneOne = $pdo->prepare("UPDATE motus_stock SET gone_at = NOW(), detail_error = ? WHERE stock_key = ? AND last_seen_at < ?");
    $read = $failed = $closed = 0;
    $token = null;
    foreach ($q->fetchAll() as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_MS_PAUSE_US);
        $res = $fetch((string) $row['url']);
        if ($res['body'] === null) {
            $why = 'Car page answered ' . ($res['code'] ? "HTTP {$res['code']}" : $res['error']);
            if (in_array($res['code'], [404, 410], true) || ($res['code'] >= 300 && $res['code'] < 400)) {
                $goneOne->execute([$why, $row['stock_key'], $started]);
                if ($goneOne->rowCount() > 0) {
                    $closed++;
                    continue;
                }
            }
            $fail->execute([mb_substr($why, 0, 255), $row['stock_key']]);
            $failed++;
            continue;
        }
        $p = sdMotusSelectParseCarPage($res['body']);
        if (!$p['ok']) {
            $fail->execute([$p['error'], $row['stock_key']]);
            $failed++;
            continue;
        }
        $save->execute(array_merge(array_map(static fn($c) => $p['row'][$c], $cols), [$row['stock_key']]));
        if ($p['token'] !== null && ($token === null || sdMotusSelectTokenExpiry($p['token']) > sdMotusSelectTokenExpiry($token))) {
            $token = $p['token'];                              // the newest one seen, not simply the last
        }
        $read++;
    }
    $gone += $closed;
    $renewed = sdMotusSelectRenewPhotos();                     // pages read above may have brought a newer photo token

    $left = (int) $pdo->query("SELECT COUNT(*) FROM motus_stock WHERE gone_at IS NULL AND detail_fetched_at IS NULL AND detail_attempts < " . SD_MS_MAX_ATTEMPTS)->fetchColumn();
    $lines[] = "Read {$read} car page(s)" . ($closed ? ", {$closed} no longer on the site" : '') . ($failed ? ", {$failed} failed (retried next run)" : '')
             . ($left > 0 ? ", {$left} never read yet (carried over)." : '.');
    if ($renewed['cars'] > 0) {
        $lines[] = $renewed['note'];
    }
    $lines[] = $complete ? "{$gone} car(s) gone from the site." : 'Nothing marked gone from the sitemap, because it wasn’t read.';

    $pdo->prepare("
        UPDATE motus_crawls SET finished_at = NOW(), complete = ?, listed = ?, new_cars = ?, gone_cars = ?, pages_read = ?,
               pages_failed = ?, pages_left = ?, photo_token = ?, note = ? WHERE id = ?
    ")->execute([$complete ? 1 : 0, count($listed), $newCars, $gone, $read, $failed, $left, $token ?? (is_string($prevToken) ? $prevToken : null),
                 mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM motus_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/** SQL condition for rows that can be imported: page read, still on the site. */
function sdMotusSelectImportableSql(string $alias = ''): string
{
    $a = $alias !== '' ? $alias . '.' : '';
    return "{$a}gone_at IS NULL AND {$a}dealership_id IS NOT NULL";
}

/**
 * Motus Select's dealerships with at least one car read so far, by name.
 * @return list<array{dealership_id:int, name:string, cars:int, used:int, demo:int, address:?string, province:?string, lat:?float, lng:?float}>
 */
function sdMotusSelectBranches(): array
{
    if (!sdMotusSelectReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT dealership_id, MAX(dealership_name) AS name, COUNT(*) AS cars, SUM(condition_type = 'used') AS n_used,
               SUM(condition_type = 'demo') AS n_demo, MAX(dealership_address) AS address, MAX(province) AS province,
               MAX(dealership_lat) AS lat, MAX(dealership_lng) AS lng
        FROM motus_stock WHERE " . sdMotusSelectImportableSql() . "
        GROUP BY dealership_id ORDER BY MAX(dealership_name)
    ")->fetchAll();
    return array_map(static fn($r) => [
        'dealership_id' => (int) $r['dealership_id'], 'name' => trim((string) $r['name']) ?: 'Dealership ' . $r['dealership_id'],
        'cars' => (int) $r['cars'], 'used' => (int) $r['n_used'], 'demo' => (int) $r['n_demo'],
        'address' => $r['address'], 'province' => $r['province'],
        'lat' => $r['lat'] !== null ? (float) $r['lat'] : null, 'lng' => $r['lng'] !== null ? (float) $r['lng'] : null,
    ], $rows);
}

/** Names for Motus Select dealership ids. @return array<int,string> */
function sdMotusSelectBranchNames(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
    if (!$ids || !sdMotusSelectReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT dealership_id, MAX(dealership_name) FROM motus_stock WHERE dealership_id IN ({$ph}) GROUP BY dealership_id");
    $s->execute($ids);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$id, $n]) {
        $out[(int) $id] = trim((string) $n) ?: 'Dealership ' . $id;
    }
    foreach ($ids as $id) {
        $out[$id] ??= 'Dealership ' . $id;
    }
    return $out;
}

/** @return array{ready:bool, last_run:?array, last_complete:?string, fresh:bool, listed:int, read:int, waiting:int, cars:int, used:int, demo:int} */
function sdMotusSelectStatus(): array
{
    $out = ['ready' => sdMotusSelectReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'listed' => 0, 'read' => 0, 'waiting' => 0, 'cars' => 0, 'used' => 0, 'demo' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM motus_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM motus_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_MS_FRESH_HOURS * 3600;
    $c = $pdo->query("SELECT COUNT(*) AS l, SUM(detail_fetched_at IS NOT NULL) AS r, SUM(detail_fetched_at IS NULL) AS w FROM motus_stock WHERE gone_at IS NULL")->fetch();
    $d = $pdo->query("SELECT COUNT(*) AS cars, SUM(condition_type = 'used') AS u, SUM(condition_type = 'demo') AS dm FROM motus_stock WHERE " . sdMotusSelectImportableSql())->fetch();
    $out['listed']  = (int) ($c['l'] ?? 0);
    $out['read']    = (int) ($c['r'] ?? 0);
    $out['waiting'] = (int) ($c['w'] ?? 0);
    $out['cars']    = (int) ($d['cars'] ?? 0);
    $out['used']    = (int) ($d['u'] ?? 0);
    $out['demo']    = (int) ($d['dm'] ?? 0);
    return $out;
}

function sdMotusSelectDealerBranch(int $dealerId): ?int
{
    if (!sdMotusSelectReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT dealership_id FROM motus_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/** Another SalesDesk dealership already listing this Motus Select dealership (Motus import still on). One each way. */
function sdMotusSelectBranchClaimedBy(int $msId, int $exceptDealerId): ?array
{
    if (!sdMotusSelectReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM motus_dealer_branches mb
        JOIN dealers d ON d.id = mb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'motus'
        WHERE mb.dealership_id = ? AND mb.dealer_id <> ? LIMIT 1
    ");
    $s->execute([$msId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

function sdMotusSelectLinkBranch(int $dealerId, int $msId, ?int $actorId, string $how = 'manual'): void
{
    if (!sdMotusSelectReady() || $msId <= 0) {
        return;
    }
    $before = sdMotusSelectDealerBranch($dealerId);
    if ($before === $msId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM motus_dealer_branches WHERE dealer_id = ? OR dealership_id = ?")->execute([$dealerId, $msId]);
    $pdo->prepare("INSERT INTO motus_dealer_branches (dealership_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$msId, $dealerId, $actorId]);
    writeAuditLog('dealer.motus_select_branch', 'dealer', $dealerId, ['dealership_id' => $before],
        ['dealership_id' => $msId, 'name' => sdMotusSelectBranchNames([$msId])[$msId] ?? null, 'how' => $how], $actorId);
}

/** @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}} */
function sdMotusSelectDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdMotusSelectReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'motus'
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

function sdMotusSelectSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdMotusSelectReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'motus'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/** @return string '' if fine, else the message to show. */
function sdMotusSelectCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. Motus Select doesn’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/** Lower case, single spaces: how dealership names are compared. */
function sdMotusSelectNameKey(string $name): string
{
    return trim((string) preg_replace('/\s+/', ' ', mb_strtolower($name)));
}

/**
 * Link the Motus dealerships SalesDesk already had (from the showroom-address importer) to their Motus Select
 * dealership, by name (Sfiso, 6 Dec 2026: "Link them automatically"): the dealership name on their imported cars
 * (e.g. "Motus VW Midrand"), else their own name. Each keeps today's commission for both new and used/demo cars until
 * someone changes it. Only dealerships with Motus import on and no link yet; never one already claimed. Audited.
 * @return list<string> what was linked
 */
function sdMotusSelectAutoLink(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdMotusSelectReady() || !sdImportersReady()) {
        return [];
    }
    $byName = [];
    foreach (sdMotusSelectBranches() as $b) {
        $byName[sdMotusSelectNameKey($b['name'])] ??= $b['dealership_id'];
    }
    if (!$byName) {
        return [];
    }
    $pdo = Database::getInstance();
    $out = [];
    $dealers = $pdo->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'motus'
        LEFT JOIN motus_dealer_branches mb ON mb.dealer_id = d.id
        WHERE mb.dealer_id IS NULL
    ")->fetchAll();
    $names = $pdo->prepare("
        SELECT DISTINCT JSON_UNQUOTE(JSON_EXTRACT(import_raw_payload, '$.dealer_name')) FROM cars
        WHERE dealer_id = ? AND source_platform = 'motus' AND JSON_EXTRACT(import_raw_payload, '$.dealer_name') IS NOT NULL
        LIMIT 5
    ");
    $comm = $pdo->prepare("
        SELECT commission_type, commission_value FROM cars WHERE dealer_id = ? AND source_platform = 'motus' AND commission_value > 0
        ORDER BY created_at DESC, id DESC LIMIT 1
    ");
    foreach ($dealers as $d) {
        $names->execute([(int) $d['id']]);
        $candidates = array_merge(array_filter($names->fetchAll(PDO::FETCH_COLUMN)), [(string) $d['company_name']]);
        $msId = null;
        foreach ($candidates as $n) {
            $msId ??= $byName[sdMotusSelectNameKey((string) $n)] ?? null;
        }
        if ($msId === null || sdMotusSelectBranchClaimedBy($msId, (int) $d['id']) !== null) {
            continue;
        }
        sdMotusSelectLinkBranch((int) $d['id'], $msId, null, 'automatic, by name');
        $c = sdMotusSelectDealerCommission((int) $d['id']);
        if ($c['used'] === null || $c['new'] === null) {
            $comm->execute([(int) $d['id']]);
            if ($r = $comm->fetch()) {                                 // today's commission for both
                sdMotusSelectSetDealerCommission((int) $d['id'], (string) $r['commission_type'], (float) $r['commission_value'],
                    (string) $r['commission_type'], (float) $r['commission_value']);
            }
        }
        $out[] = "{$d['company_name']} (#{$d['id']}) linked to " . (sdMotusSelectBranchNames([$msId])[$msId] ?? $msId) . '.';
    }
    return $out;
}

/** @return list<array{dealer_id:int, company_name:string, ms_id:?int, commission:array}> */
function sdMotusSelectRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdMotusSelectReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'motus'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id' => (int) $d['id'], 'company_name' => (string) $d['company_name'],
        'ms_id' => sdMotusSelectDealerBranch((int) $d['id']), 'commission' => sdMotusSelectDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read Motus Select, link existing Motus dealerships, refresh each dealership. */
function sdMotusSelectNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdMotusSelectReady()) {
        return ['Motus Select isn’t installed yet: run 0049 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/MotusSelectImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    // Photos first: a quick step that must not wait for (or depend on) the long read below.
    try {
        $photos = [sdMotusSelectRenewPhotos()['note']];
    } catch (Throwable $e) {
        $photos = ['Motus: renewing photo links failed. ' . $e->getMessage()];
    }
    $lines    = array_merge($photos, sdMotusSelectCrawl($deadline - min(900, $budget * 0.3)));
    foreach (sdMotusSelectAutoLink() as $l) {
        $lines[] = $l;
    }

    $status  = sdMotusSelectStatus();
    $targets = sdMotusSelectRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has Motus import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['ms_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs its Motus Select dealership and both commissions (Import page, or Admin → Motus dealerships).";
            continue;
        }
        try {
            $r = (new MotusSelectImporter())->sync($t['dealer_id'], (string) $t['ms_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed, %d not listed (no photos on Motus Select)%s.', $name,
                $r['imported'], $r['updated'], $r['marked_sold'], $r['failed'], $r['skipped'], $r['removed'] ? ", {$r['removed']} deleted (no photos)" : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'motus', 'source' => 'motus_select', 'dealership_id' => $t['ms_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read of Motus Select’s sitemap in the last ' . SD_MS_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, listed, pages_read FROM motus_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['listed'] === 0 && (int) $last['pages_read'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read Motus Select. Listings were left as they were.");
    }
    return $lines;
}
