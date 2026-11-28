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
require_once '../../includes/csrf.php';
require_once '../../includes/mailer.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/crm.php';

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

    if ($leadId > 0) {
        $leadCheck = $pdo->prepare("SELECT id, dealer_id, status, car_id, broker_id"
            . ($crmReady ? ', assigned_user_id' : '') . " FROM leads WHERE id = ? AND dealer_id = ?");
        $leadCheck->execute([$leadId, $dealerId]);
        $leadRow = $leadCheck->fetch();

        if ($leadRow && $action === 'update_status') {
            $validStatuses = ['new','contacted','test_drive','negotiation','closed','lost'];
            $newStatus     = $_POST['new_status'] ?? '';
            $notes         = mb_substr(trim($_POST['dealer_notes'] ?? ''), 0, SD_CRM_BODY_MAX);
            $lostReason    = mb_substr(trim($_POST['lost_reason'] ?? ''), 0, 100);

            if (in_array($newStatus, $validStatuses, true) && $newStatus !== $leadRow['status']) {
                $pdo->prepare("
                    UPDATE leads
                    SET status = ?, dealer_notes = COALESCE(NULLIF(?, ''), dealer_notes),
                        status_updated_at = NOW(), updated_at = NOW()
                    WHERE id = ?
                ")->execute([$newStatus, $crmReady ? null : ($notes ?: null), $leadId]);

                // 0027: the note lives on the timeline (where the POPIA scrub can clear it), so the
                // append-only audit log only records that there was one.
                writeAuditLog('lead.status_changed', 'lead', $leadId,
                    ['status' => $leadRow['status']],
                    $crmReady ? ['status' => $newStatus, 'has_note' => $notes !== '']
                              : ['status' => $newStatus, 'notes' => $notes ?: null]);

                // 0027: the change goes on the timeline; the old notes box is read-only.
                if ($crmReady) {
                    sdCrmRecordStatusChange($leadRow, $leadRow['status'], $newStatus, $notes ?: null,
                        $newStatus === 'lost' && $lostReason ? $lostReason : null);
                    if (in_array($newStatus, ['closed', 'lost'], true) && !empty($_POST['cancel_tasks'])) {
                        sdCrmCancelOpenTasks($leadRow);
                    }
                }

                // On close -- create commission record (d5)
                if ($newStatus === 'closed') {
                    // Get car + commission info, including broker contact
                    // details so we can email them on close (D-03 follow-up).
                    require_once __DIR__ . '/../../includes/vip_network.php';   // 4a
                    $carStmt = $pdo->prepare("
                        SELECT c.price, c.commission_type, c.commission_value,
                               c.make, c.model, c.year, c.uploaded_by_exec_id,
                               l.broker_id, l.salesdesk_id, l.organization_id,
                               " . (sdVipReady() ? 'l.network_bonus_type, l.network_bonus_value,' : 'NULL AS network_bonus_type, NULL AS network_bonus_value,') . "
                               bu.email      AS broker_email,
                               bp.first_name AS broker_first,
                               bp.last_name  AS broker_last
                        FROM leads l
                        JOIN cars c        ON c.id = l.car_id
                        LEFT JOIN users bu ON bu.id = l.broker_id
                        LEFT JOIN profiles bp ON bp.user_id = l.broker_id
                        WHERE l.id = ?
                    ");
                    $carStmt->execute([$leadId]);
                    $carData = $carStmt->fetch();

                    if ($carData) {
                        // Platform sale (no broker): the dealer still pays the full
                        // commission. The row keeps the usual fee/net split (the DB
                        // requires net > 0), but with no broker the net is never paid
                        // out (transitionCommissionStatus), so SalesDesk keeps it all.
                        $isPlatformSale = $carData['broker_id'] === null;
                        $feePercent = getPlatformConfigInt('platform_fee_percent', 10);
                        $gross      = $carData['commission_type'] === 'fixed'
                            ? (float) $carData['commission_value']
                            : round($carData['price'] * $carData['commission_value'] / 100, 2);
                        // 4a: network bonus locked in on the lead, part of the commission
                        $bonus      = $isPlatformSale ? 0.0 : sdBonusAmount($carData['network_bonus_type'], $carData['network_bonus_value'], $carData['price']);
                        $gross      = round($gross + $bonus, 2);
                        $fee        = round($gross * $feePercent / 100, 2);
                        $net        = round($gross - $fee, 2);

                        if ($gross > 0 && $net > 0) {
                            // Check if commission already exists
                            $existsCheck = $pdo->prepare("SELECT id FROM commissions WHERE lead_id = ?");
                            $existsCheck->execute([$leadId]);
                            if (!$existsCheck->fetch()) {
                                $commUuid = generateUuidV4();
                                // 0016: record who closed the deal (four-eyes on payouts)
                                [$closedBy, $closedVia] = sdCurrentCloser();
                                if (sdMoneySchemaReady()) {
                                    $pdo->prepare("
                                        INSERT INTO commissions
                                            (uuid, lead_id, broker_id, organization_id, dealer_id,
                                             closed_by_user_id, closed_via,
                                             gross_amount, platform_fee, net_amount, status, created_at, updated_at)
                                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW(), NOW())
                                    ")->execute([
                                        $commUuid, $leadId,
                                        $carData['broker_id'], $carData['organization_id'], $dealerId,
                                        $closedBy ?: null, $closedVia,
                                        $gross, $fee, $net
                                    ]);
                                } else {
                                    $pdo->prepare("
                                        INSERT INTO commissions
                                            (uuid, lead_id, broker_id, organization_id, dealer_id,
                                             gross_amount, platform_fee, net_amount, status, created_at, updated_at)
                                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW(), NOW())
                                    ")->execute([
                                        $commUuid, $leadId,
                                        $carData['broker_id'], $carData['organization_id'], $dealerId,
                                        $gross, $fee, $net
                                    ]);
                                }

                                $commId = (int) $pdo->lastInsertId();
                                if ($bonus > 0) {
                                    $pdo->prepare("UPDATE commissions SET network_bonus = ? WHERE id = ?")->execute([$bonus, $commId]);
                                }
                                writeAuditLog('commission.created', 'commission', $commId, null,
                                    ['status' => 'pending', 'gross' => $gross, 'network_bonus' => $bonus, 'net' => $net,
                                     'closed_by' => $closedBy, 'closed_via' => $closedVia]);

                                // 0017: SalesDesk staff closed a deal on a principal's
                                // dealership → the principal confirms it before any
                                // invoice goes out or money moves.
                                $needsConfirm = sdDealNeedsConfirmation($dealerId, $closedVia);
                                if ($needsConfirm) {
                                    $pdo->prepare("UPDATE commissions SET dealer_confirmation = 'pending' WHERE id = ?")
                                        ->execute([$commId]);
                                    $principalId = sdDealerPrincipalId($dealerId);
                                    $carTitle    = "{$carData['year']} {$carData['make']} {$carData['model']}";
                                    sdNotify((int) $principalId, 'deal_confirmation', 'Please confirm a sale — ' . $carTitle,
                                        'SalesDesk marked this lead as sold while helping run your dealership. Nothing is invoiced until you confirm.',
                                        ['lead_id' => $leadId, 'commission_id' => $commId]);
                                    $pEmail = $pdo->prepare("SELECT email FROM users WHERE id = ?");
                                    $pEmail->execute([(int) $principalId]);
                                    sendDealConfirmationRequest((string) $pEmail->fetchColumn(), $dealer['company_name'], $carTitle, $gross, $leadId);
                                }

                                // Notify broker (in-app)
                                if (!$isPlatformSale) {
                                    $pdo->prepare("
                                        INSERT INTO notifications (user_id, type, title, body, meta, created_at)
                                        VALUES (?, 'deal_closed', ?, ?, ?, NOW())
                                    ")->execute([
                                        $carData['broker_id'],
                                        'Deal closed — commission pending',
                                        "Your lead on {$carData['year']} {$carData['make']} {$carData['model']} has been closed.",
                                        json_encode(['lead_id' => $leadId, 'commission_id' => $commId]),
                                    ]);
                                }

                                // Send invoice to the dealership's contacts: the
                                // principal, or (0015) for an admin-run dealership
                                // its active managing admins — not simply whoever
                                // clicked "closed".
                                $invoiceTo = array_column(getDealerContacts($dealerId), 'email');
                                if (!$invoiceTo) {
                                    $dealerEmailStmt = $pdo->prepare("SELECT email FROM users WHERE id = ?");
                                    $dealerEmailStmt->execute([$userId]);
                                    $invoiceTo = [(string) $dealerEmailStmt->fetchColumn()];
                                }

                                $leadForInvoice = $pdo->prepare("
                                    SELECT l.uuid, l.buyer_name, l.buyer_email,
                                           c.make AS car_make, c.model AS car_model,
                                           c.year AS car_year, c.price AS car_price
                                    FROM leads l JOIN cars c ON c.id = l.car_id WHERE l.id = ?
                                ");
                                $leadForInvoice->execute([$leadId]);
                                $invoiceLead = $leadForInvoice->fetch();

                                // 0017: held back until the principal confirms (see above).
                                foreach ($needsConfirm ? [] : array_unique(array_filter($invoiceTo)) as $dealerEmail) {
                                    sendDealerCommissionInvoice(
                                        ['email' => $dealerEmail, 'company_name' => $dealer['company_name']],
                                        $invoiceLead,
                                        ['id' => $commId, 'gross_amount' => $gross, 'network_bonus' => $bonus,
                                         'platform_fee' => $fee, 'net_amount' => $net, 'is_platform' => $isPlatformSale]
                                    );
                                }

                                // Email broker -- was in-app only until now.
                                // Lighter-weight than the dealer invoice: no banking
                                // details, since the broker is not the invoice payee.
                                if (!$isPlatformSale) sendDealClosedEmail(
                                    $carData['broker_email'] ?? '',
                                    trim(($carData['broker_first'] ?? '') . ' ' . ($carData['broker_last'] ?? '')),
                                    'broker',
                                    [
                                        'buyer_name' => $invoiceLead['buyer_name'] ?? '',
                                        'car_make'   => $carData['make'],
                                        'car_model'  => $carData['model'],
                                        'car_year'   => $carData['year'],
                                        'net_amount' => $net,
                                    ]
                                );

                                // Email sales exec -- only if the car was uploaded by a
                                // verified exec. Scoped inside the commission-creation
                                // block so it only fires on a successful close, not on
                                // a duplicate commission attempt.
                                if (!empty($carData['uploaded_by_exec_id'])) {
                                    $execEmailStmt = $pdo->prepare("
                                        SELECT eu.email AS exec_email, ep.first_name AS exec_first
                                        FROM sales_executives se
                                        JOIN users eu ON eu.id = se.user_id
                                        LEFT JOIN profiles ep ON ep.user_id = se.user_id
                                        WHERE se.id = ? AND se.verification_status = 'verified'
                                        LIMIT 1
                                    ");
                                    $execEmailStmt->execute([$carData['uploaded_by_exec_id']]);
                                    $execContact = $execEmailStmt->fetch();

                                    if ($execContact && !empty($execContact['exec_email'])) {
                                        sendDealClosedEmail(
                                            $execContact['exec_email'],
                                            $execContact['exec_first'] ?? '',
                                            'sales_exec',
                                            [
                                                'buyer_name' => $invoiceLead['buyer_name'] ?? '',
                                                'car_make'   => $carData['make'],
                                                'car_model'  => $carData['model'],
                                                'car_year'   => $carData['year'],
                                                // net_amount intentionally omitted for exec:
                                                // sendDealClosedEmail() only renders the
                                                // commission figure when roleLabel === 'broker'.
                                            ]
                                        );
                                    }
                                }

                                $_SESSION['flash_ok'] = $isPlatformSale
                                    ? "Deal closed. It came in through SalesDesk with no broker, so a commission invoice of R " . number_format($gross, 0) . " goes to your dealership."
                                    : "Deal closed. Commission of R " . number_format($net, 0) . " created for the broker.";
                            }
                        }
                    }
                } elseif ($newStatus === 'lost' && $lostReason && !$crmReady) {
                    $pdo->prepare("
                        UPDATE leads SET dealer_notes = ?, updated_at = NOW() WHERE id = ?
                    ")->execute([$lostReason, $leadId]);
                }

                if (!isset($_SESSION['flash_ok'])) {
                    $_SESSION['flash_ok'] = "Lead status updated to " . str_replace('_', ' ', $newStatus) . ".";
                }

                // In-app notification to exec on every status change
                // (separate from the close-specific email above).
                // 0027: to whoever works the lead, unless they made the change.
                if ($crmReady) {
                    $execUser = $leadRow['assigned_user_id'] && (int) $leadRow['assigned_user_id'] !== $userId
                        ? ['user_id' => (int) $leadRow['assigned_user_id']] : false;
                } else {
                    $execNotifStmt = $pdo->prepare("
                        SELECT se.user_id FROM sales_executives se
                        JOIN cars c ON c.uploaded_by_exec_id = se.id
                        JOIN leads l ON l.car_id = c.id
                        WHERE l.id = ? AND se.verification_status = 'verified'
                    ");
                    $execNotifStmt->execute([$leadId]);
                    $execUser = $execNotifStmt->fetch();
                }
                if ($execUser) {
                    $pdo->prepare("
                        INSERT INTO notifications (user_id, type, title, body, meta, created_at)
                        VALUES (?, 'lead_status_changed', ?, ?, ?, NOW())
                    ")->execute([
                        $execUser['user_id'],
                        'Lead status updated',
                        "A lead on your listing was updated to: " . str_replace('_', ' ', $newStatus),
                        json_encode(['lead_id' => $leadId]),
                    ]);
                }
            }
        }
    }
    redirect('/app/dealer/leads' . ($leadId > 0 ? '?id=' . $leadId : ''));
}

