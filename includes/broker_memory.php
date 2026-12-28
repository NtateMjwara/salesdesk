<?php
/**
 * SalesDesk — The broker who brought the buyer (0081, docs/decisions/broker-memory.md).
 *
 * Decided by Sfiso (28 Dec 2026): a buyer who arrives on SalesDesk through a broker's link or desk, from WhatsApp, X or
 * anywhere else, belongs to that broker until they enquire or sign up; then the client lock takes over (0067, 6 months).
 *
 *   - An ARRIVAL is a page opened from outside SalesDesk (another site, an app, a typed address) that is a broker's
 *     desk, a car on it, or any page with a broker's ?ref= code. Moving around SalesDesk isn't one: SalesDesk's own
 *     lists link to the first desk that has a car, and that broker didn't bring the buyer.
 *   - THE FIRST BROKER KEEPS THE BUYER for SD_MEM_HOLD_DAYS after the last arrival through them, even when the buyer
 *     enquires on another broker's desk. After that, another broker's link or desk takes over.
 *   - SalesDesk itself can't take them for SD_MEM_KEEP_DAYS.
 *   - A client lock comes first, always. Another broker's paid listing stays with that broker.
 *   - The IP address never decides. Phone networks share one address between many people. It's only a clue: when a new
 *     browser on the same connection and kind of device looks like someone a broker just brought (apps open links in a
 *     browser of their own), the buyer is asked, and their answer decides (sdMemGuess(), sdMemAnswer()).
 *   - Bots and link previews, signed-in SalesDesk users and browsers they've signed in on never count.
 *   - On unless the buyer switches "Functional" off in Cookie preferences, which also deletes what was remembered.
 *
 * Arrivals are reported by assets/js/desk-visit.js to api/salesdesks/visit.php (bots don't run it).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/cookie-consent.php';
require_once __DIR__ . '/visitor.php';
require_once __DIR__ . '/desk_visits.php';
require_once __DIR__ . '/analytics.php';

/** Another broker can't take the buyer until this long after the last arrival through the first one. */
const SD_MEM_HOLD_DAYS = 30;
/** SalesDesk itself can't take the buyer until this long after it. Also how long arrivals are kept. */
const SD_MEM_KEEP_DAYS = 90;
/** The clue: an arrival this recent on the same connection and kind of device… */
const SD_MEM_CLUE_DAYS = 7;
/** …and at most this many people on it, or it's a shared connection and says nothing. */
const SD_MEM_CLUE_PEOPLE = 3;

const SD_MEM_BASIS = [
    'client' => 'Already the broker’s client',
    'memory' => 'The broker brought them',
    'asked'  => 'The buyer said the broker sent them',
    'page'   => 'Enquired on the broker’s desk or link',
    'paid'   => 'On a paid listing',
    'none'   => 'Straight on SalesDesk',
];

function sdMemReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('visitor_brokers', 'broker_arrivals', 'lead_credits');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * May this browser's broker be remembered? Yes, unless the buyer said no to "Functional" (Cookie preferences), under
 * this version of the notice or an earlier one.
 */
function sdMemAllowed(): bool
{
    $c = json_decode((string) ($_COOKIE[COOKIE_CONSENT_COOKIE_NAME] ?? ''), true);
    return !is_array($c) || !array_key_exists('functional', $c) || (bool) $c['functional'];
}

/** People who work on SalesDesk aren't buyers: signed in now, or a browser they've signed in on. */
function sdMemIsStaff(array $visitor): bool
{
    return !empty($_SESSION['user_id']) || !empty($visitor['user_id']);
}

/** The kind of device, as roughly as the clue needs it. */
function sdMemDevice(string $ua): string
{
    return match (true) {
        stripos($ua, 'iPhone') !== false    => 'iphone',
        stripos($ua, 'iPad') !== false      => 'ipad',
        stripos($ua, 'Android') !== false   => 'android',
        stripos($ua, 'Windows') !== false   => 'windows',
        stripos($ua, 'Macintosh') !== false => 'mac',
        stripos($ua, 'Linux') !== false     => 'linux',
        default                             => 'other',
    };
}

