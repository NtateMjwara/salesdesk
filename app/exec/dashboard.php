<?php
/**
 * SalesDesk — Sales exec "Today" (dashboard). UX phase 2 (docs/ux/brief.md §7).
 * Leads with My day (the exec's own follow-ups, untouched and gone-quiet leads), then tappable
 * stat cards, their recent leads and cars as shared list rows, and empty states with a next step.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/crm.php';   // 0027: My day, assigned leads
require_once '../../includes/ui.php';    // UX phase 2: shared components

applyCachePolicy('auth');

$exec     = requireExecVerified();
$execId   = (int) $exec['id'];
$dealerId = (int) $exec['dealer_id'];
$pdo      = Database::getInstance();
$crmReady = sdCrmReady();
$execUserId = (int) $_SESSION['user_id'];

// ── KPI stats — exec-scoped ───────────────────────────────────
// Listings: the cars this exec uploaded.
$carStatsStmt = $pdo->prepare("
    SELECT
        COUNT(CASE WHEN status = 'active' THEN 1 END) AS active_cars,
        COUNT(*)                                      AS total_cars
    FROM cars
    WHERE uploaded_by_exec_id = ? AND status <> 'sold'   -- sold cars are off SalesDesk (30 Nov 2026)
");
$carStatsStmt->execute([$execId]);
$stats = $carStatsStmt->fetch();

// Leads: once the CRM is live (0027), the leads assigned to this exec, the same scope as their
// leads page and My day. Before that, leads on the cars they uploaded, as before.
$leadStatsSql = "
    SELECT
        COUNT(CASE WHEN l.created_at >= DATE_FORMAT(NOW(), '%Y-%m-01') THEN 1 END) AS leads_this_month,
        COUNT(*)                                                                    AS leads_all_time,
        COUNT(CASE WHEN l.status NOT IN ('closed', 'lost') THEN 1 END)             AS open_pipeline,
        COUNT(CASE WHEN l.status = 'closed' THEN 1 END)                            AS deals_closed
    FROM leads l
";
$leadStatsStmt = $pdo->prepare($crmReady
    ? $leadStatsSql . ' WHERE l.dealer_id = ? AND l.assigned_user_id = ?'
    : $leadStatsSql . ' JOIN cars c ON c.id = l.car_id WHERE c.uploaded_by_exec_id = ?');
$leadStatsStmt->execute($crmReady ? [$dealerId, $execUserId] : [$execId]);
$stats += $leadStatsStmt->fetch();

$convRate = ($stats['leads_all_time'] > 0)
    ? round($stats['deals_closed'] / $stats['leads_all_time'] * 100, 1)
    : 0;

// ── Recent leads on exec's cars ───────────────────────────────
$recentLeadsStmt = $pdo->prepare("
    SELECT
        l.id, l.buyer_name, l.buyer_intent, l.status, l.created_at,
        c.make, c.model, c.year,
        p.first_name AS broker_first, p.last_name AS broker_last,
        sd.display_name AS desk_name
    FROM leads l
    JOIN cars c ON c.id = l.car_id
    LEFT JOIN users u ON u.id = l.broker_id
    LEFT JOIN profiles p ON p.user_id = l.broker_id
    LEFT JOIN salesdesks sd ON sd.id = l.salesdesk_id
    WHERE " . ($crmReady ? 'l.dealer_id = ? AND l.assigned_user_id = ?' : 'c.uploaded_by_exec_id = ?') . "
    ORDER BY l.created_at DESC
    LIMIT 8
");
// 0027: once the CRM is live an exec works the leads assigned to them (the same scope as their leads page).
$recentLeadsStmt->execute($crmReady ? [$dealerId, $execUserId] : [$execId]);
$recentLeads = $recentLeadsStmt->fetchAll();

// ── My active listings ────────────────────────────────────────
$carsStmt = $pdo->prepare("
    SELECT c.id, c.make, c.model, c.year, c.price, c.status,
           c.commission_type, c.commission_value,
           COUNT(DISTINCT l.id) AS lead_count,
           COUNT(DISTINCT bi.id) AS broker_count
    FROM cars c
    LEFT JOIN leads l ON l.car_id = c.id
    LEFT JOIN broker_inventory bi ON bi.car_id = c.id
    WHERE c.uploaded_by_exec_id = ? AND c.status <> 'sold'
    GROUP BY c.id
    ORDER BY c.created_at DESC
    LIMIT 5
");
$carsStmt->execute([$execId]);
$myCars = $carsStmt->fetchAll();

$firstName = trim((string) ($exec['first_name'] ?? '')) ?: 'there';

// 0027: My day — this exec's follow-ups, untouched and stale leads.
$myDay = $crmReady ? sdCrmMyDay($dealerId, $execUserId) : null;

$hour     = (int) date('H');
$greeting = $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening');
$where    = $exec['dealer_name'] . ($exec['job_title'] ? ' · ' . $exec['job_title'] : '');

$pageTitle  = 'Today';
$pageStyles = ['/assets/css/crm.css', '/assets/css/today.css'];
ob_start();
?>

<?= sdUiPageHeader("Good {$greeting}, *{$firstName}*", $where,
    sdUiButton('List a car', '/app/exec/car-upload', 'primary', 'fa-solid fa-plus')) ?>

<?php if ($myDay !== null) {
  $myDayLeadsPath    = '/app/exec/leads';
  $myDayShowAssignee = false;
  require __DIR__ . '/../../views/partials/crm/my-day.php';
} ?>

<div class="ui-stats">
  <?= sdUiStat((string) $stats['active_cars'], 'Active listings', $stats['total_cars'] . ' in total', '/app/exec/inventory', 'blue') ?>
  <?= sdUiStat((string) $stats['leads_this_month'], 'Leads this month', $stats['leads_all_time'] . ' all time', '/app/exec/leads', 'amber') ?>
  <?= sdUiStat((string) $stats['open_pipeline'], 'Open pipeline', 'in progress', '/app/exec/leads', 'blue') ?>
  <?= sdUiStat($convRate . '%', 'Conversion', $stats['deals_closed'] . ' closed', null, 'green') ?>
</div>

<div class="today-grid">
  <section aria-labelledby="todayLeads">
    <div class="today-head">
      <h2 class="ui-section-title" id="todayLeads"><?= $crmReady ? 'Your recent leads' : 'Recent leads on your cars' ?></h2>
      <?php if ($recentLeads): ?><a class="today-head__more" href="/app/exec/leads">All leads</a><?php endif; ?>
    </div>
    <?php if (!$recentLeads): ?>
    <?= $crmReady
        ? sdUiEmpty('No leads for you yet', 'When the dealership gives you a lead, or a buyer enquires about a car you listed, it lands here.', [['List a car', '/app/exec/car-upload', 'secondary']], 'fa-solid fa-inbox')
        : sdUiEmpty('No leads yet', 'List your first car to start getting leads.', [['List a car', '/app/exec/car-upload']], 'fa-solid fa-inbox') ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach ($recentLeads as $lead): ?>
      <?= sdUiRow([
          'title' => $lead['buyer_name'] ?? 'Buyer details removed',
          'muted' => $lead['buyer_name'] === null,
          'sub'   => "{$lead['year']} {$lead['make']} {$lead['model']}",
          'meta'  => [$lead['desk_name'] ?? 'SalesDesk (no broker)', sdLeadAge((string) $lead['created_at'])],
          'pill'  => sdUiPill($lead['status']),
          'href'  => '/app/exec/leads?id=' . (int) $lead['id'],
      ]) ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>

  <section aria-labelledby="todayCars">
    <div class="today-head">
      <h2 class="ui-section-title" id="todayCars">Your cars</h2>
      <?php if ($myCars): ?><a class="today-head__more" href="/app/exec/inventory">All cars</a><?php endif; ?>
    </div>
    <?php if (!$myCars): ?>
    <?= sdUiEmpty('No cars listed yet', 'Brokers can’t send buyers for a car until it’s listed.', [['List a car', '/app/exec/car-upload']], 'fa-solid fa-car') ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach ($myCars as $car):
        $comm = $car['commission_type'] === 'fixed' ? 'R ' . number_format((float) $car['commission_value'], 0, '.', ' ') : $car['commission_value'] . '%'; ?>
      <?= sdUiRow([
          'icon'  => 'fa-solid fa-car-side',
          'title' => "{$car['year']} {$car['make']} {$car['model']}",
          'sub'   => 'R ' . number_format((float) $car['price'], 0, '.', ' ') . ' · ' . $comm . ' commission',
          'meta'  => [(int) $car['lead_count'] . ' lead' . ((int) $car['lead_count'] === 1 ? '' : 's'), (int) $car['broker_count'] . ' broker' . ((int) $car['broker_count'] === 1 ? '' : 's') . ' sharing'],
          'pill'  => sdUiPill((string) $car['status']),
          'href'  => '/app/exec/inventory',
      ]) ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>
</div>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
