<?php
/**
 * SalesDesk — CFAO Mobility stock  (0047, brand importer "cfao")
 *
 * CFAO Mobility (www.cfaomobility.co.za) lists about 6 100 vehicles at about 213 brand branches. Its listing pages get
 * their cars from CFAO's API, which robots.txt closes to automated visitors (Disallow: /api/), so SalesDesk reads only
 * what's open to them (decided with Sfiso, 5 Dec 2026; docs/decisions/brand-importers.md, "CFAO Mobility"):
 *
 *   1. The vehicle sitemaps (/sitemap/vehicles/N.xml): every car page, with when CFAO last changed it. 5 requests.
 *   2. Each car's own page, whose embedded data has the car (VIN, stock number, new/used/demo, price, specs, photos)
 *      and its brand branch (name, address, map position). Only pages that are new or changed since they were last
 *      read (and each again after SD_CFAO_RECHECK_DAYS), one at a time with a pause, within the run's time. The first
 *      complete read is ~6 100 pages (about 5 hours), so it is spread over the first nights; then ~25 minutes a night.
 *
 * Only cars and bakkies (vehicle types Car and LCV) are imported; the motorbike and truck sitemaps aren't read.
 * One SalesDesk dealership per CFAO brand branch (cfao_dealer_branches), each with its own business account, two
 * commissions (new cars; used and demo cars) and OFFLINE until Sfiso has spoken to CFAO, whose robots.txt reserves its
 * rights against wholesale copying.
 *
 * Never stored: registration and engine numbers, the dealerships' phone numbers and email, CFAO's AI "market
 * analysis", and CFAO's AI-edited ("showroom") photos: the original photos are used.
 *
 * CFAO's sitemaps leave some cars out (2 Jan 2027: 5 760 listed, about 5 940 on the site), so a car missing from two complete
 * sitemap reads in a row has its own page checked: it's gone only when that page is. Also gone: its page is gone and the
 * sitemaps no longer list it. Guard: sdCfaoReady() (0047).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_CFAO_SITE         = 'https://www.cfaomobility.co.za';
const SD_CFAO_USER_AGENT   = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_CFAO_PAUSE_US     = 1_000_000;   // between requests
const SD_CFAO_RECHECK_DAYS = 14;          // re-read a car page after this long even if the sitemap shows no change
const SD_CFAO_MAX_ATTEMPTS = 5;           // car pages that keep failing are left alone after this
const SD_CFAO_GONE_AFTER   = 2;           // complete sitemap reads in a row without a car before it counts as gone
const SD_CFAO_PAGE_GONE_AFTER = 7;        // ... and when its page opens but shows no car, this many reads in a row
const SD_CFAO_CATCH_UP_DAYS = 45;         // cars gone on the sitemaps alone (before 2 Jan 2027) checked once, this far back
const SD_CFAO_FRESH_HOURS  = 72;          // a dealership import only marks cars sold if the copy is this fresh
const SD_CFAO_REF_PREFIX   = 'cfao:';     // vehicle_imports.source_ref = 'cfao:<branch id>'
const SD_CFAO_TYPES        = ['Car', 'LCV'];   // cars and bakkies (Sfiso, 5 Dec 2026)

/** The 0047 tables and the two commission columns exist. */
function sdCfaoReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('cfao_stock', 'cfao_crawls', 'cfao_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * GET a page on CFAO's site (only www.cfaomobility.co.za over https, never /api/; redirects aren't followed).
 * @return array{code:int, body:?string, error:string}
 */
function sdCfaoFetch(string $url): array
{
    if (!str_starts_with($url, SD_CFAO_SITE . '/') || str_starts_with($url, SD_CFAO_SITE . '/api/')) {
        return ['code' => 0, 'body' => null, 'error' => 'Not a CFAO page SalesDesk reads.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => SD_CFAO_USER_AGENT,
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

/** The vehicle sitemaps listed in CFAO's sitemap index. @return list<string> */
function sdCfaoParseSitemapIndex(string $xml): array
{
    preg_match_all('~<loc>\s*(https://www\.cfaomobility\.co\.za/sitemap/vehicles/\d+\.xml)\s*</loc>~', $xml, $m);
    return array_values(array_unique($m[1]));
}

/**
 * Car pages in one vehicle sitemap (cars and bakkies only: /used-cars/; bikes and trucks have their own paths).
 * @return array<string, array{url:string, lastmod:?string}> stock key => page
 */
function sdCfaoParseSitemap(string $xml): array
{
    $out = [];
    preg_match_all('~<url>(.*?)</url>~s', $xml, $urls);
    foreach ($urls[1] as $u) {
        if (!preg_match('~<loc>\s*(https://www\.cfaomobility\.co\.za/used-cars/[^<\s]+)\s*</loc>~', $u, $loc)) {
            continue;
        }
        $key = sdCfaoStockKey($loc[1]);
        if ($key === null) {
            continue;
        }
        $lastmod = null;
        if (preg_match('~<lastmod>\s*(\d{4}-\d\d-\d\d)(?:T(\d\d:\d\d:\d\d))?~', $u, $lm)) {
            $lastmod = $lm[1] . ' ' . ($lm[2] ?? '00:00:00');
        }
        $out[$key] = ['url' => html_entity_decode($loc[1], ENT_QUOTES | ENT_XML1, 'UTF-8'), 'lastmod' => $lastmod];
    }
    return $out;
}

/** "…/polo-hatch-1-0tsi-70kw/2025-0354o-1447328" → "0354o-1447328" (the stock number, without the year). */
function sdCfaoStockKey(string $url): ?string
{
    $last = strtolower(rawurldecode((string) basename((string) parse_url($url, PHP_URL_PATH))));
    $key  = (string) preg_replace('/^\d{4}-/', '', $last);
    return preg_match('/^[a-z0-9][a-z0-9._-]{0,79}$/', $key) ? $key : null;
}

/** CFAO's yes/no fields come as true/false or as the text "True"/"False": only a real yes counts. */
function sdCfaoYes(mixed $x): bool
{
    return $x === true || $x === 1 || (is_string($x) && in_array(strtolower(trim($x)), ['true', '1', 'yes'], true));
}

/**
 * A photo address SalesDesk may show: https, a real host, an image path. CFAO's original photos are on CFAO's own
 * CloudFront or on the brand's stock server (Toyota's are on fileone.e-toyota.co.za).
 */
function sdCfaoPhotoUrl(mixed $u): ?string
{
    if (!is_string($u) || strlen($u) > 1000 || !preg_match('~^https://[a-z0-9.-]+\.[a-z]{2,}/\S+$~i', $u)) {
        return null;
    }
    return $u;
}

/** The JSON object that starts at $start in $s (string-aware brace matching), decoded, or null. */
function sdCfaoJsonObjectAt(string $s, int $start): ?array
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
        } elseif ($c === '}') {
            $depth--;
            if ($depth === 0) {
                $obj = json_decode(substr($s, $start, $i - $start + 1), true);
                return is_array($obj) ? $obj : null;
            }
        }
    }
    return null;
}

/** "North-West" → "North West", etc. Null when it isn't a province. */
function sdCfaoProvince(?string $p): ?string
{
    require_once __DIR__ . '/admin_scope.php';
    $p = trim(str_replace('-', ' ', (string) $p));
    foreach (SD_PROVINCES as $known) {
        if (strcasecmp(str_replace('-', ' ', $known), $p) === 0) {
            return $known;
        }
    }
    return null;
}

/**
 * Read a car page: the car record in the page's embedded data, and the description from its schema.org Car.
 * @return array{ok:bool, error:string, row:?array} row = the cfao_stock fields read from the page
 */
function sdCfaoParseCarPage(string $html): array
{
    // Possessive quantifiers: a car page is ~600 KB, and a backtracking pattern runs out of PCRE's backtrack limit.
    preg_match_all('/self\.__next_f\.push\(\[1,"((?:[^"\\\\]++|\\\\.)*+)"\]\)/s', $html, $chunks);
    $data = '';
    foreach ($chunks[1] as $c) {
        $d = json_decode('"' . $c . '"');
        if (is_string($d)) {
            $data .= $d;
        }
    }
    if (!preg_match('/\{"id":\d+,"stockNumber":"/', $data, $m, PREG_OFFSET_CAPTURE)) {
        return ['ok' => false, 'error' => 'No car record on the page (the page layout may have changed).', 'row' => null];
    }
    $v = sdCfaoJsonObjectAt($data, (int) $m[0][1]);
    $b = is_array($v['branch'] ?? null) ? $v['branch'] : null;
    if ($v === null || $b === null || (int) ($b['id'] ?? 0) <= 0) {
        return ['ok' => false, 'error' => 'The car record had no branch (the page layout may have changed).', 'row' => null];
    }

    $description = null;
    if (preg_match_all('~<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>~s', $html, $ld)) {
        foreach ($ld[1] as $j) {
            $o = json_decode($j, true);
            $types = (array) ($o['@type'] ?? []);
            if (is_array($o) && in_array('Car', $types, true) && is_string($o['description'] ?? null)) {
                $description = trim($o['description']);
            }
        }
    }
    $str = static fn($x, int $max = 255): ?string => is_scalar($x) && trim((string) $x) !== '' ? mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $x) ?? ''), 0, $max) : null;
    $num = static fn($x) => is_numeric($x) && (float) $x > 0 ? $x : null;

    $images = [];
    $imgs = is_array($v['images'] ?? null) ? $v['images'] : [];
    usort($imgs, static fn($a, $b2) => [(int) empty($a['isPrimary']), (int) ($a['displayOrder'] ?? 999)] <=> [(int) empty($b2['isPrimary']), (int) ($b2['displayOrder'] ?? 999)]);
    foreach ($imgs as $img) {
        $u = is_array($img) ? sdCfaoPhotoUrl($img['url'] ?? null) : null;   // the original, not processedUrl (AI-edited)
        if ($u !== null && !in_array($u, $images, true)) {
            $images[] = $u;
        }
    }
    $features = [];
    foreach ((array) ($v['features'] ?? []) as $f) {
        $name = is_array($f) ? $str($f['name'] ?? null, 120) : null;
        if ($name !== null && empty($f['hidden']) && strtolower((string) ($f['value'] ?? '')) !== 'no') {
            $features[] = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
        }
    }
    $model   = $str($v['modelRange'] ?? null, 100) ?? $str($v['model'] ?? null, 100);
    $variant = $str($v['derivative'] ?? null, 150);
    if ($variant !== null && $model !== null && stripos($variant, $model . ' ') === 0) {
        $variant = trim(mb_substr($variant, mb_strlen($model))) ?: null;     // "Polo hatch 1.0TSI 70kW" → "hatch 1.0TSI 70kW"
    }
    $cond = match (strtoupper((string) ($v['newUsed'] ?? ''))) {
        'NEW' => 'new', 'DEMO' => 'demo', 'USED' => 'used', default => null,
    };
    $litres = is_numeric($v['engineSize'] ?? null) ? (float) $v['engineSize'] : 0.0;
    $vin = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($v['vin'] ?? '')));
    $lat = $num(abs((float) ($b['latitude'] ?? 0))) !== null ? round((float) $b['latitude'], 6) : null;
    $lng = $num(abs((float) ($b['longitude'] ?? 0))) !== null ? round((float) $b['longitude'], 6) : null;
    $year = (int) ($v['modelYear'] ?? 0);
    $price = sdCfaoYes($v['pricePoa'] ?? null) ? null : ($num($v['sellingPrice'] ?? null) ?? $num($v['price'] ?? null));

    return ['ok' => true, 'error' => '', 'row' => [
        'vehicle_id'      => (int) ($v['id'] ?? 0) ?: null,
        'vehicle_type'    => $str($v['vehicleType'] ?? null, 30),
        'branch_id'       => (int) $b['id'],
        'branch_name'     => $str($b['name'] ?? null, 150),
        'branch_slug'     => $str($b['slug'] ?? null, 150),
        'branch_address'  => $str($b['address'] ?? null, 255),
        'branch_city'     => $str($b['city'] ?? null, 80),
        'province'        => sdCfaoProvince($b['province'] ?? null),
        'branch_lat'      => $lat !== null && abs($lat) <= 90 ? $lat : null,
        'branch_lng'      => $lng !== null && abs($lng) <= 180 ? $lng : null,
        'condition_type'  => $cond,
        'make'            => $str($v['make'] ?? null, 80),
        'model'           => $model,
        'variant'         => $variant,
        'year'            => $year >= 1950 && $year <= 2100 ? $year : null,
        'price'           => $price !== null ? round((float) $price, 2) : null,
        'mileage'         => is_numeric($v['mileage'] ?? null) && $v['mileage'] >= 0 ? (int) $v['mileage'] : null,
        'colour'          => $str($v['colourStandard'] ?? null, 60) ?? $str($v['colour'] ?? null, 60),
        'fuel_type'       => $str($v['fuelType'] ?? null, 40),
        'transmission'    => $str($v['transmissionType'] ?? null, 40) ?? $str($v['transmission'] ?? null, 40),
        'drive'           => $str($v['driveType'] ?? null, 20),
        'body_type'       => $str($v['bodyType'] ?? null, 60),
        'engine_cc'       => $litres > 0.3 && $litres < 15 ? (int) round($litres * 1000) : null,
        'doors'           => ($d = (int) ($v['doors'] ?? 0)) > 0 && $d < 10 ? $d : null,
        'seats'           => ($s = (int) ($v['seats'] ?? 0)) > 0 && $s < 60 ? $s : null,
        'vin'             => strlen($vin) === 17 ? $vin : null,
        'stock_number'    => $str($v['stockNumber'] ?? null, 60),
        'mm_code'         => $str($v['mmCode'] ?? null, 20),
        'service_history' => sdCfaoYes($v['fullServiceHistory'] ?? null) ? 1 : null,
        'description'     => $description !== null && $description !== '' ? mb_substr($description, 0, 8000) : null,
        'features'        => json_encode(array_values(array_unique($features)), JSON_UNESCAPED_UNICODE),
        'image_urls'      => json_encode($images, JSON_UNESCAPED_SLASHES),
    ]];
}

