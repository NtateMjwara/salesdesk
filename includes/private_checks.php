<?php
/**
 * SalesDesk — private sellers, phase 4 (0085): warning signs for Admin, photo fingerprints, "Suggest a dealership
 * account", and the "Did it sell on SalesDesk?" figures. Decision: docs/decisions/private-sellers.md (Sfiso, 31 Dec 2026:
 * dealers posing as private sellers are "Flag only"; Did it sell? "In").
 *
 * Warning signs (Admin → Private cars, on a car being checked; nothing is blocked by itself):
 *   - the seller's mobile number is on other SalesDesk accounts;
 *   - SD_PCHECK_SOLD_MIN or more private cars sold in SD_PCHECK_SOLD_DAYS days across those accounts;
 *   - a photo matches another car on SalesDesk (a 64-bit difference hash, Hamming distance <= SD_PCHECK_PRINT_NEAR).
 *
 * Photo fingerprints (photo_prints): every photo of a private car (made when Admin opens it, and nightly), and the first
 * SD_PCHECK_PRINTS_OTHER photos of every other car on sale (nightly, photo_thumbs job, a time budget a run). Only the
 * number is kept, never the picture. Fingerprints of sold cars go after SD_PCHECK_PRINT_KEEP_DAYS days.
 *
 * Guard: sdPrivatePhase4Ready().
 */

declare(strict_types=1);

require_once __DIR__ . '/private_offers.php';

const SD_PCHECK_SOLD_DAYS       = 90;
const SD_PCHECK_SOLD_MIN        = 3;
const SD_PCHECK_PRINT_NEAR      = 6;     // bits that may differ for two photos to count as the same picture
const SD_PCHECK_PRINTS_OTHER    = 2;     // photos fingerprinted per dealership car
const SD_PCHECK_PRINT_KEEP_DAYS = 30;    // a sold car's fingerprints are kept this long
const SD_PCHECK_PHOTO_MAX_BYTES = 6291456;
const SD_PCHECK_FIGURE_DAYS     = 90;

// ── Photo fingerprints ───────────────────────────────────────

/** A photo's bytes: a local upload from disk, or a remote photo (http/https, at most 6 MB, 8 seconds). Null if not. */
function sdPhotoBytes(string $url): ?string
{
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    $site = rtrim(sdSiteUrl('/'), '/');
    if (str_starts_with($url, $site . '/')) {
        $url = substr($url, strlen($site));
    }
    if (str_starts_with($url, '/')) {
        // Only photos uploaded to SalesDesk (/uploads/...), read from the uploads folder.
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || !str_starts_with($path, '/uploads/') || str_contains($path, '..')) {
            return null;
        }
        $file = (defined('UPLOADS_PATH') ? rtrim(UPLOADS_PATH, '/') : dirname(__DIR__) . '/uploads') . substr($path, strlen('/uploads'));
        return is_file($file) && filesize($file) <= SD_PCHECK_PHOTO_MAX_BYTES ? (string) file_get_contents($file) : null;
    }
    if (!preg_match('#^https?://#i', $url) || !function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    $data = '';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_USERAGENT      => 'SalesDesk photo check',
        CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$data): int {
            $data .= $chunk;
            return strlen($data) > SD_PCHECK_PHOTO_MAX_BYTES ? 0 : strlen($chunk);
        },
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return $code === 200 && $data !== '' && strlen($data) <= SD_PCHECK_PHOTO_MAX_BYTES ? $data : null;
}

/** A 64-bit difference hash (dHash) of a picture, or null if it can't be read. */
function sdPhotoPrint(string $bytes): ?int
{
    if (!function_exists('imagecreatefromstring')) {
        return null;
    }
    $img = @imagecreatefromstring($bytes);
    if (!$img) {
        return null;
    }
    $small = imagecreatetruecolor(9, 8);
    imagecopyresampled($small, $img, 0, 0, 0, 0, 9, 8, imagesx($img), imagesy($img));
    imagedestroy($img);
    $hash = 0;
    for ($y = 0; $y < 8; $y++) {
        $prev = null;
        for ($x = 0; $x < 9; $x++) {
            $rgb  = imagecolorat($small, $x, $y);
            $grey = ((($rgb >> 16) & 255) * 299 + (($rgb >> 8) & 255) * 587 + ($rgb & 255) * 114);
            if ($prev !== null) {
                $hash = ($hash << 1) | ($prev > $grey ? 1 : 0);
            }
            $prev = $grey;
        }
    }
    imagedestroy($small);
    return $hash;
}

