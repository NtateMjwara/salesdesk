<?php
/**
 * SalesDesk — Dealer Cars (inventory). UX phase 2 (docs/ux/brief.md §7).
 * Every car the dealership lists: views by status (segmented control), search and a "Listed by"
 * filter (the shared filter pattern), car cards with Edit / Pause / Resume / Mark as sold in a "⋯" menu,
 * Sold cars leave this page and its counts (Sfiso, 30 Nov 2026): marking a car sold takes it off SalesDesk.
 * The row stays in the database for its leads and commissions.
 * and "List a car" as the header button on desktop and a floating button on phones.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/vip_network.php';   // 4a: network-only badge
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';   // UX phase 2: shared components

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/dealer_context.php';
$ws = requireDealerWorkspace();   // 0015: principal, or admin in a dealer workspace

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

// ── Dealer record ─────────────────────────────────────────────
$dealerStmt = $pdo->prepare("SELECT id AS dealer_id, company_name FROM dealers WHERE id = ? AND is_active = 1");
$dealerStmt->execute([$ws['dealer_id']]);
$dealer = $dealerStmt->fetch();
if (!$dealer) redirect('/app/dealer/dashboard.php');

$dealerId   = (int) $dealer['dealer_id'];
$csrf       = generateCSRFToken();

// ── Handle status change actions ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';
    $carId  = (int) ($_POST['car_id'] ?? 0);

    // Verify car belongs to this dealer.
    if ($carId > 0) {
        $carCheck = $pdo->prepare("SELECT id, status FROM cars WHERE id = ? AND dealer_id = ?");
        $carCheck->execute([$carId, $dealerId]);
        $carRow = $carCheck->fetch();

        if ($carRow) {
            $newStatus = null;
            if ($action === 'pause'  && $carRow['status'] === 'active')  $newStatus = 'paused';
            if ($action === 'resume' && $carRow['status'] === 'paused')  $newStatus = 'active';
            // 0017: a SalesDesk enforcement hold can only be released by SalesDesk.
            if ($newStatus === 'active' && ($hold = sdCarHold($carId))) {
                $newStatus = null;
                $_SESSION['flash_error'] = 'SalesDesk has put this listing on hold: “' . $hold . '”. Contact SalesDesk to release it.';
            }
            if ($action === 'sold'   && in_array($carRow['status'], ['active','paused'], true)) {
                $newStatus = 'sold';
            }

            if ($newStatus) {
                $pdo->prepare("
                    UPDATE cars
                    SET status = ?, sold_at = " . ($newStatus === 'sold' ? 'NOW()' : 'sold_at') . ", updated_at = NOW()
                    WHERE id = ?
                ")->execute([$newStatus, $carId]);   // sold_at decided in PHP: avoids collation error 1267

                writeAuditLog("car.status_changed", 'car', $carId,
                    ['status' => $carRow['status']], ['status' => $newStatus]);
                $_SESSION['flash_ok'] = $newStatus === 'sold'
                    ? 'Marked as sold. The car has come off SalesDesk and your Cars list.'
                    : 'Listing updated to ' . $newStatus . '.';
            }
        }
    }
    redirect('/app/dealer/inventory' . ($_GET ? '?' . http_build_query($_GET) : ''));
}

// ── Filter state ──────────────────────────────────────────────
$filterExec   = (string) ($_GET['exec'] ?? '');    // '', 'mine', or an exec id
$filterStatus = in_array($_GET['status'] ?? '', ['active', 'paused'], true) ? $_GET['status'] : '';   // sold cars aren't shown
$search       = trim($_GET['q'] ?? '');

// ── Load verified execs for filter chips ─────────────────────
$execsStmt = $pdo->prepare("
    SELECT se.id, p.first_name, p.last_name
    FROM sales_executives se
    LEFT JOIN profiles p ON p.user_id = se.user_id
    WHERE se.dealer_id = ? AND se.verification_status = 'verified'
    ORDER BY p.first_name, p.last_name
");
$execsStmt->execute([$dealerId]);
$execs = $execsStmt->fetchAll();

// ── Build WHERE clause ────────────────────────────────────────
$where  = ['c.dealer_id = ?', "c.status <> 'sold'"];
$params = [$dealerId];

if ($filterExec === 'mine') {
    $where[]  = 'c.uploaded_by_exec_id IS NULL';
} elseif (is_numeric($filterExec) && (int)$filterExec > 0) {
    $where[]  = 'c.uploaded_by_exec_id = ?';
    $params[] = (int)$filterExec;
}

if ($filterStatus) {
    $where[]  = 'c.status = ?';
    $params[] = $filterStatus;
}

if ($search) {
    $where[]  = '(c.make LIKE ? OR c.model LIKE ? OR c.colour LIKE ?)';
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}

$whereClause = implode(' AND ', $where);

// ── Count by status ───────────────────────────────────────────
$countStmt = $pdo->prepare("
    SELECT status, COUNT(*) AS cnt FROM cars WHERE dealer_id = ? AND status <> 'sold' GROUP BY status
");
$countStmt->execute([$dealerId]);
$statusCounts = ['active' => 0, 'paused' => 0];
foreach ($countStmt->fetchAll() as $row) {
    if (isset($statusCounts[$row['status']])) {
        $statusCounts[$row['status']] = (int) $row['cnt'];
    }
}
$totalCars = array_sum($statusCounts);

// ── Load cars ─────────────────────────────────────────────────
$carsStmt = $pdo->prepare("
    SELECT
        c.id, c.uuid, c.make, c.model, c.year, c.price, c.mileage,
        c.condition_type, c.body_type, c.colour, c.transmission, c.fuel_type,
        c.commission_type, c.commission_value,
        c.image_urls, c.status, c.created_at, c.sold_at,
        c.uploaded_by_exec_id,
        " . (sdPhase3Ready() ? "c.hold_reason," : "NULL AS hold_reason,") . "   -- 0017
        " . (sdVipReady() ? "c.network_only, c.network_exclusive," : "0 AS network_only, 0 AS network_exclusive,") . "   -- 4a
        COUNT(DISTINCT bi.id) AS broker_count,
        COUNT(DISTINCT l.id)  AS lead_count,
        COUNT(DISTINCT CASE WHEN l.status = 'closed' THEN l.id END) AS deals_count,
        -- exec info
        CONCAT(p.first_name, ' ', p.last_name) AS exec_name
    FROM cars c
    LEFT JOIN broker_inventory bi ON bi.car_id = c.id
    LEFT JOIN leads l ON l.car_id = c.id
    LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id
    LEFT JOIN profiles p ON p.user_id = se.user_id
    WHERE {$whereClause}
    GROUP BY c.id
    ORDER BY c.created_at DESC
    LIMIT 100
");
array_push($params);
$carsStmt->execute($params);
$cars = $carsStmt->fetchAll();

$execOptions = ['' => 'Anyone', 'mine' => 'The dealership (not an exec)'];
foreach ($execs as $ex) {
    $execOptions[(string) $ex['id']] = trim("{$ex['first_name']} {$ex['last_name']}") ?: 'Sales exec';
}
$filters  = ['status' => $filterStatus, 'exec' => $filterExec, 'q' => $search];
$viewUrl  = static fn(string $st): string => '/app/dealer/inventory' . (($q = array_filter(['status' => $st, 'exec' => $filterExec, 'q' => $search], fn($v) => $v !== '')) ? '?' . http_build_query($q) : '');
$segItems = ['all' => ['label' => 'All', 'href' => $viewUrl(''), 'count' => $totalCars]];
foreach (['active' => 'Active', 'paused' => 'Paused'] as $k => $label) {
    $segItems[$k] = ['label' => $label, 'href' => $viewUrl($k), 'count' => $statusCounts[$k]];
}

if ($totalCars === 0) {
    $emptyHtml = sdUiEmpty('No cars listed yet', 'Brokers can’t send you buyers until you list a car. List one now, or bring in your stock from your website or a CSV file.',
        [['List a car', '/app/dealer/car-upload'], ['Import cars', '/app/dealer/import']], 'fa-solid fa-car');
} elseif ($search !== '' || $filterExec !== '') {
    $emptyHtml = sdUiEmpty('Nothing matches these filters', 'Try fewer filters, or search by make or model.',
        [['Clear filters', '/app/dealer/inventory' . ($filterStatus ? '?status=' . $filterStatus : ''), 'secondary']], 'fa-solid fa-magnifying-glass', 'no-results');
} else {
    $emptyHtml = match ($filterStatus) {
        'paused' => sdUiEmpty('No paused cars', 'Every listing is live.', [], 'fa-solid fa-check', 'done'),
        default  => sdUiEmpty('No active cars', 'Resume a paused car or list a new one.', [['List a car', '/app/dealer/car-upload']], 'fa-solid fa-car'),
    };
}

$pageTitle  = 'Cars';
$pageStyles = ['/assets/css/cars.css'];

ob_start();
?>
<?php require __DIR__ . '/../../views/partials/dealer-listings-paused.php'; /* 3b */ ?>

