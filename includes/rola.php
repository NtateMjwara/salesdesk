<?php
/**
 * SalesDesk — Rola Motors stock  (0069, brand importer "rola"). A copy of the Super Group module (includes/supergroup.php):
 * Rola's site runs on the same platform.
 *
 * Rola Motors (www.rola.co.za: ~29 dealerships in the Western Cape: Toyota, VW, Ford, Mercedes-Benz, GWM Haval, BYD,
 * Mahindra, Volvo, Stellantis, Mazda and more, in Somerset West, Stellenbosch, Hermanus, Malmesbury, Vredenburg,
 * Bredasdorp, Caledon, Robertson and Riversdale) lists every car on one page, /cars-for-sale/, with its price, specs,
 * description, first photo and dealership (name and street address). Each car's own page adds its VIN and all its
 * photos. robots.txt allows both (/api/ is off-limits and isn't used). Decided with Sfiso, 22 Dec 2026
 * (docs/decisions/brand-importers.md, "Rola Motors"): build it now, new, used and demo cars, renew the photo links,
 * same as Super Group:
 *
 *   1. One nightly job (cron/rola-nightly.php, "rola_nightly") keeps a copy in rola_stock: the stock list (one request,
 *      ~1 060 cars on 22 Dec 2026), then car pages one at a time with a pause (sdRolaReadPages): cars at dealerships on
 *      SalesDesk first, and in each group new cars, then cars whose photo links are about to expire, then pages not read
 *      for SD_ROLA_RECHECK_DAYS. Adding dealerships on SalesDesk reads their cars' pages straight away. Ask Rola for an
 *      official feed once they're a customer.
 *   2. One SalesDesk dealership per Rola dealership, each with its own business account (includes/rola_dealerships.php,
 *      Admin → Dealerships → Rola dealerships), linked in rola_dealer_branches.
 *   3. A dealership imports from that copy instantly (RolaImporter), and the same nightly job refreshes every dealership
 *      with Rola switched on. Commission is set per dealership (one amount for new cars, one for used and demo), once on
 *      each car's first import.
 *
 * Differences from Super Group: the list's field names are quoted ("brand": "FORD"); Rola's stockId is rounded on its
 * site ("1.533499e+06"), so a car is keyed by the end of its address ("668-41d0064402"); the list carries each car's
 * description; Rola's pages show no M&M code. Photos: the same signed CloudFront links as Super Group's, renewed the
 * same way. A car whose page hasn't been read yet shows the first photo from the stock list (read every night).
 *
 * Rola's "CPO" cars are demo cars when the stock number says so ("…DEM…"), else used. Guard: sdRolaReady() (0069).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_ROLA_SITE          = 'https://www.rola.co.za';
const SD_ROLA_LIST_PATH     = '/cars-for-sale/';
const SD_ROLA_PHOTO_HOST    = 'https://d2kns8mn2a7yzy.cloudfront.net/listing_images/';
const SD_ROLA_USER_AGENT    = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_ROLA_PAUSE_US      = 1_000_000;    // between car pages
const SD_ROLA_RECHECK_DAYS  = 10;           // read each car's page again at least this often
const SD_ROLA_RENEW_HOURS   = 24;           // ... and once its photo links expire within this many hours (or have)
const SD_ROLA_MAX_ATTEMPTS  = 5;            // failed page reads in a row before a car's page is left alone
const SD_ROLA_MIN_LIST      = 200;          // a stock list with fewer cars is taken as a broken page
const SD_ROLA_GONE_AFTER    = 2;            // complete reads in a row without a car before it counts as gone
const SD_ROLA_FRESH_HOURS   = 72;           // a dealership import only marks cars sold if the copy is this fresh
const SD_ROLA_REF_PREFIX    = 'supergroup:'; // vehicle_imports.source_ref = 'supergroup:<dealership id>'

/** The 0069 tables and the new-car commission columns exist. */
function sdRolaReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('rola_dealers', 'rola_stock', 'rola_crawls', 'rola_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * One page of Rola's site under /cars-for-sale/ (the stock list or a car page). Only ever reads that site, over
 * https, without following redirects. @return array{code:int, body:?string, error:string}
 */
function sdRolaFetch(string $path): array
{
    if (!str_starts_with($path, SD_ROLA_LIST_PATH) || str_contains($path, '..') || str_contains($path, '?')) {
        return ['code' => 0, 'body' => null, 'error' => 'Not a Rola car address SalesDesk reads.'];
    }
    $ch = curl_init(SD_ROLA_SITE . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 90,
        CURLOPT_USERAGENT      => SD_ROLA_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXFILESIZE    => 30 * 1024 * 1024,
        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8', 'Accept-Language: en-ZA,en;q=0.9'],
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

/** Trimmed string or null. */
function sdRolaStr(mixed $v, int $max = 255): ?string
{
    if (!is_scalar($v)) {
        return null;
    }
    $s = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');
    return $s !== '' ? mb_substr($s, 0, $max) : null;
}

/**
 * The cars in the stock list: the page builds its list from a script (VLPData) with one object per car, e.g.
 * { "brand": "FORD", "model": "PUMA", "priceUnformatted":"339900", … "relPermalink": "\/cars-for-sale\/…", "dealerName": "…" }.
 * Only the first quoted value of each key is taken. @return list<array<string,string>>
 */
function sdRolaParseList(string $html): array
{
    $start = strpos($html, 'VLPData = [');
    if ($start === false) {
        return [];
    }
    $end = strpos($html, '];', $start);
    $body = substr($html, $start, $end === false ? null : $end - $start);
    $out = [];
    foreach (preg_split('/\},\s*\{/', $body) ?: [] as $obj) {
        $car = [];
        if (preg_match_all('/"?(\w+)"?:\s*"((?:[^"\\\\]|\\\\.)*)"/', $obj, $m, PREG_SET_ORDER)) {
            foreach ($m as [, $key, $raw]) {
                if (!isset($car[$key])) {
                    $v = json_decode('"' . $raw . '"');
                    $car[$key] = is_string($v) ? $v : stripcslashes($raw);
                }
            }
        }
        if (!empty($car['relPermalink'])) {
            $out[] = $car;
        }
    }
    return $out;
}

/** Rola's condition → SalesDesk's: NEW → new; CPO (their demos) → demo when the stock number says DEM, else used. */
function sdRolaDepartment(string $newUsed, string $stockNo): ?string
{
    return match (strtoupper(trim($newUsed))) {
        'NEW'  => 'new',
        'USED' => 'used',
        'CPO'  => str_contains(strtoupper($stockNo), 'DEM') ? 'demo' : 'used',
        'DEMO' => 'demo',
        default => null,
    };
}

/** A photo link on Rola's photo host, or null. */
function sdRolaPhoto(?string $url): ?string
{
    $u = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return $u !== '' && str_starts_with($u, SD_ROLA_PHOTO_HOST) && strlen($u) <= 1000 ? $u : null;
}

/** When a signed photo link expires (its Expires= time), or null when it doesn't say. */
function sdRolaPhotoExpiry(string $url): ?int
{
    return preg_match('/[?&]Expires=(\d{9,11})/', $url, $m) ? (int) $m[1] : null;
}

/**
 * One car from the stock list → a rola_stock row (without client_id, which comes from its dealership), or null
 * if it can't be used. @return array<string,mixed>|null
 */
function sdRolaRowFromList(array $c): ?array
{
    $id   = preg_match('~/([a-z0-9][a-z0-9-]{2,79})/$~i', (string) ($c['relPermalink'] ?? ''), $k) ? strtolower($k[1]) : '';
    $path = (string) ($c['relPermalink'] ?? '');
    $dept = sdRolaDepartment((string) ($c['newUsed'] ?? ''), (string) ($c['stockNo'] ?? ''));
    $name = sdRolaStr($c['dealerName'] ?? null, 150);
    if ($id === '' || $dept === null || $name === null || !preg_match('~^/cars-for-sale/[^?#]+/$~', $path)) {
        return null;
    }
    $year    = (int) ($c['year'] ?? 0);
    $price   = (float) ($c['priceUnformatted'] ?? 0);
    $mileage = $c['mileage'] ?? '';
    return [
        'stock_id'     => $id,
        'dealer_name'  => $name,
        'dealer_addr'  => sdRolaStr($c['dealerAddress'] ?? null, 255),
        'url'          => mb_substr(SD_ROLA_SITE . $path, 0, 500),
        'department'   => $dept,
        'make'         => sdRolaStr($c['brand'] ?? null, 80),
        'model'        => sdRolaStr($c['model'] ?? null, 100),
        'variant'      => sdRolaStr($c['variant'] ?? null, 150) ?? sdRolaStr($c['modelRange'] ?? null, 150),
        'year'         => $year >= 1950 && $year <= 2100 ? $year : null,
        'price'        => $price > 0 ? round($price, 2) : null,
        'mileage'      => is_numeric($mileage) && (int) $mileage >= 0 ? (int) $mileage : null,
        'colour'       => sdRolaStr($c['colour'] ?? null, 80),
        'fuel_type'    => sdRolaStr($c['fuelType'] ?? null, 40),
        'transmission' => sdRolaStr($c['gearshift'] ?? null, 40),
        'body_type'    => sdRolaStr($c['bodyType'] ?? null, 60),
        'stock_code'   => sdRolaStr($c['stockNo'] ?? null, 40),
        'list_image'   => sdRolaPhoto($c['image'] ?? null),
        'description'  => is_string($c['disclaimer'] ?? null) && trim($c['disclaimer']) !== '' ? mb_substr(trim($c['disclaimer']), 0, 8000) : null,
    ];
}

/**
 * Read a car page: VIN and stock number (from its structured data), M&M code (none on Rola's pages), description and the dealership's
 * address (from the details list), and the gallery photos (the "slide galImage" pictures, in order; the "similar
 * cars" section has none). @return array{ok:bool, error:string, vin:?string, sku:?string, mm_code:?string,
 *   description:?string, address:?string, photos:list<string>}
 */
function sdRolaParseCarPage(string $html): array
{
    $out = ['ok' => false, 'error' => '', 'vin' => null, 'sku' => null, 'mm_code' => null, 'description' => null,
            'address' => null, 'photos' => []];
    $ld = null;
    if (preg_match_all('~<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $m)) {
        foreach ($m[1] as $json) {
            $d = json_decode($json, true);
            if (is_array($d) && ($d['@type'] ?? '') === 'Car') {
                $ld = $d;
                break;
            }
        }
    }
    if ($ld === null) {
        $out['error'] = 'No car details on the page (the page layout may have changed, or the car has gone).';
        return $out;
    }
    $vin = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($ld['vehicleIdentificationNumber'] ?? '')));
    $out['vin'] = strlen($vin) === 17 ? $vin : null;
    $out['sku'] = sdRolaStr($ld['sku'] ?? null, 40);

    // The visible details: "Label:" then its value on the next line.
    $text  = preg_replace('~<script\b.*?</script>|<style\b.*?</style>~s', '', $html) ?? '';
    $text  = html_entity_decode((string) preg_replace('/<[^>]+>/', "\n", $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = array_values(array_filter(array_map(static fn($l) => trim((string) preg_replace('/\s+/u', ' ', $l)), explode("\n", $text)),
        static fn($l) => $l !== ''));
    $after = static function (string $label) use ($lines): ?string {
        $i = array_search($label, $lines, true);
        return $i !== false && isset($lines[$i + 1]) ? $lines[$i + 1] : null;
    };
    $mm = (string) $after('MMCode:');
    $out['mm_code'] = preg_match('/^(?!0+$)\d{5,8}$/', $mm) ? $mm : null;
    $ai = array_search('Additional Information', $lines, true);
    $di = array_search('Dealership Information', $lines, true);
    if ($ai !== false && $di !== false && $di > $ai + 1) {
        $desc = trim(implode("\n", array_slice($lines, $ai + 1, $di - $ai - 1)));
        $out['description'] = mb_strlen(trim($desc, ". \n")) >= 3 ? mb_substr($desc, 0, 8000) : null;
    }
    $out['address'] = sdRolaStr($after('Address:'), 255);

    if (preg_match_all('/<img\b[^>]*>/i', $html, $imgs)) {
        $seen = [];
        foreach ($imgs[0] as $tag) {
            if (!preg_match('/class="[^"]*\bslide\b[^"]*\bgalImage\b[^"]*"/', $tag) || !preg_match('/\bsrc="([^"]+)"/', $tag, $src)) {
                continue;
            }
            $u = sdRolaPhoto($src[1]);
            $key = $u !== null ? strtok($u, '?') : null;
            if ($u !== null && !isset($seen[$key])) {
                $seen[$key] = true;
                $out['photos'][] = $u;
            }
        }
    }
    $out['ok'] = true;
    return $out;
}

/**
 * The nightly read until $deadline: the stock list, then car pages. $fetch is injectable for tests
 * (fn(string $path): array shaped like sdRolaFetch). @return list<string> log lines
 */
function sdRolaCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdRolaFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO rola_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM rola_crawls WHERE id = {$crawlId}")->fetchColumn();

    // ── 1. The stock list (one page) ──
    $res = $fetch(SD_ROLA_LIST_PATH);
    if ($res['body'] === null) {                                // one retry, a little later
        usleep(10 * SD_ROLA_PAUSE_US);
        $res = $fetch(SD_ROLA_LIST_PATH);
    }
    $rows = [];
    foreach ($res['body'] !== null ? sdRolaParseList($res['body']) : [] as $c) {
        $row = sdRolaRowFromList($c);
        if ($row !== null) {
            $rows[$row['stock_id']] = $row;
        }
    }
    $complete = count($rows) >= SD_ROLA_MIN_LIST;
    if ($res['body'] === null) {
        $lines[] = "Couldn’t read Rola’s stock list ({$res['error']}). Car pages were still read.";
    } elseif (!$complete) {
        $lines[] = 'Rola’s stock list had only ' . count($rows) . ' cars (the page may have changed), so nothing was marked gone.';
    }

    $found = ['new' => 0, 'used' => 0, 'demo' => 0];
    if ($rows) {
        $dealer = $pdo->prepare("
            INSERT INTO rola_dealers (name, address, first_seen_at, last_seen_at) VALUES (?, ?, NOW(), NOW())
            ON DUPLICATE KEY UPDATE address = COALESCE(VALUES(address), address), last_seen_at = NOW()
        ");
        $ids = [];
        foreach ($rows as $r) {
            if (!isset($ids[$r['dealer_name']])) {
                $dealer->execute([$r['dealer_name'], $r['dealer_addr']]);
                $ids[$r['dealer_name']] = true;
            }
        }
        $ids = $pdo->query("SELECT name, id FROM rola_dealers")->fetchAll(PDO::FETCH_KEY_PAIR);
        $cols = ['stock_id', 'client_id', 'url', 'department', 'make', 'model', 'variant', 'year', 'price', 'mileage', 'colour',
                 'fuel_type', 'transmission', 'body_type', 'stock_code', 'list_image', 'description'];
        $update = implode(', ', array_map(static fn($c) => "`{$c}` = VALUES(`{$c}`)", array_slice($cols, 1)));
        $upsert = $pdo->prepare("
            INSERT INTO rola_stock (`" . implode('`, `', $cols) . "`, first_seen_at, last_seen_at, missed_reads, gone_at)
            VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ", NOW(), NOW(), 0, NULL)
            ON DUPLICATE KEY UPDATE {$update}, last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
        ");
        foreach ($rows as $r) {
            $r['client_id'] = (int) ($ids[$r['dealer_name']] ?? 0);
            if ($r['client_id'] <= 0) {
                continue;
            }
            $found[$r['department']]++;
            $upsert->execute(array_map(static fn($c) => $r[$c], $cols));
        }
        $lines[] = sprintf('Stock list: %d cars (%d new, %d used, %d demo) at %d dealerships.',
            count($rows), $found['new'], $found['used'], $found['demo'], count(array_unique(array_column($rows, 'dealer_name'))));
    }

    $nc = $pdo->prepare("SELECT COUNT(*) FROM rola_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();

    // ── 2. Cars not on the list: missed after a complete read that found most of the stock; gone at the second ──
    $gone   = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM rola_stock WHERE gone_at IS NULL")->fetchColumn();
    if ($complete && count($rows) >= 0.5 * $active) {
        $pdo->prepare("UPDATE rola_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ?")
            ->execute([$started]);
        $g = $pdo->prepare("UPDATE rola_stock SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?");
        $g->execute([SD_ROLA_GONE_AFTER]);
        $gone = $g->rowCount();
        $lines[] = "{$newCars} new car(s) on the site, {$gone} gone from it.";
    } elseif ($complete) {
        $complete = false;
        $lines[] = 'Found only ' . count($rows) . " cars (the copy had {$active}), so nothing was marked gone this run.";
    }

    // ── 3. Car pages (cars at dealerships on SalesDesk first) ──
    ['read' => $read, 'failed' => $failed, 'left' => $left] = sdRolaReadPages($deadline, null, $fetch);
    $lines[] = "Read {$read} car page(s)" . ($failed ? ", {$failed} failed" : '') . ($left ? ", {$left} left for the next run" : '') . '.';

    $pdo->prepare("
        UPDATE rola_crawls SET finished_at = NOW(), complete = ?, new_found = ?, used_found = ?, demo_found = ?,
               new_cars = ?, gone_cars = ?, pages_read = ?, pages_failed = ?, pages_left = ?, note = ?
        WHERE id = ?
    ")->execute([$complete ? 1 : 0, $found['new'], $found['used'], $found['demo'], $newCars, $gone, $read, $failed, $left,
                 mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM rola_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/**
 * Read the car pages that are due until $deadline: cars at Rola dealerships listed on SalesDesk first (11 Dec
 * 2026, Super Group: cars showed one photo for days while the first read went through all its pages in no particular order), and
 * within each group new cars, then photo links about to expire (or expired), then pages not read for
 * SD_ROLA_RECHECK_DAYS. $clientIds limits it to those Rola dealerships (used when they're added on
 * SalesDesk). $stockIds reads exactly those cars' pages (the hourly photo links job, includes/photo_links.php). A car
 * whose page failed too often is still tried once a night when its photo links have run out. $fetch is injectable for
 * tests. @return array{read:int, failed:int, left:int}
 */
function sdRolaReadPages(float $deadline, ?array $clientIds = null, ?callable $fetch = null, ?array $stockIds = null): array
{
    $fetch ??= 'sdRolaFetch';
    $pdo  = Database::getInstance();
    $only = '';
    $args = [SD_ROLA_MAX_ATTEMPTS];
    if ($clientIds !== null) {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds), static fn($i) => $i > 0)));
        if (!$clientIds) {
            return ['read' => 0, 'failed' => 0, 'left' => 0];
        }
        $only = ' AND s.client_id IN (' . implode(',', array_fill(0, count($clientIds), '?')) . ')';
        $args = array_merge($args, $clientIds);
    }
    $due = "(s.detail_fetched_at IS NULL
               OR s.photos_expire_at IS NULL OR s.photos_expire_at < NOW() + INTERVAL " . SD_ROLA_RENEW_HOURS . " HOUR
               OR s.detail_fetched_at < NOW() - INTERVAL " . SD_ROLA_RECHECK_DAYS . " DAY)";
    $tries = '(s.detail_attempts < ? OR s.photos_expire_at < NOW())';
    if ($stockIds !== null) {
        $stockIds = array_values(array_unique(array_map('strval', $stockIds)));
        if (!$stockIds) {
            return ['read' => 0, 'failed' => 0, 'left' => 0];
        }
        $only .= ' AND s.stock_id IN (' . implode(',', array_fill(0, count($stockIds), '?')) . ')';
        $args  = array_merge($args, $stockIds);
        $due   = '1 = 1';
        $tries = 's.detail_attempts < ?';
    }
    $q = $pdo->prepare("
        SELECT s.stock_id, s.url, s.stock_code FROM rola_stock s
        LEFT JOIN rola_dealer_branches b ON b.client_id = s.client_id
        WHERE s.gone_at IS NULL AND {$tries}{$only} AND {$due}
        ORDER BY b.client_id IS NULL, s.detail_fetched_at IS NOT NULL, s.photos_expire_at IS NOT NULL, s.photos_expire_at,
                 s.detail_fetched_at, s.first_seen_at
        LIMIT 5000
    ");
    $q->execute($args);
    $save = $pdo->prepare("
        UPDATE rola_stock SET vin = ?, mm_code = ?, description = COALESCE(?, description), image_urls = ?, photos_expire_at = ?,
               detail_fetched_at = NOW(), detail_attempts = 0, detail_error = NULL
        WHERE stock_id = ?
    ");
    $fail = $pdo->prepare("UPDATE rola_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE stock_id = ?");
    $postal = $pdo->prepare("
        UPDATE rola_dealers d JOIN rola_stock s ON s.client_id = d.id SET d.postal_code = ?
        WHERE s.stock_id = ? AND (d.postal_code IS NULL OR d.postal_code <> ?)
    ");
    $due = $q->fetchAll();
    $read = $failed = 0;
    foreach ($due as $i => $car) {
        if (microtime(true) >= $deadline) {
            break;
        }
        if ($i > 0) {
            usleep(SD_ROLA_PAUSE_US);
        }
        $path = (string) parse_url((string) $car['url'], PHP_URL_PATH);
        $r = $fetch($path);
        if ($r['body'] === null) {
            $failed++;
            $fail->execute([mb_substr($r['code'] === 404 ? 'The car’s page is gone (404).' : $r['error'], 0, 255), $car['stock_id']]);
            continue;
        }
        $p = sdRolaParseCarPage($r['body']);
        if (!$p['ok'] || ($p['sku'] !== null && $car['stock_code'] !== null && strcasecmp($p['sku'], (string) $car['stock_code']) !== 0)) {
            $failed++;
            $fail->execute([mb_substr($p['ok'] ? 'The page showed another car (stock number ' . $p['sku'] . ').' : $p['error'], 0, 255), $car['stock_id']]);
            continue;
        }
        $expiries = array_filter(array_map('sdRolaPhotoExpiry', $p['photos']));
        $save->execute([$p['vin'], $p['mm_code'], $p['description'], json_encode($p['photos'], JSON_UNESCAPED_SLASHES),
                        $expiries ? date('Y-m-d H:i:s', min($expiries)) : null, $car['stock_id']]);
        if ($p['address'] !== null && preg_match('/\b(\d{4})$/', $p['address'], $pc)) {
            $postal->execute([$pc[1], $car['stock_id'], $pc[1]]);
        }
        $read++;
    }
    return ['read' => $read, 'failed' => $failed, 'left' => max(0, count($due) - $read - $failed)];
}

/** SA province of a Rola dealership: all of Rola's dealerships are in the Western Cape ("27 Dealerships in Western Cape"). */
function sdRolaProvince(?string $address, ?string $name = null): ?string
{
    return 'Western Cape';
}

/**
 * Rola's dealerships in the copy (every dealership with at least one car), by name, with the street address the
 * stock list gives and the province worked out from its towns.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, address:?string, postal_code:?string}>
 */
function sdRolaBranches(): array
{
    if (!sdRolaReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id AS client_id, d.name, d.address, d.postal_code, COUNT(*) AS cars,
               SUM(s.department = 'new') AS n_new, SUM(s.department = 'used') AS n_used, SUM(s.department = 'demo') AS n_demo
        FROM rola_stock s JOIN rola_dealers d ON d.id = s.client_id
        WHERE s.gone_at IS NULL
        GROUP BY d.id, d.name, d.address, d.postal_code
        ORDER BY d.name
    ")->fetchAll();
    return array_map(static fn($r) => [
        'client_id'   => (int) $r['client_id'],
        'name'        => (string) $r['name'],
        'cars'        => (int) $r['cars'],
        'new'         => (int) $r['n_new'],
        'used'        => (int) $r['n_used'],
        'demo'        => (int) $r['n_demo'],
        'province'    => sdRolaProvince($r['address'], (string) $r['name']),
        'address'     => $r['address'] !== null ? (string) $r['address'] : null,
        'postal_code' => $r['postal_code'] !== null ? (string) $r['postal_code'] : null,
    ], $rows);
}

/** Names for Rola dealership ids. @return array<int,string> */
function sdRolaBranchNames(array $clientIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $clientIds), static fn($i) => $i > 0)));
    if (!$ids || !sdRolaReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT id, name FROM rola_dealers WHERE id IN ({$ph})");
    $s->execute($ids);
    $out = $s->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = array_combine(array_map('intval', array_keys($out)), array_map('strval', $out)) ?: [];
    foreach ($ids as $id) {
        $out[$id] ??= 'Rola dealership ' . $id;
    }
    return $out;
}

/**
 * How fresh the copy is.
 * @return array{ready:bool, last_run:?array, last_complete:?string, fresh:bool, cars:int, new:int, used:int, demo:int, read:int, waiting:int}
 */
function sdRolaStatus(): array
{
    $out = ['ready' => sdRolaReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0, 'read' => 0, 'waiting' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM rola_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM rola_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_ROLA_FRESH_HOURS * 3600;
    $c = $pdo->query("
        SELECT COUNT(*) AS cars, SUM(department = 'new') AS n, SUM(department = 'used') AS u, SUM(department = 'demo') AS d,
               SUM(detail_fetched_at IS NOT NULL) AS r
        FROM rola_stock WHERE gone_at IS NULL
    ")->fetch();
    $out['cars'] = (int) ($c['cars'] ?? 0);
    $out['read']    = (int) ($c['r'] ?? 0);
    $out['waiting'] = $out['cars'] - $out['read'];
    $out['new']  = (int) ($c['n'] ?? 0);
    $out['used'] = (int) ($c['u'] ?? 0);
    $out['demo'] = (int) ($c['d'] ?? 0);
    return $out;
}

/** The Rola dealership (rola_dealers.id) a SalesDesk dealership lists, or null. */
function sdRolaDealerBranch(int $dealerId): ?int
{
    if (!sdRolaReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT client_id FROM rola_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/**
 * Another SalesDesk dealership already listing this Rola dealership, with Rola import still switched on for
 * it (offline ones included). One each way, so the same cars are never listed twice.
 * @return array{id:int, company_name:string}|null
 */
function sdRolaBranchClaimedBy(int $clientId, int $exceptDealerId): ?array
{
    if (!sdRolaReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM rola_dealer_branches hb
        JOIN dealers d ON d.id = hb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'rola'
        WHERE hb.client_id = ? AND hb.dealer_id <> ?
        LIMIT 1
    ");
    $s->execute([$clientId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/**
 * Record which Rola dealership a SalesDesk dealership lists (replacing its previous one; the importer then marks
 * the previous one's cars sold). A link held by a dealership with Rola switched off moves here (callers check
 * sdRolaBranchClaimedBy first). Audited when it changes.
 */
function sdRolaLinkBranch(int $dealerId, int $clientId, ?int $actorId): void
{
    if (!sdRolaReady() || $clientId <= 0) {
        return;
    }
    $before = sdRolaDealerBranch($dealerId);
    if ($before === $clientId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM rola_dealer_branches WHERE dealer_id = ? OR client_id = ?")->execute([$dealerId, $clientId]);
    $pdo->prepare("INSERT INTO rola_dealer_branches (client_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$clientId, $dealerId, $actorId]);
    writeAuditLog('dealer.rola_branch', 'dealer', $dealerId, ['client_id' => $before],
        ['client_id' => $clientId, 'name' => sdRolaBranchNames([$clientId])[$clientId] ?? null], $actorId);
}

/**
 * Commission for a dealership's new Rola cars: 'used' (used and demo) and 'new' (brand-new), each
 * ['type' => fixed|percentage, 'value' => float] or null when it has none yet.
 * @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}}
 */
function sdRolaDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdRolaReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'rola'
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

/** Remember a dealership's two Rola commissions (for its new cars from the nightly job). */
function sdRolaSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdRolaReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'rola'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/**
 * Check a commission pair. @return string '' if fine, else the message to show.
 */
function sdRolaCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. Rola’s stock doesn’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/**
 * Dealerships the nightly job refreshes: Rola switched on (offline ones too, so their stock is current when they
 * go live), with their Rola dealership and commissions.
 * @return list<array{dealer_id:int, company_name:string, client_id:?int, commission:array}>
 */
function sdRolaRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdRolaReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'rola'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id'    => (int) $d['id'],
        'company_name' => (string) $d['company_name'],
        'client_id'    => sdRolaDealerBranch((int) $d['id']),
        'commission'   => sdRolaDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read the stock, then refresh each dealership. Returns log lines; throws when nothing worked. */
function sdRolaNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdRolaReady()) {
        return ['Rola stock isn’t installed yet: run 0069 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/RolaImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdRolaCrawl($deadline - min(900, $budget * 0.4));   // the refreshes write a lot of cars: leave them time

    $status  = sdRolaStatus();
    $targets = sdRolaRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has Rola import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['client_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs one Rola import first (to pick its Rola dealership and both commissions).";
            continue;
        }
        try {
            $r = (new RolaImporter())->sync($t['dealer_id'], (string) $t['client_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed, %d not listed (no photos)%s.', $name,
                $r['imported'], $r['updated'], $r['marked_sold'], $r['failed'], $r['skipped'], $r['removed'] ? ", {$r['removed']} deleted (no photos)" : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'rola', 'client_id' => $t['client_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read in the last ' . SD_ROLA_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, new_found + used_found + demo_found AS found, pages_read FROM rola_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['found'] === 0 && (int) $last['pages_read'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read Rola’s site. Listings were left as they were.");
    }
    return $lines;
}
