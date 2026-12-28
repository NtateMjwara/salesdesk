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
 * 0057 audit (E1, E2): the broker sees who works the lead (first name) and how fast the dealership usually makes first
 * contact, and can ask the dealership about it from a fixed list of questions (includes/lead_queries.php).
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/entitlements.php';   // 0041: sdBiPushReady() (pushed-car leads)
require_once '../../includes/csrf.php';
require_once '../../includes/vip_network.php';   // 4a: network bonus
require_once '../../includes/crm.php';           // 0027: stage history, status labels
require_once '../../includes/ui.php';            // UX phase 3: shared components
require_once '../../includes/pricing_model.php';  // 0054: verified leads show once the new pricing is live
require_once '../../includes/lead_confirm.php';
require_once '../../includes/lead_queries.php';   // 0057 audit: ask the dealership; who works the lead
require_once '../../includes/client_locks.php';   // 0067: your clients stay yours
require_once '../../includes/broker_memory.php';  // 0081: how each lead came to you

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

// ── Salesdesk ─────────────────────────────────────────────────
$deskStmt = $pdo->prepare("SELECT id, display_name FROM salesdesks WHERE user_id = ? AND is_active = 1 LIMIT 1");
$deskStmt->execute([$userId]);
$desk = $deskStmt->fetch();
if (!$desk) { redirect('/auth/register'); }
$salesdeskId = (int) $desk['id'];

// ── Ask the dealership about a lead (E1) ──────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $leadId = (int) ($_POST['lead_id'] ?? 0);
    if (($_POST['action'] ?? '') === 'ask') {
        [$ok, $msg] = sdLeadQueryAsk($leadId, $userId, (string) ($_POST['question'] ?? ''));
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    }
    redirect('/app/broker/leads' . ($leadId > 0 ? '?id=' . $leadId : ''));
}
$csrf = generateCSRFToken();