// Filter state
$filterStatus   = in_array($_GET['status'] ?? '', SD_LEAD_STATUSES, true) ? $_GET['status'] : '';
$view           = $crmReady && in_array($_GET['view'] ?? '', ['unassigned', 'untouched', 'stale', 'overdue', 'mine'], true) ? $_GET['view'] : '';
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
$wc = implode(' AND ', $where);

$leadsStmt = $pdo->prepare("
    SELECT
        l.id, l.uuid, l.buyer_name, l.buyer_phone, l.buyer_email,
        l.buyer_intent, l.status, l.created_at, l.status_updated_at,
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
            c.uploaded_by_exec_id,
            u.email AS broker_email,
            p.first_name AS broker_first, p.last_name AS broker_last,
            sd.display_name AS desk_name, sd.slug AS desk_slug,
            o.name AS org_name,
            cm.id AS commission_id, cm.status AS commission_status,
            cm.gross_amount, cm.net_amount,
            " . (sdPhase3Ready() ? "cm.dealer_confirmation" : "'not_required' AS dealer_confirmation") . ",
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

$pageTitle      = 'Leads';
$pageStyles     = ['/assets/css/crm.css'];
$pageScripts    = ['/assets/js/crm.js'];

ob_start();
?>

<div class="d-split-layout">

  <!-- LEADS LIST PANEL -->
  <div class="d-split-layout__main">

    <div class="dash-header">
      <div class="dash-header__text">
        <h1 class="page-header__title">Lead <em>pipeline</em></h1>
      </div>
    </div>

    <?php if ($crmReady): ?>
    <!-- 0027: work lists -->
    <nav class="d-tab-bar crm-worklist" aria-label="Work lists">
      <?php
      $views = [
        'unassigned' => ['Unassigned',        false],
        'untouched'  => ['Untouched',         true],
        'overdue'    => ['Overdue follow-ups', true],
        'stale'      => ['Stale',             false],
      ];
      if ($ws['mode'] === 'principal') {
          $views['mine'] = ['Mine', false];
      }
      foreach ($views as $key => [$label, $alert]):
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

    <!-- Status filter tabs -->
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

    <!-- Search -->
    <form method="GET" action="/app/dealer/leads" class="crm-filters">
      <input type="hidden" name="status" value="<?= htmlspecialchars($filterStatus) ?>">
      <?php if ($view): ?><input type="hidden" name="view" value="<?= htmlspecialchars($view) ?>"><?php endif; ?>
      <label class="sr-only" for="leadSearch">Search leads</label>
      <input class="finput" id="leadSearch" name="q" placeholder="Search buyer, phone, make, model&hellip;"
             value="<?= htmlspecialchars($search) ?>">
      <?php if ($crmReady && $assignees): ?>
      <label class="sr-only" for="leadAssignee">Working the lead</label>
      <select class="finput crm-filters__assignee" id="leadAssignee" name="assignee">
        <option value="">Anyone</option>
        <?php foreach ($assignees as $a): ?>
        <option value="<?= (int) $a['user_id'] ?>" <?= $assigneeFilter === $a['user_id'] ? 'selected' : '' ?>><?= htmlspecialchars($a['name']) ?></option>
        <?php endforeach; ?>
      </select>
      <?php endif; ?>
      <button class="btn btn-ghost btn-sm" type="submit">Search</button>
      <?php if ($search || $assigneeFilter): ?>
      <a href="<?= htmlspecialchars($listUrl(['q' => '', 'assignee' => '', 'id' => null])) ?>" class="btn btn-ghost btn-sm">Clear</a>
      <?php endif; ?>
    </form>

    <!-- Leads table -->
    <?php if (empty($leads)): ?>
    <div class="empty">
      <span class="empty-icon"><i class="fa-solid fa-inbox" aria-hidden="true"></i></span>
      No leads match your filters.
    </div>
    <?php else: ?>
    <div class="d-roster-wrap">
      <table class="d-roster">
        <thead>
          <tr>
            <th>Buyer</th>
            <th class="d-hide-sm">Vehicle</th>
            <th class="d-hide-sm">Broker</th>
            <?php if ($crmReady): ?><th class="d-hide-sm">Working it</th><?php endif; ?>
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
          <?php if ($crmReady): ?>
          <td class="d-hide-sm crm-cell-muted">
            <?php if ($lead['assigned_user_id']): ?>
            <?= htmlspecialchars($lead['assignee_name'] ?: ($assignees[(int) $lead['assigned_user_id']]['name'] ?? '—')) ?>
            <?php elseif (in_array($lead['status'], SD_LEAD_OPEN_STATUSES, true)): ?>
            <span class="crm-unassigned">Unassigned</span>
            <?php else: ?>—<?php endif; ?>
          </td>
          <?php endif; ?>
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

  <!-- LEAD DETAIL PANEL -->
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

        <!-- Commission status (if deal closed) -->
        <?php if ($detailLead['commission_id']): ?>
        <div class="d-detail-section">
          <div class="d-commission-block">
            <span class="d-commission-block__label">Commission</span>
            <div class="d-commission-block__amount">R <?= number_format($detailLead['net_amount'], 0) ?> net</div>
            <div class="d-commission-block__status">Status: <?= htmlspecialchars($detailLead['commission_status']) ?></div>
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
                <button class="btn btn-primary btn-sm" type="submit">Confirm sale</button>
              </form>
              <form method="POST" action="<?= htmlspecialchars($crmPostUrl) ?>" class="lead-confirm__form lead-confirm__dispute">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="action" value="dispute_deal">
                <input type="hidden" name="lead_id" value="<?= (int) $detailLead['id'] ?>">
                <input type="hidden" name="commission_id" value="<?= (int) $detailLead['commission_id'] ?>">
                <label class="sr-only" for="disputeReason">Why isn't this right?</label>
                <input class="finput" id="disputeReason" name="reason" maxlength="255" required placeholder="Not sold — what happened?">
                <button class="btn btn-ghost btn-sm" type="submit">Dispute</button>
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

        <!-- Pipeline stage -->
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
            <label class="flabel" for="dealer_notes">Notes <span class="flabel-opt">(internal &mdash; not shown to broker or buyer)</span></label>
            <textarea class="finput" id="dealer_notes" name="dealer_notes" rows="3" maxlength="500"
                      placeholder="Call notes, test drive feedback&hellip;"><?= htmlspecialchars($detailLead['dealer_notes'] ?? '') ?></textarea>
            <?php endif; ?>
          </div>
          <div class="crm-stage-actions">
            <button class="btn btn-primary btn-sm" type="submit">Update stage</button>
            <button class="btn btn-success btn-sm" type="button" data-modal-open="closeModal">
              <i class="fa-solid fa-check" aria-hidden="true"></i> Close deal
            </button>
          </div>
          <button class="btn btn-ghost btn-sm crm-lost-btn" type="button" data-modal-open="lostModal">Mark as lost</button>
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

        <!-- Vehicle -->
        <div class="d-detail-section">
          <span class="d-detail-section__label">Vehicle</span>
          <div class="crm-vehicle__title"><?= htmlspecialchars("{$detailLead['year']} {$detailLead['make']} {$detailLead['model']}") ?></div>
          <div class="crm-vehicle__price">R <?= number_format($detailLead['price'], 0) ?></div>
        </div>

        <!-- Attribution: locked/immutable per architecture rule -->
        <div class="d-detail-section">
          <div class="d-attribution">
            <div class="d-attribution__label"><i class="fa-solid fa-lock" aria-hidden="true"></i> Attribution (locked)</div>
            <div class="d-attribution__content">
              <strong>Broker:</strong>
              <?= htmlspecialchars(trim(($detailLead['broker_first'] ?? '') . ' ' . ($detailLead['broker_last'] ?? '')) ?: ($detailLead['broker_email'] ?? 'None: came in through SalesDesk directly')) ?>
              <br><strong>Desk:</strong> <?= htmlspecialchars($detailLead['desk_name'] ?? '—') ?>
              <?php if ($detailLead['org_name']): ?>
              <br><strong>Org:</strong> <?= htmlspecialchars($detailLead['org_name']) ?>
              <?php endif; ?>
              <?php if ($detailLead['exec_first'] ?? false): ?>
              <br><strong>Listed by:</strong> <?= htmlspecialchars(trim($detailLead['exec_first'] . ' ' . $detailLead['exec_last'])) ?> (exec)
              <?php endif; ?>
              <br><strong>Attributed:</strong> <?= date('d M Y H:i', strtotime($detailLead['attributed_at'])) ?>
            </div>
          </div>
        </div>

      </div><!-- /d-detail-card__body -->
    </div>
  </div>

  <?php if (!in_array($detailLead['status'], ['closed', 'lost'], true)): ?>
  <!-- Close Deal Modal -->
  <div class="modal-bg" id="closeModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="closeModalTitle">
      <div class="modal-title crm-modal-title--success" id="closeModalTitle">
        <i class="fa-solid fa-check-circle" aria-hidden="true"></i> Close this deal
      </div>
      <?php
        require_once __DIR__ . '/../../includes/vip_network.php';   // 4a
        $isPlatformLead = $detailLead['broker_id'] === null;
        $feeP  = getPlatformConfigInt('platform_fee_percent', 10);
        $gross = $detailLead['commission_type'] === 'fixed'
          ? (float) $detailLead['commission_value']
          : round($detailLead['price'] * $detailLead['commission_value'] / 100, 2);
        $nBonus = $isPlatformLead ? 0.0 : sdBonusAmount($detailLead['network_bonus_type'] ?? null, $detailLead['network_bonus_value'] ?? 0, $detailLead['price']);
        $gross  = round($gross + $nBonus, 2);
        $fee   = round($gross * $feeP / 100, 2);
        $net   = round($gross - $fee, 2);
      ?>
      <?php if ($isPlatformLead): ?>
      <p class="modal-sub">
        This buyer came in through SalesDesk directly, with no broker. Closing it sends your dealership a commission
        invoice for the full commission, payable to SalesDesk.
      </p>
      <div class="crm-close-sum">
        <div class="crm-close-sum__total"><span>Commission (platform sale)</span><span>R <?= number_format($gross, 0) ?></span></div>
      </div>
      <?php else: ?>
      <p class="modal-sub">
        Closing this lead will generate a commission invoice for
        <strong><?= htmlspecialchars(trim(($detailLead['broker_first'] ?? '') . ' ' . ($detailLead['broker_last'] ?? '')) ?: $detailLead['broker_email']) ?></strong>
        and notify them by email.
      </p>
      <div class="crm-close-sum">
        <div class="crm-close-sum__line"><span>Gross commission</span><span>R <?= number_format($gross, 0) ?></span></div>
        <?php if ($nBonus > 0): /* 4a */ ?>
        <div class="dl-bonus-line">
          <span>incl. network bonus (<?= htmlspecialchars(sdBonusText($detailLead['network_bonus_type'], $detailLead['network_bonus_value'])) ?>)</span>
          <span>R <?= number_format($nBonus, 0) ?></span>
        </div>
        <?php endif; ?>
        <div class="crm-close-sum__line crm-close-sum__line--fee"><span>Platform fee (<?= $feeP ?>%)</span><span>- R <?= number_format($fee, 0) ?></span></div>
        <div class="crm-close-sum__total"><span>Net to broker</span><span>R <?= number_format($net, 0) ?></span></div>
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
        <div class="modal-actions">
          <button type="button" class="btn btn-ghost" data-modal-close>Cancel</button>
          <button type="submit" class="btn btn-success"><i class="fa-solid fa-check" aria-hidden="true"></i> Confirm &amp; close deal</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Lost Modal -->
  <div class="modal-bg" id="lostModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="lostModalTitle">
      <div class="modal-title" id="lostModalTitle">Mark lead as lost</div>
      <p class="modal-sub">What was the reason this deal didn't go through?</p>
      <form method="POST" action="<?= htmlspecialchars($crmPostUrl) ?>">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="update_status">
        <input type="hidden" name="lead_id" value="<?= (int) $detailLead['id'] ?>">
        <input type="hidden" name="new_status" value="lost">
        <div class="fgroup">
          <label class="flabel" for="lostReason">Reason</label>
          <select class="finput" id="lostReason" name="lost_reason">
            <?php foreach (SD_LEAD_LOST_REASONS as $reasonValue => $reasonLabel): ?>
            <option value="<?= htmlspecialchars($reasonValue) ?>"><?= htmlspecialchars($reasonLabel) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php if ($crmReady && $openTasks > 0): ?>
        <label class="crm-check"><input type="checkbox" name="cancel_tasks" value="1" checked>
          Cancel the <?= $openTasks ?> open follow-up<?= $openTasks === 1 ? '' : 's' ?></label>
        <?php endif; ?>
        <div class="modal-actions">
          <button type="button" class="btn btn-ghost" data-modal-close>Cancel</button>
          <button type="submit" class="btn btn-danger">Mark as lost</button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <?php endif; // detailLead ?>

</div><!-- /d-split-layout -->

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
