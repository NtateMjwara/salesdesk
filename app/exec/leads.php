<?php
/**
 * SalesDesk — Sales Exec Leads.
 *
 * Once the CRM is live (0027) an exec sees the leads assigned to them; before
 * that, leads on cars they uploaded. They move pre-close stages, log contact,
 * keep follow-ups and see the timeline. Closing, losing and assigning stay
 * with the dealership (app/dealer/leads.php).
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/entitlements.php';   // 0041: sdBiPushReady() (pushed-car leads)
require_once '../../includes/csrf.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/crm.php';
require_once __DIR__ . '/../../includes/enquiry.php';   // 0035: how the buyer enquired
require_once '../../includes/ui.php';   // UX phase 2: shared components

applyCachePolicy('auth');

$exec     = requireExecVerified();
$execId   = (int) $exec['id'];
$dealerId = (int) $exec['dealer_id'];
$userId   = (int) $_SESSION['user_id'];
$pdo      = Database::getInstance();
$csrf     = generateCSRFToken();
$crmReady = sdCrmReady();

// Which leads are this exec's. (The pre-0027 scope needs cars joined as c.)
[$scopeSql, $scopeParams] = $crmReady
    ? ['l.dealer_id = ? AND l.assigned_user_id = ?', [$dealerId, $userId]]
    : ['c.uploaded_by_exec_id = ?', [$execId]];

// ── Handle POST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';
    $leadId = (int) ($_POST['lead_id'] ?? 0);

    if (in_array($action, SD_CRM_ACTIONS, true)) {
        $crmLead = $crmReady ? sdCrmLeadInScope($leadId, $dealerId, $userId) : null;
        [$ok, $msg, $activityId] = $crmLead
            ? sdCrmHandlePost($crmLead, $action, false)
            : [false, 'That lead isn’t assigned to you any more.', 0];
        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => $ok, 'message' => $msg, 'activity_id' => $activityId]);
            exit;
        }
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/exec/leads?id=' . $leadId);
    }

    if ($leadId > 0 && $action === 'update_status') {
        $check = $pdo->prepare("
            SELECT l.id, l.dealer_id, l.status FROM leads l
            JOIN cars c ON c.id = l.car_id
            WHERE l.id = ? AND {$scopeSql}
        ");
        $check->execute(array_merge([$leadId], $scopeParams));
        $leadRow = $check->fetch();

        // Execs only move leads through the pre-close stages.
        $newStatus = $_POST['new_status'] ?? '';
        $notes     = mb_substr(trim($_POST['dealer_notes'] ?? ''), 0, SD_CRM_BODY_MAX);
        if ($leadRow && in_array($newStatus, ['new', 'contacted', 'test_drive', 'negotiation'], true)
            && $newStatus !== $leadRow['status']) {
            $pdo->prepare("
                UPDATE leads
                SET status = ?,
                    dealer_notes = COALESCE(NULLIF(?, ''), dealer_notes),
                    status_updated_at = NOW(), updated_at = NOW()
                WHERE id = ?
            ")->execute([$newStatus, $crmReady ? null : ($notes ?: null), $leadId]);

            writeAuditLog('lead.status_changed', 'lead', $leadId,
                ['status' => $leadRow['status']],
                // 0027: the note lives on the timeline (cleared by the POPIA scrub); the audit log only notes there was one.
                $crmReady ? ['status' => $newStatus, 'has_note' => $notes !== '', 'updated_by_exec' => $execId]
                          : ['status' => $newStatus, 'notes' => $notes ?: null, 'updated_by_exec' => $execId]);

            if ($crmReady) {
                sdCrmRecordStatusChange($leadRow, $leadRow['status'], $newStatus, $notes ?: null);
            }
            $_SESSION['flash_ok'] = 'Lead updated to ' . str_replace('_', ' ', $newStatus) . '.';
        }
    }
    redirect('/app/exec/leads' . ($leadId > 0 ? '?id=' . $leadId : ''));
}

// ── Filter state ──────────────────────────────────────────────
$filterStatus   = in_array($_GET['status'] ?? '', SD_LEAD_STATUSES, true) ? $_GET['status'] : '';
$view           = $crmReady && in_array($_GET['view'] ?? '', ['untouched', 'stale', 'overdue'], true) ? $_GET['view'] : '';
$search         = trim($_GET['q'] ?? '');
$detailId       = (int) ($_GET['id'] ?? 0);
$untouchedHours = sdCrmConfigInt('crm_untouched_business_hours', 2);
$crmSql         = $crmReady ? sdCrmListSql() : null;

$filters = ['status' => $filterStatus, 'view' => $view, 'q' => $search];
$listUrl = static function (array $over = []) use ($filters): string {
    $q = array_filter(array_merge($filters, $over), fn($v) => $v !== '' && $v !== null);
    return '/app/exec/leads' . ($q ? '?' . http_build_query($q) : '');
};

// ── Counts ────────────────────────────────────────────────────
$countsStmt = $pdo->prepare("
    SELECT l.status, COUNT(*) AS cnt
    FROM leads l JOIN cars c ON c.id = l.car_id
    WHERE {$scopeSql}
    GROUP BY l.status
");
$countsStmt->execute($scopeParams);
$statusCounts = array_fill_keys(SD_LEAD_STATUSES, 0);
foreach ($countsStmt->fetchAll() as $r) {
    $statusCounts[$r['status']] = (int) $r['cnt'];
}

$worklist = [];
if ($crmReady) {
    $wl = $pdo->prepare("
        SELECT SUM({$crmSql['stale']}) AS stale, SUM({$crmSql['overdue']}) AS overdue
        FROM leads l WHERE {$scopeSql}
    ");
    $wl->execute($scopeParams);
    $worklist = array_map('intval', $wl->fetch() ?: []);
    $ut = $pdo->prepare("SELECT l.status, l.first_contact_at, l.created_at FROM leads l WHERE {$scopeSql} AND {$crmSql['untouched_pre']}");
    $ut->execute($scopeParams);
    $worklist['untouched'] = count(array_filter($ut->fetchAll(), fn($r) => sdCrmIsUntouched($r, $untouchedHours)));
}

// ── Load leads ────────────────────────────────────────────────
$where  = [$scopeSql];
$params = $scopeParams;
if ($filterStatus) { $where[] = 'l.status = ?'; $params[] = $filterStatus; }
if ($search) {
    $where[] = '(l.buyer_name LIKE ? OR l.buyer_phone LIKE ? OR c.make LIKE ? OR c.model LIKE ?)';
    array_push($params, "%{$search}%", "%{$search}%", "%{$search}%", "%{$search}%");
}
if ($view) {
    $where[] = ['stale' => $crmSql['stale'], 'overdue' => $crmSql['overdue'], 'untouched' => $crmSql['untouched_pre']][$view];
}
$wc = implode(' AND ', $where);

$leadsStmt = $pdo->prepare("
    SELECT
        l.id, l.buyer_name, l.buyer_phone, l.buyer_intent,
        " . (sdEnquiryChannelReady() ? 'l.enquiry_channel,' : '') . (sdBiPushReady() ? 'l.push_id,' : '') . "
        l.status, l.created_at,
        " . ($crmReady ? $crmSql['select'] . ',' : '') . "
        c.make, c.model, c.year, c.price,
        u.email AS broker_email,
        sd.display_name AS desk_name
    FROM leads l
    JOIN cars c ON c.id = l.car_id
    " . ($crmReady ? 'LEFT JOIN' : 'JOIN') . " users u ON u.id = l.broker_id   -- 0027: platform leads have no broker
    LEFT JOIN salesdesks sd ON sd.id = l.salesdesk_id
    WHERE {$wc}
    ORDER BY l.created_at DESC
    LIMIT 200
");
$leadsStmt->execute($params);
$leads = $leadsStmt->fetchAll();
if ($view === 'untouched') {
    $leads = array_values(array_filter($leads, fn($l) => sdCrmIsUntouched($l, $untouchedHours)));
}

// ── Detail lead ───────────────────────────────────────────────
$detailLead = null;
if ($detailId > 0) {
    $detailStmt = $pdo->prepare("
        SELECT
            l.*,
            c.make, c.model, c.year, c.price,
            p.first_name AS broker_first, p.last_name AS broker_last,
            u.email AS broker_email,
            sd.display_name AS desk_name,
            cm.id AS commission_id, cm.status AS commission_status
        FROM leads l
        JOIN cars c ON c.id = l.car_id
        " . ($crmReady ? 'LEFT JOIN' : 'JOIN') . " users u ON u.id = l.broker_id   -- 0027: platform leads have no broker
        LEFT JOIN profiles p ON p.user_id = l.broker_id
        LEFT JOIN salesdesks sd ON sd.id = l.salesdesk_id
        LEFT JOIN commissions cm ON cm.lead_id = l.id
        WHERE l.id = ? AND {$scopeSql}
    ");
    $detailStmt->execute(array_merge([$detailId], $scopeParams));
    $detailLead = $detailStmt->fetch();
}

// What the detail panel's partials need (views/partials/crm/)
$crmCanWrite = $crmReady;
if ($detailLead) {
    $crmLead    = $detailLead + ['assignee_name' => 'You'];
    $crmPostUrl = $listUrl(['id' => (int) $detailLead['id']]);
    if ($crmReady) {
        $crmTimeline  = sdCrmTimeline((int) $detailLead['id']);
        $crmTasks     = sdCrmTasks((int) $detailLead['id']);
        $crmAssignees = [];
        $crmCanAssign = false;
    }
}

$isOpenLead = $detailLead && !in_array($detailLead['status'], ['closed', 'lost'], true);
$totalLeads = array_sum($statusCounts);
$hasFilter  = $filterStatus !== '' || $search !== '';
$stageNames = ['new' => 'New', 'contacted' => 'Contacted', 'test_drive' => 'Test drive', 'negotiation' => 'Negotiating', 'closed' => 'Closed', 'lost' => 'Lost'];

$segItems = [];
if ($crmReady) {
    $segItems['all'] = ['label' => 'All', 'href' => $listUrl(['view' => '', 'id' => null]), 'count' => $totalLeads];
    foreach (['untouched' => ['Untouched', true], 'overdue' => ['Overdue follow-ups', true], 'stale' => ['Gone quiet', false]] as $k => [$label, $alert]) {
        $segItems[$k] = ['label' => $label, 'href' => $listUrl(['view' => $k, 'id' => null]), 'count' => $worklist[$k] ?? 0, 'alert' => $alert && ($worklist[$k] ?? 0) > 0];
    }
}
$stageOptions = ['' => 'Any stage'];
foreach ($stageNames as $k => $label) {
    $stageOptions[$k] = $label . ' (' . $statusCounts[$k] . ')';
}

if ($totalLeads === 0) {
    $emptyHtml = $crmReady
        ? sdUiEmpty('No leads for you yet', 'When the dealership gives you a lead, or a buyer enquires about a car you listed, it lands here.', [['See your cars', '/app/exec/inventory']], 'fa-solid fa-inbox')
        : sdUiEmpty('No leads yet on your listings', 'Leads land here when a buyer enquires about a car you listed.', [['List a car', '/app/exec/car-upload']], 'fa-solid fa-inbox');
} elseif ($hasFilter) {
    $emptyHtml = sdUiEmpty('Nothing matches these filters', 'Try fewer filters, or search by phone number.',
        [['Clear filters', $listUrl(['status' => '', 'q' => '', 'id' => null]), 'secondary']], 'fa-solid fa-magnifying-glass', 'no-results');
} else {
    $emptyHtml = match ($view) {
        'untouched' => sdUiEmpty('Every lead has been contacted', 'Nothing is waiting for a first call or message.', [], 'fa-solid fa-check', 'done'),
        'overdue'   => sdUiEmpty('No overdue follow-ups', 'Every follow-up is on time.', [], 'fa-solid fa-check', 'done'),
        'stale'     => sdUiEmpty('Nothing has gone quiet', 'Every open lead has had something logged in the last few days.', [], 'fa-solid fa-check', 'done'),
        default     => sdUiEmpty('No leads here', '', [], 'fa-regular fa-folder-open', 'no-results'),
    };
}

$sub = ($crmReady ? 'Assigned to you' : 'On cars you listed') . ' · ' . $totalLeads . ' lead' . ($totalLeads === 1 ? '' : 's');

$pageTitle   = $detailLead ? (($detailLead['buyer_name'] ?? 'Lead') . ' · Leads') : 'Leads';
$pageStyles  = ['/assets/css/crm.css'];
$pageScripts = ['/assets/js/crm.js'];
ob_start();
?>
<div class="lead-screen<?= $detailLead ? ' has-detail' : '' ?>">

  <section class="lead-screen__list" aria-label="Leads">
    <?= sdUiPageHeader('My *leads*', $sub) ?>
    <?php if ($segItems): ?><?= sdUiSegmented($segItems, $view ?: 'all', 'Lead views') ?><?php endif; ?>
    <?= sdUiFilterBar([
        'action' => '/app/exec/leads',
        'params' => $filters,
        'search' => ['name' => 'q', 'placeholder' => 'Search name, phone or car'],
        'fields' => [['name' => 'status', 'label' => 'Stage', 'options' => $stageOptions]],
        'keep'   => ['view'],
        'count'  => count($leads),
        'noun'   => ['lead', 'leads'],
    ]) ?>
    <?php
      $leadRowUrl   = static fn(int $id): string => $listUrl(['id' => $id]);
      $selectedId   = $detailId;
      $showAssignee = false;
      $assignees    = [];
      require __DIR__ . '/../../views/partials/crm/lead-list.php';
    ?>
  </section>

  <?php if ($detailLead): ?>
  <section class="lead-screen__detail" aria-label="Lead details">
    <article class="lead-detail" id="detailPanel">
      <header class="lead-detail__head">
        <a class="ui-back lead-detail__back" href="<?= htmlspecialchars($listUrl(['id' => null])) ?>"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> My leads</a>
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

      <?php if ($isOpenLead || $crmReady): ?>
      <?= sdUiActionBar(
          ($crmReady ? sdUiButton('Log update', '#crm-log', 'secondary', 'fa-solid fa-pen') : '')
          . ($isOpenLead ? (function () use ($crmLead, $crmPostUrl, $csrf, $crmReady): string {
              $stageCanClose = false;
              ob_start();
              require __DIR__ . '/../../views/partials/crm/stage-sheet.php';
              return (string) ob_get_clean();
          })() : '')
      ) ?>
      <?php endif; ?>

      <div class="lead-detail__body">
        <?php require __DIR__ . '/../../views/partials/crm/contact.php'; ?>

        <?php if ($detailLead['commission_id']): ?>
        <div class="d-detail-section">
          <span class="d-detail-section__label">Commission</span>
          <?= sdUiPill((string) $detailLead['commission_status']) ?>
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
            <dt>Attributed</dt><dd><?= date('d M Y, H:i', strtotime($detailLead['attributed_at'])) ?> <span class="lead-opt"><i class="fa-solid fa-lock" aria-hidden="true"></i> locked</span></dd>
          </dl>
        </details>
      </div>
    </article>
  </section>
  <?php endif; // detailLead ?>

</div>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
