<?php
/**
 * SalesDesk — CMH Group stock  (0050, brand importer "cmh")
 *
 * CMH Group's site (cmh.co.za, "CMH Pre-Owned Cars") is WordPress with WooCommerce; its robots.txt allows the car
 * pages. Decided with Sfiso, 6 Dec 2026 (docs/decisions/brand-importers.md, "CMH Group"): build it now from the public
 * site, used and demo cars, same as NTT: one SalesDesk dealership per CMH dealership (each with its own business
 * account and two commissions), offline by default. How it reads the site:
 *
 *   1. WordPress's public feed (/wp-json/wp/v2/): the dealers terms (names, car counts) and the car list (product,
 *      100 a request, with each car's dealership, CMH's label, province and when it last changed). About 20 requests.
 *   2. WooCommerce's public store feed (/wp-json/wc/store/v1/products): every car's current price (the "Now" price of
 *      a special), stock code and description. About 19 requests, every night, so prices are never more than a day old.
 *   3. Each car's own page: make, model, year, mileage, the specifications list and the photos (on
 *      www.carshophub.co.za, the stock service CMH uses). Only pages that are new or changed since they were last read
 *      (and each again after SD_CMH_RECHECK_DAYS), one at a time with a pause.
 *   4. CMH's dealer list (every 30 days; a script on the "Find a dealer" page): each dealership's street address.
 *
 * Condition: CMH's own labels mix used and demo ("retail" holds both). "special-demo" is demo; "used-special" and
 * "retail-2" are used; "special-new" is new; anything else is demo when it has at most SD_CMH_DEMO_MAX_KM and is no
 * more than a year old, else used. CMH's pages show no VIN or colour; cars are matched on CMH's stock code.
 * Never stored: the dealerships' phone numbers and lead email addresses. A car is gone after two complete car-list
 * reads without it. Guard: sdCmhReady() (0050).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_CMH_SITE         = 'https://cmh.co.za';
const SD_CMH_PHOTO_HOST   = 'https://www.carshophub.co.za/XMLFeedOutput/VehicleImages/';
const SD_CMH_DEALER_LIST  = '/wp-content/themes/genesis-sample/js/brandscript3.js';
const SD_CMH_USER_AGENT   = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_CMH_PAUSE_US     = 1_000_000;
const SD_CMH_RECHECK_DAYS = 14;
const SD_CMH_MAX_ATTEMPTS = 5;
const SD_CMH_GONE_AFTER   = 2;
const SD_CMH_FRESH_HOURS  = 72;
const SD_CMH_ADDRESS_DAYS = 30;
const SD_CMH_DEMO_MAX_KM  = 15000;       // a "retail" car with at most this mileage and at most a year old is a demo
const SD_CMH_REF_PREFIX   = 'cmh:';      // vehicle_imports.source_ref = 'cmh:<dealer term id>'

/** The 0050 tables and the two commission columns exist. */
function sdCmhReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('cmh_stock', 'cmh_dealers', 'cmh_crawls', 'cmh_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * GET a page, a feed address or the dealer list on CMH's site. Only cmh.co.za over https; of /wp-json/ only
 * WordPress's public feed and WooCommerce's store product list; redirects aren't followed.
 * @return array{code:int, body:?string, error:string, headers:array<string,string>}
 */
function sdCmhFetch(string $url): array
{
    $path = (string) parse_url($url, PHP_URL_PATH);
    $feed = str_starts_with($path, '/wp-json/wp/v2/') || $path === '/wp-json/wc/store/v1/products';
    if (!str_starts_with($url, SD_CMH_SITE . '/') || (str_starts_with($path, '/wp-json/') && !$feed)
        || str_starts_with($path, '/wp-admin') || str_contains($url, 'add-to-cart')) {
        return ['code' => 0, 'body' => null, 'error' => 'Not a CMH address SalesDesk reads.', 'headers' => []];
    }
    $headers = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => SD_CMH_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXFILESIZE    => 12 * 1024 * 1024,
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

/** "2026-ford-ranger-…-10bmdemu04555" → "10bmdemu04555" (CMH's stock code is the last part of the address). */
function sdCmhStockKey(string $slugOrUrl): ?string
{
    $slug = basename(rtrim((string) (parse_url($slugOrUrl, PHP_URL_PATH) ?: $slugOrUrl), '/'));
    $last = strtolower((string) substr((string) strrchr('-' . $slug, '-'), 1));
    return preg_match('/^[a-z0-9]{6,40}$/', $last) && preg_match('/\d/', $last) ? $last : null;
}

/** Plain text from a bit of WordPress HTML. */
function sdCmhText(?string $html): string
{
    $t = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace("/[ \t\x{00A0}]+/u", ' ', $t));
}

/**
 * Used, demo or new, from CMH's label, the mileage and the year (see the file comment).
 */
function sdCmhCondition(?string $label, ?int $mileage, ?int $year): string
{
    return match ($label) {
        'special-demo'             => 'demo',
        'used-special', 'retail-2' => 'used',
        'special-new'              => 'new',
        default                    => ($mileage !== null && $mileage <= SD_CMH_DEMO_MAX_KM && $year !== null && $year >= (int) date('Y') - 1)
                                        ? 'demo' : 'used',
    };
}

/**
 * "143 North Rand Rd, Beyers Park, Boksburg,Johannesburg 1459" → street, suburb, city, postal code (the province is
 * taken from CMH's cars instead: its dealer list has at least one wrong).
 */
function sdCmhParseAddress(string $raw): array
{
    $raw   = (string) preg_replace('/&\s*,\s*/', '& ', html_entity_decode(str_replace('\/', '/', $raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $raw   = (string) preg_replace('/\s+(\d{4})\s*$/', ', $1', trim($raw));          // "Johannesburg 1459"
    $skip  = ['south africa', 'gauteng', 'kwazulu-natal', 'kwa-zulu natal', 'kwazulu natal', 'kzn', 'western cape', 'eastern cape',
              'free state', 'limpopo', 'mpumalanga', 'north west', 'northern cape'];
    $parts = [];
    foreach (array_map('trim', explode(',', $raw)) as $p) {
        $p = trim((string) preg_replace('/\s+/', ' ', $p));
        if ($p !== '' && !in_array(mb_strtolower($p), $skip, true) && !in_array(mb_strtolower($p), array_map('mb_strtolower', $parts), true)) {
            $parts[] = $p;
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
    return ['street' => $street !== '' ? mb_substr($street, 0, 160) : null, 'suburb' => $suburb !== null ? mb_substr($suburb, 0, 80) : null,
            'city' => $city !== null ? mb_substr($city, 0, 80) : null, 'postal_code' => $postal];
}

/** Lower case letters and digits, without "CMH", "Kempster", "and" or "Cars": how CMH's two name lists are compared. */
function sdCmhNameKey(string $name): string
{
    $n = mb_strtolower(str_replace('&', ' and ', html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $n = preg_replace('/\b(cmh|kempster|and|cars)\b/u', ' ', $n) ?? $n;
    return preg_replace('/[^a-z0-9]+/', '', $n) ?? '';
}

/**
 * CMH's dealer list (a script on the "Find a dealer" page): dealership name, brand and street address.
 * @return list<array{name:string, brand:?string, address:string}>
 */
function sdCmhParseDealerList(string $js): array
{
    $out = [];
    if (preg_match_all('/\{([^{}]*"dealership"[^{}]*)\}/', $js, $blocks)) {
        foreach ($blocks[1] as $b) {
            preg_match_all('/"(\w+)"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $b, $kv, PREG_SET_ORDER);
            $f = [];
            foreach ($kv as $m) {
                $f[$m[1]] = trim(stripcslashes($m[2]));
            }
            if (($f['dealership'] ?? '') !== '' && ($f['address_line_1'] ?? '') !== '') {
                $out[] = ['name' => $f['dealership'], 'brand' => ($f['brand'] ?? '') ?: null, 'address' => $f['address_line_1']];
            }
        }
    }
    return $out;
}

/** The dealer-list entry for one of CMH's dealerships: by name, else same brand with the town in its address. */
function sdCmhMatchDealerListEntry(string $termName, array $list): ?array
{
    $key = sdCmhNameKey($termName);
    foreach ($list as $e) {
        if (sdCmhNameKey($e['name']) === $key) {
            return $e;
        }
    }
    $words = preg_split('/\s+/', trim((string) preg_replace('/\b(cmh|kempster|and|cars)\b/i', ' ', $termName))) ?: [];
    $place = mb_strtolower((string) end($words));
    $brand = mb_strtolower((string) ($words[0] ?? ''));
    if ($place === '' || $brand === '' || $place === $brand) {
        return null;
    }
    foreach ($list as $e) {
        if (str_contains(mb_strtolower($e['name']), $brand) && preg_match('/\b' . preg_quote($place, '/') . '\b/iu', $e['address'])) {
            return $e;
        }
    }
    return null;
}

/**
 * Read a car page: make, model, year, mileage and fuel (the summary under the price), the specifications list, the
 * price (schema.org offer, as a fallback for the store feed) and the main gallery's photos.
 * @return array{ok:bool, error:string, row:?array}
 */
function sdCmhParseCarPage(string $html): array
{
    $summary = [];
    if (preg_match_all("~CMH-Group-([A-Za-z-]+)-Icon[^>]*>\s*</div>\s*<div class=['\"]detailInfo['\"]>\s*<span[^>]*>(.*?)</span>~s", $html, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $summary[strtolower($x[1])] ??= sdCmhText($x[2]);
        }
    }
    if (($summary['make'] ?? '') === '' || ($summary['model'] ?? '') === '') {
        return ['ok' => false, 'error' => 'No make or model on the page (the page layout may have changed).', 'row' => null];
    }
    $specs = [];
    if (preg_match_all('~<span class="specHeading">\s*(.*?)\s*:?\s*</span>\s*<span class="[^"]*specValue[^"]*">\s*(.*?)\s*</span>~s', $html, $rows, PREG_SET_ORDER)) {
        foreach ($rows as $r) {
            $k = rtrim(sdCmhText($r[1]), ': ');
            if ($k !== '') {
                $specs[$k] ??= sdCmhText($r[2]);
            }
        }
    }
    $price = null;
    if (preg_match_all('~<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $ld)) {
        foreach ($ld[1] as $j) {
            foreach ((array) (json_decode($j, true)['@graph'] ?? []) as $g) {
                if (($g['@type'] ?? '') === 'Product' && is_numeric($g['offers'][0]['price'] ?? null)) {
                    $price = round((float) $g['offers'][0]['price'], 2);
                }
            }
        }
    }
    // The main gallery only (the thumbnail strip below it repeats the photos and can hold broken ones); CMH's order,
    // with "extras" banners (a photo with CMH's branding and a list of fitted extras) moved to the end.
    $images = $banners = [];
    $g1 = strpos($html, 'gallery_1');
    $g2 = $g1 !== false ? strpos($html, 'gallery_2', $g1) : false;
    if ($g1 !== false) {
        $seg = substr($html, $g1, $g2 !== false ? $g2 - $g1 : 60000);
        if (preg_match_all('~<img[^>]*\ssrc="(' . preg_quote(SD_CMH_PHOTO_HOST, '~') . '[^"]+)"~i', $seg, $im)) {
            foreach ($im[1] as $u) {
                $u = html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!preg_match('~\.(jpe?g|png|webp)$~i', (string) parse_url($u, PHP_URL_PATH)) || in_array($u, $images, true) || in_array($u, $banners, true)) {
                    continue;
                }
                if (stripos(basename($u), 'extras') !== false) {
                    $banners[] = $u;
                } else {
                    $images[] = $u;
                }
            }
        }
    }
    $technical = ['acceleration', 'driven wheels', 'engine capacity', 'fuel type', 'transmission type', 'gears', 'engine power',
                  'torque', 'doors', 'fuel average consumption', 'body type', 'seats', 'colour', 'color'];
    $features = [];
    foreach ($specs as $k => $v) {
        if (in_array(strtolower($k), $technical, true) || in_array(strtolower($v), ['', 'n/a', 'no', 'none', '-', '0'], true)) {
            continue;
        }
        $features[] = in_array(strtolower($v), ['std', 'yes', 'standard', 'opt', 'optional'], true) ? $k : "{$k} ({$v})";
    }
    $num  = static fn($x): ?float => preg_match('/(\d+(?:[.,]\d+)?)/', str_replace(' ', '', (string) $x), $mm) ? (float) str_replace(',', '.', $mm[1]) : null;
    $str  = static fn($x, int $max = 255): ?string => is_scalar($x) && trim((string) $x) !== '' && strtolower(trim((string) $x)) !== 'n/a'
        ? mb_substr(trim((string) $x), 0, $max) : null;
    $year = (int) ($summary['year'] ?? 0);
    $km   = $num($summary['mileage'] ?? null);
    $litres = $num($specs['Engine Capacity'] ?? null);
    $cc   = $litres === null ? null : (int) round($litres < 20 ? $litres * 1000 : $litres);
    $kw   = $num($specs['Engine Power'] ?? null);
    $doors = $num($specs['Doors'] ?? null);
    return ['ok' => true, 'error' => '', 'row' => [
        'make'         => $str($summary['make'], 80),
        'model'        => $str($summary['model'], 100),
        'year'         => $year >= 1950 && $year <= 2100 ? $year : null,
        'mileage'      => $km !== null && $km >= 0 && $km < 3_000_000 ? (int) $km : null,
        'fuel_type'    => $str($specs['Fuel Type'] ?? null, 40) ?? $str($summary['fuel-type'] ?? null, 40),
        'transmission' => $str($specs['Transmission Type'] ?? null, 40),
        'drive'        => $str($specs['Driven Wheels'] ?? null, 40),
        'body_type'    => $str($specs['Body Type'] ?? null, 60),
        'engine_cc'    => $cc !== null && $cc > 300 && $cc < 20000 ? $cc : null,
        'doors'        => $doors !== null && $doors > 0 && $doors < 10 ? (int) $doors : null,
        'power_kw'     => $kw !== null && $kw > 0 && $kw < 2000 ? (int) $kw : null,
        'page_price'   => $price !== null && $price > 0 ? $price : null,
        'features'     => json_encode(array_slice($features, 0, 60), JSON_UNESCAPED_UNICODE),
        'image_urls'   => json_encode(array_merge($images, $banners), JSON_UNESCAPED_SLASHES),
    ]];
}

/**
 * The nightly read: dealers and car list from the WordPress feed, prices from the store feed, then the car pages that
 * are new or changed, then the dealer list's addresses, until $deadline. $fetch is injectable for tests.
 * @return list<string> log lines
 */
function sdCmhCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdCmhFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO cmh_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM cmh_crawls WHERE id = {$crawlId}")->fetchColumn();
    $json = static function (string $url) use ($fetch): ?array {
        $res = $fetch($url);
        if ($res['body'] === null) {
            usleep(5 * SD_CMH_PAUSE_US);
            $res = $fetch($url);
        }
        $d = $res['body'] !== null ? json_decode($res['body'], true) : null;
        return is_array($d) ? ['data' => $d, 'headers' => $res['headers'] ?? []] : null;
    };
    $feed = static fn(string $route, array $q): string => SD_CMH_SITE . '/wp-json/' . $route . '?' . http_build_query($q);

    // ── 1. Dealers ──
    $dealers = $json($feed('wp/v2/dealers', ['per_page' => 100, '_fields' => 'id,name,slug,count']));
    $upDealer = $pdo->prepare("
        INSERT INTO cmh_dealers (dealer_term_id, name, slug, listed_cars) VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE name = VALUES(name), slug = VALUES(slug), listed_cars = VALUES(listed_cars)
    ");
    foreach ((array) ($dealers['data'] ?? []) as $t) {
        $name = trim(html_entity_decode((string) ($t['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ((int) ($t['id'] ?? 0) > 0 && $name !== '') {
            $upDealer->execute([(int) $t['id'], mb_substr($name, 0, 150), mb_substr((string) ($t['slug'] ?? ''), 0, 150) ?: null, max(0, (int) ($t['count'] ?? 0))]);
        }
    }

    // ── 2. The car list ──
    $listed    = [];
    $provinces = [];                                                   // dealer term => province counts, from CMH's cars
    $complete  = $dealers !== null;
    $total     = null;
    $provName  = ['gauteng' => 'Gauteng', 'kwazulu-natal' => 'KwaZulu-Natal', 'western-cape' => 'Western Cape', 'eastern-cape' => 'Eastern Cape',
                  'free-state' => 'Free State', 'limpopo' => 'Limpopo', 'mpumalanga' => 'Mpumalanga', 'north-west' => 'North West',
                  'northern-cape' => 'Northern Cape'];
    for ($page = 1; $page <= 100; $page++) {
        usleep(SD_CMH_PAUSE_US);
        $r = $json($feed('wp/v2/product', ['per_page' => 100, 'page' => $page, 'orderby' => 'id', 'order' => 'asc',
                                           '_fields' => 'id,slug,link,modified_gmt,title,dealers,class_list']));
        if ($r === null) {
            $complete = false;
            $lines[] = "Couldn’t read page {$page} of CMH’s car list. The list is incomplete this run.";
            break;
        }
        $total ??= isset($r['headers']['x-wp-total']) ? (int) $r['headers']['x-wp-total'] : null;
        foreach ($r['data'] as $v) {
            $key = is_array($v) ? sdCmhStockKey((string) ($v['slug'] ?? '')) : null;
            $url = is_array($v) ? (string) ($v['link'] ?? '') : '';
            if ($key === null || !str_starts_with($url, SD_CMH_SITE . '/preowned/')) {
                continue;
            }
            $label = $prov = null;
            foreach ((array) ($v['class_list'] ?? []) as $c) {
                if (str_starts_with((string) $c, 'statuses-')) {
                    $label ??= substr((string) $c, 9);
                } elseif (str_starts_with((string) $c, 'provinces-')) {
                    $prov ??= $provName[substr((string) $c, 10)] ?? null;
                }
            }
            $dealer = (int) ((array) ($v['dealers'] ?? []))[0] ?: null;
            if ($dealer !== null && $prov !== null) {
                $provinces[$dealer][$prov] = ($provinces[$dealer][$prov] ?? 0) + 1;
            }
            $title = (string) ($v['title']['rendered'] ?? '');
            $mod   = (string) ($v['modified_gmt'] ?? '');
            $listed[$key] = [
                'post_id' => (int) ($v['id'] ?? 0) ?: null,
                'url'     => mb_substr($url, 0, 500),
                'title'   => mb_substr(str_replace('×', 'x', sdCmhText($title)), 0, 255) ?: null,
                'variant' => preg_match('~<span>(.*?)</span>~s', $title, $sp) ? (mb_substr(str_replace('×', 'x', sdCmhText($sp[1])), 0, 150) ?: null) : null,   // "4×4" → "4x4"
                'mod'     => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $mod) ? str_replace('T', ' ', substr($mod, 0, 19)) : null,
                'dealer'  => $dealer,
                'label'   => $label !== null ? mb_substr($label, 0, 40) : null,
            ];
        }
        if (count($r['data']) < 100) {
            break;
        }
    }
    if ($total !== null && count($listed) < 0.98 * $total) {
        $complete = false;
        $lines[] = 'Read ' . count($listed) . " of the {$total} cars CMH’s feed reported.";
    }
    $up = $pdo->prepare("
        INSERT INTO cmh_stock (stock_key, post_id, url, title, variant, source_modified, dealer_term_id, status_label,
                               first_seen_at, last_seen_at, missed_reads, gone_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE post_id = VALUES(post_id), url = VALUES(url), title = VALUES(title), variant = VALUES(variant),
                                source_modified = VALUES(source_modified), dealer_term_id = VALUES(dealer_term_id),
                                status_label = VALUES(status_label), last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
    ");
    foreach ($listed as $key => $v) {
        $up->execute([$key, $v['post_id'], $v['url'], $v['title'], $v['variant'], $v['mod'], $v['dealer'], $v['label']]);
    }
    $setProv = $pdo->prepare("UPDATE cmh_dealers SET province = ? WHERE dealer_term_id = ?");
    foreach ($provinces as $termId => $counts) {
        arsort($counts);
        $setProv->execute([array_key_first($counts), $termId]);
    }
    $nc = $pdo->prepare("SELECT COUNT(*) FROM cmh_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();
    $lines[] = count($listed) . " cars in CMH’s car list ({$newCars} new).";

    // ── 3. Cars that left ──
    $gone   = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM cmh_stock WHERE gone_at IS NULL")->fetchColumn();
    if ($complete && count($listed) > 0 && count($listed) >= 0.5 * $active) {
        $pdo->prepare("UPDATE cmh_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ?")
            ->execute([$started]);
        $g = $pdo->prepare("UPDATE cmh_stock SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?");
        $g->execute([SD_CMH_GONE_AFTER]);
        $gone = $g->rowCount();
    } elseif ($complete) {
        $complete = false;
        $lines[] = 'The car list had only ' . count($listed) . " cars against {$active} in the copy, so nothing was marked gone.";
    }

    // ── 4. Prices (and descriptions) from the store feed, every car, every night ──
    $setPrice = $pdo->prepare("
        UPDATE cmh_stock SET price = ?, stock_number = COALESCE(?, stock_number), description = COALESCE(?, description), price_read_at = NOW()
        WHERE post_id = ? AND gone_at IS NULL
    ");
    $prices = 0;
    for ($page = 1; $page <= 100; $page++) {
        usleep(SD_CMH_PAUSE_US);
        $r = $json($feed('wc/store/v1/products', ['per_page' => 100, 'page' => $page, 'orderby' => 'id', 'order' => 'asc']));
        if ($r === null) {
            $lines[] = "Couldn’t read page {$page} of CMH’s prices; the rest keep yesterday’s.";
            break;
        }
        foreach ($r['data'] as $p) {
            $minor = (int) ($p['prices']['currency_minor_unit'] ?? 0);
            $raw   = $p['prices']['price'] ?? null;
            if (!is_array($p) || !is_numeric($raw) || (int) ($p['id'] ?? 0) <= 0) {
                continue;
            }
            $price = round((float) $raw / (10 ** max(0, min(4, $minor))), 2);
            $sku   = preg_match('/^[A-Za-z0-9]{4,40}$/', (string) ($p['sku'] ?? '')) ? strtoupper((string) $p['sku']) : null;
            $desc  = sdCmhText((string) ($p['description'] ?? ''));
            $setPrice->execute([$price > 0 ? $price : null, $sku, $desc !== '' ? mb_substr($desc, 0, 8000) : null, (int) $p['id']]);
            $prices += $setPrice->rowCount() > 0 ? 1 : 0;
        }
        if (count($r['data']) < 100) {
            break;
        }
    }

    // ── 5. Car pages: new ones first, then changed ones, then any not read for SD_CMH_RECHECK_DAYS ──
    $q = $pdo->prepare("
        SELECT stock_key, url, status_label FROM cmh_stock
        WHERE gone_at IS NULL AND detail_attempts < ?
          AND (detail_fetched_at IS NULL
               OR (source_modified IS NOT NULL AND (detail_modified IS NULL OR source_modified > detail_modified))
               OR detail_fetched_at < NOW() - INTERVAL " . SD_CMH_RECHECK_DAYS . " DAY)
        ORDER BY detail_fetched_at IS NOT NULL, detail_fetched_at, first_seen_at
        LIMIT 5000
    ");
    $q->execute([SD_CMH_MAX_ATTEMPTS]);
    $cols = ['make', 'model', 'year', 'mileage', 'fuel_type', 'transmission', 'drive', 'body_type', 'engine_cc', 'doors', 'power_kw',
             'features', 'image_urls'];
    $save = $pdo->prepare("
        UPDATE cmh_stock SET " . implode(', ', array_map(static fn($c) => "`{$c}` = ?", $cols)) . ",
               condition_type = ?, price = COALESCE(price, ?), stock_number = COALESCE(stock_number, UPPER(stock_key)),
               detail_fetched_at = NOW(), detail_modified = source_modified, detail_attempts = 0, detail_error = NULL
        WHERE stock_key = ?
    ");
    $fail    = $pdo->prepare("UPDATE cmh_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE stock_key = ?");
    $goneOne = $pdo->prepare("UPDATE cmh_stock SET gone_at = NOW(), detail_error = ? WHERE stock_key = ? AND last_seen_at < ?");
    $read = $failed = $closed = 0;
    foreach ($q->fetchAll() as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_CMH_PAUSE_US);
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
        $p = sdCmhParseCarPage($res['body']);
        if (!$p['ok']) {
            $fail->execute([$p['error'], $row['stock_key']]);
            $failed++;
            continue;
        }
        $cond = sdCmhCondition($row['status_label'] !== null ? (string) $row['status_label'] : null, $p['row']['mileage'], $p['row']['year']);
        $save->execute(array_merge(array_map(static fn($c) => $p['row'][$c], $cols), [$cond, $p['row']['page_price'], $row['stock_key']]));
        $read++;
    }
    $gone += $closed;

    // ── 6. Addresses from CMH's dealer list (every SD_CMH_ADDRESS_DAYS) ──
    $addrDone = 0;
    $due = (int) $pdo->query("
        SELECT COUNT(*) FROM cmh_dealers WHERE listed_cars > 0
          AND (address_fetched_at IS NULL OR address_fetched_at < NOW() - INTERVAL " . SD_CMH_ADDRESS_DAYS . " DAY)
    ")->fetchColumn();
    if ($due > 0) {
        usleep(SD_CMH_PAUSE_US);
        $res  = $fetch(SD_CMH_SITE . SD_CMH_DEALER_LIST);
        $list = $res['body'] !== null ? sdCmhParseDealerList($res['body']) : [];
        if ($list) {
            $saveAddr = $pdo->prepare("
                UPDATE cmh_dealers SET brand = ?, street = ?, suburb = ?, city = ?, postal_code = ?, address_fetched_at = NOW()
                WHERE dealer_term_id = ?
            ");
            $tried = $pdo->prepare("UPDATE cmh_dealers SET address_fetched_at = NOW() WHERE dealer_term_id = ?");
            foreach ($pdo->query("SELECT dealer_term_id, name FROM cmh_dealers WHERE listed_cars > 0")->fetchAll() as $d) {
                $e = sdCmhMatchDealerListEntry((string) $d['name'], $list);
                if ($e === null) {
                    $tried->execute([(int) $d['dealer_term_id']]);
                    continue;
                }
                $a = sdCmhParseAddress($e['address']);
                $saveAddr->execute([$e['brand'] !== null ? mb_substr($e['brand'], 0, 60) : null, $a['street'], $a['suburb'], $a['city'],
                                    $a['postal_code'], (int) $d['dealer_term_id']]);
                $addrDone++;
            }
        }
    }

    $left = (int) $pdo->query("
        SELECT COUNT(*) FROM cmh_stock WHERE gone_at IS NULL AND detail_attempts < " . SD_CMH_MAX_ATTEMPTS . "
          AND (detail_fetched_at IS NULL OR (source_modified IS NOT NULL AND (detail_modified IS NULL OR source_modified > detail_modified)))
    ")->fetchColumn();
    $lines[] = "Prices read for {$prices} car(s). Read {$read} car page(s)" . ($closed ? ", {$closed} no longer on the site" : '')
             . ($failed ? ", {$failed} failed (retried next run)" : '') . ($left > 0 ? ", {$left} still to read (carried over)" : '')
             . ($addrDone ? "; {$addrDone} dealership address(es) from CMH’s dealer list." : '.');
    $lines[] = $complete ? "{$gone} car(s) gone from the site." : 'Nothing marked gone from the car list, because it wasn’t read in full.';

    $pdo->prepare("
        UPDATE cmh_crawls SET finished_at = NOW(), complete = ?, listed = ?, new_cars = ?, gone_cars = ?, prices_read = ?, pages_read = ?,
               pages_failed = ?, pages_left = ?, note = ? WHERE id = ?
    ")->execute([$complete ? 1 : 0, count($listed), $newCars, $gone, $prices, $read, $failed, $left, mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM cmh_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/** SQL condition for rows that can be imported: page read, a dealership, still on the site. */
function sdCmhImportableSql(string $alias = ''): string
{
    $a = $alias !== '' ? $alias . '.' : '';
    return "{$a}gone_at IS NULL AND {$a}detail_fetched_at IS NOT NULL AND {$a}dealer_term_id IS NOT NULL";
}

/**
 * CMH's dealerships with at least one car read so far, by name.
 * @return list<array{dealer_term_id:int, name:string, cars:int, new:int, used:int, demo:int, brand:?string, street:?string, suburb:?string, city:?string, province:?string, postal_code:?string}>
 */
function sdCmhBranches(): array
{
    if (!sdCmhReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.dealer_term_id, d.name, d.brand, d.street, d.suburb, d.city, d.province, d.postal_code,
               COUNT(*) AS cars, SUM(s.condition_type = 'new') AS n_new, SUM(s.condition_type = 'used') AS n_used,
               SUM(s.condition_type = 'demo') AS n_demo
        FROM cmh_stock s JOIN cmh_dealers d ON d.dealer_term_id = s.dealer_term_id
        WHERE " . sdCmhImportableSql('s') . "
        GROUP BY d.dealer_term_id ORDER BY d.name
    ")->fetchAll();
    return array_map(static fn($r) => [
        'dealer_term_id' => (int) $r['dealer_term_id'], 'name' => (string) $r['name'], 'cars' => (int) $r['cars'],
        'new' => (int) $r['n_new'], 'used' => (int) $r['n_used'], 'demo' => (int) $r['n_demo'], 'brand' => $r['brand'],
        'street' => $r['street'], 'suburb' => $r['suburb'], 'city' => $r['city'], 'province' => $r['province'], 'postal_code' => $r['postal_code'],
    ], $rows);
}

/** Names for CMH dealer term ids. @return array<int,string> */
function sdCmhBranchNames(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
    if (!$ids || !sdCmhReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT dealer_term_id, name FROM cmh_dealers WHERE dealer_term_id IN ({$ph})");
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
function sdCmhStatus(): array
{
    $out = ['ready' => sdCmhReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'listed' => 0, 'read' => 0, 'waiting' => 0, 'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM cmh_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM cmh_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_CMH_FRESH_HOURS * 3600;
    $c = $pdo->query("SELECT COUNT(*) AS l, SUM(detail_fetched_at IS NOT NULL) AS r, SUM(detail_fetched_at IS NULL) AS w FROM cmh_stock WHERE gone_at IS NULL")->fetch();
    $d = $pdo->query("
        SELECT COUNT(*) AS cars, SUM(condition_type = 'new') AS n, SUM(condition_type = 'used') AS u, SUM(condition_type = 'demo') AS dm
        FROM cmh_stock WHERE " . sdCmhImportableSql() . "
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

/** The CMH dealership a SalesDesk dealership lists, or null. */
function sdCmhDealerBranch(int $dealerId): ?int
{
    if (!sdCmhReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT dealer_term_id FROM cmh_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/** Another SalesDesk dealership already listing this CMH dealership (CMH import still on). One each way. */
function sdCmhBranchClaimedBy(int $termId, int $exceptDealerId): ?array
{
    if (!sdCmhReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM cmh_dealer_branches cb
        JOIN dealers d ON d.id = cb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'cmh'
        WHERE cb.dealer_term_id = ? AND cb.dealer_id <> ? LIMIT 1
    ");
    $s->execute([$termId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/** Record which CMH dealership a SalesDesk dealership lists (replacing its previous one). Audited when it changes. */
function sdCmhLinkBranch(int $dealerId, int $termId, ?int $actorId): void
{
    if (!sdCmhReady() || $termId <= 0) {
        return;
    }
    $before = sdCmhDealerBranch($dealerId);
    if ($before === $termId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM cmh_dealer_branches WHERE dealer_id = ? OR dealer_term_id = ?")->execute([$dealerId, $termId]);
    $pdo->prepare("INSERT INTO cmh_dealer_branches (dealer_term_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$termId, $dealerId, $actorId]);
    writeAuditLog('dealer.cmh_branch', 'dealer', $dealerId, ['dealer_term_id' => $before],
        ['dealer_term_id' => $termId, 'name' => sdCmhBranchNames([$termId])[$termId] ?? null], $actorId);
}

/** @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}} */
function sdCmhDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdCmhReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'cmh'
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

function sdCmhSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdCmhReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'cmh'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/** @return string '' if fine, else the message to show. */
function sdCmhCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. CMH’s site doesn’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/** @return list<array{dealer_id:int, company_name:string, term_id:?int, commission:array}> */
function sdCmhRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdCmhReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'cmh'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id' => (int) $d['id'], 'company_name' => (string) $d['company_name'],
        'term_id' => sdCmhDealerBranch((int) $d['id']), 'commission' => sdCmhDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read the car list, prices and changed pages, then refresh each dealership. Throws when nothing worked. */
function sdCmhNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdCmhReady()) {
        return ['CMH stock isn’t installed yet: run 0050 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/CmhImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdCmhCrawl($deadline - min(900, $budget * 0.3));

    $status  = sdCmhStatus();
    $targets = sdCmhRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has CMH import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['term_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs its CMH dealership and both commissions (Import page, or Admin → CMH dealerships).";
            continue;
        }
        try {
            $r = (new CmhImporter())->sync($t['dealer_id'], (string) $t['term_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed.', $name, $r['imported'], $r['updated'], $r['marked_sold'], $r['failed']) . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'cmh', 'dealer_term_id' => $t['term_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read of CMH’s car list in the last ' . SD_CMH_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, listed, pages_read FROM cmh_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['listed'] === 0 && (int) $last['pages_read'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read CMH’s site. Listings were left as they were.");
    }
    return $lines;
}
