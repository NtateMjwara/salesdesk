<?php
/**
 * SalesDesk — photo links that keep working  (0086, docs/decisions/photo-links.md)
 *
 * Imported cars show their photos from the dealer group's own servers. Some of those addresses are signed and stop
 * working on a date: Motus (one token for its whole photo store), Rola and Super Group (each photo its own link, renewed
 * by them about every 30 days). On 31 Dec 2026 every Motus photo broke at once: the token ran out, and the nightly stock
 * jobs that renew links hadn't finished for about a week, with nobody told. So photo links no longer depend on those
 * long jobs. This hourly job (cron/photo-links-hourly.php, "photo_links") takes a few minutes at most:
 *
 *   1. RENEW   links that have run out, or are about to, and put the new ones straight on the listings
 *              (sdMotusSelectRenewPhotos(), sdPhotoRenewSigned()).
 *   2. CHECK   opens the main photo of the next SD_PHOTO_SAMPLE listed cars of every stock source, going round all of
 *              them in turn, so a source that changes something we didn't expect is noticed within hours.
 *   3. REPAIR  for a photo that doesn't open: renew again (signed sources), or have the car's page read again first in
 *              the group's next nightly job (the others: the group replaced the photo).
 *   4. TELL    superadmins (notification and email, at most once a day per source) when a source's photos are still
 *              broken after that.
 *
 * In the browser, a photo that still fails shows a "Photo coming soon" picture (assets/js/photo-fallback.js).
 *
 * Renewing works before 0086 has run; the round-the-cars check and its alerts need the photo_checks table
 * (sdPhotoChecksReady()).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_PHOTO_SAMPLE       = 15;     // cars checked per source, per run
const SD_PHOTO_RENEW_HOURS  = 12;     // renew a photo link once it has this long left (the groups renew theirs a day before)
const SD_PHOTO_REREAD_HOURS = 3;      // the source hadn't renewed yet: wait this long before reading the car's page again
const SD_PHOTO_ALERT_MIN    = 3;      // tell superadmins when at least this many checked cars...
const SD_PHOTO_ALERT_SHARE  = 0.3;    // ... and this share of them have a broken photo
const SD_PHOTO_BUDGET       = 420;    // seconds a run may take
const SD_PHOTO_USER_AGENT   = 'Mozilla/5.0 (compatible; SalesDeskImporter/1.0; +https://salesdesk.co.za)';

/** Sources whose every photo has its own signed link: their stock table, page reader and importer. */
const SD_PHOTO_SIGNED = [
    'rola'       => ['table' => 'rola_stock', 'file' => 'rola.php', 'ready' => 'sdRolaReady', 'read' => 'sdRolaReadPages',
                     'importer' => 'RolaImporter', 'job' => 'rola_nightly'],
    'supergroup' => ['table' => 'supergroup_stock', 'file' => 'supergroup.php', 'ready' => 'sdSupergroupReady', 'read' => 'sdSupergroupReadPages',
                     'importer' => 'SupergroupImporter', 'job' => 'supergroup_nightly'],
];

/** Sources whose photos come from each car's page: [stock table, columns that hold the start of cars.source_external_id]. */
const SD_PHOTO_REREAD = [
    'cfao'     => ['cfao_stock', ['stock_key']],
    'ntt'      => ['ntt_stock', ['stock_key']],
    'cmh'      => ['cmh_stock', ['stock_key']],
    'nmi'      => ['nmi_stock', ['stock_key', 'vin']],
    'smg'      => ['smg_stock', ['product_id']],
    'eastvaal' => ['eastvaal_stock', ['post_id']],
    'westvaal' => ['westvaal_stock', ['stock_id']],
    'bb'       => ['bb_stock', ['car_key']],
];

/** The photo_checks table (0086) is there. */
function sdPhotoChecksReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('photo_checks');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * When a signed photo address stops working (unix time), or null when it isn't signed or doesn't say: Azure's se=,
 * CloudFront's Expires=, Amazon S3's X-Amz-Date + X-Amz-Expires.
 */
