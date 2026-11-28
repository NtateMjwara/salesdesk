<?php
/**
 * SalesDesk — Broker Leads Screen. Route: /app/broker/leads
 *
 * Every lead that came in through the broker's desk, status only (CRM spec 3.6):
 * the buyer's first name, the car, the stage, key dates, intent, the stage history,
 * the network bonus and the commission. The dealership works the lead, so the
 * broker never sees the buyer's phone, email, message, the dealer's notes or the
 * dealer's activity. Those columns are not even selected here.
 * Attribution is shown as locked.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/vip_network.php';   // 4a: network bonus
require_once '../../includes/crm.php';           // 0027: stage history, status labels

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

// ── Salesdesk ─────────────────────────────────────────────────
$deskStmt = $pdo->prepare("SELECT id, display_name FROM salesdesks WHERE user_id = ? AND is_active = 1 LIMIT 1");
$deskStmt->execute([$userId]);
$desk = $deskStmt->fetch();
if (!$desk) { redirect('/auth/register.php'); }
$salesdeskId = (int) $desk['id'];

// ── Filters ───────────────────────────────────────────────────
$statusFilter = (string) ($_GET['status'] ?? '');
if ($statusFilter !== '' && !in_array($statusFilter, SD_LEAD_STATUSES, true)) {
    $statusFilter = '';
}
$selectedLead = (int) ($_GET['lead'] ?? 0);

// ── Lead counts by status ─────────────────────────────────────
$countStmt = $pdo->prepare("SELECT status, COUNT(*) AS cnt FROM leads WHERE salesdesk_id = ? GROUP BY status");
$countStmt->execute([$salesdeskId]);
$statusCounts = [];
$totalLeads   = 0;
foreach ($countStmt->fetchAll() as $row) {
    $statusCounts[$row['status']] = (int) $row['cnt'];
    $totalLeads += (int) $row['cnt'];
}

// Status-only columns. Buyer contact details, the buyer's message and dealer notes are deliberately absent.
$leadColumns = "
    l.id, l.uuid, l.buyer_name, l.buyer_intent, l.status, l.status_updated_at,
    l.attributed_at, l.created_at,
    " . (sdVipReady() ? 'l.network_bonus_type, l.network_bonus_value, cm.network_bonus,' : 'NULL AS network_bonus_type, NULL AS network_bonus_value, 0 AS network_bonus,') . "
    c.make, c.model, c.year, c.price,
    d.company_name AS dealer_name,
    cm.id AS commission_id, cm.status AS commission_status, cm.gross_amount, cm.net_amount
";
$leadFrom = "
    FROM leads l
    JOIN cars c    ON c.id = l.car_id
    JOIN dealers d ON d.id = l.dealer_id
    LEFT JOIN commissions cm ON cm.lead_id = l.id
";

// ── Load leads ────────────────────────────────────────────────
$params = [$salesdeskId];
$where  = 'WHERE l.salesdesk_id = ?';
if ($statusFilter !== '') {
    $where   .= ' AND l.status = ?';
    $params[] = $statusFilter;
}
$leadsStmt = $pdo->prepare("SELECT {$leadColumns} {$leadFrom} {$where} ORDER BY l.created_at DESC");
$leadsStmt->execute($params);
$leads = $leadsStmt->fetchAll();

// ── Selected lead (scoped to this desk, whatever the filter) ──
$leadDetail   = null;
$stageHistory = [];
if ($selectedLead > 0) {
    $detailStmt = $pdo->prepare("SELECT {$leadColumns} {$leadFrom} WHERE l.id = ? AND l.salesdesk_id = ? LIMIT 1");
    $detailStmt->execute([$selectedLead, $salesdeskId]);
    $leadDetail = $detailStmt->fetch() ?: null;
    if ($leadDetail && sdCrmReady()) {
        $stageHistory = sdCrmStageHistory((int) $leadDetail['id']);
    }
}

$stageLabels = [
    'new' => 'New', 'contacted' => 'Contacted', 'test_drive' => 'Test drive',
    'negotiation' => 'Negotiating', 'closed' => 'Closed', 'lost' => 'Lost',
];
$intentLabels = [
    'within_30d' => 'Buying within 30 days',
    'one_to_3mo' => 'Buying in 1–3 months',
];
$intentShort = static fn(?string $i): string => match ($i) {
    'within_30d' => '30d',
    'one_to_3mo' => '1–3mo',
    default      => 'Browsing',
};
$intentClass = static fn(?string $i): string => match ($i) {
    'within_30d' => 'bl-intent--hot',
    'one_to_3mo' => 'bl-intent--warm',
    default      => '',
};
$stageClass = static fn(string $s): string => 'bl-stage--' . str_replace('_', '-', $s);
$fmtDate    = static fn(?string $d, string $f = 'd M Y'): string => $d ? date($f, strtotime($d)) : '—';
$leadUrl    = static fn(int $id): string => '?' . http_build_query(array_filter(['status' => $statusFilter, 'lead' => $id]));

// ── Render ────────────────────────────────────────────────────
$pageTitle  = 'My Leads | ' . $desk['display_name'];
$pageStyles = ['/assets/css/broker-leads.css'];
ob_start();
?>

<div class="bl-layout">

  <!-- Left: list -->
  <div class="bl-list-col">
    <div class="bl-header">
      <h1 class="bl-title">My Leads</h1>
      <span class="section-count"><?= $totalLeads ?></span>
    </div>

    <p class="bl-intro">
      <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
      The dealership contacts your buyer directly. You'll see every stage here, and your commission when it closes.
    </p>

    <!-- Status filter tabs -->
    <nav class="bl-tabs" aria-label="Filter by stage">
      <a href="?" class="bl-tab <?= $statusFilter === '' ? 'is-active' : '' ?>">
        All <span class="bl-tab-count"><?= $totalLeads ?></span>
      </a>
      <?php foreach ($stageLabels as $s => $label):
        $cnt = $statusCounts[$s] ?? 0;
        if (!$cnt && $statusFilter !== $s) continue;
      ?>
      <a href="?status=<?= $s ?>" class="bl-tab <?= $statusFilter === $s ? 'is-active' : '' ?>">
        <?= $label ?> <span class="bl-tab-count"><?= $cnt ?></span>
      </a>
      <?php endforeach; ?>
    </nav>

    <!-- Leads list -->
    <?php if (empty($leads)): ?>
    <div class="empty bl-empty">
      <span class="empty-icon"><i class="fa-solid fa-inbox"></i></span>
      No leads <?= $statusFilter !== '' ? 'at the "' . htmlspecialchars($stageLabels[$statusFilter]) . '" stage' : 'yet' ?>.
    </div>
    <?php else: ?>
    <div class="bl-list">
      <?php foreach ($leads as $lead): ?>
      <a href="<?= htmlspecialchars($leadUrl((int) $lead['id'])) ?>"
         class="bl-row <?= (int) $lead['id'] === $selectedLead ? 'is-selected' : '' ?>">
        <div class="bl-row-main">
          <span class="bl-buyer"><?= htmlspecialchars(sdBuyerFirstName($lead['buyer_name'])) ?></span>
          <span class="bl-stage <?= $stageClass($lead['status']) ?>"><?= $stageLabels[$lead['status']] ?? htmlspecialchars($lead['status']) ?></span>
        </div>
        <div class="bl-row-car"><?= htmlspecialchars($lead['year'] . ' ' . $lead['make'] . ' ' . $lead['model']) ?></div>
        <div class="bl-row-meta">
          <span class="bl-intent <?= $intentClass($lead['buyer_intent']) ?>"><?= $intentShort($lead['buyer_intent']) ?></span>
          <span><?= $fmtDate($lead['created_at'], 'd M') ?></span>
          <?php if ($lead['commission_id']): ?>
          <span class="bl-row-money"><?= formatZAR((float) $lead['net_amount']) ?></span>
          <?php endif; ?>
        </div>
      </a>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  </div>

  <!-- Right: detail panel -->
  <div class="bl-detail-col">
    <?php if (!$leadDetail): ?>
    <div class="bl-detail-empty">
      <i class="fa-solid fa-hand-pointer" aria-hidden="true"></i>
      <?= $selectedLead > 0 ? 'That lead isn\'t on your desk.' : 'Select a lead to see how it\'s going' ?>
    </div>
    <?php else: $ld = $leadDetail; ?>
    <div class="bl-detail">
      <div class="bl-detail-head">
        <div>
          <h2 class="bl-detail-name"><?= htmlspecialchars(sdBuyerFirstName($ld['buyer_name'])) ?></h2>
          <p class="bl-detail-car">
            <?= htmlspecialchars($ld['year'] . ' ' . $ld['make'] . ' ' . $ld['model']) ?>
            · R <?= number_format((float) $ld['price'], 0, '.', ',') ?>
          </p>
        </div>
        <span class="bl-stage bl-stage--lg <?= $stageClass($ld['status']) ?>"><?= $stageLabels[$ld['status']] ?? htmlspecialchars($ld['status']) ?></span>
      </div>

      <!-- Progress -->
      <section class="bl-section">
        <h3 class="bl-section-title"><i class="fa-solid fa-chart-line" aria-hidden="true"></i> Progress</h3>
        <dl class="bl-grid">
          <dt>Enquiry</dt>           <dd><?= $fmtDate($ld['created_at'], 'd M Y H:i') ?></dd>
          <dt>Stage last changed</dt><dd><?= $fmtDate($ld['status_updated_at'] ?? null, 'd M Y H:i') ?></dd>
          <dt>Buyer's timing</dt>    <dd><?= htmlspecialchars($intentLabels[$ld['buyer_intent']] ?? 'Just browsing') ?></dd>
        </dl>

        <ol class="bl-history">
          <li class="bl-history-item">
            <span class="bl-history-date"><?= $fmtDate($ld['created_at'], 'd M Y') ?></span>
            Enquiry received
          </li>
          <?php foreach ($stageHistory as $h): ?>
          <li class="bl-history-item">
            <span class="bl-history-date"><?= $fmtDate($h['at'], 'd M Y') ?></span>
            <?= $h['from'] ? htmlspecialchars($stageLabels[$h['from']]) . ' → ' : 'Moved to ' ?><strong><?= htmlspecialchars($stageLabels[$h['to']]) ?></strong>
            <?php if ($h['lost_reason']): ?><span class="bl-history-note"><?= htmlspecialchars($h['lost_reason']) ?></span><?php endif; ?>
          </li>
          <?php endforeach; ?>
          <?php if (!$stageHistory && $ld['status'] !== 'new'): ?>
          <li class="bl-history-item">
            <span class="bl-history-date"><?= $fmtDate($ld['status_updated_at'] ?? null, 'd M Y') ?></span>
            Now at <strong><?= htmlspecialchars($stageLabels[$ld['status']] ?? $ld['status']) ?></strong>
          </li>
          <?php endif; ?>
        </ol>
      </section>

      <!-- Attribution (immutable) -->
      <section class="bl-section">
        <h3 class="bl-section-title">
          <i class="fa-solid fa-lock" aria-hidden="true"></i> Attribution <span class="bl-locked">Locked</span>
        </h3>
        <dl class="bl-grid">
          <dt>Your desk</dt>  <dd><?= htmlspecialchars($desk['display_name']) ?></dd>
          <dt>Dealer</dt>     <dd><?= htmlspecialchars($ld['dealer_name']) ?></dd>
          <dt>Attributed</dt> <dd><?= $fmtDate($ld['attributed_at'], 'd M Y H:i') ?></dd>
          <dt>Lead ref</dt>   <dd class="bl-mono"><?= htmlspecialchars(strtoupper(substr((string) $ld['uuid'], 0, 8))) ?></dd>
        </dl>
      </section>

      <!-- Commission / network bonus -->
      <?php if ($ld['commission_id']): ?>
      <section class="bl-section">
        <h3 class="bl-section-title"><i class="fa-solid fa-sack-dollar" aria-hidden="true"></i> Commission</h3>
        <dl class="bl-grid">
          <dt>Gross</dt>
          <dd><?= formatZAR((float) $ld['gross_amount']) ?>
            <?php if ((float) $ld['network_bonus'] > 0): ?><span class="net-bonus-note">incl. <?= formatZAR((float) $ld['network_bonus']) ?> network bonus</span><?php endif; ?>
          </dd>
          <dt>Net to you</dt> <dd class="bl-money"><?= formatZAR((float) $ld['net_amount']) ?></dd>
          <dt>Status</dt>
          <dd><span class="badge badge-<?= $ld['commission_status'] === 'paid' ? 'verified' : 'pending' ?>">
            <?= htmlspecialchars(ucfirst(str_replace('_', ' ', (string) $ld['commission_status']))) ?>
          </span></dd>
        </dl>
      </section>
      <?php elseif ($ld['network_bonus_type'] && !in_array($ld['status'], ['closed', 'lost'], true)): /* 4a */ ?>
      <section class="bl-section">
        <h3 class="bl-section-title"><i class="fa-solid fa-gift" aria-hidden="true"></i> Network bonus</h3>
        <p class="net-bonus-locked"><?= htmlspecialchars(sdBonusText($ld['network_bonus_type'], $ld['network_bonus_value'])) ?>
          on top of the commission if this sale closes — locked in when the lead came in.</p>
      </section>
      <?php endif; ?>

      <p class="bl-footnote">
        <i class="fa-solid fa-shield-halved" aria-hidden="true"></i>
        The buyer's contact details stay with the dealership, under POPIA.
      </p>
    </div>
    <?php endif; ?>
  </div>

</div>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
