<?php
/**
 * SalesDesk — Hatfield Motor Group stock  (0046, brand importer "hatfield")
 *
 * Hatfield Motor Group (~67 franchise dealerships in Gauteng, KZN and the Western Cape) shares one website,
 * www.hatfieldgroup.co.za, built by iX. Its stock pages load the group's cars from iX's stock service
 * (engineapi.e5.ix.co.za), which answers with every car's dealership, VIN, specs and photos in one go. Decided with
 * Sfiso, 4 Dec 2026 (docs/decisions/brand-importers.md, "Hatfield Motor Group"):
 *
 *   1. One nightly job (cron/hatfield-nightly.php, "hatfield_nightly" in Admin → Scheduled jobs) keeps a single copy
 *      of the group's new, used and demo stock in hatfield_stock: about 25 requests of 200 cars, one at a time with a
 *      pause between them, asking for what Hatfield's own stock page shows (the same dealerships, makes and "with
 *      photos only"). Ask Hatfield for an official feed once they're a customer.
 *   2. One SalesDesk dealership per Hatfield dealership, each with its own business account
 *      (includes/hatfield_dealerships.php, Admin → Dealerships → Hatfield dealerships). The link is
 *      hatfield_dealer_branches (one Hatfield dealership ↔ one SalesDesk dealership).
 *   3. A dealership imports from that copy instantly (HatfieldImporter), and the same nightly job refreshes every
 *      dealership with Hatfield switched on: new cars added, prices updated, cars gone from the site marked sold.
 *      Commission is set per dealership: one amount for new cars, one for used and demo (dealer_importers,
 *      new_commission_* and default_commission_*), set once on each car's first import.
 *
 * Never stored: Hatfield's cost price, trade-in ("stand-in") value, registration number and engine number, which the
 * service also returns.
 *
 * A car is only marked gone after two complete reads in a row without it (a car can slip between pages when the stock
 * changes during a read), so a sold car leaves SalesDesk a day or two after it leaves Hatfield's site.
 *
 * Guard: sdHatfieldReady() (0046). Before it, the import page explains what to run and the job does nothing.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_HATFIELD_API         = 'https://engineapi.e5.ix.co.za/api/v1.0/vehiclestocksearch/filter';
const SD_HATFIELD_SITE        = 'https://www.hatfieldgroup.co.za';
const SD_HATFIELD_PHOTO_HOST  = 'https://image.blob.ix.co.za/';
const SD_HATFIELD_USER_AGENT  = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_HATFIELD_IX_CLIENT   = 11202;        // Hatfield Motor Group's account on iX
const SD_HATFIELD_PAGE_SIZE   = 200;          // cars per request (a 200-car answer is about 1.5 MB)
const SD_HATFIELD_MAX_PAGES   = 60;           // 4 570 cars on 4 Dec 2026 = 23 pages
const SD_HATFIELD_PAUSE_US    = 1_000_000;    // between requests
const SD_HATFIELD_GONE_AFTER  = 2;            // complete reads in a row without a car before it counts as gone
const SD_HATFIELD_FRESH_HOURS = 72;           // a dealership import only marks cars sold if the copy is this fresh
const SD_HATFIELD_REF_PREFIX  = 'hatfield:';  // vehicle_imports.source_ref = 'hatfield:<iX dealership id>'
/** iX department ids → SalesDesk condition. (Department 4 on their site is used + demo together.) */
const SD_HATFIELD_DEPARTMENTS = [1 => 'new', 2 => 'used', 3 => 'demo'];
/** What Hatfield's own stock page asks for (read 4 Dec 2026): these dealership ids and makes are left out there. */
const SD_HATFIELD_EXCLUDE_DEALERS = '9575,11202,94,11224';
const SD_HATFIELD_EXCLUDE_MAKES = [
    83, 98, 106, 118, 119, 120, 121, 122, 125, 127, 129, 130, 131, 135, 139, 141, 142, 178, 179, 180, 182, 183, 184,
    185, 186, 189, 190, 191, 193, 194, 196, 199, 200, 204, 205, 206, 207, 208, 209, 210, 212, 213, 214, 215, 216, 218,
    219, 220, 221, 222, 224, 225, 226, 227, 228, 229, 230, 231, 232, 233, 234, 236, 237, 238, 240, 241, 242, 243, 244,
    245, 246, 247, 248, 249, 250, 251, 252, 253, 274, 275, 276, 278, 279, 307, 318, 332, 421, 434, 485, 508, 514, 533,
    541, 543, 548, 563, 565, 567, 569, 576, 583, 584, 587, 591, 592,
];

