<?php
/**
 * SalesDesk — Analytics: counting traffic, and reading it back (0074). Decision: docs/decisions/analytics.md.
 *
 * Counting. Everything counts a person ONCE A DAY: a car shown to the same person ten times today is 1, opened five
 * times is 1. So figures add up over any period, and refreshing a page can't inflate them. Reported by the browser
 * (assets/js/car-activity.js → api/cars/activity.php; desk visits: assets/js/desk-visit.js → api/salesdesks/visit.php),
 * so bots that don't run scripts never count. Not counted: known bots, and anyone signed in to the portal (brokers,
 * dealerships, execs, admins) or whose browser has been: they aren't buyers.
 *
 * Which desk gets it: the desk in the address, or the broker's link (?ref=) the buyer used. 0 = straight on SalesDesk.
 *
 * analytics_daily and analytics_visits hold totals only. analytics_seen (who was counted today) holds a scrambled code
 * that changes every day and is deleted after a day (sdAnPrune(), nightly).
 *
 * Reading. sdAnReport($scope, $period): $scope is one of
 *   sdAnScopeDesk($deskId)                      a broker's whole desk
 *   sdAnScopeDesk($deskId, $dealerId, $exec)    a dealership's (or exec's) cars on that desk
 *   sdAnScopeDealer($dealerId)                  all cars of a dealership
 *   sdAnScopeExec($exec)                        the cars an exec listed, and the leads assigned to them
 *   sdAnScopeAll() / sdAnScopePortfolio($admin) all of SalesDesk / the dealerships an admin manages (analytics_admin.php)
 * Enquiries and sales come from `leads`, back to the first one. Who may see what (Sfiso, 27 Dec 2026): dealerships and
 * execs see all of any broker's analytics; never a broker's earnings, and never buyers' details.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/desk_visits.php';       // sdDeskVisitIsBot()
require_once __DIR__ . '/private_sellers.php';   // sdNotPrivateCarSql()
require_once __DIR__ . '/lead_confirm.php';      // confirmed enquiries (0054)

const SD_AN_MAX_SHOWN = 60;   // cars in one report from a page

/** analytics_seen.kind */
const SD_AN_KIND_SOURCE = 0;
const SD_AN_KIND_DESK   = 1;
const SD_AN_KIND_DEALER = 2;
const SD_AN_KIND_EXEC   = 3;
const SD_AN_KIND_SITE   = 4;   // 0078
const SD_AN_KINDS = ['shown' => 10, 'views' => 11, 'whatsapp' => 12, 'enquire' => 13, 'shares' => 14, 'saves' => 15, 'photos' => 16];

/** Where visitors came from: code => label. */
const SD_AN_SOURCES = [
    'direct'    => 'Direct, or a link in an app',
    'salesdesk' => 'SalesDesk’s own pages',
    'google'    => 'Google',
    'search'    => 'Other search engines',
    'whatsapp'  => 'WhatsApp',
    'facebook'  => 'Facebook',
    'instagram' => 'Instagram',
    'tiktok'    => 'TikTok',
    'x'         => 'X',
    'youtube'   => 'YouTube',
    'other'     => 'Other websites',
];

/** The periods, in Sfiso's words: key => [label, days (null = all time), "vs the …" text, bar unit]. */
const SD_AN_PERIODS = [
    '1'   => ['Day', 1, 'the day before', 'day'],   // today, or any earlier day: the key is then the date itself (Y-m-d)
    '7'   => ['Week', 7, 'the week before', 'day'],
    '30'  => ['Month', 30, 'the 30 days before', 'day'],
    '90'  => ['90 days', 90, 'the 90 days before', 'week'],
    '180' => ['6 months', 180, 'the 6 months before', 'week'],
    '365' => ['Year', 365, 'the year before', 'month'],
    'all' => ['All time', null, '', 'month'],
];

function sdAnReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('analytics_daily', 'analytics_visits', 'analytics_seen');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The first day traffic was counted (Y-m-d), or null before 0074 has run. */
function sdAnSince(): ?string
{
    if (!sdAnReady()) {
        return null;
    }
    $v = getPlatformConfig('analytics_since', '');
    return preg_match('/^\d{4}-\d\d-\d\d$/', $v) ? $v : null;
}

/** The first day visits to SalesDesk as a whole were counted (Y-m-d), or null before 0078 has run. */
function sdAnSiteSince(): ?string
{
    if (!sdAnReady()) {
        return null;
    }
    $v = getPlatformConfig('analytics_site_since', '');
    return preg_match('/^\d{4}-\d\d-\d\d$/', $v) ? $v : null;
}

