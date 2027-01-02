<?php
/**
 * SalesDesk — BB Motor Group stock  (0060, brand importer "bb")
 *
 * BB Motor Group (bbgroup.co.za: Gauteng, Limpopo, the Free State and the Northern Cape) has no group-wide stock list.
 * Each of its ~75 dealership websites (bbsinoville.co.za, bbgwmmontana.co.za, …) has its own used-car section under
 * /used/, built on WordPress with the "Motors" listings theme. Their robots.txt allows the car pages. The sites refuse
 * requests without ordinary browser headers (Accept), so every request sends them, with SalesDesk's own name.
 *
 * Neighbouring sites belong to one BB branch (the Motors "branch" term, e.g. 6210 for the four Hatfield sites) and show
 * the same used cars. Decided with Sfiso, 10 Dec 2026 (docs/decisions/brand-importers.md, "BB Motor Group"): build it
 * now, every car labelled used, cars with no photos not listed, **one SalesDesk dealership per BB branch**, each with its
 * own business account and one commission, each car listed once, offline by default. How it reads the sites:
 *
 *   1. BB's dealership sites: the links on bbgroup.co.za/branches/ (one request each night), kept in bb_sites.
 *   2. Each site's used-car sitemap (/used/wp-sitemap-posts-listings-1.xml): every car with its last change date, into
 *      bb_listings, and the site's branch code (/used/wp-sitemap-taxonomies-branch-1.xml, once a week). A site without a
 *      used-car section (trucks, parts) answers 404 and is checked again weekly.
 *   3. One row per car in bb_stock (a car's address ends the same on every site), owned by the branch whose sites show
 *      it most (ties: the lowest branch code).
 *   4. Car pages that are new, changed or not read for SD_BB_RECHECK_DAYS, one at a time with a pause: price, the
 *      details list (body, mileage, fuel, year, gearbox, colour, M&M code, history, stock number, VIN), notes, photos.
 *
 * The page title holds make, model and variant in one ("FORD FIESTA 1.0 ECOBOOST AMBIENTE 2017"): the make is matched
 * against the vehicle names, the rest is split into model and variant on import. A car is gone when no BB site has
 * listed it for two complete reads. Guard: sdBbReady() (0060).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_BB_GROUP_SITE   = 'https://bbgroup.co.za';
const SD_BB_BRANCHES_URL = 'https://bbgroup.co.za/branches/';
const SD_BB_USER_AGENT   = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_BB_PAUSE_US     = 1_000_000;
const SD_BB_RECHECK_DAYS = 14;
const SD_BB_SITES_DAYS   = 7;            // re-read branch codes, and sites without a used-car section, this often
const SD_BB_MAX_ATTEMPTS = 5;
const SD_BB_GONE_AFTER   = 2;
const SD_BB_FRESH_HOURS  = 72;
const SD_BB_REF_PREFIX   = 'bb:';        // vehicle_imports.source_ref = 'bb:<branch code>'
/** Hosts linked from the branches page that aren't BB dealership sites. */
const SD_BB_NOT_SITES    = ['hyundai.co.za', 'www.hyundai.co.za', 'bbgroup.co.za', 'www.bbgroup.co.za', 'fonts.gstatic.com',
                            'www.elegantthemes.com', 'elegantthemes.com'];

/** The 0060 tables and the two commission columns exist. */
function sdBbReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('bb_sites', 'bb_listings', 'bb_stock', 'bb_crawls', 'bb_dealer_branches')
                && sdSchemaHas('dealer_importers', 'default_commission_value');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The BB dealership sites known so far ($refresh after adding sites). @return array<string,true> */
function sdBbKnownHosts(bool $refresh = false): array
{
    static $hosts = null;
    if ($hosts === null || $refresh) {
        $hosts = [];
        if (sdBbReady()) {
            foreach (Database::getInstance()->query("SELECT host FROM bb_sites")->fetchAll(PDO::FETCH_COLUMN) as $h) {
                $hosts[(string) $h] = true;
            }
        }
    }
    return $hosts;
}

/**
 * GET a page or sitemap on BB's sites: bbgroup.co.za, or a dealership site from its branches page. https only, no
 * redirects followed, never wp-admin or a basket address.
 * @return array{code:int, body:?string, error:string}
 */