/** The 0046 tables and the new-car commission columns exist. */
function sdHatfieldReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('hatfield_stock', 'hatfield_crawls', 'hatfield_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The form body for one page of the stock, as Hatfield's stock page asks for it. */
function sdHatfieldRequestBody(int $page): string
{
    $parts = [
        'keywords' => '', 'clientID' => (string) SD_HATFIELD_IX_CLIENT,
    ];
    $body = http_build_query($parts);
    foreach (array_keys(SD_HATFIELD_DEPARTMENTS) as $d) {
        $body .= '&' . rawurlencode('departmentIDs[]') . '=' . $d;
    }
    foreach (SD_HATFIELD_EXCLUDE_MAKES as $m) {
        $body .= '&' . rawurlencode('makeExcept[]') . '=' . $m;
    }
    return $body . '&' . http_build_query([
        'page' => $page, 'pageSize' => SD_HATFIELD_PAGE_SIZE, 'orderField' => 'LoadDate', 'orderByDescending' => 'false',
        'showProgram' => 'Yes', 'daysInStock' => '', 'excludeDealers' => SD_HATFIELD_EXCLUDE_DEALERS,
        'OnlyShowWithImages' => 'true', 'LimitToFeed' => '0', 'ExcludeFeed' => '0', 'IgnoreReflection' => 'False',
    ]);
}

/**
 * One page of the stock (page counts from 0). Only ever posts to the iX stock service address above.
 * @return array{code:int, data:?array, error:string}
 */
function sdHatfieldFetch(int $page): array
{
    $ch = curl_init(SD_HATFIELD_API);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => sdHatfieldRequestBody($page),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => SD_HATFIELD_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXFILESIZE    => 20 * 1024 * 1024,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/javascript, */*; q=0.01',
            'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
            'Referer: ' . SD_HATFIELD_SITE . '/',
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if (!is_string($body) || $err !== '' || $code < 200 || $code >= 300) {
        return ['code' => $code, 'data' => null, 'error' => $err !== '' ? $err : "HTTP {$code}"];
    }
    $data = json_decode($body, true);
    if (!is_array($data) || !isset($data['vehicles']) || !is_array($data['vehicles'])) {
        return ['code' => $code, 'data' => null, 'error' => 'The answer wasn’t the stock list (the service may have changed).'];
    }
    return ['code' => $code, 'data' => $data, 'error' => ''];
}

/** Trimmed string or null. */
function sdHatfieldStr(mixed $v, int $max = 255): ?string
{
    if (!is_scalar($v)) {
        return null;
    }
    $s = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');
    return $s !== '' ? mb_substr($s, 0, $max) : null;
}

/**
 * One car from the service → a hatfield_stock row, or null if it can't be used (no id, no dealership, unknown
 * department). Only the fields we keep: cost, stand-in value, registration and engine number are left out here.
 */
function sdHatfieldRowFromVehicle(array $v): ?array
{
    $id     = (int) ($v['vehicleStockID'] ?? 0);
    $client = (int) ($v['clientID'] ?? 0);
    $dept   = SD_HATFIELD_DEPARTMENTS[(int) ($v['departmentID'] ?? 0)] ?? null;
    if ($id <= 0 || $client <= 0 || $dept === null) {
        return null;
    }
    $num = static fn($x, float $min = 0) => is_numeric($x) && (float) $x > $min ? $x : null;
    $images = [];
    foreach (explode('|', (string) ($v['images'] ?? '')) as $u) {
        $u = trim($u);
        if ($u !== '' && str_starts_with($u, SD_HATFIELD_PHOTO_HOST) && !in_array($u, $images, true)) {
            $images[] = $u;
        }
    }
    $vin = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($v['vin'] ?? '')));
    $lat = $num($v['clientLatitude'] ?? null, -91);
    $lng = $num($v['clientLongitude'] ?? null, -181);
    $changed = (string) ($v['lastChangeDate'] ?? '');
    $year = (int) ($v['year'] ?? 0);
    $mileage = $v['mileage'] ?? null;
    return [
        'stock_id'          => $id,
        'client_id'         => $client,
        'client_name'       => sdHatfieldStr($v['clientName'] ?? null, 150),
        'province'          => sdHatfieldStr($v['provinceName'] ?? null, 60),
        'client_lat'        => $lat !== null && abs((float) $lat) <= 90 && (float) $lat !== 0.0 ? round((float) $lat, 6) : null,
        'client_lng'        => $lng !== null && abs((float) $lng) <= 180 && (float) $lng !== 0.0 ? round((float) $lng, 6) : null,
        'department'        => $dept,
        'make'              => sdHatfieldStr($v['makeName'] ?? null, 80),
        'model'             => sdHatfieldStr($v['modelName'] ?? null, 100),
        'variant'           => sdHatfieldStr($v['variantName'] ?? null, 150),
        'year'              => $year >= 1950 && $year <= 2100 ? $year : null,
        'price'             => empty($v['isPOA']) && $num($v['price'] ?? null) !== null ? round((float) $v['price'], 2) : null,
        'mileage'           => is_numeric($mileage) && $mileage >= 0 ? (int) $mileage : null,
        'colour'            => sdHatfieldStr($v['colour'] ?? null, 60),
        'fuel_type'         => sdHatfieldStr($v['specFuelType'] ?? null, 40) ?? sdHatfieldStr($v['rawFuelType'] ?? null, 40),
        'transmission'      => sdHatfieldStr($v['transmissionName'] ?? null, 40),
        'drive'             => sdHatfieldStr($v['specDriveWheels'] ?? null, 20) ?? sdHatfieldStr($v['rawDriveWheels'] ?? null, 20),
        'body_type'         => sdHatfieldStr($v['shapeName'] ?? null, 60),
        'engine_cc'         => ($c = (int) ($v['specCapacity'] ?? 0)) > 0 && $c < 20000 ? $c : null,
        'doors'             => ($d = (int) ($v['specDoors'] ?? 0)) > 0 && $d < 10 ? $d : null,
        'power_kw'          => ($p = (int) round((float) ($v['specPower'] ?? 0))) > 0 && $p < 2000 ? $p : null,
        'vin'               => strlen($vin) === 17 ? $vin : null,
        'stock_code'        => sdHatfieldStr($v['stockCode'] ?? null, 40),
        'service_history'   => !empty($v['hasFullServiceHistory']) ? 1 : null,
        'description'       => is_string($v['comments'] ?? null) && trim($v['comments']) !== '' ? mb_substr(trim($v['comments']), 0, 8000) : null,
        'extras'            => is_string($v['extras'] ?? null) && trim($v['extras']) !== '' ? mb_substr(trim($v['extras']), 0, 8000) : null,
        'image_urls'        => json_encode($images, JSON_UNESCAPED_SLASHES),
        'source_changed_at' => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $changed) ? str_replace('T', ' ', substr($changed, 0, 19)) : null,
    ];
}