/** Today on the database's clock, which every count uses. */
function sdAnToday(): string
{
    static $d = null;
    return $d ??= (string) Database::getInstance()->query('SELECT CURDATE()')->fetchColumn();
}

// ============================================================
// COUNTING
// ============================================================

/** Does this browser count? Not bots, and nobody who works on SalesDesk. $visitor: sdVisitorPeek() / initVisitorSession(). */
function sdAnCounts(array $visitor): bool
{
    return sdAnReady()
        && !sdDeskVisitIsBot((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))
        && empty($_SESSION['user_id'])
        && empty($visitor['user_id']);
}

function sdAnHash(string $what): string
{
    static $salt = null;
    $salt ??= getPlatformConfig('analytics_salt', '') ?: 'sd-analytics';
    return substr(hash_hmac('sha256', sdAnToday() . '|' . $what, $salt, true), 0, 16);
}

/** This browser's code for today: from its visitor record, or (a first visit to a list) its connection and browser. */
function sdAnWho(array $visitor): string
{
    return !empty($visitor['id']) ? sdAnHash('v' . (int) $visitor['id']) : sdAnWhoByConnection();
}

function sdAnWhoByConnection(): string
{
    return sdAnHash('c' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

/**
 * Mark something as counted for this browser today. False when it already was.
 */
function sdAnFirst(string $who, int $kind, int $a = 0, int $b = 0, ?string $source = null): bool
{
    $st = Database::getInstance()->prepare("INSERT IGNORE INTO analytics_seen (day, who, kind, a, b, source) VALUES (CURDATE(), ?, ?, ?, ?, ?)");
    $st->execute([$who, $kind, $a, $b, $source]);
    return $st->rowCount() === 1;
}

/**
 * A source code from what the browser reported: a ?via= tag on a link we made, the host of the page before, 'internal'
 * for one of our own pages, or '' for none.
 */
function sdAnSource(string $from): string
{
    $from = strtolower(trim($from));
    if ($from === '') {
        return 'direct';
    }
    if ($from === 'internal') {
        return 'salesdesk';
    }
    if (isset(SD_AN_SOURCES[$from])) {
        return $from;
    }
    return match (true) {
        (bool) preg_match('/(^|\.)google\.|(^|\.)googlequicksearchbox$/', $from)                       => 'google',
        (bool) preg_match('/(^|\.)(bing|yahoo|duckduckgo|ecosia|yandex|brave|startpage)\./', $from)    => 'search',
        (bool) preg_match('/(^|\.)(whatsapp\.com|whatsapp|wa\.me|wl\.co)$/', $from)                    => 'whatsapp',
        (bool) preg_match('/(^|\.)(facebook\.com|fb\.com|fb\.me|messenger\.com|katana|orca)$/', $from) => 'facebook',
        (bool) preg_match('/(^|\.)instagram(\.com|\.android)?$/', $from)                               => 'instagram',
        (bool) preg_match('/(^|\.)tiktok\.com$/', $from)                                               => 'tiktok',
        (bool) preg_match('/(^|\.)(twitter\.com|x\.com|t\.co)$/', $from)                               => 'x',
        (bool) preg_match('/(^|\.)(youtube\.com|youtu\.be)$/', $from)                                  => 'youtube',
        default                                                                                        => 'other',
    };
}

/** Remember how this browser arrived today (the first outside page wins), for the visits it leads to. */
function sdAnArrived(array $visitor, string $from): void
{
    $src = sdAnSource($from);
    if ($src === 'direct' || $src === 'salesdesk') {
        return;
    }
    sdAnFirst(sdAnWho($visitor), SD_AN_KIND_SOURCE, 0, 0, $src);
}

/** How this browser arrived today, looked up by its visitor record, then by its connection; null when not known. */
function sdAnArrivedFrom(array $visitor): ?string
{
    $st = Database::getInstance()->prepare("SELECT source FROM analytics_seen WHERE day = CURDATE() AND who IN (?, ?) AND kind = 0
                                            ORDER BY who = ? DESC LIMIT 1");
    $who = sdAnWho($visitor);
    $st->execute([$who, sdAnWhoByConnection(), $who]);
    return $st->fetchColumn() ?: null;
}

function sdAnAddVisit(string $scope, int $scopeId, int $dealerId, string $source): void
{
    Database::getInstance()->prepare("INSERT INTO analytics_visits (scope, scope_id, dealer_id, day, source, visits) VALUES (?, ?, ?, CURDATE(), ?, 1)
                                      ON DUPLICATE KEY UPDATE visits = visits + 1")->execute([$scope, $scopeId, $dealerId, $source]);
}

/**
 * Someone on any public page: one visit to SalesDesk a day (0078). A first page is often counted by the connection,
 * before the browser has a visitor record; when the record appears later that day, the same person isn't counted twice.
 */
function sdAnSiteVisit(array $visitor, string $from): void
{
    if (sdAnSiteSince() === null || !sdAnFirst(sdAnWho($visitor), SD_AN_KIND_SITE)) {
        return;
    }
    if (!empty($visitor['id'])) {
        $st = Database::getInstance()->prepare('DELETE FROM analytics_seen WHERE day = CURDATE() AND who = ? AND kind = ?');
        $st->execute([sdAnWhoByConnection(), SD_AN_KIND_SITE]);
        if ($st->rowCount() > 0) {
            return;   // counted a moment ago, by the connection
        }
    }
    $src = sdAnSource($from);
    sdAnAddVisit('site', 0, 0, $src === 'direct' || $src === 'salesdesk' ? (sdAnArrivedFrom($visitor) ?? 'direct') : $src);
}

/** A visit to a desk's own pages (api/salesdesks/visit.php, which has already turned away the broker's own browser). */
function sdAnDeskVisit(int $deskId, array $visitor, string $from): void
{
    if ($deskId <= 0 || empty($visitor['id']) || !sdAnCounts($visitor)) {
        return;
    }
    sdAnArrived($visitor, $from);
    sdAnSiteVisit($visitor, $from);
    if (sdAnFirst(sdAnWho($visitor), SD_AN_KIND_DESK, $deskId)) {
        // From another SalesDesk page: that's the answer for a desk. No page before: how they arrived today, if known.
        $src = sdAnSource($from);
        sdAnAddVisit('desk', $deskId, 0, $src === 'direct' ? (sdAnArrivedFrom($visitor) ?? 'direct') : $src);
    }
}

/**
 * The dealership stock among these cars, with the desk each was shown on.
 *
 * @param array<int, string|int> $wanted car id => desk slug (string), desk id (int) or '' / 0 for no desk
 * @return list<array{car:int, desk:int, dealer:int, exec:int}> cars that exist, are for sale and are on that desk
 */
function sdAnResolveCars(array $wanted): array
{
    if (!$wanted) {
        return [];
    }
    $pdo = Database::getInstance();
    $ids = array_map('intval', array_keys($wanted));
    $in  = implode(',', $ids);
    $cars = $pdo->query("SELECT c.id, c.dealer_id, COALESCE(c.uploaded_by_exec_id, 0) AS exec_id FROM cars c
                         WHERE c.id IN ({$in}) AND c.status = 'active' AND " . sdNotPrivateCarSql('c'))->fetchAll(PDO::FETCH_UNIQUE);
    $desks = [];
    if (array_filter($wanted, static fn($d): bool => (string) $d !== '' && $d !== 0)) {
        foreach ($pdo->query("SELECT bi.car_id, sd.id, sd.slug FROM broker_inventory bi JOIN salesdesks sd ON sd.id = bi.salesdesk_id AND sd.is_active = 1
                              WHERE bi.car_id IN ({$in})") as $r) {
            $desks[(int) $r['car_id']][(string) $r['slug']] = (int) $r['id'];
        }
    }
    $out = [];
    foreach ($wanted as $carId => $desk) {
        if (!isset($cars[$carId])) {
            continue;
        }
        $deskId = 0;
        if (is_int($desk) && $desk > 0) {
            $deskId = in_array($desk, $desks[$carId] ?? [], true) ? $desk : -1;
        } elseif (is_string($desk) && $desk !== '') {
            $deskId = $desks[$carId][$desk] ?? -1;
        }
        if ($deskId >= 0) {
            $out[] = ['car' => (int) $carId, 'desk' => $deskId, 'dealer' => (int) $cars[$carId]['dealer_id'], 'exec' => (int) $cars[$carId]['exec_id']];
        }
    }
    return $out;
}

/**
 * Count one thing ($what: a key of SD_AN_KINDS) for these cars, once a day per person.
 * @param list<array{car:int, desk:int, dealer:int, exec:int}> $cars from sdAnResolveCars()
 */
function sdAnCountCars(string $what, array $cars, array $visitor): int
{
    $kind = SD_AN_KINDS[$what] ?? null;   // also the column name: only these words ever reach the SQL
    if ($kind === null || !$cars) {
        return 0;
    }
    $who = sdAnWho($visitor);
    $new = array_values(array_filter($cars, static fn(array $c): bool => sdAnFirst($who, $kind, $c['car'], $c['desk'])));
    if ($new) {
        $args = [];
        foreach ($new as $c) {
            array_push($args, $c['car'], $c['desk'], $c['dealer'], $c['exec']);
        }
        Database::getInstance()->prepare("INSERT INTO analytics_daily (day, car_id, desk_id, dealer_id, exec_id, {$what}) VALUES "
            . implode(',', array_fill(0, count($new), '(CURDATE(), ?, ?, ?, ?, 1)'))
            . " ON DUPLICATE KEY UPDATE {$what} = {$what} + 1")->execute($args);
    }
    return count($new);
}

/** Someone opened a car: the view, and a visit to the dealership's and the exec's cars. */
function sdAnCarView(array $car, array $visitor, string $from): void
{
    sdAnArrived($visitor, $from);
    sdAnCountCars('views', [$car], $visitor);
    $who = sdAnWho($visitor);
    $src = null;
    $source = static function () use (&$src, $visitor): string {
        return $src ??= (sdAnArrivedFrom($visitor) ?? 'direct');
    };
    if (sdAnFirst($who, SD_AN_KIND_DEALER, $car['dealer'])) {
        sdAnAddVisit('dealer', $car['dealer'], 0, $source());
    }
    if ($car['exec'] > 0 && sdAnFirst($who, SD_AN_KIND_EXEC, $car['exec'], $car['dealer'])) {
        sdAnAddVisit('exec', $car['exec'], $car['dealer'], $source());
    }
}

/** Nightly: forget who was counted before today. Returns rows deleted. */
function sdAnPrune(): int
{
    return sdAnReady() ? (int) Database::getInstance()->exec("DELETE FROM analytics_seen WHERE day < CURDATE()") : 0;
}

// ============================================================
// READING
// ============================================================

const SD_AN_DAY_CHART = 14;    // a day's chart shows it at the end of this many days: one bar on its own says nothing
const SD_AN_DAY_BACK  = 730;   // how far back a single day can be looked at

/**
 * The period asked for (?range=), or the default: a key of SD_AN_PERIODS, or one earlier day as Y-m-d ("Day" is today).
 * A date travels as the key, so every link, list and cache that carries the period keeps the day too.
 */
function sdAnPeriodKey(mixed $asked, string $default = '30'): string
{
    if (!is_string($asked)) {
        return $default;
    }
    if (isset(SD_AN_PERIODS[$asked])) {
        return $asked;
    }
    if (preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $asked, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        $today = sdAnToday();
        return $asked >= $today ? '1' : max($asked, sdAnShift($today, -SD_AN_DAY_BACK));
    }
    return $default;
}

/** Is this period one day (today or an earlier one)? */
function sdAnIsDay(string $key): bool
{
    return $key === '1' || !isset(SD_AN_PERIODS[$key]);
}

/** The address's settings as plain text only: ?show[]=x is ignored instead of breaking the page. */
function sdAnQuery(array $get): array
{
    return array_filter($get, 'is_string');
}

/** $day plus or minus days (Y-m-d). */
function sdAnShift(string $day, int $days): string
{
    return (new DateTimeImmutable($day))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

/**
 * A period worked out: its days (today included), the same length before it, and the bars of its chart.
 * All time has no "before" and starts at $first (the first enquiry or the first day of counting).
 *
 * @return array{key:string, label:string, from:string, to:string, prev:?array{0:string,1:string}, vs:string, unit:string, buckets:list<array{0:string,1:string}>}
 */
function sdAnPeriod(string $key, ?string $first = null): array
{
    [$label, $days, $vs, $unit] = SD_AN_PERIODS[$key] ?? SD_AN_PERIODS['1'];
    $to   = isset(SD_AN_PERIODS[$key]) ? sdAnToday() : $key;
    $from = $days !== null ? sdAnShift($to, 1 - $days) : min($first ?? $to, $to);
    if ($days === null && $from > sdAnShift($to, -60)) {
        $unit = $from > sdAnShift($to, -31) ? 'day' : 'week';   // a new desk's "all time": days or weeks, not one bar
    } elseif ($days === null && $from < sdAnShift($to, -1100)) {
        $unit = 'year';
    }
    $buckets = [];
    if ($unit === 'day' || $unit === 'week') {
        $step  = $unit === 'day' ? 1 : 7;
        $start = sdAnIsDay($key) ? sdAnShift($to, 1 - SD_AN_DAY_CHART) : $from;
        for ($end = $to; $end >= $start; $end = sdAnShift($end, -$step)) {   // whole weeks counted back from today
            array_unshift($buckets, [max($start, sdAnShift($end, 1 - $step)), $end]);
        }
    } else {
        $d = $from;
        while ($d <= $to) {
            $end = min($to, (new DateTimeImmutable($d))->modify($unit === 'month' ? 'last day of this month' : 'last day of December this year')->format('Y-m-d'));
            $buckets[] = [$d, $end];
            $d = sdAnShift($end, 1);
        }
    }
    return ['key' => $key, 'label' => $label, 'from' => $from, 'to' => $to, 'vs' => $vs, 'unit' => $unit, 'buckets' => $buckets,
            'prev' => $days !== null ? [sdAnShift($from, -$days), sdAnShift($from, -1)] : null];
}

/** An exec as a filter: sales_executives row (requireExecVerified()) plus their user id. */
function sdAnExec(array $execRow, int $userId): array
{
    return ['id' => (int) $execRow['id'], 'dealer' => (int) $execRow['dealer_id'], 'user' => $userId];
}

/**
 * Scope: SQL conditions on analytics_daily (t), analytics_visits (v, null when visits aren't counted for it) and leads
 * (l), each [sql, args]. $mine: any other scope to narrow the desk to (an admin's dealerships).
 */
function sdAnScopeDesk(int $deskId, ?int $dealerId = null, ?array $exec = null, ?array $mine = null): array
{
    $s = ['kind' => 'desk', 't' => ['desk_id = ?', [$deskId]], 'v' => ["scope = 'desk' AND scope_id = ?", [$deskId]], 'l' => ['l.salesdesk_id = ?', [$deskId]]];
    if ($mine || $exec || $dealerId) {
        $mine ??= $exec ? sdAnScopeExec($exec) : sdAnScopeDealer((int) $dealerId);
        $s['v'] = null;
        foreach (['t', 'l'] as $k) {
            $s[$k] = [$s[$k][0] . ' AND ' . $mine[$k][0], array_merge($s[$k][1], $mine[$k][1])];
        }
    }
    return $s;
}

function sdAnScopeDealer(int $dealerId): array
{
    return ['kind' => 'dealer', 't' => ['dealer_id = ?', [$dealerId]], 'v' => ["scope = 'dealer' AND scope_id = ?", [$dealerId]], 'l' => ['l.dealer_id = ?', [$dealerId]]];
}

/** All of SalesDesk (superadmins). 'wide': too many cars and desks to add up in PHP, so each list is grouped by the database. */
function sdAnScopeAll(): array
{
    $since = sdAnSiteSince();
    return ['kind' => 'all', 'wide' => true, 't' => ['1 = 1', []], 'v' => $since !== null ? ["scope = 'site' AND scope_id = ?", [0]] : null, 'v_since' => $since, 'l' => ['1 = 1', []]];
}

/** The dealerships an admin manages, together. Visits are per dealership: someone who looks at two counts for both. */
function sdAnScopePortfolio(int $adminId): array
{
    $in = 'IN (SELECT dm.dealer_id FROM dealer_managers dm WHERE dm.admin_user_id = ?)';
    return ['kind' => 'portfolio', 'wide' => true, 't' => ["dealer_id {$in}", [$adminId]], 'v' => ["scope = 'dealer' AND scope_id {$in}", [$adminId]], 'l' => ["l.dealer_id {$in}", [$adminId]]];
}

/** Traffic: the cars they listed at this dealership. Leads: the ones assigned to them (as on their Leads page). */
function sdAnScopeExec(array $exec): array
{
    require_once __DIR__ . '/crm.php';
    $leads = sdCrmReady()
        ? ['l.dealer_id = ? AND l.assigned_user_id = ?', [$exec['dealer'], $exec['user']]]
        : ['l.dealer_id = ? AND l.car_id IN (SELECT id FROM cars WHERE uploaded_by_exec_id = ?)', [$exec['dealer'], $exec['id']]];
    return ['kind' => 'exec', 't' => ['exec_id = ? AND dealer_id = ?', [$exec['id'], $exec['dealer']]],
            'v' => ["scope = 'exec' AND scope_id = ? AND dealer_id = ?", [$exec['id'], $exec['dealer']]], 'l' => $leads];
}

function sdAnRows(string $sql, array $args): array
{
    $st = Database::getInstance()->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

function sdAnFirstLead(array $scope): ?string
{
    return sdAnRows("SELECT DATE(MIN(l.created_at)) AS d FROM leads l WHERE {$scope['l'][0]}", $scope['l'][1])[0]['d'] ?? null;
}

/** The first day this scope has anything: its first enquiry, or when counting started. */
function sdAnFirstDay(array $scope): string
{
    $lead  = sdAnFirstLead($scope);
    $since = sdAnSince();
    $days  = array_filter([$lead, $since]);
    return $days ? min($days) : sdAnToday();
}

const SD_AN_TRAFFIC = ['shown', 'views', 'whatsapp', 'enquire', 'shares', 'saves', 'photos'];

/** Every figure per day: day => [visits, shown, views, …, leads, sold, sold_value]. */
function sdAnByDay(array $scope, string $from, string $to): array
{
    $out = [];
    $add = static function (array $rows) use (&$out): void {
        foreach ($rows as $r) {
            $d = (string) $r['d'];
            unset($r['d']);
            foreach ($r as $k => $v) {
                $out[$d][$k] = ($out[$d][$k] ?? 0) + (float) $v;
            }
        }
    };
    if (sdAnReady()) {
        $sums = implode(', ', array_map(static fn(string $c): string => "SUM({$c}) AS {$c}", SD_AN_TRAFFIC));
        $add(sdAnRows("SELECT day AS d, {$sums} FROM analytics_daily WHERE {$scope['t'][0]} AND day BETWEEN ? AND ? GROUP BY day", [...$scope['t'][1], $from, $to]));
        if ($scope['v']) {
            $add(sdAnRows("SELECT day AS d, SUM(visits) AS visits FROM analytics_visits WHERE {$scope['v'][0]} AND day BETWEEN ? AND ? GROUP BY day", [...$scope['v'][1], $from, $to]));
        }
    }
    $end = sdAnShift($to, 1);
    // Confirmed: the buyer confirmed it by email and it isn't the broker's own, as broker tiers count (0054). Every report
    // shows it next to all enquiries, because dealerships choose desks on these figures.
    $confirmed = sdLeadConfirmReady() ? 'SUM(l.buyer_confirmed_at IS NOT NULL AND l.broker_own IS NULL)' : '0';
    $add(sdAnRows("SELECT DATE(l.created_at) AS d, COUNT(*) AS leads, {$confirmed} AS confirmed FROM leads l
                   WHERE {$scope['l'][0]} AND l.created_at >= ? AND l.created_at < ? GROUP BY DATE(l.created_at)", [...$scope['l'][1], $from, $end]));
    // Sold on the day the lead was closed, not the day the buyer enquired.
    $add(sdAnRows("SELECT DATE(l.status_updated_at) AS d, COUNT(*) AS sold, SUM(COALESCE(l.locked_price, c.price)) AS sold_value
                   FROM leads l JOIN cars c ON c.id = l.car_id
                   WHERE {$scope['l'][0]} AND l.status = 'closed' AND l.status_updated_at >= ? AND l.status_updated_at < ?
                   GROUP BY DATE(l.status_updated_at)", [...$scope['l'][1], $from, $end]));
    return $out;
}

const SD_AN_FIGURES = ['visits', 'shown', 'views', 'whatsapp', 'enquire', 'shares', 'saves', 'photos', 'leads', 'confirmed', 'sold', 'sold_value'];

function sdAnSum(array $byDay, string $from, string $to): array
{
    $sum = array_fill_keys(SD_AN_FIGURES, 0.0);
    foreach ($byDay as $d => $r) {
        if ($d >= $from && $d <= $to) {
            foreach ($r as $k => $v) {
                $sum[$k] += $v;
            }
        }
    }
    return $sum;
}

/**
 * Everything a report shows.
 * $prev figures are null where they can't be compared: all time, traffic from before counting started, or enquiries and
 * sales when the period before began before the first enquiry ever (a growing desk would read "up 1 500%").
 *
 * @return array{period:array, now:array, prev:array, series:list<array>, sources:array<string,int>, cars:list<array>, visits:bool, since:?string}
 */
function sdAnReport(array $scope, string $periodKey): array
{
    $period = sdAnPeriod($periodKey, $periodKey === 'all' ? sdAnFirstDay($scope) : null);
    $byDay  = sdAnByDay($scope, min($period['prev'][0] ?? $period['from'], $period['buckets'][0][0]), $period['to']);
    $since  = sdAnSince();
    $prev   = array_fill_keys(SD_AN_FIGURES, null);
    if ($period['prev']) {
        $p    = sdAnSum($byDay, ...$period['prev']);
        $lead = sdAnFirstLead($scope);
        foreach ($p as $k => $v) {
            $traffic  = !in_array($k, ['leads', 'confirmed', 'sold', 'sold_value'], true);
            $first    = $k === 'visits' ? ($scope['v_since'] ?? $since) : ($traffic ? $since : $lead);
            $prev[$k] = $first === null || $first > $period['prev'][0] ? null : $v;
        }
    }
    $series = [];
    foreach ($period['buckets'] as [$a, $b]) {
        $series[] = ['from' => $a, 'to' => $b] + sdAnSum($byDay, $a, $b);
    }
    $sources = [];
    if (sdAnReady() && $scope['v']) {
        foreach (sdAnRows("SELECT source, SUM(visits) AS n FROM analytics_visits WHERE {$scope['v'][0]} AND day BETWEEN ? AND ? GROUP BY source ORDER BY n DESC",
            [...$scope['v'][1], $period['from'], $period['to']]) as $r) {
            $sources[(string) $r['source']] = (int) $r['n'];
        }
    }
    return ['period' => $period, 'now' => sdAnSum($byDay, $period['from'], $period['to']), 'prev' => $prev, 'series' => $series,
            'sources' => $sources, 'cars' => sdAnTopCars($scope, $period), 'visits' => $scope['v'] !== null, 'since' => $since, 'visits_since' => $scope['v_since'] ?? $since];
}

/** Traffic in the period per car, desk and exec: one pass over the rows, for the cars, brokers, execs and "what buyers open". */
function sdAnPairs(array $scope, array $period): array
{
    static $memo = [];
    if (!sdAnReady()) {
        return [];
    }
    $key = json_encode([$scope['t'], $period['from'], $period['to']]);
    return $memo[$key] ??= sdAnRows("SELECT car_id, desk_id, exec_id, SUM(shown) AS shown, SUM(views) AS views, SUM(whatsapp + enquire) AS taps FROM analytics_daily
                                     WHERE {$scope['t'][0]} AND day BETWEEN ? AND ? GROUP BY car_id, desk_id, exec_id", [...$scope['t'][1], $period['from'], $period['to']]);
}

/** That traffic by one of its columns: key => [shown, views, taps]. */
function sdAnTrafficBy(array $scope, array $period, string $col): array
{
    $out  = [];
    $rows = empty($scope['wide']) && $col !== 'dealer_id' ? sdAnPairs($scope, $period) : (!sdAnReady() ? [] : sdAnRows(
        "SELECT {$col}, SUM(shown) AS shown, SUM(views) AS views, SUM(whatsapp + enquire) AS taps FROM analytics_daily
         WHERE {$scope['t'][0]} AND day BETWEEN ? AND ? GROUP BY {$col}", [...$scope['t'][1], $period['from'], $period['to']]));
    foreach ($rows as $r) {
        foreach (['shown', 'views', 'taps'] as $k) {
            $out[(int) $r[$col]][$k] = ($out[(int) $r[$col]][$k] ?? 0) + (int) $r[$k];
        }
    }
    return $out;
}

/** Traffic, enquiries and sales in the period grouped by one column of each table: key => figures. */
function sdAnGrouped(array $scope, array $period, string $trafficCol, string $leadCol): array
{
    $out = sdAnTrafficBy($scope, $period, $trafficCol);
    $end = sdAnShift($period['to'], 1);
    foreach (['leads' => ['l.created_at', '1=1'], 'sold' => ['l.status_updated_at', "l.status = 'closed'"]] as $k => [$col, $cond]) {
        foreach (sdAnRows("SELECT COALESCE({$leadCol}, 0) AS k, COUNT(*) AS n FROM leads l
                           WHERE {$scope['l'][0]} AND {$cond} AND {$col} >= ? AND {$col} < ? GROUP BY COALESCE({$leadCol}, 0)", [...$scope['l'][1], $period['from'], $end]) as $r) {
            $out[(int) $r['k']][$k] = (int) $r['n'];
        }
    }
    foreach ($out as &$r) {
        $r += ['shown' => 0, 'views' => 0, 'taps' => 0, 'leads' => 0, 'sold' => 0];
    }
    return $out;
}

/** Best first: enquiries, then sold, then taps, then views. */
function sdAnRank(array &$rows): void
{
    uasort($rows, static fn(array $a, array $b): int => [$b['leads'], $b['sold'], $b['taps'], $b['views'], $b['shown']] <=> [$a['leads'], $a['sold'], $a['taps'], $a['views'], $a['shown']]);
}

/** The cars doing best in the period. */
function sdAnTopCars(array $scope, array $period, int $limit = 10): array
{
    $rows = sdAnGrouped($scope, $period, 'car_id', 'l.car_id');
    sdAnRank($rows);
    $rows = array_slice($rows, 0, $limit, true);
    if (!$rows) {
        return [];
    }
    $cars = sdAnRows("SELECT id, year, make, model, variant, price, status FROM cars WHERE id IN (" . implode(',', array_keys($rows)) . ")", []);
    $cars = array_column($cars, null, 'id');
    $out  = [];
    foreach ($rows as $id => $r) {
        if (isset($cars[$id])) {
            $out[] = $r + $cars[$id];
        }
    }
    return $out;
}

/** What buyers open: views in the period by make, body type and price band (scope: anything with traffic). */
function sdAnInterest(array $scope, array $period, int $limit = 6): array
{
    $views = array_filter(array_map(static fn(array $r): int => $r['views'], sdAnTrafficBy($scope, $period, 'car_id')));
    $rows  = $views ? sdAnRows("SELECT id, make, body_type, price FROM cars WHERE id IN (" . implode(',', array_keys($views)) . ")", []) : [];
    $out = ['make' => [], 'body' => [], 'price' => []];
    $bands = [150000 => 'Under R150 000', 300000 => 'R150 000 to R300 000', 500000 => 'R300 000 to R500 000', 800000 => 'R500 000 to R800 000', PHP_INT_MAX => 'Over R800 000'];
    foreach ($rows as $r) {
        foreach ($bands as $top => $label) {
            if ((float) $r['price'] < $top) {
                break;
            }
        }
        foreach (['make' => (string) $r['make'], 'body' => (string) $r['body_type'], 'price' => $label] as $k => $v) {
            if ($v !== '') {
                $out[$k][$v] = ($out[$k][$v] ?? 0) + $views[(int) $r['id']];
            }
        }
    }
    foreach ($out as &$list) {
        arsort($list);
        $list = array_slice($list, 0, $limit, true);
    }
    return $out;
}

/** Brokers' desks on these cars: desk id => figures, with name, slug and broker. 0 (straight on SalesDesk) included. */
function sdAnBrokersOn(array $scope, array $period, ?int $limit = null): array
{
    $rows = sdAnGrouped($scope, $period, 'desk_id', 'l.salesdesk_id');
    sdAnRank($rows);
    if ($limit !== null) {
        $rows = array_slice($rows, 0, $limit, true);
    }
    foreach (sdAnDeskNames(array_keys($rows)) as $id => $d) {
        $rows[$id] += $d;
    }
    return $rows;
}

/** @return array<int, array{name:string, slug:string, broker:string, user_id:int, live:int}> */
function sdAnDeskNames(array $deskIds): array
{
    $ids = array_filter(array_map('intval', $deskIds));
    if (!$ids) {
        return [];
    }
    $out = [];
    foreach (sdAnRows("SELECT sd.id, sd.display_name AS name, sd.slug, sd.user_id, sd.is_active AS live,
                              TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS broker
                       FROM salesdesks sd LEFT JOIN profiles p ON p.user_id = sd.user_id WHERE sd.id IN (" . implode(',', $ids) . ")", []) as $r) {
        $out[(int) $r['id']] = $r;
    }
    return $out;
}

/** One broker's desk for the dealer and exec portal, or null when it isn't an active desk. */
function sdAnDesk(int $deskId): ?array
{
    $r = sdAnRows("SELECT sd.id, sd.user_id, sd.display_name AS name, sd.slug, a.city, a.province,
                          TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS broker,
                          (SELECT COUNT(*) FROM broker_inventory bi JOIN cars c ON c.id = bi.car_id AND c.status = 'active' WHERE bi.salesdesk_id = sd.id) AS cars
                   FROM salesdesks sd JOIN users u ON u.id = sd.user_id AND u.status = 'active'
                   LEFT JOIN profiles p ON p.user_id = sd.user_id LEFT JOIN addresses a ON a.id = p.address_id
                   WHERE sd.id = ? AND sd.is_active = 1", [$deskId]);
    return $r[0] ?? null;
}

/**
 * Every desk's figures for a period (the "All brokers" list): desk id => [visits, views, leads, sold].
 * Totals only, so remembered for 5 minutes.
 */
function sdAnAllDesks(string $periodKey): array
{
    return sdCache('an_desks_' . $periodKey . '_' . sdAnToday(), 300, static function () use ($periodKey): array {
        $p   = sdAnPeriod($periodKey, '2000-01-01');
        $all = ['kind' => 'desk', 't' => ['desk_id > 0', []], 'v' => null, 'l' => ['l.salesdesk_id IS NOT NULL', []]];
        $out = [];
        foreach (sdAnGrouped($all, $p, 'desk_id', 'l.salesdesk_id') as $id => $r) {
            $out[$id] = ['visits' => 0] + $r;
        }
        if (sdAnReady()) {
            foreach (sdAnRows("SELECT scope_id, SUM(visits) AS n FROM analytics_visits WHERE scope = 'desk' AND day BETWEEN ? AND ? GROUP BY scope_id", [$p['from'], $p['to']]) as $r) {
                $out[(int) $r['scope_id']] = ['visits' => (int) $r['n']] + ($out[(int) $r['scope_id']] ?? ['shown' => 0, 'views' => 0, 'taps' => 0, 'leads' => 0, 'sold' => 0]);
            }
        }
        return $out;
    });
}
