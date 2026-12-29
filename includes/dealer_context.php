<?php
/**
 * SalesDesk — Dealer workspace context  (0015)
 *
 * Every page under /app/dealer/ asks ONE question: "which dealership is
 * this request for, and may this person change it?" — requireDealerWorkspace()
 * answers it. Before 0015 each page found "the dealership whose principal
 * is the signed-in user", which left admin-managed dealerships (no
 * principal) with no way to be run.
 *
 * Relationships (see claude/dealer-workspace design, Phase 1):
 *
 *   principal  dealer role, dealers.user_id = me          → full access
 *   operator   admin, dealership has NO principal, and
 *              dealer_managers.access = 'operate' for me
 *              (or I'm a superadmin)                        → full access
 *   group      (plans 2d) principal who OWNS the business
 *              (organizations.owner_user_id) a sister dealership
 *              belongs to — switched to from the portal       → full access,
 *              except company / verification / address settings
 *              when that dealership has its own principal
 *   viewer     any other admin who manages it (access
 *              'view'), or any admin on a dealership that
 *              HAS a principal (delegation = Phase 3)       → read-only
 *
 * Admins enter a dealership through /app/admin/workspace (POST), which
 * stores $_SESSION['workspace_dealer_id']. Access is re-checked on
 * EVERY request, so taking a dealership off someone's portfolio or
 * switching them to View cuts access immediately.
 *
 * Read-only is enforced centrally: a viewer's non-GET request never
 * reaches the page's POST handler.
 *
 * Audit: while a workspace is active, writeAuditLog() stamps every
 * entry with {dealer_id, mode, admin_user_id} (see functions.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/superadmin.php';

const SD_WORKSPACE_SESSION_KEY = 'workspace_dealer_id';
const SD_PRINCIPAL_ACTIVE_KEY   = 'dealer_active_id';   // 2d: business owner's chosen dealership

/** Is the dealer_managers.access column there yet (migration 0015)? */
function sdWorkspaceSchemaReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = sdSchemaHas('dealer_managers', 'access');
        if (!$ready) {
            error_log('[SalesDesk] Dealer workspaces are read-only for admins: run db/0015_dealer_workspace.sql');
        }
    }
    return $ready;
}

/**
 * Resolve what $userId may do at $dealerId.
 *
 * @return array{dealer_id:int, company_name:string, has_principal:bool, is_active:bool,
 *               mode:string, can_write:bool, actor_id:int, reason:string}|null
 *         null = no access at all.
 */