/**
 * The nightly read: every page of the stock until $deadline. $fetch is injectable for tests (fn(int $page): array
 * shaped like sdHatfieldFetch). @return list<string> log lines
 */
function sdHatfieldCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdHatfieldFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO hatfield_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM hatfield_crawls WHERE id = {$crawlId}")->fetchColumn();

    $cols = ['stock_id', 'client_id', 'client_name', 'province', 'client_lat', 'client_lng', 'department', 'make', 'model',
             'variant', 'year', 'price', 'mileage', 'colour', 'fuel_type', 'transmission', 'drive', 'body_type', 'engine_cc',
             'doors', 'power_kw', 'vin', 'stock_code', 'service_history', 'description', 'extras', 'image_urls',
             'source_changed_at'];
    $update = implode(', ', array_map(static fn($c) => "`{$c}` = VALUES(`{$c}`)", array_slice($cols, 1)));
    $upsert = $pdo->prepare("
        INSERT INTO hatfield_stock (`" . implode('`, `', $cols) . "`, first_seen_at, last_seen_at, missed_reads, gone_at)
        VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ", NOW(), NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE {$update}, last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
    ");

    $seen     = [];
    $found    = ['new' => 0, 'used' => 0, 'demo' => 0];
    $reported = 0;
    $requests = 0;
    $complete = false;
    for ($page = 0; $page < SD_HATFIELD_MAX_PAGES; $page++) {
        if (microtime(true) >= $deadline) {
            $lines[] = "Out of time after {$page} page(s).";
            break;
        }
        if ($page > 0) {
            usleep(SD_HATFIELD_PAUSE_US);
        }
        $res = $fetch($page);
        $requests++;
        if ($res['data'] === null) {                            // one retry, a little later
            usleep(10 * SD_HATFIELD_PAUSE_US);
            $res = $fetch($page);
            $requests++;
        }
        if ($res['data'] === null) {
            $lines[] = "Couldn’t read page " . ($page + 1) . " of Hatfield’s stock ({$res['error']}). The copy is incomplete this run.";
            break;
        }
        $reported = max($reported, (int) ($res['data']['searchCount'] ?? 0));
        $vehicles = $res['data']['vehicles'];
        $fresh = 0;
        foreach ($vehicles as $v) {
            $row = is_array($v) ? sdHatfieldRowFromVehicle($v) : null;
            if ($row === null || isset($seen[$row['stock_id']])) {
                continue;
            }
            $seen[$row['stock_id']] = true;
            $found[$row['department']]++;
            $fresh++;
            $upsert->execute(array_map(static fn($c) => $row[$c], $cols));
        }
        if (count($vehicles) < SD_HATFIELD_PAGE_SIZE || $fresh === 0) {
            $complete = true;                                   // the last page (short, empty, or a repeat)
            break;
        }
    }
    $total = count($seen);
    $lines[] = sprintf('Read %d cars (%d new, %d used, %d demo) in %d request(s); the service reported %d.',
        $total, $found['new'], $found['used'], $found['demo'], $requests, $reported);

    $nc = $pdo->prepare("SELECT COUNT(*) FROM hatfield_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();

    // Cars not found: counted as missed only after a complete read that found most of the stock; gone at the second.
    $gone   = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM hatfield_stock WHERE gone_at IS NULL")->fetchColumn();
    if ($complete && $total > 0 && $total >= 0.5 * $active && ($reported === 0 || $total >= 0.9 * $reported)) {
        $pdo->prepare("UPDATE hatfield_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ?")
            ->execute([$started]);
        $g = $pdo->prepare("UPDATE hatfield_stock SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?");
        $g->execute([SD_HATFIELD_GONE_AFTER]);
        $gone = $g->rowCount();
        $lines[] = "{$newCars} new car(s) on the site, {$gone} gone from it.";
    } elseif ($complete) {
        $complete = false;
        $lines[] = "Found only {$total} cars (the service reported {$reported}, the copy had {$active}), so nothing was "
                 . 'marked gone this run. Check Hatfield’s stock page if this repeats.';
    } else {
        $lines[] = "{$newCars} new car(s). Nothing marked gone, because the stock wasn’t read in full.";
    }

    $pdo->prepare("
        UPDATE hatfield_crawls SET finished_at = NOW(), complete = ?, reported = ?, new_found = ?, used_found = ?,
               demo_found = ?, new_cars = ?, gone_cars = ?, requests = ?, note = ?
        WHERE id = ?
    ")->execute([$complete ? 1 : 0, $reported, $found['new'], $found['used'], $found['demo'], $newCars, $gone, $requests,
                 mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM hatfield_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/**
 * Hatfield's dealerships in the copy (every dealership with at least one car), by name.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, lat:?float, lng:?float}>
 */
function sdHatfieldBranches(): array
{
    if (!sdHatfieldReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT client_id, MAX(client_name) AS name, COUNT(*) AS cars,
               SUM(department = 'new') AS n_new, SUM(department = 'used') AS n_used, SUM(department = 'demo') AS n_demo,
               MAX(province) AS province, MAX(client_lat) AS lat, MAX(client_lng) AS lng
        FROM hatfield_stock
        WHERE gone_at IS NULL
        GROUP BY client_id
        ORDER BY MAX(client_name)
    ")->fetchAll();
    return array_map(static fn($r) => [
        'client_id' => (int) $r['client_id'],
        'name'      => (string) ($r['name'] ?: 'Dealership ' . $r['client_id']),
        'cars'      => (int) $r['cars'],
        'new'       => (int) $r['n_new'],
        'used'      => (int) $r['n_used'],
        'demo'      => (int) $r['n_demo'],
        'province'  => $r['province'] !== null ? (string) $r['province'] : null,
        'lat'       => $r['lat'] !== null ? (float) $r['lat'] : null,
        'lng'       => $r['lng'] !== null ? (float) $r['lng'] : null,
    ], $rows);
}

/** Names for iX dealership ids, from the copy (cars that have left included). @return array<int,string> */
function sdHatfieldBranchNames(array $clientIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $clientIds), static fn($i) => $i > 0)));
    if (!$ids || !sdHatfieldReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT client_id, MAX(client_name) FROM hatfield_stock WHERE client_id IN ({$ph}) GROUP BY client_id");
    $s->execute($ids);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$id, $name]) {
        $out[(int) $id] = (string) ($name ?: 'Dealership ' . $id);
    }
    foreach ($ids as $id) {
        $out[$id] ??= 'Dealership ' . $id;
    }
    return $out;
}

