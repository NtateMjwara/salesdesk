<?php
/**
 * SalesDesk — NMI stock  (0058, brand importer "nmi")
 *
 * NMI (NMI Durban South Motors, nmi.co.za) lists its used cars on MyWheels (mywheels.co.za) and runs its brand
 * dealership websites (audicity.co.za, nmitoyota.co.za, baronsvw.co.za, …) on the same WordPress system, which has a
 * "new vehicle listing" for new stock (on 10 Dec 2026 only the two Audi dealerships use it). Their robots.txt files
 * allow the car pages and ask for no pause. Decided with Sfiso, 10 Dec 2026 (docs/decisions/brand-importers.md, "NMI"):
 * build it now, MyWheels plus new cars, every MyWheels car labelled used (as MyWheels does), same as CMH and NTT (one
 * SalesDesk dealership per NMI dealership, each with its own business account and two commissions, offline by default).
 *
 *   1. WordPress's public feed on each site (/wp-json/wp/v2/pre_owned_vehicles on MyWheels, /new_vehicle_listing on
 *      each brand site): every car entry. ~15 requests for MyWheels, one or two per brand site.
 *   2. Each car's own page: its schema.org Vehicle (VIN, make, model, year, price, mileage, colour, gearbox, fuel,
 *      body, doors, the selling dealership with its address, the photos) and the service history. Cars never read
 *      first, then each again after SD_NMI_RECHECK_DAYS (the feeds' change dates are touched every night for every car,
 *      so they can't say which cars changed), one at a time with a pause, until the run's time is up.
 *   3. NMI's dealership list on nmi.co.za (one request): the province of each dealership, matched by name.
 *
 * The dealership comes from each car page (there's no dealership in the feeds). Photos are NMI's own
 * (content.nmi.co.za, filed by VIN). Mercedes-Benz dealerships' new cars are on Mercedes-Benz's national site, not
 * NMI's, so only their used cars (on MyWheels) come in. Never stored: the dealerships' phone numbers and email
 * addresses. A car is gone after two complete reads of its site's list without it. Guard: sdNmiReady() (0058).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

/** The sites read: short name => [site address, feed type, where most car pages are, listing]. */
const SD_NMI_SITES = [
    'mw'              => ['https://mywheels.co.za',           'pre_owned_vehicles',  '/pre-owned-vehicle/',   'used'],
    'audicity'        => ['https://audicity.co.za',           'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'audicenturycity' => ['https://audicenturycity.co.za',    'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'toyota'          => ['https://nmitoyota.co.za',          'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'ford'            => ['https://nmiford.co.za',            'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'barons'          => ['https://baronsvw.co.za',           'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'gwm'             => ['https://nmigwm.co.za',             'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'chery'           => ['https://nmichery.co.za',           'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'geely'           => ['https://nmigeely.co.za',           'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'mg'              => ['https://nmimg.co.za',              'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'omodajaecoo'     => ['https://nmiomodajaecoo.co.za',     'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'hino'            => ['https://www.nmihino.co.za',        'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'lexus'           => ['https://www.lexuscenturion.co.za', 'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
    'commercial'      => ['https://nmicommercial.co.za',      'new_vehicle_listing', '/new_vehicle_listing/', 'new'],
];
const SD_NMI_GROUP_SITE   = 'https://nmi.co.za';
const SD_NMI_PHOTO_HOST   = 'https://content.nmi.co.za/stockimages/';
const SD_NMI_USER_AGENT   = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_NMI_PAUSE_US     = 1_000_000;
const SD_NMI_RECHECK_DAYS = 3;           // re-read each car page about this often (prices, photos)
const SD_NMI_MAX_ATTEMPTS = 5;
const SD_NMI_GONE_AFTER   = 2;
const SD_NMI_FRESH_HOURS  = 72;
const SD_NMI_REF_PREFIX   = 'nmi:';      // vehicle_imports.source_ref = 'nmi:<nmi dealer id>'

/** The 0058 tables and the two commission columns exist. */
function sdNmiReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('nmi_stock', 'nmi_dealers', 'nmi_crawls', 'nmi_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The hosts SalesDesk reads from (each site, with and without "www."). @return array<string,true> */
function sdNmiHosts(): array
{
    $hosts = [];
    foreach (array_merge(array_column(SD_NMI_SITES, 0), [SD_NMI_GROUP_SITE]) as $site) {
        $h = (string) parse_url($site, PHP_URL_HOST);
        $hosts[$h] = true;
        $hosts[str_starts_with($h, 'www.') ? substr($h, 4) : 'www.' . $h] = true;
    }
    return $hosts;
}

/**
 * GET a feed address or a car page on one of NMI's sites. Only those hosts over https; of /wp-json/ only WordPress's
 * public feed; redirects aren't followed.
 * @return array{code:int, body:?string, error:string, headers:array<string,string>}
 */
function sdNmiFetch(string $url): array
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    $path = (string) parse_url($url, PHP_URL_PATH);
    if (!str_starts_with($url, 'https://') || !isset(sdNmiHosts()[$host])
        || (str_starts_with($path, '/wp-json/') && !str_starts_with($path, '/wp-json/wp/v2/'))
        || str_starts_with($path, '/wp-admin') || str_starts_with($path, '/wp-login')) {
        return ['code' => 0, 'body' => null, 'error' => 'Not an NMI address SalesDesk reads.', 'headers' => []];
    }
    $headers = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => SD_NMI_USER_AGENT,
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

/** Plain text from a bit of HTML. */
function sdNmiText(?string $html): string
{
    $t = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace("/[ \t\x{00A0}]+/u", ' ', $t));
}

/**
 * Lower case letters and digits, without "VW"/"Volkswagen" and "Centre": how dealership names are compared. NMI's sites
 * name some dealerships two ways ("Barons Woodmead" and "Barons VW Woodmead"; "Audi Century City" on new cars and
 * "Audi Centre Century City" on MyWheels).
 */
function sdNmiNameKey(string $name): string
{
    $n = mb_strtolower(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $n = preg_replace('/\b(vw|volkswagen|centre|center)\b/u', ' ', $n) ?? $n;
    return mb_substr(preg_replace('/[^a-z0-9]+/', '', $n) ?? '', 0, 150);
}

/** "Cnr Giel Basson and, Nathan Mallach St, N1 City, Cape Town, 7460, South Africa" → street, suburb, city, postal code. */
function sdNmiParseAddress(string $raw): array
{
    $raw   = (string) preg_replace('/(&|\band)\s*,\s*/i', '$1 ', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $skip  = ['south africa', 'gauteng', 'kwazulu-natal', 'kwazulu natal', 'kzn', 'western cape', 'eastern cape', 'free state',
              'limpopo', 'mpumalanga', 'north west', 'northern cape'];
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

/**
 * Read a car page: its schema.org Vehicle (with the selling dealership and photos) and the service history.
 * @return array{ok:bool, error:string, row:?array, dealer:?array{name:string, website:?string, address:?string}}
 */
function sdNmiParseCarPage(string $html): array
{
    $car = null;
    if (preg_match_all('~<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $ld)) {
        foreach ($ld[1] as $j) {
            $o = json_decode($j, true);
            if (is_array($o) && in_array('Vehicle', (array) ($o['@type'] ?? []), true)) {
                $car = $o;
                break;
            }
        }
    }
    if ($car === null) {
        return ['ok' => false, 'error' => 'No car details on the page (the page layout may have changed).', 'row' => null, 'dealer' => null];
    }
    $seller = $car['offers']['seller'] ?? [];
    $dealerName = trim(html_entity_decode((string) ($seller['name'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($dealerName === '') {
        return ['ok' => false, 'error' => 'The car page names no dealership.', 'row' => null, 'dealer' => null];
    }
    $address = $seller['address'] ?? null;
    $address = is_array($address) ? (string) ($address['streetAddress'] ?? '') : (string) $address;

    $str   = static fn($x, int $max = 255): ?string => is_scalar($x) && trim((string) $x) !== '' ? mb_substr(trim(html_entity_decode((string) $x, ENT_QUOTES | ENT_HTML5, 'UTF-8')), 0, $max) : null;
    $make  = $str($car['brand']['name'] ?? null, 80);
    $range = $str($car['vehicleConfiguration'] ?? null, 100);
    $full  = $str($car['model'] ?? null, 255) ?? '';
    // "Q2 35 TFSI URBAN EDITION TIP" with range "Q2" → model Q2, variant "35 TFSI URBAN EDITION TIP"; a leading make goes
    // too ("OMODA C5 1.5T ELEGANCE X" → "1.5T ELEGANCE X").
    $variant = $full;
    foreach ([$make, $range] as $lead) {
        if ($lead !== null && $lead !== '' && stripos($variant, $lead . ' ') === 0) {
            $variant = trim(mb_substr($variant, mb_strlen($lead)));
        }
    }
    $year  = (int) ($car['modelDate'] ?? 0);
    $km    = $car['mileageFromOdometer']['value'] ?? null;
    $price = $car['offers']['price'] ?? null;
    $vin   = strtoupper(trim((string) ($car['vehicleIdentificationNumber'] ?? '')));
    $doors = (int) ($car['numberOfDoors'] ?? 0);
    $service = preg_match('~spec-item-title">\s*Service History\s*</div>\s*<div[^>]*>\s*(.*?)\s*</div>~s', $html, $sh) ? $str(sdNmiText($sh[1]), 40) : null;
    $images = [];
    foreach ((array) ($car['image'] ?? []) as $u) {
        if (is_string($u) && str_starts_with($u, SD_NMI_PHOTO_HOST) && !in_array($u, $images, true)) {
            $images[] = $u;
        }
    }
    $desc = sdNmiText(str_replace(['\r\n', "\r\n"], "\n", (string) ($car['description'] ?? '')));
    return ['ok' => true, 'error' => '', 'dealer' => [
        'name'    => mb_substr($dealerName, 0, 150),
        'website' => $str($seller['url'] ?? null, 255),
        'address' => $address !== '' ? $address : null,
    ], 'row' => [
        'vehicle_id'      => $str($car['sku'] ?? null, 30),
        'vin'             => preg_match('/^[A-HJ-NPR-Z0-9]{11,17}$/', $vin) ? $vin : null,
        'make'            => $make,
        'model'           => $range ?? ($full !== '' ? mb_substr($full, 0, 100) : null),
        'variant'         => $variant !== '' && $variant !== $range ? mb_substr($variant, 0, 150) : null,
        'year'            => $year >= 1950 && $year <= 2100 ? $year : null,
        'price'           => is_numeric($price) && (float) $price > 0 ? round((float) $price, 2) : null,
        'mileage'         => is_numeric($km) && $km >= 0 && $km < 3_000_000 ? (int) $km : null,
        'colour'          => $str($car['color'] ?? null, 60),
        'fuel_type'       => $str($car['fuelType'] ?? null, 40),
        'transmission'    => $str($car['vehicleTransmission'] ?? null, 40),
        'body_type'       => $str($car['bodyType'] ?? null, 60),
        'doors'           => $doors > 0 && $doors < 10 ? $doors : null,
        'service_history' => $service,
        'description'     => $desc !== '' ? mb_substr($desc, 0, 8000) : null,
        'image_urls'      => json_encode($images, JSON_UNESCAPED_SLASHES),
    ]];
}

/** The id of an NMI dealership by the name a car page gives (made on first sight; the first name and address seen are kept). */
function sdNmiDealerId(array $dealer): ?int
{
    $key = sdNmiNameKey($dealer['name']);
    if ($key === '') {
        return null;
    }
    $a = $dealer['address'] !== null ? sdNmiParseAddress($dealer['address']) : ['street' => null, 'suburb' => null, 'city' => null, 'postal_code' => null];
    $pdo = Database::getInstance();
    $pdo->prepare("
        INSERT INTO nmi_dealers (name, name_key, website, street, suburb, city, postal_code) VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE website = COALESCE(website, VALUES(website)), street = COALESCE(street, VALUES(street)),
                                suburb = COALESCE(suburb, VALUES(suburb)), city = COALESCE(city, VALUES(city)),
                                postal_code = COALESCE(postal_code, VALUES(postal_code))
    ")->execute([$dealer['name'], $key, $dealer['website'], $a['street'], $a['suburb'], $a['city'], $a['postal_code']]);
    $s = $pdo->prepare("SELECT id FROM nmi_dealers WHERE name_key = ?");
    $s->execute([$key]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/**
 * The nightly read: every site's car list, then car pages (never read first, then the oldest), then provinces from
 * NMI's dealership list, until $deadline. $fetch is injectable for tests.
 * @return list<string> log lines
 */
function sdNmiCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdNmiFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO nmi_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM nmi_crawls WHERE id = {$crawlId}")->fetchColumn();
    $json = static function (string $url) use ($fetch): ?array {
        $res = $fetch($url);
        if ($res['body'] === null && $res['code'] !== 400) {
            usleep(5 * SD_NMI_PAUSE_US);
            $res = $fetch($url);
        }
        $d = $res['body'] !== null ? json_decode($res['body'], true) : null;
        return is_array($d) ? ['data' => $d, 'headers' => $res['headers'] ?? []] : null;
    };

    // ── 1. Each site's car list ──
    $up = $pdo->prepare("
        INSERT INTO nmi_stock (stock_key, site, listing, post_id, url, title, first_seen_at, last_seen_at, missed_reads, gone_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE url = VALUES(url), title = VALUES(title), last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
    ");
    $completeSites = [];
    $listedAll = 0;
    $mwComplete = false;
    foreach (SD_NMI_SITES as $site => [$base, $type, $carPath, $listing]) {
        $listed = 0;
        $total  = null;
        $ok     = true;
        for ($page = 1; $page <= 60; $page++) {
            usleep(SD_NMI_PAUSE_US);
            $r = $json($base . '/wp-json/wp/v2/' . $type . '?' . http_build_query(['per_page' => 100, 'page' => $page, 'orderby' => 'id',
                'order' => 'asc', '_fields' => 'id,link,title']));
            if ($r === null) {
                $ok = false;
                $lines[] = "Couldn’t read page {$page} of {$site}’s car list; its cars are left as they were.";
                break;
            }
            $total ??= isset($r['headers']['x-wp-total']) ? (int) $r['headers']['x-wp-total'] : null;
            foreach ($r['data'] as $v) {
                $id   = is_array($v) ? (int) ($v['id'] ?? 0) : 0;
                $link = is_array($v) ? (string) ($v['link'] ?? '') : '';
                $host = (string) parse_url($link, PHP_URL_HOST);
                // Any address on NMI's sites: most entries are under $carPath, but some aren't ("/new-vehicles/audi-9/").
                if ($id <= 0 || !isset(sdNmiHosts()[$host])) {
                    continue;
                }
                $title = mb_substr(sdNmiText((string) ($v['title']['rendered'] ?? '')), 0, 255) ?: null;
                $up->execute(["{$site}:{$id}", $site, $listing, $id, mb_substr($link, 0, 500), $title]);
                $listed++;
            }
            if (count($r['data']) < 100) {
                break;
            }
        }
        if ($ok && ($total === null || $listed >= 0.98 * $total)) {
            $completeSites[] = $site;
        } elseif ($ok) {
            $lines[] = "Read {$listed} of the {$total} cars {$site}’s feed reported; its cars are left as they were.";
        }
        $mwComplete = $mwComplete || ($site === 'mw' && in_array('mw', $completeSites, true));
        $listedAll += $listed;
    }
    $nc = $pdo->prepare("SELECT COUNT(*) FROM nmi_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();
    $byListing = $pdo->query("SELECT listing, COUNT(*) FROM nmi_stock WHERE gone_at IS NULL GROUP BY listing")->fetchAll(PDO::FETCH_KEY_PAIR);
    $lines[] = sprintf('%d car entries listed (%d used on MyWheels, %d new on NMI’s brand sites; %d new since the last run).',
        $listedAll, (int) ($byListing['used'] ?? 0), (int) ($byListing['new'] ?? 0), $newCars);

    // ── 2. Cars that left (only on sites whose list was read in full) ──
    $gone = 0;
    if ($completeSites) {
        $ph = implode(',', array_fill(0, count($completeSites), '?'));
        $pdo->prepare("UPDATE nmi_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ? AND site IN ({$ph})")
            ->execute(array_merge([$started], $completeSites));
        $g = $pdo->prepare("UPDATE nmi_stock SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?");
        $g->execute([SD_NMI_GONE_AFTER]);
        $gone = $g->rowCount();
    }

    // ── 3. Car pages: never read first (new cars before used), then the oldest ──
    $q = $pdo->prepare("
        SELECT stock_key, url, listing FROM nmi_stock
        WHERE gone_at IS NULL AND detail_attempts < ?
          AND (detail_fetched_at IS NULL OR detail_fetched_at < NOW() - INTERVAL " . SD_NMI_RECHECK_DAYS . " DAY)
        ORDER BY detail_fetched_at IS NOT NULL, listing = 'new' DESC, detail_fetched_at, first_seen_at
        LIMIT 8000
    ");
    $q->execute([SD_NMI_MAX_ATTEMPTS]);
    $cols = ['vehicle_id', 'vin', 'make', 'model', 'variant', 'year', 'price', 'mileage', 'colour', 'fuel_type', 'transmission', 'body_type',
             'doors', 'service_history', 'description', 'image_urls'];
    $save = $pdo->prepare("
        UPDATE nmi_stock SET " . implode(', ', array_map(static fn($c) => "`{$c}` = ?", $cols)) . ", nmi_dealer_id = ?,
               detail_fetched_at = NOW(), detail_attempts = 0, detail_error = NULL
        WHERE stock_key = ?
    ");
    $fail    = $pdo->prepare("UPDATE nmi_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE stock_key = ?");
    $goneOne = $pdo->prepare("UPDATE nmi_stock SET gone_at = NOW(), detail_error = ? WHERE stock_key = ? AND last_seen_at < ?");
    $read = $failed = $closed = 0;
    foreach ($q->fetchAll() as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_NMI_PAUSE_US);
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
        $p = sdNmiParseCarPage($res['body']);
        $dealerId = $p['ok'] ? sdNmiDealerId($p['dealer']) : null;
        if (!$p['ok'] || $dealerId === null) {
            $fail->execute([$p['error'] ?: 'No dealership on the car page.', $row['stock_key']]);
            $failed++;
            continue;
        }
        $save->execute(array_merge(array_map(static fn($c) => $p['row'][$c], $cols), [$dealerId, $row['stock_key']]));
        $read++;
    }
    $gone += $closed;

    // ── 4. Provinces from NMI's dealership list (one request) ──
    if ((int) $pdo->query("SELECT COUNT(*) FROM nmi_dealers WHERE province IS NULL")->fetchColumn() > 0) {
        usleep(SD_NMI_PAUSE_US);
        $r = $json(SD_NMI_GROUP_SITE . '/wp-json/wp/v2/nmi_dealerships?' . http_build_query(['per_page' => 100, '_fields' => 'title,class_list']));
        $provName = ['gauteng' => 'Gauteng', 'kwazulu-natal' => 'KwaZulu-Natal', 'western-cape' => 'Western Cape', 'eastern-cape' => 'Eastern Cape',
                     'free-state' => 'Free State', 'limpopo' => 'Limpopo', 'mpumalanga' => 'Mpumalanga', 'north-west' => 'North West',
                     'northern-cape' => 'Northern Cape'];
        $setProv = $pdo->prepare("UPDATE nmi_dealers SET province = ? WHERE name_key = ? AND province IS NULL");
        foreach ((array) ($r['data'] ?? []) as $d) {
            $prov = null;
            foreach ((array) ($d['class_list'] ?? []) as $c) {
                if (str_starts_with((string) $c, 'provinces-')) {
                    $prov ??= $provName[substr((string) $c, 10)] ?? null;
                }
            }
            if ($prov !== null) {
                $setProv->execute([$prov, sdNmiNameKey(sdNmiText((string) ($d['title']['rendered'] ?? '')))]);
            }
        }
    }

    $left = (int) $pdo->query("SELECT COUNT(*) FROM nmi_stock WHERE gone_at IS NULL AND detail_fetched_at IS NULL AND detail_attempts < " . SD_NMI_MAX_ATTEMPTS)->fetchColumn();
    $lines[] = "Read {$read} car page(s)" . ($closed ? ", {$closed} no longer on the site" : '') . ($failed ? ", {$failed} failed (retried next run)" : '')
             . ($left > 0 ? ", {$left} never read yet (carried over)." : '.');
    $lines[] = $mwComplete ? "{$gone} car(s) gone from the sites." : 'MyWheels’ list wasn’t read in full, so none of its cars were marked gone.';

    $pdo->prepare("
        UPDATE nmi_crawls SET finished_at = NOW(), complete = ?, listed = ?, new_cars = ?, gone_cars = ?, pages_read = ?, pages_failed = ?,
               pages_left = ?, note = ? WHERE id = ?
    ")->execute([$mwComplete ? 1 : 0, $listedAll, $newCars, $gone, $read, $failed, $left, mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM nmi_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/** SQL condition for rows that can be imported: page read, a dealership, still on the site. */
function sdNmiImportableSql(string $alias = ''): string
{
    $a = $alias !== '' ? $alias . '.' : '';
    return "{$a}gone_at IS NULL AND {$a}detail_fetched_at IS NOT NULL AND {$a}nmi_dealer_id IS NOT NULL";
}

/**
 * NMI's dealerships with at least one car read so far, by name.
 * @return list<array{nmi_dealer_id:int, name:string, cars:int, new:int, used:int, demo:int, street:?string, suburb:?string, city:?string, province:?string, postal_code:?string}>
 */
function sdNmiBranches(): array
{
    if (!sdNmiReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT d.id, d.name, d.street, d.suburb, d.city, d.province, d.postal_code,
               COUNT(DISTINCT COALESCE(s.vin, s.stock_key)) AS cars,
               COUNT(DISTINCT CASE WHEN s.listing = 'new' THEN COALESCE(s.vin, s.stock_key) END) AS n_new,
               COUNT(DISTINCT CASE WHEN s.listing = 'used' THEN COALESCE(s.vin, s.stock_key) END) AS n_used
        FROM nmi_stock s JOIN nmi_dealers d ON d.id = s.nmi_dealer_id
        WHERE " . sdNmiImportableSql('s') . "
        GROUP BY d.id ORDER BY d.name
    ")->fetchAll();
    return array_map(static fn($r) => [
        'nmi_dealer_id' => (int) $r['id'], 'name' => (string) $r['name'], 'cars' => (int) $r['cars'],
        'new' => (int) $r['n_new'], 'used' => (int) $r['n_used'], 'demo' => 0,
        'street' => $r['street'], 'suburb' => $r['suburb'], 'city' => $r['city'], 'province' => $r['province'], 'postal_code' => $r['postal_code'],
    ], $rows);
}

/** Names for NMI dealer ids. @return array<int,string> */
function sdNmiBranchNames(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
    if (!$ids || !sdNmiReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT id, name FROM nmi_dealers WHERE id IN ({$ph})");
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
function sdNmiStatus(): array
{
    $out = ['ready' => sdNmiReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'listed' => 0, 'read' => 0, 'waiting' => 0, 'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM nmi_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM nmi_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_NMI_FRESH_HOURS * 3600;
    $c = $pdo->query("SELECT COUNT(*) AS l, SUM(detail_fetched_at IS NOT NULL) AS r, SUM(detail_fetched_at IS NULL) AS w FROM nmi_stock WHERE gone_at IS NULL")->fetch();
    $d = $pdo->query("
        SELECT COUNT(DISTINCT COALESCE(vin, stock_key)) AS cars,
               COUNT(DISTINCT CASE WHEN listing = 'new' THEN COALESCE(vin, stock_key) END) AS n,
               COUNT(DISTINCT CASE WHEN listing = 'used' THEN COALESCE(vin, stock_key) END) AS u
        FROM nmi_stock WHERE " . sdNmiImportableSql() . "
    ")->fetch();
    $out['listed']  = (int) ($c['l'] ?? 0);
    $out['read']    = (int) ($c['r'] ?? 0);
    $out['waiting'] = (int) ($c['w'] ?? 0);
    $out['cars']    = (int) ($d['cars'] ?? 0);
    $out['new']     = (int) ($d['n'] ?? 0);
    $out['used']    = (int) ($d['u'] ?? 0);
    return $out;
}

/** The NMI dealership a SalesDesk dealership lists, or null. */
function sdNmiDealerBranch(int $dealerId): ?int
{
    if (!sdNmiReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT nmi_dealer_id FROM nmi_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/** Another SalesDesk dealership already listing this NMI dealership (NMI import still on). One each way. */
function sdNmiBranchClaimedBy(int $nmiId, int $exceptDealerId): ?array
{
    if (!sdNmiReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM nmi_dealer_branches nb
        JOIN dealers d ON d.id = nb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'nmi'
        WHERE nb.nmi_dealer_id = ? AND nb.dealer_id <> ? LIMIT 1
    ");
    $s->execute([$nmiId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/** Record which NMI dealership a SalesDesk dealership lists (replacing its previous one). Audited when it changes. */
function sdNmiLinkBranch(int $dealerId, int $nmiId, ?int $actorId): void
{
    if (!sdNmiReady() || $nmiId <= 0) {
        return;
    }
    $before = sdNmiDealerBranch($dealerId);
    if ($before === $nmiId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM nmi_dealer_branches WHERE dealer_id = ? OR nmi_dealer_id = ?")->execute([$dealerId, $nmiId]);
    $pdo->prepare("INSERT INTO nmi_dealer_branches (nmi_dealer_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$nmiId, $dealerId, $actorId]);
    writeAuditLog('dealer.nmi_branch', 'dealer', $dealerId, ['nmi_dealer_id' => $before],
        ['nmi_dealer_id' => $nmiId, 'name' => sdNmiBranchNames([$nmiId])[$nmiId] ?? null], $actorId);
}

/** @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}} */
function sdNmiDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdNmiReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'nmi'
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

function sdNmiSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdNmiReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'nmi'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/** @return string '' if fine, else the message to show. */
function sdNmiCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. NMI’s sites don’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/** @return list<array{dealer_id:int, company_name:string, nmi_id:?int, commission:array}> */
function sdNmiRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdNmiReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'nmi'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id' => (int) $d['id'], 'company_name' => (string) $d['company_name'],
        'nmi_id' => sdNmiDealerBranch((int) $d['id']), 'commission' => sdNmiDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read the car lists and pages, then refresh each dealership. Throws when nothing worked. */
function sdNmiNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdNmiReady()) {
        return ['NMI stock isn’t installed yet: run 0058 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/NmiImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdNmiCrawl($deadline - min(900, $budget * 0.3));

    $status  = sdNmiStatus();
    $targets = sdNmiRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has NMI import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['nmi_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs its NMI dealership and both commissions (Import page, or Admin → NMI dealerships).";
            continue;
        }
        try {
            $r = (new NmiImporter())->sync($t['dealer_id'], (string) $t['nmi_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed.', $name, $r['imported'], $r['updated'], $r['marked_sold'], $r['failed']) . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'nmi', 'nmi_dealer_id' => $t['nmi_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read of MyWheels’ car list in the last ' . SD_NMI_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, listed, pages_read FROM nmi_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['listed'] === 0 && (int) $last['pages_read'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read NMI’s sites. Listings were left as they were.");
    }
    return $lines;
}
