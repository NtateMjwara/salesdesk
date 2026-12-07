<?php
/**
 * SalesDesk — Unique desk visitors (new pricing, phase 3, 0053). One of the routes to Silver and Gold.
 * Spec: docs/decisions/pricing-model.md §Qualifying for Silver and Gold, §Verification.
 *
 *   "Desk visitors are unique people over 90 days, excluding bots and the broker's own visits."
 *
 * How a visit is counted:
 *   - The desk's own pages (the storefront /{desk}/ and its car pages) carry data-desk-visit on <body>, and
 *     assets/js/desk-visit.js reports the visit to /api/salesdesks/visit.php once per page. Bots that don't run
 *     scripts never report; known crawler user agents are turned away too.
 *   - A visitor is the browser's sd_vid cookie (includes/visitor.php). One row per desk per visitor; seeing the desk
 *     again only moves last_seen_at. Unique visitors over 90 days = rows last seen in the last 90 days.
 *   - The broker's own browser doesn't count: signed in as the desk's owner, or a browser that has been signed in to
 *     the owner's account. Superadmins and admins browsing desks don't count either.
 *   - Clearing cookies can't inflate the number: one connection (IP, kept only as a salted hash) adds at most
 *     SD_DESK_VISIT_IP_DAILY new visitors to a desk a day.
 *   - Rows are deleted SD_DESK_VISIT_KEEP_DAYS after the visitor was last seen (POPIA: kept no longer than needed).
 *
 * Counting starts as soon as 0053 runs, before the new pricing goes live, so brokers have their 90 days of numbers
 * on the day it does. Nobody sees the number until then except superadmins (Admin → Broker tiers).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_DESK_VISIT_WINDOW_DAYS = 90;
const SD_DESK_VISIT_KEEP_DAYS   = 180;
const SD_DESK_VISIT_IP_DAILY    = 5;

/** Crawlers and tools that run scripts but aren't people. */
const SD_DESK_VISIT_BOT_UA = '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|whatsapp|headless|lighthouse|pingdom|uptime|monitor|curl|wget|python|java\/|httpclient|okhttp|go-http|preview/i';

function sdDeskVisitsReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('desk_visitors', 'broker_tiers');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** Does this user agent look like a crawler or a tool? An empty one does. */
function sdDeskVisitIsBot(string $ua): bool
{
    return trim($ua) === '' || preg_match(SD_DESK_VISIT_BOT_UA, $ua) === 1;
}

/** Salted hash of an IP address (the address itself is never stored). */
function sdDeskVisitIpHash(string $ip): string
{
    static $salt = null;
    if ($salt === null) {
        $salt = (string) getPlatformConfig('desk_visit_salt', '');
        if ($salt === '') {
            $salt = 'sd-desk-visit';
        }
    }
    return hash_hmac('sha256', $ip, $salt);
}

/**
 * Record a visit to a desk by the current browser. $visitor is the visitor_sessions row (initVisitorSession()).
 *
 * @return string what happened: counted | seen | owner | staff | capped | no_desk | not_ready
 */
function sdDeskVisitRecord(int $deskId, array $visitor, string $ip): string
{
    if (!sdDeskVisitsReady()) {
        return 'not_ready';
    }
    $vid = (int) ($visitor['id'] ?? 0);
    if ($deskId <= 0 || $vid <= 0) {
        return 'no_desk';
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT user_id FROM salesdesks WHERE id = ? AND is_active = 1");
    $st->execute([$deskId]);
    $owner = $st->fetchColumn();
    if ($owner === false) {
        return 'no_desk';
    }
    $owner     = (int) $owner;
    $sessionId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
    if ($sessionId === $owner || (int) ($visitor['user_id'] ?? 0) === $owner) {
        return 'owner';
    }
    if ($sessionId > 0 && in_array((string) ($_SESSION['user_role'] ?? ''), ['admin', 'superadmin'], true)) {
        return 'staff';
    }

    // A visitor already counted for this desk: just "seen again".
    $up = $pdo->prepare("UPDATE desk_visitors SET last_seen_at = NOW() WHERE salesdesk_id = ? AND visitor_session_id = ?");
    $up->execute([$deskId, $vid]);
    if ($up->rowCount() > 0) {
        return 'seen';
    }
    $hash = sdDeskVisitIpHash($ip);
    $cap  = $pdo->prepare("SELECT COUNT(*) FROM desk_visitors WHERE salesdesk_id = ? AND ip_hash = ? AND first_seen_at >= CURDATE()");
    $cap->execute([$deskId, $hash]);
    if ((int) $cap->fetchColumn() >= SD_DESK_VISIT_IP_DAILY) {
        return 'capped';
    }
    $pdo->prepare("INSERT INTO desk_visitors (salesdesk_id, visitor_session_id, ip_hash, first_seen_at, last_seen_at)
                   VALUES (?, ?, ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE last_seen_at = NOW()")
        ->execute([$deskId, $vid, $hash]);
    return 'counted';
}

/**
 * Unique visitors over the last 90 days, per broker (user id → count), for every broker or the ones given.
 * @param int[]|null $userIds
 * @return array<int,int>
 */
function sdDeskVisitorCounts(?array $userIds = null): array
{
    if (!sdDeskVisitsReady()) {
        return [];
    }
    $sql = "SELECT sd.user_id, COUNT(*) FROM desk_visitors dv JOIN salesdesks sd ON sd.id = dv.salesdesk_id
            WHERE dv.last_seen_at >= NOW() - INTERVAL " . SD_DESK_VISIT_WINDOW_DAYS . " DAY";
    $args = [];
    if ($userIds !== null) {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if (!$userIds) {
            return [];
        }
        $sql .= ' AND sd.user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')';
        $args = $userIds;
    }
    $st = Database::getInstance()->prepare($sql . ' GROUP BY sd.user_id');
    $st->execute($args);
    return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** Nightly: forget visitors not seen for SD_DESK_VISIT_KEEP_DAYS. Returns rows deleted. */
function sdDeskVisitsPrune(): int
{
    if (!sdDeskVisitsReady()) {
        return 0;
    }
    return (int) Database::getInstance()->exec("DELETE FROM desk_visitors WHERE last_seen_at < NOW() - INTERVAL " . SD_DESK_VISIT_KEEP_DAYS . " DAY");
}
