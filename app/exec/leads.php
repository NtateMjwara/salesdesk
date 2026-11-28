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
require_once '../../includes/csrf.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/crm.php';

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

$pageTitle   = 'Leads';
$pageStyles  = ['/assets/css/crm.css'];
$pageScripts = ['/assets/js/crm.js'];
ob_start();
?>

<div class="d-split-layout">

  <!-- ── LEADS LIST PANEL ────────────────────────────────────── -->
  <div class="d-split-layout__main">

    <div class="dash-header">
      <div class="dash-header__text">
        <h1 class="page-header__title">My lead <em>pipeline</em></h1>
        <p class="dash-header__sub-plain">
          <?= $crmReady ? 'Leads assigned to you' : 'Leads on cars you uploaded' ?> at <?= htmlspecialchars($exec['dealer_name']) ?>
        </p>
      </div>
    </div>

    <?php if ($crmReady): ?>
    <nav class="d-tab-bar crm-worklist" aria-label="Work lists">
      <?php foreach (['untouched' => ['Untouched', true], 'overdue' => ['Overdue follow-ups', true], 'stale' => ['Stale', false]] as $key => [$label, $alert]):
        $active = $view === $key;
        $n      = $worklist[$key] ?? 0;
      ?>
      <a href="<?= htmlspecialchars($listUrl(['view' => $active ? '' : $key, 'id' => null])) ?>"
         class="d-tab <?= $active ? 'd-tab--active' : '' ?> <?= $alert && $n > 0 ? 'crm-tab--alert' : '' ?>"
         <?= $active ? 'aria-current="page"' : '' ?>>
        <?= htmlspecialchars($label) ?> (<?= $n ?>)
      </a>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>

    <nav class="d-tab-bar" aria-label="Filter leads by stage">
      <?php
      $tabDefs = ['' => 'All (' . array_sum($statusCounts) . ')'];
      foreach (['new' => 'New', 'contacted' => 'Contacted', 'test_drive' => 'Test Drive',
                'negotiation' => 'Negotiation', 'closed' => 'Closed', 'lost' => 'Lost'] as $val => $label) {
          $tabDefs[$val] = $label . ' (' . $statusCounts[$val] . ')';
      }
      foreach ($tabDefs as $val => $label):
        $active = $filterStatus === $val;
      ?>
      <a href="<?= htmlspecialchars($listUrl(['status' => $val, 'id' => null])) ?>"
         class="d-tab <?= $active ? 'd-tab--active' : '' ?>" <?= $active ? 'aria-current="page"' : '' ?>>
        <?= $label ?>
      </a>
      <?php endforeach; ?>
    </nav>

    <form method="GET" action="/app/exec/leads" class="crm-filters">
      <input type="hidden" name="status" value="<?= htmlspecialchars($filterStatus) ?>">
      <?php if ($view): ?><input type="hidden" name="view" value="<?= htmlspecialchars($view) ?>"><?php endif; ?>
      <label class="sr-only" for="leadSearch">Search leads</label>
      <input class="finput" id="leadSearch" name="q" placeholder="Search buyer, phone or vehicle…"
             value="<?= htmlspecialchars($search) ?>">
      <button class="btn btn-ghost btn-sm" type="submit">Search</button>
      <?php if ($search): ?>
      <a href="<?= htmlspecialchars($listUrl(['q' => '', 'id' => null])) ?>" class="btn btn-ghost btn-sm">Clear</a>
      <?php endif; ?>
    </form>

    <?php if (empty($leads)): ?>
    <div class="empty">
      <span class="empty-icon"><i class="fa-solid fa-inbox" aria-hidden="true"></i></span>
      <?= ($filterStatus || $view || $search) ? 'No leads match your filters.'
          : ($crmReady ? 'No leads assigned to you yet.' : 'No leads yet on your listings.') ?>
    </div>
    <?php else: ?>
    <div class="d-roster-wrap">
      <table class="d-roster">
        <thead>
          <tr>
            <th>Buyer</th>
            <th class="d-hide-sm">Vehicle</th>
            <th class="d-hide-sm">Broker</th>
            <th>Intent</th>
            <th>Status</th>
            <th class="d-hide-sm">Date</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($leads as $lead):
          $isSelected = $detailId === (int) $lead['id'];
        ?>
        <tr class="d-roster__row <?= $isSelected ? 'd-roster__row--selected' : '' ?>" tabindex="0"
            data-href="<?= htmlspecialchars($listUrl(['id' => (int) $lead['id']])) ?>">
          <td>
            <div class="d-lead-buyer-name"><?= $lead['buyer_name'] !== null ? htmlspecialchars($lead['buyer_name']) : '<span class="crm-muted">Details removed (POPIA)</span>' ?></div>
            <div class="d-lead-buyer-phone"><?= htmlspecialchars((string) $lead['buyer_phone']) ?></div>
            <?= $crmReady ? sdCrmRowFlags($lead, $untouchedHours) : '' ?>
          </td>
          <td class="d-hide-sm crm-cell-car"><?= htmlspecialchars("{$lead['year']} {$lead['make']} {$lead['model']}") ?></td>
          <td class="d-hide-sm crm-cell-muted"><?= htmlspecialchars($lead['desk_name'] ?? $lead['broker_email'] ?? 'SalesDesk (no broker)') ?></td>
          <td><?= sdLeadIntentBadge($lead['buyer_intent']) ?></td>
          <td><?= sdLeadStatusPill($lead['status']) ?></td>
          <td class="d-hide-sm crm-cell-age"><?= sdLeadAge($lead['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>

  <!-- ── LEAD DETAIL PANEL ────────────────────────────────────── -->
  <?php if ($detailLead): ?>
  <div class="d-detail-panel crm-panel" id="detailPanel">
    <div class="d-detail-card">

      <div class="d-detail-card__head">
        <div class="crm-head-main">
          <div class="d-detail-card__head-name"><?= $detailLead['buyer_name'] !== null ? htmlspecialchars($detailLead['buyer_name']) : 'Buyer details removed' ?></div>
          <div class="crm-panel__badges">
            <?= sdLeadIntentBadge($detailLead['buyer_intent']) ?>
            <?= sdLeadStatusPill($detailLead['status']) ?>
            <?php if ($crmReady && sdCrmIsUntouched($detailLead, $untouchedHours)): ?>
            <span class="crm-flag crm-flag--untouched"><i class="fa-solid fa-bell" aria-hidden="true"></i> Untouched</span>
            <?php elseif ($crmReady && sdCrmIsStale($detailLead)): ?>
            <span class="crm-flag crm-flag--stale">Stale</span>
            <?php endif; ?>
          </div>
        </div>
        <a href="<?= htmlspecialchars($listUrl(['id' => null])) ?>" class="d-detail-card__close" aria-label="Close lead">
          <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </a>
      </div>

      <div class="d-detail-card__body">

        <?php require __DIR__ . '/../../views/partials/crm/contact.php'; ?>

        <?php if ($detailLead['commission_id']): ?>
        <div class="d-detail-section">
          <div class="d-commission-block">
            <span class="d-commission-block__label">Commission</span>
            <div class="d-commission-block__status">Status: <?= htmlspecialchars($detailLead['commission_status']) ?></div>
          </div>
        </div>
        <?php endif; ?>

        <?php if (!in_array($detailLead['status'], ['closed', 'lost'], true)): ?>
        <form method="POST" action="<?= htmlspecialchars($crmPostUrl) ?>" class="d-detail-section">
          <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
          <input type="hidden" name="action" value="update_status">
          <input type="hidden" name="lead_id" value="<?= (int) $detailLead['id'] ?>">
          <span class="d-detail-section__label">Pipeline stage</span>
          <div class="d-stage-list">
            <?php foreach ([['new', 'New'], ['contacted', 'Contacted'], ['test_drive', 'Test Drive'], ['negotiation', 'Negotiation']] as [$sv, $sl]):
              $isCurrent = $detailLead['status'] === $sv;
            ?>
            <label class="d-stage-label <?= $isCurrent ? 'd-stage-label--active' : '' ?>">
              <input type="radio" name="new_status" value="<?= $sv ?>" <?= $isCurrent ? 'checked' : '' ?>>
              <span class="d-stage-label__text"><?= $sl ?></span>
              <?php if ($isCurrent): ?><span class="d-stage-label__current">CURRENT</span><?php endif; ?>
            </label>
            <?php endforeach; ?>
          </div>
          <div class="fgroup">
            <?php if ($crmReady): ?>
            <label class="flabel" for="stageNote">Note with this change <span class="flabel-opt">(optional, internal)</span></label>
            <textarea class="finput" id="stageNote" name="dealer_notes" rows="2" maxlength="<?= SD_CRM_BODY_MAX ?>"
                      placeholder="e.g. Booked a test drive for Saturday"></textarea>
            <?php else: ?>
            <label class="flabel" for="exec_notes">Notes <span class="flabel-opt">(internal)</span></label>
            <textarea class="finput" id="exec_notes" name="dealer_notes" rows="3" maxlength="500"
                      placeholder="Call notes, test drive feedback…"><?= htmlspecialchars($detailLead['dealer_notes'] ?? '') ?></textarea>
            <?php endif; ?>
          </div>
          <div class="alert alert-info">
            <i class="fa-solid fa-circle-info alert-icon" aria-hidden="true"></i>
            Closing a deal or marking it lost is done by the dealership.
          </div>
          <button class="btn btn-primary btn-full" type="submit">Update stage</button>
        </form>
        <?php elseif (!$crmReady): ?>
        <div class="crm-terminal">
          <?= sdLeadStatusPill($detailLead['status']) ?>
          <?php if ($detailLead['dealer_notes']): ?>
          <div class="crm-terminal__notes"><?= htmlspecialchars($detailLead['dealer_notes']) ?></div>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($crmReady) { require __DIR__ . '/../../views/partials/crm/lead-panel.php'; } ?>

        <div class="d-detail-section">
          <span class="d-detail-section__label">Vehicle</span>
          <div class="crm-vehicle__title"><?= htmlspecialchars("{$detailLead['year']} {$detailLead['make']} {$detailLead['model']}") ?></div>
          <div class="crm-vehicle__price">R <?= number_format($detailLead['price'], 0) ?></div>
        </div>

        <div class="d-detail-section">
          <div class="d-attribution">
            <div class="d-attribution__label"><i class="fa-solid fa-lock" aria-hidden="true"></i> Attribution (locked)</div>
            <div class="d-attribution__content">
              <strong>Broker:</strong>
              <?= htmlspecialchars(trim(($detailLead['broker_first'] ?? '') . ' ' . ($detailLead['broker_last'] ?? '')) ?: ($detailLead['broker_email'] ?? 'None: came in through SalesDesk directly')) ?>
              <br><strong>Desk:</strong> <?= htmlspecialchars($detailLead['desk_name'] ?? '—') ?>
              <br><strong>Attributed:</strong> <?= date('d M Y H:i', strtotime($detailLead['attributed_at'])) ?>
            </div>
          </div>
        </div>

      </div><!-- /d-detail-card__body -->
    </div>
  </div>
  <?php endif; // detailLead ?>

</div><!-- /d-split-layout -->

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