/**
 * The nightly read: the vehicle sitemaps, then the car pages that are new or changed, until $deadline. Safe to stop at
 * any point; the next run carries on. $fetch is injectable for tests (fn(string $url): array like sdCfaoFetch).
 * @return list<string> log lines
 */
function sdCfaoCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdCfaoFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO cfao_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM cfao_crawls WHERE id = {$crawlId}")->fetchColumn();

    // ── 1. Sitemaps ──
    $listed   = [];
    $complete = false;
    $index    = $fetch(SD_CFAO_SITE . '/sitemap.xml');
    $maps     = $index['body'] !== null ? sdCfaoParseSitemapIndex($index['body']) : [];
    if (!$maps) {
        $lines[] = 'Couldn’t read CFAO’s sitemap index (' . ($index['error'] ?: 'no vehicle sitemaps in it') . '). Car pages already queued are still read.';
    } else {
        $complete = true;
        foreach ($maps as $mapUrl) {
            usleep(SD_CFAO_PAUSE_US);
            $res = $fetch($mapUrl);
            if ($res['body'] === null) {
                usleep(5 * SD_CFAO_PAUSE_US);
                $res = $fetch($mapUrl);
            }
            if ($res['body'] === null) {
                $complete = false;
                $lines[] = "Couldn’t read {$mapUrl} ({$res['error']}). The car list is incomplete this run.";
                continue;
            }
            $listed += sdCfaoParseSitemap($res['body']);
        }
    }
    $up = $pdo->prepare("
        INSERT INTO cfao_stock (stock_key, url, source_lastmod, first_seen_at, last_seen_at, missed_reads, gone_at)
        VALUES (?, ?, ?, NOW(), NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE url = VALUES(url), source_lastmod = VALUES(source_lastmod), last_seen_at = NOW(),
                                missed_reads = 0, gone_at = NULL
    ");
    foreach ($listed as $key => $p) {
        $up->execute([$key, mb_substr($p['url'], 0, 500), $p['lastmod']]);
    }
    $nc = $pdo->prepare("SELECT COUNT(*) FROM cfao_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();
    $lines[] = count($listed) . " car and bakkie pages in CFAO’s sitemaps ({$newCars} new).";

    $cols = ['vehicle_id', 'vehicle_type', 'branch_id', 'branch_name', 'branch_slug', 'branch_address', 'branch_city',
             'province', 'branch_lat', 'branch_lng', 'condition_type', 'make', 'model', 'variant', 'year', 'price', 'mileage',
             'colour', 'fuel_type', 'transmission', 'drive', 'body_type', 'engine_cc', 'doors', 'seats', 'vin',
             'stock_number', 'mm_code', 'service_history', 'description', 'features', 'image_urls'];
    $save = $pdo->prepare("
        UPDATE cfao_stock SET " . implode(', ', array_map(static fn($c) => "`{$c}` = ?", $cols)) . ",
               detail_fetched_at = NOW(), detail_lastmod = source_lastmod, detail_attempts = 0, detail_error = NULL
        WHERE stock_key = ?
    ");

    // ── 2. Cars that left: missing from SD_CFAO_GONE_AFTER reads, and their own page is gone too ──
    $gone   = $unlisted = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM cfao_stock WHERE gone_at IS NULL")->fetchColumn();
    if ($complete && count($listed) > 0 && count($listed) >= 0.5 * $active) {
        $pdo->prepare("UPDATE cfao_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ?")
            ->execute([$started]);
        $m = $pdo->prepare("SELECT stock_key, url, missed_reads FROM cfao_stock WHERE gone_at IS NULL AND missed_reads >= ? ORDER BY missed_reads DESC, last_seen_at");
        $m->execute([SD_CFAO_GONE_AFTER]);
        $missing = $m->fetchAll();
        $leave   = $pdo->prepare("UPDATE cfao_stock SET gone_at = NOW(), detail_error = ? WHERE stock_key = ?");
        $until   = microtime(true) + 0.5 * max(0.0, $deadline - microtime(true));     // leave half the time for new and changed cars
        $checked = 0;
        foreach ($missing as $row) {
            if (microtime(true) >= $until) {
                $lines[] = (count($missing) - $checked) . ' car(s) missing from the sitemaps still to check (carried over).';
                break;
            }
            usleep(SD_CFAO_PAUSE_US);
            $checked++;
            $res = $fetch((string) $row['url']);
            if (in_array($res['code'], [404, 410], true) || ($res['code'] >= 300 && $res['code'] < 400)) {
                $leave->execute(["Not in the sitemaps, and its page answered HTTP {$res['code']}", $row['stock_key']]);
                $gone++;
                continue;
            }
            if ($res['body'] === null) {
                continue;                                   // the site didn't answer: asked again next run
            }
            $p = sdCfaoParseCarPage($res['body']);
            if ($p['ok']) {
                $save->execute(array_merge(array_map(static fn($c) => $p['row'][$c], $cols), [$row['stock_key']]));
                $unlisted++;                                // still for sale; its page is checked every run until it's listed again or gone
            } elseif ((int) $row['missed_reads'] >= SD_CFAO_PAGE_GONE_AFTER) {
                $leave->execute(['Not in the sitemaps, and its page shows no car', $row['stock_key']]);
                $gone++;
            }
        }
    } elseif ($complete) {
        $complete = false;
        $lines[] = 'The sitemaps listed only ' . count($listed) . " cars against {$active} in the copy, so nothing was marked gone "
                 . '(the site may have changed). Check CFAO’s site if this repeats.';
    }

    // ── 3. Car pages: new ones first (a car can't be listed until its page is read, and sold cars leave straight away: read
    //    last, they waited behind every re-read and the stock shrank, 2 Jan 2027), then changed ones, then any not read for
    //    SD_CFAO_RECHECK_DAYS ──
    $q = $pdo->prepare("
        SELECT stock_key, url FROM cfao_stock
        WHERE gone_at IS NULL AND detail_attempts < ?
          AND (detail_fetched_at IS NULL
               OR (source_lastmod IS NOT NULL AND (detail_lastmod IS NULL OR source_lastmod > detail_lastmod))
               OR detail_fetched_at < NOW() - INTERVAL " . SD_CFAO_RECHECK_DAYS . " DAY)
        ORDER BY detail_fetched_at IS NOT NULL,
                 source_lastmod IS NULL OR (detail_lastmod IS NOT NULL AND source_lastmod <= detail_lastmod),
                 detail_fetched_at, first_seen_at
        LIMIT 8000
    ");
    $q->execute([SD_CFAO_MAX_ATTEMPTS]);
    $queue = $q->fetchAll();
    $fail    = $pdo->prepare("UPDATE cfao_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE stock_key = ?");
    $goneOne = $pdo->prepare("UPDATE cfao_stock SET gone_at = NOW(), detail_error = ? WHERE stock_key = ? AND last_seen_at < ?");
    $read = $failed = $closed = 0;
    foreach ($queue as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_CFAO_PAUSE_US);
        $res = $fetch((string) $row['url']);
        if ($res['body'] === null) {
            $why = "Car page answered " . ($res['code'] ? "HTTP {$res['code']}" : $res['error']);
            if ((in_array($res['code'], [404, 410], true) || ($res['code'] >= 300 && $res['code'] < 400))) {
                $goneOne->execute([$why, $row['stock_key'], $started]);       // gone, unless this run's sitemaps still list it
                if ($goneOne->rowCount() > 0) {
                    $closed++;
                    continue;
                }
            }
            $fail->execute([mb_substr($why, 0, 255), $row['stock_key']]);
            $failed++;
            continue;
        }
        $p = sdCfaoParseCarPage($res['body']);
        if (!$p['ok']) {
            $fail->execute([$p['error'], $row['stock_key']]);
            $failed++;
            continue;
        }
        $save->execute(array_merge(array_map(static fn($c) => $p['row'][$c], $cols), [$row['stock_key']]));
        $read++;
    }
    $gone += $closed;

    // ── 4. With time left: cars that counted as gone before 2 Jan 2027 on the sitemaps alone (no reason recorded). Their own
    //    pages are checked once, newest first; the ones still for sale come back (sdImportRelist()). Each answer records a
    //    reason, so this runs out by itself. ──
    $returned = 0;
    $old = $pdo->query("
        SELECT stock_key, url FROM cfao_stock
        WHERE gone_at > NOW() - INTERVAL " . SD_CFAO_CATCH_UP_DAYS . " DAY AND detail_error IS NULL AND branch_id IS NOT NULL
        ORDER BY gone_at DESC
    ")->fetchAll();
    $still  = $pdo->prepare("UPDATE cfao_stock SET gone_at = NULL, missed_reads = ? WHERE stock_key = ?");
    $reason = $pdo->prepare("UPDATE cfao_stock SET detail_error = ? WHERE stock_key = ?");
    foreach ($old as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_CFAO_PAUSE_US);
        $res = $fetch((string) $row['url']);
        if ($res['body'] === null) {
            if ($res['code'] >= 300 && $res['code'] < 500 && $res['code'] !== 429) {
                $reason->execute(["Not in the sitemaps, and its page answered HTTP {$res['code']}", $row['stock_key']]);
            }
            continue;
        }
        $p = sdCfaoParseCarPage($res['body']);
        if (!$p['ok']) {
            $reason->execute(['Not in the sitemaps, and its page shows no car', $row['stock_key']]);
            continue;
        }
        $save->execute(array_merge(array_map(static fn($c) => $p['row'][$c], $cols), [$row['stock_key']]));
        $still->execute([SD_CFAO_GONE_AFTER, $row['stock_key']]);
        $returned++;
    }
    $left = (int) $pdo->query("
        SELECT COUNT(*) FROM cfao_stock WHERE gone_at IS NULL AND detail_attempts < " . SD_CFAO_MAX_ATTEMPTS . "
          AND (detail_fetched_at IS NULL OR (source_lastmod IS NOT NULL AND (detail_lastmod IS NULL OR source_lastmod > detail_lastmod)))
    ")->fetchColumn();
    $lines[] = "Read {$read} car page(s)" . ($closed ? ", {$closed} no longer on the site" : '')
             . ($failed ? ", {$failed} failed (retried next run)" : '') . ($left > 0 ? ", {$left} still to read (carried over)." : '.');
    if ($unlisted > 0) {
        $lines[] = "{$unlisted} car(s) missing from the sitemaps are still for sale on CFAO’s site, so they stay listed.";
    }
    if ($returned > 0) {
        $lines[] = "{$returned} car(s) counted as gone before are still for sale on CFAO’s site, so they come back.";
    }
    $lines[] = $complete ? "{$gone} car(s) gone from the site." : 'Nothing marked gone from the sitemaps, because they weren’t read in full.';

    $pdo->prepare("
        UPDATE cfao_crawls SET finished_at = NOW(), complete = ?, listed = ?, new_cars = ?, gone_cars = ?, pages_read = ?,
               pages_failed = ?, pages_left = ?, note = ?
        WHERE id = ?
    ")->execute([$complete ? 1 : 0, count($listed), $newCars, $gone, $read, $failed, $left, mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM cfao_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/** SQL condition for rows that can be imported: read, a car or bakkie, still on the site. */
function sdCfaoImportableSql(string $alias = ''): string
{
    $a = $alias !== '' ? $alias . '.' : '';
    return "{$a}gone_at IS NULL AND {$a}branch_id IS NOT NULL AND {$a}vehicle_type IN ('" . implode("','", SD_CFAO_TYPES) . "')";
}

/**
 * CFAO's brand branches in the copy (every branch with at least one car or bakkie read so far), by name, with the
 * address most of its cars show.
 * @return list<array{branch_id:int, name:string, slug:?string, cars:int, new:int, used:int, demo:int, address:?string, city:?string, province:?string, lat:?float, lng:?float}>
 */
function sdCfaoBranches(): array
{
    if (!sdCfaoReady()) {
        return [];
    }
    $pdo  = Database::getInstance();
    $rows = $pdo->query("
        SELECT branch_id, MAX(branch_name) AS name, MAX(branch_slug) AS slug, COUNT(*) AS cars,
               SUM(condition_type = 'new') AS n_new, SUM(condition_type = 'used') AS n_used, SUM(condition_type = 'demo') AS n_demo,
               MAX(province) AS province, MAX(branch_city) AS city, MAX(branch_lat) AS lat, MAX(branch_lng) AS lng
        FROM cfao_stock WHERE " . sdCfaoImportableSql() . "
        GROUP BY branch_id ORDER BY MAX(branch_name)
    ")->fetchAll();
    $addr = [];
    foreach ($pdo->query("
        SELECT branch_id, branch_address, COUNT(*) AS n FROM cfao_stock
        WHERE " . sdCfaoImportableSql() . " AND branch_address IS NOT NULL
        GROUP BY branch_id, branch_address ORDER BY n DESC
    ") as $a) {
        $addr[(int) $a['branch_id']] ??= (string) $a['branch_address'];
    }
    return array_map(static fn($r) => [
        'branch_id' => (int) $r['branch_id'],
        'name'      => (string) ($r['name'] ?: 'Branch ' . $r['branch_id']),
        'slug'      => $r['slug'] !== null ? (string) $r['slug'] : null,
        'cars'      => (int) $r['cars'],
        'new'       => (int) $r['n_new'],
        'used'      => (int) $r['n_used'],
        'demo'      => (int) $r['n_demo'],
        'address'   => $addr[(int) $r['branch_id']] ?? null,
        'city'      => $r['city'] !== null ? (string) $r['city'] : null,
        'province'  => $r['province'] !== null ? (string) $r['province'] : null,
        'lat'       => $r['lat'] !== null ? (float) $r['lat'] : null,
        'lng'       => $r['lng'] !== null ? (float) $r['lng'] : null,
    ], $rows);
}

/** Names for CFAO branch ids, from the copy (cars that have left included). @return array<int,string> */
function sdCfaoBranchNames(array $branchIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $branchIds), static fn($i) => $i > 0)));
    if (!$ids || !sdCfaoReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT branch_id, MAX(branch_name) FROM cfao_stock WHERE branch_id IN ({$ph}) GROUP BY branch_id");
    $s->execute($ids);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$id, $name]) {
        $out[(int) $id] = (string) ($name ?: 'Branch ' . $id);
    }
    foreach ($ids as $id) {
        $out[$id] ??= 'Branch ' . $id;
    }
    return $out;
}

/**
 * How far the copy has got.
 * @return array{ready:bool, last_run:?array, last_complete:?string, fresh:bool, listed:int, read:int, waiting:int, cars:int, new:int, used:int, demo:int}
 */
function sdCfaoStatus(): array
{
    $out = ['ready' => sdCfaoReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'listed' => 0, 'read' => 0, 'waiting' => 0, 'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM cfao_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM cfao_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_CFAO_FRESH_HOURS * 3600;
    $c = $pdo->query("
        SELECT COUNT(*) AS listed, SUM(detail_fetched_at IS NOT NULL) AS rd, SUM(detail_fetched_at IS NULL) AS waiting
        FROM cfao_stock WHERE gone_at IS NULL
    ")->fetch();
    $d = $pdo->query("
        SELECT COUNT(*) AS cars, SUM(condition_type = 'new') AS n, SUM(condition_type = 'used') AS u, SUM(condition_type = 'demo') AS dm
        FROM cfao_stock WHERE " . sdCfaoImportableSql() . "
    ")->fetch();
    $out['listed']  = (int) ($c['listed'] ?? 0);
    $out['read']    = (int) ($c['rd'] ?? 0);
    $out['waiting'] = (int) ($c['waiting'] ?? 0);
    $out['cars']    = (int) ($d['cars'] ?? 0);
    $out['new']     = (int) ($d['n'] ?? 0);
    $out['used']    = (int) ($d['u'] ?? 0);
    $out['demo']    = (int) ($d['dm'] ?? 0);
    return $out;
}

/** The CFAO branch a SalesDesk dealership lists, or null. */
function sdCfaoDealerBranch(int $dealerId): ?int
{
    if (!sdCfaoReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT branch_id FROM cfao_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/**
 * Another SalesDesk dealership already listing this CFAO branch, with CFAO import still switched on for it (offline
 * ones included). One each way, so the same cars are never listed twice. @return array{id:int, company_name:string}|null
 */
function sdCfaoBranchClaimedBy(int $branchId, int $exceptDealerId): ?array
{
    if (!sdCfaoReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM cfao_dealer_branches cb
        JOIN dealers d ON d.id = cb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'cfao'
        WHERE cb.branch_id = ? AND cb.dealer_id <> ?
        LIMIT 1
    ");
    $s->execute([$branchId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/** Record which CFAO branch a SalesDesk dealership lists (replacing its previous one). Audited when it changes. */
function sdCfaoLinkBranch(int $dealerId, int $branchId, ?int $actorId): void
{
    if (!sdCfaoReady() || $branchId <= 0) {
        return;
    }
    $before = sdCfaoDealerBranch($dealerId);
    if ($before === $branchId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM cfao_dealer_branches WHERE dealer_id = ? OR branch_id = ?")->execute([$dealerId, $branchId]);
    $pdo->prepare("INSERT INTO cfao_dealer_branches (branch_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$branchId, $dealerId, $actorId]);
    writeAuditLog('dealer.cfao_branch', 'dealer', $dealerId, ['branch_id' => $before],
        ['branch_id' => $branchId, 'name' => sdCfaoBranchNames([$branchId])[$branchId] ?? null], $actorId);
}

/**
 * Commission for a dealership's new CFAO cars: 'used' (used and demo) and 'new' (brand-new).
 * @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}}
 */
function sdCfaoDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdCfaoReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'cfao'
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

/** Remember a dealership's two CFAO commissions (for its new cars from the nightly job). */
function sdCfaoSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdCfaoReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'cfao'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/** Check a commission pair. @return string '' if fine, else the message to show. */
function sdCfaoCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. CFAO’s site doesn’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/**
 * Dealerships the nightly job refreshes: CFAO switched on (offline ones too), with their branch and commissions.
 * @return list<array{dealer_id:int, company_name:string, branch_id:?int, commission:array}>
 */
function sdCfaoRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdCfaoReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'cfao'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id'    => (int) $d['id'],
        'company_name' => (string) $d['company_name'],
        'branch_id'    => sdCfaoDealerBranch((int) $d['id']),
        'commission'   => sdCfaoDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read the sitemaps and changed car pages, then refresh each dealership. Throws when nothing worked. */
function sdCfaoNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdCfaoReady()) {
        return ['CFAO stock isn’t installed yet: run 0047 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/CfaoImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdCfaoCrawl($deadline - min(900, $budget * 0.3));   // leave the dealership refreshes time

    $status  = sdCfaoStatus();
    $targets = sdCfaoRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has CFAO import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['branch_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs one CFAO import first (to pick its CFAO branch and both commissions).";
            continue;
        }
        try {
            $r = (new CfaoImporter())->sync($t['dealer_id'], (string) $t['branch_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed.', $name,
                $r['imported'], $r['updated'], $r['marked_sold'], $r['failed']) . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'cfao', 'branch_id' => $t['branch_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read of CFAO’s sitemaps in the last ' . SD_CFAO_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, listed, pages_read FROM cfao_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['listed'] === 0 && (int) $last['pages_read'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read CFAO’s site. Listings were left as they were.");
    }
    return $lines;
}