<?= sdUiPageHeader('Your *cars*', $statusCounts['active'] . ' active · ' . $statusCounts['paused'] . ' paused',
    sdUiButton('List a car', '/app/dealer/car-upload', 'primary', 'fa-solid fa-plus')) ?>

<?= sdUiSegmented($segItems, $filterStatus ?: 'all', 'Cars by status') ?>
<?= sdUiFilterBar([
    'action' => '/app/dealer/inventory',
    'params' => $filters,
    'search' => ['name' => 'q', 'placeholder' => 'Search make, model or colour'],
    'fields' => $execs ? [['name' => 'exec', 'label' => 'Listed by', 'options' => $execOptions]] : [],
    'keep'   => ['status'],
    'count'  => count($cars),
    'noun'   => ['car', 'cars'],
]) ?>

<?php if (!$cars): ?>
<?= $emptyHtml ?>
<?php else:
  $carActions  = $ws['can_write'] ? ['edit', 'pause', 'resume', 'sold'] : [];
  $carEditPath = '/app/dealer/car-edit';   // edit-car
  $carShowExec = true;
  $carHoldWho  = 'Contact SalesDesk to release it.';
  require __DIR__ . '/../../views/partials/cars/car-grid.php';
endif; ?>

<?= sdUiFab('List a car', '/app/dealer/car-upload') ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