function sdResolveDealerAccess(int $userId, string $role, ?int $dealerId): ?array
{
    $pdo = Database::getInstance();

    if ($role === 'dealer') {
        $stmt = $pdo->prepare("SELECT id, company_name, user_id, is_active FROM dealers WHERE user_id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $d = $stmt->fetch();
        // 2d: the business owner switched to another dealership in their business.
        if ($dealerId && (!$d || (int) $d['id'] !== $dealerId)) {
            $g = sdGroupDealerAccess($userId, $dealerId);
            if ($g) {
                return $g;
            }
        }
        return $d ? sdWorkspaceRow($d, 'principal', true, $userId, '') : null;
    }

    if ($role !== 'admin' || !$dealerId) {
        return null;
    }

    $stmt = $pdo->prepare("SELECT id, company_name, user_id, is_active FROM dealers WHERE id = ? LIMIT 1");
    $stmt->execute([$dealerId]);
    $d = $stmt->fetch();
    if (!$d) {
        return null;
    }

    $accessCol = sdWorkspaceSchemaReady() ? 'access' : "'view' AS access";
    $m = $pdo->prepare("SELECT {$accessCol} FROM dealer_managers WHERE dealer_id = ? AND admin_user_id = ? LIMIT 1");
    $m->execute([$dealerId, $userId]);
    $access  = $m->fetchColumn();              // 'view' | 'operate' | false
    $isSuper = isSuperadmin($userId);

    if ($access === false && !$isSuper) {
        return null;                            // not their dealership
    }
    // 0017: the principal may have let SalesDesk in for a while.
    $deleg = ($d['user_id'] !== null && function_exists('sdActiveDelegation')) ? sdActiveDelegation((int) $d['id']) : null;
    return sdAdminWorkspaceRow($d, $access, $isSuper, $deleg, $userId);
}

/**
 * Perf (Dec 2026 audit): sdResolveDealerAccess() for an admin over many dealerships (admin → Dealerships list),
 * with the dealerships, manager rows and active delegations read in one query each. Same rules, same rows.
 *
 * @return array<int, array>  dealerId => workspace row (dealerships the admin can't open are left out)
 */
function sdResolveAdminDealerAccessMany(int $userId, array $dealerIds): array
{
    $ids = array_values(array_filter(array_unique(array_map('intval', $dealerIds)), static fn (int $i): bool => $i > 0));
    if (!$ids) {
        return [];
    }
    $pdo = Database::getInstance();
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $ds  = $pdo->prepare("SELECT id, company_name, user_id, is_active FROM dealers WHERE id IN ({$in})");
    $ds->execute($ids);
    $dealers = [];
    foreach ($ds->fetchAll() as $d) {
        $dealers[(int) $d['id']] = $d;
    }
    $accessCol = sdWorkspaceSchemaReady() ? 'access' : "'view' AS access";
    $ms = $pdo->prepare("SELECT dealer_id, {$accessCol} FROM dealer_managers WHERE admin_user_id = ? AND dealer_id IN ({$in})");
    $ms->execute(array_merge([$userId], $ids));
    $access = [];
    foreach ($ms->fetchAll() as $m) {
        $access[(int) $m['dealer_id']] ??= $m['access'];
    }
    $delegs = [];
    if (function_exists('sdPhase3Ready') && sdPhase3Ready()) {
        $dl = $pdo->prepare("SELECT * FROM dealer_delegations
                             WHERE dealer_id IN ({$in}) AND revoked_at IS NULL AND starts_at <= NOW() AND expires_at > NOW()
                             ORDER BY id DESC");
        $dl->execute($ids);
        foreach ($dl->fetchAll() as $row) {
            $delegs[(int) $row['dealer_id']] ??= $row;   // newest first, like sdActiveDelegation()
        }
    }
    $isSuper = isSuperadmin($userId);
    $out = [];
    foreach ($dealers as $id => $d) {
        $a = $access[$id] ?? false;
        if ($a === false && !$isSuper) {
            continue;
        }
        $out[$id] = sdAdminWorkspaceRow($d, $a, $isSuper, $d['user_id'] !== null ? ($delegs[$id] ?? null) : null, $userId);
    }
    return $out;
}

/** The admin's workspace row for one dealership, from what sdResolveDealerAccess() looked up. */
function sdAdminWorkspaceRow(array $d, string|false $access, bool $isSuper, ?array $deleg, int $userId): array
{
    if ($d['user_id'] !== null) {
        if ($deleg) {
            $row = sdWorkspaceRow($d, 'delegate', true, $userId, '');
            $row['delegation_expires_at'] = $deleg['expires_at'];
            $row['delegation_note']       = $deleg['note'];
            return $row;
        }
        return sdWorkspaceRow($d, 'viewer', false, $userId,
            'This dealership has its own principal, so SalesDesk staff can view it but not change it '
            . '(unless the principal grants access from their Settings).');
    }
    if ($access === 'operate' || ($isSuper && sdWorkspaceSchemaReady())) {
        return sdWorkspaceRow($d, 'operator', true, $userId, '');
    }
    return sdWorkspaceRow($d, 'viewer', false, $userId,
        'You have view access to this dealership. A superadmin can switch you to Operate.');
}

/**
 * 2d: may this principal open $dealerId as the owner of its business?
 * Returns a 'group' workspace row, or null.
 */
function sdGroupDealerAccess(int $userId, int $dealerId): ?array
{
    if (!function_exists('sdBusinessReady')) {
        require_once __DIR__ . '/business.php';
    }
    if (!sdBusinessReady()) {
        return null;
    }
    $stmt = Database::getInstance()->prepare("
        SELECT d.id, d.company_name, d.user_id, d.is_active
        FROM dealers d
        JOIN organizations o ON o.id = d.organization_id AND o.is_active = 1
        WHERE d.id = ? AND o.owner_user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$dealerId, $userId]);
    $d = $stmt->fetch();
    return $d ? sdWorkspaceRow($d, 'group', true, $userId, '') : null;
}

/**
 * 2d: every dealership a principal can open in the portal: their own,
 * plus the others in a business they own. Own dealership first.
 *
 * @return array<int, array{id:int, company_name:string, is_active:int, is_own:int}>
 */
function sdPrincipalDealerships(int $userId): array
{
    if (!function_exists('sdBusinessReady')) {
        require_once __DIR__ . '/business.php';
    }
    $pdo = Database::getInstance();
    if (!sdBusinessReady()) {
        $s = $pdo->prepare("SELECT id, company_name, is_active, 1 AS is_own FROM dealers WHERE user_id = ? LIMIT 1");
        $s->execute([$userId]);
        return $s->fetchAll();
    }
    $s = $pdo->prepare("
        SELECT d.id, d.company_name, d.is_active, (d.user_id = ?) AS is_own
        FROM dealers d
        LEFT JOIN organizations o ON o.id = d.organization_id AND o.is_active = 1
        WHERE d.user_id = ? OR o.owner_user_id = ?
        ORDER BY is_own DESC, d.company_name
    ");
    $s->execute([$userId, $userId, $userId]);
    return $s->fetchAll();
}

function sdWorkspaceRow(array $d, string $mode, bool $canWrite, int $actorId, string $reason): array
{
    return [
        'dealer_id'     => (int) $d['id'],
        'company_name'  => (string) $d['company_name'],
        'has_principal' => $d['user_id'] !== null,
        'is_active'     => (bool) $d['is_active'],
        'mode'          => $mode,
        'can_write'     => $canWrite,
        'actor_id'      => $actorId,
        'reason'        => $reason,
    ];
}

/** The active workspace for this request (null for principals / outside the dealer portal). */
function sdCurrentWorkspace(): ?array
{
    return $GLOBALS['sdWorkspace'] ?? null;
}

/**
 * True when someone other than the dealership's own principal is working
 * inside it: an admin, or (2d) the business owner in 'group' mode. Callers
 * that mean SalesDesk staff only should also check sdInGroupWorkspace().
 */
function sdInStaffWorkspace(): bool
{
    $ws = sdCurrentWorkspace();
    return $ws !== null && $ws['mode'] !== 'principal';
}

/** 2d: the business owner is running a sister dealership. */
function sdInGroupWorkspace(): bool
{
    $ws = sdCurrentWorkspace();
    return $ws !== null && $ws['mode'] === 'group';
}

/**
 * Gate for every /app/dealer/ page and dealer API.
 *
 *   $opts['api']            true → answer blocked requests with JSON, not a redirect
 *   $opts['allow_inactive'] true → don't bounce when the dealership is offline
 *   $opts['principal_only'] true → page changes are principal-only even for
 *                           delegates (company / verification / address settings)
 *   $opts['inventory_refresh'] true → this page imports / refreshes stock. A
 *                           SUPERADMIN on a principal-owned dealership (normally
 *                           view-only) may write here, as mode 'refresh' —
 *                           dealers don't always keep their stock current.
 *                           Only the import pages and the Motus enrich API
 *                           pass this; every other page stays view-only.
 *                           The principal is notified and sees the import in
 *                           their SalesDesk activity feed (audit stamp).
 *
 * Returns the context; also stored in $GLOBALS['sdWorkspace'] for the
 * layout (banner, nav) and the audit log.
 */
function requireDealerWorkspace(array $opts = []): array
{
    requireLogin();
    $role   = $_SESSION['user_role'] ?? '';
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $isApi  = !empty($opts['api']);

    if ($role === 'admin') {
        requireRole('admin');                   // re-checks status / role in the DB
    } elseif ($role !== 'dealer') {
        sdWorkspaceDeny($isApi, 403, 'Access denied.', '/');
    }

    $dealerId = $role === 'admin'
        ? (int) ($_SESSION[SD_WORKSPACE_SESSION_KEY] ?? 0)
        : ((int) ($_SESSION[SD_PRINCIPAL_ACTIVE_KEY] ?? 0) ?: null);   // 2d: business owner's switch
    $ctx      = sdResolveDealerAccess($userId, $role, $dealerId);
    if ($role === 'dealer' && $dealerId && $ctx && $ctx['dealer_id'] !== $dealerId) {
        unset($_SESSION[SD_PRINCIPAL_ACTIVE_KEY]);   // no longer theirs to open: back to their own dealership
    }

    if ($ctx === null && $role === 'dealer') {
        // A dealer account that isn't a principal (any more): includes/dealer_principal.php. Say so.
        $choices = $isApi ? [] : sdPrincipalDealerships($userId);
        sdDealerStopPage($isApi, 'no_dealership', '', '', $choices);
    }
    if ($ctx === null) {
        unset($_SESSION[SD_WORKSPACE_SESSION_KEY]);
        sdWorkspaceDeny($isApi, 403,
            $dealerId ? 'You no longer have access to that dealership.' : 'Choose a dealership to open first.',
            '/app/admin/dealerships');
    }

    // 0084: deactivated by a superadmin. Nobody works in it, SalesDesk staff included, until it's activated again.
    if (!$ctx['is_active'] && ($off = sdDealerDeactivation($ctx['dealer_id']))) {
        if ($role === 'admin') {
            unset($_SESSION[SD_WORKSPACE_SESSION_KEY]);
            sdWorkspaceDeny($isApi, 403, $ctx['company_name'] . ' is deactivated. Activate it first.', '/app/admin/dealerships-view?id=' . $ctx['dealer_id'] . '&tab=status');
        }
        if ($ctx['mode'] === 'group') {        // the business owner had switched to it: back to their own dealership
            unset($_SESSION[SD_PRINCIPAL_ACTIVE_KEY]);
            sdWorkspaceDeny($isApi, 403, $ctx['company_name'] . ' is deactivated, so you can’t open it for now.', '/app/dealer/dashboard');
        }
        sdDealerStopPage($isApi, 'deactivated', $ctx['company_name'], (string) $off['deactivated_reason'],
            $isApi ? [] : sdPrincipalDealerships($userId), $ctx['dealer_id']);
    }

    // ── Superadmin stock refresh on a principal-owned dealership ──
    // Set BEFORE $GLOBALS so the banner, body class and audit stamp all
    // say 'refresh' rather than 'viewer' on these pages.
    if (!empty($opts['inventory_refresh'])
        && $role === 'admin'
        && $ctx['mode'] === 'viewer'
        && $ctx['has_principal']
        && isSuperadmin($userId)) {
        $ctx['mode']      = 'refresh';
        $ctx['can_write'] = true;
        $ctx['reason']    = '';
    }

    $GLOBALS['sdWorkspace'] = $ctx;

    // ── Central read-only enforcement ─────────────────────────
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (in_array($ctx['mode'], ['delegate', 'group'], true) && $ctx['has_principal']
        && !empty($opts['principal_only']) && !in_array($method, ['GET', 'HEAD'], true)) {
        $ctx['can_write'] = false;
        $ctx['reason']    = 'Company, verification and address settings stay with the principal.';
    }
    if (!$ctx['can_write'] && !in_array($method, ['GET', 'HEAD'], true)) {
        writeAuditLog('workspace.write_blocked', 'dealer', $ctx['dealer_id'], null,
            ['path' => parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)], $userId);
        $back = parse_url($_SERVER['REQUEST_URI'] ?? '/app/dealer/dashboard.php', PHP_URL_PATH) ?: '/app/dealer/dashboard.php';
        sdWorkspaceDeny($isApi, 403, 'View only — nothing was changed. ' . $ctx['reason'], $back);
    }

    return $ctx;
}

/** 0084: the deactivation of a dealership (deactivated_at, deactivated_reason), or null when it isn't deactivated. */
function sdDealerDeactivation(int $dealerId): ?array
{
    if (!sdSchemaHas('dealers', 'deactivated_at')) {
        return null;
    }
    $s = Database::getInstance()->prepare('SELECT deactivated_at, deactivated_reason FROM dealers WHERE id = ? AND deactivated_at IS NOT NULL');
    $s->execute([$dealerId]);
    return $s->fetch() ?: null;
}

/**
 * A dealer who can't work right now: their dealership is deactivated ('deactivated'), or they aren't a principal
 * ('no_dealership'). A page that says so, with the other dealerships they can still open (business owners).
 */
function sdDealerStopPage(bool $isApi, string $why, string $company, string $reason, array $choices, int $exceptId = 0): never
{
    if ($isApi) {
        sdWorkspaceDeny(true, 403, $why === 'deactivated' ? $company . ' is deactivated.' : 'You don’t run a dealership on SalesDesk.', '/');
    }
    $choices = array_values(array_filter($choices, static fn (array $c): bool => (int) $c['id'] !== $exceptId && !sdDealerDeactivation((int) $c['id'])));
    http_response_code(403);
    require __DIR__ . '/../views/dealer-stopped.php';
    exit;
}

/** Stop the request: JSON for APIs, flash + redirect for pages. */
function sdWorkspaceDeny(bool $isApi, int $status, string $message, string $redirectTo): never
{
    if ($isApi) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $message]);
        exit;
    }
    $_SESSION['flash_error'] = $message;
    redirect($redirectTo);
}

