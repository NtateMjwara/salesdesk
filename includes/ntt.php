<?php
/**
 * SalesDesk — NTT Motor Group stock  (0048, brand importer "ntt")
 *
 * NTT Motor Group's site (www.nttgroup.co.za) is WordPress, and its robots.txt allows everything. Decided with Sfiso,
 * 6 Dec 2026 (docs/decisions/brand-importers.md, "NTT Motor Group"): read it nightly, new, used and demo cars, one
 * SalesDesk dealership per NTT dealership (each with its own business account and two commissions), offline until
 * there's an agreement. How it reads the site:
 *
 *   1. WordPress's standard public feed (/wp-json/wp/v2/): the car list (used-cars, 100 a request, with each car's
 *      dealership, condition and when it last changed), the condition and dealer terms, and the dealership pages.
 *      About 30 requests. Never NTT's private endpoint (/wp-json/webeng/, which needs an API key).
 *   2. Each car's own page: price, mileage, specs, the "Detailed specifications" text and the photos. Only pages that
 *      are new or changed since they were last read (and each again after SD_NTT_RECHECK_DAYS), one at a time with a
 *      pause. The first complete read (~2 400 pages) takes a couple of hours, so it is spread over the first nights.
 *   3. Each dealership's page (every 30 days): its address and map position (schema.org AutomotiveBusiness).
 *
 * NTT's pages show no VIN, so cars are matched on NTT's stock number. Photos are NTT's originals on
 * services.nttgroup.co.za (its pages show them through images.webeng.co). Never stored: the dealerships' phone numbers.
 * A car is gone after two complete car-list reads without it. Guard: sdNttReady() (0048).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_NTT_SITE         = 'https://www.nttgroup.co.za';
const SD_NTT_PHOTO_HOST   = 'https://services.nttgroup.co.za/pics/';
const SD_NTT_USER_AGENT   = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_NTT_PAUSE_US     = 1_000_000;
const SD_NTT_RECHECK_DAYS = 14;
const SD_NTT_MAX_ATTEMPTS = 5;
const SD_NTT_GONE_AFTER   = 2;
const SD_NTT_FRESH_HOURS  = 72;
const SD_NTT_ADDRESS_DAYS = 30;          // re-read a dealership page's address after this long
const SD_NTT_REF_PREFIX   = 'ntt:';      // vehicle_imports.source_ref = 'ntt:<dealer term id>'

/** The 0048 tables and the two commission columns exist. */
function sdNttReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('ntt_stock', 'ntt_dealers', 'ntt_crawls', 'ntt_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * GET a page or a WordPress feed address on NTT's site. Only www.nttgroup.co.za over https; never the private
 * /wp-json/webeng/ endpoint; redirects aren't followed. $headers receives the response headers (lower-case names).
 * @return array{code:int, body:?string, error:string, headers:array<string,string>}
 */
function sdNttFetch(string $url): array
{
    $path = (string) parse_url($url, PHP_URL_PATH);
    if (!str_starts_with($url, SD_NTT_SITE . '/') || (str_starts_with($path, '/wp-json/') && !str_starts_with($path, '/wp-json/wp/v2/'))) {
        return ['code' => 0, 'body' => null, 'error' => 'Not an NTT address SalesDesk reads.', 'headers' => []];
    }
    $headers = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => SD_NTT_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXFILESIZE    => 8 * 1024 * 1024,
        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/json;q=0.9', 'Accept-Language: en-ZA,en;q=0.9'],
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if (!is_string($body) || $err !== '' || $code < 200 || $code >= 300) {
        return ['code' => $code, 'body' => null, 'error' => $err !== '' ? $err : "HTTP {$code}", 'headers' => $headers];
    }
    return ['code' => $code, 'body' => $body, 'error' => '', 'headers' => $headers];
}

/** A WordPress feed address on NTT's site. */
function sdNttFeedUrl(string $route, array $query): string
{
    return SD_NTT_SITE . '/wp-json/wp/v2/' . $route . '?' . http_build_query($query);
}

/** "volkswagen-polo-vivo-16viv00004" → "16viv00004" (NTT's stock number is the last part of the address). */
function sdNttStockKey(string $slugOrUrl): ?string
{
    $slug = basename(rtrim((string) (parse_url($slugOrUrl, PHP_URL_PATH) ?: $slugOrUrl), '/'));
    $last = strtolower((string) substr((string) strrchr('-' . $slug, '-'), 1));
    return preg_match('/^[a-z0-9]{4,40}$/', $last) && preg_match('/\d/', $last) ? $last : null;
}

/** "Cnr Crown &amp; General Street, Barberton, 1300, Mpumalanga, South Africa" → street, city, postal code, province. */
function sdNttParseAddress(string $raw): array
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
    return ['street' => $street !== '' ? mb_substr($street, 0, 160) : null, 'city' => $city !== null ? mb_substr($city, 0, 80) : null,
            'province' => $province, 'postal_code' => $postal];
}