function sdPhotoLinkExpiry(string $url): ?int
{
    $query = (string) parse_url($url, PHP_URL_QUERY);
    if ($query === '') {
        return null;
    }
    parse_str($query, $q);
    if (isset($q['sig'], $q['se']) && is_string($q['se'])) {
        return strtotime($q['se']) ?: null;
    }
    if (isset($q['Expires']) && is_string($q['Expires']) && preg_match('/^\d{9,11}$/', $q['Expires'])) {
        return (int) $q['Expires'];
    }
    if (isset($q['X-Amz-Date'], $q['X-Amz-Expires']) && is_string($q['X-Amz-Date']) && is_string($q['X-Amz-Expires'])) {
        $from = DateTimeImmutable::createFromFormat('Ymd\THis\Z', $q['X-Amz-Date'], new DateTimeZone('UTC'));
        return $from ? $from->getTimestamp() + (int) $q['X-Amz-Expires'] : null;
    }
    return null;
}

/** The first moment one of these photo addresses stops working, or null when none of them is signed. */
function sdPhotoFirstExpiry(array $urls): ?int
{
    $all = array_filter(array_map(static fn($u) => is_string($u) ? sdPhotoLinkExpiry($u) : null, $urls), static fn($t) => $t !== null);
    return $all ? min($all) : null;
}

/**
 * Open photo addresses, a few at a time, without downloading them. Per address: true (a picture opens), false (it
 * doesn't: refused, gone, or not a picture) or null (can't tell: the server didn't answer or had a fault of its own,
 * which is never counted as a broken photo). Uploaded photos (/uploads/…) are looked up on disk.
 *
 * @param array<int|string,string> $urls
 * @return array<int|string,?bool> same keys
 */
function sdPhotosOpen(array $urls): array
{
    $out  = [];
    $todo = [];
    foreach ($urls as $k => $u) {
        if (str_starts_with($u, '/uploads/')) {
            $file    = dirname(__DIR__) . (string) parse_url($u, PHP_URL_PATH);
            $out[$k] = !str_contains($u, '..') && is_file($file);
        } elseif (preg_match('~^https?://~i', $u)) {
            $todo[$k] = $u;
        } else {
            $out[$k] = null;
        }
    }
    foreach (sdPhotoFetchHeads($todo, true) as $k => [$code, $type]) {
        $out[$k] = sdPhotoAnswer($code, $type);
        if ($out[$k] === true || $code === 0 || ($code >= 500 && $code !== 501)) {
            unset($todo[$k]);                                    // opens, or the server isn't answering at all
        }
    }
    // Some servers refuse a HEAD request but serve the photo: ask those again the way a browser does.
    foreach ($todo ? sdPhotoFetchHeads($todo, false) : [] as $k => [$code, $type]) {
        $out[$k] = sdPhotoAnswer($code, $type);
    }
    return $out;
}

/** What a server's answer says about a photo (see sdPhotosOpen()). */
function sdPhotoAnswer(int $code, string $type): ?bool
{
    if ($code === 200 || $code === 206) {
        return !str_starts_with($type, 'text/') && !str_contains($type, 'xml') && !str_contains($type, 'json');
    }
    return in_array($code, [400, 401, 403, 404, 410], true) ? false : null;
}

/** @return array<int|string, array{0:int, 1:string}> [HTTP code (0 = no answer), content type] */
function sdPhotoFetchHeads(array $urls, bool $head): array
{
    $out = [];
    foreach (array_chunk($urls, 6, true) as $batch) {
        $multi   = curl_multi_init();
        $handles = [];
        foreach ($batch as $k => $u) {
            $ch = curl_init($u);
            curl_setopt_array($ch, [
                CURLOPT_NOBODY          => $head,
                CURLOPT_RETURNTRANSFER  => true,
                CURLOPT_FOLLOWLOCATION  => true,
                CURLOPT_MAXREDIRS       => 3,
                CURLOPT_CONNECTTIMEOUT  => 6,
                CURLOPT_TIMEOUT         => 12,
                CURLOPT_USERAGENT       => SD_PHOTO_USER_AGENT,
                CURLOPT_SSL_VERIFYPEER  => true,
                CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_HTTPHEADER      => ['Accept: image/avif,image/webp,image/*,*/*;q=0.8'],
            ]);
            if (!$head) {
                // Stop as soon as the first bytes are in: the answer's headers are all that's needed.
                curl_setopt($ch, CURLOPT_WRITEFUNCTION, static fn($c, string $data): int => 0);
            }
            curl_multi_add_handle($multi, $ch);
            $handles[$k] = $ch;
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running && $status === CURLM_OK);
        foreach ($handles as $k => $ch) {
            $out[$k] = [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), strtolower((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE))];
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);
    }
    return $out;
}

