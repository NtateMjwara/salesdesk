<?php
/**
 * SalesDesk — SMG stock  (0062, brand importer "smg")
 *
 * SMG (smg.co.za: ~35 dealerships in KwaZulu-Natal, the Western Cape and Gauteng: BMW, MINI, Toyota, Lexus, Jaguar Land
 * Rover, Ineos Grenadier, Chery, Jetour, Lepas, iCAUR, plus BMW Motorrad and Yamaha) runs its site on WordPress with
 * WooCommerce; robots.txt allows everything but admin and cart pages. Decided with Sfiso, 11 Dec 2026
 * (docs/decisions/brand-importers.md, "SMG"): build it now, new and used, cars only (no boats or motorbikes), same as
 * Alpine. Built from the Super Group importer (itself built from Alpine's). How it reads the site:
 *
 *   1. WordPress's branch feed (/wp-json/wp/v2/branch, one request): SMG's dealerships, with SMG's own ids.
 *   2. WooCommerce's public product feed (/wp-json/wc/store/v1/products, 100 a request, ~19 requests): every vehicle
 *      with its price and photos (on smg.co.za itself: permanent addresses). Every night, so prices are a day old at most.
 *   3. Each vehicle's own page: its branch (data-branch_id), new or used, make, model, year, mileage, colour, body,
 *      fuel, gearbox, M&M code, service history, features, comments and stock number, and whether it's a car, bike or
 *      boat. New vehicles first, then each again after SD_SMG_RECHECK_DAYS; one at a time with a pause. SMG's server is
 *      slow (~7.6 s a page with the pause, ~280 a night), so the first full read (~1 875 pages) takes about a week; a
 *      vehicle is only imported once its page has been read.
 *
 * SMG's site sometimes answers with a "please wait" check page instead of data (seen once on 11 Dec 2026 after a burst
 * of requests): it's treated as a failed read, never as data, and the car pages stop for the night after several in a
 * row. SMG's pages show no VIN or street address. Guard: sdSmgReady() (0062).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_SMG_SITE         = 'https://smg.co.za';
const SD_SMG_PHOTO_HOST   = 'https://smg.co.za/wp-content/uploads/';
const SD_SMG_USER_AGENT   = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_SMG_FEED_PAGE    = 100;           // products per request
const SD_SMG_MAX_PAGES    = 60;
const SD_SMG_PAUSE_US     = 2_000_000;     // between requests (SMG's site has a bot check: go gently)
const SD_SMG_RECHECK_DAYS = 14;            // read each car's page again this often
const SD_SMG_MAX_ATTEMPTS = 5;             // failed page reads in a row before a car's page is left alone
const SD_SMG_MAX_BLOCKED  = 3;             // check pages in a row before the car pages stop for the night
const SD_SMG_GONE_AFTER   = 2;             // complete reads in a row without a vehicle before it counts as gone
const SD_SMG_FRESH_HOURS  = 72;            // a dealership import only marks cars sold if the copy is this fresh
const SD_SMG_REF_PREFIX   = 'smg:';        // vehicle_imports.source_ref = 'smg:<branch id>'
/** Classifications on SMG's pages that are cars (anything else, e.g. "bike" or "boat", isn't imported: Sfiso, 11 Dec 2026). */
const SD_SMG_CAR_CLASSES  = ['car', 'bakkie', 'lcv', 'suv'];

/** The 0062 tables and the new-car commission columns exist. */
function sdSmgReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('smg_branches', 'smg_stock', 'smg_crawls', 'smg_dealer_branches')
                && sdSchemaHas('dealer_importers', 'new_commission_value')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * One request to smg.co.za: a feed under /wp-json/ or a car page under /product/. Only that site, over https, without
 * following redirects. A "please wait" check page comes back as blocked, without a body.
 * @return array{code:int, body:?string, error:string, blocked:bool, total:?int}
 */