/** Where an arrival came from: what the page reported, else the app whose own browser this is. 'salesdesk' = not one. */
function sdMemSource(string $from, string $ua): string
{
    $src = sdAnSource($from);
    if ($src !== 'direct') {
        return $src;
    }
    return match (true) {
        stripos($ua, 'Instagram') !== false                                        => 'instagram',
        (bool) preg_match('/FBAN|FBAV|FB_IAB/', $ua)                               => 'facebook',
        (bool) preg_match('/musical_ly|BytedanceWebview|TikTok|trill_/i', $ua)     => 'tiktok',
        (bool) preg_match('/Twitter/i', $ua)                                       => 'x',
        default                                                                    => 'direct',
    };
}

function sdMemIpHash(): string
{
    return sdDeskVisitIpHash('memory|' . ($_SERVER['REMOTE_ADDR'] ?? ''));
}

const SD_MEM_DESK_SQL = "SELECT sd.id, sd.display_name AS name, sd.slug, sd.user_id AS broker_id, NULL AS car_id
                         FROM salesdesks sd JOIN users u ON u.id = sd.user_id AND u.status = 'active' AND u.role = 'broker'
                         WHERE sd.is_active = 1 AND sd.id = ?";

/** A desk whose broker can take leads: ['id','name','slug','broker_id','car_id' (null)] or null. */
function sdMemDesk(int $deskId): ?array
{
    if ($deskId <= 0) {
        return null;
    }
    $st = Database::getInstance()->prepare(SD_MEM_DESK_SQL);
    $st->execute([$deskId]);
    return $st->fetch() ?: null;
}

function sdMemDeskOwner(int $deskId): int
{
    $st = Database::getInstance()->prepare("SELECT user_id FROM salesdesks WHERE id = ?");
    $st->execute([$deskId]);
    return (int) $st->fetchColumn();
}

/** The desk behind a broker's ?ref= code, with the car it's for, or null. */
function sdMemDeskByRef(mixed $ref): ?array
{
    if (!is_string($ref) || !preg_match('/^[a-f0-9]{32}$/i', $ref)) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT salesdesk_id, car_id FROM broker_inventory WHERE tracking_code = ? LIMIT 1");
    $st->execute([$ref]);
    $row  = $st->fetch();
    $desk = $row ? sdMemDesk((int) $row['salesdesk_id']) : null;
    return $desk ? ['car_id' => (int) $row['car_id']] + $desk : null;
}

/**
 * The broker who brought this browser, while it counts (SD_MEM_KEEP_DAYS): the visitor_brokers row with the desk's
 * id, name and slug, 'live' (can take leads now) and 'held' (another broker can't take them yet). Null when there's
 * none, the buyer switched it off, or this is someone who works on SalesDesk.
 */
