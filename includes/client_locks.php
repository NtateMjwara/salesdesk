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

/**
 * At enquiry (api/leads/submit.php, inside its transaction, before the lead is saved): is this buyer a broker's
 * client? $track is the attribution the desk, link or platform page gave. Returns [$track, $lockId]:
 *   - the buyer's broker's desk in place of the desk they used (or of SalesDesk), and the lock's id; or
 *   - $track unchanged and null: no lock, the buyer used their own broker's desk (the lock is extended), the enquiry
 *     is on another broker's paid listing, or their broker can't take leads now (account or desk switched off).
 * $track must carry car_id, dealer_id, salesdesk_id, broker_id (the shape submit.php builds).
 */
function sdClientLockRoute(PDO $pdo, array $track, bool $isPlatform, string $buyerPhone, string $buyerEmail): array
{
    if (!sdClientLocksReady()) {
        return [$track, null];
    }
    [$ph, $eh] = sdClientLockHashes($buyerPhone, $buyerEmail);
    $lock = sdClientLockFind($ph, $eh, true);
    if (!$lock) {
        return [$track, null];
    }
    $lockBroker = (int) $lock['broker_id'];

    if (!$isPlatform && (int) $track['broker_id'] === $lockBroker) {
        sdClientLockExtend($lock, $ph, $eh);   // their own broker's desk: nothing to move
        return [$track, null];
    }
    // Another broker's paid listing: no commission, that broker earns the listing fee. Stays with them.
    if (!$isPlatform && !empty($track['salesdesk_id']) && sdSchemaHas('broker_inventory', 'push_id')) {
        $pp = $pdo->prepare("SELECT 1 FROM broker_inventory WHERE salesdesk_id = ? AND car_id = ? AND push_id IS NOT NULL LIMIT 1");
        $pp->execute([(int) $track['salesdesk_id'], (int) $track['car_id']]);
        if ($pp->fetchColumn()) {
            return [$track, null];
        }
    }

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
    $st->execute([(int) $track['dealer_id'], (int) $track['car_id'], $lockBroker]);
    $to = $st->fetch();
    if (!$to) {
        return [$track, null];   // the broker can't take leads right now; the lock waits for them
    }
    sdClientLockExtend($lock, $ph, $eh);
    return [array_merge($track, $to), (int) $lock['id']];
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