/** Fingerprint a car's photos (the first $max), skipping ones already done. Returns how many were made. */
function sdPhotoPrintCar(int $carId, array $urls, int $max, ?float $deadline = null): int
{
    $pdo  = Database::getInstance();
    $have = $pdo->prepare("SELECT photo_key FROM photo_prints WHERE car_id = ?");
    $have->execute([$carId]);
    $done = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
    $made = 0;
    foreach (array_slice(array_values(array_filter($urls, 'is_string')), 0, $max) as $url) {
        if ($deadline !== null && microtime(true) > $deadline) {
            break;
        }
        $key = sha1($url);
        if (isset($done[$key])) {
            continue;
        }
        $bytes = sdPhotoBytes($url);
        $print = $bytes !== null ? sdPhotoPrint($bytes) : null;
        if ($print === null) {
            continue;
        }
        $pdo->prepare("INSERT IGNORE INTO photo_prints (car_id, photo_key, print, made_at) VALUES (?, ?, ?, NOW())")
            ->execute([$carId, $key, $print]);
        $made++;
    }
    return $made;
}

/** A car's photo URLs from cars.image_urls. */
function sdPhotoUrls(?string $json): array
{
    $list = json_decode((string) $json, true);
    return is_array($list) ? array_values(array_filter($list, static fn($u) => is_string($u) && $u !== '')) : [];
}

/**
 * The nightly part of the photo_thumbs job: fingerprints for private cars being checked or live (every photo), then the
 * first photos of other cars on sale that have none yet, newest first, until $seconds run out. Old sold cars' prints go.
 * Returns log lines.
 */
