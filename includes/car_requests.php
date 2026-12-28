<?php
/**
 * SalesDesk — car requests (buyer experience phase 4, 0036).
 *
 * A buyer says what they want (a budget and a car type: body type or make, optionally model, province, new/used)
 * and their email. We send one email to confirm (double opt-in, POPIA); nothing else is sent until they confirm.
 * Then a daily digest (cron/car-requests.php, Admin → Scheduled jobs) lists cars listed since the last check that
 * match, at most SD_REQ_CARS_PER_EMAIL per email, never the same car twice, so a big import doesn't flood anyone.
 *
 * Every email has "Stop these emails" and one-click unsubscribe headers. A request lasts SD_REQ_TTL_DAYS; the digest
 * offers "Keep my request" near the end. A stopped or expired request loses its email address at once; unconfirmed
 * requests are deleted after SD_REQ_PENDING_DAYS.
 *
 * Attribution: a request made on a broker's desk remembers the desk; matching cars that desk lists link through it.
 */

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/vip_network.php';
require_once __DIR__ . '/listing-helpers.php';
require_once __DIR__ . '/vehicle_vocab.php';
require_once __DIR__ . '/vehicle_taxonomy.php';   // provinces, body types, price steps
require_once __DIR__ . '/buyer_search.php';
require_once __DIR__ . '/buyer_mail.php';

const SD_REQ_TTL_DAYS       = 90;
const SD_REQ_PENDING_DAYS   = 7;
const SD_REQ_PER_EMAIL      = 5;     // open requests (waiting, active or paused) one address may have
const SD_REQ_CARS_PER_EMAIL = 6;
const SD_REQ_PER_RUN        = 400;   // requests checked per run of the daily job
const SD_REQ_PROVINCES      = SD_TAX_PROVINCES;   // the taxonomy's list and order (includes/vehicle_taxonomy.php)

function sdCarRequestsReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('car_requests');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Check what the buyer asked for. Returns [ok, message|criteria] where criteria has make, model, body_type,
 * condition_type, price_min, price_max, province (null when not given).
 */
function sdCarRequestCriteria(array $in): array
{
    $int = static fn($v) => (isset($v) && $v !== '' && is_numeric($v) && (int) $v > 0) ? min((int) $v, 50000000) : null;
    $c = [
        'make'           => null,
        'model'          => null,
        'body_type'      => null,
        'condition_type' => in_array($in['condition_type'] ?? '', ['new', 'used', 'demo'], true) ? $in['condition_type'] : null,
        'price_min'      => $int($in['price_min'] ?? null),
        'price_max'      => $int($in['price_max'] ?? null),
        'province'       => in_array($in['province'] ?? '', SD_REQ_PROVINCES, true) ? $in['province'] : null,
    ];
    $body = trim((string) ($in['body_type'] ?? ''));
    if ($body !== '') {
        [$canon, $known] = sdVocabBodyType($body);
        if (!$known || !in_array($canon, sdVocabBodyTypes(), true)) {
            return [false, 'Please choose a body type from the list.'];
        }
        $c['body_type'] = $canon;
    }
    $make = trim((string) ($in['make'] ?? ''));
    if ($make !== '') {
        $c['make'] = sdVocabMatchMake($make) ?? mb_substr($make, 0, 60);
        $model = trim((string) ($in['model'] ?? ''));
        if ($model !== '') {
            $n = sdVocabNormalise($c['make'], $model, '');
            $c['model'] = mb_substr($n['model'], 0, 100);
        }
    }
    if ($c['price_min'] !== null && $c['price_max'] !== null && $c['price_min'] > $c['price_max']) {
        [$c['price_min'], $c['price_max']] = [$c['price_max'], $c['price_min']];
    }
    if ($c['price_max'] === null) {
        return [false, 'Please choose your budget (the most you want to spend).'];
    }
    if ($c['body_type'] === null && $c['make'] === null) {
        return [false, 'Please choose a body type or a make, so we know what kind of car to look for.'];
    }
    return [true, $c];
}

