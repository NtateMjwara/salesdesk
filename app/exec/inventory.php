<?php
/**
 * SalesDesk — Sales exec Cars (the cars they listed). UX phase 2 (docs/ux/brief.md §7).
 * Views by status, search, car cards with Pause / Resume in a "⋯" menu (marking a car sold stays with
 * the dealership), and "List a car" as the header button on desktop and a floating button on phones.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/ui.php';   // UX phase 2: shared components

applyCachePolicy('auth');

$exec     = requireExecVerified();
$execId   = (int) $exec['id'];
$dealerId = (int) $exec['dealer_id'];
$pdo      = Database::getInstance();
$csrf     = generateCSRFToken();

// ── Handle status actions ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';
    $carId  = (int) ($_POST['car_id'] ?? 0);

    // Verify car belongs to this exec
    if ($carId > 0) {
        $check = $pdo->prepare("SELECT id, status FROM cars WHERE id = ? AND uploaded_by_exec_id = ?");
        $check->execute([$carId, $execId]);
        $carRow = $check->fetch();

        if ($carRow) {
            $newStatus = null;
            if ($action === 'pause'  && $carRow['status'] === 'active') $newStatus = 'paused';
            if ($action === 'resume' && $carRow['status'] === 'paused') $newStatus = 'active';
            // 0017: a SalesDesk enforcement hold can only be released by SalesDesk.
            if ($newStatus === 'active' && ($hold = sdCarHold($carId))) {
                $newStatus = null;
                $_SESSION['flash_error'] = 'SalesDesk has put this listing on hold: “' . $hold . '”. Ask your dealer principal to contact SalesDesk.';
            }

            if ($newStatus) {
                $pdo->prepare("UPDATE cars SET status = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([$newStatus, $carId]);
                writeAuditLog('car.status_changed', 'car', $carId,
                    ['status' => $carRow['status']], ['status' => $newStatus]);
                $_SESSION['flash_ok'] = "Listing " . ($newStatus === 'paused' ? 'paused' : 'resumed') . ".";
            }
        }
    }
    redirect('/app/exec/inventory' . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
}

// ── Filters ───────────────────────────────────────────────────
$filterStatus = in_array($_GET['status'] ?? '', ['active', 'paused', 'sold'], true) ? $_GET['status'] : '';
$search       = trim($_GET['q'] ?? '');

// ── Status counts ─────────────────────────────────────────────
$countsStmt = $pdo->prepare("
    SELECT status, COUNT(*) AS cnt FROM cars
    WHERE uploaded_by_exec_id = ? GROUP BY status
");
$countsStmt->execute([$execId]);
$statusCounts = ['active' => 0, 'paused' => 0, 'sold' => 0];
foreach ($countsStmt->fetchAll() as $r) {
    $statusCounts[$r['status']] = (int)$r['cnt'];
}

// ── Load cars — exec-scoped ───────────────────────────────────
$where  = ['c.uploaded_by_exec_id = ?'];
$params = [$execId];
if ($filterStatus) { $where[] = 'c.status = ?'; $params[] = $filterStatus; }
if ($search) {
    $where[] = '(c.make LIKE ? OR c.model LIKE ? OR c.colour LIKE ?)';
    $params[] = "%{$search}%"; $params[] = "%{$search}%"; $params[] = "%{$search}%";
}
$wc = implode(' AND ', $where);

$carsStmt = $pdo->prepare("
    SELECT
        c.id, c.make, c.model, c.year, c.price, c.mileage,
        c.condition_type, c.colour, c.transmission, c.fuel_type,
        c.commission_type, c.commission_value,
        c.image_urls, c.status, c.created_at, c.sold_at,
        " . (sdPhase3Ready() ? "c.hold_reason," : "NULL AS hold_reason,") . "   -- 0017: SalesDesk hold
        COUNT(DISTINCT bi.id)  AS broker_count,
        COUNT(DISTINCT l.id)   AS lead_count
    FROM cars c
    LEFT JOIN broker_inventory bi ON bi.car_id = c.id
    LEFT JOIN leads l ON l.car_id = c.id
    WHERE {$wc}
    GROUP BY c.id
    ORDER BY c.created_at DESC
    LIMIT 100
");
$carsStmt->execute($params);
$cars = $carsStmt->fetchAll();

$totalCars = array_sum($statusCounts);
$viewUrl   = static fn(string $st): string => '/app/exec/inventory' . (($q = array_filter(['status' => $st, 'q' => $search], fn($v) => $v !== '')) ? '?' . http_build_query($q) : '');
$segItems  = ['all' => ['label' => 'All', 'href' => $viewUrl(''), 'count' => $totalCars]];
foreach (['active' => 'Active', 'paused' => 'Paused', 'sold' => 'Sold'] as $k => $label) {
    $segItems[$k] = ['label' => $label, 'href' => $viewUrl($k), 'count' => $statusCounts[$k]];
}
if ($totalCars === 0) {
    $emptyHtml = sdUiEmpty('No cars listed yet', 'Brokers can’t send buyers for a car until it’s listed.', [['List a car', '/app/exec/car-upload']], 'fa-solid fa-car');
} elseif ($search !== '') {
    $emptyHtml = sdUiEmpty('Nothing matches “' . $search . '”', 'Try a make or model.', [['Clear search', '/app/exec/inventory' . ($filterStatus ? '?status=' . $filterStatus : ''), 'secondary']], 'fa-solid fa-magnifying-glass', 'no-results');
} else {
    $emptyHtml = match ($filterStatus) {
        'paused' => sdUiEmpty('No paused cars', 'Every listing is live.', [], 'fa-solid fa-check', 'done'),
        'sold'   => sdUiEmpty('No sold cars yet', 'Cars the dealership marks as sold show here.', [], 'fa-regular fa-folder-open', 'no-results'),
        default  => sdUiEmpty('No active cars', 'Resume a paused car or list a new one.', [['List a car', '/app/exec/car-upload']], 'fa-solid fa-car'),
    };
}

$pageTitle  = 'Cars';
$pageStyles = ['/assets/css/cars.css'];
ob_start();
?>

<?= sdUiPageHeader('Your *cars*', $statusCounts['active'] . ' active · ' . $statusCounts['paused'] . ' paused · ' . $statusCounts['sold'] . ' sold',
    sdUiButton('List a car', '/app/exec/car-upload', 'primary', 'fa-solid fa-plus')) ?>

<?= sdUiSegmented($segItems, $filterStatus ?: 'all', 'Cars by status') ?>
<?= sdUiFilterBar([
    'action' => '/app/exec/inventory',
    'params' => ['status' => $filterStatus, 'q' => $search],
    'search' => ['name' => 'q', 'placeholder' => 'Search make, model or colour'],
    'keep'   => ['status'],
    'count'  => count($cars),
    'noun'   => ['car', 'cars'],
]) ?>

<?php if (!$cars): ?>
<?= $emptyHtml ?>
<?php else:
  $carActions  = ['edit', 'pause', 'resume'];
  $carEditPath = '/app/exec/car-edit';   // edit-car: an exec edits the cars they listed
  $carShowExec = false;
  $carHoldWho  = 'Ask your dealer principal to contact SalesDesk.';
  require __DIR__ . '/../../views/partials/cars/car-grid.php';
endif; ?>

<?= sdUiFab('List a car', '/app/exec/car-upload') ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
