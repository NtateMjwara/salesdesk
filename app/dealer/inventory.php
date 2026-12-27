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
require_once '../../includes/inventory_list.php';   // pages of 48 cars, one menu form (Dec 2026 audit)
require_once '../../includes/lead_outcomes.php';    // 0057 audit: "Who bought it?" when a car with open leads sells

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
    sdInventoryPostAction();   // the card menu's car_action = "pause:123"
    validateCSRF();
    $action = $_POST['action'] ?? '';
    $carId  = (int) ($_POST['car_id'] ?? 0);

    // A2 (Sfiso, 7 Dec 2026): the dealership said who bought a car that had open leads.
    if ($action === 'sold_outcome' && $carId > 0) {
        [$ok, $msg] = sdSaleRecordOutcome($carId, $dealerId, max(0, (int) ($_POST['lead_id'] ?? 0)), (string) $dealer['company_name']);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($ok ? '/app/dealer/inventory' : '/app/dealer/inventory?sold=' . $carId);
    }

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
                // A2: a car with open leads asks who bought it first. Without leads it's sold straight away (A1).
                if (sdSaleOpenLeads($carId, $dealerId)) {
                    redirect('/app/dealer/inventory?sold=' . $carId);
                }
                sdSaleCarSold($carId, $dealerId, null);
                $_SESSION['flash_ok'] = 'Marked as sold. The car has come off SalesDesk and your Cars list.';
            }

            if ($newStatus) {
                $pdo->prepare("
                    UPDATE cars
                    SET status = ?, sold_at = " . ($newStatus === 'sold' ? 'NOW()' : 'sold_at') . (sdSchemaHas('cars', 'exec_paused_at') ? ', exec_paused_at = NULL' : '')
                    . (sdSchemaHas('cars', 'kept_paused_at') ? ', kept_paused_at = ' . ($newStatus === 'paused' ? 'NOW()' : 'NULL') : '') . ", updated_at = NOW()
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

// ── Load cars: one page of 48 (sdInventoryPage(), Dec 2026 audit) ──
$list = sdInventoryPage($pdo, $whereClause, $params,
    (sdPhase3Ready() ? 'c.hold_reason,' : 'NULL AS hold_reason,')   // 0017
    . (sdVipReady() ? ' c.network_only, c.network_exclusive,' : ' 0 AS network_only, 0 AS network_exclusive,'),   // 4a
    true, (int) ($_GET['page'] ?? 1));
$cars = $list['cars'];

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

// ── A2: "Who bought it?" for a car with open leads that's being marked sold ──
$soldCar = null;
if ($ws['can_write'] && ($soldId = (int) ($_GET['sold'] ?? 0)) > 0) {
    $sc = $pdo->prepare("SELECT id, year, make, model, price FROM cars WHERE id = ? AND dealer_id = ? AND status IN ('active', 'paused')");
    $sc->execute([$soldId, $dealerId]);
    $soldCar   = $sc->fetch() ?: null;
    $soldLeads = $soldCar ? sdSaleOpenLeads($soldId, $dealerId) : [];
    if ($soldCar && !$soldLeads) {
        $soldCar = null;   // its leads were sorted out meanwhile: the normal menu's "Mark as sold" does the rest
    }
}
if ($soldCar) {
    $stageNames = ['new' => 'New', 'contacted' => 'Contacted', 'test_drive' => 'Test drive', 'negotiation' => 'Negotiating'];
    $pageTitle  = 'Who bought it? · Cars';
    $pageStyles[] = '/assets/css/crm.css';
    ob_start();
    ?>
<?= sdUiPageHeader('Who *bought it*?', trim("{$soldCar['year']} {$soldCar['make']} {$soldCar['model']}") . ' · R ' . number_format((float) $soldCar['price'], 0, '.', ' '), '', '/app/dealer/inventory', 'Cars') ?>
<form method="POST" action="/app/dealer/inventory" class="ui-card sold-who">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
  <input type="hidden" name="action" value="sold_outcome">
  <input type="hidden" name="car_id" value="<?= (int) $soldCar['id'] ?>">
  <fieldset class="lead-stages">
    <legend class="sold-who__legend">This car has <?= count($soldLeads) ?> open lead<?= count($soldLeads) === 1 ? '' : 's' ?>. Choose the buyer who bought it, so the
      right broker is paid and the others are told it has sold.</legend>
    <?php foreach ($soldLeads as $i => $sl): ?>
    <label class="lead-stage">
      <input type="radio" name="lead_id" value="<?= (int) $sl['id'] ?>" required<?= $i === 0 ? ' checked' : '' ?>>
      <span class="lead-stage__label"><?= htmlspecialchars($sl['buyer_name'] ?? 'Buyer details removed') ?>
        <span class="lead-opt"><?= $stageNames[$sl['status']] ?? $sl['status'] ?> · <?= htmlspecialchars($sl['desk_name'] ?? 'No broker') ?> · enquired <?= date('d M', strtotime((string) $sl['created_at'])) ?></span></span>
    </label>
    <?php endforeach; ?>
    <label class="lead-stage">
      <input type="radio" name="lead_id" value="0" required>
      <span class="lead-stage__label">Someone else <span class="lead-opt">These leads end as “the car was sold to another buyer”, and their brokers are told.</span></span>
    </label>
  </fieldset>
  <p class="ui-field__help">Choosing a buyer closes their deal: it raises the commission invoice, exactly as closing it on Leads does.</p>
  <div class="lead-modal__actions">
    <?= sdUiButton('Cancel', '/app/dealer/inventory', 'secondary') ?>
    <?= sdUiButton('Mark as sold', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) ?>
  </div>
</form>
<?php
    $pageContent = ob_get_clean();
    require_once '../../views/layout-app.php';
    exit;
}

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
    'count'  => $list['total'],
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
<?= sdUiPager($list['page'], $list['pages'], static fn (int $p): string => sdInventoryUrl('/app/dealer/inventory', $filters, $p)) ?>

<?= sdUiFab('List a car', '/app/dealer/car-upload') ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
