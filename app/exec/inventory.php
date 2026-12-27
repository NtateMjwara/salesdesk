<?php
/**
 * SalesDesk — Sales exec Cars. UX phase 2 (docs/ux/brief.md §7).
 * 0057 audit (Sfiso, 7 Dec 2026): the whole dealership's cars (B2: most stock is imported), with a "Listed by" filter;
 * Edit / Pause / Resume only on the cars this exec listed, and only at their current dealership (B1).
 * Views by status, search, car cards with Edit / Pause / Resume in a "⋯" menu (marking a car sold stays with
 * the dealership; a sold car leaves this page and its counts, Sfiso 30 Nov 2026), and "List a car" as the header button on desktop and a floating button on phones.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/ui.php';   // UX phase 2: shared components
require_once '../../includes/inventory_list.php';   // pages of 48 cars, one menu form (Dec 2026 audit)

applyCachePolicy('auth');

$exec     = requireExecVerified();
$execId   = (int) $exec['id'];
$dealerId = (int) $exec['dealer_id'];
$pdo      = Database::getInstance();
$csrf     = generateCSRFToken();

// ── Handle status actions ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    sdInventoryPostAction();   // the card menu's car_action = "pause:123"
    $action = $_POST['action'] ?? '';
    $carId  = (int) ($_POST['car_id'] ?? 0);

    // Verify car belongs to this exec
    if ($carId > 0) {
        $check = $pdo->prepare("SELECT id, status FROM cars WHERE id = ? AND uploaded_by_exec_id = ? AND dealer_id = ?");
        $check->execute([$carId, $execId, $dealerId]);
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
                $pdo->prepare("UPDATE cars SET status = ?" . (sdSchemaHas('cars', 'exec_paused_at') ? ', exec_paused_at = NULL' : '')
                    . (sdSchemaHas('cars', 'kept_paused_at') ? ', kept_paused_at = ' . ($newStatus === 'paused' ? 'NOW()' : 'NULL') : '') . ", updated_at = NOW() WHERE id = ?")
                    ->execute([$newStatus, $carId]);   // 0057: a pause or resume by hand is never undone by a reinstatement
                writeAuditLog('car.status_changed', 'car', $carId,
                    ['status' => $carRow['status']], ['status' => $newStatus]);
                $_SESSION['flash_ok'] = "Listing " . ($newStatus === 'paused' ? 'paused' : 'resumed') . ".";
            }
        }
    }
    redirect('/app/exec/inventory' . ($_SERVER['QUERY_STRING'] ? '?' . $_SERVER['QUERY_STRING'] : ''));
}

// ── Filters ───────────────────────────────────────────────────
$filterStatus = in_array($_GET['status'] ?? '', ['active', 'paused'], true) ? $_GET['status'] : '';   // sold cars aren't shown
$search       = trim($_GET['q'] ?? '');
$filterBy     = ($_GET['by'] ?? '') === 'me' ? 'me' : '';   // B2: '' = the whole dealership

// ── Status counts (the dealership's cars, or this exec's) ─────
$scope       = 'c.dealer_id = ?' . ($filterBy === 'me' ? ' AND c.uploaded_by_exec_id = ?' : '');
$scopeParams = $filterBy === 'me' ? [$dealerId, $execId] : [$dealerId];
$countsStmt = $pdo->prepare("
    SELECT c.status, COUNT(*) AS cnt FROM cars c
    WHERE {$scope} AND c.status <> 'sold' GROUP BY c.status
");
$countsStmt->execute($scopeParams);
$statusCounts = ['active' => 0, 'paused' => 0];
foreach ($countsStmt->fetchAll() as $r) {
    if (isset($statusCounts[$r['status']])) {
        $statusCounts[$r['status']] = (int) $r['cnt'];
    }
}

// ── Load cars — dealership-scoped ─────────────────────────────
$where  = [$scope, "c.status <> 'sold'"];
$params = $scopeParams;
if ($filterStatus) { $where[] = 'c.status = ?'; $params[] = $filterStatus; }
if ($search) {
    $where[] = '(c.make LIKE ? OR c.model LIKE ? OR c.colour LIKE ?)';
    $params[] = "%{$search}%"; $params[] = "%{$search}%"; $params[] = "%{$search}%";
}
$wc = implode(' AND ', $where);

// One page of 48 (sdInventoryPage(), Dec 2026 audit)
$list = sdInventoryPage($pdo, $wc, $params, sdPhase3Ready() ? 'c.hold_reason,' : 'NULL AS hold_reason,', true, (int) ($_GET['page'] ?? 1));   // 0017: SalesDesk hold; who listed it
$cars = $list['cars'];

$totalCars = array_sum($statusCounts);
$filters   = ['status' => $filterStatus, 'by' => $filterBy, 'q' => $search];
$viewUrl   = static fn(string $st): string => '/app/exec/inventory' . (($q = array_filter(['status' => $st, 'by' => $filterBy, 'q' => $search], fn($v) => $v !== '')) ? '?' . http_build_query($q) : '');
$segItems  = ['all' => ['label' => 'All', 'href' => $viewUrl(''), 'count' => $totalCars]];
foreach (['active' => 'Active', 'paused' => 'Paused'] as $k => $label) {
    $segItems[$k] = ['label' => $label, 'href' => $viewUrl($k), 'count' => $statusCounts[$k]];
}
if ($totalCars === 0 && $filterBy === 'me') {
    $emptyHtml = sdUiEmpty('You haven’t listed a car yet', 'Brokers can’t send buyers for a car until it’s listed. You can still work leads on the dealership’s other cars.',
        [['List a car', '/app/exec/car-upload'], ['See all the dealership’s cars', '/app/exec/inventory', 'secondary']], 'fa-solid fa-car');
} elseif ($totalCars === 0) {
    $emptyHtml = sdUiEmpty('No cars listed yet', 'Brokers can’t send buyers for a car until it’s listed.', [['List a car', '/app/exec/car-upload']], 'fa-solid fa-car');
} elseif ($search !== '') {
    $emptyHtml = sdUiEmpty('Nothing matches “' . $search . '”', 'Try a make or model.', [['Clear search', $viewUrl($filterStatus), 'secondary']], 'fa-solid fa-magnifying-glass', 'no-results');
} else {
    $emptyHtml = match ($filterStatus) {
        'paused' => sdUiEmpty('No paused cars', 'Every listing is live.', [], 'fa-solid fa-check', 'done'),
        default  => sdUiEmpty('No active cars', 'Resume a paused car or list a new one.', [['List a car', '/app/exec/car-upload']], 'fa-solid fa-car'),
    };
}

$pageTitle  = 'Cars';
$pageStyles = ['/assets/css/cars.css'];
ob_start();
?>

<?= sdUiPageHeader($filterBy === 'me' ? 'Your *cars*' : 'The dealership’s *cars*',
    $exec['dealer_name'] . ' · ' . $statusCounts['active'] . ' active · ' . $statusCounts['paused'] . ' paused',
    sdUiButton('List a car', '/app/exec/car-upload', 'primary', 'fa-solid fa-plus')) ?>

<?= sdUiSegmented($segItems, $filterStatus ?: 'all', 'Cars by status') ?>
<?= sdUiFilterBar([
    'action' => '/app/exec/inventory',
    'params' => $filters,
    'search' => ['name' => 'q', 'placeholder' => 'Search make, model or colour'],
    'fields' => [['name' => 'by', 'label' => 'Listed by', 'options' => ['' => 'Anyone at the dealership', 'me' => 'Me']]],
    'keep'   => ['status'],
    'count'  => $list['total'],
    'noun'   => ['car', 'cars'],
]) ?>

<?php if (!$cars): ?>
<?= $emptyHtml ?>
<?php else:
  $carActions     = ['edit', 'pause', 'resume'];
  $carActionOwner = $execId;               // B2: only on the cars this exec listed
  $carEditPath    = '/app/exec/car-edit';   // edit-car: an exec edits the cars they listed
  $carShowExec    = true;
  $carHoldWho  = 'Ask your dealer principal to contact SalesDesk.';
  require __DIR__ . '/../../views/partials/cars/car-grid.php';
endif; ?>
<?= sdUiPager($list['page'], $list['pages'], static fn (int $p): string => sdInventoryUrl('/app/exec/inventory', $filters, $p)) ?>

<?= sdUiFab('List a car', '/app/exec/car-upload') ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
