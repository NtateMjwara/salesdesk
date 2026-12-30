<?php
/**
 * SalesDesk — Shared helper functions.
 *
 * FIXES APPLIED IN THIS FILE:
 *   FIX-05 (resolved): profiles.car_limit is added by migration
 *           0010_add_profile_car_limit.sql. p.car_limit is selected again
 *           in getUsersForAdmin() below so the admin table reflects the
 *           value set via the "set_car_limit" action in
 *           app/admin/users.php, instead of always falling back to the
 *           platform default.
 *
 * All other functions are unchanged.
 */

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/response.php';
require_once __DIR__ . '/money_controls.php';   // 0016: four-eyes payouts

// ============================================================
// TOKEN / ID GENERATORS
// ============================================================

/** South African time, for showing times to people (Dec 2026). */
const SD_LOCAL_TZ = 'Africa/Johannesburg';

/**
 * A stored time shown in South African time. Database times are written in the server's time zone (UTC on the
 * host), so a raw date() shows UTC. $when: a Unix timestamp or a 'Y-m-d H:i:s' value from the database.
 */
function sdLocalTime(int|string|null $when, string $format = 'j M, H:i'): string
{
    if ($when === null || $when === '') {
        return '';
    }
    try {
        $dt = is_int($when)
            ? (new DateTimeImmutable('@' . $when))
            : new DateTimeImmutable($when, new DateTimeZone(date_default_timezone_get()));
        return $dt->setTimezone(new DateTimeZone(SD_LOCAL_TZ))->format($format);
    } catch (Throwable) {
        return is_string($when) ? $when : '';
    }
}

function generateToken(): string
{
    return bin2hex(random_bytes(32));
}

function generateUuidV4(): string
{
    $data    = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function generateAndStoreOTP(int $userId, string $purpose): string
{
    $pdo  = Database::getInstance();
    $code = str_pad(
        (string) random_int(0, 10 ** OTP_LENGTH - 1),
        OTP_LENGTH,
        '0',
        STR_PAD_LEFT
    );
    $hash = password_hash($code, PASSWORD_BCRYPT);

    $pdo->prepare("
        UPDATE otp_codes
        SET used = 1
        WHERE user_id = ? AND purpose = ? AND used = 0
    ")->execute([$userId, $purpose]);

    $pdo->prepare("
        INSERT INTO otp_codes (user_id, purpose, code_hash, expires_at, created_at)
        VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), NOW())
    ")->execute([$userId, $purpose, $hash, OTP_EXPIRY_SECONDS]);

    return $code;
}

function verifyOTP(int $userId, string $purpose, string $submittedCode): bool
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT id, code_hash
        FROM otp_codes
        WHERE user_id    = ?
          AND purpose    = ?
          AND used       = 0
          AND expires_at > NOW()
        ORDER BY created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$userId, $purpose]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($submittedCode, $row['code_hash'])) {
        return false;
    }

    $pdo->prepare("UPDATE otp_codes SET used = 1 WHERE id = ?")
        ->execute([$row['id']]);

    return true;
}


// ============================================================
// USER QUERIES
// ============================================================

function getUserByEmail(string $email): array|false
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    return $stmt->fetch();
}

function getUserById(int $id): array|false
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch();
}


// ============================================================
// SESSION / AUTH GUARDS
// ============================================================

function isLoggedIn(): bool
{
    return !empty($_SESSION['user_id']);
}

function requireLogin(): void
{
    if (!isLoggedIn()) {
        $current = $_SERVER['REQUEST_URI'] ?? '';
        redirect('/auth/login.php?redirect=' . urlencode($current));
    }
}

function requireRole(string $role): void
{
    requireLogin();
    if (($_SESSION['user_role'] ?? '') !== $role) {
        http_response_code(403);
        exit('Access denied.');
    }

    // 0014: admin sessions are re-checked against the database on every
    // request, so suspending / removing an admin (or changing their role)
    // takes effect immediately instead of when their session expires.
    if ($role === 'admin') {
        $stmt = Database::getInstance()->prepare("SELECT role, status FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([(int) ($_SESSION['user_id'] ?? 0)]);
        $row = $stmt->fetch();
        if (!$row || $row['role'] !== 'admin' || $row['status'] !== 'active') {
            session_unset();
            session_destroy();
            redirect('/auth/login.php?error=' . urlencode('Your admin access has changed. Please contact a SalesDesk superadmin.'));
        }
    }
}


// ============================================================
// RATE LIMITING — LOGIN
// ============================================================

function checkRateLimit(string $identifier, string $ip): bool
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS attempts
        FROM login_attempts
        WHERE (identifier = ? OR ip_address = ?)
          AND attempted_at > DATE_SUB(NOW(), INTERVAL ? SECOND)
    ");
    $stmt->execute([$identifier, $ip, RATE_LIMIT_WINDOW]);
    $row = $stmt->fetch();
    return (int)($row['attempts'] ?? 0) < RATE_LIMIT_ATTEMPTS;
}

