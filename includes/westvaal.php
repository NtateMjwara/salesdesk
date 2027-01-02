<?php
/**
 * SalesDesk — Westvaal Motor Group stock  (0030, brand importer "westvaal")
 *
 * Every Westvaal branch (~40) shares one website, www.westvaal.co.za. Its stock pages list the whole group's cars
 * and don't say which branch each car is at; only a car's own page does. So (decided with Sfiso, 29 Nov 2026:
 * public pages only, used + demo stock):
 *
 *   1. One nightly job (cron/westvaal-nightly.php, "westvaal_nightly" in Admin → Scheduled jobs) keeps a single
 *      copy of the group's stock in westvaal_stock: it reads every used and demo stock-list page (about 40 pages),
 *      then reads the car pages it hasn't read yet (and each one again after a week) to learn the branch, photos
 *      and features. The first run reads about 900 car pages (roughly 20 minutes); after that, only new cars.
 *      Cars that leave the site are marked gone (only after a crawl that read every stock-list page).
 *   2. A dealership with Westvaal import switched on picks its branch on /app/dealer/import-westvaal (or a verified
 *      exec on /app/exec/import-westvaal) and imports from that copy instantly (WestvaalImporter).
 *   3. The same nightly job then refreshes every dealership that has imported: new cars added, prices updated,
 *      cars gone from the site marked sold. Settings come from the dealership's branches (westvaal_dealer_branches,
 *      0045; before it, its last import) and the commission on its newest Westvaal car, like the weekly Motus job.
 *
 * One dealership per town (4 Dec 2026): Westvaal's site lists each franchise department as its own branch
 * ("Hyundai Westvaal Secunda", "Isuzu Westvaal Secunda"). On SalesDesk they're one dealership, "Westvaal Secunda",
 * holding several branches (0045). Admin → Westvaal branches merges existing ones by town.
 *
 * Polite crawling: one request at a time, a pause between requests, an honest user agent, and only addresses
 * robots.txt allows (stock lists and car pages; never their search service or API).
 *
 * Guard: sdWestvaalReady() (the 0030 tables). Before 0030 the import page explains what to run, and the job
 * does nothing.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/importers/WestvaalPageParser.php';

const SD_WESTVAAL_USER_AGENT     = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';
const SD_WESTVAAL_PAUSE_US       = 1_000_000;  // between requests to the Westvaal site
const SD_WESTVAAL_MAX_LIST_PAGES = 80;         // per stock list (used had 30 pages on 29 Nov 2026)
const SD_WESTVAAL_RECHECK_DAYS   = 7;          // re-read a car's own page after this long
const SD_WESTVAAL_MAX_ATTEMPTS   = 5;          // car pages that keep failing are left alone after this
const SD_WESTVAAL_FRESH_HOURS    = 72;         // a dealership import only marks cars sold if the copy is this fresh
const SD_WESTVAAL_REF_PREFIX     = 'westvaal:'; // vehicle_imports.source_ref = 'westvaal:<branch id>[,<branch id>…]'
const SD_WESTVAAL_MAX_BRANCHES   = 12;         // branches one dealership can hold (Westvaal's biggest town has 4)

/** The 0030 tables exist. */
/** westvaal_stock has its branch_address column (added to 0030 on 30 Nov 2026; re-run 0030 to add it). */
function sdWestvaalHasAddresses(): bool
{
    static $has = null;
    if ($has === null) {
        try {
            $has = sdSchemaHas('westvaal_stock', 'branch_address');
        } catch (Throwable) {
            $has = false;
        }
    }
    return $has;
}

function sdWestvaalReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('westvaal_stock', 'westvaal_crawls');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * GET a page on the Westvaal site. Only www.westvaal.co.za over https, so nothing else can be reached through this.
 * @return array{code:int, body:?string, error:string}
 */
