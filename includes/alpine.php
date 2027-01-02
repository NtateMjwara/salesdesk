<?php
/**
 * SalesDesk — Alpine Motor Group stock  (0059, brand importer "alpine")
 *
 * Alpine Motor Group (KwaZulu-Natal: VW, Audi, BYD, Chery, Haval, Renault, JAC, BAIC and the Alpine Cars outlet in
 * Pinetown, Hillcrest, Umhlanga, Ballito, Durban and Pietermaritzburg) has its website, www.alpinemotors.co.za, built by
 * iX, like Alpine's. Its stock pages load the group's cars from iX's stock service (engineapi.e5.ix.co.za), which
 * answers with every car's dealership, VIN, specs and photos. Decided with Sfiso, 10 Dec 2026
 * (docs/decisions/brand-importers.md, "Alpine Motor Group"): build it now, new, used and demo cars, cars with no photos
 * not listed, same as Alpine:
 *
 *   1. One nightly job (cron/alpine-nightly.php, "alpine_nightly") keeps a copy of the group's stock in alpine_stock:
 *      about 3 requests of 200 cars (~510 cars on 10 Dec 2026), one at a time with a pause between them. Ask Alpine for
 *      an official feed once they're a customer.
 *   2. One SalesDesk dealership per Alpine dealership, each with its own business account
 *      (includes/alpine_dealerships.php, Admin → Dealerships → Alpine dealerships), linked in alpine_dealer_branches.
 *   3. A dealership imports from that copy instantly (AlpineImporter), and the same nightly job refreshes every
 *      dealership with Alpine switched on. Commission is set per dealership (one amount for new cars, one for used and
 *      demo), once on each car's first import.
 *
 * iX gives each dealership's town, province and map position, but no street address (add it on the dealership).
 * Never stored: Alpine's cost price, trade-in value, registration number and engine number, which the service also
 * returns. A car is only marked gone after two complete reads in a row without it.
 *
 * Guard: sdAlpineReady() (0059). Before it, the import page explains what to run and the job does nothing.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_ALPINE_API         = 'https://engineapi.e5.ix.co.za/api/v1.0/vehiclestocksearch/filter';
const SD_ALPINE_SITE        = 'https://www.alpinemotors.co.za';
const SD_ALPINE_PHOTO_HOST  = 'https://image.blob.ix.co.za/';
const SD_ALPINE_USER_AGENT  = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_ALPINE_IX_CLIENT   = 11546;        // Alpine Motor Group's account on iX ("Alpine Motors ID 11546" on their site)
const SD_ALPINE_PAGE_SIZE   = 200;          // cars per request
const SD_ALPINE_MAX_PAGES   = 20;           // 509 cars on 10 Dec 2026 = 3 pages
const SD_ALPINE_PAUSE_US    = 1_000_000;    // between requests
const SD_ALPINE_GONE_AFTER  = 2;            // complete reads in a row without a car before it counts as gone
const SD_ALPINE_FRESH_HOURS = 72;           // a dealership import only marks cars sold if the copy is this fresh
const SD_ALPINE_REF_PREFIX  = 'alpine:';    // vehicle_imports.source_ref = 'alpine:<iX dealership id>'
/** iX department ids → SalesDesk condition. */
const SD_ALPINE_DEPARTMENTS = [1 => 'new', 2 => 'used', 3 => 'demo'];

