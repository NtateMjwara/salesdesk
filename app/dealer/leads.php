<?php
/**
 * SalesDesk — Dealer Leads Pipeline.
 * T3 owns this file.
 *
 * Task d4:
 *   - List: buyer name, car, broker desk, intent badge, timestamp, status
 *   - Lead detail panel: full buyer info, attribution block (locked/immutable), notes
 *   - Pipeline: new->contacted->test_drive->negotiation->closed/lost
 *   - Each transition writes audit_log
 *   - "Lost" prompts reason dropdown
 *   - Deal close triggers commission modal (d5)
 *
 * EMAIL NOTIFICATIONS  (D-03 follow-up):
 *   On deal close, the dealer principal already received a full
 *   commission invoice email (sendDealerCommissionInvoice). The broker
 *   and the uploading sales exec (when applicable) previously only got
 *   in-app notifications.php rows. They now also receive an email via
 *   sendDealClosedEmail() -- a lighter notice without banking details,
 *   since neither is the invoice payee. Each recipient gets their own
 *   email; this is not a literal CC -- see includes/mailer.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/entitlements.php';   // 0041: sdBiPushReady() (pushed-car leads)
require_once '../../includes/csrf.php';
require_once '../../includes/mailer.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/crm.php';
require_once __DIR__ . '/../../includes/enquiry.php';   // 0035: how the buyer enquired
require_once '../../includes/car_listing.php';   // 0032: commission locked on the lead
require_once '../../includes/stitch.php';        // 0043: commission invoice paid online?
require_once '../../includes/lead_outcomes.php'; // 0057 audit: one moment of sale, close requests, broker questions
require_once '../../includes/lead_queries.php';  // 0057 audit (E1): answer a broker's question
require_once '../../includes/ui.php';   // UX phase 2: shared components

applyCachePolicy('auth');
$ws = requireDealerWorkspace();   // 0015: principal, or admin in a dealer workspace
$crmReady = sdCrmReady();         // 0027: timeline, follow-ups, assignment

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

// Dealer record
$dealerStmt = $pdo->prepare("
    SELECT d.id AS dealer_id, d.company_name
    FROM dealers d WHERE d.id = ? AND d.is_active = 1
");
$dealerStmt->execute([$ws['dealer_id']]);
$dealer = $dealerStmt->fetch();
if (!$dealer) redirect('/app/dealer/dashboard.php');

$dealerId = (int) $dealer['dealer_id'];
$csrf     = generateCSRFToken();

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';
    $leadId = (int) ($_POST['lead_id'] ?? 0);

    // 0017: the principal confirms or disputes a deal SalesDesk staff closed.
    if (in_array($action, ['confirm_deal', 'dispute_deal'], true)) {
        $commissionId = (int) ($_POST['commission_id'] ?? 0);
        if ($ws['mode'] !== 'principal') {
            $_SESSION['flash_error'] = 'Only the dealership’s principal can confirm or dispute this deal.';
        } else {
            [$ok, $msg] = $action === 'confirm_deal'
                ? sdConfirmDeal($commissionId, $dealerId, $userId)
                : sdDisputeDeal($commissionId, $dealerId, $userId, (string) ($_POST['reason'] ?? ''));
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
            if ($ok && $crmReady && ($crmLead = sdCrmLeadInScope($leadId, $dealerId))) {
                sdCrmInsertActivity($crmLead, 'system', $action === 'dispute_deal' ? trim((string) ($_POST['reason'] ?? '')) : null,
                    $action === 'confirm_deal' ? 'deal_confirmed' : 'deal_disputed');
                if ($action === 'dispute_deal') {
                    sdCrmRecordStatusChange($crmLead, 'closed', 'negotiation');
                }
            }
            if ($ok && $action === 'dispute_deal') {
                sdSaleUndo($leadId, $dealerId);   // the car comes back paused; leads the sale ended reopen
            }
        }
        redirect('/app/dealer/leads?id=' . $leadId);
    }

    // 0027: timeline, follow-ups and assignment.
    if (in_array($action, SD_CRM_ACTIONS, true)) {
        $crmLead = $crmReady ? sdCrmLeadInScope($leadId, $dealerId) : null;
        [$ok, $msg, $activityId] = $crmLead
            ? sdCrmHandlePost($crmLead, $action, $ws['can_write'])
            : [false, 'That lead isn’t available.', 0];
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => $ok, 'message' => $msg, 'activity_id' => $activityId]);
            exit;
        }
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/dealer/leads?id=' . $leadId);
    }

    // 0057 audit (E1): answer a broker's question from the fixed list. Viewers can't write (requireDealerWorkspace()).
    if ($leadId > 0 && $action === 'answer_query') {
        [$ok, $msg] = sdLeadQueryAnswer((int) ($_POST['query_id'] ?? 0), $dealerId, (string) ($_POST['answer'] ?? ''));
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/dealer/leads?id=' . $leadId);
    }

    // Every stage change, closing included, goes through sdLeadSetStage() (includes/lead_outcomes.php): the commission
    // flow, the car coming off SalesDesk when it sells (A1), the car's other leads ending (A3), and no reopening a
    // closed or lost lead (A5). Viewers can't get here: requireDealerWorkspace() blocks their writes.
    if ($leadId > 0 && $action === 'update_status') {
        [$ok, $msg] = sdLeadSetStage($leadId, $dealerId, (string) ($_POST['new_status'] ?? ''), [
            'notes'        => (string) ($_POST['dealer_notes'] ?? ''),
            'lost_reason'  => (string) ($_POST['lost_reason'] ?? ''),
            'cancel_tasks' => !empty($_POST['cancel_tasks']),
            'dealer_name'  => (string) $dealer['company_name'],
        ]);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    }
    redirect('/app/dealer/leads' . ($leadId > 0 ? '?id=' . $leadId : ''));
}

// Filter state
$filterStatus   = in_array($_GET['status'] ?? '', SD_LEAD_STATUSES, true) ? $_GET['status'] : '';
$outcomesReady  = sdLeadOutcomesReady();   // 0057: close requests from execs
$viewKeys       = array_merge($crmReady ? ['unassigned', 'untouched', 'stale', 'overdue', 'mine'] : [], ['car_sold'], $outcomesReady ? ['ready'] : [],
                              sdLeadQueriesReady() ? ['questions'] : []);
$view           = in_array($_GET['view'] ?? '', $viewKeys, true) ? $_GET['view'] : '';
$assigneeFilter = $crmReady ? max(0, (int) ($_GET['assignee'] ?? 0)) : 0;
$search         = trim($_GET['q'] ?? '');
$detailId       = (int) ($_GET['id'] ?? 0);
$untouchedHours = sdCrmConfigInt('crm_untouched_business_hours', 2);
$crmSql         = $crmReady ? sdCrmListSql() : null;
$assignees      = $crmReady ? sdCrmAssignees($dealerId) : [];
$openList       = "'new','contacted','test_drive','negotiation'";

$filters = ['status' => $filterStatus, 'view' => $view, 'q' => $search, 'assignee' => $assigneeFilter ?: ''];
$listUrl = static function (array $over = []) use ($filters): string {
    $q = array_filter(array_merge($filters, $over), fn($v) => $v !== '' && $v !== null);
    return '/app/dealer/leads' . ($q ? '?' . http_build_query($q) : '');
};

// Status counts
$countsStmt = $pdo->prepare("
    SELECT status, COUNT(*) AS cnt FROM leads WHERE dealer_id = ? GROUP BY status
");
$countsStmt->execute([$dealerId]);
$statusCounts = array_fill_keys(SD_LEAD_STATUSES, 0);
foreach ($countsStmt->fetchAll() as $r) {
    $statusCounts[$r['status']] = (int) $r['cnt'];
}

// 0027: work-list counts
$worklist = [];
if ($crmReady) {
    $wl = $pdo->prepare("
        SELECT SUM(l.status IN ({$openList}) AND l.assigned_user_id IS NULL) AS unassigned,
               SUM({$crmSql['stale']})   AS stale,
               SUM({$crmSql['overdue']}) AS overdue,
               SUM(l.status IN ({$openList}) AND l.assigned_user_id = ?) AS mine
        FROM leads l WHERE l.dealer_id = ?
    ");
    $wl->execute([$userId, $dealerId]);
    $worklist = array_map('intval', $wl->fetch() ?: []);
    $ut = $pdo->prepare("SELECT l.status, l.first_contact_at, l.created_at FROM leads l WHERE l.dealer_id = ? AND {$crmSql['untouched_pre']}");
    $ut->execute([$dealerId]);
    $worklist['untouched'] = count(array_filter($ut->fetchAll(), fn($r) => sdCrmIsUntouched($r, $untouchedHours)));
}
// 0057 audit: open leads on cars that have sold (A2), and leads an exec asked to close (D2).
$sc = $pdo->prepare("SELECT COUNT(*) FROM leads l JOIN cars c ON c.id = l.car_id WHERE l.dealer_id = ? AND " . sdSaleSoldCarWhere());
$sc->execute([$dealerId]);
$worklist['car_sold'] = (int) $sc->fetchColumn();
if ($outcomesReady) {
    $rc = $pdo->prepare("SELECT COUNT(*) FROM leads l WHERE l.dealer_id = ? AND l.close_request IS NOT NULL AND l.status IN ({$openList})");
    $rc->execute([$dealerId]);
    $worklist['ready'] = (int) $rc->fetchColumn();
}
$worklist['questions'] = sdLeadQueryOpenCount($dealerId);   // E1

// Load leads list
$where  = ['l.dealer_id = ?'];
$params = [$dealerId];
if ($filterStatus) { $where[] = 'l.status = ?'; $params[] = $filterStatus; }
if ($search) {
    $where[]  = '(l.buyer_name LIKE ? OR l.buyer_phone LIKE ? OR c.make LIKE ? OR c.model LIKE ?)';
    array_push($params, "%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%");
}
if ($crmReady) {
    if ($assigneeFilter) { $where[] = 'l.assigned_user_id = ?'; $params[] = $assigneeFilter; }
    switch ($view) {
        case 'unassigned': $where[] = "l.status IN ({$openList}) AND l.assigned_user_id IS NULL"; break;
        case 'mine':       $where[] = "l.status IN ({$openList}) AND l.assigned_user_id = ?"; $params[] = $userId; break;
        case 'stale':      $where[] = $crmSql['stale']; break;
        case 'overdue':    $where[] = $crmSql['overdue']; break;
        case 'untouched':  $where[] = $crmSql['untouched_pre']; break;
    }
}
if ($view === 'car_sold') { $where[] = sdSaleSoldCarWhere(); }
if ($view === 'ready')    { $where[] = "l.close_request IS NOT NULL AND l.status IN ({$openList})"; }
if ($view === 'questions') { $where[] = 'EXISTS (SELECT 1 FROM lead_queries q WHERE q.lead_id = l.id AND q.answered_at IS NULL)'; }
$wc = implode(' AND ', $where);

$leadsStmt = $pdo->prepare("
    SELECT
        l.id, l.uuid, l.buyer_name, l.buyer_phone, l.buyer_email,
        l.buyer_intent, l.status, l.created_at, l.status_updated_at,
        " . (sdEnquiryChannelReady() ? 'l.enquiry_channel,' : '') . (sdBiPushReady() ? 'l.push_id,' : '') . "
        " . ($crmReady ? $crmSql['select'] . ", TRIM(CONCAT_WS(' ', ap.first_name, ap.last_name)) AS assignee_name," : '') . "
        c.make, c.model, c.year, c.price, c.commission_type, c.commission_value,
        u.email AS broker_email,
        p.first_name AS broker_first, p.last_name AS broker_last,
        sd.display_name AS desk_name,
        cm.id AS commission_id, cm.status AS commission_status,
        cm.net_amount AS commission_net
    FROM leads l
    JOIN cars c ON c.id = l.car_id
    " . ($crmReady ? 'LEFT JOIN' : 'JOIN') . " users u ON u.id = l.broker_id   -- 0027: platform leads have no broker
    LEFT JOIN profiles p ON p.user_id = l.broker_id
    LEFT JOIN salesdesks sd ON sd.id = l.salesdesk_id
    LEFT JOIN commissions cm ON cm.lead_id = l.id
    " . ($crmReady ? 'LEFT JOIN profiles ap ON ap.user_id = l.assigned_user_id' : '') . "
    WHERE {$wc}
    ORDER BY l.created_at DESC
    LIMIT 200
");
$leadsStmt->execute($params);
$leads = $leadsStmt->fetchAll();
if ($view === 'untouched') {
    $leads = array_values(array_filter($leads, fn($l) => sdCrmIsUntouched($l, $untouchedHours)));
}

// Load detail lead if requested
$detailLead = null;
if ($detailId > 0) {
    [$closerCols, $closerJoin] = sdCloserSql('cm');   // 0016: who closed the deal
    $detailStmt = $pdo->prepare("
        SELECT
            {$closerCols},
            l.*,
            c.make, c.model, c.year, c.price, c.commission_type, c.commission_value,
            " . sdLeadCommissionSql('l', 'c') . ",   -- 0032: what closing this lead pays
            c.uploaded_by_exec_id, c.status AS car_status,
            u.email AS broker_email,
            p.first_name AS broker_first, p.last_name AS broker_last,
            sd.display_name AS desk_name, sd.slug AS desk_slug,
            o.name AS org_name,
            cm.id AS commission_id, cm.status AS commission_status,
            cm.gross_amount, cm.net_amount,
            " . (sdPhase3Ready() ? "cm.dealer_confirmation" : "'not_required' AS dealer_confirmation") . ",
            " . (sdStitchReady() ? "cm.dealer_paid_at" : "NULL AS dealer_paid_at") . ",
            ep.first_name AS exec_first, ep.last_name AS exec_last
        FROM leads l
        JOIN cars c ON c.id = l.car_id
        " . ($crmReady ? 'LEFT JOIN' : 'JOIN') . " users u ON u.id = l.broker_id   -- 0027: platform leads have no broker
        LEFT JOIN profiles p ON p.user_id = l.broker_id
        LEFT JOIN salesdesks sd ON sd.id = l.salesdesk_id
        LEFT JOIN organizations o ON o.id = l.organization_id
        LEFT JOIN commissions cm ON cm.lead_id = l.id
        LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id
        LEFT JOIN profiles ep ON ep.user_id = se.user_id
        {$closerJoin}
        WHERE l.id = ? AND l.dealer_id = ?
    ");
    $detailStmt->execute([$detailId, $dealerId]);
    $detailLead = $detailStmt->fetch();
}

// What the detail panel's partials need (views/partials/crm/)
$crmCanWrite = $crmReady && $ws['can_write'];
if ($detailLead) {
    $crmLead    = $detailLead;
    $crmPostUrl = $listUrl(['id' => (int) $detailLead['id']]);
    if ($crmReady) {
        $aid = (int) $detailLead['assigned_user_id'];
        $crmLead['assignee_name'] = $aid ? (sdCrmUserNames([$aid])[$aid] ?? null) : null;
        $crmTimeline  = sdCrmTimeline((int) $detailLead['id']);
        $crmTasks     = sdCrmTasks((int) $detailLead['id']);
        $crmAssignees = $ws['can_write'] ? $assignees : [];
        $crmCanAssign = $ws['can_write'];
        $openTasks    = count(array_filter($crmTasks, fn($t) => $t['open']));
    }
}

$isOpenLead = $detailLead && !in_array($detailLead['status'], ['closed', 'lost'], true);
$canAct     = $ws['can_write'];
$totalLeads = array_sum($statusCounts);
$hasFilter  = $filterStatus !== '' || $search !== '' || $assigneeFilter > 0;
$stageNames = ['new' => 'New', 'contacted' => 'Contacted', 'test_drive' => 'Test drive', 'negotiation' => 'Negotiating', 'closed' => 'Closed', 'lost' => 'Lost'];

// Views of the list (segmented control) and the filter panel.
$segItems = [];
if (!$crmReady && ($worklist['car_sold'] ?? 0) > 0) {
    $segItems['all'] = ['label' => 'All', 'href' => $listUrl(['view' => '', 'id' => null]), 'count' => array_sum($statusCounts)];
}
if ($crmReady) {
    $segItems['all'] = ['label' => 'All', 'href' => $listUrl(['view' => '', 'id' => null]), 'count' => $totalLeads];
    // D4: unowned leads are the "SalesDesk team" on a dealership SalesDesk runs
    foreach (['unassigned' => [sdCrmNobodyLabel($dealerId), false], 'untouched' => ['Untouched', true], 'overdue' => ['Overdue follow-ups', true], 'stale' => ['Gone quiet', false]] as $k => [$label, $alert]) {
        $segItems[$k] = ['label' => $label, 'href' => $listUrl(['view' => $k, 'id' => null]), 'count' => $worklist[$k] ?? 0, 'alert' => $alert && ($worklist[$k] ?? 0) > 0];
    }
    if ($ws['mode'] === 'principal') {
        $segItems['mine'] = ['label' => 'Mine', 'href' => $listUrl(['view' => 'mine', 'id' => null]), 'count' => $worklist['mine'] ?? 0];
    }
}
// 0057 audit: shown only while there's something in them, so the bar doesn't grow for everyone.
if (($worklist['ready'] ?? 0) > 0 || $view === 'ready') {
    $segItems['ready'] = ['label' => 'Ready to close', 'href' => $listUrl(['view' => 'ready', 'id' => null]), 'count' => $worklist['ready'] ?? 0, 'alert' => ($worklist['ready'] ?? 0) > 0];
}
if (($worklist['questions'] ?? 0) > 0 || $view === 'questions') {
    $segItems['questions'] = ['label' => 'Broker questions', 'href' => $listUrl(['view' => 'questions', 'id' => null]), 'count' => $worklist['questions'] ?? 0, 'alert' => ($worklist['questions'] ?? 0) > 0];
}
if (($worklist['car_sold'] ?? 0) > 0 || $view === 'car_sold') {
    $segItems['car_sold'] = ['label' => 'Car sold', 'href' => $listUrl(['view' => 'car_sold', 'id' => null]), 'count' => $worklist['car_sold'] ?? 0, 'alert' => ($worklist['car_sold'] ?? 0) > 0];
}
$stageOptions = ['' => 'Any stage'];
foreach ($stageNames as $k => $label) {
    $stageOptions[$k] = $label . ' (' . $statusCounts[$k] . ')';
}
$filterFields = [['name' => 'status', 'label' => 'Stage', 'options' => $stageOptions]];
if ($crmReady && $assignees) {
    $who = ['' => 'Anyone'];
    foreach ($assignees as $a) {
        $who[(int) $a['user_id']] = $a['name'];
    }
    $filterFields[] = ['name' => 'assignee', 'label' => 'Working the lead', 'options' => $who];
}

// Empty list: say why, and what to do next.
if ($totalLeads === 0) {
    $emptyHtml = sdUiEmpty('No leads yet', 'Leads land here as soon as a buyer enquires about one of your cars. Brokers share cars with photos and a good commission most, so those get the most enquiries.',
        [['See your cars', '/app/dealer/inventory']], 'fa-solid fa-inbox');
} elseif ($hasFilter) {
    $emptyHtml = sdUiEmpty('Nothing matches these filters', 'Try fewer filters, or search by phone number.',
        [['Clear filters', $listUrl(['status' => '', 'q' => '', 'assignee' => '', 'id' => null]), 'secondary']], 'fa-solid fa-magnifying-glass', 'no-results');
} else {
    $emptyHtml = match ($view) {
        'untouched'  => sdUiEmpty('Every lead has been contacted', 'Nothing is waiting for a first call or message.', [], 'fa-solid fa-check', 'done'),
        'overdue'    => sdUiEmpty('No overdue follow-ups', 'Every follow-up is on time.', [], 'fa-solid fa-check', 'done'),
        'stale'      => sdUiEmpty('Nothing has gone quiet', 'Every open lead has had something logged in the last few days.', [], 'fa-solid fa-check', 'done'),
        'unassigned' => sdCrmPlatformRun($dealerId)
            ? sdUiEmpty('Nothing waiting with the SalesDesk team', 'Every open lead is with one of the dealership’s sales execs.', [], 'fa-solid fa-check', 'done')
            : sdUiEmpty('Every open lead has someone on it', '', [], 'fa-solid fa-check', 'done'),
        'car_sold'   => sdUiEmpty('Nothing to sort out', 'Every lead on a sold car has an outcome.', [], 'fa-solid fa-check', 'done'),
        'questions'  => sdUiEmpty('No questions waiting', 'Every broker’s question has an answer.', [], 'fa-solid fa-check', 'done'),
        'ready'      => sdUiEmpty('Nothing waiting to close', 'When a sales exec says a buyer bought, or won’t buy, the lead shows here.', [], 'fa-solid fa-check', 'done'),
        default      => sdUiEmpty('No leads here', '', [], 'fa-regular fa-folder-open', 'no-results'),
    };
}

$sub = $totalLeads . ' lead' . ($totalLeads === 1 ? '' : 's')
     . ($crmReady && ($worklist['untouched'] ?? 0) ? ' · ' . $worklist['untouched'] . ' untouched' : '');

$pageTitle   = $detailLead ? (($detailLead['buyer_name'] ?? 'Lead') . ' · Leads') : 'Leads';
$pageStyles  = ['/assets/css/crm.css'];
$pageScripts = ['/assets/js/crm.js'];

ob_start();
?>
<div class="lead-screen<?= $detailLead ? ' has-detail' : '' ?>">

  <!-- ── List ─────────────────────────────────────────────────── -->
  <section class="lead-screen__list" aria-label="Leads">
    <?= sdUiPageHeader('Lead *pipeline*', $sub) ?>
    <?php if ($segItems): ?><?= sdUiSegmented($segItems, $view ?: 'all', 'Lead views') ?><?php endif; ?>
    <?= sdUiFilterBar([
        'action' => '/app/dealer/leads',
        'params' => $filters,
        'search' => ['name' => 'q', 'placeholder' => 'Search name, phone or car'],
        'fields' => $filterFields,
        'keep'   => ['view'],
        'count'  => count($leads),
        'noun'   => ['lead', 'leads'],
    ]) ?>
    <?php
      $leadRowUrl   = static fn(int $id): string => $listUrl(['id' => $id]);
      $selectedId   = $detailId;
      $showAssignee = true;
      require __DIR__ . '/../../views/partials/crm/lead-list.php';
    ?>
  </section>

  <?php if ($detailLead): ?>
  <!-- ── The open lead ────────────────────────────────────────── -->
  <section class="lead-screen__detail" aria-label="Lead details">
    <article class="lead-detail" id="detailPanel">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= htmlspecialchars($listUrl(['id' => null])) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> All leads</a>
        <div class="lead-detail__title-row">
          <h2 class="lead-detail__name<?= $detailLead['buyer_name'] === null ? ' is-muted' : '' ?>"><?= htmlspecialchars($detailLead['buyer_name'] ?? 'Buyer details removed') ?></h2>
          <a class="ui-iconbtn lead-detail__close" href="<?= htmlspecialchars($listUrl(['id' => null])) ?>" aria-label="Close lead"><i class="fa-solid fa-xmark" aria-hidden="true"></i></a>
        </div>
        <p class="lead-detail__car"><?= htmlspecialchars("{$detailLead['year']} {$detailLead['make']} {$detailLead['model']}") ?> · R <?= number_format((float) $detailLead['price'], 0, '.', ' ') ?></p>
        <div class="lead-detail__pills">
          <?= sdUiPill($detailLead['status']) ?>
          <?php if (($detailLead['enquiry_channel'] ?? '') === 'whatsapp'): ?><?= sdUiPill('whatsapp', 'Chose WhatsApp', 'green') ?><?php endif; ?>
          <?php if (!empty($detailLead['push_id'])): /* 0041 */ ?><?= sdUiPill('pushed', 'Paid listing · no commission', 'purple') ?><?php endif; ?>
          <?php if ($detailLead['buyer_intent'] === 'within_30d'): ?><?= sdUiPill('hot', 'Buying within 30 days', 'green') ?><?php elseif ($detailLead['buyer_intent'] === 'one_to_3mo'): ?><?= sdUiPill('warm', 'Buying in 1–3 months', 'amber') ?><?php endif; ?>
          <?php if ($crmReady && sdCrmIsUntouched($detailLead, $untouchedHours)): ?><?= sdUiPill('untouched', 'Untouched', 'red') ?><?php elseif ($crmReady && sdCrmIsStale($detailLead)): ?><?= sdUiPill('stale', 'Gone quiet', 'amber') ?><?php endif; ?>
        </div>
      </header>

      <?php if ($canAct && ($isOpenLead || $crmReady)): ?>
      <?= sdUiActionBar(
          ($crmReady ? sdUiButton('Log update', '#crm-log', 'secondary', 'fa-solid fa-pen') : '')
          . ($isOpenLead ? (function () use ($crmLead, $crmPostUrl, $csrf, $crmReady): string {
              $stageCanClose = true;
              ob_start();
              require __DIR__ . '/../../views/partials/crm/stage-sheet.php';
              return (string) ob_get_clean();
          })() : '')
      ) ?>
      <?php endif; ?>

      <div class="lead-detail__body">
        <?php if ($isOpenLead && $canAct && ($detailLead['car_status'] ?? '') === 'sold'): /* A2: the car sold, did this buyer buy it? */ ?>
        <div class="lead-confirm lead-outcome">
          <p class="lead-confirm__text"><strong>This car has sold.</strong> Did this buyer buy it? Closing the deal raises the
            commission; if someone else bought it, the lead ends and the broker is told.</p>
          <div class="lead-confirm__form">
            <button class="ui-btn ui-btn--primary" type="button" data-modal-open="closeModal"><i class="fa-solid fa-check" aria-hidden="true"></i><span>Yes, close the deal</span></button>
            <?= sdUiPostButton('No, someone else bought it', ['csrf_token' => $csrf, 'action' => 'update_status', 'lead_id' => (int) $detailLead['id'],
                'new_status' => 'lost', 'lost_reason' => SD_LEAD_LOST_SOLD_OTHER, 'cancel_tasks' => '1'], 'secondary', '', '', $crmPostUrl) ?>
          </div>
        </div>
        <?php elseif ($isOpenLead && $canAct && !empty($detailLead['close_request'])): /* D2: an exec asked to close */ ?>
        <?php $reqBy = sdCrmUserNames([(int) $detailLead['close_requested_by']])[(int) $detailLead['close_requested_by']] ?? 'Your sales exec'; ?>
        <div class="lead-confirm lead-outcome">
          <p class="lead-confirm__text"><strong><?= htmlspecialchars($reqBy) ?></strong>
            <?= $detailLead['close_request'] === 'sold' ? 'says this buyer bought the car. Close the deal to raise the commission and take the car off SalesDesk.'
                                                         : 'says this buyer won’t buy. Mark the lead lost so the broker sees the outcome.' ?>
            <span class="lead-opt">Asked <?= date('d M, H:i', strtotime((string) $detailLead['close_requested_at'])) ?></span></p>
          <div class="lead-confirm__form">
            <?php if ($detailLead['close_request'] === 'sold'): ?>
            <button class="ui-btn ui-btn--primary" type="button" data-modal-open="closeModal"><i class="fa-solid fa-check" aria-hidden="true"></i><span>Close the deal</span></button>
            <?php else: ?>
            <button class="ui-btn ui-btn--primary" type="button" data-modal-open="lostModal"><span>Mark as lost</span></button>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

        <?php if ($canAct && ($openQuery = sdLeadQueryOpen((int) $detailLead['id']))) { require __DIR__ . '/../../views/partials/crm/broker-question.php'; } ?>

        <?php require __DIR__ . '/../../views/partials/crm/contact.php'; ?>

        <?php if ($detailLead['commission_id']): ?>
        <div class="d-detail-section">
          <div class="d-commission-block">
            <span class="d-commission-block__label">Commission</span>
            <div class="d-commission-block__amount">R <?= number_format((float) $detailLead['net_amount'], 0, '.', ' ') ?> net</div>
            <div class="d-commission-block__status"><?= sdUiPill((string) $detailLead['commission_status']) ?></div>
            <?php if (($detailLead['dealer_confirmation'] ?? '') !== 'pending'): /* 0043: the invoice, with Pay now */ ?>
            <a class="ui-btn ui-btn--secondary d-commission-block__invoice" href="/app/billing/commission?id=<?= (int) $detailLead['commission_id'] ?>">
              <i class="fa-solid fa-file-invoice" aria-hidden="true"></i><span><?= !empty($detailLead['dealer_paid_at']) ? 'Invoice paid' : 'Invoice · pay R ' . number_format((float) $detailLead['gross_amount'], 0, '.', ' ') ?></span></a>
            <?php endif; ?>
            <?php if (($detailLead['dealer_confirmation'] ?? '') === 'pending'): ?>
            <div class="lead-confirm">
              <?php if ($ws['mode'] === 'principal'): ?>
              <p class="lead-confirm__text"><strong>Please confirm this sale.</strong> SalesDesk closed it while helping run your
                dealership. Nothing is invoiced until you confirm.</p>
              <form method="POST" action="<?= htmlspecialchars($crmPostUrl) ?>" class="lead-confirm__form">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="confirm_deal">
                <input type="hidden" name="lead_id" value="<?= (int) $detailLead['id'] ?>">
                <input type="hidden" name="commission_id" value="<?= (int) $detailLead['commission_id'] ?>">
                <button class="ui-btn ui-btn--primary" type="submit">Confirm sale</button>
              </form>
              <form method="POST" action="<?= htmlspecialchars($crmPostUrl) ?>" class="lead-confirm__form lead-confirm__dispute">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="dispute_deal">
                <input type="hidden" name="lead_id" value="<?= (int) $detailLead['id'] ?>">
                <input type="hidden" name="commission_id" value="<?= (int) $detailLead['commission_id'] ?>">
                <label class="sr-only" for="disputeReason">Why isn't this right?</label>
                <input class="ui-input" id="disputeReason" name="reason" maxlength="255" required placeholder="Not sold — what happened?">
                <button class="ui-btn ui-btn--secondary" type="submit">Dispute</button>
              </form>
              <?php else: ?>
              <p class="lead-confirm__text"><strong>Waiting for the principal to confirm this sale.</strong>
                No invoice is sent and it can't be paid out until they do.</p>
              <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php if (($detailLead['closed_via'] ?? null) === 'staff'): ?>
            <div class="lead-closed-by">
              <i class="fa-solid fa-screwdriver-wrench" aria-hidden="true"></i>
              Closed by SalesDesk<?= trim(($detailLead['closer_first'] ?? '') . ' ' . ($detailLead['closer_last'] ?? '')) !== ''
                  ? ' (' . htmlspecialchars(trim($detailLead['closer_first'] . ' ' . $detailLead['closer_last'])) . ')' : '' ?> on the dealership’s behalf
            </div>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

        <?php if (!$crmReady && !$isOpenLead && $detailLead['dealer_notes']): ?>
        <div class="d-detail-section">
          <span class="d-detail-section__label">Notes</span>
          <p class="lead-notes"><?= nl2br(htmlspecialchars($detailLead['dealer_notes'])) ?></p>
        </div>
        <?php endif; ?>

        <?php if ($crmReady) { require __DIR__ . '/../../views/partials/crm/lead-panel.php'; } ?>

        <details class="d-detail-section lead-more">
          <summary class="lead-more__summary">Car and who referred it <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
          <dl class="lead-facts">
            <dt>Car</dt><dd><?= htmlspecialchars("{$detailLead['year']} {$detailLead['make']} {$detailLead['model']}") ?> · R <?= number_format((float) $detailLead['price'], 0, '.', ' ') ?></dd>
            <dt>Broker</dt><dd><?= htmlspecialchars(trim(($detailLead['broker_first'] ?? '') . ' ' . ($detailLead['broker_last'] ?? '')) ?: ($detailLead['broker_email'] ?? 'None: came in through SalesDesk directly')) ?></dd>
            <dt>Desk</dt><dd><?= htmlspecialchars($detailLead['desk_name'] ?? '—') ?></dd>
            <?php if ($detailLead['org_name']): ?><dt>Network</dt><dd><?= htmlspecialchars($detailLead['org_name']) ?></dd><?php endif; ?>
            <?php if ($detailLead['exec_first'] ?? false): ?><dt>Listed by</dt><dd><?= htmlspecialchars(trim($detailLead['exec_first'] . ' ' . $detailLead['exec_last'])) ?> (sales exec)</dd><?php endif; ?>
            <dt>Attributed</dt><dd><?= date('d M Y, H:i', strtotime($detailLead['attributed_at'])) ?> <span class="lead-opt"><i class="fa-solid fa-lock" aria-hidden="true"></i> locked</span></dd>
          </dl>
        </details>
      </div>
    </article>
  </section>

  <?php if ($isOpenLead && $canAct): ?>
  <!-- Close deal -->
  <div class="modal-bg" id="closeModal">
    <div class="modal lead-modal" role="dialog" aria-modal="true" aria-labelledby="closeModalTitle">
      <h2 class="lead-modal__title" id="closeModalTitle">Close this deal</h2>
      <?php
        require_once __DIR__ . '/../../includes/vip_network.php';   // 4a
        $isPlatformLead = $detailLead['broker_id'] === null;
        $feeP  = getPlatformConfigInt('platform_fee_percent', 10);
        // 0032: the same locked values the close itself uses
        $gross = sdCommissionGross($detailLead['comm_type'], $detailLead['comm_value'], $detailLead['comm_price']);
        $nBonus = $isPlatformLead ? 0.0 : sdBonusAmount($detailLead['network_bonus_type'] ?? null, $detailLead['network_bonus_value'] ?? 0, $detailLead['comm_price']);
        $gross  = round($gross + $nBonus, 2);
        $fee   = round($gross * $feeP / 100, 2);
        $net   = round($gross - $fee, 2);
      ?>
      <?php if ($isPlatformLead): ?>
      <p class="lead-modal__text">This buyer came in through SalesDesk directly, with no broker. Closing it sends your dealership
        a commission invoice for the full commission, payable to SalesDesk.</p>
      <div class="crm-close-sum">
        <div class="crm-close-sum__total"><span>Commission (platform sale)</span><span>R <?= number_format($gross, 0, '.', ' ') ?></span></div>
      </div>
      <?php else: ?>
      <p class="lead-modal__text">Closing this lead sends a commission invoice for
        <strong><?= htmlspecialchars(trim(($detailLead['broker_first'] ?? '') . ' ' . ($detailLead['broker_last'] ?? '')) ?: $detailLead['broker_email']) ?></strong>
        and tells them by email.</p>
      <div class="crm-close-sum">
        <div class="crm-close-sum__line"><span>Gross commission</span><span>R <?= number_format($gross, 0, '.', ' ') ?></span></div>
        <?php if ($nBonus > 0): /* 4a */ ?>
        <div class="crm-close-sum__line"><span>incl. network bonus (<?= htmlspecialchars(sdBonusText($detailLead['network_bonus_type'], $detailLead['network_bonus_value'])) ?>)</span><span>R <?= number_format($nBonus, 0, '.', ' ') ?></span></div>
        <?php endif; ?>
        <div class="crm-close-sum__line crm-close-sum__line--fee"><span>Platform fee (<?= $feeP ?>%)</span><span>- R <?= number_format($fee, 0, '.', ' ') ?></span></div>
        <div class="crm-close-sum__total"><span>Net to broker</span><span>R <?= number_format($net, 0, '.', ' ') ?></span></div>
      </div>
      <?php endif; ?>
      <form method="POST" action="<?= htmlspecialchars($crmPostUrl) ?>">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="update_status">
        <input type="hidden" name="lead_id" value="<?= (int) $detailLead['id'] ?>">
        <input type="hidden" name="new_status" value="closed">
        <?php if ($crmReady && $openTasks > 0): ?>
        <label class="crm-check"><input type="checkbox" name="cancel_tasks" value="1" checked>
          Cancel the <?= $openTasks ?> open follow-up<?= $openTasks === 1 ? '' : 's' ?></label>
        <?php endif; ?>
        <div class="lead-modal__actions">
          <button type="button" class="ui-btn ui-btn--secondary" data-modal-close>Cancel</button>
          <button type="submit" class="ui-btn ui-btn--primary"><i class="fa-solid fa-check" aria-hidden="true"></i> Close deal</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Mark as lost -->
  <div class="modal-bg" id="lostModal">
    <div class="modal lead-modal" role="dialog" aria-modal="true" aria-labelledby="lostModalTitle">
      <h2 class="lead-modal__title" id="lostModalTitle">Mark this lead as lost?</h2>
      <p class="lead-modal__text">It leaves the open pipeline. The reason helps you see where deals slip away.</p>
      <form method="POST" action="<?= htmlspecialchars($crmPostUrl) ?>">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="update_status">
        <input type="hidden" name="lead_id" value="<?= (int) $detailLead['id'] ?>">
        <input type="hidden" name="new_status" value="lost">
        <div class="ui-field">
          <label class="ui-field__label" for="lostReason">Reason</label>
          <select class="ui-input" id="lostReason" name="lost_reason">
            <?php foreach (SD_LEAD_LOST_REASONS as $reasonValue => $reasonLabel): ?>
            <option value="<?= htmlspecialchars($reasonValue) ?>"><?= htmlspecialchars($reasonLabel) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php if ($crmReady && $openTasks > 0): ?>
        <label class="crm-check"><input type="checkbox" name="cancel_tasks" value="1" checked>
          Cancel the <?= $openTasks ?> open follow-up<?= $openTasks === 1 ? '' : 's' ?></label>
        <?php endif; ?>
        <div class="lead-modal__actions">
          <button type="button" class="ui-btn ui-btn--secondary" data-modal-close>Cancel</button>
          <button type="submit" class="ui-btn ui-btn--danger-solid">Mark as lost</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>
  <?php endif; // detailLead ?>

</div>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