/**
 * 0057 audit (D1): where to go after opening a workspace from a link. Only a dealer-portal path is accepted
 * (/app/dealer/…, with an optional query), so the link can't send anyone off-site or into another area.
 */
function sdWorkspaceNext(string $next): ?string
{
    return preg_match('#^/app/dealer/[A-Za-z0-9/_\-]*(\?[A-Za-z0-9_\-=&%]*)?$#', $next) ? $next : null;
}

/** A link for an admin to one dealership's page: opens that workspace first (app/admin/workspace.php). */
function sdWorkspaceLink(int $dealerId, string $next): string
{
    return '/app/admin/workspace?open=' . $dealerId . '&next=' . rawurlencode($next);
}

/**
 * Dealerships an admin can open, with the access they'd get.
 * @return list<array{id:int,company_name:string,has_principal:bool,access:string}>
 */
function sdWorkspaceChoices(int $adminId): array
{
    $accessCol = sdWorkspaceSchemaReady() ? 'dm.access' : "'view'";
    $join      = adminScopeJoin($adminId);
    $stmt = Database::getInstance()->prepare("
        SELECT d.id, d.company_name, d.user_id, {$accessCol} AS access
        FROM dealers d
        {$join} dealer_managers dm ON dm.dealer_id = d.id AND dm.admin_user_id = ?
        ORDER BY d.company_name
    ");
    $stmt->execute([$adminId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $ctx = sdResolveDealerAccess($adminId, 'admin', (int) $r['id']);
        if ($ctx) {
            $out[] = ['id' => (int) $r['id'], 'company_name' => $r['company_name'],
                      'has_principal' => $r['user_id'] !== null, 'mode' => $ctx['mode']];
        }
    }
    return $out;
}

/**
 * Superadmin: set an admin's access on a dealership they manage.
 * @return array{0:bool,1:string}
 */
function saSetDealerAccess(int $dealerId, int $adminId, string $access, int $actorId): array
{
    if (!in_array($access, ['view', 'operate'], true)) {
        return [false, 'Unknown access level.'];
    }
    if (!sdWorkspaceSchemaReady()) {
        return [false, 'Run migration 0015 first (Admin → Migrations).'];
    }
    $pdo = Database::getInstance();
    $d = $pdo->prepare("SELECT company_name, user_id FROM dealers WHERE id = ? LIMIT 1");
    $d->execute([$dealerId]);
    $dealer = $d->fetch();
    if (!$dealer) {
        return [false, 'That dealership was not found.'];
    }
    if ($access === 'operate' && $dealer['user_id'] !== null) {
        return [false, $dealer['company_name'] . ' has its own principal, so staff can only view it.'];
    }

    $cur = $pdo->prepare("SELECT access FROM dealer_managers WHERE dealer_id = ? AND admin_user_id = ? LIMIT 1");
    $cur->execute([$dealerId, $adminId]);
    $before = $cur->fetchColumn();
    if ($before === false) {
        return [false, 'That admin doesn’t manage this dealership.'];
    }
    if ($before === $access) {
        return [true, 'No change.'];
    }

    $pdo->prepare("UPDATE dealer_managers SET access = ? WHERE dealer_id = ? AND admin_user_id = ?")
        ->execute([$access, $dealerId, $adminId]);
    writeAuditLog('dealer.manager_access_changed', 'dealer', $dealerId,
        ['admin_user_id' => $adminId, 'access' => $before],
        ['admin_user_id' => $adminId, 'access' => $access], $actorId);

    return [true, $access === 'operate'
        ? 'They can now run ' . $dealer['company_name'] . ' — cars, imports, leads and team.'
        : 'They now have view-only access to ' . $dealer['company_name'] . '.'];
}

/** Small badge for a workspace mode (operator / viewer / principal). */
function sdWorkspaceAccessBadge(string $mode): string
{
    return match ($mode) {
        'operator'  => '<span class="badge badge-ws-operate"><i class="fa-solid fa-screwdriver-wrench"></i> Operate</span>',
        'delegate'  => '<span class="badge badge-ws-operate"><i class="fa-solid fa-handshake"></i> Delegated</span>',
        'refresh'   => '<span class="badge badge-ws-operate"><i class="fa-solid fa-rotate"></i> Stock refresh</span>',
        'principal' => '<span class="badge badge-verified">Principal</span>',
        default     => '<span class="badge badge-ws-view"><i class="fa-regular fa-eye"></i> View</span>',
    };
}
