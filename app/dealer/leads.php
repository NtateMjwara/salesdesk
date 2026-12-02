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
                    require_once __DIR__ . '/../../includes/car_listing.php';   // 0032: commission locked on the lead
                    $carStmt = $pdo->prepare("
                        SELECT c.price, c.commission_type, c.commission_value,
                               " . sdLeadCommissionSql('l', 'c') . ",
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
                        // 0032: the commission and price locked on the lead when the buyer enquired
                        // (falls back to the car for leads from before 0032).
                        $gross      = sdCommissionGross($carData['comm_type'], $carData['comm_value'], $carData['comm_price']);
                        // 4a: network bonus locked in on the lead, part of the commission
                        $bonus      = $isPlatformSale ? 0.0 : sdBonusAmount($carData['network_bonus_type'], $carData['network_bonus_value'], $carData['comm_price']);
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
            c.uploaded_by_exec_id,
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
if ($crmReady) {
    $segItems['all'] = ['label' => 'All', 'href' => $listUrl(['view' => '', 'id' => null]), 'count' => $totalLeads];
    foreach (['unassigned' => ['Unassigned', false], 'untouched' => ['Untouched', true], 'overdue' => ['Overdue follow-ups', true], 'stale' => ['Gone quiet', false]] as $k => [$label, $alert]) {
        $segItems[$k] = ['label' => $label, 'href' => $listUrl(['view' => $k, 'id' => null]), 'count' => $worklist[$k] ?? 0, 'alert' => $alert && ($worklist[$k] ?? 0) > 0];
    }
    if ($ws['mode'] === 'principal') {
        $segItems['mine'] = ['label' => 'Mine', 'href' => $listUrl(['view' => 'mine', 'id' => null]), 'count' => $worklist['mine'] ?? 0];
    }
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
    $emptyHtml = sdUiEmpty('No leads yet', 'Leads land here as soon as a buyer enquires about one of your cars. Cars with photos and a commission get more brokers sharing them.',
        [['See your cars', '/app/dealer/inventory']], 'fa-solid fa-inbox');
} elseif ($hasFilter) {
    $emptyHtml = sdUiEmpty('Nothing matches these filters', 'Try fewer filters, or search by phone number.',
        [['Clear filters', $listUrl(['status' => '', 'q' => '', 'assignee' => '', 'id' => null]), 'secondary']], 'fa-solid fa-magnifying-glass', 'no-results');
} else {
    $emptyHtml = match ($view) {
        'untouched'  => sdUiEmpty('Every lead has been contacted', 'Nothing is waiting for a first call or message.', [], 'fa-solid fa-check', 'done'),
        'overdue'    => sdUiEmpty('No overdue follow-ups', 'Every follow-up is on time.', [], 'fa-solid fa-check', 'done'),
        'stale'      => sdUiEmpty('Nothing has gone quiet', 'Every open lead has had something logged in the last few days.', [], 'fa-solid fa-check', 'done'),
        'unassigned' => sdUiEmpty('Every open lead has someone on it', '', [], 'fa-solid fa-check', 'done'),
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
