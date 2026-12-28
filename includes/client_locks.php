<?php
/**
 * SalesDesk — Client locks (0067, docs/decisions/client-locks.md).
 *
 * Decided by Sfiso (13 Dec 2026):
 *   - A buyer who comes in through a broker's desk or a broker's link becomes that broker's client. Later enquiries,
 *     through another broker's desk or straight on SalesDesk, are credited to that broker.
 *   - Only a lead the buyer confirmed (their email, 0054) starts a lock, and not one linked to the broker themselves
 *     (leads.broker_own) or on a paid listing (no commission).
 *   - The lock lasts 6 months from the buyer's latest enquiry credited to that broker; each new one starts the
 *     6 months again. A sale or a lost lead doesn't end it.
 *   - Only commission enquiries follow the lock: an enquiry on another broker's paid listing stays with that broker
 *     (they earn the listing fee).
 *   - SalesDesk never locks a client: a buyer who came straight to SalesDesk first is SalesDesk's for that enquiry,
 *     and their first confirmed enquiry through a broker locks them to that broker.
 *
 * The buyer is recognised by their phone number (the last 9 digits, sdLeadPhoneKey()) or their email address
 * (sdLeadEmailKey()). client_locks keeps only sha256 hashes of those, never the details themselves.
 *
 * The broker who gets a lead this way sees "Your client" on it; the desk the buyer used is never told anything
 * (the enquiry simply isn't theirs). The audit log keeps which desk the buyer came through (lead.created).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/lead_confirm.php';

/** How long a buyer stays a broker's client after their latest enquiry. */
const SD_CLIENT_LOCK_MONTHS = 6;

/** True once 0067 has run (and 0054, which confirms buyers). */
function sdClientLocksReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('client_locks') && sdSchemaHas('leads', 'client_lock_id') && sdLeadConfirmReady();
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** [phone hash or null, email hash or null] for a buyer. */
function sdClientLockHashes(?string $phone, ?string $email): array
{
    $p = sdLeadPhoneKey($phone);
    $e = str_contains((string) $email, '@') ? sdLeadEmailKey($email) : '';
    return [strlen($p) >= 9 ? hash('sha256', 'phone:' . $p) : null, $e !== '' ? hash('sha256', 'email:' . $e) : null];
}

