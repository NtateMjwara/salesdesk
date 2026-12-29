<?php
/**
 * SalesDesk — Admin-managed dealerships & desk organisations  (0012)
 *
 * Shared helpers for:
 *   app/admin/dealerships.php       — list + create dealerships
 *   app/admin/dealerships-view.php  — manage one dealership (team, details, managers)
 *   app/admin/approvals.php         — pending sales exec + agent requests (0013)
 *   app/admin/desk-orgs.php         — list + create desk organisations
 *   app/admin/desk-orgs-view.php    — manage one organisation (requests, agents, details, managers)
 *
 * SCOPING RULE: an admin only sees and acts on dealerships / orgs where
 * they have a row in dealer_managers / organization_managers. Every
 * page loads its entity through the scoped getters below — never by id
 * alone — so a tampered id in a POST can't reach someone else's entity.
 *
 * 0014: superadmins see and act on every dealership / org. The scoped
 * queries use adminScopeJoin(): JOIN for admins, LEFT JOIN (same ON
 * condition, same bound parameter) for superadmins — see superadmin.php.
 * Adding / removing managing admins is a superadmin action.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/filter-whitelists.php';
require_once __DIR__ . '/org_membership.php';
require_once __DIR__ . '/superadmin.php';
require_once __DIR__ . '/dealer_context.php';
require_once __DIR__ . '/business.php';       // 2b: networks are scoped through dealerships
require_once __DIR__ . '/entitlements.php';   // 2b: network size cap

const SD_PROVINCES = [
    'Eastern Cape', 'Free State', 'Gauteng', 'KwaZulu-Natal', 'Limpopo',
    'Mpumalanga', 'North West', 'Northern Cape', 'Western Cape',
];


// ============================================================
// SCOPE CHECKS
// ============================================================

function adminManagesDealer(int $adminId, int $dealerId): bool
{
    if (isSuperadmin($adminId)) {
        return true;
    }
    $stmt = Database::getInstance()->prepare(
        "SELECT 1 FROM dealer_managers WHERE dealer_id = ? AND admin_user_id = ? LIMIT 1"
    );
    $stmt->execute([$dealerId, $adminId]);
    return (bool) $stmt->fetchColumn();
}

function adminManagesOrg(int $adminId, int $orgId): bool
{
    if (isSuperadmin($adminId)) {
        return true;
    }
    $stmt = Database::getInstance()->prepare(
        "SELECT 1 FROM organization_managers WHERE organization_id = ? AND admin_user_id = ? LIMIT 1"
    );
    $stmt->execute([$orgId, $adminId]);
    return (bool) $stmt->fetchColumn();
}

/** Dealership row (with address) if this admin manages it, else false. */
function getManagedDealer(int $adminId, int $dealerId): array|false
{
    $join = adminScopeJoin($adminId);
    $stmt = Database::getInstance()->prepare("
        SELECT d.*, a.province, a.city, a.suburb, a.street_line1, a.postal_code,
               pu.email AS principal_email
        FROM dealers d
        {$join} dealer_managers dm ON dm.dealer_id = d.id AND dm.admin_user_id = ?
        LEFT JOIN addresses a  ON a.id  = d.address_id
        LEFT JOIN users pu     ON pu.id = d.user_id
        WHERE d.id = ?
        LIMIT 1
    ");
    $stmt->execute([$adminId, $dealerId]);
    return $stmt->fetch();
}

/** Organisation row (with address) if this admin manages it, else false. */
function getManagedOrg(int $adminId, int $orgId): array|false
{
    $join = adminScopeJoin($adminId);
    $stmt = Database::getInstance()->prepare("
        SELECT o.*, a.province, a.city, a.suburb
        FROM organizations o
        {$join} organization_managers om ON om.organization_id = o.id AND om.admin_user_id = ?
        LEFT JOIN addresses a ON a.id = o.address_id
        WHERE o.id = ?
        LIMIT 1
    ");
    $stmt->execute([$adminId, $orgId]);
    return $stmt->fetch();
}


// ============================================================
// SHARED UTILITIES
// ============================================================

/** Unique URL slug for dealers / organizations. */
function adminUniqueSlug(string $table, string $name, int $maxLen, ?int $ignoreId = null): string
{
    if (!in_array($table, ['dealers', 'organizations'], true)) {
        throw new InvalidArgumentException('Bad slug table');
    }
    $base = strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $name), '-'));
    $base = trim(substr($base, 0, $maxLen - 4), '-') ?: ($table === 'dealers' ? 'dealer' : 'org');
    $pdo  = Database::getInstance();
    $slug = $base;
    $n    = 2;
    // Org slugs become /desks/{slug}/ hubs — never issue one that is a
    // real /desks/ route or file (see .htaccess §5, desks/org.php).
    $reserved = $table === 'organizations' ? ['independent', 'org', 'index'] : [];
    while (true) {
        if (in_array($slug, $reserved, true)) {
            $slug = $base . '-' . $n++;
            continue;
        }
        $sql    = "SELECT id FROM {$table} WHERE slug = ?" . ($ignoreId ? " AND id != ?" : '') . " LIMIT 1";
        $check  = $pdo->prepare($sql);
        $check->execute($ignoreId ? [$slug, $ignoreId] : [$slug]);
        if (!$check->fetch()) {
            return $slug;
        }
        $slug = $base . '-' . $n++;
    }
}