function sdMemClaim(array $visitor): ?array
{
    if (!sdMemReady() || empty($visitor['id']) || !sdMemAllowed() || sdMemIsStaff($visitor)) {
        return null;
    }
    $st = Database::getInstance()->prepare("
        SELECT vb.*, sd.id, sd.display_name AS name, sd.slug,
               (sd.is_active = 1 AND u.status = 'active' AND u.role = 'broker') AS live,
               (vb.last_at >= NOW() - INTERVAL " . SD_MEM_HOLD_DAYS . " DAY) AS held
        FROM visitor_brokers vb
        JOIN salesdesks sd ON sd.id = vb.salesdesk_id
        JOIN users u ON u.id = vb.broker_id
        WHERE vb.visitor_session_id = ? AND vb.last_at >= NOW() - INTERVAL " . SD_MEM_KEEP_DAYS . " DAY");
    $st->execute([(int) $visitor['id']]);
    return $st->fetch() ?: null;
}

/** Add to the trail. The same arrival again on the same day is one line. */
function sdMemTrailAdd(int $visitorId, array $desk, string $entry, string $source, string $outcome): void
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT 1 FROM broker_arrivals WHERE visitor_session_id = ? AND salesdesk_id = ? AND entry = ? AND source = ? AND outcome = ?
                          AND created_at >= CURDATE() LIMIT 1");
    $st->execute([$visitorId, (int) $desk['id'], $entry, $source, $outcome]);
    if ($st->fetchColumn()) {
        return;
    }
    $pdo->prepare("INSERT INTO broker_arrivals (visitor_session_id, broker_id, salesdesk_id, entry, source, car_id, outcome, ip_hash, device, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
        ->execute([$visitorId, (int) $desk['broker_id'], (int) $desk['id'], $entry, $source, $desk['car_id'] ?? null, $outcome,
                   sdMemIpHash(), sdMemDevice((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))]);
}

/** Make this broker the one who brought the browser. */
function sdMemSet(int $visitorId, array $desk, string $entry, string $source): void
{
    Database::getInstance()->prepare("
        INSERT INTO visitor_brokers (visitor_session_id, broker_id, salesdesk_id, entry, source, car_id, first_at, last_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
        ON DUPLICATE KEY UPDATE broker_id = VALUES(broker_id), salesdesk_id = VALUES(salesdesk_id), entry = VALUES(entry),
            source = VALUES(source), car_id = VALUES(car_id), first_at = VALUES(first_at), last_at = VALUES(last_at)")
        ->execute([$visitorId, (int) $desk['broker_id'], (int) $desk['id'], $entry, $source, $desk['car_id'] ?? null]);
}

/**
 * A page of a broker's desk, or one with a broker's ?ref=, was opened (api/salesdesks/visit.php).
 *
 * @return string first | again | kept | moved, or why nothing was remembered: not_ready | off | staff | internal | no_desk
 */
function sdMemArrive(array $visitor, int $deskId, string $ref, string $from): string
{
    if (!sdMemReady() || empty($visitor['id'])) {
        return 'not_ready';
    }
    if (!sdMemAllowed()) {
        return 'off';
    }
    if (sdMemIsStaff($visitor)) {
        return 'staff';
    }
    $source = sdMemSource($from, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    if ($source === 'salesdesk') {
        return 'internal';
    }
    $byRef = sdMemDeskByRef($ref);
    $desk  = $byRef ?? sdMemDesk($deskId);
    if (!$desk) {
        return 'no_desk';
    }
    $vid   = (int) $visitor['id'];
    $entry = $byRef ? 'link' : 'desk';
    $claim = sdMemClaim($visitor);
    if ($claim && (int) $claim['broker_id'] === (int) $desk['broker_id']) {
        $outcome = 'again';
        Database::getInstance()->prepare("UPDATE visitor_brokers SET last_at = NOW(), salesdesk_id = ? WHERE visitor_session_id = ?")
            ->execute([(int) $desk['id'], $vid]);
    } elseif ($claim && $claim['live'] && $claim['held']) {
        $outcome = 'kept';   // the first broker keeps them
    } else {
        $outcome = $claim ? 'moved' : 'first';
        sdMemSet($vid, $desk, $entry, $source);
    }
    sdMemTrailAdd($vid, $desk, $entry, $source, $outcome);
    return $outcome;
}

/** Was this page opened from outside SalesDesk? (The page's own request: the referrer, or a ?via= tag.) */
function sdMemPageArrival(): bool
{
    $via = $_GET['via'] ?? '';
    if (is_string($via) && $via !== '') {
        return $via !== 'salesdesk';
    }
    $host = (string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST);
    return $host === '' || strcasecmp($host, (string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))) !== 0;
}

/**
 * The broker a buyer on this page would go to, for the small print that names them (sign-up, the enquiry's consent):
 * ['id','name','slug','broker_id'] or null. $pageDesk: the desk this page belongs to, same shape, or null. The page is
 * built before the visit is reported, so an arrival that will move the buyer is worked out here too.
 */
function sdMemDeskForPage(?array $pageDesk): ?array
{
    if (!sdMemReady() || !sdMemAllowed()) {
        return $pageDesk;
    }
    try {
        $claim = sdMemClaim(sdVisitorPeek());
        $claim = $claim && $claim['live'] ? $claim : null;
        if (sdMemPageArrival()) {
            $in = sdMemDeskByRef($_GET['ref'] ?? '') ?? $pageDesk;
            if ($in && !($claim && $claim['held'])) {
                return $in;
            }
        }
        return $claim ? ['id' => (int) $claim['id'], 'name' => $claim['name'], 'slug' => $claim['slug'], 'broker_id' => (int) $claim['broker_id']] : $pageDesk;
    } catch (Throwable $e) {
        error_log('[SalesDesk broker memory] page: ' . $e->getMessage());
        return $pageDesk;
    }
}

// ── The clue: ask, never assume ──────────────────────────────

/**
 * The desk to ask this buyer about ("Did … send you here?"), or null. Only when nobody is remembered on this browser,
 * the buyer hasn't answered already, and exactly one broker brought at most SD_MEM_CLUE_PEOPLE people on this
 * connection and kind of device in the last SD_MEM_CLUE_DAYS days.
 */
function sdMemGuess(array $visitor): ?array
{
    static $memo = [];
    $vid = (int) ($visitor['id'] ?? 0);
    if (array_key_exists($vid, $memo)) {
        return $memo[$vid];
    }
    $memo[$vid] = null;
    if (!sdMemReady() || !sdMemAllowed() || sdMemIsStaff($visitor) || sdMemClaim($visitor)) {
        return null;
    }
    try {
        $pdo = Database::getInstance();
        if ($vid > 0) {
            $st = $pdo->prepare("SELECT 1 FROM broker_arrivals WHERE visitor_session_id = ? AND entry = 'asked' LIMIT 1");
            $st->execute([$vid]);
            if ($st->fetchColumn()) {
                return null;
            }
        }
        $st = $pdo->prepare("SELECT broker_id, MAX(salesdesk_id) AS salesdesk_id, COUNT(DISTINCT visitor_session_id) AS people
                             FROM broker_arrivals
                             WHERE ip_hash = ? AND device = ? AND created_at >= NOW() - INTERVAL " . SD_MEM_CLUE_DAYS . " DAY
                               AND entry <> 'asked' AND visitor_session_id <> ?
                             GROUP BY broker_id LIMIT 2");
        $st->execute([sdMemIpHash(), sdMemDevice((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), $vid]);
        $rows = $st->fetchAll();
        if (count($rows) !== 1 || (int) $rows[0]['people'] > SD_MEM_CLUE_PEOPLE) {
            return null;
        }
        // A signed-in buyer who is already a broker's client needs no question.
        require_once __DIR__ . '/buyer_accounts.php';
        if (sdBuyerAccountsReady() && ($me = sdBuyerCurrent()) && sdBuyerBroker($me)) {
            return null;
        }
        return $memo[$vid] = sdMemDesk((int) $rows[0]['salesdesk_id']);
    } catch (Throwable $e) {
        error_log('[SalesDesk broker memory] clue: ' . $e->getMessage());
        return null;
    }
}

/**
 * The buyer's answer to that question: the desk's id for yes, 'no' for no. The question is worked out again here, so
 * nobody can claim a buyer by sending another desk's id. Nothing happens for an empty or a stale answer.
 */
function sdMemAnswer(array $visitor, mixed $answer): void
{
    if (!is_string($answer) || $answer === '' || empty($visitor['id'])) {
        return;
    }
    try {
        $desk = sdMemGuess($visitor);
        if (!$desk) {
            return;
        }
        if ($answer === 'no') {
            sdMemTrailAdd((int) $visitor['id'], $desk, 'asked', 'direct', 'no');
        } elseif (ctype_digit($answer) && (int) $answer === (int) $desk['id']) {
            sdMemSet((int) $visitor['id'], $desk, 'asked', 'direct');
            sdMemTrailAdd((int) $visitor['id'], $desk, 'asked', 'direct', 'first');
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk broker memory] answer: ' . $e->getMessage());
    }
}

// ── At enquiry ───────────────────────────────────────────────

/**
 * At enquiry (api/leads/submit.php, in its transaction, after the client lock had its say): did a broker bring this
 * buyer? $track is the attribution so far. Returns [$track, $claim, $moved, $paid]: $claim is the broker who brought
 * them (or null), $moved is true when the lead went to them instead of the page the buyer used, $paid when it stayed
 * where it was because that's another broker's paid listing.
 */
function sdMemRoute(PDO $pdo, array $track, bool $isPlatform, array $visitor): array
{
    $claim = sdMemClaim($visitor);
    if (!$claim) {
        return [$track, null, false, false];
    }
    $brokerId = (int) $claim['broker_id'];
    if (!$isPlatform && (int) $track['broker_id'] === $brokerId) {
        return [$track, $claim, false, false];
    }
    require_once __DIR__ . '/client_locks.php';
    if (!$isPlatform && sdDeskPaidListing($pdo, (int) $track['salesdesk_id'], (int) $track['car_id'])) {
        return [$track, null, false, true];
    }
    $to = sdTrackForBroker($pdo, $track, $brokerId);
    return $to ? [array_merge($track, $to), $claim, true, false] : [$track, null, false, false];
}

/**
 * Write how the lead was credited, once, with the arrivals behind it. $used: the desk the buyer enquired on, or null
 * for SalesDesk. $claim: the broker who brought them, when that's what counted.
 */
function sdMemLeadCredit(int $leadId, string $basis, array $track, ?int $used, ?array $claim, array $visitor): void
{
    if (!sdMemReady()) {
        return;
    }
    $trail = [];
    if (!empty($visitor['id']) && sdMemAllowed()) {
        $st = Database::getInstance()->prepare("
            SELECT ba.created_at AS at, ba.salesdesk_id AS desk_id, sd.display_name AS desk, ba.entry, ba.source, ba.outcome
            FROM broker_arrivals ba LEFT JOIN salesdesks sd ON sd.id = ba.salesdesk_id
            WHERE ba.visitor_session_id = ? AND ba.created_at >= NOW() - INTERVAL " . SD_MEM_KEEP_DAYS . " DAY
            ORDER BY ba.id DESC LIMIT 30");
        $st->execute([(int) $visitor['id']]);
        $trail = array_reverse($st->fetchAll());
    }
    Database::getInstance()->prepare("
        INSERT IGNORE INTO lead_credits (lead_id, basis, broker_id, salesdesk_id, used_salesdesk_id, entry, source, first_at, last_at, trail, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
        ->execute([$leadId, $basis, $track['broker_id'], $track['salesdesk_id'], $used, $claim['entry'] ?? null, $claim['source'] ?? null,
                   $claim['first_at'] ?? null, $claim['last_at'] ?? null, $trail ? json_encode($trail, JSON_UNESCAPED_UNICODE) : null]);
}

function sdMemLeadCreditGet(int $leadId): ?array
{
    if (!sdMemReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM lead_credits WHERE lead_id = ?");
    $st->execute([$leadId]);
    return $st->fetch() ?: null;
}

/** "their WhatsApp link", "their desk, from Google", "their link". $whose: 'your' for the broker, 'their' for admins. */
function sdMemThrough(?string $entry, ?string $source, string $whose = 'your'): string
{
    $label = in_array($source, [null, '', 'direct', 'other', 'search', 'salesdesk'], true) ? '' : (SD_AN_SOURCES[$source] ?? '');
    if ($entry === 'desk') {
        return $whose . ' desk' . ($label !== '' ? ', from ' . $label : '');
    }
    return $whose . ($label !== '' ? ' ' . $label : '') . ' link';
}

/** For the broker's lead: how this buyer came to be theirs, in a sentence, or '' when the page says it already. */
function sdMemLeadText(?array $credit): string
{
    if (!$credit) {
        return '';
    }
    $on = static fn(?string $d): string => $d ? ' on ' . date('j M Y', strtotime($d)) : '';
    $moved = (int) ($credit['used_salesdesk_id'] ?? 0) !== (int) ($credit['salesdesk_id'] ?? 0);
    return match ($credit['basis']) {
        'memory' => 'You brought this buyer to SalesDesk: they came through ' . sdMemThrough($credit['entry'], $credit['source']) . $on($credit['first_at']) . '.'
            . ($moved ? ' They enquired through another desk or straight on SalesDesk, and the lead came to you.' : ''),
        'asked'  => 'The buyer told us your desk sent them' . $on($credit['first_at']) . ', so the lead came to you.',
        'page'   => 'They enquired on your desk or through your link.',
        default  => '',
    };
}

// ── Forgetting ───────────────────────────────────────────────

/** The buyer switched it off (api/consent/save.php): delete what this browser's record holds. Leads keep their credit. */
function sdMemForget(array $visitor): void
{
    if (!sdMemReady() || empty($visitor['id'])) {
        return;
    }
    foreach (['visitor_brokers', 'broker_arrivals'] as $t) {
        Database::getInstance()->prepare("DELETE FROM {$t} WHERE visitor_session_id = ?")->execute([(int) $visitor['id']]);
    }
}

/** Weekly (POPIA clean-up job). Returns log lines. */
function sdMemPrune(): array
{
    if (!sdMemReady()) {
        return [];
    }
    $pdo = Database::getInstance();
    $a   = (int) $pdo->exec("DELETE FROM visitor_brokers WHERE last_at < NOW() - INTERVAL " . SD_MEM_KEEP_DAYS . " DAY");
    $b   = (int) $pdo->exec("DELETE FROM broker_arrivals WHERE created_at < NOW() - INTERVAL " . SD_MEM_KEEP_DAYS . " DAY");
    // The old memory (one code on the visitor record), unused since 0081.
    $c   = (int) $pdo->exec("UPDATE visitor_sessions SET last_tracking_code = NULL, last_seen_at = last_seen_at
                             WHERE last_tracking_code IS NOT NULL AND last_seen_at < NOW() - INTERVAL " . SD_MEM_KEEP_DAYS . " DAY");
    return ["Broker memory: deleted {$a} that ran out and {$b} old arrivals" . ($c ? ", cleared {$c} old link codes" : '') . '.'];
}

// ── Admin → Lead credit ──────────────────────────────────────

/** [where SQL, args] for the list. $basis: a key of SD_MEM_BASIS or ''. $q: lead number, buyer's phone or email, broker, desk or car. */
function sdMemAdminWhere(string $basis, string $q): array
{
    $w = ['1 = 1'];
    $a = [];
    if (isset(SD_MEM_BASIS[$basis])) {
        $w[] = 'lc.basis = ?';
        $a[] = $basis;
    }
    $q = trim($q);
    if ($q !== '') {
        $digits = (string) preg_replace('/\D/', '', $q);
        if (str_contains($q, '@')) {
            $w[] = sdLeadEmailKeySql('l.buyer_email') . ' = ?';
            $a[] = sdLeadEmailKey($q);
        } elseif (strlen($digits) >= 9 && preg_match('/^[\d\s+()\-]+$/', $q)) {
            $w[] = 'RIGHT(l.buyer_phone, 9) = ?';
            $a[] = substr($digits, -9);
        } elseif (preg_match('/^#?\d{1,8}$/', $q)) {
            $w[] = 'l.id = ?';
            $a[] = (int) $digits;
        } else {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $w[]  = "(CONCAT_WS(' ', p.first_name, p.last_name) LIKE ? OR sd.display_name LIKE ? OR us.display_name LIKE ? OR CONCAT_WS(' ', c.year, c.make, c.model) LIKE ? OR l.uuid LIKE ?)";
            array_push($a, $like, $like, $like, $like, addcslashes($q, '%_\\') . '%');
        }
    }
    return [implode(' AND ', $w), $a];
}

const SD_MEM_ADMIN_FROM = "
    FROM lead_credits lc
    JOIN leads l            ON l.id = lc.lead_id
    JOIN cars c             ON c.id = l.car_id
    JOIN dealers d          ON d.id = l.dealer_id
    LEFT JOIN salesdesks sd ON sd.id = lc.salesdesk_id
    LEFT JOIN salesdesks us ON us.id = lc.used_salesdesk_id
    LEFT JOIN profiles p    ON p.user_id = lc.broker_id";
const SD_MEM_ADMIN_COLS = "lc.*, l.uuid, l.buyer_name, l.status, l.dealer_id, l.buyer_confirmed_at, c.year, c.make, c.model, d.company_name AS dealer_name,
    sd.display_name AS desk_name, us.display_name AS used_desk, p.first_name AS broker_first, p.last_name AS broker_last";

function sdMemAdminList(string $basis, string $q, int $page, int $perPage = 30): array
{
    require_once __DIR__ . '/lead_confirm.php';
    $pdo = Database::getInstance();
    [$where, $args] = sdMemAdminWhere($basis, $q);
    $st = $pdo->prepare('SELECT COUNT(*) ' . SD_MEM_ADMIN_FROM . " WHERE {$where}");
    $st->execute($args);
    $total = (int) $st->fetchColumn();
    $pages = max(1, (int) ceil($total / $perPage));
    $page  = max(1, min($page, $pages));
    $st = $pdo->prepare('SELECT ' . SD_MEM_ADMIN_COLS . SD_MEM_ADMIN_FROM . " WHERE {$where} ORDER BY lc.lead_id DESC LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage));
    $st->execute($args);
    return ['rows' => $st->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

function sdMemAdminGet(int $leadId): ?array
{
    $st = Database::getInstance()->prepare('SELECT ' . SD_MEM_ADMIN_COLS . SD_MEM_ADMIN_FROM . ' WHERE lc.lead_id = ?');
    $st->execute([$leadId]);
    return $st->fetch() ?: null;
}