function sdPhotoPrintsBackfill(float $seconds = 40.0): array
{
    if (!sdPrivatePhase4Ready()) {
        return ['Photo fingerprints: waiting for migration 0085.'];
    }
    $pdo  = Database::getInstance();
    $stop = microtime(true) + $seconds;
    $gone = $pdo->prepare("DELETE pp FROM photo_prints pp JOIN cars c ON c.id = pp.car_id
                           WHERE c.status = 'sold' AND COALESCE(c.sold_at, c.updated_at) < NOW() - INTERVAL ? DAY");
    $gone->execute([SD_PCHECK_PRINT_KEEP_DAYS]);
    $made = 0;
    $cars = 0;
    $priv = $pdo->query("SELECT c.id, c.image_urls FROM private_listings pl JOIN cars c ON c.id = pl.car_id
                         WHERE pl.status IN ('pending', 'live', 'hidden', 'reserved')
                           AND (SELECT COUNT(*) FROM photo_prints pp WHERE pp.car_id = c.id) < JSON_LENGTH(COALESCE(c.image_urls, '[]'))
                         ORDER BY pl.id DESC LIMIT 200")->fetchAll();
    foreach ($priv as $c) {
        if (microtime(true) > $stop) {
            break;
        }
        $made += sdPhotoPrintCar((int) $c['id'], sdPhotoUrls($c['image_urls']), SD_PRIVATE_PHOTOS_MAX, $stop);
        $cars++;
    }
    $left = 0;
    if (microtime(true) < $stop) {
        $other = $pdo->query("SELECT c.id, c.image_urls FROM cars c
                              WHERE c.status = 'active' AND c.source_platform <> 'private' AND c.image_urls IS NOT NULL
                                AND NOT EXISTS (SELECT 1 FROM photo_prints pp WHERE pp.car_id = c.id)
                              ORDER BY c.id DESC LIMIT 2000")->fetchAll();
        foreach ($other as $i => $c) {
            if (microtime(true) > $stop) {
                $left = count($other) - $i;
                break;
            }
            $made += sdPhotoPrintCar((int) $c['id'], sdPhotoUrls($c['image_urls']), SD_PCHECK_PRINTS_OTHER, $stop);
            $cars++;
        }
    }
    return ['Photo fingerprints: ' . $made . ' made for ' . $cars . ' car(s); ' . $gone->rowCount() . ' of sold cars removed'
            . ($left > 0 ? '; about ' . $left . ' car(s) still to do (the next run carries on).' : '.')];
}

/**
 * Other cars on SalesDesk with a photo matching one of this private car's photos (its own fingerprints are made first).
 * Cars of the same seller are left out. Returns [['car_id', 'title', 'who', 'listed', 'url', 'private'], ...] (at most 3).
 */
function sdPrivatePhotoMatches(array $l, bool $makePrints = true): array
{
    if (!sdPrivatePhase4Ready()) {
        return [];
    }
    $pdo   = Database::getInstance();
    $carId = (int) $l['car_id'];
    if ($makePrints) {
        $st = $pdo->prepare("SELECT image_urls FROM cars WHERE id = ?");
        $st->execute([$carId]);
        sdPhotoPrintCar($carId, sdPhotoUrls((string) $st->fetchColumn()), SD_PRIVATE_PHOTOS_MAX, microtime(true) + 15);
    }
    $mine = $pdo->prepare("SELECT print FROM photo_prints WHERE car_id = ?");
    $mine->execute([$carId]);
    $prints = array_map('intval', $mine->fetchAll(PDO::FETCH_COLUMN));
    if (!$prints) {
        return [];
    }
    $same = $pdo->prepare("SELECT car_id FROM private_listings WHERE account_id = ?");
    $same->execute([(int) ($l['account_id'] ?? 0)]);
    $skip = array_map('intval', $same->fetchAll(PDO::FETCH_COLUMN));
    $skip[] = $carId;
    $found = [];
    $q = $pdo->prepare("SELECT pp.car_id, BIT_COUNT(pp.print ^ ?) AS d FROM photo_prints pp
                        WHERE pp.car_id NOT IN (" . implode(',', array_fill(0, count($skip), '?')) . ")
                        HAVING d <= ? ORDER BY d LIMIT 5");
    foreach ($prints as $p) {
        $q->execute(array_merge([$p], $skip, [SD_PCHECK_PRINT_NEAR]));
        foreach ($q->fetchAll() as $r) {
            $found[(int) $r['car_id']] = min((int) $r['d'], $found[(int) $r['car_id']] ?? 64);
        }
    }
    if (!$found) {
        return [];
    }
    asort($found);
    $out = [];
    foreach (array_slice(array_keys($found), 0, 3) as $id) {
        $st = $pdo->prepare("SELECT c.id, c.year, c.make, c.model, c.variant, c.slug, c.status, c.created_at, c.source_platform,
                                    d.company_name, pl.id AS listing_id
                             FROM cars c JOIN dealers d ON d.id = c.dealer_id LEFT JOIN private_listings pl ON pl.car_id = c.id
                             WHERE c.id = ?");
        $st->execute([$id]);
        if (!$c = $st->fetch()) {
            continue;
        }
        $isPrivate = $c['source_platform'] === 'private';
        $out[] = [
            'car_id'  => $id,
            'title'   => trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model'] . ' ' . ($c['variant'] ?? '')),
            'who'     => $isPrivate ? 'another private seller' : (string) $c['company_name'],
            'listed'  => date('j M Y', strtotime((string) $c['created_at'])),
            'status'  => (string) $c['status'],
            'private' => $isPrivate,
            'url'     => $isPrivate ? '/app/admin/private-cars?id=' . (int) $c['listing_id'] : '/cars-for-sale/car/' . rawurlencode((string) $c['slug']) . '/',
        ];
    }
    return $out;
}

// ── Accounts that share a mobile number ──────────────────────

/** Other accounts with the same mobile number as this one: [['id', 'first_name', 'email', 'cars'], ...]. */
function sdPrivateLinkedAccounts(int $accountId): array
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT phone FROM buyer_accounts WHERE id = ?");
    $st->execute([$accountId]);
    $phone = sdPrivatePhoneNumber((string) $st->fetchColumn());
    if ($phone === null) {
        return [];
    }
    $st = $pdo->prepare("SELECT ba.id, ba.first_name, ba.email,
                                (SELECT COUNT(*) FROM private_listings pl WHERE pl.account_id = ba.id) AS cars
                         FROM buyer_accounts ba WHERE ba.phone = ? AND ba.id <> ? ORDER BY ba.id LIMIT 10");
    $st->execute([$phone, $accountId]);
    return $st->fetchAll();
}

/** Private cars sold in the last SD_PCHECK_SOLD_DAYS days by these accounts. */
function sdPrivateSoldRecently(array $accountIds): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $accountIds))));
    if (!$ids) {
        return 0;
    }
    $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM private_listings WHERE status = 'sold'
                                              AND closed_at >= NOW() - INTERVAL ? DAY
                                              AND account_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $st->execute(array_merge([SD_PCHECK_SOLD_DAYS], $ids));
    return (int) $st->fetchColumn();
}

/**
 * The warning signs on a listing (from sdPrivateListing()): ['linked' => accounts, 'sold' => n (0 if under the
 * threshold), 'photos' => matches, 'count' => how many signs]. $makePrints false: use only fingerprints already made
 * (for lists).
 */