/**
 * Create or update an address row from POST-style fields.
 * Returns the address id (or null if every field is blank and there was none).
 */
function adminSaveAddress(?int $addressId, array $in): ?int
{
    $fields = [
        'province'     => in_array($in['province'] ?? '', SD_PROVINCES, true) ? $in['province'] : null,
        'city'         => trim($in['city'] ?? '') ?: null,
        'suburb'       => trim($in['suburb'] ?? '') ?: null,
        'street_line1' => trim($in['street_line1'] ?? '') ?: null,
        'postal_code'  => trim($in['postal_code'] ?? '') ?: null,
    ];
    foreach ($fields as $k => $v) {
        if ($v !== null) {
            $fields[$k] = mb_substr($v, 0, $k === 'postal_code' ? 10 : 120);
        }
    }
    $pdo = Database::getInstance();

    if ($addressId) {
        $pdo->prepare("
            UPDATE addresses
            SET province = ?, city = ?, suburb = ?, street_line1 = ?, postal_code = ?, updated_at = NOW()
            WHERE id = ?
        ")->execute([...array_values($fields), $addressId]);
        return $addressId;
    }

    if (!array_filter($fields)) {
        return null;
    }
    $pdo->prepare("
        INSERT INTO addresses (province, city, suburb, street_line1, postal_code, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, NOW(), NOW())
    ")->execute(array_values($fields));
    return (int) $pdo->lastInsertId();
}

/** "Toyota, Ford" → '["Toyota","Ford"]' (or null). */
function adminBrandFocusJson(string $raw): ?string
{
    $brands = array_values(array_unique(array_filter(array_map(
        static fn($b) => mb_substr(trim($b), 0, 40),
        explode(',', $raw)
    ))));
    return $brands ? json_encode(array_slice($brands, 0, 20), JSON_UNESCAPED_UNICODE) : null;
}

/** '["Toyota","Ford"]' → "Toyota, Ford" */
function adminBrandFocusText(?string $json): string
{
    $arr = $json ? json_decode($json, true) : null;
    return is_array($arr) ? implode(', ', $arr) : '';
}

/** Only http(s) URLs are stored for logos. */
function adminCleanUrl(string $raw): ?string
{
    $url = trim($raw);
    if ($url === '') {
        return null;
    }
    return (filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url))
        ? mb_substr($url, 0, 512)
        : null;
}

/** Look up an active admin by email (for adding co-managers). */
function adminFindActiveAdmin(string $email): array|false
{
    $stmt = Database::getInstance()->prepare(
        "SELECT id, email FROM users WHERE email = ? AND role = 'admin' AND status = 'active' LIMIT 1"
    );
    $stmt->execute([trim($email)]);
    return $stmt->fetch();
}

/**
 * Managers of a dealership or org.
 * @param 'dealer'|'org' $type
 */
function adminListManagers(string $type, int $entityId): array
{
    [$table, $col] = $type === 'dealer'
        ? ['dealer_managers', 'dealer_id']
        : ['organization_managers', 'organization_id'];

    // 0015: dealer managers carry an access level (view | operate).
    $access = ($type === 'dealer' && function_exists('sdWorkspaceSchemaReady') && sdWorkspaceSchemaReady())
        ? 'm.access' : "'view'";
    $stmt = Database::getInstance()->prepare("
        SELECT m.admin_user_id, m.created_at, u.email, u.status, p.first_name, p.last_name, {$access} AS access
        FROM {$table} m
        JOIN users u ON u.id = m.admin_user_id
        LEFT JOIN profiles p ON p.user_id = u.id
        WHERE m.{$col} = ?
        ORDER BY m.id
    ");
    $stmt->execute([$entityId]);
    return $stmt->fetchAll();
}

/**
 * Add / remove a co-manager. Returns [ok(bool), message].
 * @param 'dealer'|'org' $type
 */
function adminAddManager(string $type, int $entityId, string $email, int $actorId): array
{
    $admin = adminFindActiveAdmin($email);
    if (!$admin) {
        return [false, 'No active admin account uses that email.'];
    }
    [$table, $col, $entity] = $type === 'dealer'
        ? ['dealer_managers', 'dealer_id', 'dealer']
        : ['organization_managers', 'organization_id', 'organization'];

    $stmt = Database::getInstance()->prepare("
        INSERT IGNORE INTO {$table} ({$col}, admin_user_id, added_by, created_at)
        VALUES (?, ?, ?, NOW())
    ");
    $stmt->execute([$entityId, (int) $admin['id'], $actorId]);
    if ($stmt->rowCount() === 0) {
        return [false, $admin['email'] . ' already manages this.'];
    }
    writeAuditLog("{$entity}.manager_added", $entity, $entityId, null,
        ['admin_user_id' => (int) $admin['id'], 'email' => $admin['email']], $actorId);
    return [true, $admin['email'] . ' can now manage this.'];
}

function adminRemoveManager(string $type, int $entityId, int $targetAdminId, int $actorId): array
{
    [$table, $col, $entity] = $type === 'dealer'
        ? ['dealer_managers', 'dealer_id', 'dealer']
        : ['organization_managers', 'organization_id', 'organization'];
    $pdo = Database::getInstance();

    $count = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$col} = ?");
    $count->execute([$entityId]);
    if ((int) $count->fetchColumn() <= 1) {
        return [false, 'There must always be at least one managing admin.'];
    }
    $pdo->prepare("DELETE FROM {$table} WHERE {$col} = ? AND admin_user_id = ?")
        ->execute([$entityId, $targetAdminId]);
    writeAuditLog("{$entity}.manager_removed", $entity, $entityId, null,
        ['admin_user_id' => $targetAdminId], $actorId);
    return [true, $targetAdminId === $actorId ? 'You no longer manage this.' : 'Manager removed.'];
}


// ============================================================
// DEALERSHIP ONLINE / OFFLINE: do buyers see it?
// "Offline" = dealers.is_active = 0 + its live listings paused.
// Managing admins switch the dealerships SalesDesk runs; superadmins
// also those with their own principal (29 Dec 2026: until then one that
// was offline when it got its principal couldn't be brought online).
// Suspending the principal (suspendDealer()) and deactivating the
// dealership (includes/dealer_status.php) are separate.
// ============================================================

/**
 * @return array{0:bool,1:string}
 */
function adminSetDealerOnline(int $adminId, int $dealerId, bool $online): array
{
    require_once __DIR__ . '/dealer_status.php';   // 0075: which cars come back; 0084: deactivated
    $pdo = Database::getInstance();
    $s   = $pdo->prepare('SELECT d.company_name, d.user_id, u.status AS principal_status' . sdDealerStateCols('d') . ' FROM dealers d LEFT JOIN users u ON u.id = d.user_id WHERE d.id = ?');
    $s->execute([$dealerId]);
    $d = $s->fetch();
    if (!$d) {
        return [false, 'That dealership was not found.'];
    }
    if ($d['user_id'] !== null && !isSuperadmin($adminId)) {
        return [false, 'This dealership has its own principal, so only a superadmin can take it offline or bring it online.'];
    }
    if ($d['deactivated_at'] !== null) {
        return [false, $d['company_name'] . ' is deactivated. Activate it first.'];
    }
    if ($online && $d['principal_status'] === 'suspended') {
        return [false, 'Its principal is suspended. Reinstate them, or change the principal, then bring it online.'];
    }
    $pdo->beginTransaction();
    try {
        $up = $pdo->prepare("UPDATE dealers SET is_active = ?, updated_at = NOW() WHERE id = ? AND is_active <> ?" . sdDealerNotDeactivatedSql());
        $up->execute([$online ? 1 : 0, $dealerId, $online ? 1 : 0]);
        if ($up->rowCount() === 0) {   // pressed twice: going off again would mark every car as "paused before"
            $pdo->rollBack();
            return [true, 'That dealership is already ' . ($online ? 'online.' : 'offline.')];
        }
        $still = 0;
        if ($online) {
            [$count, $still] = sdDealerCarsBack($dealerId);
        } else {
            $count = sdDealerCarsOff($dealerId);
        }

        writeAuditLog($online ? 'dealer.brought_online' : 'dealer.taken_offline', 'dealer', $dealerId,
            ['is_active' => $online ? 0 : 1],
            ['is_active' => $online ? 1 : 0, $online ? 'cars_restored' : 'cars_paused' => $count],
            $adminId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return [false, adminDbErrorMessage($e, 'adminSetDealerOnline', 'change the dealership status')];
    }

    return [true, $online
        ? "Dealership back online. {$count} listing(s) restored." . sdDealerStillPausedText($still)
        : "Dealership taken offline. {$count} listing(s) paused."];
}


// ============================================================
// SALES EXEC REVIEW (admin side)
// Mirrors app/dealer/team.php's principal actions so both paths
// write the same columns, audit entries and emails.
// ============================================================

/**
 * Apply approve / reject / suspend / reinstate / remove (0057) to one sales exec,
 * but only if the exec belongs to a dealership this admin manages.
 *
 * @return array{0:bool,1:string}  [ok, flash message]
 */
function adminReviewSalesExec(int $adminId, int $execId, string $action, string $reason = ''): array
{
    $pdo  = Database::getInstance();
    $join = adminScopeJoin($adminId);
    $stmt = $pdo->prepare("
        SELECT se.id, se.user_id, se.dealer_id, se.verification_status,
               d.company_name AS dealer_name,
               u.email, p.first_name, p.last_name
        FROM sales_executives se
        JOIN dealers d          ON d.id = se.dealer_id
        {$join} dealer_managers dm ON dm.dealer_id = d.id AND dm.admin_user_id = ?
        JOIN users u            ON u.id = se.user_id
        LEFT JOIN profiles p    ON p.user_id = se.user_id
        WHERE se.id = ?
        LIMIT 1
    ");
    $stmt->execute([$adminId, $execId]);
    $exec = $stmt->fetch();

    if (!$exec) {
        return [false, 'That application was not found, or it belongs to a dealership you don\'t manage.'];
    }

    $prev   = $exec['verification_status'];
    $name   = trim(($exec['first_name'] ?? '') . ' ' . ($exec['last_name'] ?? '')) ?: $exec['email'];
    $dealer = $exec['dealer_name'];
    $reason = mb_substr(trim($reason), 0, 255);

    // 0057 audit (C2): a verified exec is removed from the team, not "declined" (which left them tied to it).
    $allowed = [
        'approve'   => ['pending'],
        'reject'    => ['pending'],
        'suspend'   => ['verified'],
        'reinstate' => ['suspended', 'rejected'],
        'remove'    => ['verified', 'suspended'],
    ];
    if (!isset($allowed[$action]) || !in_array($prev, $allowed[$action], true)) {
        return [false, "Can't {$action} an application that is {$prev}."];
    }
    require_once __DIR__ . '/exec_lifecycle.php';   // 0057 audit: one rule when an exec stops working, and comes back
    if ($action === 'remove') {
        return sdExecLeave($execId, (int) $exec['dealer_id'], $adminId, 'admin', $reason);
    }
    if (in_array($action, ['approve', 'reinstate'], true)) {   // 0052 (new pricing): needs a free exec seat
        require_once __DIR__ . '/exec_seats.php';
        if ($seatErr = sdExecSeatGuard((int) $exec['dealer_id'], $execId)) {
            return [false, $seatErr];
        }
        sdExecSeatClear($execId);
    }

    switch ($action) {
        case 'approve':
            $pdo->prepare("
                UPDATE sales_executives
                SET verification_status = 'verified', verified_by = ?, verified_at = NOW(),
                    rejection_reason = NULL, updated_at = NOW()
                WHERE id = ?
            ")->execute([$adminId, $execId]);
            writeAuditLog('sales_executive.approved', 'sales_executive', $execId,
                ['verification_status' => $prev],
                ['verification_status' => 'verified', 'verified_by' => $adminId, 'via' => 'admin'], $adminId);
            sendSalesExecApproved($exec['email'], $name, $dealer);
            $restored = sdExecRestoreCars($execId, (int) $exec['dealer_id']);
            return [true, "{$name} approved for {$dealer}." . ($restored ? " {$restored} of their earlier car(s) are back on SalesDesk." : '')];

        case 'reject':
            $pdo->prepare("
                UPDATE sales_executives
                SET verification_status = 'rejected', verified_by = ?, verified_at = NOW(),
                    rejection_reason = ?, updated_at = NOW()
                WHERE id = ?
            ")->execute([$adminId, $reason ?: null, $execId]);
            writeAuditLog('sales_executive.rejected', 'sales_executive', $execId,
                ['verification_status' => $prev],
                ['verification_status' => 'rejected', 'rejection_reason' => $reason,
                 'verified_by' => $adminId, 'via' => 'admin'], $adminId);
            sendSalesExecRejected($exec['email'], $name, $dealer, $reason);
            require_once __DIR__ . '/crm.php';
            $released = sdCrmReleaseExecLeads((int) $exec['user_id']);   // 0027
            return [true, "{$name}'s request to join {$dealer} was declined." . ($released ? " {$released} open lead(s) are " . sdCrmBackToNobody((int) $exec['dealer_id']) . '.' : '')];

        case 'suspend':
            $pdo->prepare("
                UPDATE sales_executives
                SET verification_status = 'suspended', rejection_reason = ?, updated_at = NOW()
                WHERE id = ?
            ")->execute([$reason ?: null, $execId]);
            $stopped = sdExecStopCars($execId, (int) $exec['dealer_id'], $adminId);   // B3: off every desk, paid listings end
            writeAuditLog('sales_executive.suspended', 'sales_executive', $execId,
                ['verification_status' => $prev],
                ['verification_status' => 'suspended', 'rejection_reason' => $reason,
                 'cars_paused' => $stopped['paused'], 'listings_ended' => $stopped['ended'], 'via' => 'admin'], $adminId);
            require_once __DIR__ . '/crm.php';
            $released = sdCrmReleaseExecLeads((int) $exec['user_id']);   // 0027
            return [true, "{$name} suspended." . sdExecExitSummary($stopped, $released, (int) $exec['dealer_id'])];

        case 'reinstate':
            $pdo->prepare("
                UPDATE sales_executives
                SET verification_status = 'verified', verified_by = ?, verified_at = NOW(),
                    rejection_reason = NULL, updated_at = NOW()
                WHERE id = ?
            ")->execute([$adminId, $execId]);
            $restored = sdExecRestoreCars($execId, (int) $exec['dealer_id']);   // B4: only what the suspension paused
            writeAuditLog('sales_executive.reinstated', 'sales_executive', $execId,
                ['verification_status' => $prev],
                ['verification_status' => 'verified', 'verified_by' => $adminId,
                 'cars_restored' => $restored, 'via' => 'admin'], $adminId);
            sendSalesExecApproved($exec['email'], $name, $dealer);
            return [true, "{$name} reinstated." . ($restored ? " {$restored} listing(s) restored." : '')];
    }

    return [false, 'Unknown action.'];
}

/** Pending exec applications across every dealership this admin manages. */
function adminPendingExecApplications(int $adminId, ?int $dealerId = null): array
{
    $join = adminScopeJoin($adminId);
    $sql = "
        SELECT se.id, se.job_title, se.created_at, se.dealer_id,
               d.company_name AS dealer_name,
               u.email, u.email_verified,
               p.first_name, p.last_name, p.phone
        FROM sales_executives se
        JOIN dealers d          ON d.id = se.dealer_id
        {$join} dealer_managers dm ON dm.dealer_id = d.id AND dm.admin_user_id = ?
        JOIN users u            ON u.id = se.user_id
        LEFT JOIN profiles p    ON p.user_id = se.user_id
        WHERE se.verification_status = 'pending'
    ";
    $params = [$adminId];
    if ($dealerId) {
        $sql     .= " AND se.dealer_id = ?";
        $params[] = $dealerId;
    }
    $sql .= " ORDER BY se.created_at ASC";

    $stmt = Database::getInstance()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Small HTML badge for exec / verification status. */
function adminStatusBadge(string $status): string
{
    // UX phase 4: the one status pill (includes/ui.php).
    require_once __DIR__ . '/ui.php';
    return match ($status) {
        'inactive' => sdUiPill('inactive', 'Inactive', 'grey'),
        'invited'  => sdUiPill('pending', 'Invited'),   // 2c: network invitation
        default    => sdUiPill($status),
    };
}


// ============================================================
// DESK ORGANISATION AGENTS  (0013)
// Brokers apply to an org; its managing admins approve / decline,
// suspend / reinstate, or remove them. Mirrors the sales exec flow.
// ============================================================

/** Maximum number of brands one desk organisation may sell. */
const SD_ORG_MAX_BRANDS = 3;

/**
 * Validate brand picks from a form (array of makes).
 * @return array{0:?array,1:string}  [brands or null, error]
 */
function adminParseOrgBrands(array $raw): array
{
    $valid  = sdCarMakes();
    $brands = [];
    foreach ($raw as $b) {
        $b = trim((string) $b);
        if ($b === '') {
            continue;
        }
        $b = sdVocabMatchMake($b) ?? $b;     // e.g. "Range Rover" → Land Rover (0033)
        if (!in_array($b, $valid, true)) {
            return [null, "“{$b}” isn't a recognised car brand."];
        }
        $brands[$b] = true;
    }
    $brands = array_keys($brands);
    if (!$brands) {
        return [null, 'Choose at least one brand this organisation sells.'];
    }
    if (count($brands) > SD_ORG_MAX_BRANDS) {
        return [null, 'An organisation can sell at most ' . SD_ORG_MAX_BRANDS . ' brands.'];
    }
    return [$brands, ''];
}

/**
 * PLANS 2b: WHERE fragment limiting organisations (alias) to the networks an
 * admin looks after: the business's dealerships they manage (dealer_managers)
 * or, for any legacy org, organization_managers. Superadmins: everything.
 *
 * @return array{0:string,1:array}
 */
function adminNetworkScopeSql(int $adminId, string $alias = 'o'): array
{
    if (isSuperadmin($adminId)) {
        return ['1 = 1', []];
    }
    $sql    = "EXISTS (SELECT 1 FROM organization_managers sd_nom
                       WHERE sd_nom.organization_id = {$alias}.id AND sd_nom.admin_user_id = ?)";
    $params = [$adminId];
    if (sdBusinessReady()) {
        $sql     .= " OR EXISTS (SELECT 1 FROM dealers sd_nd
                                  JOIN dealer_managers sd_ndm ON sd_ndm.dealer_id = sd_nd.id AND sd_ndm.admin_user_id = ?
                                 WHERE sd_nd.organization_id = {$alias}.id)";
        $params[] = $adminId;
    }
    return ["({$sql})", $params];
}

/** Pending network applications across the businesses this admin looks after. */
function adminPendingAgentApplications(int $adminId, ?int $orgId = null): array
{
    if (sdNetworksRetired()) {
        return [];   // new pricing, phase 6: networks are retired; the applications stay on record
    }
    [$scope, $params] = adminNetworkScopeSql($adminId, 'o');
    $dealerCol = sdBusinessReady()
        ? '(SELECT MIN(d.id) FROM dealers d WHERE d.organization_id = o.id)'
        : 'NULL';
    $sql = "
        SELECT m.id, m.organization_id AS org_id, m.joined_at AS applied_at,
               o.name AS org_name, {$dealerCol} AS dealer_id,
               u.email, u.email_verified,
               p.first_name, p.last_name, p.phone,
               sd.display_name AS desk_name, sd.slug AS desk_slug,
               (SELECT COUNT(*) FROM broker_inventory bi JOIN cars c_sold ON c_sold.id = bi.car_id AND c_sold.status <> 'sold' WHERE bi.salesdesk_id = sd.id) AS desk_cars,
               (SELECT COUNT(*) FROM leads l WHERE l.broker_id = m.user_id)              AS total_leads,
               (SELECT COUNT(*) FROM organization_members m3
                 WHERE m3.user_id = m.user_id AND m3.status = 'verified')                AS other_networks
        FROM organization_members m
        JOIN organizations o          ON o.id = m.organization_id
        JOIN users u                  ON u.id = m.user_id
        LEFT JOIN profiles p          ON p.user_id = m.user_id
        LEFT JOIN salesdesks sd       ON sd.user_id = m.user_id
        WHERE m.status = 'pending' AND {$scope}
    ";
    if ($orgId) {
        $sql     .= " AND m.organization_id = ?";
        $params[] = $orgId;
    }
    $sql .= " ORDER BY m.joined_at ASC";
    $stmt = Database::getInstance()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Everyone in one network who isn't waiting for review (verified,
 * suspended, declined), for the dealership's Business tab.
 */
function adminNetworkMembers(int $orgId): array
{
    $stmt = Database::getInstance()->prepare("
        SELECT m.id, m.status, m.joined_at, m.verified_at, m.rejection_reason,
               u.email, p.first_name, p.last_name, p.phone,
               sd.display_name AS desk_name, sd.slug AS desk_slug,
               (SELECT COUNT(*) FROM broker_inventory bi JOIN cars c_sold ON c_sold.id = bi.car_id AND c_sold.status <> 'sold' WHERE bi.salesdesk_id = sd.id) AS desk_cars
        FROM organization_members m
        JOIN users u            ON u.id = m.user_id
        LEFT JOIN profiles p    ON p.user_id = m.user_id
        LEFT JOIN salesdesks sd ON sd.user_id = m.user_id
        WHERE m.organization_id = ? AND m.status <> 'pending'
        ORDER BY FIELD(m.status, 'verified', 'invited', 'suspended', 'rejected'), m.verified_at DESC
    ");
    $stmt->execute([$orgId]);
    return $stmt->fetchAll();
}

/**
 * Open or close a business's network to broker applications (Business
 * tab). The caller has already loaded the dealership through
 * getManagedDealer(). Core: sdSetNetworkOpen() in org_membership.php.
 *
 * @return array{0:bool,1:string}
 */
function adminSetNetworkOpen(int $adminId, int $dealerId, bool $open): array
{
    return sdSetNetworkOpen($dealerId, $open, $adminId);
}

/**
 * Approve / decline / suspend / reinstate / remove / cancel (invite) a
 * network broker from the admin side. Re-checks scope, so a tampered id
 * can't reach another business; the rules themselves live in
 * sdNetworkReview() (shared with the dealer portal, plans 2c).
 *
 * @return array{0:bool,1:string}
 */
function adminReviewAgent(int $adminId, int $memberId, string $action, string $reason = ''): array
{
    [$scope, $params] = adminNetworkScopeSql($adminId, 'o');
    $stmt = Database::getInstance()->prepare("
        SELECT m.organization_id
        FROM organization_members m
        JOIN organizations o ON o.id = m.organization_id
        WHERE m.id = ? AND {$scope}
        LIMIT 1
    ");
    $stmt->execute(array_merge([$memberId], $params));
    $orgId = $stmt->fetchColumn();
    if (!$orgId) {
        return [false, 'That broker was not found, or is in a network you don’t look after.'];
    }
    return sdNetworkReview((int) $orgId, $memberId, $action, $reason, $adminId);
}


// ============================================================
// SCHEMA HEALTH + ERROR REPORTING
// Admin pages call adminRequireSchema() before touching 0012/0013
// tables. If the database is missing anything, the admin sees exactly
// which migration to run instead of a blank page or a vague error.
// ============================================================

/**
 * What the admin pages need that the database doesn't have.
 * @return array<int, array{migration:string, missing:string}>
 */
function adminSchemaProblems(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $need = [
        '0012_admin_managed_dealers_orgs.sql' => [
            'columns' => ['dealers.created_by_admin_id', 'organizations.created_by_admin_id'],
            'tables'  => ['dealer_managers', 'organization_managers'],
            'nullable'=> ['dealers.user_id'],
            'indexes' => [],
        ],
        '0013_desk_orgs_online_dealerships.sql' => [
            'columns' => [
                'organizations.brands', 'organizations.description', 'organizations.agent_car_limit',
                'organizations.accepting_applications',
                'organization_members.status', 'organization_members.verified_by',
                'organization_members.verified_at', 'organization_members.rejection_reason',
                'organization_members.updated_at',
            ],
            'tables'  => [],
            // Columns that must accept NULL. A hand-made column with the same
            // name but NOT NULL (e.g. description) makes saves fail.
            'nullable'=> [
                'organizations.brands', 'organizations.description', 'organizations.agent_car_limit',
                'organization_members.verified_by', 'organization_members.verified_at',
                'organization_members.rejection_reason',
            ],
            'types'   => [
                'organizations.brands'      => ['text', 'mediumtext', 'longtext'],
                'organizations.description' => ['text', 'mediumtext', 'longtext'],
            ],
            'indexes' => ['organization_members.uq_orgmem_one_org'],
        ],
    ];

    $pdo  = Database::getInstance();
    $cols  = [];
    $types = [];
    foreach ($pdo->query("
        SELECT TABLE_NAME, COLUMN_NAME, IS_NULLABLE, DATA_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME IN ('dealers','organizations','organization_members','dealer_managers','organization_managers')
    ") as $r) {
        $cols[$r['TABLE_NAME'] . '.' . $r['COLUMN_NAME']]  = $r['IS_NULLABLE'] === 'YES';
        $types[$r['TABLE_NAME'] . '.' . $r['COLUMN_NAME']] = strtolower($r['DATA_TYPE']);
    }
    $tables = [];
    foreach ($cols as $k => $_) {
        $tables[explode('.', $k)[0]] = true;
    }
    // 0020 drops the one-org-per-broker key (brokers may join several
    // networks), so it's only required while the old desk orgs are in use.
    if (array_key_exists('dealers.organization_id', $cols)) {
        $need['0013_desk_orgs_online_dealerships.sql']['indexes'] = [];
    }

    $idx = [];
    foreach ($pdo->query("
        SELECT DISTINCT TABLE_NAME, INDEX_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'organization_members'
    ") as $r) {
        $idx[$r['TABLE_NAME'] . '.' . $r['INDEX_NAME']] = true;
    }

    $problems = [];
    foreach ($need as $migration => $req) {
        foreach ($req['tables'] as $t) {
            if (!isset($tables[$t])) $problems[] = ['migration' => $migration, 'missing' => "table {$t}"];
        }
        foreach ($req['columns'] as $c) {
            if (!array_key_exists($c, $cols)) $problems[] = ['migration' => $migration, 'missing' => "column {$c}"];
        }
        foreach ($req['nullable'] as $c) {
            if (array_key_exists($c, $cols) && !$cols[$c]) $problems[] = ['migration' => $migration, 'missing' => "{$c} must allow NULL"];
        }
        foreach (($req['types'] ?? []) as $c => $ok) {
            if (isset($types[$c]) && !in_array($types[$c], $ok, true)) {
                $problems[] = ['migration' => $migration, 'missing' => "{$c} has the wrong type ({$types[$c]})"];
            }
        }
        foreach ($req['indexes'] as $i) {
            if (!isset($idx[$i])) $problems[] = ['migration' => $migration, 'missing' => "index {$i}"];
        }
    }
    return $cache = $problems;
}

/**
 * Stop an admin page with a clear "run this migration" screen when the
 * database is behind the code.
 */
function adminRequireSchema(string $pageTitle): void
{
    $problems = adminSchemaProblems();
    if (!$problems) {
        return;
    }
    $byMigration = [];
    foreach ($problems as $p) {
        $byMigration[$p['migration']][] = $p['missing'];
    }
    ob_start();
    include __DIR__ . '/../views/partials/admin/schema-check.php';
    $pageContent = ob_get_clean();
    $pageStyles  = ['/assets/css/admin.css'];
    require __DIR__ . '/../views/layout-app.php';
    exit;
}

/**
 * Admin-facing explanation of a failed save. Logs the full error and
 * returns a message that says what actually went wrong.
 */
function adminDbErrorMessage(Throwable $e, string $context, string $what = 'save the details'): string
{
    error_log("[SalesDesk {$context}] " . get_class($e) . ': ' . $e->getMessage());

    $state = $e instanceof PDOException ? (string) ($e->errorInfo[0] ?? $e->getCode()) : '';
    $msg   = $e->getMessage();

    if ($state === '42S22' || $state === '42S02' || str_contains($msg, 'Unknown column') || str_contains($msg, "doesn't exist")) {
        preg_match("/Unknown column '([^']+)'|Table '([^']+)' doesn't exist/", $msg, $m);
        $thing = $m[1] ?? ($m[2] ?? 'a column or table');
        return "Could not {$what}: the database is missing {$thing}. Run the latest migrations "
             . "(db/0012_admin_managed_dealers_orgs.sql, then db/0013_desk_orgs_online_dealerships.sql) — both are safe to re-run.";
    }
    if (preg_match("/Column '([^']+)' cannot be null|Field '([^']+)' doesn't have a default value/", $msg, $m)) {
        $col = $m[1] ?: $m[2];
        return "Could not {$what}: the database column “{$col}” is set up differently than this release expects "
             . "(it won't accept an empty value). Open Admin → Database updates and click “Run all updates” — "
             . "it corrects the column definitions without losing data.";
    }
    if ($state === '23000') {
        return "Could not {$what}: it clashes with an existing record (" . mb_substr($msg, 0, 160) . ').';
    }
    return "Could not {$what}. Database error: " . mb_substr(preg_replace('/^SQLSTATE\[[^\]]+\]:\s*/', '', $msg), 0, 200);
}


// ============================================================
// ORGANISATION DETAILS SAVE  (shared by desk-orgs-view + diagnostics)
// ============================================================

/**
 * Validate and save an organisation's Details form.
 * $dryRun = true runs every query inside a transaction and rolls it back —
 * used by Admin → Database updates → "Test saving" to show the real error.
 *
 * @param array $org  row from getManagedOrg()
 * @param array $in   form fields ($_POST shape)
 * @return array{0:bool,1:string}
 */
function adminSaveOrgDetails(array $org, array $in, int $adminId, bool $dryRun = false): array
{
    $pdo         = Database::getInstance();
    $orgId       = (int) $org['id'];
    $name        = mb_substr(trim($in['name'] ?? ''), 0, 120);
    $cipc        = mb_substr(trim($in['cipc_number'] ?? ''), 0, 30);
    $description = mb_substr(trim($in['description'] ?? ''), 0, 1000);
    $limitRaw    = trim((string) ($in['agent_car_limit'] ?? ''));
    [$newBrands, $brandError] = adminParseOrgBrands((array) ($in['brands'] ?? []));

    $error = match (true) {
        mb_strlen($name) < 2 => 'Please enter the organisation name.',
        $newBrands === null  => $brandError,
        $limitRaw !== '' && (!ctype_digit($limitRaw) || (int) $limitRaw < 1 || (int) $limitRaw > 500)
                             => 'Agent car limit must be a number from 1 to 500, or blank for the platform default.',
        default              => '',
    };
    if ($error) {
        return [false, $error];
    }

    $verified  = ($in['verification_status'] ?? '') === 'verified';
    $newStatus = $verified
        ? 'verified'
        : (in_array($org['verification_status'], ['pending', 'rejected'], true) ? $org['verification_status'] : 'unverified');

    $pdo->beginTransaction();
    try {
        $addressId = adminSaveAddress(!empty($org['address_id']) ? (int) $org['address_id'] : null, $in);
        $slug      = $name !== $org['name'] ? adminUniqueSlug('organizations', $name, 60, $orgId) : $org['slug'];
        // verified_at is decided in PHP — comparing a bound value with a
        // string literal in SQL can hit "Illegal mix of collations" (1267).
        $verifiedAtSql = $newStatus === 'verified' ? 'COALESCE(verified_at, NOW())' : 'NULL';
        $pdo->prepare("
            UPDATE organizations
            SET name = ?, slug = ?, brands = ?, description = ?, agent_car_limit = ?,
                accepting_applications = ?, cipc_number = ?, address_id = ?, logo_url = ?,
                verification_status = ?,
                verified_at = {$verifiedAtSql},
                updated_at = NOW()
            WHERE id = ?
        ")->execute([
            $name, $slug,
            json_encode($newBrands, JSON_UNESCAPED_UNICODE),
            $description !== '' ? $description : null,
            $limitRaw !== '' ? (int) $limitRaw : null,
            !empty($in['accepting_applications']) ? 1 : 0,
            $cipc !== '' ? $cipc : null,
            $addressId,
            adminCleanUrl($in['logo_url'] ?? ''),
            $newStatus, $orgId,
        ]);
        writeAuditLog('org.updated_by_admin', 'organization', $orgId,
            ['name' => $org['name'], 'brands' => orgBrands($org['brands'] ?? null), 'verification_status' => $org['verification_status']],
            ['name' => $name, 'brands' => $newBrands, 'verification_status' => $newStatus], $adminId);

        if ($dryRun) {
            $pdo->rollBack();
            return [true, 'Test save worked (nothing was changed).'];
        }
        $pdo->commit();
        return [true, 'Organisation details saved.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return [false, adminDbErrorMessage($e, 'admin/desk-org save' . ($dryRun ? ' (test)' : ''))];
    }
}