/** What a request is for, in words ("Toyota Hilux bakkies under R400 000 in Gauteng"). */
function sdCarRequestLabel(array $r): string
{
    $p = array_filter([
        'make'      => $r['make'] ?? null,
        'model'     => $r['model'] ?? null,
        'body_type' => !empty($r['body_type']) ? [$r['body_type']] : null,
        'condition' => $r['condition_type'] ?? null,
        'price_min' => isset($r['price_min']) && $r['price_min'] !== null ? (int) $r['price_min'] : null,
        'price_max' => isset($r['price_max']) && $r['price_max'] !== null ? (int) $r['price_max'] : null,
        'province'  => $r['province'] ?? null,
    ], static fn($v) => $v !== null && $v !== '');
    return sdSearchLabel($p) ?: 'Cars';
}

/** The browse page with the request's filters (through its desk when it has one). */
function sdCarRequestBrowsePath(array $r): string
{
    $q = array_filter([
        'make'        => $r['make'] ?: null,
        'model'       => $r['make'] && $r['model'] ? $r['model'] : null,
        'body_type'   => $r['body_type'] ? [$r['body_type']] : null,
        'condition'   => $r['condition_type'] ?: null,
        'price_min'   => $r['price_min'] ?: null,
        'price_max'   => $r['price_max'] ?: null,
        'province'    => $r['province'] ?: null,
        'sort'        => 'newest',
    ]);
    $base = '/cars-for-sale/';
    if (!empty($r['salesdesk_id'])) {
        $st = Database::getInstance()->prepare("SELECT slug FROM salesdesks WHERE id = ? AND is_active = 1");
        $st->execute([(int) $r['salesdesk_id']]);
        if ($slug = $st->fetchColumn()) {
            $base = '/' . $slug . '/';
            unset($q['province']);   // a desk page filters by its own stock
        }
    }
    return $base . '?' . preg_replace('/%5B\d+%5D=/', '%5B%5D=', http_build_query($q));
}

/**
 * Make a request (from the form on Cars for sale or a desk) and send the confirmation email.
 * Returns [ok, message].
 */
function sdCarRequestCreate(array $in, string $email, bool $consent, ?int $deskId): array
{
    if (!sdCarRequestsReady()) {
        return [false, 'Car requests aren’t switched on yet. Please try again soon.'];
    }
    $email = mb_strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
        return [false, 'Please enter a valid email address.'];
    }
    if (!$consent) {
        return [false, 'Please tick the box so we may email you matching cars.'];
    }
    [$ok, $c] = sdCarRequestCriteria($in);
    if (!$ok) {
        return [false, $c];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT COUNT(*) FROM car_requests WHERE email = ? AND status IN ('pending', 'active', 'paused')");
    $st->execute([$email]);
    if ((int) $st->fetchColumn() >= SD_REQ_PER_EMAIL) {
        return [false, 'This email already has ' . SD_REQ_PER_EMAIL . ' car requests. Stop one from its email first.'];
    }
    if (!sdBuyerEmailAllowed('request', 6)) {
        return [false, 'That’s a lot of requests from here. Please try again in an hour.'];
    }
    if ($deskId) {
        $d = $pdo->prepare("SELECT id FROM salesdesks WHERE id = ? AND is_active = 1");
        $d->execute([$deskId]);
        $deskId = $d->fetchColumn() ? $deskId : null;
    }
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("
        INSERT INTO car_requests (token, email, status, make, model, body_type, condition_type, price_min, price_max, province,
                                  salesdesk_id, consent_at, created_at)
        VALUES (?, ?, 'pending', ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
    ")->execute([$token, $email, $c['make'], $c['model'], $c['body_type'], $c['condition_type'], $c['price_min'],
                 $c['price_max'], $c['province'], $deskId]);

    $label = sdCarRequestLabel($c);
    $e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $url   = sdSiteUrl('/car-requests/?t=' . $token);
    $body  = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">Confirm your car request</h1>'
           . '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 6px;">You asked SalesDesk to email you when this is listed:</p>'
           . '<p style="font-size:16px;font-weight:700;color:#0f172a;margin:0 0 18px;">' . $e($label) . '</p>'
           . '<a href="' . $e($url) . '" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;padding:12px 24px;border-radius:8px;text-decoration:none;">Confirm my request</a>'
           . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:18px 0 0;">We send at most one short email a day, only when new matching cars are listed, for '
           . SD_REQ_TTL_DAYS . ' days. Every email has a link to stop them.</p>';
    $footer = 'Someone asked SalesDesk to email this address about cars for sale. If it wasn’t you, ignore this email: without confirmation<br>'
            . 'we send nothing else and delete the request within ' . SD_REQ_PENDING_DAYS . ' days.';
    $sent = sdBuyerMail($email, 'Confirm your car request — SalesDesk', $body, $footer, null, 'Confirm: ' . $url);
    if (!$sent) {
        // Nothing to confirm without the email: remove the request so trying again doesn't leave duplicates.
        $pdo->prepare("DELETE FROM car_requests WHERE token = ? AND status = 'pending'")->execute([$token]);
    }
    return $sent
        ? [true, 'Check your email: confirm the request and we’ll let you know when a matching car is listed.']
        : [false, 'We couldn’t send the confirmation email right now. Please try again later.'];
}

