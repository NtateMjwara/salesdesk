<?php
/**
 * SalesDesk — Broker Dashboard
 * T4 owns this file. Route: /app/broker/dashboard.php
 *
 * Four headline numbers + quick links.
 * Context switcher (My Desk ↔ Org) appears if broker is in an org.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/org_membership.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/plan_grace.php';   // 3b: downgrade window banner
require_once '../../includes/broker_today.php'; // UX phase 3: What's new feed
require_once '../../includes/ui.php';
require_once '../../includes/buyer_demand.php';   // buyer demand card (1 Dec 2026)

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

// ── Load broker context ───────────────────────────────────────
// Salesdesk
$deskStmt = $pdo->prepare("
    SELECT sd.id, sd.slug, sd.display_name, sd.is_active,
           p.first_name, p.last_name, p.avatar_url
    FROM salesdesks sd
    JOIN users u ON u.id = sd.user_id
    LEFT JOIN profiles p ON p.user_id = u.id
    WHERE sd.user_id = ?
    LIMIT 1
");
$deskStmt->execute([$userId]);
$desk = $deskStmt->fetch();

if (!$desk || !$desk['is_active']) {
    redirect('/auth/register');
}

$salesdeskId = (int) $desk['id'];

// Org membership?
$orgStmt = $pdo->prepare("
    SELECT o.id, o.name, o.slug, om.role
    FROM organization_members om
    JOIN organizations o ON o.id = om.organization_id
    WHERE om.user_id = ? AND o.is_active = 1
      " . sdVerifiedMemberSql('om') . "   -- 0013: only approved agents get the org view
    ORDER BY om.joined_at ASC
    LIMIT 5
");
$orgStmt->execute([$userId]);
$orgs = $orgStmt->fetchAll();
// 0020: the org team view (org-context) is retired; networks live on
// My networks (plans 2b), so the My Desk / Org switcher stays hidden.
$orgs = [];
unset($_SESSION['org_context']);

// Active org context from session.
$orgContext = (int) ($_SESSION['org_context'] ?? 0);
$activeOrg  = null;
if ($orgContext) {
    foreach ($orgs as $o) {
        if ((int)$o['id'] === $orgContext) { $activeOrg = $o; break; }
    }
}

// Switch org context.
if (!empty($_GET['switch_context'])) {
    $switchTo = $_GET['switch_context'];
    if ($switchTo === 'personal') {
        unset($_SESSION['org_context']);
        redirect('/app/broker/dashboard');
    }
    foreach ($orgs as $o) {
        if ((string)$o['id'] === $switchTo) {
            $_SESSION['org_context'] = (int) $o['id'];
            redirect('/app/broker/dashboard');
        }
    }
}

// ── Stats queries ─────────────────────────────────────────────
$now          = date('Y-m-d H:i:s');
$monthStart   = date('Y-m-01 00:00:00');
// PLANS-1: plan / custom limit, capped by the org agent limit — the same
// rule the Marketplace enforces (this card used to ignore the org cap).
$carRules     = brokerCatalogueRules($userId);
$carLimit     = brokerDeskCarLimit($userId, $carRules['car_limit']);   // null = unlimited
$myPlan       = sdAccountPlan('broker', $userId);

// Active cars on desk.
$activeCarsStmt = $pdo->prepare("
    SELECT COUNT(*) FROM broker_inventory bi
    JOIN cars c ON c.id = bi.car_id
    WHERE bi.salesdesk_id = ? AND c.status = 'active'
");
$activeCarsStmt->execute([$salesdeskId]);
$activeCars = (int) $activeCarsStmt->fetchColumn();

// Leads this month.
$leadsMonthStmt = $pdo->prepare("
    SELECT COUNT(*) FROM leads
    WHERE salesdesk_id = ? AND created_at >= ?
    " . ($orgContext ? "AND organization_id = ?" : "") . "
");
$leadsMonthParams = $orgContext
    ? [$salesdeskId, $monthStart, $orgContext]
    : [$salesdeskId, $monthStart];
$leadsMonthStmt->execute($leadsMonthParams);
$leadsMonth = (int) $leadsMonthStmt->fetchColumn();

// All-time conversion rate (closed / total leads).
$convStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'closed') AS closed
    FROM leads
    WHERE broker_id = ?
");
$convStmt->execute([$userId]);
$conv = $convStmt->fetch();
$convRate = ($conv['total'] > 0)
    ? round(($conv['closed'] / $conv['total']) * 100, 1)
    : 0;

// Earnings pending.
$earningsStmt = $pdo->prepare("
    SELECT COALESCE(SUM(net_amount), 0)
    FROM commissions
    WHERE broker_id = ? AND status IN ('pending', 'approved', 'scheduled')
");
$earningsStmt->execute([$userId]);
$earningsPending = (float) $earningsStmt->fetchColumn();


// ── Render ────────────────────────────────────────────────────
$pageTitle   = 'Today';
$pageStyles  = ['/assets/css/plans.css', '/assets/css/today.css', '/assets/css/broker-today.css', '/assets/css/demand.css'];

// Buyer demand: the top groups (anonymous, groups of 3+), shown to every plan.
$demandTop = array_slice(sdBuyerDemand()['groups'], 0, SD_DEMAND_TEASER);
$brokerName  = trim(($desk['first_name'] ?? '') . ' ' . ($desk['last_name'] ?? '')) ?: $desk['display_name'];
$firstName   = explode(' ', $brokerName)[0];
$graceState  = sdBrokerDeskState($userId);   // 3b
$hour        = (int) date('H');
$greeting    = $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening');
$feed        = sdBrokerFeed($salesdeskId, $userId);

// The desk link: the broker's public page, the thing they share.
$deskUrl     = rtrim(SITE_URL, '/') . '/' . $desk['slug'] . '/';
$deskShown   = preg_replace('#^https?://#', '', $deskUrl);
$waText      = 'Have a look at the cars on my SalesDesk: ' . $deskUrl;

// 2b: business networks summary (details on /app/broker/networks)
$myNets    = brokerNetworks($userId);
$netsIn    = array_values(array_filter($myNets, static fn ($n) => $n['status'] === 'verified'));
$netsWait  = array_values(array_filter($myNets, static fn ($n) => $n['status'] === 'pending'));
$netsInv   = array_values(array_filter($myNets, static fn ($n) => $n['status'] === 'invited'));   // 2c
$openCount = (!$netsIn && !$netsWait) ? count(listOpenNetworks()) : 0;
$netNames  = static fn (array $rows): string => implode(', ', array_map(static fn ($n) => $n['org_name'], array_slice($rows, 0, 3)))
                                                 . (count($rows) > 3 ? ' +' . (count($rows) - 3) : '');
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

ob_start();
?>

<?= sdUiPageHeader("Good {$greeting}, *{$firstName}*", $desk['display_name'],
    $activeCars > 0 ? sdUiButton('Find cars', '/app/broker/inventory', 'primary', 'fa-solid fa-magnifying-glass') : '') ?>

<?php require __DIR__ . '/../../views/partials/grace-banner.php'; ?>

<?php if ($netsInv): ?>
<div class="alert alert-info today-alert">
  <i class="fa-solid fa-envelope-open-text alert-icon" aria-hidden="true"></i>
  <div><strong><?= $e($netNames($netsInv)) ?></strong> invited you to join <?= count($netsInv) === 1 ? 'its network' : 'their networks' ?>.
    <a href="/app/broker/networks">Review</a></div>
</div>
<?php elseif ($netsWait && !$netsIn): ?>
<div class="alert alert-warn today-alert">
  <i class="fa-solid fa-clock alert-icon" aria-hidden="true"></i>
  <div>Your application<?= count($netsWait) === 1 ? '' : 's' ?> to <strong><?= $e($netNames($netsWait)) ?></strong> <?= count($netsWait) === 1 ? 'is' : 'are' ?> waiting for review.
    <a href="/app/broker/networks">View</a></div>
</div>
<?php endif; ?>

<section class="bt-desk" aria-labelledby="btDesk">
  <div class="bt-desk__text">
    <h2 class="bt-desk__title" id="btDesk">Your desk link</h2>
    <p class="bt-desk__url"><?= $e($deskShown) ?></p>
    <p class="bt-desk__sub">
      <?php if ($activeCars > 0): ?>
      Share it anywhere: buyers see your <?= $activeCars ?> car<?= $activeCars === 1 ? '' : 's' ?> and every enquiry comes to you.
      <?php else: ?>
      Your page is empty: add cars from the Marketplace, then share this link.
      <?php endif; ?>
    </p>
  </div>
  <div class="bt-desk__actions">
    <?php if ($activeCars > 0): ?>
    <?= sdUiCopyButton($deskUrl) ?>
    <a class="ui-btn ui-btn--primary" href="https://wa.me/?text=<?= rawurlencode($waText) ?>" target="_blank" rel="noopener">
      <i class="fa-brands fa-whatsapp" aria-hidden="true"></i><span>Share on WhatsApp</span></a>
    <a class="ui-btn ui-btn--ghost" href="<?= $e($deskUrl) ?>" target="_blank" rel="noopener">
      <span>Open</span><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
    <?php else: ?>
    <?= sdUiButton('Find cars to add', '/app/broker/inventory', 'primary', 'fa-solid fa-store') ?>
    <?php endif; ?>
  </div>
</section>

<div class="ui-stats">
  <?= sdUiStat($activeCars . ($carLimit !== null ? ' / ' . $carLimit : ''), 'Cars on your desk',
      $carLimit === null ? 'No limit' . ($myPlan ? ' · ' . $myPlan['name'] . ' plan' : '')
                         : max(0, $carLimit - $activeCars) . ' slot' . (max(0, $carLimit - $activeCars) === 1 ? '' : 's') . ' free' . ($myPlan ? ' · ' . $myPlan['name'] . ' plan' : ''),
      '/app/broker/inventory?tab=desk', 'blue') ?>
  <?= sdUiStat((string) $leadsMonth, 'Leads this month', number_format((int) $conv['total']) . ' all time', '/app/broker/leads', 'amber') ?>
  <?= sdUiStat(formatZAR($earningsPending), 'Owed to you', 'Commission not yet paid', '/app/broker/earnings', 'green') ?>
  <?= sdUiStat($convRate . '%', 'Conversion', (int) $conv['closed'] . ' of ' . (int) $conv['total'] . ' leads bought') ?>
</div>

<section aria-labelledby="btNew">
  <div class="today-head">
    <h2 class="ui-section-title" id="btNew">What’s new</h2>
    <?php if ($feed): ?><a class="today-head__more" href="/app/broker/leads">All leads</a><?php endif; ?>
  </div>
  <?php if (!$feed): ?>
  <?= $activeCars > 0
      ? sdUiEmpty('Nothing new in the last 30 days', 'New leads, stage changes and commission updates show up here. Sharing your desk link is the quickest way to get leads.', [], 'fa-regular fa-bell')
      : sdUiEmpty('Add your first cars', 'Pick cars from the Marketplace. They appear on your desk link, and leads from buyers come to you.', [['Find cars', '/app/broker/inventory']], 'fa-solid fa-store') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($feed as $it): ?>
    <?= sdUiRow(['icon' => $it['icon'], 'tone' => $it['tone'] !== 'blue' ? $it['tone'] : '', 'title' => $it['title'], 'sub' => $it['sub'],
        'meta' => [sdLeadAge((string) $it['at'])], 'href' => $it['href'], 'pill' => isset($it['state']) ? sdUiPill($it['state']) : '']) ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php if ($demandTop): ?>
<section class="dm-today" aria-labelledby="btDemand">
  <div class="today-head">
    <h2 class="ui-section-title" id="btDemand">Buyers are looking for</h2>
    <a class="today-head__more" href="/app/broker/demand">Buyer demand</a>
  </div>
  <div class="ui-list">
    <?php foreach ($demandTop as $g): $dn = (int) $g['count']; ?>
    <?= sdUiRow(['icon' => $g['body_type'] !== '' ? 'fa-solid fa-car-side' : 'fa-solid fa-car', 'title' => sdDemandGroupLabel($g),
        'sub' => $dn . ' buyer' . ($dn === 1 ? '' : 's'), 'meta' => [sdDemandStockCount($g, ['salesdesk_id' => $salesdeskId]) . ' on your desk'],
        'href' => sdDemandMarketplaceUrl($g)]) ?>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if (!$netsIn && !$netsWait && !$netsInv && $openCount): ?>
<div class="ui-list bt-net">
  <?= sdUiRow(['icon' => 'fa-solid fa-people-group', 'title' => 'Join a dealership network',
      'sub' => $openCount . ' network' . ($openCount === 1 ? ' is' : 's are') . ' taking brokers. Free, and you keep sharing any car.', 'href' => '/app/broker/networks']) ?>
</div>
<?php elseif ($netsIn): ?>
<div class="ui-list bt-net">
  <?= sdUiRow(['icon' => 'fa-solid fa-building', 'title' => 'Your network' . (count($netsIn) === 1 ? '' : 's'),
      'sub' => $netNames($netsIn) . ($netsWait ? ' · ' . count($netsWait) . ' application' . (count($netsWait) === 1 ? '' : 's') . ' waiting' : ''), 'href' => '/app/broker/networks']) ?>
</div>
<?php endif; ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
