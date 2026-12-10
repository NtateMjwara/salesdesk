<?php
/**
 * SalesDesk — the Platform's leads (0057 audit, D4; decided by Sfiso, 7 Dec 2026:
 * "The leads that don't belong to Brokers belong to the Platform by default. Not necessarily the Admin, the Platform.").
 *
 *   1. A buyer who came straight to SalesDesk, not through a desk, is SalesDesk's lead (attribution 'platform', no
 *      broker, since 0012): the dealership pays the full commission and no broker share is paid out. SalesDesk staff
 *      follow these leads the way a broker follows theirs: Admin → SalesDesk leads → Direct buyers.
 *   2. On a dealership SalesDesk runs (no principal), a lead nobody owns is the SalesDesk team's, not any one admin's.
 *      Every admin who can run the dealership works it (sdCrmPlatformRun(), includes/crm.php); the shared queue is
 *      Admin → SalesDesk leads → SalesDesk team.
 *
 * Read-only: leads are worked in the dealership's workspace. Admins see the dealerships they manage (superadmins: all),
 * as everywhere in admin. No buyer contact details on this page.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/superadmin.php';
require_once __DIR__ . '/crm.php';

const SD_PLATFORM_LEADS_PER_PAGE = 50;

/** WHERE fragment and params: the dealerships this admin manages (every one for a superadmin). Alias d = dealers. */
function sdPlatformLeadsScope(int $adminId): array
{
    if (isSuperadmin($adminId)) {
        return ['1 = 1', []];
    }
    return ['d.id IN (SELECT dm.dealer_id FROM dealer_managers dm WHERE dm.admin_user_id = ?)', [$adminId]];
}

/** WHERE fragment for one view. 'team': open, unowned, on a dealership SalesDesk runs. 'direct': no broker. */
function sdPlatformLeadsView(string $view): string
{
    return $view === 'direct'
        ? "l.broker_id IS NULL"
        : "d.user_id IS NULL AND l.assigned_user_id IS NULL AND l.status IN ('new', 'contacted', 'test_drive', 'negotiation')";
}

/** How many leads in each view, for the segment counts. */
function sdPlatformLeadCounts(int $adminId): array
{
    if (!sdCrmReady()) {
        return ['team' => 0, 'direct' => 0];
    }
    [$scope, $params] = sdPlatformLeadsScope($adminId);
    $out = [];
    foreach (['team', 'direct'] as $v) {
        $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM leads l JOIN dealers d ON d.id = l.dealer_id
                                                WHERE {$scope} AND " . sdPlatformLeadsView($v));
        $st->execute($params);
        $out[$v] = (int) $st->fetchColumn();
    }
    return $out;
}

/**
 * One page of a view. $q searches the car (make, model) and the dealership's name.
 * @return array{leads: list<array>, total: int, page: int, pages: int}
 */
function sdPlatformLeads(int $adminId, string $view, string $q = '', int $page = 1): array
{
    if (!sdCrmReady()) {
        return ['leads' => [], 'total' => 0, 'page' => 1, 'pages' => 0];
    }
    $pdo = Database::getInstance();
    [$scope, $params] = sdPlatformLeadsScope($adminId);
    $where = [$scope, sdPlatformLeadsView($view)];
    if ($q !== '') {
        $where[] = '(c.make LIKE ? OR c.model LIKE ? OR d.company_name LIKE ?)';
        array_push($params, "%{$q}%", "%{$q}%", "%{$q}%");
    }
    $wc = implode(' AND ', $where);

    $count = $pdo->prepare("SELECT COUNT(*) FROM leads l JOIN dealers d ON d.id = l.dealer_id JOIN cars c ON c.id = l.car_id WHERE {$wc}");
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $pages = (int) ceil($total / SD_PLATFORM_LEADS_PER_PAGE);
    $page  = max(1, min($page, max(1, $pages)));

    // The queue: oldest uncontacted first. Direct buyers: newest first.
    $order = $view === 'direct' ? 'l.created_at DESC, l.id DESC' : '(l.first_contact_at IS NULL) DESC, l.created_at ASC, l.id ASC';
    $st = $pdo->prepare("
        SELECT l.id, l.dealer_id, l.status, l.buyer_name, l.created_at, l.first_contact_at, l.last_activity_at,
               l.assigned_user_id, l.broker_id,
               c.year, c.make, c.model, d.company_name, d.user_id AS principal_id
        FROM leads l
        JOIN dealers d ON d.id = l.dealer_id
        JOIN cars c    ON c.id = l.car_id
        WHERE {$wc}
        ORDER BY {$order}
        LIMIT " . SD_PLATFORM_LEADS_PER_PAGE . ' OFFSET ' . (($page - 1) * SD_PLATFORM_LEADS_PER_PAGE));
    $st->execute($params);
    $leads = $st->fetchAll();

    // Commission on the direct buyers that closed (one query for the page, not a join).
    $ids = array_map(static fn(array $l): int => (int) $l['id'], $leads);
    $commission = [];
    if ($ids && $view === 'direct') {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $cs = $pdo->prepare("SELECT lead_id, gross_amount, status FROM commissions WHERE lead_id IN ({$in})");
        $cs->execute($ids);
        foreach ($cs->fetchAll() as $r) {
            $commission[(int) $r['lead_id']] = $r;
        }
    }
    $names = sdCrmUserNames(array_column($leads, 'assigned_user_id'));
    foreach ($leads as &$l) {
        $l['commission']    = $commission[(int) $l['id']] ?? null;
        $l['assignee_name'] = $l['assigned_user_id'] ? ($names[(int) $l['assigned_user_id']] ?? 'Former user') : null;
    }
    unset($l);
    return ['leads' => $leads, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/** Who works a lead, in words, for this page. */
function sdPlatformLeadWorker(array $l): string
{
    if ($l['assignee_name'] !== null) {
        return $l['assignee_name'];
    }
    if (!in_array($l['status'], SD_LEAD_OPEN_STATUSES, true)) {
        return '';
    }
    return $l['principal_id'] === null ? 'SalesDesk team' : 'Unassigned at the dealership';
}