/**
 * How fresh the copy is.
 * @return array{ready:bool, last_run:?array, last_complete:?string, fresh:bool, cars:int, new:int, used:int, demo:int}
 */
function sdHatfieldStatus(): array
{
    $out = ['ready' => sdHatfieldReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM hatfield_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM hatfield_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_HATFIELD_FRESH_HOURS * 3600;
    $c = $pdo->query("
        SELECT COUNT(*) AS cars, SUM(department = 'new') AS n, SUM(department = 'used') AS u, SUM(department = 'demo') AS d
        FROM hatfield_stock WHERE gone_at IS NULL
    ")->fetch();
    $out['cars'] = (int) ($c['cars'] ?? 0);
    $out['new']  = (int) ($c['n'] ?? 0);
    $out['used'] = (int) ($c['u'] ?? 0);
    $out['demo'] = (int) ($c['d'] ?? 0);
    return $out;
}

/** The Hatfield dealership (iX id) a SalesDesk dealership lists, or null. */
function sdHatfieldDealerBranch(int $dealerId): ?int
{
    if (!sdHatfieldReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT client_id FROM hatfield_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/**
 * Another SalesDesk dealership already listing this Hatfield dealership, with Hatfield import still switched on for
 * it (offline ones included). One each way, so the same cars are never listed twice.
 * @return array{id:int, company_name:string}|null
 */
function sdHatfieldBranchClaimedBy(int $clientId, int $exceptDealerId): ?array
{
    if (!sdHatfieldReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM hatfield_dealer_branches hb
        JOIN dealers d ON d.id = hb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'hatfield'
        WHERE hb.client_id = ? AND hb.dealer_id <> ?
        LIMIT 1
    ");
    $s->execute([$clientId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/**
 * Record which Hatfield dealership a SalesDesk dealership lists (replacing its previous one; the importer then marks
 * the previous one's cars sold). A link held by a dealership with Hatfield switched off moves here (callers check
 * sdHatfieldBranchClaimedBy first). Audited when it changes.
 */
function sdHatfieldLinkBranch(int $dealerId, int $clientId, ?int $actorId): void
{
    if (!sdHatfieldReady() || $clientId <= 0) {
        return;
    }
    $before = sdHatfieldDealerBranch($dealerId);
    if ($before === $clientId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM hatfield_dealer_branches WHERE dealer_id = ? OR client_id = ?")->execute([$dealerId, $clientId]);
    $pdo->prepare("INSERT INTO hatfield_dealer_branches (client_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$clientId, $dealerId, $actorId]);
    writeAuditLog('dealer.hatfield_branch', 'dealer', $dealerId, ['client_id' => $before],
        ['client_id' => $clientId, 'name' => sdHatfieldBranchNames([$clientId])[$clientId] ?? null], $actorId);
}

/**
 * Commission for a dealership's new Hatfield cars: 'used' (used and demo) and 'new' (brand-new), each
 * ['type' => fixed|percentage, 'value' => float] or null when it has none yet.
 * @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}}
 */
function sdHatfieldDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdHatfieldReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'hatfield'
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

/** Remember a dealership's two Hatfield commissions (for its new cars from the nightly job). */
function sdHatfieldSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdHatfieldReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'hatfield'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/**
 * Check a commission pair. @return string '' if fine, else the message to show.
 */
function sdHatfieldCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. Hatfield’s stock doesn’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/**
 * Dealerships the nightly job refreshes: Hatfield switched on (offline ones too, so their stock is current when they
 * go live), with their Hatfield dealership and commissions.
 * @return list<array{dealer_id:int, company_name:string, client_id:?int, commission:array}>
 */
function sdHatfieldRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdHatfieldReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'hatfield'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id'    => (int) $d['id'],
        'company_name' => (string) $d['company_name'],
        'client_id'    => sdHatfieldDealerBranch((int) $d['id']),
        'commission'   => sdHatfieldDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read the stock, then refresh each dealership. Returns log lines; throws when nothing worked. */
function sdHatfieldNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdHatfieldReady()) {
        return ['Hatfield stock isn’t installed yet: run 0046 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/HatfieldImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdHatfieldCrawl($deadline - min(600, $budget * 0.4));   // the refreshes write a lot of cars: leave them time

    $status  = sdHatfieldStatus();
    $targets = sdHatfieldRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has Hatfield import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['client_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs one Hatfield import first (to pick its Hatfield dealership and both commissions).";
            continue;
        }
        try {
            $r = (new HatfieldImporter())->sync($t['dealer_id'], (string) $t['client_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed.', $name,
                $r['imported'], $r['updated'], $r['marked_sold'], $r['failed']) . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'hatfield', 'client_id' => $t['client_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read in the last ' . SD_HATFIELD_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, new_found + used_found + demo_found AS found FROM hatfield_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['found'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read Hatfield’s stock. Listings were left as they were.");
    }
    return $lines;
}