/** A request by its secret link token, or null. */
function sdCarRequestByToken(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $token) || !sdCarRequestsReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM car_requests WHERE token = ?");
    $st->execute([$token]);
    return $st->fetch() ?: null;
}

/** Confirm (pending → active, for SD_REQ_TTL_DAYS). Returns [ok, message]. */
function sdCarRequestConfirm(string $token): array
{
    $r = sdCarRequestByToken($token);
    if (!$r) {
        return [false, 'This link isn’t valid any more.'];
    }
    if ($r['status'] === 'active') {
        return [true, 'Your request is already on.'];
    }
    if ($r['status'] !== 'pending' || !$r['email']) {
        return [false, 'This request was stopped. Make a new one on SalesDesk any time.'];
    }
    Database::getInstance()->prepare("
        UPDATE car_requests SET status = 'active', confirmed_at = NOW(), last_checked_at = NOW(),
               expires_at = NOW() + INTERVAL " . SD_REQ_TTL_DAYS . " DAY
        WHERE id = ?
    ")->execute([$r['id']]);
    return [true, 'Done. We’ll email you when a matching car is listed.'];
}

/** Keep an active request for another SD_REQ_TTL_DAYS. */
function sdCarRequestKeep(string $token): array
{
    $r = sdCarRequestByToken($token);
    if (!$r || $r['status'] !== 'active') {
        return [false, 'Only a request that’s on can be kept.'];
    }
    Database::getInstance()->prepare("UPDATE car_requests SET expires_at = NOW() + INTERVAL " . SD_REQ_TTL_DAYS . " DAY WHERE id = ?")
        ->execute([$r['id']]);
    return [true, 'Kept for another ' . SD_REQ_TTL_DAYS . ' days.'];
}

/** Stop a request: no more emails, and the email address is removed at once. */
function sdCarRequestStop(string $token): array
{
    $r = sdCarRequestByToken($token);
    if (!$r) {
        return [false, 'This link isn’t valid any more.'];
    }
    if (in_array($r['status'], ['stopped', 'expired'], true)) {
        return [true, 'This request is already stopped.'];
    }
    Database::getInstance()->prepare("UPDATE car_requests SET status = 'stopped', email = NULL, stopped_at = NOW() WHERE id = ?")
        ->execute([$r['id']]);
    return [true, 'Stopped. We won’t email you about it again, and we’ve removed your email address.'];
}

/**
 * New cars matching a request: listed from $since up to (not including) $until, not sent before. Returns [cars (at most $limit, newest first),
 * total].
 */
function sdCarRequestMatches(array $r, string $since, ?string $until = null, int $limit = SD_REQ_CARS_PER_EMAIL): array
{
    $w = ["c.status = 'active'", 'd.is_active = 1', sdPublicCarSql('c'), 'c.created_at >= ?',
          'NOT EXISTS (SELECT 1 FROM car_request_matches m WHERE m.request_id = ? AND m.car_id = c.id)'];
    $v = [$since, (int) $r['id']];
    if ($until !== null) { $w[] = 'c.created_at < ?'; $v[] = $until; }
    if ($r['make']) {
        $vars = sdVocabMakeVariants($r['make']);
        $w[] = 'c.make IN (' . implode(',', array_fill(0, count($vars), '?')) . ')';
        array_push($v, ...$vars);
        if ($r['model']) { $w[] = '(c.model = ? OR c.model LIKE ?)'; array_push($v, $r['model'], $r['model'] . ' %'); }
    }
    if ($r['body_type'])      { $w[] = 'c.body_type = ?';      $v[] = $r['body_type']; }
    if ($r['condition_type']) { $w[] = 'c.condition_type = ?'; $v[] = $r['condition_type']; }
    if ($r['price_min'])      { $w[] = 'c.price >= ?';         $v[] = (int) $r['price_min']; }
    if ($r['price_max'])      { $w[] = 'c.price <= ?';         $v[] = (int) $r['price_max']; }
    if ($r['province'])       { $w[] = 'a.province = ?';       $v[] = $r['province']; }
    $from = "FROM cars c JOIN dealers d ON d.id = c.dealer_id LEFT JOIN addresses a ON a.id = d.address_id WHERE " . implode(' AND ', $w);
    $pdo  = Database::getInstance();
    $cnt  = $pdo->prepare("SELECT COUNT(*) {$from}");
    $cnt->execute($v);
    $total = (int) $cnt->fetchColumn();
    if ($total === 0) {
        return [[], 0];
    }
    $st = $pdo->prepare("
        SELECT c.id, c.slug AS car_slug, c.make, c.model, c.variant, c.year, c.price, c.mileage, c.transmission, c.fuel_type,
               c.image_urls, a.city AS dealer_city
        {$from} ORDER BY c.created_at DESC LIMIT " . max(1, $limit)
    );
    $st->execute($v);
    return [sdAttachFirstDesks($pdo, $st->fetchAll()), $total];
}

/** A car's link for a request: through the request's desk when that desk lists it. */
function sdCarRequestCarPath(array $r, array $car): string
{
    static $deskSlug = [];
    $deskId = (int) ($r['salesdesk_id'] ?? 0);
    if ($deskId) {
        $st = Database::getInstance()->prepare("
            SELECT sd.slug FROM broker_inventory bi JOIN salesdesks sd ON sd.id = bi.salesdesk_id
            WHERE bi.car_id = ? AND bi.salesdesk_id = ? AND sd.is_active = 1
        ");
        $st->execute([(int) $car['id'], $deskId]);
        if ($slug = $st->fetchColumn()) {
            return '/cars-for-sale/' . rawurlencode($slug) . '/' . rawurlencode((string) $car['car_slug']) . '/';
        }
    }
    return html_entity_decode(sdCarUrl($car), ENT_QUOTES);
}

/** Send one digest. Returns true when sent. */
function sdCarRequestSendDigest(array $r, array $cars, int $total): bool
{
    $e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $label  = sdCarRequestLabel($r);
    $manage = sdSiteUrl('/car-requests/?t=' . $r['token']);
    $oneClk = sdSiteUrl('/api/email/car-request-unsubscribe.php?t=' . $r['token']);
    $rows   = '';
    foreach ($cars as $c) {
        $imgs  = json_decode((string) ($c['image_urls'] ?? '[]'), true) ?: [];
        $src   = !empty($imgs[0]) ? (preg_match('#^https?://#i', (string) $imgs[0]) ? (string) $imgs[0] : sdSiteUrl('/' . ltrim((string) $imgs[0], '/'))) : '';
        $img   = $src !== '' ? '<img src="' . $e($src) . '" width="96" height="72" alt="" style="display:block;width:96px;height:72px;object-fit:cover;border-radius:6px;">' : '';
        $bits  = array_filter([
            $c['mileage'] !== null ? number_format((int) $c['mileage'], 0, '.', ' ') . ' km' : '',
            (string) $c['transmission'], (string) $c['dealer_city'],
        ]);
        $url   = sdSiteUrl(sdCarRequestCarPath($r, $c) . '?via=salesdesk');   // 0081: our email brought them, not the desk in the address
        $rows .= '<tr><td width="108" style="padding:10px 12px 10px 0;border-bottom:1px solid #e2e8f0;vertical-align:top;">' . $img . '</td>'
               . '<td style="padding:10px 0;border-bottom:1px solid #e2e8f0;vertical-align:top;">'
               . '<a href="' . $e($url) . '" style="font-size:15px;font-weight:700;color:#0f172a;text-decoration:none;">' . $e(trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model'])) . '</a>'
               . ($c['variant'] ? '<div style="font-size:13px;color:#64748b;">' . $e($c['variant']) . '</div>' : '')
               . '<div style="font-size:13px;color:#64748b;">' . $e(implode(' · ', $bits)) . '</div>'
               . '<div style="font-size:15px;font-weight:700;color:#0f172a;margin-top:4px;">R&nbsp;' . number_format((float) $c['price'], 0, '.', '&nbsp;') . '</div>'
               . '</td></tr>';
    }
    $more   = $total > count($cars) ? '<p style="font-size:14px;color:#334155;margin:14px 0 0;">And ' . ($total - count($cars)) . ' more.</p>' : '';
    $browse = sdSiteUrl(sdCarRequestBrowsePath($r));
    $daysLeft = $r['expires_at'] ? (int) floor((strtotime((string) $r['expires_at']) - time()) / 86400) : SD_REQ_TTL_DAYS;
    $keep   = $daysLeft <= 14
        ? '<p style="font-size:14px;color:#334155;line-height:1.6;margin:18px 0 0;">Your request ends in ' . max(0, $daysLeft) . ' day' . ($daysLeft === 1 ? '' : 's')
          . '. Still looking? <a href="' . $e($manage) . '" style="color:#0f4c9e;font-weight:600;">Keep my request</a></p>'
        : '';
    $n      = $total;
    $body   = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 6px;">' . $n . ' new car' . ($n === 1 ? '' : 's') . ' for your request</h1>'
            . '<p style="font-size:14px;color:#475569;margin:0 0 10px;">' . $e($label) . '</p>'
            . '<table width="100%" cellpadding="0" cellspacing="0">' . $rows . '</table>' . $more
            . '<p style="margin:20px 0 0;"><a href="' . $e($browse) . '" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;padding:12px 24px;border-radius:8px;text-decoration:none;">See all matching cars</a></p>'
            . $keep
            . '<p style="font-size:12px;color:#94a3b8;line-height:1.6;margin:22px 0 0;">'
            . '<a href="' . $e($manage) . '" style="color:#64748b;">Change or stop this request</a></p>';
    $footer = 'You asked SalesDesk to email you when cars like these are listed, and confirmed it. '
            . '<a href="' . $e($manage) . '" style="color:#94a3b8;">Stop these emails</a>.';
    $subject = $n . ' new car' . ($n === 1 ? '' : 's') . ': ' . $label;
    return sdBuyerMail((string) $r['email'], mb_substr($subject, 0, 120), $body, $footer, $oneClk,
        "See all matching cars: {$browse}\nChange or stop this request: {$manage}");
}

/** The daily job (cron/car-requests.php). Returns log lines. */
function sdCarRequestsRun(): array
{
    if (!sdCarRequestsReady()) {
        return ['Car requests: database update 0036 not run yet; nothing to do.'];
    }
    $pdo = Database::getInstance();
    $expired = $pdo->exec("UPDATE car_requests SET status = 'expired', email = NULL, stopped_at = NOW()
                           WHERE status = 'active' AND expires_at < NOW()");
    $dropped = $pdo->exec("DELETE FROM car_requests WHERE status = 'pending' AND created_at < NOW() - INTERVAL " . SD_REQ_PENDING_DAYS . " DAY");

    $reqs = $pdo->query("
        SELECT * FROM car_requests
        WHERE status = 'active' AND email IS NOT NULL
        ORDER BY COALESCE(last_checked_at, confirmed_at) ASC
        LIMIT " . SD_REQ_PER_RUN
    )->fetchAll();
    $sent = $checked = $failed = 0;
    $now  = (string) $pdo->query('SELECT NOW()')->fetchColumn();   // the database's clock, like cars.created_at
    $mark  = $pdo->prepare("INSERT IGNORE INTO car_request_matches (request_id, car_id, sent_at) VALUES (?, ?, NOW())");
    $touch = $pdo->prepare("UPDATE car_requests SET last_checked_at = ? WHERE id = ?");
    $done  = $pdo->prepare("UPDATE car_requests SET last_sent_at = NOW() WHERE id = ?");
    foreach ($reqs as $r) {
        $checked++;
        $since = (string) ($r['last_checked_at'] ?? $r['confirmed_at']);
        [$cars, $total] = sdCarRequestMatches($r, $since, $now);   // [since, now): no gaps, no repeats
        if ($cars) {
            if (sdCarRequestSendDigest($r, $cars, $total)) {
                foreach ($cars as $c) {
                    $mark->execute([(int) $r['id'], (int) $c['id']]);
                }
                $done->execute([(int) $r['id']]);
                $sent++;
            } else {
                $failed++;
                continue;   // try again next run (last_checked_at not moved)
            }
        }
        $touch->execute([$now, (int) $r['id']]);
    }
    return [
        "Car requests: {$checked} checked, {$sent} emails sent" . ($failed ? ", {$failed} failed (retried next run)" : '') . '.',
        "Car requests: {$expired} expired, {$dropped} unconfirmed removed.",
    ];
}