// ── Filters ───────────────────────────────────────────────────
$statusFilter = (string) ($_GET['status'] ?? '');
if ($statusFilter !== '' && !in_array($statusFilter, SD_LEAD_STATUSES, true)) {
    $statusFilter = '';
}
$selectedLead = (int) ($_GET['id'] ?? $_GET['lead'] ?? 0);   // UX phase 3: ?id= like the dealer screens (?lead= still works)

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
// 0054: whether the buyer confirmed their email, and whether the lead is linked to the broker (tiers, once live).
$showVerified = sdLeadConfirmReady() && sdNewPricingLive();
$leadColumns = "
    l.id, l.uuid, l.buyer_name, l.buyer_intent, l.status, l.status_updated_at,
    " . ($showVerified ? 'l.buyer_confirmed_at, l.broker_own,' : 'NULL AS buyer_confirmed_at, NULL AS broker_own,') . "
    l.attributed_at, l.created_at, l.dealer_id, " . (sdClientLocksReady() ? 'l.client_lock_id,' : 'NULL AS client_lock_id,') . "
    " . (sdCrmReady() ? 'l.assigned_user_id,' : 'NULL AS assigned_user_id,') . (sdBiPushReady() ? 'l.push_id,' : 'NULL AS push_id,') . "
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
    $clientLock = $leadDetail ? sdClientLockForLead((int) $leadDetail['id'], $userId) : null;   // 0067
    $leadCredit = $leadDetail ? sdMemLeadCreditGet((int) $leadDetail['id']) : null;   // 0081
    if ($leadDetail) {   // E1, E2
        $leadQueries  = sdLeadQueriesFor((int) $leadDetail['id']);
        $workerFirst  = sdLeadWorkerFirstName($leadDetail['assigned_user_id'] !== null ? (int) $leadDetail['assigned_user_id'] : null);
        $responseMins = sdDealerFirstResponseMinutes((int) $leadDetail['dealer_id']);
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
$commLabels = [
    'pending' => 'Waiting for approval', 'approved' => 'Approved', 'scheduled' => 'Payout scheduled',
    'processing' => 'Being paid', 'paid' => 'Paid to you', 'failed' => 'Payout didn’t go through',
];
$fmtDate = static fn(?string $d, string $f = 'j M Y'): string => $d ? date($f, strtotime($d)) : '—';
$listUrl = static fn(array $over = []): string => '/app/broker/leads' . (($q = http_build_query(array_filter(
    array_merge(['status' => $statusFilter, 'id' => null], $over), static fn($v) => $v !== null && $v !== ''))) !== '' ? '?' . $q : '');
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

// ── Render ────────────────────────────────────────────────────
$pageTitle  = 'Leads';
$pageStyles = ['/assets/css/crm.css', '/assets/css/broker-leads.css'];

$segItems = ['' => ['label' => 'All', 'href' => $listUrl(['status' => null]), 'count' => $totalLeads]];
foreach ($stageLabels as $s => $label) {
    $cnt = $statusCounts[$s] ?? 0;
    if ($cnt || $statusFilter === $s) {
        $segItems[$s] = ['label' => $label, 'href' => $listUrl(['status' => $s]), 'count' => $cnt];
    }
}

ob_start();
?>
<div class="lead-screen<?= $leadDetail ? ' has-detail' : '' ?>">

  <section class="lead-screen__list" aria-label="Leads">
    <?= sdUiPageHeader('Your *leads*', $totalLeads
        ? $totalLeads . ' lead' . ($totalLeads === 1 ? '' : 's') . ' from your desk. The dealership works each one; you see how it’s going.'
        : 'Buyers who enquire through your desk link land here.') ?>
    <?php if ($totalLeads): ?><?= sdUiSegmented($segItems, $statusFilter, 'Lead stages') ?><?php endif; ?>

    <?php if (empty($leads)): ?>
    <?= $statusFilter !== ''
        ? sdUiEmpty('No leads at this stage', 'Pick another stage, or see them all.', [['All leads', $listUrl(['status' => null]), 'secondary']], 'fa-solid fa-filter', 'no-results')
        : sdUiEmpty('No leads yet', 'Share your desk link or a car’s link: when a buyer enquires about a car on your desk, the lead shows up here and the dealership works it from there.',
            [['Share your desk link', '/app/broker/dashboard'], ['Find cars', '/app/broker/inventory', 'secondary']], 'fa-solid fa-inbox') ?>
    <?php else: ?>
    <div class="ui-list">
      <?php foreach ($leads as $lead):
        $meta = [$fmtDate($lead['created_at'], 'j M')];
        if ($lead['buyer_intent'] === 'within_30d') { $meta[] = 'Buying within 30 days'; }
        if ($lead['buyer_confirmed_at'] !== null && $lead['broker_own'] === null) { $meta[] = 'Buyer confirmed'; }   // 0054
        echo sdUiRow([
            'title'  => sdBuyerFirstName($lead['buyer_name']),
            'sub'    => trim("{$lead['year']} {$lead['make']} {$lead['model']}") . ' · ' . $lead['dealer_name'],
            'meta'   => $meta,
            'pill'   => sdUiPill($lead['status']),
            'value'  => $lead['commission_id'] ? formatZAR((float) $lead['net_amount']) : null,
            'href'   => $listUrl(['id' => (int) $lead['id']]),
            'active' => (int) $lead['id'] === $selectedLead,
        ]);
      endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($selectedLead > 0 && !$leadDetail): ?>
    <p class="ui-field__help bl-missing">That lead isn’t on your desk.</p>
    <?php endif; ?>
  </section>

  <?php if ($leadDetail): $ld = $leadDetail; ?>
  <section class="lead-screen__detail" aria-label="Lead details">
    <article class="lead-detail">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= $e($listUrl()) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> Your leads</a>
        <div class="lead-detail__title-row">
          <h2 class="lead-detail__name"><?= $e(sdBuyerFirstName($ld['buyer_name'])) ?></h2>
          <a class="ui-iconbtn lead-detail__close" href="<?= $e($listUrl()) ?>" aria-label="Close lead"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
        <p class="lead-detail__car"><?= $e("{$ld['year']} {$ld['make']} {$ld['model']}") ?> · R <?= number_format((float) $ld['price'], 0, '.', ' ') ?></p>
        <div class="lead-detail__pills">
          <?= sdUiPill($ld['status']) ?>
          <?php if ($ld['buyer_intent'] === 'within_30d'): ?><?= sdUiPill('hot', 'Buying within 30 days', 'green') ?><?php endif; ?>
          <?php if (!empty($ld['push_id'])): /* 0041 */ ?><?= sdUiPill('pushed', 'Paid listing · no commission', 'purple') ?><?php endif; ?>
          <?php if ($ld['broker_own'] !== null): /* 0054 */ ?><?= sdUiPill('own', 'Linked to you · doesn’t count for your tier', 'grey') ?>
          <?php elseif ($ld['buyer_confirmed_at'] !== null): ?><?= sdUiPill('confirmed', 'Buyer confirmed', 'blue') ?><?php endif; ?>
          <?php if (!empty($ld['client_lock_id'])): /* 0067 */ ?><?= sdUiPill('client', 'Your client came back', 'teal') ?>
          <?php elseif (!empty($clientLock)): ?><?= sdUiPill('client', 'Your client', 'teal') ?>
          <?php elseif (in_array($leadCredit['basis'] ?? '', ['memory', 'ip', 'asked'], true)): /* 0081 */ ?><?= sdUiPill('client', 'You brought this buyer', 'teal') ?><?php endif; ?>
        </div>
      </header>

      <div class="lead-detail__body">
        <?php if ($ld['commission_id']): ?>
        <section class="bl-money">
          <span class="bl-money__label"><?= $e($commLabels[$ld['commission_status']] ?? ucfirst((string) $ld['commission_status'])) ?></span>
          <span class="bl-money__amount"><?= formatZAR((float) $ld['net_amount']) ?></span>
          <span class="bl-money__note">Your commission after the SalesDesk fee<?= (float) $ld['network_bonus'] > 0 ? ', including a ' . formatZAR((float) $ld['network_bonus']) . ' network bonus' : '' ?>.
            <a href="/app/broker/earnings">Earnings</a></span>
        </section>
        <?php elseif ($ld['network_bonus_type'] && !in_array($ld['status'], ['closed', 'lost'], true)): /* 4a */ ?>
        <section class="bl-bonus">
          <i class="fa-solid fa-gift" aria-hidden="true"></i>
          <span><?= $e(sdBonusText($ld['network_bonus_type'], $ld['network_bonus_value'])) ?> network bonus on top of the commission if this sale closes. It was locked in when the lead came in.</span>
        </section>
        <?php endif; ?>

        <section class="bl-section" aria-labelledby="blProgress">
          <h3 class="bl-section__title" id="blProgress">How it’s going</h3>
          <ol class="bl-timeline">
            <li><span class="bl-timeline__when"><?= $fmtDate($ld['created_at'], 'j M Y, H:i') ?></span><span>Enquiry received<?= $ld['buyer_intent'] ? ' · ' . $e($intentLabels[$ld['buyer_intent']] ?? 'just browsing') : '' ?></span></li>
            <?php foreach ($stageHistory as $h): ?>
            <li><span class="bl-timeline__when"><?= $fmtDate($h['at'], 'j M Y, H:i') ?></span>
              <span><?= $h['from'] ? $e($stageLabels[$h['from']]) . ' → ' : 'Moved to ' ?><strong><?= $e($stageLabels[$h['to']]) ?></strong>
                <?php if ($h['lost_reason']): ?><span class="bl-timeline__note"><?= $e($h['lost_reason']) ?></span><?php endif; ?></span></li>
            <?php endforeach; ?>
            <?php if (!$stageHistory && $ld['status'] !== 'new'): ?>
            <li><span class="bl-timeline__when"><?= $fmtDate($ld['status_updated_at'] ?? null, 'j M Y, H:i') ?></span><span>Now at <strong><?= $e($stageLabels[$ld['status']] ?? $ld['status']) ?></strong></span></li>
            <?php endif; ?>
          </ol>
          <p class="ui-field__help"><?= !empty($workerFirst) && !in_array($ld['status'], ['closed', 'lost'], true)
              ? $e($workerFirst) . ' at ' . $e($ld['dealer_name']) . ' is working this lead.'
              : 'The dealership contacts the buyer and moves the stage.' ?>
            <?= !empty($responseMins) ? 'They usually make first contact within ' . $e(sdHumanMinutes($responseMins)) . '.' : '' ?>
            Buyer contact details stay with them.</p>
        </section>

        <?php if (sdLeadQueriesReady() && (!empty($leadQueries) || in_array($ld['status'], SD_LEAD_OPEN_STATUSES, true))): /* E1 */ ?>
        <section class="bl-section" aria-labelledby="blAsk">
          <h3 class="bl-section__title" id="blAsk">Ask the dealership</h3>
          <?php if (!empty($leadQueries)): ?>
          <ul class="bl-qa">
            <?php foreach ($leadQueries as $q): ?>
            <li class="bl-qa__item">
              <span class="bl-qa__q">You asked: “<?= $e(SD_LEAD_QUESTIONS_TEXT[$q['question']] ?? $q['question']) ?>” <span class="bl-timeline__when"><?= $fmtDate($q['asked_at'], 'j M, H:i') ?></span></span>
              <?php if ($q['answered_at']): ?>
              <span class="bl-qa__a"><strong>“<?= $e(SD_LEAD_ANSWERS_TEXT[$q['answer']] ?? $q['answer']) ?>”</strong> <span class="bl-timeline__when"><?= $fmtDate($q['answered_at'], 'j M, H:i') ?></span></span>
              <?php else: ?>
              <span class="bl-qa__a bl-qa__a--wait">Waiting for the dealership to answer.</span>
              <?php endif; ?>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
          <?php if (in_array($ld['status'], SD_LEAD_OPEN_STATUSES, true) && !sdLeadQueryOpen((int) $ld['id'])): ?>
          <form method="POST" action="<?= $e($listUrl(['id' => (int) $ld['id']])) ?>" class="bl-ask">
            <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
            <input type="hidden" name="action" value="ask">
            <input type="hidden" name="lead_id" value="<?= (int) $ld['id'] ?>">
            <label class="ui-field__label" for="blQuestion">Question</label>
            <select class="ui-input" id="blQuestion" name="question">
              <?php foreach (SD_LEAD_QUESTIONS_TEXT as $qk => $qt): ?>
              <option value="<?= $e($qk) ?>"><?= $e($qt) ?></option>
              <?php endforeach; ?>
            </select>
            <?= sdUiButton('Ask', null, 'secondary', 'fa-regular fa-comment', ['type' => 'submit']) ?>
          </form>
          <p class="ui-field__help">The dealership answers from a short list, once a day at most. It’s the quickest way to know where a lead stands without the buyer’s details changing hands.</p>
          <?php endif; ?>
        </section>
        <?php endif; ?>

        <section class="bl-section" aria-labelledby="blAttr">
          <h3 class="bl-section__title" id="blAttr">This lead is yours <i class="fa-solid fa-lock" aria-hidden="true"></i></h3>
          <dl class="bl-facts">
            <div><dt>Your desk</dt><dd><?= $e($desk['display_name']) ?></dd></div>
            <div><dt>Dealership</dt><dd><?= $e($ld['dealer_name']) ?></dd></div>
            <div><dt>Credited to you</dt><dd><?= $fmtDate($ld['attributed_at'], 'j M Y, H:i') ?></dd></div>
            <div><dt>Lead reference</dt><dd class="bl-mono"><?= $e(strtoupper(substr((string) $ld['uuid'], 0, 8))) ?></dd></div>
            <?php if (!empty($clientLock)): /* 0067 */ ?><div><dt>Your client until</dt><dd><?= $fmtDate($clientLock['expires_at']) ?></dd></div><?php endif; ?>
          </dl>
          <?php if (($howText = sdMemLeadText($leadCredit ?? null)) !== ''): /* 0081 */ ?>
          <p class="ui-field__help"><?= $e($howText) ?></p>
          <?php endif; ?>
          <?php if (!empty($ld['client_lock_id'])): ?>
          <p class="ui-field__help">This buyer is your client: they enquired through another desk or straight on SalesDesk, so the lead came to you. Each new enquiry keeps them your client for 6 more months.</p>
          <?php elseif (!empty($clientLock)): ?>
          <p class="ui-field__help">This buyer is your client: while they are, their enquiries through any other desk, or straight on SalesDesk, come to you. Each new enquiry keeps them your client for 6 more months.</p>
          <?php endif; ?>
          <p class="ui-field__help"><?= !empty($ld['push_id']) ? 'This car is a paid listing on your desk: the dealership pays you the listing fee, so there’s no commission on it.' : 'Locked: if this buyer buys the car, the commission is yours.' ?></p>
        </section>
      </div>
    </article>
  </section>
  <?php endif; ?>

</div>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