function sdPrivateWarningSigns(array $l, bool $makePrints = true): array
{
    $out = ['linked' => [], 'sold' => 0, 'photos' => [], 'count' => 0];
    if (!sdPrivatePhase4Ready() || empty($l['account_id'])) {
        return $out;
    }
    $out['linked'] = sdPrivateLinkedAccounts((int) $l['account_id']);
    $ids  = array_merge([(int) $l['account_id']], array_map(static fn($a) => (int) $a['id'], $out['linked']));
    $sold = sdPrivateSoldRecently($ids);
    $out['sold']   = $sold >= SD_PCHECK_SOLD_MIN ? $sold : 0;
    $out['photos'] = sdPrivatePhotoMatches($l, $makePrints);
    $out['count']  = ($out['linked'] ? 1 : 0) + ($out['sold'] ? 1 : 0) + ($out['photos'] ? 1 : 0);
    $out['accounts'] = count($ids);
    return $out;
}

// ── Suggest a dealership account ─────────────────────────────

/** Email a seller who seems to sell cars for a living (once per account). Returns [ok, message]. */
function sdPrivateSuggestDealer(int $listingId, int $adminId): array
{
    if (!sdPrivatePhase4Ready()) {
        return [false, 'Run migration 0085 first.'];
    }
    $l = sdPrivateListing($listingId);
    if (!$l || empty($l['account_id'])) {
        return [false, 'That seller’s account was deleted.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT id, email, first_name, dealer_suggested_at FROM buyer_accounts WHERE id = ?");
    $st->execute([(int) $l['account_id']]);
    $acc = $st->fetch();
    if (!$acc) {
        return [false, 'That seller’s account was deleted.'];
    }
    if (!empty($acc['dealer_suggested_at'])) {
        return [false, 'A dealership account was already suggested to this seller on ' . sdLocalTime((string) $acc['dealer_suggested_at'], 'j M Y') . '.'];
    }
    $e    = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $name = trim((string) $acc['first_name']);
    $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">Selling cars for a living?</h1>'
          . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">' . ($name !== '' ? 'Hi ' . $e($name) . ', i' : 'I')
          . 't looks like you sell more cars than most private sellers. A private seller can have ' . SD_PRIVATE_MAX_CARS
          . ' cars on SalesDesk at a time.</p>'
          . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">Dealerships on SalesDesk list all their stock, '
          . 'reach buyers and independent brokers, and work their enquiries in one place.</p>'
          . sdPrivateMailButton(sdSiteUrl('/auth/login?as=sell&new=1&pick=dealer'), 'Create a dealership account')
          . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0;">Nothing changes on your cars now. Questions? Reply to support@salesdesk.co.za.</p>';
    sdPrivateMail((string) $acc['email'], 'Selling cars for a living? A dealership account on SalesDesk', $body,
        'You’re selling a car on SalesDesk.');
    $pdo->prepare("UPDATE buyer_accounts SET dealer_suggested_at = NOW() WHERE id = ?")->execute([(int) $acc['id']]);
    writeAuditLog('private_seller.dealer_suggested', 'buyer_account', (int) $acc['id'], null, ['listing_id' => $listingId], $adminId);
    return [true, 'Emailed. Nothing changes on the car.'];
}

/** When a dealership account was suggested to the seller of a listing, or null. */
function sdPrivateDealerSuggestedAt(array $l): ?string
{
    if (!sdPrivatePhase4Ready() || empty($l['account_id'])) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT dealer_suggested_at FROM buyer_accounts WHERE id = ?");
    $st->execute([(int) $l['account_id']]);
    $v = $st->fetchColumn();
    return $v ? (string) $v : null;
}

// ── Did it sell on SalesDesk? ────────────────────────────────

/** Admin's figures: cars taken off in the last SD_PCHECK_FIGURE_DAYS days, by answer. */
function sdPrivateSoldFigures(): array
{
    $rows = ['buyer' => 0, 'dealer' => 0, 'elsewhere' => 0, 'keep' => 0, 'none' => 0];
    if (!sdPrivatePhase4Ready()) {
        return $rows;
    }
    $st = Database::getInstance()->prepare("SELECT COALESCE(sold_via, 'none') AS via, COUNT(*) AS n FROM private_listings
                                            WHERE status IN ('sold', 'removed') AND closed_at >= NOW() - INTERVAL ? DAY
                                              AND reviewed_at IS NOT NULL
                                            GROUP BY COALESCE(sold_via, 'none')");
    $st->execute([SD_PCHECK_FIGURE_DAYS]);
    foreach ($st->fetchAll() as $r) {
        $rows[(string) $r['via']] = (int) $r['n'];
    }
    return $rows;
}