function recordFailedAttempt(string $identifier, string $ip): void
{
    $pdo = Database::getInstance();
    $pdo->prepare("
        INSERT INTO login_attempts (identifier, ip_address, attempted_at)
        VALUES (?, ?, NOW())
    ")->execute([$identifier, $ip]);
}

function clearFailedAttempts(string $identifier): void
{
    $pdo = Database::getInstance();
    $pdo->prepare("DELETE FROM login_attempts WHERE identifier = ?")
        ->execute([$identifier]);
}


// ============================================================
// API RATE LIMITING
// ============================================================

function checkApiRateLimit(
    string $ip,
    string $endpoint,
    int $maxPerMinute = API_RATE_LIMIT_DEFAULT
): bool {
    $pdo = Database::getInstance();
    $windowStart = gmdate('Y-m-d H:i:00');

    $pdo->prepare("
        DELETE FROM api_rate_limits
        WHERE window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 MINUTE)
    ")->execute();

    $pdo->prepare("
        INSERT INTO api_rate_limits
            (ip_address, endpoint, window_start, request_count, created_at)
        VALUES (?, ?, ?, 1, UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE
            request_count = request_count + 1
    ")->execute([$ip, $endpoint, $windowStart]);

    $stmt = $pdo->prepare("
        SELECT request_count
        FROM api_rate_limits
        WHERE ip_address   = ?
          AND endpoint     = ?
          AND window_start = ?
        LIMIT 1
    ");
    $stmt->execute([$ip, $endpoint, $windowStart]);
    $row = $stmt->fetch();

    return (int)($row['request_count'] ?? 1) <= $maxPerMinute;
}


// ============================================================
// DEALER MANAGEMENT
// ============================================================

/**
 * Does commissions.dealer_notes exist? suspendDealer() / reinstateDealer()
 * keep their "[dealer_suspended: …]" freeze marker there. On databases
 * without the column they skip the marker instead of crashing mid-way.
 */
function sdCommissionNotesReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = sdSchemaHas('commissions', 'dealer_notes');
        if (!$ready) {
            error_log('[SalesDesk] commissions.dealer_notes is missing: dealer suspensions pause listings but don\'t mark pending commissions.');
        }
    }
    return $ready;
}

/**
 * Who should hear about things happening at a dealership
 * (exec join requests, new leads, nudges).  (0012)
 *
 *   - Dealer principal, if the dealership has one.
 *   - Otherwise every active admin in dealer_managers
 *     (admin-managed dealership with no principal).
 *
 * @return array<int, array{user_id:int, email:string, first_name:?string, is_admin:bool}>
 */
function getDealerContacts(int $dealerId): array
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT u.id AS user_id, u.email, p.first_name, 0 AS is_admin
        FROM dealers d
        JOIN users u ON u.id = d.user_id AND u.status = 'active'
        LEFT JOIN profiles p ON p.user_id = u.id
        WHERE d.id = ?
        UNION ALL
        SELECT u.id, u.email, p.first_name, 1
        FROM dealers d
        JOIN dealer_managers dm ON dm.dealer_id = d.id
        JOIN users u ON u.id = dm.admin_user_id AND u.status = 'active' AND u.role = 'admin'
        LEFT JOIN profiles p ON p.user_id = u.id
        WHERE d.id = ? AND d.user_id IS NULL
    ");
    $stmt->execute([$dealerId, $dealerId]);

    return array_map(static fn(array $r): array => [
        'user_id'    => (int) $r['user_id'],
        'email'      => (string) $r['email'],
        'first_name' => $r['first_name'],
        'is_admin'   => (bool) $r['is_admin'],
    ], $stmt->fetchAll());
}

/**
 * 0057 audit, D4 (Sfiso, 7 Dec 2026): who hears about a dealership's leads. As getDealerContacts(); and on a
 * dealership SalesDesk runs (no principal), whose unowned leads belong to SalesDesk and are worked by any admin who
 * can run it, every superadmin hears too when none of its managing admins has Operate. So no lead goes unheard on a
 * dealership nobody has been given. Team, billing and car notices keep getDealerContacts().
 */
function getLeadContacts(int $dealerId): array
{
    require_once __DIR__ . '/schema.php';
    $contacts = getDealerContacts($dealerId);
    $pdo = Database::getInstance();
    $d   = $pdo->prepare("SELECT user_id FROM dealers WHERE id = ?");
    $d->execute([$dealerId]);
    $row = $d->fetch();
    if (!$row || $row['user_id'] !== null || !sdSchemaHas('users', 'is_superadmin')) {
        return $contacts;
    }
    if (sdSchemaHas('dealer_managers', 'access')) {
        $op = $pdo->prepare("SELECT 1 FROM dealer_managers dm JOIN users u ON u.id = dm.admin_user_id AND u.status = 'active'
                             WHERE dm.dealer_id = ? AND dm.access = 'operate' LIMIT 1");
        $op->execute([$dealerId]);
        if ($op->fetchColumn()) {
            return $contacts;
        }
    }
    $have = array_column($contacts, 'user_id');
    $sa = $pdo->query("SELECT u.id AS user_id, u.email, p.first_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id
                       WHERE u.role = 'admin' AND u.status = 'active' AND u.is_superadmin = 1");
    foreach ($sa->fetchAll() as $r) {
        if (!in_array((int) $r['user_id'], $have, true)) {
            $contacts[] = ['user_id' => (int) $r['user_id'], 'email' => (string) $r['email'], 'first_name' => $r['first_name'], 'is_admin' => true];
        }
    }
    return $contacts;
}

function suspendDealer(int $dealerId, int $adminId): array
{
    $pdo = Database::getInstance();

    $dealer = $pdo->prepare("SELECT user_id, company_name FROM dealers WHERE id = ?");
    $dealer->execute([$dealerId]);
    $dealerRow = $dealer->fetch();

    if (!$dealerRow) {
        return ['cars_paused' => 0, 'commissions_frozen' => 0];
    }

    $dealerUserId = (int) $dealerRow['user_id'];

    require_once __DIR__ . '/dealer_offline.php';   // 0075: one rule for a dealership's cars, going off and coming back
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE users SET status = 'suspended', updated_at = NOW() WHERE id = ?")->execute([$dealerUserId]);
        $isOff = $pdo->prepare('SELECT is_active = 0 FROM dealers WHERE id = ? FOR UPDATE');
        $isOff->execute([$dealerId]);
        // Offline or deactivated already (0084): its cars are paused and marked, and it stays off for that reason.
        $carsPaused = sdDealerOfflineReady() && $isOff->fetchColumn() ? 0 : sdDealerCarsOff($dealerId);
        if (sdDealerOfflineReady()) {   // offline too: nothing its team or an importer does can show buyers a car
            $pdo->prepare('UPDATE dealers SET is_active = 0, suspended_at = NOW(), updated_at = NOW() WHERE id = ? AND is_active = 1')->execute([$dealerId]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    // Freeze marker lives in commissions.dealer_notes. Some databases don't
    // have that column; skip the marker there instead of failing half-way
    // (the user is already suspended and the cars already paused by now).
    $commissionsFrozen = 0;
    if (sdCommissionNotesReady()) {
        $freezeStmt = $pdo->prepare("
            UPDATE commissions
            SET dealer_notes = CONCAT(
                    IFNULL(dealer_notes, ''),
                    IF(dealer_notes IS NOT NULL AND dealer_notes != '', '\n', ''),
                    '[dealer_suspended: account suspended by admin on ',
                    DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i'),
                    ']'
                ),
                updated_at = NOW()
            WHERE dealer_id = ? AND status = 'pending'
        ");
        $freezeStmt->execute([$dealerId]);
        $commissionsFrozen = $freezeStmt->rowCount();
    }

    $logStmt = $pdo->prepare("
        INSERT INTO audit_logs
            (actor_id, action, entity_type, entity_id, before_data, after_data, ip_address, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
    ");

    $logStmt->execute([
        $adminId,
        'dealer.suspended',
        'dealer',
        $dealerId,
        json_encode(['status' => 'active']),
        json_encode([
            'status'             => 'suspended',
            'cars_paused'        => $carsPaused,
            'commissions_frozen' => $commissionsFrozen,
        ]),
        $_SERVER['REMOTE_ADDR'] ?? null,
    ]);

    return [
        'cars_paused'        => $carsPaused,
        'commissions_frozen' => $commissionsFrozen,
    ];
}

/** Take the "[dealer_suspended: …]" marker off a dealership's pending commissions (reinstated, or its principal changed). */
function sdDealerCommissionsUnfreeze(int $dealerId): int
{
    $pdo = Database::getInstance();
    $commissionsUnfrozen = 0;
    if (sdCommissionNotesReady()) {
        $unfreezeStmt = $pdo->prepare("
            UPDATE commissions
            SET dealer_notes = NULLIF(
                  TRIM(
                    REGEXP_REPLACE(
                      IFNULL(dealer_notes, ''),
                      '\\n?\\[dealer_suspended:[^\\]]*\\]',
                      ''
                    )
                  ),
                  ''
                ),
                updated_at = NOW()
            WHERE dealer_id = ? AND status = 'pending'
              AND dealer_notes LIKE '%[dealer_suspended:%'
        ");
        $unfreezeStmt->execute([$dealerId]);
        $commissionsUnfrozen = $unfreezeStmt->rowCount();
    }
    return $commissionsUnfrozen;
}

function reinstateDealer(int $dealerId, int $adminId): array
{
    $pdo = Database::getInstance();

    $dealerStmt = $pdo->prepare("
        SELECT d.user_id, d.company_name, u.status
        FROM dealers d
        JOIN users u ON u.id = d.user_id
        WHERE d.id = ?
    ");
    $dealerStmt->execute([$dealerId]);
    $dealerRow = $dealerStmt->fetch();

    if (!$dealerRow) {
        error_log("[SalesDesk] reinstateDealer: dealer #{$dealerId} not found.");
        return ['cars_reinstated' => 0, 'cars_still_paused' => 0, 'commissions_unfrozen' => 0];
    }

    if ($dealerRow['status'] !== 'suspended') {
        error_log("[SalesDesk] reinstateDealer: dealer #{$dealerId} is not suspended.");
        return ['cars_reinstated' => 0, 'cars_still_paused' => 0, 'commissions_unfrozen' => 0];
    }

    $dealerUserId = (int) $dealerRow['user_id'];

    require_once __DIR__ . '/dealer_offline.php';
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE users SET status = 'active', updated_at = NOW() WHERE id = ?")->execute([$dealerUserId]);
        // Only a dealership the suspension took offline comes back. One that is deactivated (0084) waits for that, and one
        // a superadmin had taken offline stays offline.
        require_once __DIR__ . '/dealer_status.php';
        $carsReinstated = $carsStillPaused = 0;
        if (!sdDealerOfflineReady()) {
            [$carsReinstated, $carsStillPaused] = sdDealerCarsBack($dealerId);
        } else {
            if (sdDealerStatusReady()) {
                $pdo->prepare('UPDATE dealers SET deactivated_was_online = 1, suspended_at = NULL, updated_at = NOW() WHERE id = ? AND suspended_at IS NOT NULL AND deactivated_at IS NOT NULL')->execute([$dealerId]);
            }
            $on = $pdo->prepare('UPDATE dealers SET is_active = 1, suspended_at = NULL, updated_at = NOW() WHERE id = ? AND suspended_at IS NOT NULL');
            $on->execute([$dealerId]);
            if ($on->rowCount() > 0) {
                [$carsReinstated, $carsStillPaused] = sdDealerCarsBack($dealerId);   // never a SalesDesk hold, or a car paused before
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    $commissionsUnfrozen = sdDealerCommissionsUnfreeze($dealerId);

    writeAuditLog(
        'dealer.reinstated',
        'dealer',
        $dealerId,
        ['status' => 'suspended'],
        [
            'status'               => 'active',
            'cars_reinstated'      => $carsReinstated,
            'cars_still_paused'    => $carsStillPaused,
            'commissions_unfrozen' => $commissionsUnfrozen,
        ],
        $adminId
    );

    return [
        'cars_reinstated'      => $carsReinstated,
        'cars_still_paused'    => $carsStillPaused,
        'commissions_unfrozen' => $commissionsUnfrozen,
    ];
}


// ============================================================
// DESK ORGANISATION SCHEMA (0013)
// ============================================================

/**
 * Has migration 0013 been applied? Broker-facing pages degrade to
 * "independent" instead of crashing if the files are deployed first.
 */
function sdOrgSchemaReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = sdSchemaHas('organizations', 'brands') && sdSchemaHas('organization_members', 'status');
        if (!$ready) {
            error_log('[SalesDesk] Desk organisation features are off: run db/0013_desk_orgs_online_dealerships.sql');
        }
    }
    return $ready;
}

/**
 * SQL condition limiting organization_members (alias) to approved agents.
 * Before migration 0013 the status column doesn't exist; then every
 * membership counts, as it did before, instead of the page crashing.
 */
function sdVerifiedMemberSql(string $alias = 'om'): string
{
    return sdOrgSchemaReady() ? " AND {$alias}.status = 'verified'" : '';
}


// ============================================================
// ORGANISATION ROLE GATING
// ============================================================

function getActiveMemberRole(int $userId, int $orgId): ?string
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT role
        FROM organization_members
        WHERE organization_id = ? AND user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$orgId, $userId]);
    $row = $stmt->fetch();
    return $row ? $row['role'] : null;
}

function requireOrgRole(string $minimumRole): void
{
    requireLogin();

    $orgId = (int) ($_SESSION['org_context'] ?? 0);
    if (!$orgId) {
        http_response_code(403);
        exit('No organisation context active.');
    }

    $userId      = (int) $_SESSION['user_id'];
    $actualRole  = getActiveMemberRole($userId, $orgId);

    $hierarchy = ['agent' => 1, 'admin' => 2, 'owner' => 3];
    $required  = $hierarchy[$minimumRole] ?? 1;
    $actual    = $hierarchy[$actualRole ?? ''] ?? 0;

    if ($actual < $required) {
        http_response_code(403);
        exit('Insufficient organisation role.');
    }
}


// ============================================================
// CACHE POLICY HELPER
// ============================================================

function applyCachePolicy(string $type): void
{
    match ($type) {
        // CACHE-2 (30 Nov 2026): public pages are personal too (session cookie, signed-in nav, saved cars),
        // and a 5-minute "public" copy let browsers and any CDN show an old page with old asset URLs.
        // "private, no-cache": the browser may keep a copy but must ask the server every time; shared
        // caches (Cloudflare, LiteSpeed) never store the page. CSS/JS stay cached for a year via sdAsset().
        'public' => header('Cache-Control: private, no-cache'),
        'api'    => header('Cache-Control: no-store'),
        default  => header('Cache-Control: no-store, no-cache, must-revalidate, private'),
    };
}


// ============================================================
// PLATFORM CONFIG
// ============================================================

function getPlatformConfig(string $key, string $default = ''): string
{
    $cache =& sdPlatformConfigCache();

    if (!isset($cache[$key])) {
        $pdo  = Database::getInstance();
        $stmt = $pdo->prepare("SELECT config_value FROM platform_config WHERE config_key = ?");
        $stmt->execute([$key]);
        $row         = $stmt->fetch();
        $cache[$key] = $row ? $row['config_value'] : null;
    }

    return $cache[$key] ?? $default;
}

function getPlatformConfigInt(string $key, int $default = 0): int
{
    return (int) getPlatformConfig($key, (string) $default);
}

/** Per-request cache of getPlatformConfig(). */
function &sdPlatformConfigCache(): array
{
    static $cache = [];
    return $cache;
}

/** Forget cached settings after writing platform_config in the same request (e.g. the new pricing switch). */
function sdPlatformConfigForget(?string $key = null): void
{
    $cache =& sdPlatformConfigCache();
    if ($key === null) {
        $cache = [];
    } else {
        unset($cache[$key]);
    }
}


// ============================================================
// MISC
// ============================================================

function sanitizeInput(string $data): string
{
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}

/**
 * Rands as the platform writes them: "R 349 900", with non-breaking spaces (after the R and between
 * thousands) so a price never wraps. Moved here from views/partials/vehicle-card.php in Dec 2026 so every
 * page uses it. Short filter labels ("R250k") are sdTaxPriceLabel(); plan prices ("R99") are sdPriceText().
 */
function sdRand(float|int|string|null $amount, int $decimals = 0): string
{
    return 'R' . "\u{00A0}" . number_format((float) $amount, $decimals, '.', "\u{00A0}");
}

/** "R 1 234.50" (two decimals): invoices, payouts, commission. Was "R 1,234.50" until Dec 2026. */
function formatZAR(float $amount): string
{
    return sdRand($amount, 2);
}

/**
 * CRM (0027): the buyer's first name, which is all a broker sees of the buyer.
 * Scrubbed or empty names come back as 'Buyer'.
 */
function sdBuyerFirstName(?string $name): string
{
    $first = strtok(trim((string) $name), " \t");
    return ($first === false || $first === '' || $first[0] === '[') ? 'Buyer' : $first;
}

function writeAuditLog(
    string $action,
    string $entityType,
    int $entityId,
    ?array $beforeData = null,
    ?array $afterData  = null,
    ?int $actorId      = null
): void {
    $pdo    = Database::getInstance();
    $actor  = $actorId ?? (isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null);

    // 0015: while an admin works inside a dealership (dealer workspace),
    // stamp every entry so the trail reads "Lindi (admin, operator) did X
    // for Sandton VW" — never a principal who wasn't there.
    $ws = $GLOBALS['sdWorkspace'] ?? null;
    if ($ws && ($ws['mode'] ?? 'principal') !== 'principal') {
        $afterData = ($afterData ?? []) + ['_workspace' => [
            'dealer_id'     => $ws['dealer_id'],
            'mode'          => $ws['mode'],
            'admin_user_id' => $ws['actor_id'],
        ]];
    }

    $ip     = $_SERVER['REMOTE_ADDR'] ?? null;
    $ua     = $_SERVER['HTTP_USER_AGENT'] ?? null;

    $pdo->prepare("
        INSERT INTO audit_logs
            (actor_id, action, entity_type, entity_id,
             before_data, after_data, ip_address, user_agent, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ")->execute([
        $actor,
        $action,
        $entityType,
        $entityId,
        $beforeData !== null ? json_encode($beforeData) : null,
        $afterData  !== null ? json_encode($afterData)  : null,
        $ip,
        $ua ? mb_substr($ua, 0, 255) : null,
    ]);
}


// ============================================================
// COMMISSION STATE MACHINE
// ============================================================

const COMMISSION_TRANSITIONS = [
    'pending'    => ['approved'],
    'approved'   => ['scheduled'],
    'scheduled'  => ['processing'],
    'processing' => ['paid', 'failed'],
    'failed'     => ['scheduled'],
    'paid'       => [],
];

function transitionCommissionStatus(
    int $commissionId,
    string $newStatus,
    int $actorId,
    ?string $notes = null
): bool {
    $pdo = Database::getInstance();

    $stmt = $pdo->prepare("
        SELECT id, status, broker_id, dealer_id, organization_id,
               gross_amount, platform_fee, net_amount
        FROM commissions
        WHERE id = ?
        FOR UPDATE
    ");

    $pdo->beginTransaction();

    try {
        $stmt->execute([$commissionId]);
        $commission = $stmt->fetch();

        if (!$commission) {
            $pdo->rollBack();
            error_log("[SalesDesk] transitionCommissionStatus: commission #{$commissionId} not found.");
            return false;
        }

        $currentStatus = $commission['status'];
        $isPlatformCommission = $commission['broker_id'] === null;

        $allowed = COMMISSION_TRANSITIONS[$currentStatus] ?? [];

        // MIGRATION 0012: a platform commission (no broker attributed)
        // has nobody to pay out to, so it never goes through the
        // scheduled/processing payout pipeline. From 'approved' it can
        // go straight to 'paid' ("dealer invoice settled", not "broker
        // paid"), and — even though COMMISSION_TRANSITIONS allows
        // approved → scheduled for the normal broker case — that path
        // is explicitly removed here, so a platform commission can
        // never reach 'scheduled' and therefore createPayoutRecord()
        // can never be called for it (see that function's docblock).
        if ($isPlatformCommission && $currentStatus === 'approved') {
            $allowed = array_diff($allowed, ['scheduled']);
            $allowed[] = 'paid';
        }

        if (!in_array($newStatus, $allowed, true)) {
            $pdo->rollBack();
            error_log("[SalesDesk] transitionCommissionStatus: invalid transition {$currentStatus} → {$newStatus}.");
            return false;
        }

        // 0017: a staff-closed deal on a principal's dealership waits for
        // the principal's confirmation before any money moves.
        if (function_exists('sdConfirmationBlock') && sdConfirmationBlock($commissionId, $newStatus)) {
            $pdo->rollBack();
            error_log("[SalesDesk] transitionCommissionStatus: commission #{$commissionId} awaits dealer confirmation.");
            return false;
        }

        // 0016 four-eyes: whoever closed the deal may not move its money.
        if ($why = sdFourEyesViolation($commissionId, $actorId, $newStatus)) {
            $pdo->rollBack();
            writeAuditLog('commission.four_eyes_blocked', 'commission', $commissionId,
                ['status' => $currentStatus], ['attempted' => $newStatus], $actorId);
            error_log("[SalesDesk] transitionCommissionStatus: four-eyes block, user #{$actorId} on commission #{$commissionId}.");
            return false;
        }

        $timestampCol = match ($newStatus) {
            'approved' => ', approved_at = NOW()',
            'paid'     => ', paid_at = NOW()',
            default    => '',
        };

        $pdo->prepare("
            UPDATE commissions
            SET status = ?, updated_at = NOW() {$timestampCol}
            WHERE id = ?
        ")->execute([$newStatus, $commissionId]);

        $afterData = ['status' => $newStatus];
        if ($isPlatformCommission) {
            $afterData['is_platform'] = true;
        }
        if ($notes) {
            $afterData['note'] = $notes;
        }

        writeAuditLog(
            "commission.{$newStatus}",
            'commission',
            $commissionId,
            ['status' => $currentStatus],
            $afterData,
            $actorId
        );

        $pdo->commit();
        return true;

    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log("[SalesDesk] transitionCommissionStatus exception: " . $e->getMessage());
        return false;
    }
}

/**
 * MIGRATION 0012: c.broker_id is now nullable (platform-attributed
 * commissions have no broker). bu/bp joins changed from JOIN to
 * LEFT JOIN so a platform commission still returns its car/dealer
 * data instead of vanishing from the result set entirely — callers
 * (invoice emails, admin commission views) should treat a null
 * broker_email/broker_first as "platform, no broker to pay" and
 * branch their display accordingly.
 */
function getCommissionById(int $commissionId): array|false
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT
            c.*,
            l.uuid          AS lead_uuid,
            l.buyer_name,
            l.buyer_email,
            l.car_id,
            l.attribution_type,
            cars.make       AS car_make,
            cars.model      AS car_model,
            cars.year       AS car_year,
            cars.price      AS car_price,
            bu.email        AS broker_email,
            bp.first_name   AS broker_first,
            bp.last_name    AS broker_last,
            COALESCE(du.email, (
                SELECT mu.email FROM dealer_managers dm
                JOIN users mu ON mu.id = dm.admin_user_id AND mu.status = 'active'   -- 0014: skip suspended admins
                WHERE dm.dealer_id = d.id ORDER BY dm.id LIMIT 1
            ))              AS dealer_email,
            d.company_name  AS dealer_company,
            o.name          AS org_name
        FROM commissions c
        JOIN leads       l    ON l.id = c.lead_id
        JOIN cars             ON cars.id = l.car_id
        LEFT JOIN users  bu   ON bu.id = c.broker_id
        LEFT JOIN profiles bp ON bp.user_id = c.broker_id
        JOIN dealers     d    ON d.id = c.dealer_id
        LEFT JOIN users  du   ON du.id = d.user_id
        LEFT JOIN organizations o ON o.id = c.organization_id
        WHERE c.id = ?
    ");
    $stmt->execute([$commissionId]);
    return $stmt->fetch();
}

function computeNetAmount(float $grossAmount, float $feePct): float
{
    $fee = round($grossAmount * ($feePct / 100), 2);
    return round($grossAmount - $fee, 2);
}


// ============================================================
// PAYOUT HELPERS
// ============================================================

function getBrokerBankAccount(int $brokerId, ?int $orgId = null): array|false
{
    // PLANS 2a (0020): the org takes no cut — a commission is ALWAYS paid
    // into the broker's own primary account. $orgId is ignored; it used to
    // route the money to the org's bank account (old broker-agency model),
    // which would now mean paying a broker's commission to a dealership.
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT * FROM bank_accounts
        WHERE user_id = ? AND organization_id IS NULL AND is_primary = 1
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$brokerId]);
    return $stmt->fetch();
}

/**
 * MIGRATION 0012: callers must not invoke this at all for a platform
 * commission (broker_id IS NULL on the commissions row) — there is no
 * broker and no bank account to pay out to. This function's signature
 * stays frozen (still requires a real int $brokerId) precisely so a
 * platform commission literally cannot reach this call without the
 * caller first resolving a broker id, which will fail loudly instead
 * of silently paying out to nobody. transitionCommissionStatus()
 * above now enforces this from the other direction too: a platform
 * commission can never reach 'scheduled' status in the first place,
 * so the codepath that calls createPayoutRecord() on a scheduling
 * transition can never fire for one.
 */
function createPayoutRecord(
    int $commissionId,
    int $brokerId,
    int $bankAccountId,
    float $amount,
    int $adminId,
    ?int $orgId = null
): int {
    $pdo            = Database::getInstance();
    $idempotencyKey = generateIdempotencyKey($commissionId, $brokerId, $orgId);
    $uuid           = generateUuidV4();

    $check = $pdo->prepare("SELECT id, status FROM payouts WHERE idempotency_key = ?");
    $check->execute([$idempotencyKey]);
    $existing = $check->fetch();
    if ($existing) {
        return (int) $existing['id'];
    }

    $pdo->prepare("
        INSERT INTO payouts
            (uuid, commission_id, broker_id, organization_id, bank_account_id,
             amount, status, idempotency_key, scheduled_at, created_at)
        VALUES (?, ?, ?, ?, ?, ?, 'scheduled', ?, NOW(), NOW())
    ")->execute([
        $uuid,
        $commissionId,
        $brokerId,
        $orgId,
        $bankAccountId,
        $amount,
        $idempotencyKey,
    ]);

    $payoutId = (int) $pdo->lastInsertId();

    writeAuditLog(
        'payout.created',
        'payout',
        $payoutId,
        null,
        ['status' => 'scheduled', 'amount' => $amount, 'commission_id' => $commissionId],
        $adminId
    );

    return $payoutId;
}

function generateIdempotencyKey(int $commissionId, int $brokerId, ?int $orgId): string
{
    return 'idem-comm-' . $commissionId
        . '-broker-' . $brokerId
        . ($orgId ? '-org-' . $orgId : '');
}


// ============================================================
// RESERVED DESK SLUGS
// ============================================================

/**
 * Words a broker desk slug (salesdesk.co.za/{slug}/) can never be: every
 * top-level folder or page, and the reserved words in .htaccess §7.
 * Used by the slug check (api/salesdesks/check-slug.php), sign-up
 * (auth/authentication.php step 3) and the rename in app/settings.php.
 * Add a new top-level page here and in .htaccess §7.
 */
const SD_RESERVED_DESK_SLUGS = [
    // Folders and top-level pages
    'account', 'api', 'app', 'assets', 'auth', 'broker', 'c', 'careers', 'cars-for-sale',
    'cron', 'db', 'dealerships', 'desks', 'how-it-works', 'includes', 'index', 'news', 'newsletter',
    'outreach', 'pricing', 'public', 'scripts', 'sitemap', 'tools', 'vehicle', 'vendor',
    'views', 'uploads',
    // .htaccess §7 and planned pages
    'about', 'admin', 'brokers', 'compare', 'contact', 'dashboard', 'dealers', 'guides',
    'help', 'login', 'logout', 'popia', 'privacy', 'register', 'reviews', 'search', 'sell',
    'terms', 'support', 'plans', 'billing', 'enquiry', 'car-requests',
    // Roles and platform words
    'car', 'dealer', 'exec', 'org', 'platform', 'salesdesk',
];

function sdIsReservedDeskSlug(string $slug): bool
{
    return in_array(strtolower(trim($slug)), SD_RESERVED_DESK_SLUGS, true);
}


// ============================================================
// ADMIN DATA HELPERS
// ============================================================

/**
 * 0014: pass $scopeAdminId to limit the queue to dealerships / orgs that
 * admin manages (superadmins, and null, see everything).
 */
function getPendingVerifications(?int $scopeAdminId = null): array
{
    $pdo = Database::getInstance();
    $restrict = $scopeAdminId !== null && function_exists('isSuperadmin') && !isSuperadmin($scopeAdminId);
    $dealerScope = $restrict ? ' AND d.id IN (SELECT dm.dealer_id FROM dealer_managers dm WHERE dm.admin_user_id = ?)' : '';
    $orgScope    = $restrict ? ' AND o.id IN (SELECT om.organization_id FROM organization_managers om WHERE om.admin_user_id = ?)' : '';
    // 0020: a business org is verified through its dealership's CIPC check, so it isn't listed twice.
    require_once __DIR__ . '/business.php';
    $orgScope   .= sdLegacyOrgSql('o');

    $dealerStmt = $pdo->prepare("
        SELECT
            d.id,
            d.company_name,
            d.cipc_doc_url,
            d.verification_status,
            d.created_at        AS submitted_at,
            COALESCE(u.email, '')  AS email,
            a.city,
            a.province
        FROM dealers d
        LEFT JOIN users u ON u.id = d.user_id
        LEFT JOIN addresses a ON a.id = d.address_id
        WHERE d.verification_status = 'pending'
          AND d.cipc_doc_url IS NOT NULL{$dealerScope}
        ORDER BY d.created_at ASC
    ");
    $dealerStmt->execute($restrict ? [$scopeAdminId] : []);

    $orgStmt = $pdo->prepare("
        SELECT
            o.id,
            o.name,
            o.cipc_number,
            o.verification_status,
            o.created_at        AS submitted_at,
            u.email             AS owner_email,
            a.city,
            a.province
        FROM organizations o
        JOIN users u ON u.id = o.owner_user_id
        LEFT JOIN addresses a ON a.id = o.address_id
        WHERE o.verification_status = 'pending'{$orgScope}
        ORDER BY o.created_at ASC
    ");
    $orgStmt->execute($restrict ? [$scopeAdminId] : []);

    return [
        'dealers' => $dealerStmt->fetchAll(),
        'orgs'    => $orgStmt->fetchAll(),
    ];
}

/**
 * FIX-05 (resolved): profiles.car_limit is added by migration
 * 0010_add_profile_car_limit.sql. p.car_limit is selected below so the
 * admin table reflects the value an admin actually set via the
 * "set_car_limit" action in app/admin/users.php, instead of always
 * falling back to the platform default (which is what happened while
 * the column was missing from both the schema and this SELECT).
 */
function getUsersForAdmin(
    ?string $role   = null,
    ?string $status = null,
    ?string $search = null,
    int $limit      = 50,
    int $offset     = 0,
    ?int $scopeAdminId = null
): array {
    $pdo    = Database::getInstance();
    $where  = ['1=1'];
    $params = [];

    // 0014: limit to the users this admin is responsible for (and never
    // admin accounts — those are managed on the Admins page).
    if ($scopeAdminId !== null && function_exists('adminUserScopeSql')) {
        [$scopeSql, $scopeParams] = adminUserScopeSql($scopeAdminId, 'u');
        $where[] = $scopeSql;
        array_push($params, ...$scopeParams);
    }

    if ($role) {
        $where[]  = 'u.role = ?';
        $params[] = $role;
    }
    if ($status) {
        $where[]  = 'u.status = ?';
        $params[] = $status;
    }
    if ($search) {
        $where[]  = 'u.email LIKE ?';
        $params[] = '%' . $search . '%';
    }

    $whereClause = implode(' AND ', $where);
    $params[]    = $limit;
    $params[]    = $offset;

    $stmt = $pdo->prepare("
        SELECT
            u.id,
            u.uuid,
            u.email,
            u.role,
            u.status,
            u.email_verified,
            u.last_login,
            u.created_at,
            p.first_name,
            p.last_name,
            p.onboarding_completed,
            p.car_limit,
            d.company_name        AS dealer_company,
            d.verification_status AS dealer_verification,
            (SELECT COUNT(*) FROM organization_members om WHERE om.user_id = u.id) AS org_count
        FROM users u
        LEFT JOIN profiles p ON p.user_id = u.id
        LEFT JOIN dealers  d ON d.user_id = u.id
        WHERE {$whereClause}
        ORDER BY u.created_at DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// 0017: principal-owned dealership controls (delegation, deal
// confirmation, listing holds, handover). Loaded last: it only defines
// functions and relies on the ones above.
require_once __DIR__ . '/principal_controls.php';

// 0018: unplaced sales execs (invitations). Loaded last, like 0017.
require_once __DIR__ . '/exec_placement.php';