function sdSmgFetch(string $path): array
{
    $out = ['code' => 0, 'body' => null, 'error' => '', 'blocked' => false, 'total' => null];
    if (!preg_match('~^/(wp-json/(wc/store/v1/products|wp/v2/branch)\?[a-z0-9_=&,]+|product/[a-z0-9-]+/)$~i', $path)) {
        $out['error'] = 'Not an SMG address SalesDesk reads.';
        return $out;
    }
    $json = str_starts_with($path, '/wp-json/');
    $total = null;
    $ch = curl_init(SD_SMG_SITE . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 120,                     // SMG's server is slow at times (11 Dec 2026: a feed page took over 60 s)
        CURLOPT_USERAGENT      => SD_SMG_USER_AGENT,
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
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $err  = curl_error($ch);
    curl_close($ch);
    $out['code']  = $code;
    $out['total'] = $total;
    if (!is_string($body) || $err !== '' || $code < 200 || $code >= 300) {
        $out['error'] = $err !== '' ? $err : "HTTP {$code}";
        return $out;
    }
    $check = strlen($body) < 20000 && str_contains($body, 'window.location.reload');
    if ($check || ($json && !str_contains(strtolower($type), 'json'))) {
        $out['blocked'] = true;
        $out['error']   = 'SMG’s site answered with a “please wait” check page instead of data.';
        return $out;
    }
    $out['body'] = $body;
    return $out;
}

/** Trimmed string or null. */
function sdSmgStr(mixed $v, int $max = 255): ?string
{
    if (!is_scalar($v)) {
        return null;
    }
    $s = trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    return $s !== '' ? mb_substr($s, 0, $max) : null;
}

/** A photo on SMG's own photo folder (full size, not a "-150x150" thumbnail), or null. */
function sdSmgPhoto(?string $url): ?string
{
    $u = trim((string) $url);
    return $u !== '' && str_starts_with($u, SD_SMG_PHOTO_HOST) && !preg_match('/-\d+x\d+\.[a-z]+$/i', $u) && strlen($u) <= 500 ? $u : null;
}

/**
 * One product from WooCommerce's feed → the fields the feed gives (price, photos, address), or null if it isn't a
 * vehicle we can use. @return array<string,mixed>|null
 */
function sdSmgRowFromProduct(array $p): ?array
{
    $id   = (int) ($p['id'] ?? 0);
    $link = (string) ($p['permalink'] ?? '');
    if ($id <= 0 || !preg_match('~^https://smg\.co\.za/product/([a-z0-9-]+)/$~i', $link, $m)) {
        return null;
    }
    $minor = (int) ($p['prices']['currency_minor_unit'] ?? 2);
    $raw   = (string) ($p['prices']['price'] ?? '');
    $price = ctype_digit($raw) ? (int) $raw / (10 ** $minor) : 0;
    $images = [];
    foreach ((array) ($p['images'] ?? []) as $img) {
        $u = sdSmgPhoto(is_array($img) ? ($img['src'] ?? null) : null);
        if ($u !== null && !in_array($u, $images, true)) {
            $images[] = $u;
        }
    }
    return [
        'product_id' => $id,
        'stock_code' => mb_substr($m[1], 0, 40),
        'url'        => mb_substr($link, 0, 500),
        'title'      => sdSmgStr($p['name'] ?? null, 255),
        'price'      => $price > 0 ? round($price, 2) : null,
        'image_urls' => json_encode($images, JSON_UNESCAPED_SLASHES),
    ];
}

/** SMG's New/Used label → SalesDesk's condition. */
function sdSmgDepartment(?string $label): string
{
    $l = strtolower(trim((string) $label));
    return match (true) {
        str_contains($l, 'demo') => 'demo',
        $l === 'new'             => 'new',
        default                  => 'used',
    };
}

/**
 * Read a car page: branch id and name (the intro card), the details table ("New/Used", "Brand", "Model", "MM Code",
 * "Year", "Mileage", "Colour", "Body Type", "Classification", "Fuel Type", "Transmission", "Full Service History",
 * "Features", "Comments") and the stock number (a hidden form field).
 * @return array{ok:bool, error:string, row:?array, branch_name:?string}
 */
function sdSmgParseCarPage(string $html): array
{
    if (!preg_match('/class="vehicle-intro-card[^"]*"\s+data-branch_id="(\d+)"/', $html, $b)) {
        return ['ok' => false, 'error' => 'No vehicle details on the page (the page layout may have changed, or the car has gone).', 'row' => null, 'branch_name' => null];
    }
    $branchName = preg_match('/class="vic-dealership"\s+data-dealership="([^"]*)"/', $html, $n) ? sdSmgStr($n[1], 150) : null;
    $f = [];
    if (preg_match_all('~<div class="vehicle_details_table-th"><h4>(.*?)</h4></div>\s*<div class="vehicle_details_table-td">(.*?)</div>~s', $html, $m, PREG_SET_ORDER)) {
        foreach ($m as [, $label, $value]) {
            $label = sdSmgStr(strip_tags($label), 60);
            $text  = trim(html_entity_decode(strip_tags(str_replace(['<br>', '<br />', '<br/>', '</p>'], "\n", $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($label !== null && !isset($f[$label]) && $text !== '') {
                $f[$label] = $text;
            }
        }
    }
    if (empty($f['Brand'])) {
        return ['ok' => false, 'error' => 'The page has no make (the page layout may have changed).', 'row' => null, 'branch_name' => $branchName];
    }
    $num   = static fn(?string $s): ?int => ($d = preg_replace('/\D/', '', (string) $s)) !== '' && $d !== null ? (int) $d : null;
    $year  = $num($f['Year'] ?? null);
    $km    = $num($f['Mileage'] ?? null);
    $mm    = (string) preg_replace('/\D/', '', (string) ($f['MM Code'] ?? ''));
    $stock = preg_match('/id="gform_copy-stock_no" value="([^"]*)"/', $html, $s) ? sdSmgStr($s[1], 40) : null;
    $comments = isset($f['Comments']) ? trim((string) preg_replace('/\s*Stock No\s*[-:]\s*\S+\s*$/i', '', $f['Comments'])) : '';
    return ['ok' => true, 'error' => '', 'branch_name' => $branchName, 'row' => [
        'branch_id'       => (int) $b[1],
        'stock_no'        => $stock,
        'department'      => sdSmgDepartment($f['New/Used'] ?? null),
        'classification'  => sdSmgStr(strtolower((string) ($f['Classification'] ?? '')), 30),
        'make'            => sdSmgStr($f['Brand'], 80),
        'model'           => sdSmgStr($f['Model'] ?? null, 150),
        'year'            => $year !== null && $year >= 1950 && $year <= 2100 ? $year : null,
        'mileage'         => $km !== null && $km < 2_000_000 ? $km : null,
        'colour'          => sdSmgStr($f['Colour'] ?? null, 80),
        'fuel_type'       => sdSmgStr($f['Fuel Type'] ?? null, 40),
        'transmission'    => sdSmgStr($f['Transmission'] ?? null, 40),
        'body_type'       => sdSmgStr($f['Body Type'] ?? null, 60),
        'mm_code'         => preg_match('/^(?!0+$)\d{5,8}$/', $mm) ? $mm : null,
        'service_history' => sdSmgStr($f['Full Service History'] ?? null, 60),
        'features'        => isset($f['Features']) ? mb_substr(trim($f['Features']), 0, 4000) : null,
        'description'     => mb_strlen($comments) >= 3 ? mb_substr($comments, 0, 8000) : null,
    ]];
}

/** SQL condition for vehicles that can be imported: page read, at a branch, a car, still on SMG's site. */
function sdSmgImportableSql(string $alias = ''): string
{
    $a = $alias !== '' ? $alias . '.' : '';
    $classes = implode(', ', array_map(static fn($c) => "'{$c}'", SD_SMG_CAR_CLASSES));
    return "{$a}gone_at IS NULL AND {$a}detail_fetched_at IS NOT NULL AND {$a}branch_id IS NOT NULL AND {$a}classification IN ({$classes})";
}

/**
 * The nightly read until $deadline: branches, the product feed, then car pages. $fetch is injectable for tests
 * (fn(string $path): array shaped like sdSmgFetch). @return list<string> log lines
 */
function sdSmgCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdSmgFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO smg_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM smg_crawls WHERE id = {$crawlId}")->fetchColumn();
    $get = static function (string $path) use ($fetch): array {
        $r = $fetch($path);
        if ($r['body'] === null && $r['code'] !== 404) {          // one retry, a little later
            usleep(5 * SD_SMG_PAUSE_US);
            $r = $fetch($path);
        }
        return $r;
    };

    // ── 1. SMG's branches (one request) ──
    $r = $get('/wp-json/wp/v2/branch?per_page=100&_fields=id,slug,title');
    $branches = $r['body'] !== null ? json_decode($r['body'], true) : null;
    if (is_array($branches) && $branches) {
        $up = $pdo->prepare("
            INSERT INTO smg_branches (branch_id, name, slug, first_seen_at, last_seen_at) VALUES (?, ?, ?, NOW(), NOW())
            ON DUPLICATE KEY UPDATE name = VALUES(name), slug = VALUES(slug), last_seen_at = NOW()
        ");
        foreach ($branches as $b) {
            $name = sdSmgStr($b['title']['rendered'] ?? null, 150);
            if ((int) ($b['id'] ?? 0) > 0 && $name !== null) {
                $up->execute([(int) $b['id'], $name, sdSmgStr($b['slug'] ?? null, 150)]);
            }
        }
    } else {
        $lines[] = 'Couldn’t read SMG’s branch list (' . ($r['error'] ?: 'not a list') . '); using the branches already known.';
    }

    // ── 2. The product feed: every vehicle's price and photos ──
    $cols = ['product_id', 'stock_code', 'url', 'title', 'price', 'image_urls'];
    $update = implode(', ', array_map(static fn($c) => "`{$c}` = VALUES(`{$c}`)", array_slice($cols, 1)));
    $upsert = $pdo->prepare("
        INSERT INTO smg_stock (`" . implode('`, `', $cols) . "`, first_seen_at, last_seen_at, missed_reads, gone_at)
        VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ", NOW(), NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE {$update}, last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
    ");
    $seen = [];
    $reported = 0;
    $complete = false;
    $missing  = 0;                                                // feed pages that couldn't be read
    for ($page = 1; $page <= SD_SMG_MAX_PAGES; $page++) {
        if (microtime(true) >= $deadline) {
            $lines[] = "Out of time after {$page} page(s) of the product feed.";
            break;
        }
        usleep(SD_SMG_PAUSE_US);
        $r = $get('/wp-json/wc/store/v1/products?per_page=' . SD_SMG_FEED_PAGE . '&page=' . $page . '&orderby=id&order=asc');
        $reported = max($reported, (int) ($r['total'] ?? 0));
        $items = $r['body'] !== null ? json_decode($r['body'], true) : null;
        if (!is_array($items)) {
            // Carry on with the next pages (their prices still update), but this read isn't complete. Stop when the feed
            // says there are no more pages, or after three failures (SMG's site is down or blocking).
            $lines[] = "Couldn’t read page {$page} of SMG’s product feed (" . ($r['error'] ?: 'not a list') . ').';
            $pages = $reported > 0 ? (int) ceil($reported / SD_SMG_FEED_PAGE) : 0;
            if ($r['blocked'] || ++$missing >= 3 || ($pages > 0 && $page >= $pages) || $pages === 0) {
                break;
            }
            continue;
        }
        foreach ($items as $p) {
            $row = is_array($p) ? sdSmgRowFromProduct($p) : null;
            if ($row !== null && !isset($seen[$row['product_id']])) {
                $seen[$row['product_id']] = true;
                $upsert->execute(array_map(static fn($c) => $row[$c], $cols));
            }
        }
        if (count($items) < SD_SMG_FEED_PAGE) {
            $complete = $missing === 0;                           // the last page; complete only if none was missed
            break;
        }
    }
    $total = count($seen);
    $lines[] = "Product feed: {$total} vehicle(s)" . ($reported ? " (the feed reported {$reported})" : '') . '.';

    $nc = $pdo->prepare("SELECT COUNT(*) FROM smg_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();

    // ── 3. Vehicles not in the feed: missed after a complete read that found most of the stock; gone at the second ──
    $gone   = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM smg_stock WHERE gone_at IS NULL")->fetchColumn();
    if ($complete && $total > 0 && $total >= 0.5 * $active && ($reported === 0 || $total >= 0.9 * $reported)) {
        $pdo->prepare("UPDATE smg_stock SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ?")
            ->execute([$started]);
        $g = $pdo->prepare("UPDATE smg_stock SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?");
        $g->execute([SD_SMG_GONE_AFTER]);
        $gone = $g->rowCount();
        $lines[] = "{$newCars} new vehicle(s) on the site, {$gone} gone from it.";
    } else {
        $complete = false;
        $lines[] = "{$newCars} new vehicle(s). Nothing marked gone, because the product feed wasn’t read in full.";
    }

    // ── 4. Car pages: new vehicles first, then pages not read for SD_SMG_RECHECK_DAYS ──
    $q = $pdo->prepare("
        SELECT product_id, url FROM smg_stock
        WHERE gone_at IS NULL AND detail_attempts < ?
          AND (detail_fetched_at IS NULL OR detail_fetched_at < NOW() - INTERVAL " . SD_SMG_RECHECK_DAYS . " DAY)
        ORDER BY detail_fetched_at IS NOT NULL, detail_fetched_at, first_seen_at
        LIMIT 5000
    ");
    $q->execute([SD_SMG_MAX_ATTEMPTS]);
    $detailCols = ['branch_id', 'stock_no', 'department', 'classification', 'make', 'model', 'year', 'mileage', 'colour',
                   'fuel_type', 'transmission', 'body_type', 'mm_code', 'service_history', 'features', 'description'];
    $save = $pdo->prepare("
        UPDATE smg_stock SET " . implode(', ', array_map(static fn($c) => "`{$c}` = ?", $detailCols)) . ",
               detail_fetched_at = NOW(), detail_attempts = 0, detail_error = NULL
        WHERE product_id = ?
    ");
    $fail = $pdo->prepare("UPDATE smg_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE product_id = ?");
    $branchName = $pdo->prepare("
        INSERT INTO smg_branches (branch_id, name, first_seen_at, last_seen_at) VALUES (?, ?, NOW(), NOW())
        ON DUPLICATE KEY UPDATE last_seen_at = last_seen_at
    ");
    $due = $q->fetchAll();
    $read = $failed = $blockedRun = 0;
    $stopped = false;
    foreach ($due as $car) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_SMG_PAUSE_US);
        $r = $fetch((string) parse_url((string) $car['url'], PHP_URL_PATH));
        if ($r['blocked']) {
            if (++$blockedRun >= SD_SMG_MAX_BLOCKED) {
                $stopped = true;
                $lines[] = 'SMG’s site kept answering with its “please wait” check page, so the car pages stopped for tonight.';
                break;
            }
            usleep(10 * SD_SMG_PAUSE_US);
            continue;
        }
        $blockedRun = 0;
        if ($r['body'] === null) {
            $failed++;
            $fail->execute([mb_substr($r['code'] === 404 ? 'The car’s page is gone (404).' : $r['error'], 0, 255), $car['product_id']]);
            continue;
        }
        $p = sdSmgParseCarPage($r['body']);
        if (!$p['ok']) {
            $failed++;
            $fail->execute([mb_substr($p['error'], 0, 255), $car['product_id']]);
            continue;
        }
        $save->execute([...array_map(static fn($c) => $p['row'][$c], $detailCols), $car['product_id']]);
        if ($p['branch_name'] !== null) {                         // a branch the branch list didn't have
            $branchName->execute([$p['row']['branch_id'], $p['branch_name']]);
        }
        $read++;
    }
    $left = max(0, count($due) - $read - $failed);
    $lines[] = "Read {$read} car page(s)" . ($failed ? ", {$failed} failed" : '') . ($left ? ", {$left} left for the next run" : '') . '.';

    $pdo->prepare("
        UPDATE smg_crawls SET finished_at = NOW(), complete = ?, listed = ?, reported = ?, new_cars = ?, gone_cars = ?,
               pages_read = ?, pages_failed = ?, pages_left = ?, note = ?
        WHERE id = ?
    ")->execute([$complete ? 1 : 0, $total, $reported, $newCars, $gone, $read, $failed, $left,
                 mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM smg_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/** The town and province of an SMG dealership, from its name ("BMW Umhlanga" → Umhlanga, KwaZulu-Natal), or nulls. */
function sdSmgTown(string $name): array
{
    $towns = [
        'Richards Bay' => 'KwaZulu-Natal', 'Pietermaritzburg' => 'KwaZulu-Natal', 'Umhlanga' => 'KwaZulu-Natal',
        'Ballito' => 'KwaZulu-Natal', 'Hillcrest' => 'KwaZulu-Natal', 'Durban' => 'KwaZulu-Natal',
        'Century City' => 'Western Cape', 'Cape Town' => 'Western Cape', 'Constantiaberg' => 'Western Cape',
        'Constantia' => 'Western Cape', 'Tygervalley' => 'Western Cape', 'Claremont' => 'Western Cape',
        'Harbour Arch' => 'Western Cape', 'Cresta' => 'Gauteng', 'Soweto' => 'Gauteng',
    ];
    foreach ($towns as $town => $province) {
        if (stripos($name, $town) !== false) {
            return ['town' => $town, 'province' => $province];
        }
    }
    return ['town' => null, 'province' => null];
}

/**
 * SMG's branches with at least one car that can be imported, by name, with town and province from the name.
 * @return list<array{client_id:int, name:string, cars:int, new:int, used:int, demo:int, province:?string, town:?string}>
 */
function sdSmgBranches(): array
{
    if (!sdSmgReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT s.branch_id, b.name, COUNT(*) AS cars,
               SUM(s.department = 'new') AS n_new, SUM(s.department = 'used') AS n_used, SUM(s.department = 'demo') AS n_demo
        FROM smg_stock s LEFT JOIN smg_branches b ON b.branch_id = s.branch_id
        WHERE " . sdSmgImportableSql('s') . "
        GROUP BY s.branch_id, b.name
        ORDER BY b.name
    ")->fetchAll();
    return array_map(static fn($r) => [
        'client_id' => (int) $r['branch_id'],
        'name'      => (string) ($r['name'] ?: 'SMG branch ' . $r['branch_id']),
        'cars'      => (int) $r['cars'],
        'new'       => (int) $r['n_new'],
        'used'      => (int) $r['n_used'],
        'demo'      => (int) $r['n_demo'],
    ] + sdSmgTown((string) $r['name']), $rows);
}

/** Names for SMG branch ids. @return array<int,string> */
function sdSmgBranchNames(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
    if (!$ids || !sdSmgReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $s  = Database::getInstance()->prepare("SELECT branch_id, name FROM smg_branches WHERE branch_id IN ({$ph})");
    $s->execute($ids);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$id, $name]) {
        $out[(int) $id] = (string) $name;
    }
    foreach ($ids as $id) {
        $out[$id] ??= 'SMG branch ' . $id;
    }
    return $out;
}

/**
 * How fresh the copy is.
 * @return array{ready:bool, last_run:?array, last_complete:?string, fresh:bool, cars:int, new:int, used:int, demo:int, listed:int, read:int, waiting:int}
 */
function sdSmgStatus(): array
{
    $out = ['ready' => sdSmgReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0, 'listed' => 0, 'read' => 0, 'waiting' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM smg_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM smg_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_SMG_FRESH_HOURS * 3600;
    $c = $pdo->query("
        SELECT COUNT(*) AS cars, SUM(department = 'new') AS n, SUM(department = 'used') AS u, SUM(department = 'demo') AS d
        FROM smg_stock WHERE " . sdSmgImportableSql())->fetch();
    $out['cars'] = (int) ($c['cars'] ?? 0);
    $out['new']  = (int) ($c['n'] ?? 0);
    $out['used'] = (int) ($c['u'] ?? 0);
    $out['demo'] = (int) ($c['d'] ?? 0);
    $l = $pdo->query("SELECT COUNT(*) AS l, SUM(detail_fetched_at IS NOT NULL) AS r FROM smg_stock WHERE gone_at IS NULL")->fetch();
    $out['listed']  = (int) ($l['l'] ?? 0);
    $out['read']    = (int) ($l['r'] ?? 0);
    $out['waiting'] = $out['listed'] - $out['read'];
    return $out;
}

/** The SMG branch a SalesDesk dealership lists, or null. */
function sdSmgDealerBranch(int $dealerId): ?int
{
    if (!sdSmgReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT branch_id FROM smg_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/**
 * Another SalesDesk dealership already listing this SMG branch, with SMG import still switched on for
 * it (offline ones included). One each way, so the same cars are never listed twice.
 * @return array{id:int, company_name:string}|null
 */
function sdSmgBranchClaimedBy(int $clientId, int $exceptDealerId): ?array
{
    if (!sdSmgReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM smg_dealer_branches hb
        JOIN dealers d ON d.id = hb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'smg'
        WHERE hb.branch_id = ? AND hb.dealer_id <> ?
        LIMIT 1
    ");
    $s->execute([$clientId, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/**
 * Record which SMG branch a SalesDesk dealership lists (replacing its previous one; the importer then marks
 * the previous one's cars sold). A link held by a dealership with SMG switched off moves here (callers check
 * sdSmgBranchClaimedBy first). Audited when it changes.
 */
function sdSmgLinkBranch(int $dealerId, int $clientId, ?int $actorId): void
{
    if (!sdSmgReady() || $clientId <= 0) {
        return;
    }
    $before = sdSmgDealerBranch($dealerId);
    if ($before === $clientId) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM smg_dealer_branches WHERE dealer_id = ? OR branch_id = ?")->execute([$dealerId, $clientId]);
    $pdo->prepare("INSERT INTO smg_dealer_branches (branch_id, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$clientId, $dealerId, $actorId]);
    writeAuditLog('dealer.smg_branch', 'dealer', $dealerId, ['branch_id' => $before],
        ['branch_id' => $clientId, 'name' => sdSmgBranchNames([$clientId])[$clientId] ?? null], $actorId);
}

/**
 * Commission for a dealership's new SMG cars: 'used' (used and demo) and 'new' (brand-new), each
 * ['type' => fixed|percentage, 'value' => float] or null when it has none yet.
 * @return array{used:?array{type:string, value:float}, new:?array{type:string, value:float}}
 */
function sdSmgDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdSmgReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value, new_commission_type, new_commission_value
        FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'smg'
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

/** Remember a dealership's two SMG commissions (for its new cars from the nightly job). */
function sdSmgSetDealerCommission(int $dealerId, string $usedType, float $usedValue, string $newType, float $newValue): void
{
    if (!sdSmgReady() || $usedValue <= 0 || $newValue <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers
        SET default_commission_type = ?, default_commission_value = ?, new_commission_type = ?, new_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'smg'
    ")->execute([$usedType === 'percentage' ? 'percentage' : 'fixed', round($usedValue, 2),
                 $newType === 'percentage' ? 'percentage' : 'fixed', round($newValue, 2), $dealerId]);
}

/**
 * Check a commission pair. @return string '' if fine, else the message to show.
 */
function sdSmgCommissionError(string $usedType, float $usedValue, string $newType, float $newValue): string
{
    if ($usedValue <= 0 || $newValue <= 0) {
        return 'Set both commissions: one for new cars and one for used and demo cars. SMG’s stock doesn’t carry commission.';
    }
    foreach ([[$usedType, $usedValue], [$newType, $newValue]] as [$t, $v]) {
        if ($t === 'percentage' && $v > 30) {
            return 'A percentage commission must be 30% or less.';
        }
    }
    return '';
}

/**
 * Dealerships the nightly job refreshes: SMG switched on (offline ones too, so their stock is current when they
 * go live), with their SMG branch and commissions.
 * @return list<array{dealer_id:int, company_name:string, client_id:?int, commission:array}>
 */
function sdSmgRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdSmgReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'smg'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id'    => (int) $d['id'],
        'company_name' => (string) $d['company_name'],
        'client_id'    => sdSmgDealerBranch((int) $d['id']),
        'commission'   => sdSmgDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read the stock, then refresh each dealership. Returns log lines; throws when nothing worked. */
function sdSmgNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdSmgReady()) {
        return ['SMG stock isn’t installed yet: run 0062 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/SmgImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdSmgCrawl($deadline - min(900, $budget * 0.4));   // the refreshes write a lot of cars: leave them time

    $status  = sdSmgStatus();
    $targets = sdSmgRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has SMG import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['client_id'] === null || $t['commission']['used'] === null || $t['commission']['new'] === null) {
            $lines[] = "{$name}: skipped. It needs one SMG import first (to pick its SMG branch and both commissions).";
            continue;
        }
        try {
            $r = (new SmgImporter())->sync($t['dealer_id'], (string) $t['client_id'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
                'new_commission_type'   => $t['commission']['new']['type'],
                'new_commission_value'  => $t['commission']['new']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed, %d not listed (no photos)%s.', $name,
                $r['imported'], $r['updated'], $r['marked_sold'], $r['failed'], $r['skipped'], $r['removed'] ? ", {$r['removed']} deleted (no photos)" : '') . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'smg', 'branch_id' => $t['client_id'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read in the last ' . SD_SMG_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT complete, listed AS found, pages_read FROM smg_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['found'] === 0 && (int) $last['pages_read'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read SMG’s site. Listings were left as they were.");
    }
    return $lines;
}
