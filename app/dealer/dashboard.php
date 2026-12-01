<?php
/**
 * SalesDesk — Dealer "Today" (dashboard). UX phase 2 (docs/ux/brief.md §7).
 * Leads with My day (follow-ups, untouched and gone-quiet leads across the dealership), then
 * tappable stat cards, recent leads and cars as shared list rows, and empty states with a next step.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/crm.php';   // 0027: My day
require_once '../../includes/ui.php';    // UX phase 2: shared components
require_once '../../includes/buyer_demand.php';   // buyer demand card (1 Dec 2026)

applyCachePolicy('auth');
$ws = requireDealerWorkspace();   // 0015: principal, or admin in a dealer workspace

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

// ── Dealer record ─────────────────────────────────────────────
$dealerStmt = $pdo->prepare("
    SELECT d.id AS dealer_id, d.company_name, d.verification_status,
           d.is_active, d.cipc_doc_url,
           a.city, a.province
    FROM dealers d
    LEFT JOIN addresses a ON a.id = d.address_id
    WHERE d.id = ?
    LIMIT 1
");
$dealerStmt->execute([$ws['dealer_id']]);
$dealer = $dealerStmt->fetch();

if (!$dealer) {
    redirect('/auth/register.php');
}

$dealerId = (int) $dealer['dealer_id'];

// ── KPI stats ─────────────────────────────────────────────────
// SPEED (30 Nov 2026): one small query per table. The old single query joined cars × leads × execs, so it
// grew with (cars × leads × execs) rows: slow for any dealer with imported stock.
$statsStmt = $pdo->prepare("
    SELECT
        (SELECT COUNT(*) FROM cars WHERE dealer_id = :d1 AND status = 'active')                        AS active_listings,
        (SELECT COUNT(*) FROM cars WHERE dealer_id = :d2 AND status = 'paused')                        AS paused_listings,
        (SELECT COUNT(*) FROM leads WHERE dealer_id = :d3 AND created_at >= DATE_FORMAT(NOW(),'%Y-%m-01')) AS leads_this_month,
        (SELECT COUNT(*) FROM leads WHERE dealer_id = :d4)                                            AS leads_all_time,
        (SELECT COUNT(*) FROM leads WHERE dealer_id = :d5 AND status = 'closed')                      AS deals_closed,
        (SELECT COALESCE(SUM(c2.price), 0) FROM leads l JOIN commissions cm ON cm.lead_id = l.id AND cm.status = 'paid'
           JOIN cars c2 ON c2.id = l.car_id WHERE l.dealer_id = :d6)                                  AS attributed_revenue,
        (SELECT COUNT(*) FROM sales_executives WHERE dealer_id = :d7)                                 AS exec_count,
        (SELECT COUNT(*) FROM sales_executives WHERE dealer_id = :d8 AND verification_status = 'pending') AS pending_execs
");
$statsStmt->execute([':d1' => $dealerId, ':d2' => $dealerId, ':d3' => $dealerId, ':d4' => $dealerId,
                     ':d5' => $dealerId, ':d6' => $dealerId, ':d7' => $dealerId, ':d8' => $dealerId]);
$stats = $statsStmt->fetch();

$convRate = ($stats['leads_all_time'] > 0)
    ? round($stats['deals_closed'] / $stats['leads_all_time'] * 100, 1)
    : 0;

// ── Recent leads (last 10) ────────────────────────────────────
$recentLeadsStmt = $pdo->prepare("
    SELECT
        l.id, l.uuid, l.buyer_name, l.buyer_phone, l.buyer_intent,
        l.status, l.created_at, l.status_updated_at,
        c.make, c.model, c.year,
        u.email AS broker_email,
        p.first_name AS broker_first, p.last_name AS broker_last,
        sd.display_name AS desk_name
    FROM leads l
    JOIN cars c ON c.id = l.car_id
    LEFT JOIN users u ON u.id = l.broker_id   -- 0027: platform leads have no broker
    LEFT JOIN profiles p ON p.user_id = l.broker_id
    LEFT JOIN salesdesks sd ON sd.id = l.salesdesk_id
    WHERE l.dealer_id = ?
    ORDER BY l.created_at DESC
    LIMIT 10
");
$recentLeadsStmt->execute([$dealerId]);
$recentLeads = $recentLeadsStmt->fetchAll();

// ── Recent listings ───────────────────────────────────────────
// SPEED: the newest 6 cars first, then their counts (not every car's leads and desks, grouped).
$recentCarsStmt = $pdo->prepare("
    SELECT c.id, c.make, c.model, c.year, c.price, c.status,
           c.commission_type, c.commission_value, c.image_urls,
           c.created_at,
           (SELECT COUNT(*) FROM leads l WHERE l.car_id = c.id)            AS lead_count,
           (SELECT COUNT(*) FROM broker_inventory bi WHERE bi.car_id = c.id) AS broker_count,
           se.id AS exec_id,
           CONCAT(p.first_name, ' ', p.last_name) AS exec_name
    FROM (
        SELECT id FROM cars
        WHERE dealer_id = ? AND status <> 'sold'   -- sold cars are off SalesDesk (30 Nov 2026)
        ORDER BY created_at DESC
        LIMIT 6
    ) newest
    JOIN cars c ON c.id = newest.id
    LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id
    LEFT JOIN profiles p ON p.user_id = se.user_id
    ORDER BY c.created_at DESC
");
$recentCarsStmt->execute([$dealerId]);
$recentCars = $recentCarsStmt->fetchAll();

// Profile display name
$profileStmt = $pdo->prepare("SELECT first_name, last_name FROM profiles WHERE user_id = ?");
$profileStmt->execute([$userId]);
$profile   = $profileStmt->fetch();
$firstName = trim((string) ($profile['first_name'] ?? '')) ?: 'there';

// 0027: My day — follow-ups, untouched and stale leads across the dealership.
$myDay = sdCrmReady() ? sdCrmMyDay($dealerId, null) : null;

// Banners: business over its dealership limit (3b), broker network applications (2c).
require_once __DIR__ . '/../../includes/plan_grace.php';
require_once __DIR__ . '/../../includes/business.php';
require_once __DIR__ . '/../../includes/org_membership.php';
$gOrgId   = sdBusinessReady() ? sdDealerOrgId((int) $ws['dealer_id']) : null;
$gPaused  = sdDealerListingsPaused((int) $ws['dealer_id']);
$gWindow  = $gOrgId && sdGraceReady() ? sdGraceOpen('organization', $gOrgId, 'max_dealerships') : null;
$gIsOwner = false;
$gPausedN = 0;
if ($gOrgId) {
    $ow = $pdo->prepare('SELECT COALESCE(owner_user_id, 0) FROM organizations WHERE id = ?');
    $ow->execute([(int) $gOrgId]);
    $gIsOwner = (int) $ow->fetchColumn() === $userId;
    if ($gIsOwner && !$gPaused) {
        $gp = $pdo->prepare('SELECT COUNT(*) FROM dealers WHERE organization_id = ? AND listings_paused_at IS NOT NULL');
        $gp->execute([(int) $gOrgId]);
        $gPausedN = (int) $gp->fetchColumn();
    }
}
$netOrgId   = sdNetworksReady() ? sdDealerOrgId((int) $ws['dealer_id']) : null;
$netSummary = $netOrgId ? sdNetworkSummary($netOrgId) : null;

$hour     = (int) date('H');
$greeting = $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening');
$where    = $dealer['company_name'] . ($dealer['city'] ? ' · ' . $dealer['city'] : '');
$revenue  = (float) $stats['attributed_revenue'];
$revLabel = $revenue >= 1000000 ? 'R ' . number_format($revenue / 1000000, 1) . 'M' : 'R ' . number_format($revenue, 0, '.', ' ');

$pageTitle  = 'Today';
$pageStyles = ['/assets/css/crm.css', '/assets/css/today.css', '/assets/css/demand.css'];

// Buyer demand: the top groups (anonymous, groups of 3+), shown to every plan.
$demandTop = array_slice(sdBuyerDemand()['groups'], 0, SD_DEMAND_TEASER);

ob_start();
?>

<?= sdUiPageHeader("Good {$greeting}, *{$firstName}*", $where,
    sdUiButton('List a car', '/app/dealer/car-upload', 'primary', 'fa-solid fa-plus')) ?>

<?php if ($dealer['verification_status'] === 'unverified'): ?>
<div class="alert alert-warn today-alert">
  <i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i>
  <div><strong>Your dealership isn’t verified yet.</strong> Upload your CIPC certificate to get the verified badge and rank higher with brokers.
    <a href="/app/dealer/settings">Upload it now</a></div>
</div>
<?php elseif ($dealer['verification_status'] === 'pending'): ?>
<div class="alert alert-info today-alert">
  <i class="fa-solid fa-clock alert-icon" aria-hidden="true"></i>
  <div>Your CIPC document is being reviewed. We’ll let you know when your dealership is verified.</div>
</div>
<?php endif; ?>

<?php if ($gPaused): ?>
<div class="alert alert-warn today-alert">
  <i class="fa-solid fa-pause alert-icon" aria-hidden="true"></i>
  <div><strong>New listings are paused for this dealership.</strong> Its business has more dealerships than its plan allows.
    Existing cars stay live; new uploads and imports wait until the business renews its plan or this dealership is moved out.</div>
</div>
<?php elseif ($gWindow && $gIsOwner): ?>
<div class="alert alert-warn today-alert">
  <i class="fa-solid fa-hourglass-half alert-icon" aria-hidden="true"></i>
  <div><strong>Your business is over its dealership limit</strong>: <?= (int) $gWindow['used_at_start'] ?> dealerships, the plan allows
    <?= (int) $gWindow['limit_value'] ?>. Renew the plan by <strong><?= htmlspecialchars(date('j M Y', strtotime((string) $gWindow['ends_at']))) ?></strong>,
    or the extra dealerships can’t add new cars after that (their existing cars stay live). Contact SalesDesk to renew.</div>
</div>
<?php elseif ($gPausedN > 0): ?>
<div class="alert alert-warn today-alert">
  <i class="fa-solid fa-pause alert-icon" aria-hidden="true"></i>
  <div><strong><?= $gPausedN ?> of your dealerships can’t add new cars</strong>: your business has more dealerships than its plan allows.
    Their existing cars stay live. Renew the plan, or ask SalesDesk to move a dealership out, to lift this.</div>
</div>
<?php endif; ?>

<?php if ($netSummary && $netSummary['pending'] > 0 && sdCanManageNetwork($ws, $netOrgId)): ?>
<div class="alert alert-info today-alert">
  <i class="fa-solid fa-people-group alert-icon" aria-hidden="true"></i>
  <div><strong><?= $netSummary['pending'] ?> broker<?= $netSummary['pending'] === 1 ? '' : 's' ?></strong> want<?= $netSummary['pending'] === 1 ? 's' : '' ?> to join your network.
    <a href="/app/dealer/network">Review</a></div>
</div>
<?php endif; ?>

<?php if ($stats['pending_execs'] > 0): ?>
<div class="alert alert-info today-alert">
  <i class="fa-solid fa-user-clock alert-icon" aria-hidden="true"></i>
  <div><strong><?= (int) $stats['pending_execs'] ?> sales exec<?= $stats['pending_execs'] > 1 ? 's are' : ' is' ?> waiting for you to approve them.</strong>
    <a href="/app/dealer/team">Review on Team</a></div>
</div>
<?php endif; ?>

<?php if ($myDay !== null) {
  $myDayLeadsPath    = '/app/dealer/leads';
  $myDayShowAssignee = true;
  require __DIR__ . '/../../views/partials/crm/my-day.php';
} ?>

<div class="ui-stats">
  <?= sdUiStat((string) $stats['active_listings'], 'Active listings',
      $stats['paused_listings'] > 0 ? $stats['paused_listings'] . ' paused' : '', '/app/dealer/inventory', 'blue') ?>
  <?= sdUiStat((string) $stats['leads_this_month'], 'Leads this month', $stats['leads_all_time'] . ' all time', '/app/dealer/leads', 'amber') ?>
  <?= sdUiStat($convRate . '%', 'Conversion', $stats['deals_closed'] . ' of ' . $stats['leads_all_time'] . ' closed', null, 'green') ?>
  <?= sdUiStat($revLabel, 'Revenue attributed', 'from broker-sourced sales') ?>
</div>

<div class="today-grid">
  <section aria-labelledby="todayLeads">
    <div class="today-head">
      <h2 class="ui-section-title" id="todayLeads">Recent leads</h2>
      <?php if ($recentLeads): ?><a class="today-head__more" href="/app/dealer/leads">All leads</a><?php endif; ?>
    </div>
    <?php if (!$recentLeads): ?>
    <?= $stats['active_listings'] > 0
        ? sdUiEmpty('No leads yet', 'Leads land here as soon as a buyer enquires. Cars with photos and a commission get more brokers sharing them.', [['See your cars', '/app/dealer/inventory', 'secondary']], 'fa-solid fa-inbox')
        : sdUiEmpty('List a car to start getting leads', 'Brokers can’t send you buyers until you list a car.', [['List a car', '/app/dealer/car-upload'], ['Import cars', '/app/dealer/import']], 'fa-solid fa-car') ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach (array_slice($recentLeads, 0, 6) as $lead): ?>
      <?= sdUiRow([
          'title' => $lead['buyer_name'] ?? 'Buyer details removed',
          'muted' => $lead['buyer_name'] === null,
          'sub'   => "{$lead['year']} {$lead['make']} {$lead['model']}",
          'meta'  => [$lead['desk_name'] ?? $lead['broker_email'] ?? 'SalesDesk (no broker)', sdLeadAge((string) $lead['created_at'])],
          'pill'  => sdUiPill($lead['status']),
          'href'  => '/app/dealer/leads?id=' . (int) $lead['id'],
      ]) ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>

  <section aria-labelledby="todayCars">
    <div class="today-head">
      <h2 class="ui-section-title" id="todayCars">Your cars</h2>
      <?php if ($recentCars): ?><a class="today-head__more" href="/app/dealer/inventory">All cars</a><?php endif; ?>
    </div>
    <?php if (!$recentCars): ?>
    <?= sdUiEmpty('No cars listed yet', 'Brokers can’t send you buyers until you list a car.', [['List a car', '/app/dealer/car-upload'], ['Import', '/app/dealer/import']], 'fa-solid fa-car') ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach (array_slice($recentCars, 0, 5) as $car):
        $comm = $car['commission_type'] === 'fixed' ? 'R ' . number_format((float) $car['commission_value'], 0, '.', ' ') : $car['commission_value'] . '%'; ?>
      <?= sdUiRow([
          'icon'  => 'fa-solid fa-car-side',
          'title' => "{$car['year']} {$car['make']} {$car['model']}",
          'sub'   => 'R ' . number_format((float) $car['price'], 0, '.', ' ') . ' · ' . $comm . ' commission',
          'meta'  => [(int) $car['lead_count'] . ' lead' . ((int) $car['lead_count'] === 1 ? '' : 's'), (int) $car['broker_count'] . ' broker' . ((int) $car['broker_count'] === 1 ? '' : 's') . ' sharing'] + ($car['exec_name'] ? [2 => 'Listed by ' . $car['exec_name']] : []),
          'pill'  => sdUiPill((string) $car['status']),
          'href'  => '/app/dealer/inventory',
      ]) ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($stats['exec_count'] > 0): ?>
    <div class="ui-list today-team">
      <?= sdUiRow([
          'icon'  => 'fa-solid fa-users',
          'title' => 'Sales team',
          'sub'   => (int) $stats['exec_count'] . ' exec' . ($stats['exec_count'] > 1 ? 's' : '') . ' linked' . ($stats['pending_execs'] > 0 ? ' · ' . (int) $stats['pending_execs'] . ' waiting for approval' : ''),
          'href'  => '/app/dealer/team',
      ]) ?>
    </div>
    <?php endif; ?>
  </section>
</div>

<?php if ($demandTop): ?>
<section class="dm-today" aria-labelledby="todayDemand">
  <div class="today-head">
    <h2 class="ui-section-title" id="todayDemand">Buyers are looking for</h2>
    <a class="today-head__more" href="/app/dealer/demand">Buyer demand</a>
  </div>
  <div class="ui-list">
    <?php foreach ($demandTop as $g): $dn = (int) $g['count']; ?>
    <?= sdUiRow(['icon' => $g['body_type'] !== '' ? 'fa-solid fa-car-side' : 'fa-solid fa-car', 'title' => sdDemandGroupLabel($g),
        'sub' => $dn . ' buyer' . ($dn === 1 ? '' : 's'), 'meta' => [sdDemandDealerStockText(sdDemandStockCount($g, ['dealer_id' => $dealerId]))], 'href' => '/app/dealer/demand']) ?>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