function sdBbFetch(string $url, bool $xml = false): array
{
    $host = (string) parse_url($url, PHP_URL_HOST);
    $path = (string) parse_url($url, PHP_URL_PATH);
    $ok   = $host === 'bbgroup.co.za' || isset(sdBbKnownHosts()[$host]);
    if (!str_starts_with($url, 'https://') || !$ok || str_contains($path, '/wp-admin') || str_contains($url, 'add-to-cart')) {
        return ['code' => 0, 'body' => null, 'error' => 'Not a BB address SalesDesk reads.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 40,
        CURLOPT_USERAGENT      => SD_BB_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXFILESIZE    => 8 * 1024 * 1024,
        // Without an Accept header the sites' firewall answers "406 Not Acceptable".
        CURLOPT_HTTPHEADER     => [$xml ? 'Accept: application/xml,text/xml;q=0.9,*/*;q=0.8' : 'Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8',
                                   'Accept-Language: en-ZA,en;q=0.9'],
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

/** Plain text from a bit of HTML. */
function sdBbText(?string $html): string
{
    $t = html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace("/[ \t\x{00A0}]+/u", ' ', $t));
}

/** "https://bbsinoville.co.za/used/listings/ford-fiesta-1-0-ecoboost-ambiente-2017/" → "ford-fiesta-1-0-ecoboost-ambiente-2017". */
function sdBbCarKey(string $url): ?string
{
    if (!preg_match('~/used/listings/([a-z0-9][a-z0-9-]{2,158})/?$~i', (string) parse_url($url, PHP_URL_PATH), $m)) {
        return null;
    }
    return strtolower($m[1]);
}

/** The dealership sites linked from BB's branches page. @return list<string> hosts */
function sdBbParseBranchesPage(string $html): array
{
    $hosts = [];
    if (preg_match_all('~href="https?://([a-z0-9.-]+\.co\.za)(?:/[^"]*)?"~i', $html, $m)) {
        foreach ($m[1] as $h) {
            $h = strtolower($h);
            if (!in_array($h, SD_BB_NOT_SITES, true) && preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.co\.za$/', $h)) {
                $hosts[$h] = true;
            }
        }
    }
    return array_keys($hosts);
}

/** A sitemap's cars. @return list<array{url:string, key:string, mod:?string}> */
function sdBbParseSitemap(string $xml): array
{
    $out = [];
    if (preg_match_all('~<url>\s*<loc>([^<]+)</loc>(?:\s*<lastmod>([^<]+)</lastmod>)?~', $xml, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $url = html_entity_decode(trim($x[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
            $key = sdBbCarKey($url);
            if ($key === null) {
                continue;
            }
            $ts = isset($x[2]) ? strtotime(trim($x[2])) : false;
            $out[] = ['url' => mb_substr($url, 0, 500), 'key' => $key, 'mod' => $ts ? gmdate('Y-m-d H:i:s', $ts) : null];
        }
    }
    return $out;
}

/**
 * Split a car's title into make and the rest ("FORD FIESTA 1.0 ECOBOOST AMBIENTE 2017", "2021 – HAVAL H1 1.5 VVT"):
 * the year at either end goes, the make is the longest start (up to three words) the vehicle names know, else the
 * first word. @return array{make:?string, rest:string}
 */
function sdBbSplitTitle(string $title): array
{
    $t = trim((string) preg_replace('/\s+/u', ' ', $title));
    $t = trim((string) preg_replace('/^(19|20)\d\d\s*[–-]?\s*/u', '', $t));
    $t = trim((string) preg_replace('/\s+(19|20)\d\d$/u', '', $t));
    if ($t === '') {
        return ['make' => null, 'rest' => ''];
    }
    $words = explode(' ', $t);
    if (function_exists('sdVocabMatchMake') || is_file(__DIR__ . '/vehicle_vocab.php')) {
        require_once __DIR__ . '/vehicle_vocab.php';
        for ($n = min(3, count($words) - 1); $n >= 1; $n--) {
            $try = implode(' ', array_slice($words, 0, $n));
            if (sdVocabReady() && ($canon = sdVocabMatchMake($try)) !== null) {
                return ['make' => $canon, 'rest' => implode(' ', array_slice($words, $n))];
            }
        }
    }
    // Not in the vehicle names: short makes are initials ("GAC", "BAW"), others are title-cased ("Proton").
    $make = mb_strlen($words[0]) <= 3 ? mb_strtoupper($words[0]) : mb_convert_case(mb_strtolower($words[0]), MB_CASE_TITLE);
    return ['make' => $make, 'rest' => implode(' ', array_slice($words, 1))];
}

/**
 * Read a car page: title, price, the details list, notes and the gallery photos; the site's own name from the page title.
 * @return array{ok:bool, error:string, row:?array, site_name:?string}
 */
function sdBbParseCarPage(string $html): array
{
    $title = preg_match('~<h1[^>]*class="title"[^>]*>(.*?)</h1>~s', $html, $h1) ? sdBbText($h1[1]) : '';
    if ($title === '') {
        return ['ok' => false, 'error' => 'No car title on the page (the page layout may have changed).', 'row' => null, 'site_name' => null];
    }
    $siteName = null;
    if (preg_match('~<title>(.*?)</title>~s', $html, $tt)) {
        $parts = preg_split('/\s+[–-]\s+/u', sdBbText($tt[1])) ?: [];
        $siteName = count($parts) >= 2 ? mb_substr(trim((string) end($parts)), 0, 150) : null;
    }
    $specs = [];
    if (preg_match_all('~<span class="item-label">\s*(?:<i[^>]*></i>)?\s*(.*?)\s*</span>\s*(?:<span class="heading-font"[^>]*>\s*(.*?)\s*</span>)?\s*</li>~s', $html, $rows, PREG_SET_ORDER)) {
        foreach ($rows as $r) {
            $label = sdBbText($r[1]);
            if (preg_match('/^VIN:\s*(.+)$/i', $label, $vm)) {                // "VIN: WF0DX…" is all in the label
                $specs['vin'] ??= trim($vm[1]);
                continue;
            }
            $k = strtolower(rtrim($label, ': '));
            if ($k !== '' && isset($r[2])) {
                $specs[$k] ??= sdBbText($r[2]);
            }
        }
    }
    $price = null;
    if (preg_match('~class="price"[^>]*>\s*R\s*([\d ,.]+)~', $html, $pm)) {
        $price = (float) str_replace([',', ' '], '', $pm[1]);
    }
    $desc = null;
    if (preg_match('~motors-single-listing-description.*?<div class="post-content">(.*?)</div>~s', $html, $dm)) {
        $desc = sdBbText($dm[1]) ?: null;
    }
    $images = [];
    if (preg_match_all('~<a\s+href="(https://[^"]+/wp-content/uploads/[^"]+\.(?:jpe?g|png|webp))"[^>]*rel="stm-gallery-mosaic"~i', $html, $im)) {
        foreach ($im[1] as $u) {
            $u = html_entity_decode($u, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!in_array($u, $images, true)) {
                $images[] = $u;
            }
        }
    }
    $na   = static fn($v): ?string => ($v = trim((string) $v)) === '' || in_array(strtolower($v), ['n/a', 'na', '-', 'none'], true) ? null : $v;
    $num  = static fn($v): ?int => preg_match('/(\d[\d ,]*)/', (string) $v, $m) ? (int) str_replace([' ', ','], '', $m[1]) : null;
    $year = $num($specs['year'] ?? null);
    $km   = $num($specs['mileage'] ?? null);
    $vin  = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($specs['vin'] ?? '')));
    $split = sdBbSplitTitle($title);
    return ['ok' => true, 'error' => '', 'site_name' => $siteName, 'row' => [
        'title'           => mb_substr($title, 0, 255),
        'make'            => $split['make'] !== null ? mb_substr($split['make'], 0, 80) : null,
        'model'           => $split['rest'] !== '' ? mb_substr($split['rest'], 0, 150) : null,
        'year'            => $year !== null && $year >= 1950 && $year <= 2100 ? $year : null,
        'price'           => $price !== null && $price > 0 ? round($price, 2) : null,
        'mileage'         => $km !== null && $km < 3_000_000 ? $km : null,
        'colour'          => ($c = $na($specs['exterior color'] ?? $specs['exterior colour'] ?? null)) !== null ? mb_substr($c, 0, 80) : null,
        'fuel_type'       => ($f = $na($specs['fuel type'] ?? null)) !== null ? mb_substr($f, 0, 40) : null,
        'transmission'    => ($g = $na($specs['transmission'] ?? null)) !== null ? mb_substr($g, 0, 40) : null,
        'body_type'       => ($b = $na($specs['body'] ?? null)) !== null ? mb_substr($b, 0, 60) : null,
        'mm_code'         => ($mm = $na($specs['mm code'] ?? null)) !== null && preg_match('/^\d{5,10}$/', $mm) ? $mm : null,
        'stock_number'    => ($s = $na($specs['stock id'] ?? null)) !== null ? mb_substr($s, 0, 40) : null,
        'vin'             => strlen($vin) >= 11 && strlen($vin) <= 17 ? $vin : null,
        'service_history' => ($sh = $na($specs['history'] ?? $specs['service history'] ?? null)) !== null ? mb_substr($sh, 0, 60) : null,
        'description'     => $desc !== null ? mb_substr($desc, 0, 8000) : null,
        'image_urls'      => json_encode($images, JSON_UNESCAPED_SLASHES),
    ]];
}

/**
 * The nightly read until $deadline: the sites list (weekly), every site's used-car sitemap (and branch code, weekly),
 * one owner branch per car, then car pages. $fetch is injectable for tests (fn(string $url, bool $xml): array).
 * @return list<string> log lines
 */
function sdBbCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdBbFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO bb_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM bb_crawls WHERE id = {$crawlId}")->fetchColumn();
    $get = static function (string $url, bool $xml) use ($fetch): array {
        $res = $fetch($url, $xml);
        if ($res['body'] === null && !in_array($res['code'], [301, 302, 404, 410], true)) {
            usleep(5 * SD_BB_PAUSE_US);
            $res = $fetch($url, $xml);
        }
        return $res;
    };

    // ── 1. BB's dealership sites: the links on the branches page (one request; new sites are picked up the same night) ──
    $r = $get(SD_BB_BRANCHES_URL, false);
    $hosts = $r['body'] !== null ? sdBbParseBranchesPage($r['body']) : [];
    if ($hosts) {
        $ins = $pdo->prepare("INSERT IGNORE INTO bb_sites (host) VALUES (?)");
        foreach ($hosts as $h) {
            $ins->execute([$h]);
        }
        $lines[] = count($hosts) . ' BB dealership sites on the branches page.';
    } else {
        $lines[] = 'Couldn’t read BB’s branches page (' . ($r['error'] ?: 'no sites found') . '); using the sites already known.';
    }
    sdBbKnownHosts(true);
    // Sites without a used-car section (trucks, parts) are checked again weekly.
    $sites = $pdo->query("
        SELECT host, branch_code, has_used, branch_read_at FROM bb_sites
        WHERE has_used IS NULL OR has_used = 1 OR last_read_at IS NULL OR last_read_at < NOW() - INTERVAL " . SD_BB_SITES_DAYS . " DAY
        ORDER BY host
    ")->fetchAll();

    // ── 2. Each site's used-car sitemap (and its branch code) ──
    $upList = $pdo->prepare("
        INSERT INTO bb_listings (host, car_key, url, source_modified, last_seen_at, missed_reads, gone_at) VALUES (?, ?, ?, ?, NOW(), 0, NULL)
        ON DUPLICATE KEY UPDATE url = VALUES(url), source_modified = VALUES(source_modified), last_seen_at = NOW(), missed_reads = 0, gone_at = NULL
    ");
    $siteOk   = $pdo->prepare("UPDATE bb_sites SET has_used = 1, listed_cars = ?, last_read_at = NOW(), last_error = NULL WHERE host = ?");
    $siteNone = $pdo->prepare("UPDATE bb_sites SET has_used = 0, listed_cars = 0, last_read_at = NOW(), last_error = ? WHERE host = ?");
    $siteFail = $pdo->prepare("UPDATE bb_sites SET last_error = ? WHERE host = ?");
    $setCode  = $pdo->prepare("UPDATE bb_sites SET branch_code = ?, branch_read_at = NOW() WHERE host = ?");
    $readOk = $read404 = $readFail = 0;
    $okHosts = [];
    foreach ($sites as $s) {
        $h = (string) $s['host'];
        usleep(SD_BB_PAUSE_US);
        $r = $get("https://{$h}/used/wp-sitemap-posts-listings-1.xml", true);
        if ($r['body'] === null) {
            if (in_array($r['code'], [301, 302, 404, 410], true)) {
                $siteNone->execute([mb_substr("No used-car section (HTTP {$r['code']})", 0, 255), $h]);
                $read404++;
                $okHosts[] = $h;                               // nothing listed there: its old listings go
            } else {
                $siteFail->execute([mb_substr($r['error'], 0, 255), $h]);
                $readFail++;
            }
            continue;
        }
        if (!str_contains($r['body'], '<urlset')) {                // a maintenance or error page, not the car list
            $siteFail->execute(['The car list wasn’t a sitemap (the site may be down for maintenance).', $h]);
            $readFail++;
            continue;
        }
        $cars = sdBbParseSitemap($r['body']);
        foreach ($cars as $c) {
            $upList->execute([$h, $c['key'], $c['url'], $c['mod']]);
        }
        $siteOk->execute([count($cars), $h]);
        $okHosts[] = $h;
        $readOk++;
        if ($s['branch_code'] === null || $s['branch_read_at'] === null || strtotime((string) $s['branch_read_at']) < time() - SD_BB_SITES_DAYS * 86400) {
            usleep(SD_BB_PAUSE_US);
            $b = $get("https://{$h}/used/wp-sitemap-taxonomies-branch-1.xml", true);
            if ($b['body'] !== null && preg_match('~term=(\d{2,9})~', $b['body'], $bm)) {
                $setCode->execute([(int) $bm[1], $h]);
            }
        }
    }
    // A site that fails keeps its cars (its listings aren't counted as missing), so one or two broken sites (one answered
    // "500" for weeks in Dec 2026) don't hold up the rest. More than a tenth failing looks like our side: not complete.
    $complete = $readOk > 0 && $readFail * 10 <= $readOk + $read404;
    $lines[] = "Read {$readOk} BB site(s) with used cars" . ($read404 ? ", {$read404} without a used-car section" : '')
             . ($readFail ? ", {$readFail} failed (their cars are left as they were)" : '') . '.';

    // ── 3. Listings that left (only on sites read this run); cars no BB site lists any more ──
    $gone = 0;
    if ($okHosts) {
        $ph = implode(',', array_fill(0, count($okHosts), '?'));
        $pdo->prepare("UPDATE bb_listings SET missed_reads = LEAST(missed_reads + 1, 99) WHERE gone_at IS NULL AND last_seen_at < ? AND host IN ({$ph})")
            ->execute(array_merge([$started], $okHosts));
        $pdo->prepare("UPDATE bb_listings SET gone_at = NOW() WHERE gone_at IS NULL AND missed_reads >= ?")->execute([SD_BB_GONE_AFTER]);
    }

    // ── 4. One row per car, owned by the branch whose sites show it most ──
    $owners = $pdo->query("
        SELECT l.car_key, s.branch_code, COUNT(*) AS n, MAX(l.url) AS url, MAX(l.source_modified) AS modified
        FROM bb_listings l JOIN bb_sites s ON s.host = l.host
        WHERE l.gone_at IS NULL AND s.branch_code IS NOT NULL
        GROUP BY l.car_key, s.branch_code
        ORDER BY l.car_key, n DESC, s.branch_code
    ")->fetchAll();
    $upStock = $pdo->prepare("
        INSERT INTO bb_stock (car_key, branch_code, url, source_modified, first_seen_at, gone_at) VALUES (?, ?, ?, ?, NOW(), NULL)
        ON DUPLICATE KEY UPDATE branch_code = VALUES(branch_code), url = VALUES(url), source_modified = VALUES(source_modified), gone_at = NULL
    ");
    $seen = [];
    $modified = [];
    foreach ($owners as $o) {
        $k = (string) $o['car_key'];
        $modified[$k] = max($modified[$k] ?? '', (string) $o['modified']);
        if (isset($seen[$k])) {
            continue;                                          // the first row is the owner (most sites, lowest code)
        }
        $seen[$k] = [(int) $o['branch_code'], (string) $o['url']];
    }
    foreach ($seen as $k => [$code, $url]) {
        $upStock->execute([$k, $code, $url, ($modified[$k] ?? '') !== '' ? $modified[$k] : null]);
    }
    if ($complete && $seen) {
        $g = $pdo->prepare("UPDATE bb_stock SET gone_at = NOW() WHERE gone_at IS NULL AND first_seen_at < ? AND car_key NOT IN (
            SELECT car_key FROM bb_listings WHERE gone_at IS NULL)");
        $g->execute([$started]);
        $gone = $g->rowCount();
    }
    $nc = $pdo->prepare("SELECT COUNT(*) FROM bb_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();
    $lines[] = count($seen) . " different cars listed ({$newCars} new); " . ($complete ? "{$gone} gone from BB’s sites." : 'nothing marked gone, because too many sites couldn’t be read.');

    // ── 5. Car pages: new ones first, then changed ones, then any not read for SD_BB_RECHECK_DAYS ──
    $q = $pdo->prepare("
        SELECT car_key, url FROM bb_stock
        WHERE gone_at IS NULL AND detail_attempts < ?
          AND (detail_fetched_at IS NULL
               OR (source_modified IS NOT NULL AND (detail_modified IS NULL OR source_modified > detail_modified))
               OR detail_fetched_at < NOW() - INTERVAL " . SD_BB_RECHECK_DAYS . " DAY)
        ORDER BY detail_fetched_at IS NOT NULL, detail_fetched_at, first_seen_at
        LIMIT 5000
    ");
    $q->execute([SD_BB_MAX_ATTEMPTS]);
    $cols = ['title', 'make', 'model', 'year', 'price', 'mileage', 'colour', 'fuel_type', 'transmission', 'body_type', 'mm_code',
             'stock_number', 'vin', 'service_history', 'description', 'image_urls'];
    $save = $pdo->prepare("
        UPDATE bb_stock SET " . implode(', ', array_map(static fn($c) => "`{$c}` = ?", $cols)) . ",
               detail_fetched_at = NOW(), detail_modified = source_modified, detail_attempts = 0, detail_error = NULL
        WHERE car_key = ?
    ");
    $fail     = $pdo->prepare("UPDATE bb_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE car_key = ?");
    $siteName = $pdo->prepare("UPDATE bb_sites SET name = ? WHERE host = ? AND (name IS NULL OR name <> ?)");
    $readPages = $failedPages = 0;
    foreach ($q->fetchAll() as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_BB_PAUSE_US);
        $res = $get((string) $row['url'], false);
        if ($res['body'] === null) {
            $fail->execute([mb_substr('Car page answered ' . ($res['code'] ? "HTTP {$res['code']}" : $res['error']), 0, 255), $row['car_key']]);
            $failedPages++;
            continue;
        }
        $p = sdBbParseCarPage($res['body']);
        if (!$p['ok']) {
            $fail->execute([$p['error'], $row['car_key']]);
            $failedPages++;
            continue;
        }
        $save->execute(array_merge(array_map(static fn($c) => $p['row'][$c], $cols), [$row['car_key']]));
        if ($p['site_name'] !== null) {
            $host = (string) parse_url((string) $row['url'], PHP_URL_HOST);
            $siteName->execute([$p['site_name'], $host, $p['site_name']]);
        }
        $readPages++;
    }
    $left = (int) $pdo->query("SELECT COUNT(*) FROM bb_stock WHERE gone_at IS NULL AND detail_fetched_at IS NULL AND detail_attempts < " . SD_BB_MAX_ATTEMPTS)->fetchColumn();
    $lines[] = "Read {$readPages} car page(s)" . ($failedPages ? ", {$failedPages} failed (retried next run)" : '') . ($left > 0 ? ", {$left} never read yet (carried over)." : '.');

    $pdo->prepare("
        UPDATE bb_crawls SET finished_at = NOW(), complete = ?, sites_read = ?, sites_failed = ?, listed = ?, new_cars = ?, gone_cars = ?,
               pages_read = ?, pages_failed = ?, pages_left = ?, note = ? WHERE id = ?
    ")->execute([$complete ? 1 : 0, $readOk, $readFail, count($seen), $newCars, $gone, $readPages, $failedPages, $left,
                 mb_substr(implode(' ', $lines), 0, 500), $crawlId]);
    $pdo->exec("DELETE FROM bb_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/** SQL condition for rows that can be imported: page read, a branch, still on BB's sites. */
function sdBbImportableSql(string $alias = ''): string
{
    $a = $alias !== '' ? $alias . '.' : '';
    return "{$a}gone_at IS NULL AND {$a}detail_fetched_at IS NOT NULL AND {$a}branch_code IS NOT NULL";
}

/** The BB sites of each branch, by name: [branch code => list<array{host:string, name:?string}>]. */
function sdBbBranchSites(): array
{
    static $memo = null;                                               // once per request (the importer asks per car)
    if ($memo !== null) {
        return $memo;
    }
    if (!sdBbReady()) {
        return [];
    }
    $out = [];
    foreach (Database::getInstance()->query("SELECT host, name, branch_code FROM bb_sites WHERE branch_code IS NOT NULL AND has_used = 1 ORDER BY name, host")->fetchAll() as $s) {
        $out[(int) $s['branch_code']][] = ['host' => (string) $s['host'], 'name' => $s['name'] !== null ? (string) $s['name'] : null];
    }
    return $memo = $out;
}

/**
 * A name for a BB branch from its sites' names: "BB" and the words at least half of them share (car makes left out),
 * e.g. "BB GAC Motor Hatfield", "BB Hatfield Mahindra", "BB Hatfield Renault" → "BB Hatfield". Else the first site's name.
 */
function sdBbBranchSuggestedName(array $sites): string
{
    $names = array_values(array_filter(array_map(static fn($s) => $s['name'] ?? null, $sites)));
    if (!$names) {
        return (string) ($sites[0]['host'] ?? 'BB branch');           // no car page read there yet: the site's address
    }
    if (count($names) === 1) {
        return mb_substr($names[0], 0, 120);
    }
    require_once __DIR__ . '/vehicle_vocab.php';
    $count = [];
    $order = [];
    foreach ($names as $n) {
        foreach (array_unique(array_map('mb_strtolower', preg_split('/\s+/', trim($n)) ?: [])) as $w) {
            $count[$w] = ($count[$w] ?? 0) + 1;
            $order[$w] ??= count($order);
        }
    }
    $keep = [];
    foreach ($count as $w => $c) {
        if ($w === 'bb' || $c < count($names) / 2 || in_array($w, ['motor', 'motors', 'auto', '&', 'and', '-', '–'], true)
            || (sdVocabReady() && sdVocabMatchMake($w) !== null)) {
            continue;
        }
        $keep[$order[$w]] = mb_convert_case($w, MB_CASE_TITLE);
    }
    ksort($keep);
    return $keep ? mb_substr('BB ' . implode(' ', $keep), 0, 120) : mb_substr($names[0], 0, 120);
}

/**
 * A name for every BB branch, unique: the suggested name, with the makes its sites sell added when two branches share
 * it ("BB Hatfield (Nissan, BYD)" and "BB Hatfield (GAC, Renault, Suzuki)": both are Hatfield, 10 Dec 2026).
 * @return array<int,string>
 */
function sdBbBranchLabels(): array
{
    static $memo = null;
    if ($memo !== null) {
        return $memo;
    }
    require_once __DIR__ . '/vehicle_vocab.php';
    $names = [];
    foreach (sdBbBranchSites() as $code => $sites) {
        $names[(int) $code] = sdBbBranchSuggestedName($sites);
    }
    $counts = array_count_values($names);
    foreach ($names as $code => $name) {
        if ($counts[$name] < 2) {
            continue;
        }
        // The words of its sites' names that aren't in the shared name: mostly the makes ("GAC", "Renault", "Suzuki").
        $skip  = array_merge(array_map('mb_strtolower', preg_split('/\s+/u', $name) ?: []),
                             ['bb', 'motor', 'motors', 'auto', 'used', '&', 'and', '-', '–']);
        $makes = [];
        foreach (sdBbBranchSites()[$code] as $site) {
            foreach (preg_split('/\s+/u', (string) ($site['name'] ?? '')) ?: [] as $w) {
                if ($w === '' || in_array(mb_strtolower($w), $skip, true)) {
                    continue;
                }
                $canon = sdVocabReady() ? (sdVocabMatchMake($w) ?? $w) : $w;
                if (!in_array($canon, $makes, true)) {
                    $makes[] = $canon;
                }
            }
        }
        $names[$code] = mb_substr($name . ($makes ? ' (' . implode(', ', $makes) . ')' : ' ' . $code), 0, 120);
    }
    $counts = array_count_values($names);
    foreach ($names as $code => $name) {
        if ($counts[$name] > 1) {
            $names[$code] = mb_substr($name, 0, 110) . ' ' . $code;   // still the same: the branch code tells them apart
        }
    }
    return $memo = $names;
}

/**
 * BB's branches with at least one car read so far.
 * @return list<array{branch_code:int, name:string, sites:list<array>, cars:int, new:int, used:int, demo:int, province:?string}>
 */
function sdBbBranches(): array
{
    if (!sdBbReady()) {
        return [];
    }
    $sites = sdBbBranchSites();
    $rows = Database::getInstance()->query("
        SELECT branch_code, COUNT(*) AS cars FROM bb_stock WHERE " . sdBbImportableSql() . " GROUP BY branch_code
    ")->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = [];
    foreach ($rows as $code => $cars) {
        $s = $sites[(int) $code] ?? [];
        $out[] = ['branch_code' => (int) $code, 'name' => sdBbBranchLabels()[(int) $code] ?? sdBbBranchSuggestedName($s), 'sites' => $s, 'cars' => (int) $cars,
                  'new' => 0, 'used' => (int) $cars, 'demo' => 0, 'province' => null,
                  'street' => null, 'suburb' => null, 'city' => null, 'postal_code' => null];
    }
    usort($out, static fn($a, $b) => strcmp($a['name'], $b['name']));
    return $out;
}

/** Names for BB branch codes. @return array<int,string> */
function sdBbBranchNames(array $codes): array
{
    $codes = array_values(array_unique(array_filter(array_map('intval', $codes), static fn($i) => $i > 0)));
    if (!$codes || !sdBbReady()) {
        return [];
    }
    $labels = sdBbBranchLabels();
    $out = [];
    foreach ($codes as $c) {
        $out[$c] = $labels[$c] ?? 'BB branch ' . $c;
    }
    return $out;
}

/**
 * How far the copy has got.
 * @return array{ready:bool, last_run:?array, last_complete:?string, fresh:bool, listed:int, read:int, waiting:int, cars:int, new:int, used:int, demo:int, sites:int}
 */
function sdBbStatus(): array
{
    $out = ['ready' => sdBbReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'listed' => 0, 'read' => 0, 'waiting' => 0, 'cars' => 0, 'new' => 0, 'used' => 0, 'demo' => 0, 'sites' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM bb_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM bb_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_BB_FRESH_HOURS * 3600;
    $c = $pdo->query("SELECT COUNT(*) AS l, SUM(detail_fetched_at IS NOT NULL) AS r, SUM(detail_fetched_at IS NULL) AS w FROM bb_stock WHERE gone_at IS NULL")->fetch();
    $out['listed']  = (int) ($c['l'] ?? 0);
    $out['read']    = (int) ($c['r'] ?? 0);
    $out['waiting'] = (int) ($c['w'] ?? 0);
    $out['cars']    = (int) $pdo->query("SELECT COUNT(*) FROM bb_stock WHERE " . sdBbImportableSql())->fetchColumn();
    $out['used']    = $out['cars'];
    $out['sites']   = (int) $pdo->query("SELECT COUNT(*) FROM bb_sites WHERE has_used = 1")->fetchColumn();
    return $out;
}

/** The BB branch a SalesDesk dealership lists, or null. */
function sdBbDealerBranch(int $dealerId): ?int
{
    if (!sdBbReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT branch_code FROM bb_dealer_branches WHERE dealer_id = ?");
    $s->execute([$dealerId]);
    $id = $s->fetchColumn();
    return $id !== false ? (int) $id : null;
}

/** Another SalesDesk dealership already listing this BB branch (BB import still on). One each way. */
function sdBbBranchClaimedBy(int $code, int $exceptDealerId): ?array
{
    if (!sdBbReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name FROM bb_dealer_branches bb
        JOIN dealers d ON d.id = bb.dealer_id
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'bb'
        WHERE bb.branch_code = ? AND bb.dealer_id <> ? LIMIT 1
    ");
    $s->execute([$code, $exceptDealerId]);
    $r = $s->fetch();
    return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
}

/** Record which BB branch a SalesDesk dealership lists (replacing its previous one). Audited when it changes. */
function sdBbLinkBranch(int $dealerId, int $code, ?int $actorId): void
{
    if (!sdBbReady() || $code <= 0) {
        return;
    }
    $before = sdBbDealerBranch($dealerId);
    if ($before === $code) {
        return;
    }
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM bb_dealer_branches WHERE dealer_id = ? OR branch_code = ?")->execute([$dealerId, $code]);
    $pdo->prepare("INSERT INTO bb_dealer_branches (branch_code, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())")
        ->execute([$code, $dealerId, $actorId]);
    writeAuditLog('dealer.bb_branch', 'dealer', $dealerId, ['branch_code' => $before],
        ['branch_code' => $code, 'name' => sdBbBranchNames([$code])[$code] ?? null], $actorId);
}

/**
 * A dealership's BB commission. Every BB car is used, so there's one (stored in the importer's used-car columns);
 * 'new' is always null and kept only so callers read it like the other brand importers.
 * @return array{used:?array{type:string, value:float}, new:null}
 */
function sdBbDealerCommission(int $dealerId): array
{
    $out = ['used' => null, 'new' => null];
    if (!sdBbReady()) {
        return $out;
    }
    $s = Database::getInstance()->prepare("
        SELECT default_commission_type, default_commission_value FROM dealer_importers WHERE dealer_id = ? AND importer_key = 'bb'
    ");
    $s->execute([$dealerId]);
    if (($r = $s->fetch()) && (float) $r['default_commission_value'] > 0) {
        $out['used'] = ['type' => (string) $r['default_commission_type'], 'value' => (float) $r['default_commission_value']];
    }
    return $out;
}

function sdBbSetDealerCommission(int $dealerId, string $type, float $value): void
{
    if (!sdBbReady() || $value <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers SET default_commission_type = ?, default_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'bb'
    ")->execute([$type === 'percentage' ? 'percentage' : 'fixed', round($value, 2), $dealerId]);
}

/** @return string '' if fine, else the message to show. */
function sdBbCommissionError(string $type, float $value): string
{
    if ($value <= 0) {
        return 'Set the commission for this dealership’s cars. BB’s sites don’t carry commission.';
    }
    if ($type === 'percentage' && $value > 30) {
        return 'A percentage commission must be 30% or less.';
    }
    return '';
}

/** @return list<array{dealer_id:int, company_name:string, code:?int, commission:array}> */
function sdBbRefreshTargets(): array
{
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady() || !sdBbReady()) {
        return [];
    }
    $dealers = Database::getInstance()->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'bb'
        ORDER BY d.id
    ")->fetchAll();
    return array_map(static fn($d) => [
        'dealer_id' => (int) $d['id'], 'company_name' => (string) $d['company_name'],
        'code' => sdBbDealerBranch((int) $d['id']), 'commission' => sdBbDealerCommission((int) $d['id']),
    ], $dealers);
}

/** The scheduled job: read BB's sites, then refresh each dealership. Throws when nothing worked. */
function sdBbNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdBbReady()) {
        return ['BB stock isn’t installed yet: run 0060 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/BbImporter.php';
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    $lines    = sdBbCrawl($deadline - min(900, $budget * 0.3));

    $status  = sdBbStatus();
    $targets = sdBbRefreshTargets();
    $failed  = 0;
    if (!$targets) {
        $lines[] = 'No dealership has BB import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if ($t['code'] === null || $t['commission']['used'] === null) {
            $lines[] = "{$name}: skipped. It needs its BB branch and its commission (Import page, or Admin → BB dealerships).";
            continue;
        }
        try {
            $r = (new BbImporter())->sync($t['dealer_id'], (string) $t['code'], [
                'initiated_by'          => null,
                'used_commission_type'  => $t['commission']['used']['type'],
                'used_commission_value' => $t['commission']['used']['value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed, %d not listed (no photos)%s.', $name,
                $r['imported'], $r['updated'], $r['marked_sold'], $r['failed'], $r['skipped'], $r['removed'] ? ", {$r['removed']} deleted (no photos)" : '') . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'bb', 'branch_code' => $t['code'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete read of BB’s sites in the last ' . SD_BB_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    $last = Database::getInstance()->query("SELECT sites_read, pages_read FROM bb_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && (int) $last['sites_read'] === 0 && (int) $last['pages_read'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn’t read BB’s sites. Listings were left as they were.");
    }
    return $lines;
}