/**
 * Read a car page: the schema.org Car (price, condition, year, colour, mileage), the specifications table, the
 * "Detailed specifications" text and the gallery photos of this car (by its stock number).
 * @return array{ok:bool, error:string, row:?array}
 */
function sdNttParseCarPage(string $html, string $stockKey): array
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
        return ['ok' => false, 'error' => 'No car details on the page (the page layout may have changed).', 'row' => null];
    }
    $specs = [];
    if (preg_match_all('~<th[^>]*scope="row"[^>]*>\s*(.*?)\s*</th>\s*<td[^>]*>\s*(.*?)\s*</td>~s', $html, $rows, PREG_SET_ORDER)) {
        foreach ($rows as $r) {
            $k = strtolower(trim(html_entity_decode(strip_tags($r[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $specs[$k] ??= trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($r[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
        }
    }
    $description = null;
    if (preg_match('~Detailed specifications\s*</h\d>\s*(.*?)</div>~s', $html, $d)) {
        $description = trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", $d[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: null;
    }
    $images = [];
    foreach (preg_split('/(?=<img\b)/i', $html) ?: [] as $chunk) {
        if (!preg_match('~^<img\b([^>]*)>~is', $chunk, $tag) || !preg_match('/alt="[^"]*car gallery"/i', $tag[1])
            || stripos($tag[1], 'thumbnail') !== false || !preg_match('~\ssrc="(https://images\.webeng\.co/[^"]+)"~', $tag[1], $src)) {
            continue;
        }
        $tail = (string) substr((string) strrchr(rtrim($src[1], '/'), '/'), 1);
        $orig = base64_decode(strtr($tail, '-_', '+/') . str_repeat('=', (4 - strlen($tail) % 4) % 4), true);
        if (is_string($orig) && str_starts_with($orig, SD_NTT_PHOTO_HOST) && stripos($orig, '/' . $stockKey . '_') !== false
            && !in_array($orig, $images, true)) {
            $images[] = $orig;
        }
    }
    $str  = static fn($x, int $max = 255): ?string => is_scalar($x) && trim((string) $x) !== '' ? mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $x) ?? ''), 0, $max) : null;
    $int  = static fn($x): ?int => preg_match('/(\d[\d ]*)/', (string) $x, $m) ? (int) str_replace(' ', '', $m[1]) : null;
    $cond = match (true) {
        str_contains((string) ($car['itemCondition'] ?? ''), 'NewCondition')  => 'new',
        str_contains((string) ($car['itemCondition'] ?? ''), 'UsedCondition') => 'used',
        default                                                              => null,
    };
    $price   = is_numeric($car['offers']['price'] ?? null) && (float) $car['offers']['price'] > 0 ? round((float) $car['offers']['price'], 2) : null;
    $mileage = $car['mileageFromOdometer']['value'] ?? null;
    $config  = (string) ($car['vehicleConfiguration'] ?? '');
    $year    = (int) ($car['vehicleModelDate'] ?? 0);
    $cc      = $int($specs['cubic capacity'] ?? null);
    $kw      = $int($specs['power'] ?? null);
    $doors   = $int($specs['number of doors'] ?? null) ?? (int) ($car['numberOfDoors'] ?? 0);
    $seats   = $int($specs['seats'] ?? null);
    return ['ok' => true, 'error' => '', 'row' => [
        'condition_page' => $cond,                                       // the page says new or used; demo comes from the feed
        'make'           => $str($specs['make'] ?? null, 80) ?? $str($car['brand']['name'] ?? null, 80),
        'model'          => $str($specs['model'] ?? null, 100) ?? $str($car['model'] ?? null, 100),
        'year'           => $year >= 1950 && $year <= 2100 ? $year : null,
        'price'          => $price,
        'mileage'        => is_numeric($mileage) && $mileage >= 0 ? (int) $mileage : null,
        'colour'         => $str($car['color'] ?? null, 60),
        'fuel_type'      => $str($specs['fuel type'] ?? null, 40),
        'transmission'   => $str($specs['gearbox'] ?? null, 40),
        'drive'          => $str($specs['wheel drive'] ?? null, 40) ?? $str($specs['axle configuration'] ?? null, 40),
        // "Cross Over 5-door 4X2" → "Cross Over", "Double Cab 0-door" → "Double Cab" (the vehicle names map these)
        'body_type'      => $config !== '' ? $str(preg_replace('/\s*\d+-door\b.*$/i', '', $config), 60) : null,
        'engine_cc'      => $cc !== null && $cc > 300 && $cc < 20000 ? $cc : null,
        'doors'          => $doors > 0 && $doors < 10 ? $doors : null,
        'seats'          => $seats !== null && $seats > 0 && $seats < 60 ? $seats : null,
        'power_kw'       => $kw !== null && $kw > 0 && $kw < 2000 ? $kw : null,
        'description'    => $description !== null ? mb_substr($description, 0, 8000) : null,
        'image_urls'     => json_encode($images, JSON_UNESCAPED_SLASHES),
    ]];
}

/** Read one dealership page's address and map position (schema.org AutomotiveBusiness). @return array|null */
function sdNttParseDealershipPage(string $html): ?array
{
    if (!preg_match_all('~<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $ld)) {
        return null;
    }
    foreach ($ld[1] as $j) {
        $o = json_decode($j, true);
        if (!is_array($o) || !str_contains(json_encode($o['@type'] ?? ''), 'Automotive')) {
            continue;
        }
        $a   = sdNttParseAddress((string) ($o['address']['streetAddress'] ?? ''));
        $loc = trim((string) ($o['address']['addressLocality'] ?? ''));
        $pc  = trim((string) ($o['address']['postalCode'] ?? ''));
        $lat = is_numeric($o['geo']['latitude'] ?? null) ? round((float) $o['geo']['latitude'], 6) : null;
        $lng = is_numeric($o['geo']['longitude'] ?? null) ? round((float) $o['geo']['longitude'], 6) : null;
        return $a + [] + ['city' => $a['city'] ?? ($loc !== '' ? $loc : null)] + [
            'postal_code' => $a['postal_code'] ?? (preg_match('/^\d{4}$/', $pc) ? $pc : null),
            'latitude'    => $lat !== null && $lat != 0.0 && abs($lat) <= 90 ? $lat : null,
            'longitude'   => $lng !== null && $lng != 0.0 && abs($lng) <= 180 ? $lng : null,
        ];
    }
    return null;
}

/**
 * The nightly read: NTT's terms and car list from the WordPress feed, then the car pages that are new or changed,
 * then dealership addresses, until $deadline. $fetch is injectable for tests (fn(string $url): array like sdNttFetch).
 * @return list<string> log lines
 */
function sdNttCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdNttFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO ntt_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM ntt_crawls WHERE id = {$crawlId}")->fetchColumn();
    $json = static function (string $url) use ($fetch): ?array {
        $res = $fetch($url);
        if ($res['body'] === null) {
            usleep(5 * SD_NTT_PAUSE_US);
            $res = $fetch($url);
        }
        $d = $res['body'] !== null ? json_decode($res['body'], true) : null;
        return is_array($d) ? ['data' => $d, 'headers' => $res['headers'] ?? []] : null;
    };

    // ── 1. Terms: conditions, dealers, dealership pages ──
    $conditions = [];
    $c = $json(sdNttFeedUrl('condition', ['per_page' => 100, '_fields' => 'id,slug']));
    foreach ((array) ($c['data'] ?? []) as $t) {
        $slug = strtolower((string) ($t['slug'] ?? ''));
        if (in_array($slug, ['new', 'used', 'demo'], true)) {
            $conditions[(int) $t['id']] = $slug;
        }
    }
    usleep(SD_NTT_PAUSE_US);
    $dealers = $json(sdNttFeedUrl('dealer', ['per_page' => 100, '_fields' => 'id,name,slug,count']));
    usleep(SD_NTT_PAUSE_US);
    $pages = $json(sdNttFeedUrl('dealerships', ['per_page' => 100, '_fields' => 'id,link,dealer']));
    $pageFor = [];
    foreach ((array) ($pages['data'] ?? []) as $p) {
        foreach ((array) ($p['dealer'] ?? []) as $termId) {
            if (is_string($p['link'] ?? null) && str_starts_with($p['link'], SD_NTT_SITE . '/')) {
                $pageFor[(int) $termId] ??= $p['link'];
            }
        }
    }
    $upDealer = $pdo->prepare("
        INSERT INTO ntt_dealers (dealer_term_id, name, slug, listed_cars, dealership_url) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE name = VALUES(name), slug = VALUES(slug), listed_cars = VALUES(listed_cars),
                                dealership_url = COALESCE(VALUES(dealership_url), dealership_url)
    ");
    foreach ((array) ($dealers['data'] ?? []) as $t) {
        $name = trim(html_entity_decode((string) ($t['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ((int) ($t['id'] ?? 0) > 0 && $name !== '') {
            $upDealer->execute([(int) $t['id'], mb_substr($name, 0, 150), mb_substr((string) ($t['slug'] ?? ''), 0, 150) ?: null,
                                max(0, (int) ($t['count'] ?? 0)), $pageFor[(int) $t['id']] ?? null]);
        }
    }

    // ── 2. The car list ──
    $listed   = [];
    $complete = $conditions !== [] && $dealers !== null;
    $total    = null;
    for ($page = 1; $page <= 100; $page++) {
        usleep(SD_NTT_PAUSE_US);
        $r = $json(sdNttFeedUrl('used-cars', ['per_page' => 100, 'page' => $page, 'orderby' => 'id', 'order' => 'asc',
                                              '_fields' => 'id,slug,link,modified_gmt,title,condition,dealer']));
        if ($r === null) {
            $complete = false;
            $lines[] = "Couldn’t read page {$page} of NTT’s car list. The list is incomplete this run.";
            break;
        }
        $total ??= isset($r['headers']['x-wp-total']) ? (int) $r['headers']['x-wp-total'] : null;
        foreach ($r['data'] as $v) {
            $key = is_array($v) ? sdNttStockKey((string) ($v['slug'] ?? '')) : null;
            $url = is_array($v) ? (string) ($v['link'] ?? '') : '';
            if ($key === null || !str_starts_with($url, SD_NTT_SITE . '/car-for-sale/')) {
                continue;
            }
            $cond = null;
            foreach ((array) ($v['condition'] ?? []) as $cid) {
                $cond ??= $conditions[(int) $cid] ?? null;
            }
            $mod = (string) ($v['modified_gmt'] ?? '');
            $listed[$key] = [
                'post_id' => (int) ($v['id'] ?? 0) ?: null,
                'url'     => mb_substr($url, 0, 500),
                'title'   => mb_substr(trim(html_entity_decode((string) ($v['title']['rendered'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 0, 255) ?: null,
                'mod'     => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $mod) ? str_replace('T', ' ', substr($mod, 0, 19)) : null,
                'dealer'  => (int) ((array) ($v['dealer'] ?? []))[0] ?: null,
                'cond'    => $cond,
            ];
        }
        if (count($r['data']) < 100) {
            break;
        }
    }
    if ($total !== null && count($listed) < 0.98 * $total) {
        $complete = false;
        $lines[] = 'Read ' . count($listed) . " of the {$total} cars NTT’s feed reported.";
    }
    $up = $pdo->prepare("
        INSERT INTO ntt_stock (stock_key, post_id, url, title, source_modified, dealer_term_id, condition_type,
                               first_seen_at, last_seen_at, missed_reads, gone_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE post_id = VALUES(post_id), url = VALUES(url), title = VALUES(title),
                                source_modified = VALUES(source_modified), dealer_term_id = VALUES(dealer_term_id),
                                condition_type = VALUES(condition_type), last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
    ");
    foreach ($listed as $key => $v) {
        $up->execute([$key, $v['post_id'], $v['url'], $v['title'], $v['mod'], $v['dealer'], $v['cond']]);
    }
    $nc = $pdo->prepare("SELECT COUNT(*) FROM ntt_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();
    $lines[] = count($listed) . " cars in NTT’s car list ({$newCars} new).";

    // ── 3. Cars that left ──
    $gone   = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM ntt_stock WHERE gone_at IS NULL")->fetchColumn();
    if ($complete && count($listed) > 0 && count($listed) >= 0.5 * $active) {
        $pdo->prepare("UPDATE ntt_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ?")
            ->execute([$started]);
        $g = $pdo->prepare("UPDATE ntt_stock SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?");
        $g->execute([SD_NTT_GONE_AFTER]);
        $gone = $g->rowCount();
    } elseif ($complete) {
        $complete = false;
        $lines[] = 'The car list had only ' . count($listed) . " cars against {$active} in the copy, so nothing was marked gone.";
    }

    // ── 4. Car pages: new ones first (a car can't be listed until its page is read, and sold cars leave straight away: read
    //    last, they waited behind every re-read and the stock shrank, 2 Jan 2027), then changed ones, then any not read for
    //    SD_NTT_RECHECK_DAYS ──
    $q = $pdo->prepare("
        SELECT stock_key, url FROM ntt_stock
        WHERE gone_at IS NULL AND detail_attempts < ?
          AND (detail_fetched_at IS NULL
               OR (source_modified IS NOT NULL AND (detail_modified IS NULL OR source_modified > detail_modified))
               OR detail_fetched_at < NOW() - INTERVAL " . SD_NTT_RECHECK_DAYS . " DAY)
        ORDER BY detail_fetched_at IS NOT NULL,
                 source_modified IS NULL OR (detail_modified IS NOT NULL AND source_modified <= detail_modified),
                 detail_fetched_at, first_seen_at
        LIMIT 5000
    ");
    $q->execute([SD_NTT_MAX_ATTEMPTS]);
    $cols = ['make', 'model', 'year', 'price', 'mileage', 'colour', 'fuel_type', 'transmission', 'drive', 'body_type',
             'engine_cc', 'doors', 'seats', 'power_kw', 'description', 'image_urls'];
    $save = $pdo->prepare("
        UPDATE ntt_stock SET " . implode(', ', array_map(static fn($c) => "`{$c}` = ?", $cols)) . ",
               stock_number = UPPER(stock_key), condition_type = COALESCE(condition_type, ?),
               detail_fetched_at = NOW(), detail_modified = source_modified, detail_attempts = 0, detail_error = NULL
        WHERE stock_key = ?
    ");
    $fail    = $pdo->prepare("UPDATE ntt_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE stock_key = ?");
    $goneOne = $pdo->prepare("UPDATE ntt_stock SET gone_at = NOW(), detail_error = ? WHERE stock_key = ? AND last_seen_at < ?");
    $read = $failed = $closed = 0;
    foreach ($q->fetchAll() as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_NTT_PAUSE_US);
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
        $p = sdNttParseCarPage($res['body'], (string) $row['stock_key']);
        if (!$p['ok']) {
            $fail->execute([$p['error'], $row['stock_key']]);
            $failed++;
            continue;
        }
        $save->execute(array_merge(array_map(static fn($c) => $p['row'][$c], $cols), [$p['row']['condition_page'], $row['stock_key']]));
        $read++;
    }
    $gone += $closed;

    // ── 5. Dealership addresses (dealerships with cars, not read in SD_NTT_ADDRESS_DAYS) ──
    $addrDone = 0;
    $todo = $pdo->query("
        SELECT dealer_term_id, dealership_url FROM ntt_dealers
        WHERE dealership_url IS NOT NULL AND listed_cars > 0
          AND (address_fetched_at IS NULL OR address_fetched_at < NOW() - INTERVAL " . SD_NTT_ADDRESS_DAYS . " DAY)
        ORDER BY address_fetched_at IS NOT NULL, address_fetched_at LIMIT 80
    ")->fetchAll();
    $saveAddr = $pdo->prepare("
        UPDATE ntt_dealers SET street = ?, city = ?, province = ?, postal_code = ?, latitude = ?, longitude = ?,
               address_fetched_at = NOW() WHERE dealer_term_id = ?
    ");
    foreach ($todo as $d) {
        if (microtime(true) >= $deadline + 120) {                       // a little past the page budget is fine: few pages
            break;
        }
        usleep(SD_NTT_PAUSE_US);
        $res = $fetch((string) $d['dealership_url']);
        $a = $res['body'] !== null ? sdNttParseDealershipPage($res['body']) : null;
        if ($a !== null) {
            $saveAddr->execute([$a['street'], $a['city'], $a['province'], $a['postal_code'], $a['latitude'], $a['longitude'], (int) $d['dealer_term_id']]);
            $addrDone++;
        }
    }

    $left = (int) $pdo->query("
        SELECT COUNT(*) FROM ntt_stock WHERE gone_at IS NULL AND detail_attempts < " . SD_NTT_MAX_ATTEMPTS . "
          AND (detail_fetched_at IS NULL OR (source_modified IS NOT NULL AND (detail_modified IS NULL OR source_modified > detail_modified)))
    ")->fetchColumn();
    $lines[] = "Read {$read} car page(s)" . ($closed ? ", {$closed} no longer on the site" : '')
             . ($failed ? ", {$failed} failed (retried next run)" : '') . ($left > 0 ? ", {$left} still to read (carried over)" : '')
             . ($addrDone ? "; {$addrDone} dealership address(es) read." : '.');
    $lines[] = $complete ? "{$gone} car(s) gone from the site." : 'Nothing marked gone from the car list, because it wasn’t read in full.';

    $pdo->prepare("
        UPDATE ntt_crawls SET finished_at = NOW(), complete = ?, listed = ?, new_cars = ?, gone_cars = ?, pages_read = ?,
               pages_failed = ?, pages_left = ?, note = ? WHERE id = ?
    ")->execute([$complete ? 1 : 0, count($listed), $newCars, $gone, $read, $failed, $left, mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM ntt_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/** SQL condition for rows that can be imported: page read, a dealership, still on the site. */
function sdNttImportableSql(string $alias = ''): string
{
    $a = $alias !== '' ? $alias . '.' : '';
    return "{$a}gone_at IS NULL AND {$a}detail_fetched_at IS NOT NULL AND {$a}dealer_term_id IS NOT NULL";
}

/**
 * NTT's dealerships with at least one car read so far, by name.
 * @return list<array{dealer_term_id:int, name:string, cars:int, new:int, used:int, demo:int, street:?string, city:?string, province:?string, postal_code:?string, lat:?float, lng:?float}>
 */
function sdNttBranches(): array
{
    if (!sdNttReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.dealer_term_id, d.name, d.street, d.city, d.province, d.postal_code, d.latitude, d.longitude,
               COUNT(*) AS cars, SUM(s.condition_type = 'new') AS n_new, SUM(s.condition_type = 'used') AS n_used,
               SUM(s.condition_type = 'demo') AS n_demo
        FROM ntt_stock s JOIN ntt_dealers d ON d.dealer_term_id = s.dealer_term_id
        WHERE " . sdNttImportableSql('s') . "
        GROUP BY d.dealer_term_id ORDER BY d.name
    ")->fetchAll();
    return array_map(static fn($r) => [
        'dealer_term_id' => (int) $r['dealer_term_id'], 'name' => (string) $r['name'], 'cars' => (int) $r['cars'],
        'new' => (int) $r['n_new'], 'used' => (int) $r['n_used'], 'demo' => (int) $r['n_demo'],
        'street' => $r['street'], 'city' => $r['city'], 'province' => $r['province'], 'postal_code' => $r['postal_code'],
        'lat' => $r['latitude'] !== null ? (float) $r['latitude'] : null, 'lng' => $r['longitude'] !== null ? (float) $r['longitude'] : null,
    ], $rows);
}

/** Names for NTT dealer term ids. @return array<int,string> */
function sdNttBranchNames(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
    if (!$ids || !sdNttReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT dealer_term_id, name FROM ntt_dealers WHERE dealer_term_id IN ({$ph})");
    $s->execute($ids);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$id, $name]) {
        $out[(int) $id] = (string) $name;
    }
    foreach ($ids as $id) {
        $out[$id] ??= 'Dealership ' . $id;
    }
    return $out;
}

/**
 * How far the copy has got.
 * @return array{ready:bool, last_run:?array, last_complete:?string, fresh:bool, listed:int, read:int, waiting:int, cars:int, new:int, used:int, demo:int}
 */
function sdNttStatus(): array
{
    $out = ['ready' => sdNttReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'listed' => 0, 'read' => 0, 'waiting' => 0, 'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM ntt_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM ntt_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_NTT_FRESH_HOURS * 3600;
    $c = $pdo->query("SELECT COUNT(*) AS l, SUM(detail_fetched_at IS NOT NULL) AS r, SUM(detail_fetched_at IS NULL) AS w FROM ntt_stock WHERE gone_at IS NULL")->fetch();
    $d = $pdo->query("
        SELECT COUNT(*) AS cars, SUM(condition_type = 'new') AS n, SUM(condition_type = 'used') AS u, SUM(condition_type = 'demo') AS dm
        FROM ntt_stock WHERE " . sdNttImportableSql() . "
    ")->fetch();
    $out['listed']  = (int) ($c['l'] ?? 0);
    $out['read']    = (int) ($c['r'] ?? 0);
    $out['waiting'] = (int) ($c['w'] ?? 0);
    $out['cars']    = (int) ($d['cars'] ?? 0);
    $out['new']     = (int) ($d['n'] ?? 0);
    $out['used']    = (int) ($d['u'] ?? 0);
    $out['demo']    = (int) ($d['dm'] ?? 0);
    return $out;
}

/** The NTT dealership a SalesDesk dealership lists, or null. */
function sdNttDealerBranch(int $dealerId): ?int
{
    if (!sdNttReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT dealer_term_id FROM ntt_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/** Another SalesDesk dealership already listing this NTT dealership (NTT import still on). One each way. */
function sdNttBranchClaimedBy(int $termId, int $exceptDealerId): ?array
{
    if (!sdNttReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM ntt_dealer_branches nb
        JOIN dealers d ON d.id = nb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'ntt'
        WHERE nb.dealer_term_id = ? AND nb.dealer_id <> ? LIMIT 1
    ");
    $s->execute([$termId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/** Record which NTT dealership a SalesDesk dealership lists (replacing its previous one). Audited when it changes. */
function sdNttLinkBranch(int $dealerId, int $termId, ?int $actorId): void
{
    if (!sdNttReady() || $termId <= 0) {
        return;
    }
    $before = sdNttDealerBranch($dealerId);
    if ($before === $termId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM ntt_dealer_branches WHERE dealer_id = ? OR dealer_term_id = ?")->execute([$dealerId, $termId]);
    $pdo->prepare("INSERT INTO ntt_dealer_branches (dealer_term_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$termId, $dealerId, $actorId]);
    writeAuditLog('dealer.ntt_branch', 'dealer', $dealerId, ['dealer_term_id' => $before],
        ['dealer_term_id' => $termId, 'name' => sdNttBranchNames([$termId])[$termId] ?? null], $actorId);
}

/** @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}} */
function sdNttDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdNttReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'ntt'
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

function sdNttSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdNttReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'ntt'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/** @return string '' if fine, else the message to show. */
function sdNttCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. NTT’s site doesn’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/** @return list<array{dealer_id:int, company_name:string, term_id:?int, commission:array}> */
function sdNttRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdNttReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'ntt'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id' => (int) $d['id'], 'company_name' => (string) $d['company_name'],
        'term_id' => sdNttDealerBranch((int) $d['id']), 'commission' => sdNttDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read the car list and changed pages, then refresh each dealership. Throws when nothing worked. */
function sdNttNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdNttReady()) {
        return ['NTT stock isn’t installed yet: run 0048 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/NttImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdNttCrawl($deadline - min(900, $budget * 0.3));

    $status  = sdNttStatus();
    $targets = sdNttRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has NTT import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['term_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs one NTT import first (to pick its NTT dealership and both commissions).";
            continue;
        }
        try {
            $r = (new NttImporter())->sync($t['dealer_id'], (string) $t['term_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed.', $name, $r['imported'], $r['updated'], $r['marked_sold'], $r['failed']) . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'ntt', 'dealer_term_id' => $t['term_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read of NTT’s car list in the last ' . SD_NTT_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, listed, pages_read FROM ntt_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['listed'] === 0 && (int) $last['pages_read'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read NTT’s site. Listings were left as they were.");
    }
    return $lines;
}