function sdWestvaalFetch(string $url): array
{
    if (!str_starts_with($url, WestvaalPageParser::SITE . '/')) {
        return ['code' => 0, 'body' => null, 'error' => 'Not a Westvaal address.'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_USERAGENT      => SD_WESTVAAL_USER_AGENT,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_ENCODING       => '',
        CURLOPT_MAXFILESIZE    => 6 * 1024 * 1024,
        CURLOPT_HTTPHEADER     => ['Accept: text/html,application/xhtml+xml', 'Accept-Language: en-ZA,en;q=0.9'],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if (is_string($body) && strncmp($body, "\x1f\x8b", 2) === 0) {
        $body = @gzdecode($body) ?: $body;
    }
    if (!is_string($body) || $err !== '' || $code < 200 || $code >= 300) {
        return ['code' => $code, 'body' => null, 'error' => $err !== '' ? $err : "HTTP {$code}"];
    }
    return ['code' => $code, 'body' => $body, 'error' => ''];
}

/**
 * The crawl: stock lists first, then car pages until $deadline. Safe to stop at any point; the next run carries on.
 * $fetch is injectable for tests. @return list<string> log lines
 */
function sdWestvaalCrawl(float $deadline, ?callable $fetch = null): array
{
    $fetch ??= 'sdWestvaalFetch';
    $pdo   = Database::getInstance();
    $lines = [];

    $pdo->exec("INSERT INTO westvaal_crawls (started_at) VALUES (NOW())");
    $crawlId = (int) $pdo->lastInsertId();
    $started = (string) $pdo->query("SELECT started_at FROM westvaal_crawls WHERE id = {$crawlId}")->fetchColumn();

    // ── 1. Stock lists ──
    $upsert = $pdo->prepare("
        INSERT INTO westvaal_stock
            (stock_id, listing, url, name, make, model, variant, year, price, mileage, colour, fuel_type,
             transmission, engine_cc, doors, description, first_seen_at, last_seen_at, gone_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NULL)
        ON DUPLICATE KEY UPDATE
            listing = VALUES(listing), url = VALUES(url), name = VALUES(name),
            make = COALESCE(VALUES(make), make), model = COALESCE(VALUES(model), model),
            variant = COALESCE(variant, VALUES(variant)), year = COALESCE(VALUES(year), year),
            price = COALESCE(VALUES(price), price), mileage = COALESCE(VALUES(mileage), mileage),
            colour = COALESCE(colour, VALUES(colour)), fuel_type = COALESCE(VALUES(fuel_type), fuel_type),
            transmission = COALESCE(VALUES(transmission), transmission),
            engine_cc = COALESCE(VALUES(engine_cc), engine_cc), doors = COALESCE(doors, VALUES(doors)),
            description = COALESCE(VALUES(description), description),
            last_seen_at = NOW(), gone_at = NULL
    ");
    $found    = ['used' => 0, 'demo' => 0];
    $newCars  = 0;
    $complete = true;
    $first    = true;
    foreach (WestvaalPageParser::LISTINGS as $listing => $path) {
        $seen = [];
        $listDone = false;
        for ($p = 1; $p <= SD_WESTVAAL_MAX_LIST_PAGES; $p++) {
            if (microtime(true) >= $deadline) {
                $lines[] = "Out of time while reading the {$listing} stock list (page {$p}).";
                break;
            }
            if (!$first) {
                usleep(SD_WESTVAAL_PAUSE_US);
            }
            $first = false;
            $url = WestvaalPageParser::SITE . $path . ($p > 1 ? '?page=' . $p : '');
            $res = $fetch($url);
            if ($res['body'] === null && !($p > 1 && $res['code'] === 404)) {   // one retry, a little later
                usleep(5 * SD_WESTVAAL_PAUSE_US);
                $res = $fetch($url);
            }
            if ($res['body'] === null && $p > 1 && $res['code'] === 404) {
                $listDone = true;                             // past the last page
                break;
            }
            if ($res['body'] === null) {
                $lines[] = "Couldn't read {$url} ({$res['error']}). The {$listing} list is incomplete this run.";
                break;
            }
            $rows  = WestvaalPageParser::parseListing($res['body'], $listing);
            $fresh = array_filter($rows, static fn($r) => !isset($seen[$r['stock_id']]));
            if ($fresh === []) {                              // past the last page (empty, or the site repeats one)
                $listDone = true;
                break;
            }
            foreach ($fresh as $r) {
                $seen[$r['stock_id']] = true;
                $upsert->execute([
                    $r['stock_id'], $listing, $r['url'], $r['name'], $r['make'], $r['model'], $r['variant'],
                    $r['year'], $r['price'], $r['mileage'], $r['colour'], $r['fuel_type'], $r['transmission'],
                    $r['engine_cc'], $r['doors'], $r['description'],
                ]);
            }
        }
        $found[$listing] = count($seen);
        $complete = $complete && $listDone;
        $lines[] = sprintf('%s stock list: %d cars on %d page(s)%s.', ucfirst($listing), count($seen),
            max(0, $p - 1), $listDone ? '' : ' (incomplete)');
    }

    $nc = $pdo->prepare("SELECT COUNT(*) FROM westvaal_stock WHERE first_seen_at >= ?");
    $nc->execute([$started]);
    $newCars = (int) $nc->fetchColumn();

    // ── 2. Cars that left the site ──
    $gone   = 0;
    $active = (int) $pdo->query("SELECT COUNT(*) FROM westvaal_stock WHERE gone_at IS NULL")->fetchColumn();
    $total  = $found['used'] + $found['demo'];
    if ($complete && $total > 0 && $total >= 0.5 * $active) {
        $g = $pdo->prepare("UPDATE westvaal_stock SET gone_at = NOW() WHERE gone_at IS NULL AND last_seen_at < ?");
        $g->execute([$started]);
        $gone = $g->rowCount();
        $lines[] = "{$newCars} new car(s) on the site, {$gone} gone from it.";
    } elseif ($complete) {
        $complete = false;
        $lines[] = "Found only {$total} cars against {$active} last time, so nothing was marked gone this run "
                 . '(the site may have changed). Check the Westvaal stock pages if this repeats.';
    } else {
        $lines[] = "{$newCars} new car(s). Nothing marked gone, because the stock lists weren't read in full.";
    }

    // ── 3. Car pages (branch, photos, features) ──
    $todo = $pdo->prepare("
        SELECT stock_id, url FROM westvaal_stock
        WHERE gone_at IS NULL AND detail_attempts < ?
          AND (detail_fetched_at IS NULL OR detail_fetched_at < NOW() - INTERVAL " . SD_WESTVAAL_RECHECK_DAYS . " DAY)
        ORDER BY detail_fetched_at IS NOT NULL, detail_fetched_at, first_seen_at
        LIMIT 3000
    ");
    $todo->execute([SD_WESTVAAL_MAX_ATTEMPTS]);
    $queue  = $todo->fetchAll();
    $read   = 0;
    $failed = 0;
    $closed = 0;   // car pages that answered "gone"

    $save = $pdo->prepare("
        UPDATE westvaal_stock SET
            branch_hash = ?, branch_name = COALESCE(?, branch_name),
            make = COALESCE(?, make), model = COALESCE(?, model), variant = COALESCE(?, variant),
            year = COALESCE(year, ?), price = COALESCE(price, ?), mileage = COALESCE(?, mileage),
            colour = COALESCE(?, colour), fuel_type = COALESCE(?, fuel_type), transmission = COALESCE(?, transmission),
            body_type = COALESCE(?, body_type), engine_cc = COALESCE(?, engine_cc), doors = COALESCE(?, doors),
            description = COALESCE(?, description),
            features = ?, image_urls = IF(? = '[]', image_urls, ?),
            detail_fetched_at = NOW(), detail_attempts = 0, detail_error = NULL
        WHERE stock_id = ?
    ");
    $saveAddr = sdWestvaalHasAddresses()
        ? $pdo->prepare("UPDATE westvaal_stock SET branch_address = ? WHERE stock_id = ?")
        : null;
    $fail = $pdo->prepare("
        UPDATE westvaal_stock SET detail_attempts = detail_attempts + 1, detail_error = ? WHERE stock_id = ?
    ");
    // A car page that answers "not found" (or redirects away) is gone, unless this run's stock lists still showed it.
    $goneOne = $pdo->prepare("
        UPDATE westvaal_stock SET gone_at = NOW(), detail_error = ? WHERE stock_id = ? AND last_seen_at < ?
    ");
    foreach ($queue as $row) {
        if (microtime(true) >= $deadline) {
            break;
        }
        usleep(SD_WESTVAAL_PAUSE_US);
        $res = $fetch((string) $row['url']);
        if ($res['body'] === null) {
            if (in_array($res['code'], [404, 410], true) || ($res['code'] >= 300 && $res['code'] < 400)) {
                $goneOne->execute(["Car page answered HTTP {$res['code']}", $row['stock_id'], $started]);
                if ($goneOne->rowCount() > 0) {
                    $closed++;
                    continue;
                }
                $fail->execute(["Car page answered HTTP {$res['code']}", $row['stock_id']]);
                $failed++;
            } else {
                $fail->execute([mb_substr($res['error'], 0, 255), $row['stock_id']]);
                $failed++;
            }
            continue;
        }
        $d = WestvaalPageParser::parseDetail($res['body'], (string) $row['url']);
        if (!$d['ok'] || $d['branch_hash'] === null || ($d['stock_id'] !== null && $d['stock_id'] !== $row['stock_id'])) {
            $fail->execute(['The car page had no branch on it (the page layout may have changed).', $row['stock_id']]);
            $failed++;
            continue;
        }
        $images = json_encode(array_values($d['image_urls']));
        $save->execute([
            $d['branch_hash'], $d['branch_name'], $d['make'], $d['model'], $d['variant'], $d['year'], $d['price'],
            $d['mileage'], $d['colour'], $d['fuel_type'], $d['transmission'], $d['body_type'], $d['engine_cc'],
            $d['doors'], $d['description'], json_encode(array_values($d['features'])), $images, $images,
            $row['stock_id'],
        ]);
        if ($saveAddr !== null && $d['branch_address'] !== null) {
            $saveAddr->execute([json_encode($d['branch_address'], JSON_UNESCAPED_UNICODE), $row['stock_id']]);
        }
        $read++;
    }
    $gone += $closed;
    $left  = max(0, count($queue) - $read - $failed - $closed);
    $lines[] = "Read {$read} car page(s)" . ($closed ? ", {$closed} no longer on the site" : '')
             . ($failed ? ", {$failed} failed (retried next run)" : '')
             . ($left > 0 ? ", {$left} still to read (carried over)." : '.');

    $pdo->prepare("
        UPDATE westvaal_crawls SET finished_at = NOW(), complete = ?, used_found = ?, demo_found = ?, new_cars = ?,
               gone_cars = ?, pages_read = ?, pages_failed = ?, note = ?
        WHERE id = ?
    ")->execute([$complete ? 1 : 0, $found['used'], $found['demo'], $newCars, $gone, $read, $failed,
                 mb_substr(implode(' ', $lines), 0, 500), $crawlId]);

    // Keep the crawl log short: a year of nightly runs is plenty.
    $pdo->exec("DELETE FROM westvaal_crawls WHERE started_at < NOW() - INTERVAL 400 DAY");
    return $lines;
}

/**
 * Branches in the copy, by name. @return list<array{hash:string, name:string, cars:int}>
 */
function sdWestvaalBranches(): array
{
    if (!sdWestvaalReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("
        SELECT branch_hash, MAX(branch_name) AS branch_name, COUNT(*) AS cars
        FROM westvaal_stock
        WHERE gone_at IS NULL AND branch_hash IS NOT NULL
        GROUP BY branch_hash
        ORDER BY MAX(branch_name)
    ")->fetchAll();
    $addr = [];
    if (sdWestvaalHasAddresses()) {
        // The address most of the branch's used cars show (they all should show the same one).
        foreach (Database::getInstance()->query("
            SELECT branch_hash, branch_address, COUNT(*) AS n FROM westvaal_stock
            WHERE gone_at IS NULL AND branch_hash IS NOT NULL AND branch_address IS NOT NULL
            GROUP BY branch_hash, branch_address ORDER BY n DESC
        ") as $a) {
            $addr[(string) $a['branch_hash']] ??= json_decode((string) $a['branch_address'], true) ?: null;
        }
    }
    return array_map(static fn($r) => [
        'address' => $addr[(string) $r['branch_hash']] ?? null,
        'hash' => (string) $r['branch_hash'],
        'name' => (string) ($r['branch_name'] ?: 'Branch ' . substr((string) $r['branch_hash'], 0, 6)),
        'cars' => (int) $r['cars'],
    ], $rows);
}

/**
 * How fresh the copy is.
 * @return array{ready:bool, last_run:?array, last_complete:?string, fresh:bool, cars:int, placed:int, waiting:int}
 */
function sdWestvaalStatus(): array
{
    $out = ['ready' => sdWestvaalReady(), 'last_run' => null, 'last_complete' => null, 'fresh' => false,
            'cars' => 0, 'placed' => 0, 'waiting' => 0];
    if (!$out['ready']) {
        return $out;
    }
    $pdo = Database::getInstance();
    $out['last_run'] = $pdo->query("SELECT * FROM westvaal_crawls WHERE finished_at IS NOT NULL ORDER BY id DESC LIMIT 1")
        ->fetch() ?: null;
    $lc = $pdo->query("SELECT MAX(finished_at) FROM westvaal_crawls WHERE complete = 1")->fetchColumn();
    $out['last_complete'] = $lc ? (string) $lc : null;
    $out['fresh'] = $lc && strtotime((string) $lc) >= time() - SD_WESTVAAL_FRESH_HOURS * 3600;
    $c = $pdo->query("
        SELECT COUNT(*) AS cars, SUM(branch_hash IS NOT NULL) AS placed FROM westvaal_stock WHERE gone_at IS NULL
    ")->fetch();
    $out['cars']    = (int) ($c['cars'] ?? 0);
    $out['placed']  = (int) ($c['placed'] ?? 0);
    $out['waiting'] = $out['cars'] - $out['placed'];
    return $out;
}

/** 0045: westvaal_dealer_branches exists (a dealership can hold several branches). */
function sdWestvaalLinksReady(): bool
{
    try {
        return sdSchemaHasTables('westvaal_dealer_branches');
    } catch (Throwable) {
        return false;
    }
}

/**
 * Branch ids from a list or a comma-separated string: lower case, 40 hex characters each, no repeats, in order.
 * Anything that isn't a branch id is dropped. @return list<string>
 */
function sdWestvaalParseBranches(string|array $refs): array
{
    $list = is_array($refs) ? $refs : explode(',', $refs);
    $out  = [];
    foreach ($list as $h) {
        $h = strtolower(trim((string) $h));
        if (preg_match('/^[0-9a-f]{40}$/', $h) && !in_array($h, $out, true)) {
            $out[] = $h;
        }
    }
    return $out;
}

/**
 * Before 0045: the branch a dealership imported last ('westvaal:<hash>' in vehicle_imports), or null.
 * From 0045 the branches are in westvaal_dealer_branches (sdWestvaalDealerBranches); this is only the fallback.
 */
function sdWestvaalDealerBranch(int $dealerId): ?string
{
    $s = Database::getInstance()->prepare("
        SELECT source_ref FROM vehicle_imports
        WHERE dealer_id = ? AND source_platform = 'westvaal' AND status = 'completed' AND source_ref LIKE 'westvaal:%'
        ORDER BY completed_at DESC, id DESC LIMIT 1
    ");
    $s->execute([$dealerId]);
    $ref = $s->fetchColumn();
    $hash = $ref !== false ? substr((string) $ref, strlen(SD_WESTVAAL_REF_PREFIX)) : '';
    return preg_match('/^[0-9a-f]{40}$/', $hash) ? $hash : null;
}

/**
 * The Westvaal branches a dealership imports (4 Dec 2026: one dealership per town, so a town's departments are
 * several branches of one dealership). Before 0045: its one branch from its last import. @return list<string>
 */
function sdWestvaalDealerBranches(int $dealerId): array
{
    if (!sdWestvaalLinksReady()) {
        $one = sdWestvaalDealerBranch($dealerId);
        return $one !== null ? [$one] : [];
    }
    $s = Database::getInstance()->prepare("
        SELECT branch_hash FROM westvaal_dealer_branches WHERE dealer_id = ? ORDER BY added_at, branch_hash
    ");
    $s->execute([$dealerId]);
    return array_map('strval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Names for branch ids, from the stock copy (cars that have left the site included, so a branch with no cars right
 * now still has its name). @return array<string,string> hash => name
 */
function sdWestvaalBranchNames(array $hashes): array
{
    $hashes = sdWestvaalParseBranches($hashes);
    if (!$hashes || !sdWestvaalReady()) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($hashes), '?'));
    $s  = Database::getInstance()->prepare("
        SELECT branch_hash, MAX(branch_name) FROM westvaal_stock WHERE branch_hash IN ({$ph}) GROUP BY branch_hash
    ");
    $s->execute($hashes);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_NUM) as [$h, $n]) {
        $out[(string) $h] = (string) ($n ?: 'Branch ' . substr((string) $h, 0, 6));
    }
    foreach ($hashes as $h) {
        $out[$h] ??= 'Branch ' . substr($h, 0, 6);
    }
    return $out;
}

/**
 * Another dealership already importing this branch, with Westvaal still switched on for it. One branch, one
 * dealership: otherwise the same cars would be listed twice. A dealership can hold several branches (0045).
 * @return array{id:int, company_name:string}|null
 */
function sdWestvaalBranchClaimedBy(string $branchHash, int $exceptDealerId): ?array
{
    $pdo = Database::getInstance();
    require_once __DIR__ . '/imports.php';
    if (sdWestvaalLinksReady()) {
        $s = $pdo->prepare("
            SELECT d.id, d.company_name FROM westvaal_dealer_branches wb
            JOIN dealers d ON d.id = wb.dealer_id
            JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'westvaal'
            WHERE wb.branch_hash = ? AND wb.dealer_id <> ?
            LIMIT 1
        ");
        $s->execute([$branchHash, $exceptDealerId]);
        $r = $s->fetch();
        return $r ? ['id' => (int) $r['id'], 'company_name' => (string) $r['company_name']] : null;
    }
    // Before 0045: worked out from each dealership's last import.
    $s = $pdo->prepare("
        SELECT DISTINCT vi.dealer_id FROM vehicle_imports vi
        JOIN dealers d ON d.id = vi.dealer_id
        WHERE vi.source_platform = 'westvaal' AND vi.status = 'completed' AND vi.source_ref = ? AND vi.dealer_id <> ?
    ");
    $s->execute([SD_WESTVAAL_REF_PREFIX . $branchHash, $exceptDealerId]);
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $otherId) {
        $otherId = (int) $otherId;
        if (sdWestvaalDealerBranch($otherId) !== $branchHash) {
            continue;                                       // it has moved to another branch since
        }
        if (sdImportersReady() && !in_array('westvaal', sdDealerBrandImporterKeys($otherId), true)) {
            continue;                                       // switched off
        }
        $n = $pdo->prepare("SELECT company_name, is_active FROM dealers WHERE id = ?");
        $n->execute([$otherId]);
        $other = $n->fetch();
        // Offline still holds the branch while Westvaal is switched on (a platform-run dealership that isn't live yet).
        // Before 0029 there's no switch, so an offline dealership lets the branch go, as before.
        if (!$other || (!sdImportersReady() && !(int) $other['is_active'])) {
            continue;
        }
        return ['id' => $otherId, 'company_name' => (string) $other['company_name']];
    }
    return null;
}

/**
 * Record a dealership's branches (0045; does nothing before it). $replace: the list is the dealership's whole set,
 * so branches not in it are let go (the importer then marks their cars sold). A branch held by a dealership with
 * Westvaal switched off moves here (callers check sdWestvaalBranchClaimedBy first). Audited when the set changes.
 */
function sdWestvaalLinkBranches(int $dealerId, array $hashes, ?int $actorId, bool $replace = true): void
{
    if (!sdWestvaalLinksReady()) {
        return;
    }
    $hashes = sdWestvaalParseBranches($hashes);
    $before = sdWestvaalDealerBranches($dealerId);
    $pdo    = Database::getInstance();
    if ($replace) {
        if ($hashes) {
            $ph = implode(',', array_fill(0, count($hashes), '?'));
            $pdo->prepare("DELETE FROM westvaal_dealer_branches WHERE dealer_id = ? AND branch_hash NOT IN ({$ph})")
                ->execute(array_merge([$dealerId], $hashes));
        } else {
            $pdo->prepare("DELETE FROM westvaal_dealer_branches WHERE dealer_id = ?")->execute([$dealerId]);
        }
    }
    $ins = $pdo->prepare("
        INSERT INTO westvaal_dealer_branches (branch_hash, dealer_id, added_by, added_at) VALUES (?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE added_by = IF(dealer_id = VALUES(dealer_id), added_by, VALUES(added_by)),
                                added_at = IF(dealer_id = VALUES(dealer_id), added_at, VALUES(added_at)),
                                dealer_id = VALUES(dealer_id)
    ");
    foreach ($hashes as $h) {
        $ins->execute([$h, $dealerId, $actorId]);
    }
    $after = sdWestvaalDealerBranches($dealerId);
    if ($after !== $before) {
        writeAuditLog('dealer.westvaal_branches', 'dealer', $dealerId, ['branches' => $before],
            ['branches' => $after], $actorId);
    }
}

/** 0045: dealer_importers has the commission for a dealership's new Westvaal cars. */
function sdWestvaalHasDefaultCommission(): bool
{
    try {
        return sdSchemaHas('dealer_importers', 'default_commission_value');
    } catch (Throwable) {
        return false;
    }
}

/**
 * Commission for a dealership's new Westvaal cars: the one it set on its Import page (0045), else the one on its
 * newest Westvaal car, else null. @return array{type:string, value:float}|null
 */
function sdWestvaalDealerCommission(int $dealerId): ?array
{
    $pdo = Database::getInstance();
    if (sdWestvaalHasDefaultCommission()) {
        $s = $pdo->prepare("
            SELECT default_commission_type, default_commission_value FROM dealer_importers
            WHERE dealer_id = ? AND importer_key = 'westvaal' AND default_commission_value > 0
        ");
        $s->execute([$dealerId]);
        if ($r = $s->fetch()) {
            return ['type' => (string) $r['default_commission_type'], 'value' => (float) $r['default_commission_value']];
        }
    }
    $s = $pdo->prepare("
        SELECT commission_type, commission_value FROM cars
        WHERE dealer_id = ? AND source_platform = 'westvaal' AND commission_value > 0
        ORDER BY created_at DESC, id DESC LIMIT 1
    ");
    $s->execute([$dealerId]);
    $r = $s->fetch();
    return $r ? ['type' => (string) $r['commission_type'], 'value' => (float) $r['commission_value']] : null;
}

/** Remember the commission for a dealership's new Westvaal cars (0045; does nothing before it). */
function sdWestvaalSetDealerCommission(int $dealerId, string $type, float $value): void
{
    if (!sdWestvaalHasDefaultCommission() || $value <= 0) {
        return;
    }
    Database::getInstance()->prepare("
        UPDATE dealer_importers SET default_commission_type = ?, default_commission_value = ?
        WHERE dealer_id = ? AND importer_key = 'westvaal'
    ")->execute([$type === 'percentage' ? 'percentage' : 'fixed', round($value, 2), $dealerId]);
}

/**
 * Dealerships the nightly job refreshes: Westvaal switched on, with their branches and the commission for their
 * new cars (sdWestvaalDealerCommission).
 * @return list<array{dealer_id:int, company_name:string, branches:list<string>, commission_type:?string, commission_value:?float}>
 */
function sdWestvaalRefreshTargets(): array
{
    $pdo = Database::getInstance();
    require_once __DIR__ . '/imports.php';
    if (!sdImportersReady()) {
        return [];
    }
    $dealers = $pdo->query("
        SELECT d.id, d.company_name FROM dealers d
        JOIN dealer_importers di ON di.dealer_id = d.id AND di.importer_key = 'westvaal'
        ORDER BY d.id   -- offline ones too: their stock stays current for when they go live (cars hidden until then)
    ")->fetchAll();
    $out = [];
    foreach ($dealers as $d) {
        $id = (int) $d['id'];
        $c  = sdWestvaalDealerCommission($id);
        $out[] = [
            'dealer_id'        => $id,
            'company_name'     => (string) $d['company_name'],
            'branches'         => sdWestvaalDealerBranches($id),
            'commission_type'  => $c['type'] ?? null,
            'commission_value' => $c['value'] ?? null,
        ];
    }
    return $out;
}

/** The scheduled job: crawl, then refresh each dealership. Returns log lines; throws only if nothing ran. */
function sdWestvaalNightlyRun(string $operator = 'cron', ?int $budgetSeconds = null): array
{
    if (!sdWestvaalReady()) {
        return ['Westvaal stock isn’t installed yet: run 0030 in Admin → Database updates. Nothing to do.'];
    }
    require_once __DIR__ . '/importers/WestvaalImporter.php';
    // Command line (the server's cron, or Run now's own process): 55 minutes. Run now carried on by the web
    // server after answering the browser: 25 minutes, in case the host stops long web processes. Anything left
    // is picked up by the next run, since every car page read is saved as it goes.
    $commandLine = function_exists('sdCronIsCommandLine') ? sdCronIsCommandLine() : PHP_SAPI === 'cli';
    $budget   = $budgetSeconds ?? ($commandLine ? 3300 : 1500);
    $deadline = microtime(true) + $budget;
    // Leave time for the dealership refreshes, which are quick (no network).
    $lines = sdWestvaalCrawl($deadline - min(120, $budget * 0.2));

    $status = sdWestvaalStatus();
    $targets = sdWestvaalRefreshTargets();
    $failed = 0;
    if (!$targets) {
        $lines[] = 'No dealership has Westvaal import switched on yet, so no listings to refresh.';
    }
    foreach ($targets as $t) {
        $name = "{$t['company_name']} (#{$t['dealer_id']})";
        if (!$t['branches'] || $t['commission_value'] === null) {
            $lines[] = "{$name}: skipped. It needs one Westvaal import from the Import page first (to pick its branches and commission).";
            continue;
        }
        try {
            $r = (new WestvaalImporter())->sync($t['dealer_id'], implode(',', $t['branches']), [
                'initiated_by'             => null,
                'default_commission_type'  => $t['commission_type'] === 'percentage' ? 'percentage' : 'fixed',
                'default_commission_value' => $t['commission_value'],
            ]);
            $lines[] = sprintf('%s: %d new, %d updated, %d marked sold, %d failed.', $name,
                $r['imported'], $r['updated'], $r['marked_sold'], $r['failed']) . ($r['relisted'] > 0 ? " {$r['relisted']} back on sale." : '');
            writeAuditLog('vehicle_import.scheduled', 'dealer', $t['dealer_id'], null, [
                'source_platform' => 'westvaal', 'branches' => $t['branches'], 'imported' => $r['imported'],
                'updated' => $r['updated'], 'marked_sold' => $r['marked_sold'], 'relisted' => $r['relisted'], 'operator' => $operator,
            ], null);
        } catch (Throwable $e) {
            $failed++;
            $lines[] = "{$name}: FAILED. " . $e->getMessage();
        }
    }
    if (!$status['fresh']) {
        $lines[] = 'No complete crawl in the last ' . SD_WESTVAAL_FRESH_HOURS . ' hours, so no dealership had cars marked sold.';
    }
    if ($failed > 0 && $failed === count($targets)) {
        throw new RuntimeException(implode("\n", $lines) . "\nEvery dealership failed.");
    }
    // Couldn't read the Westvaal site at all: report the run as failed, so Scheduled jobs shows it.
    $last = Database::getInstance()->query("SELECT complete, used_found + demo_found AS found FROM westvaal_crawls ORDER BY id DESC LIMIT 1")->fetch();
    if ($last && !(int) $last['complete'] && (int) $last['found'] === 0) {
        throw new RuntimeException(implode("\n", $lines) . "\nCouldn't read the Westvaal stock pages. Listings were left as they were.");
    }
    return $lines;
}