/**
 * Rola and Super Group: renew the photo links of listed cars whose links have run out or are about to, and put them on
 * the listings. The stock copy may already hold newer links (a nightly job that read the pages but was stopped before
 * it refreshed the listings): those are used first, without a request. $carIds adds cars whose photo was found broken
 * although its link should still work. $fetch is injectable for tests.
 *
 * @return array{due:int, renewed:int, read:int, failed:int, waiting:int}
 */
function sdPhotoRenewSigned(string $source, float $deadline, array $carIds = [], ?callable $fetch = null): array
{
    $out = ['due' => 0, 'renewed' => 0, 'read' => 0, 'failed' => 0, 'waiting' => 0];
    $def = SD_PHOTO_SIGNED[$source];
    require_once __DIR__ . '/' . $def['file'];
    if (!$def['ready']()) {
        return $out;
    }
    require_once __DIR__ . '/importers/' . $def['importer'] . '.php';
    $pdo    = Database::getInstance();
    $soon   = time() + SD_PHOTO_RENEW_HOURS * 3600;
    $broken = array_flip(array_map('intval', $carIds));

    $due = [];                                                   // stock id => car id
    $q   = $pdo->prepare("
        SELECT c.id AS car_id, c.image_urls AS listed_photos, s.stock_id, s.image_urls, s.list_image, s.photos_expire_at, s.detail_fetched_at
        FROM {$def['table']} s
        JOIN cars c ON c.source_platform = ? AND c.source_external_id = CONCAT(s.stock_id, ':', s.client_id)
        WHERE s.gone_at IS NULL AND c.status IN ('active', 'paused')
    ");
    $q->execute([$source]);
    foreach ($q->fetchAll() as $r) {
        $listed = json_decode((string) $r['listed_photos'], true) ?: [];
        $until  = sdPhotoFirstExpiry($listed);
        $wrong  = isset($broken[(int) $r['car_id']]);            // found broken although its link should still work
        if (!$wrong && ($until === null || $until > $soon)) {
            continue;
        }
        $out['due']++;
        if (sdPhotoPutOnListing((int) $r['car_id'], $listed, $def['importer']::photosFor($r), $soon, $wrong)) {
            $out['renewed']++;
            if (strtotime((string) $r['photos_expire_at']) > $soon) {
                continue;                                        // else only the stock list's first photo was fresh
            }
        }
        if ($r['detail_fetched_at'] !== null && strtotime((string) $r['detail_fetched_at']) > time() - SD_PHOTO_REREAD_HOURS * 3600) {
            continue;                                            // read just now and not renewed by the group yet
        }
        $due[(string) $r['stock_id']] = (int) $r['car_id'];
    }
    if (!$due) {
        return $out;
    }

    $res = $def['read']($deadline, null, $fetch, array_map('strval', array_keys($due)));
    $out['read']    = $res['read'];
    $out['failed']  = $res['failed'];
    $out['waiting'] = $res['left'];

    foreach (array_chunk(array_keys($due), 500) as $ids) {
        $s = $pdo->prepare("
            SELECT stock_id, image_urls, list_image, photos_expire_at FROM {$def['table']}
            WHERE stock_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
        ");
        $s->execute(array_map('strval', $ids));
        $now = $pdo->prepare('SELECT image_urls FROM cars WHERE id = ?');
        foreach ($s->fetchAll() as $r) {
            $carId = $due[(string) $r['stock_id']];
            $now->execute([$carId]);
            $listed = json_decode((string) $now->fetchColumn(), true) ?: [];
            $wrong = isset($broken[$carId]);
            if (sdPhotoPutOnListing($carId, $listed, $def['importer']::photosFor($r), $soon, $wrong)
                && ($wrong || sdPhotoFirstExpiry($listed) <= $soon)) {      // else counted above, with its first photo
                $out['renewed']++;
            }
        }
    }
    $out['renewed'] = min($out['renewed'], $out['due']);
    return $out;
}

/**
 * Put renewed photo links on a listing, when they last past $soon and longer than the ones it has (or there are more of
 * them, or $anyway: the listing's own don't open). Its "updated" time stays as it is: nothing about the car changed.
 * @return bool changed
 */
function sdPhotoPutOnListing(int $carId, array $listed, array $fresh, int $soon, bool $anyway = false): bool
{
    $new = sdPhotoFirstExpiry($fresh);
    $old = sdPhotoFirstExpiry($listed);
    if (!$fresh || $new === null || $new <= $soon) {
        return false;
    }
    if (!$anyway && $old !== null && $new <= $old && count($fresh) <= count($listed)) {
        return false;
    }
    $json = json_encode(array_values($fresh), JSON_UNESCAPED_SLASHES);
    $s = Database::getInstance()->prepare('UPDATE cars SET image_urls = ?, source_image_urls = ?, updated_at = updated_at WHERE id = ?');
    $s->execute([$json, $json, $carId]);
    return $s->rowCount() > 0;
}

/**
 * Have these cars' pages read again first in their group's next nightly job, because their main photo is gone: the
 * group has replaced it. Never touches the listing itself. @return int cars queued
 */
function sdPhotoQueueReread(string $source, array $externalIds): int
{
    if (!isset(SD_PHOTO_REREAD[$source]) || !$externalIds) {
        return 0;
    }
    [$table, $cols] = SD_PHOTO_REREAD[$source];
    if (!sdSchemaHasTables($table)) {
        return 0;
    }
    $keys = array_values(array_unique(array_filter(array_map(
        static fn($x): string => (string) preg_replace('/:[^:]*$/', '', (string) $x), $externalIds), static fn($k) => $k !== '')));
    if (!$keys) {
        return 0;
    }
    $in = implode(',', array_fill(0, count($keys), '?'));
    // An old date, never NULL: NULL would mean "page never read", and such a car isn't listed.
    $s = Database::getInstance()->prepare("
        UPDATE {$table} SET detail_fetched_at = '2000-01-01 00:00:00', detail_attempts = 0
        WHERE gone_at IS NULL AND detail_fetched_at IS NOT NULL
          AND (" . implode(' OR ', array_map(static fn($c) => "CAST({$c} AS CHAR) IN ({$in})", $cols)) . ")
    ");
    $s->execute(array_merge(...array_fill(0, count($cols), $keys)));
    return $s->rowCount();
}

/** A stock source's name for people ("Super Group"). */
function sdPhotoSourceName(string $source): string
{
    require_once __DIR__ . '/imports.php';
    return (string) (sdImporter($source)['label'] ?? ['manual' => 'Cars added by hand', 'csv' => 'Spreadsheet imports'][$source] ?? ucfirst($source));
}

/** The next cars to check for a source, after the last one checked (starting again at the end). */
function sdPhotoNextCars(string $source, int $afterId): array
{
    $pdo  = Database::getInstance();
    $s = $pdo->prepare("
        SELECT id, source_external_id, JSON_UNQUOTE(JSON_EXTRACT(image_urls, '$[0]')) AS photo FROM cars
        WHERE source_platform = ? AND status = 'active' AND id > ? AND COALESCE(JSON_LENGTH(image_urls), 0) > 0
        ORDER BY id LIMIT " . SD_PHOTO_SAMPLE);
    $s->execute([$source, $afterId]);
    $rows = $s->fetchAll();
    if (count($rows) < SD_PHOTO_SAMPLE && $afterId > 0) {
        $s->execute([$source, 0]);
        $have = array_column($rows, 'id');
        foreach ($s->fetchAll() as $r) {
            if (count($rows) < SD_PHOTO_SAMPLE && !in_array($r['id'], $have, true)) {
                $rows[] = $r;
            }
        }
    }
    return $rows;
}

/** Check, repair and note one source. $renewed: links renewed for it earlier in this run. @return string log line */
function sdPhotoCheckSource(string $source, float $deadline, int $renewed): string
{
    $pdo  = Database::getInstance();
    $name = sdPhotoSourceName($source);
    $s = $pdo->prepare('SELECT * FROM photo_checks WHERE source = ?');
    $s->execute([$source]);
    $prev = $s->fetch() ?: ['last_car_id' => 0, 'broken_since' => null, 'alerted_at' => null];

    $cars = sdPhotoNextCars($source, (int) $prev['last_car_id']);
    if (!$cars) {
        return "{$name}: no cars for sale with photos.";
    }
    $byId   = array_column($cars, null, 'id');
    $opens  = sdPhotosOpen(array_map(static fn($c) => (string) $c['photo'], $byId));
    $broken = array_keys(array_filter($opens, static fn($o) => $o === false));
    $queued = 0;

    if ($broken) {
        $before = count($broken);
        if ($source === 'motus' || isset(SD_PHOTO_SIGNED[$source])) {
            if ($source === 'motus') {
                require_once __DIR__ . '/motus_select.php';
                $renewed += sdMotusSelectRenewPhotos(true)['cars'];
            } else {
                $renewed += sdPhotoRenewSigned($source, $deadline, $broken)['renewed'];
            }
            $s = $pdo->prepare("SELECT id, JSON_UNQUOTE(JSON_EXTRACT(image_urls, '$[0]')) FROM cars WHERE id IN (" . implode(',', array_fill(0, $before, '?')) . ')');
            $s->execute($broken);
            $again  = sdPhotosOpen(array_map('strval', $s->fetchAll(PDO::FETCH_KEY_PAIR)));
            $broken = array_keys(array_filter($again, static fn($o) => $o === false));
        } else {
            $queued = sdPhotoQueueReread($source, array_map(static fn($id) => $byId[$id]['source_external_id'], $broken));
        }
    }

    $checked = count(array_filter($opens, static fn($o) => $o !== null));
    $bad     = count($broken);
    $serious = $bad >= SD_PHOTO_ALERT_MIN && $bad >= SD_PHOTO_ALERT_SHARE * max(1, $checked);
    $since   = $serious ? ($prev['broken_since'] ?? date('Y-m-d H:i:s')) : null;
    $alerted = $serious ? $prev['alerted_at'] : null;
    if ($serious && ($alerted === null || strtotime((string) $alerted) < time() - 86400)) {
        sdPhotoTellSuperadmins($name, $bad, $checked);
        $alerted = date('Y-m-d H:i:s');
    }
    $pdo->prepare("
        INSERT INTO photo_checks (source, last_car_id, checked_at, checked, broken, unknown, renewed, broken_since, alerted_at)
        VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE last_car_id = VALUES(last_car_id), checked_at = VALUES(checked_at), checked = VALUES(checked),
            broken = VALUES(broken), unknown = VALUES(unknown), renewed = VALUES(renewed), broken_since = VALUES(broken_since),
            alerted_at = VALUES(alerted_at)
    ")->execute([$source, (int) end($cars)['id'], $checked, $bad, count($cars) - $checked, $renewed, $since, $alerted]);

    return "{$name}: checked {$checked} car(s), " . ($bad ? "{$bad} with a photo that doesn’t open" : 'all photos open')
         . ($queued ? " ({$queued} car page(s) will be read again tonight)" : '')
         . (count($cars) > $checked ? ', ' . (count($cars) - $checked) . ' gave no answer' : '') . '.';
}

/** Notification and email to every superadmin: a source's photos don't open and couldn't be repaired. */
function sdPhotoTellSuperadmins(string $name, int $bad, int $checked): void
{
    require_once __DIR__ . '/cron.php';
    sdCronTellSuperadmins(
        'photo_alert',
        "{$name}: photos aren’t showing",
        "{$bad} of the {$checked} {$name} cars just checked have a photo that doesn’t open, and SalesDesk couldn’t repair the links by "
            . 'itself. Buyers see “Photo coming soon” on them. The dealer group may have changed its website or photo addresses. If '
            . 'it’s still like this tomorrow, it needs looking at: see “Photo links” in Scheduled jobs.',
        '/app/admin/cron#job-photo_links',
        'Open Scheduled jobs'
    );
}

/** The latest check per source, for Admin → Scheduled jobs. @return list<array<string,mixed>> */
function sdPhotoCheckSummary(): array
{
    if (!sdPhotoChecksReady()) {
        return [];
    }
    $rows = Database::getInstance()->query('SELECT * FROM photo_checks ORDER BY broken DESC, source')->fetchAll();
    return array_map(static fn($r) => $r + ['name' => sdPhotoSourceName((string) $r['source'])], $rows);
}

/** The scheduled job. Returns log lines; one source's fault never stops the others. */
function sdPhotoLinksRun(?float $deadline = null): array
{
    $deadline ??= microtime(true) + SD_PHOTO_BUDGET;
    require_once __DIR__ . '/cron.php';
    require_once __DIR__ . '/motus_select.php';
    $lines   = [];
    $renewed = [];
    $errors  = 0;

    // ── 1. Renew what has run out or is about to ──
    try {
        $m = sdMotusSelectRenewPhotos();
        $renewed['motus'] = $m['cars'];
        $lines[] = $m['note'];
    } catch (Throwable $e) {
        $errors++;
        $lines[] = 'Motus: renewing photo links failed. ' . $e->getMessage();
        error_log('[SalesDesk photo links motus] ' . $e->getMessage());
    }
    foreach (SD_PHOTO_SIGNED as $source => $def) {
        try {
            if (sdCronLockBusy($def['job'])) {
                $lines[] = sdPhotoSourceName($source) . ': its stock job is running now and renews the links itself.';
                continue;
            }
            // Half of what's left for the first, so one group's backlog can't use up the other's time.
            $until = $source === array_key_last(SD_PHOTO_SIGNED) ? $deadline - 90 : microtime(true) + max(0.0, $deadline - 90 - microtime(true)) / 2;
            $r = sdPhotoRenewSigned($source, $until);
            $renewed[$source] = $r['renewed'];
            $lines[] = sdPhotoSourceName($source) . ($r['due'] === 0 ? ': no photo links about to run out.'
                : ": {$r['due']} listed car(s) with photo links that ran out or are about to, {$r['renewed']} renewed"
                  . ($r['failed'] ? ", {$r['failed']} car page(s) couldn’t be read" : '')
                  . ($r['waiting'] ? ", {$r['waiting']} left for the next run" : '') . '.');
        } catch (Throwable $e) {
            $errors++;
            $lines[] = sdPhotoSourceName($source) . ': renewing photo links failed. ' . $e->getMessage();
            error_log('[SalesDesk photo links ' . $source . '] ' . $e->getMessage());
        }
    }

    // ── 2–4. Check, repair, tell ──
    if (!sdPhotoChecksReady()) {
        $lines[] = 'Checking photos starts once 0086 has run (Admin → Database updates).';
        return $lines;
    }
    $sources = Database::getInstance()->query("
        SELECT DISTINCT source_platform FROM cars WHERE status = 'active' AND source_platform IS NOT NULL AND source_platform NOT IN ('', 'private')
        ORDER BY source_platform
    ")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($sources as $source) {
        if (microtime(true) >= $deadline) {
            $lines[] = 'Out of time: the other sources are checked next hour.';
            break;
        }
        try {
            $lines[] = sdPhotoCheckSource((string) $source, $deadline, (int) ($renewed[$source] ?? 0));
        } catch (Throwable $e) {
            $errors++;
            $lines[] = sdPhotoSourceName((string) $source) . ': check failed. ' . $e->getMessage();
            error_log('[SalesDesk photo links ' . $source . '] ' . $e->getMessage());
        }
    }
    if ($errors > 0) {
        throw new RuntimeException(implode("\n", $lines));      // shows as failed, and superadmins hear about it
    }
    return $lines;
}