/** The buyer's active lock (the oldest, if their phone and email are on two), or null. */
function sdClientLockFind(?string $phoneHash, ?string $emailHash, bool $forUpdate = false): ?array
{
    if ($phoneHash === null && $emailHash === null) {
        return null;
    }
    $or = [];
    $args = [];
    if ($phoneHash !== null) { $or[] = 'phone_hash = ?'; $args[] = $phoneHash; }
    if ($emailHash !== null) { $or[] = 'email_hash = ?'; $args[] = $emailHash; }
    $st = Database::getInstance()->prepare("SELECT * FROM client_locks
        WHERE (" . implode(' OR ', $or) . ") AND released_at IS NULL AND expires_at > NOW()
        ORDER BY started_at ASC, id ASC LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute($args);
    return $st->fetch() ?: null;
}

/** The buyer enquired again with this broker: 6 more months from $at, and remember a phone or email we didn't have. */
function sdClientLockExtend(array $lock, ?string $phoneHash, ?string $emailHash, ?string $at = null): void
{
    $at ??= date('Y-m-d H:i:s');
    Database::getInstance()->prepare("UPDATE client_locks
        SET last_enquiry_at = GREATEST(last_enquiry_at, ?),
            expires_at      = GREATEST(expires_at, ? + INTERVAL " . SD_CLIENT_LOCK_MONTHS . " MONTH),
            phone_hash      = COALESCE(phone_hash, ?),
            email_hash      = COALESCE(email_hash, ?)
        WHERE id = ?")->execute([$at, $at, $phoneHash, $emailHash, (int) $lock['id']]);
}

/** Can this lead start (or extend) a lock? A confirmed commission lead through a broker, not linked to that broker. */
function sdClientLockEligible(array $lead): bool
{
    return ($lead['attribution_type'] ?? '') === 'broker'
        && !empty($lead['broker_id'])
        && empty($lead['push_id'])
        && ($lead['broker_own'] ?? null) === null
        && !empty($lead['buyer_confirmed_at']);
}

/**
 * Start or extend the lock for a confirmed lead. Returns 'started', 'extended' or null (not eligible, or the buyer is
 * already another broker's client). $at is when the buyer enquired (the backfill passes the lead's date).
 */
function sdClientLockFromLead(array $lead, ?string $at = null): ?string
{
    if (!sdClientLockEligible($lead)) {
        return null;
    }
    [$ph, $eh] = sdClientLockHashes($lead['buyer_phone'] ?? null, $lead['buyer_email'] ?? null);
    if ($ph === null && $eh === null) {
        return null;
    }
    $at ??= date('Y-m-d H:i:s');
    $lock = sdClientLockFind($ph, $eh);
    if ($lock) {
        if ((int) $lock['broker_id'] !== (int) $lead['broker_id']) {
            return null;   // the buyer was another broker's client first
        }
        sdClientLockExtend($lock, $ph, $eh, $at);
        return 'extended';
    }
    $pdo = Database::getInstance();
    $pdo->prepare("INSERT INTO client_locks (broker_id, phone_hash, email_hash, started_lead_id, started_at, last_enquiry_at, expires_at)
                   VALUES (?, ?, ?, ?, ?, ?, ? + INTERVAL " . SD_CLIENT_LOCK_MONTHS . " MONTH)")
        ->execute([(int) $lead['broker_id'], $ph, $eh, (int) $lead['id'], $at, $at, $at]);
    writeAuditLog('client_lock.started', 'lead', (int) $lead['id'], null, ['lock_id' => (int) $pdo->lastInsertId(), 'broker_id' => (int) $lead['broker_id']], null);
    return 'started';
}

/** The buyer confirmed a lead (includes/lead_confirm.php): lock them to its broker. Never throws. */
function sdClientLockOnConfirm(int $leadId): void
{
    if (!sdClientLocksReady()) {
        return;
    }
    try {
        $st = Database::getInstance()->prepare("SELECT id, broker_id, attribution_type, push_id, broker_own, buyer_confirmed_at, buyer_phone, buyer_email, created_at
                                                FROM leads WHERE id = ?");
        $st->execute([$leadId]);
        if ($lead = $st->fetch()) {
            sdClientLockFromLead($lead);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk client locks] on confirm ' . $leadId . ': ' . $e->getMessage());
    }
}

/** Is this car a paid listing on that desk? No commission: the broker earns the listing fee, so the lead stays there. */
function sdDeskPaidListing(PDO $pdo, int $deskId, int $carId): bool
{
    if ($deskId <= 0 || !sdSchemaHas('broker_inventory', 'push_id')) {
        return false;
    }
    $st = $pdo->prepare("SELECT 1 FROM broker_inventory WHERE salesdesk_id = ? AND car_id = ? AND push_id IS NOT NULL LIMIT 1");
    $st->execute([$deskId, $carId]);
    return (bool) $st->fetchColumn();
}

/**
 * The desk part of a lead's attribution, for a lead that goes to this broker instead of the page the buyer used
 * (their client, or a buyer they brought, 0081). Null when they can't take leads now (account or desk switched off).
 */
function sdTrackForBroker(PDO $pdo, array $track, int $brokerId): ?array
{
    require_once __DIR__ . '/business.php';   // sdLeadOrgSubquery()
    $st = $pdo->prepare("
        SELECT sd.id AS salesdesk_id, sd.user_id AS broker_id, sd.display_name AS desk_name,
               bi.id AS broker_inventory_id, bi.tracking_code,
               bu.email AS broker_email, bp.first_name AS broker_first, bp.last_name AS broker_last,
               " . sdLeadOrgSubquery('sd', 'd') . " AS organization_id
        FROM salesdesks sd
        JOIN users bu         ON bu.id = sd.user_id AND bu.status = 'active' AND bu.role = 'broker'
        LEFT JOIN profiles bp ON bp.user_id = bu.id
        JOIN dealers d        ON d.id = ?
        LEFT JOIN broker_inventory bi ON bi.salesdesk_id = sd.id AND bi.car_id = ?
        WHERE sd.user_id = ? AND sd.is_active = 1
        LIMIT 1");
    $st->execute([(int) $track['dealer_id'], (int) $track['car_id'], $brokerId]);
    return $st->fetch() ?: null;
}

/**
 * At enquiry (api/leads/submit.php, inside its transaction, before the lead is saved): is this buyer a broker's
 * client? $track is the attribution the desk, link or platform page gave. Returns [$track, $lockId, $how]:
 *   - 'moved': the buyer's broker's desk in place of the desk they used (or of SalesDesk), and the lock's id;
 *   - 'own':   $track unchanged, null: they used their own broker's desk (the lock is extended);
 *   - 'paid':  $track unchanged, null: another broker's paid listing;
 *   - null:    $track unchanged, null: no lock, or their broker can't take leads now (account or desk switched off).
 * Only with null may the broker who brought them (0081, sdMemRoute()) be looked at.
 * $track must carry car_id, dealer_id, salesdesk_id, broker_id (the shape submit.php builds).
 */
function sdClientLockRoute(PDO $pdo, array $track, bool $isPlatform, string $buyerPhone, string $buyerEmail): array
{
    if (!sdClientLocksReady()) {
        return [$track, null, null];
    }
    [$ph, $eh] = sdClientLockHashes($buyerPhone, $buyerEmail);
    $lock = sdClientLockFind($ph, $eh, true);
    if (!$lock) {
        return [$track, null, null];
    }
    $lockBroker = (int) $lock['broker_id'];

    if (!$isPlatform && (int) $track['broker_id'] === $lockBroker) {
        sdClientLockExtend($lock, $ph, $eh);   // their own broker's desk: nothing to move
        return [$track, null, 'own'];
    }
    // Another broker's paid listing: no commission, that broker earns the listing fee. Stays with them.
    if (!$isPlatform && sdDeskPaidListing($pdo, (int) $track['salesdesk_id'], (int) $track['car_id'])) {
        return [$track, null, 'paid'];
    }
    $to = sdTrackForBroker($pdo, $track, $lockBroker);
    if (!$to) {
        return [$track, null, null];   // the broker can't take leads right now; the lock waits for them
    }
    sdClientLockExtend($lock, $ph, $eh);
    return [array_merge($track, $to), (int) $lock['id'], 'moved'];
}

/** For the broker's lead screen: the active lock that makes this lead's buyer their client, or null. */
function sdClientLockForLead(int $leadId, int $brokerId): ?array
{
    if (!sdClientLocksReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT buyer_phone, buyer_email FROM leads WHERE id = ? AND broker_id = ?");
    $st->execute([$leadId, $brokerId]);
    $l = $st->fetch();
    if (!$l) {
        return null;
    }
    [$ph, $eh] = sdClientLockHashes($l['buyer_phone'], $l['buyer_email']);
    $lock = sdClientLockFind($ph, $eh);
    return $lock && (int) $lock['broker_id'] === $brokerId ? $lock : null;
}

/** How many buyers are this broker's clients right now. */
function sdClientLockCount(int $brokerId): int
{
    if (!sdClientLocksReady()) {
        return 0;
    }
    $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM client_locks WHERE broker_id = ? AND released_at IS NULL AND expires_at > NOW()");
    $st->execute([$brokerId]);
    return (int) $st->fetchColumn();
}

/** Weekly (POPIA clean-up job): delete locks that ran out or were released. Returns log lines. */
function sdClientLocksPrune(): array
{
    if (!sdClientLocksReady()) {
        return [];
    }
    $n = (int) Database::getInstance()->exec("DELETE FROM client_locks WHERE expires_at < NOW() OR released_at IS NOT NULL");
    return ['Client locks: deleted ' . $n . ' that ran out.'];
}

/**
 * 0067 follow-up step: lock the buyers of confirmed broker leads from the last 6 months, oldest first, so the broker
 * who brought a buyer first keeps them. Safe to run again.
 */
function sdClientLocksBackfill(?int $adminId = null): array
{
    // The migration's SQL has just made the table, so ask the database itself: the schema map this request may
    // already hold (includes/schema.php) was read before it existed.
    try {
        Database::getInstance()->query("SELECT 1 FROM client_locks LIMIT 0");
    } catch (Throwable) {
        return ['Client locks: the table isn’t there yet; run 0067 again.'];
    }
    if (!sdLeadConfirmReady()) {
        return ['Client locks: waiting for 0054 (verified leads).'];
    }
    $st = Database::getInstance()->query("SELECT id, broker_id, attribution_type, push_id, broker_own, buyer_confirmed_at, buyer_phone, buyer_email, created_at
        FROM leads
        WHERE attribution_type = 'broker' AND broker_id IS NOT NULL AND buyer_confirmed_at IS NOT NULL
          AND push_id IS NULL AND broker_own IS NULL
          AND created_at > NOW() - INTERVAL " . SD_CLIENT_LOCK_MONTHS . " MONTH
        ORDER BY created_at ASC, id ASC");
    $n = ['started' => 0, 'extended' => 0];
    foreach ($st->fetchAll() as $lead) {
        $r = sdClientLockFromLead($lead, (string) $lead['created_at']);
        if ($r !== null) {
            $n[$r]++;
        }
    }
    return ['Client locks: ' . $n['started'] . ' buyer' . ($n['started'] === 1 ? '' : 's') . ' locked to the broker who brought them (from confirmed leads in the last '
        . SD_CLIENT_LOCK_MONTHS . ' months).'];
}


// ============================================================
// ADMIN → CLIENT LOCKS (superadmins only; Sfiso, 13 Dec 2026)
// ============================================================

/** Views of the admin list. */
const SD_CLIENT_LOCK_VIEWS = ['active' => 'Active', 'ended' => 'Ended'];

/** Longest reason for ending a lock early (it's sent to the broker). */
const SD_CLIENT_LOCK_REASON_MAX = 300;

/** SQL columns and joins for a lock row cl in the admin screens: the broker, their desk, and the lead that started it. */
function sdClientLockAdminSelect(): string
{
    return "SELECT cl.*,
                   bu.email AS broker_email, bu.status AS broker_status, bp.first_name AS broker_first, bp.last_name AS broker_last,
                   sd.display_name AS desk_name, sd.slug AS desk_slug,
                   l.buyer_name, l.car_id, l.dealer_id, c.year, c.make, c.model, d.company_name AS dealer_name,
                   ru.email AS released_by_email, rp.first_name AS released_by_first,
                   (SELECT COUNT(*) FROM leads lc WHERE lc.client_lock_id = cl.id) AS came_back
            FROM client_locks cl
            JOIN users bu          ON bu.id = cl.broker_id
            LEFT JOIN profiles bp  ON bp.user_id = bu.id
            LEFT JOIN salesdesks sd ON sd.user_id = bu.id
            LEFT JOIN leads l      ON l.id = cl.started_lead_id
            LEFT JOIN cars c       ON c.id = l.car_id
            LEFT JOIN dealers d    ON d.id = l.dealer_id
            LEFT JOIN users ru     ON ru.id = cl.released_by
            LEFT JOIN profiles rp  ON rp.user_id = ru.id";
}

/**
 * WHERE for a view and a search. A search that is a phone number (9+ digits) or an email address looks the buyer up
 * by their hashes (that's the only way: locks keep no details); anything else matches the broker's name, email or
 * desk, or the first lead's buyer name or car.
 */
function sdClientLockAdminWhere(string $view, string $q): array
{
    $w = $view === 'ended' ? ['(cl.released_at IS NOT NULL OR cl.expires_at <= NOW())'] : ['cl.released_at IS NULL', 'cl.expires_at > NOW()'];
    $args = [];
    $q = trim($q);
    if ($q !== '') {
        $digits = preg_replace('/\D/', '', $q);
        if (str_contains($q, '@')) {
            [, $eh] = sdClientLockHashes(null, $q);
            $w[] = 'cl.email_hash = ?';
            $args[] = (string) $eh;
        } elseif (strlen($digits) >= 9 && preg_match('/^[\d\s+()\-]+$/', $q)) {
            [$ph] = sdClientLockHashes($q, null);
            $w[] = 'cl.phone_hash = ?';
            $args[] = (string) $ph;
        } else {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $w[] = "(CONCAT_WS(' ', bp.first_name, bp.last_name) LIKE ? OR bu.email LIKE ? OR sd.display_name LIKE ? OR l.buyer_name LIKE ?
                     OR CONCAT_WS(' ', c.year, c.make, c.model) LIKE ?)";
            array_push($args, $like, $like, $like, $like, $like);
        }
    }
    return [' WHERE ' . implode(' AND ', $w), $args];
}

/** One page of locks: ['rows' => [...], 'total' => n, 'page' => p, 'pages' => n]. */
function sdClientLocksAdminList(string $view, string $q, int $page, int $perPage = 30): array
{
    $pdo = Database::getInstance();
    [$where, $args] = sdClientLockAdminWhere($view, $q);
    $from = "FROM client_locks cl
             JOIN users bu          ON bu.id = cl.broker_id
             LEFT JOIN profiles bp  ON bp.user_id = bu.id
             LEFT JOIN salesdesks sd ON sd.user_id = bu.id
             LEFT JOIN leads l      ON l.id = cl.started_lead_id
             LEFT JOIN cars c       ON c.id = l.car_id";
    $st = $pdo->prepare("SELECT COUNT(*) {$from}{$where}");
    $st->execute($args);
    $total = (int) $st->fetchColumn();
    $pages = max(1, (int) ceil($total / $perPage));
    $page  = min(max(1, $page), $pages);
    $st = $pdo->prepare(sdClientLockAdminSelect() . $where . ($view === 'ended' ? ' ORDER BY COALESCE(cl.released_at, cl.expires_at) DESC' : ' ORDER BY cl.last_enquiry_at DESC')
        . ' LIMIT ' . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage));
    $st->execute($args);
    return ['rows' => $st->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/** Counts for the views (no search). */
function sdClientLocksAdminCounts(): array
{
    $r = Database::getInstance()->query("SELECT COALESCE(SUM(released_at IS NULL AND expires_at > NOW()), 0) AS active,
                                                COALESCE(SUM(released_at IS NOT NULL OR expires_at <= NOW()), 0) AS ended FROM client_locks")->fetch();
    return ['active' => (int) ($r['active'] ?? 0), 'ended' => (int) ($r['ended'] ?? 0)];
}

/** One lock for the detail panel, or null. */
function sdClientLockAdminGet(int $id): ?array
{
    $st = Database::getInstance()->prepare(sdClientLockAdminSelect() . ' WHERE cl.id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Active, ended early (released) or ran out. */
function sdClientLockState(array $lock): string
{
    if ($lock['released_at'] !== null) {
        return 'released';
    }
    return strtotime((string) $lock['expires_at']) > time() ? 'active' : 'expired';
}

/** The leads of this lock: the one that started it and those that came back through it, newest first. */
function sdClientLockAdminLeads(array $lock): array
{
    $st = Database::getInstance()->prepare("
        SELECT l.id, l.buyer_name, l.status, l.created_at, l.dealer_id, l.client_lock_id, l.broker_id,
               c.year, c.make, c.model, d.company_name AS dealer_name
        FROM leads l
        JOIN cars c    ON c.id = l.car_id
        JOIN dealers d ON d.id = l.dealer_id
        WHERE l.id = ? OR l.client_lock_id = ?
        ORDER BY l.created_at DESC, l.id DESC
        LIMIT 100");
    $st->execute([(int) $lock['started_lead_id'], (int) $lock['id']]);
    return $st->fetchAll();
}

/** Why it was ended early (from the audit log; locks keep no free text), or ''. */
function sdClientLockReleaseReason(int $lockId): string
{
    $st = Database::getInstance()->prepare("SELECT after_data FROM audit_logs WHERE action = 'client_lock.released' AND entity_type = 'client_lock' AND entity_id = ?
                                            ORDER BY id DESC LIMIT 1");
    $st->execute([$lockId]);
    $d = json_decode((string) $st->fetchColumn(), true);
    return is_array($d) ? (string) ($d['reason'] ?? '') : '';
}

/** The buyer's first name on the lead that started the lock (details may have been removed by the POPIA clean-up). */
function sdClientLockBuyerFirst(array $lock): string
{
    if (($lock['started_via'] ?? 'lead') === 'signup' && trim((string) ($lock['buyer_name'] ?? '')) === '') {
        return 'A buyer who signed up';   // 0070: started at sign-up, no lead yet
    }
    $first = strtok(trim((string) ($lock['buyer_name'] ?? '')), ' ');
    return $first !== false && $first !== '' ? $first : 'This buyer';
}

/**
 * A superadmin ends a lock early, with a reason the broker is told. From then on the buyer's enquiries follow the
 * desk or link they use (a later confirmed enquiry can lock them again). Returns [ok, message].
 */
function sdClientLockRelease(int $lockId, int $adminId, string $reason): array
{
    if (!sdClientLocksReady()) {
        return [false, 'Run database update 0067 first.'];
    }
    $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
    if (mb_strlen($reason) < 5) {
        return [false, 'Say why the lock is ending. The broker sees this.'];
    }
    if (mb_strlen($reason) > SD_CLIENT_LOCK_REASON_MAX) {
        return [false, 'Keep the reason under ' . SD_CLIENT_LOCK_REASON_MAX . ' characters.'];
    }
    $lock = sdClientLockAdminGet($lockId);
    if (!$lock) {
        return [false, 'That lock wasn’t found. It may have been cleared after it ran out.'];
    }
    if (sdClientLockState($lock) !== 'active') {
        return [false, 'That lock has already ended.'];
    }
    $pdo = Database::getInstance();
    $up  = $pdo->prepare("UPDATE client_locks SET released_at = NOW(), released_by = ? WHERE id = ? AND released_at IS NULL");
    $up->execute([$adminId, $lockId]);
    if ($up->rowCount() === 0) {
        return [false, 'That lock has already ended.'];
    }
    writeAuditLog('client_lock.released', 'client_lock', $lockId,
        ['broker_id' => (int) $lock['broker_id'], 'expires_at' => $lock['expires_at']],
        ['reason' => $reason, 'started_lead_id' => (int) $lock['started_lead_id']], $adminId);

    $buyer = sdClientLockBuyerFirst($lock);
    try {
        $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'client_lock_released', ?, ?, ?, NOW())")
            ->execute([
                (int) $lock['broker_id'],
                ($buyer === 'This buyer' ? 'A buyer' : $buyer) . ' is no longer your client',
                'SalesDesk ended this client lock early. Reason: ' . $reason . "\n\nYour leads with them stay yours. Their next enquiries go to the desk or link they use, like any buyer's.",
                json_encode(['link' => '/app/broker/leads?id=' . (int) $lock['started_lead_id'], 'lock_id' => $lockId]),
            ]);
    } catch (Throwable $e) {
        error_log('[SalesDesk client locks] release notification: ' . $e->getMessage());
    }
    return [true, 'Lock ended. ' . trim((string) ($lock['broker_first'] ?? '')) . ' has been told, with your reason.'];
}