/** The 0059 tables and the new-car commission columns exist. */
function sdAlpineReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('alpine_stock', 'alpine_crawls', 'alpine_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The form body for one page of the stock, as Alpine's stock page asks for it. */
function sdAlpineRequestBody(int $page): string
{
    $body = http_build_query(['keywords' => '', 'clientID' => (string) SD_ALPINE_IX_CLIENT]);
    foreach (array_keys(SD_ALPINE_DEPARTMENTS) as $d) {
        $body .= '&' . rawurlencode('departmentIDs[]') . '=' . $d;
    }
    // Cars without photos are read too (the importer leaves them out, and deletes a listed one that lost its photos).
    return $body . '&' . http_build_query([
        'page' => $page, 'pageSize' => SD_ALPINE_PAGE_SIZE, 'orderField' => 'LoadDate', 'orderByDescending' => 'false',
        'showProgram' => 'Yes', 'daysInStock' => '', 'excludeDealers' => '',
        'OnlyShowWithImages' => 'false', 'LimitToFeed' => '0', 'ExcludeFeed' => '0', 'IgnoreReflection' => 'False',
    ]);
}

/**
 * One page of the stock (page counts from 0). Only ever posts to the iX stock service address above.
 * @return array{code:int, data:?array, error:string}
 */
function sdAlpineFetch(int $page): array
{
    $ch = curl_init(SD_ALPINE_API);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => sdAlpineRequestBody($page),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_USERAGENT      => SD_ALPINE_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXFILESIZE    => 20 * 1024 * 1024,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/javascript, */*; q=0.01',
            'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
            'Referer: ' . SD_ALPINE_SITE . '/',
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
function sdAlpineStr(mixed $v, int $max = 255): ?string
{
    if (!is_scalar($v)) {
        return null;
    }
    $s = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');
    return $s !== '' ? mb_substr($s, 0, $max) : null;
}

/**
 * One car from the service → a alpine_stock row, or null if it can't be used (no id, no dealership, unknown
 * department). Only the fields we keep: cost, stand-in value, registration and engine number are left out here.
 */
function sdAlpineRowFromVehicle(array $v): ?array
{
    $id     = (int) ($v['vehicleStockID'] ?? 0);
    $client = (int) ($v['clientID'] ?? 0);
    $dept   = SD_ALPINE_DEPARTMENTS[(int) ($v['departmentID'] ?? 0)] ?? null;
    if ($id <= 0 || $client <= 0 || $dept === null) {
        return null;
    }
    $num = static fn($x, float $min = 0) => is_numeric($x) && (float) $x > $min ? $x : null;
    $images = [];
    foreach (explode('|', (string) ($v['images'] ?? '')) as $u) {
        $u = trim($u);
        if ($u !== '' && str_starts_with($u, SD_ALPINE_PHOTO_HOST) && !in_array($u, $images, true)) {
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
        'client_name'       => sdAlpineStr($v['clientName'] ?? null, 150),
        'province'          => sdAlpineStr($v['provinceName'] ?? null, 60),
        'client_town'       => ($t = sdAlpineStr($v['location'] ?? null, 80)) !== null ? mb_convert_case(mb_strtolower($t), MB_CASE_TITLE) : null,
        'client_lat'        => $lat !== null && abs((float) $lat) <= 90 && (float) $lat !== 0.0 ? round((float) $lat, 6) : null,
        'client_lng'        => $lng !== null && abs((float) $lng) <= 180 && (float) $lng !== 0.0 ? round((float) $lng, 6) : null,
        'department'        => $dept,
        'make'              => sdAlpineStr($v['makeName'] ?? null, 80),
        'model'             => sdAlpineStr($v['modelName'] ?? null, 100),
        'variant'           => sdAlpineStr($v['variantName'] ?? null, 150),
        'year'              => $year >= 1950 && $year <= 2100 ? $year : null,
        'price'             => empty($v['isPOA']) && $num($v['price'] ?? null) !== null ? round((float) $v['price'], 2) : null,
        'mileage'           => is_numeric($mileage) && $mileage >= 0 ? (int) $mileage : null,
        'colour'            => sdAlpineStr($v['colour'] ?? null, 60),
        'fuel_type'         => sdAlpineStr($v['specFuelType'] ?? null, 40) ?? sdAlpineStr($v['rawFuelType'] ?? null, 40),
        'transmission'      => sdAlpineStr($v['transmissionName'] ?? null, 40),
        'drive'             => sdAlpineStr($v['specDriveWheels'] ?? null, 20) ?? sdAlpineStr($v['rawDriveWheels'] ?? null, 20),
        'body_type'         => sdAlpineStr($v['shapeName'] ?? null, 60),
        'engine_cc'         => ($c = (int) ($v['specCapacity'] ?? 0)) > 0 && $c < 20000 ? $c : null,
        'doors'             => ($d = (int) ($v['specDoors'] ?? 0)) > 0 && $d < 10 ? $d : null,
        'power_kw'          => ($p = (int) round((float) ($v['specPower'] ?? 0))) > 0 && $p < 2000 ? $p : null,
        'vin'               => strlen($vin) === 17 ? $vin : null,
        'stock_code'        => sdAlpineStr($v['stockCode'] ?? null, 40),
        'service_history'   => !empty($v['hasFullServiceHistory']) ? 1 : null,
        'description'       => is_string($v['comments'] ?? null) && trim($v['comments']) !== '' ? mb_substr(trim($v['comments']), 0, 8000) : null,
        'extras'            => is_string($v['extras'] ?? null) && trim($v['extras']) !== '' ? mb_substr(trim($v['extras']), 0, 8000) : null,
        'image_urls'        => json_encode($images, JSON_UNESCAPED_SLASHES),
        'source_changed_at' => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $changed) ? str_replace('T', ' ', substr($changed, 0, 19)) : null,
    ];
}

/**
 * The nightly read: every page of the stock until $deadline. $fetch is injectable for tests (fn(int $page): array
 * shaped like sdAlpineFetch). @return list<string> log lines
 */
function sdAlpineCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdAlpineFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO alpine_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM alpine_crawls WHERE id = {$crawlId}")->fetchColumn();

    $cols = ['stock_id', 'client_id', 'client_name', 'province', 'client_town', 'client_lat', 'client_lng', 'department', 'make', 'model',
             'variant', 'year', 'price', 'mileage', 'colour', 'fuel_type', 'transmission', 'drive', 'body_type', 'engine_cc',
             'doors', 'power_kw', 'vin', 'stock_code', 'service_history', 'description', 'extras', 'image_urls',
             'source_changed_at'];
    $update = implode(', ', array_map(static fn($c) => "`{$c}` = VALUES(`{$c}`)", array_slice($cols, 1)));
    $upsert = $pdo->prepare("
        INSERT INTO alpine_stock (`" . implode('`, `', $cols) . "`, first_seen_at, last_seen_at, missed_reads, gone_at)
        VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ", NOW(), NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE {$update}, last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
    ");

    $seen     = [];
    $found    = ['new' => 0, 'used' => 0, 'demo' => 0];
    $reported = 0;
    $requests = 0;
    $complete = false;
    for ($page = 0; $page < SD_ALPINE_MAX_PAGES; $page++) {
        if (microtime(true) >= $deadline) {
            $lines[] = "Out of time after {$page} page(s).";
            break;
        }
        if ($page > 0) {
            usleep(SD_ALPINE_PAUSE_US);
        }
        $res = $fetch($page);
        $requests++;
        if ($res['data'] === null) {                            // one retry, a little later
            usleep(10 * SD_ALPINE_PAUSE_US);
            $res = $fetch($page);
            $requests++;
        }
        if ($res['data'] === null) {
            $lines[] = "Couldn’t read page " . ($page + 1) . " of Alpine’s stock ({$res['error']}). The copy is incomplete this run.";
            break;
        }
        $reported = max($reported, (int) ($res['data']['searchCount'] ?? 0));
        $vehicles = $res['data']['vehicles'];
        $fresh = 0;
        foreach ($vehicles as $v) {
            $row = is_array($v) ? sdAlpineRowFromVehicle($v) : null;
            if ($row === null || isset($seen[$row['stock_id']])) {
                continue;
            }
            $seen[$row['stock_id']] = true;
            $found[$row['department']]++;
            $fresh++;
            $upsert->execute(array_map(static fn($c) => $row[$c], $cols));
        }
        if (count($vehicles) < SD_ALPINE_PAGE_SIZE || $fresh === 0) {
            $complete = true;                                   // the last page (short, empty, or a repeat)
            break;
        }
    }
    $total = count($seen);
    $lines[] = sprintf('Read %d cars (%d new, %d used, %d demo) in %d request(s); the service reported %d.',
        $total, $found['new'], $found['used'], $found['demo'], $requests, $reported);

    $nc = $pdo->prepare("SELECT COUNT(*) FROM alpine_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();

    // Cars not found: counted as missed only after a complete read that found most of the stock; gone at the second.
    $gone   = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM alpine_stock WHERE gone_at IS NULL")->fetchColumn();
    if ($complete && $total > 0 && $total >= 0.5 * $active && ($reported === 0 || $total >= 0.9 * $reported)) {
        $pdo->prepare("UPDATE alpine_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ?")
            ->execute([$started]);
        $g = $pdo->prepare("UPDATE alpine_stock SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?");
        $g->execute([SD_ALPINE_GONE_AFTER]);
        $gone = $g->rowCount();
        $lines[] = "{$newCars} new car(s) on the site, {$gone} gone from it.";
    } elseif ($complete) {
        $complete = false;
        $lines[] = "Found only {$total} cars (the service reported {$reported}, the copy had {$active}), so nothing was "
                 . 'marked gone this run. Check Alpine’s stock page if this repeats.';
    } else {
        $lines[] = "{$newCars} new car(s). Nothing marked gone, because the stock wasn’t read in full.";
    }

    $pdo->prepare("
        UPDATE alpine_crawls SET finished_at = NOW(), complete = ?, reported = ?, new_found = ?, used_found = ?,
               demo_found = ?, new_cars = ?, gone_cars = ?, requests = ?, note = ?
        WHERE id = ?
    ")->execute([$complete ? 1 : 0, $reported, $found['new'], $found['used'], $found['demo'], $newCars, $gone, $requests,
                 mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM alpine_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/**
 * Alpine's dealerships in the copy (every dealership with at least one car), by name.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, town:?string, lat:?float, lng:?float}>
 */
function sdAlpineBranches(): array
{
    if (!sdAlpineReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT client_id, MAX(client_name) AS name, COUNT(*) AS cars,
               SUM(department = 'new') AS n_new, SUM(department = 'used') AS n_used, SUM(department = 'demo') AS n_demo,
               MAX(province) AS province, MAX(client_town) AS town, MAX(client_lat) AS lat, MAX(client_lng) AS lng
        FROM alpine_stock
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
        'town'      => $r['town'] !== null ? (string) $r['town'] : null,
        'lat'       => $r['lat'] !== null ? (float) $r['lat'] : null,
        'lng'       => $r['lng'] !== null ? (float) $r['lng'] : null,
    ], $rows);
}

/** Names for iX dealership ids, from the copy (cars that have left included). @return array<int,string> */
function sdAlpineBranchNames(array $clientIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $clientIds), static fn($i) => $i > 0)));
    if (!$ids || !sdAlpineReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT client_id, MAX(client_name) FROM alpine_stock WHERE client_id IN ({$ph}) GROUP BY client_id");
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
function sdAlpineStatus(): array
{
    $out = ['ready' => sdAlpineReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM alpine_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM alpine_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_ALPINE_FRESH_HOURS * 3600;
    $c = $pdo->query("
        SELECT COUNT(*) AS cars, SUM(department = 'new') AS n, SUM(department = 'used') AS u, SUM(department = 'demo') AS d
        FROM alpine_stock WHERE gone_at IS NULL
    ")->fetch();
    $out['cars'] = (int) ($c['cars'] ?? 0);
    $out['new']  = (int) ($c['n'] ?? 0);
    $out['used'] = (int) ($c['u'] ?? 0);
    $out['demo'] = (int) ($c['d'] ?? 0);
    return $out;
}

/** The Alpine dealership (iX id) a SalesDesk dealership lists, or null. */
function sdAlpineDealerBranch(int $dealerId): ?int
{
    if (!sdAlpineReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT client_id FROM alpine_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/**
 * Another SalesDesk dealership already listing this Alpine dealership, with Alpine import still switched on for
 * it (offline ones included). One each way, so the same cars are never listed twice.
 * @return array{id:int, company_name:string}|null
 */
function sdAlpineBranchClaimedBy(int $clientId, int $exceptDealerId): ?array
{
    if (!sdAlpineReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM alpine_dealer_branches hb
        JOIN dealers d ON d.id = hb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'alpine'
        WHERE hb.client_id = ? AND hb.dealer_id <> ?
        LIMIT 1
    ");
    $s->execute([$clientId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/**
 * Record which Alpine dealership a SalesDesk dealership lists (replacing its previous one; the importer then marks
 * the previous one's cars sold). A link held by a dealership with Alpine switched off moves here (callers check
 * sdAlpineBranchClaimedBy first). Audited when it changes.
 */
function sdAlpineLinkBranch(int $dealerId, int $clientId, ?int $actorId): void
{
    if (!sdAlpineReady() || $clientId <= 0) {
        return;
    }
    $before = sdAlpineDealerBranch($dealerId);
    if ($before === $clientId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM alpine_dealer_branches WHERE dealer_id = ? OR client_id = ?")->execute([$dealerId, $clientId]);
    $pdo->prepare("INSERT INTO alpine_dealer_branches (client_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$clientId, $dealerId, $actorId]);
    writeAuditLog('dealer.alpine_branch', 'dealer', $dealerId, ['client_id' => $before],
        ['client_id' => $clientId, 'name' => sdAlpineBranchNames([$clientId])[$clientId] ?? null], $actorId);
}

/**
 * Commission for a dealership's new Alpine cars: 'used' (used and demo) and 'new' (brand-new), each
 * ['type' => fixed|percentage, 'value' => float] or null when it has none yet.
 * @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}}
 */
function sdAlpineDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdAlpineReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'alpine'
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

/** Remember a dealership's two Alpine commissions (for its new cars from the nightly job). */
function sdAlpineSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdAlpineReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'alpine'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/**
 * Check a commission pair. @return string '' if fine, else the message to show.
 */
function sdAlpineCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. Alpine’s stock doesn’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/**
 * Dealerships the nightly job refreshes: Alpine switched on (offline ones too, so their stock is current when they
 * go live), with their Alpine dealership and commissions.
 * @return list<array{dealer_id:int, company_name:string, client_id:?int, commission:array}>
 */
function sdAlpineRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdAlpineReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'alpine'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id'    => (int) $d['id'],
        'company_name' => (string) $d['company_name'],
        'client_id'    => sdAlpineDealerBranch((int) $d['id']),
        'commission'   => sdAlpineDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read the stock, then refresh each dealership. Returns log lines; throws when nothing worked. */
function sdAlpineNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdAlpineReady()) {
        return ['Alpine stock isn’t installed yet: run 0059 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/AlpineImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdAlpineCrawl($deadline - min(600, $budget * 0.4));   // the refreshes write a lot of cars: leave them time

    $status  = sdAlpineStatus();
    $targets = sdAlpineRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has Alpine import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['client_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs one Alpine import first (to pick its Alpine dealership and both commissions).";
            continue;
        }
        try {
            $r = (new AlpineImporter())->sync($t['dealer_id'], (string) $t['client_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed, %d not listed (no photos)%s.', $name,
                $r['imported'], $r['updated'], $r['marked_sold'], $r['failed'], $r['skipped'], $r['removed'] ? ", {$r['removed']} deleted (no photos)" : '') . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'alpine', 'client_id' => $t['client_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read in the last ' . SD_ALPINE_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, new_found + used_found + demo_found AS found FROM alpine_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['found'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read Alpine’s stock. Listings were left as they were.");
    }
    return $lines;
}
