<?php
/**
 * SalesDesk — how a lead ends, and the one moment of sale (decided by Sfiso, 7 Dec 2026;
 * docs/audits/2026-12-roles-alignment.md, sections A and D2).
 *
 *   - sdLeadSetStage(): every stage change on a lead, from the dealer's Leads page, the exec's Leads page, the Cars
 *     page's "Who bought it?" and the car-sold list. Closing runs the commission flow (moved here from
 *     app/dealer/leads.php unchanged), then takes the car off SalesDesk and closes the car's other open leads.
 *     A closed or lost lead can't be moved again (the principal's Dispute is the only way back from closed).
 *   - Closing a deal takes the car off SalesDesk (A1). Its other open leads are marked lost, "The car was sold to
 *     another buyer", so their brokers see the outcome (A3).
 *   - A car marked sold by hand with open leads asks who bought it (A2, app/dealer/inventory.php). A car an importer
 *     marks sold leaves its open leads on the dealer's "Car sold" list, and the dealership is told once
 *     (sdSaleSoldCarNotices(), run by the CRM alerts job).
 *   - A sales exec asks the dealership to close a lead as sold or lost (D2, needs 0057): the dealership is told and the
 *     lead shows in "Ready to close". Closing stays with the dealership.
 *
 * Mutating functions return [bool $ok, string $message].
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/crm.php';
require_once __DIR__ . '/car_listing.php';
require_once __DIR__ . '/money_controls.php';
require_once __DIR__ . '/principal_controls.php';

/** The lost reason given to a car's other leads when it sells (also in SD_LEAD_LOST_REASONS, so brokers see it). */
const SD_LEAD_LOST_SOLD_OTHER = 'Car sold to another buyer';

/** True once 0057 has added close requests and broker questions. */
function sdLeadOutcomesReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('leads', 'close_request') && sdSchemaHasTables('lead_queries');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** A dealer-portal link for one of getDealerContacts()'s people: admins open the workspace first (D1). */
function sdDealerContactLink(array $contact, int $dealerId, string $path): string
{
    require_once __DIR__ . '/dealer_context.php';
    return !empty($contact['is_admin']) ? sdWorkspaceLink($dealerId, $path) : $path;
}

/** Where a person opens a lead: the exec, dealer or broker Leads page, by their role (admins: through the workspace). */
function sdLeadLinkFor(int $userId, int $leadId, int $dealerId = 0): string
{
    static $roles = [];
    if (!isset($roles[$userId])) {
        $st = Database::getInstance()->prepare("SELECT role FROM users WHERE id = ?");
        $st->execute([$userId]);
        $roles[$userId] = (string) $st->fetchColumn();
    }
    return match ($roles[$userId]) {
        'sales_exec' => '/app/exec/leads?id=' . $leadId,
        'broker'     => '/app/broker/leads?id=' . $leadId,
        'admin'      => $dealerId ? sdDealerContactLink(['is_admin' => true], $dealerId, '/app/dealer/leads?id=' . $leadId) : '/app/admin/workspace',
        default      => '/app/dealer/leads?id=' . $leadId,   // principals
    };
}

/**
 * Move a lead to a stage. Checks the lead belongs to the dealership (and, for an exec, is assigned to them).
 *
 * @param array $opt  notes (string), lost_reason (string), cancel_tasks (bool), dealer_name (string),
 *                    exec_id (int: a sales exec is making the change; pre-close stages only, own leads only),
 *                    because_lead_id (int: system: the car sold through that lead), quiet (bool: no flash-style
 *                    message needed, no notifications to the assignee)
 * @return array{0:bool, 1:string}
 */
function sdLeadSetStage(int $leadId, int $dealerId, string $newStatus, array $opt = []): array
{
    $pdo      = Database::getInstance();
    $crmReady = sdCrmReady();
    $actorId  = (int) ($_SESSION['user_id'] ?? 0);
    $execId   = (int) ($opt['exec_id'] ?? 0);

    $sel = "SELECT l.id, l.dealer_id, l.status, l.car_id, l.broker_id" . ($crmReady ? ', l.assigned_user_id, l.first_contact_at, l.buyer_name' : '')
         . " FROM leads l JOIN cars c ON c.id = l.car_id WHERE l.id = ? AND l.dealer_id = ?";
    $params = [$leadId, $dealerId];
    if ($execId) {
        if ($crmReady) {
            $sel .= ' AND l.assigned_user_id = ?';
            $params[] = $actorId;
        } else {
            $sel .= ' AND c.uploaded_by_exec_id = ?';
            $params[] = $execId;
        }
    }
    $st = $pdo->prepare($sel);
    $st->execute($params);
    $lead = $st->fetch();
    if (!$lead) {
        return [false, $execId ? 'That lead isn’t assigned to you any more.' : 'That lead isn’t available.'];
    }

    $allowed = $execId ? SD_LEAD_OPEN_STATUSES : SD_LEAD_STATUSES;
    if (!in_array($newStatus, $allowed, true)) {
        return [false, $execId ? 'Closing a deal or marking it lost is done by the dealership.' : 'Choose a stage.'];
    }
    if ($newStatus === $lead['status']) {
        return [true, 'No change.'];
    }
    // A5: a closed or lost lead stays that way. Undoing a sale is the principal's Dispute (sdDisputeDeal()).
    if (!in_array($lead['status'], SD_LEAD_OPEN_STATUSES, true)) {
        return [false, $lead['status'] === 'closed'
            ? 'This deal is already closed. If it shouldn’t be, the principal can dispute it.'
            : 'This lead was marked lost, so its stage can’t change.'];
    }

    $notes      = mb_substr(trim((string) ($opt['notes'] ?? '')), 0, SD_CRM_BODY_MAX);
    $lostReason = mb_substr(trim((string) ($opt['lost_reason'] ?? '')), 0, 100);
    $from       = (string) $lead['status'];

    $pdo->prepare("
        UPDATE leads
        SET status = ?, dealer_notes = COALESCE(NULLIF(?, ''), dealer_notes),
            status_updated_at = NOW(), updated_at = NOW()
        WHERE id = ? AND status = ?
    ")->execute([$newStatus, $crmReady ? null : ($notes ?: null), $leadId, $from]);
    if (sdLeadOutcomesReady()) {   // D2: any stage change answers an exec's request to close
        $pdo->prepare("UPDATE leads SET close_request = NULL, close_requested_at = NULL, close_requested_by = NULL WHERE id = ?")
            ->execute([$leadId]);
    }

    // 0027: the note lives on the timeline (where the POPIA scrub can clear it), so the append-only audit log only
    // records that there was one.
    $after = $crmReady ? ['status' => $newStatus, 'has_note' => $notes !== ''] : ['status' => $newStatus, 'notes' => $notes ?: null];
    if ($execId) {
        $after['updated_by_exec'] = $execId;
    }
    if (!empty($opt['because_lead_id'])) {
        $after['car_sold_through_lead'] = (int) $opt['because_lead_id'];
    }
    writeAuditLog('lead.status_changed', 'lead', $leadId, ['status' => $from], $after);

    if ($crmReady) {
        $meta = ['from' => $from, 'to' => $newStatus]
              + ($newStatus === 'lost' && $lostReason !== '' ? ['lost_reason' => $lostReason] : [])
              + (!empty($opt['because_lead_id']) ? ['because_lead_id' => (int) $opt['because_lead_id']] : []);
        sdCrmInsertActivity($lead, 'status_change', $notes ?: null, null, $meta);
        if ($from === 'new' && $newStatus !== 'lost') {
            $pdo->prepare("UPDATE leads SET first_contact_at = COALESCE(first_contact_at, NOW()) WHERE id = ?")->execute([$leadId]);
        }
        if (in_array($newStatus, ['closed', 'lost'], true) && !empty($opt['cancel_tasks'])) {
            sdCrmCancelOpenTasks($lead);
        }
    } elseif ($newStatus === 'lost' && $lostReason !== '') {
        $pdo->prepare("UPDATE leads SET dealer_notes = ?, updated_at = NOW() WHERE id = ?")->execute([$lostReason, $leadId]);
    }

    $msg = 'Lead updated to ' . str_replace('_', ' ', $newStatus) . '.';
    if ($newStatus === 'closed') {
        $msg = sdLeadCloseDeal($leadId, $dealerId, (string) ($opt['dealer_name'] ?? ''), $actorId) ?? 'Lead status updated to closed.';
        // A1 + A3: the car comes off SalesDesk and its other buyers' leads end.
        [$soldNow, $others] = sdSaleCarSold((int) $lead['car_id'], $dealerId, $leadId);
        if ($soldNow) {
            $msg .= ' The car is off SalesDesk now.';
        }
        if ($others) {
            $msg .= " {$others} other lead" . ($others === 1 ? '' : 's') . ' on this car ' . ($others === 1 ? 'was' : 'were') . ' marked lost (sold to another buyer).';
        }
    }

    // Tell whoever works the lead, unless they made the change (or this is part of another lead's sale).
    if (empty($opt['quiet'])) {
        $workerId = null;
        if ($crmReady) {
            $workerId = $lead['assigned_user_id'] !== null && (int) $lead['assigned_user_id'] !== $actorId ? (int) $lead['assigned_user_id'] : null;
        } else {
            $w = $pdo->prepare("SELECT se.user_id FROM sales_executives se JOIN cars c ON c.uploaded_by_exec_id = se.id
                                WHERE c.id = ? AND se.dealer_id = ? AND se.verification_status = 'verified'");
            $w->execute([(int) $lead['car_id'], $dealerId]);
            $workerId = ($v = $w->fetchColumn()) && (int) $v !== $actorId ? (int) $v : null;
        }
        if ($workerId) {
            $label = ['new' => 'New', 'contacted' => 'Contacted', 'test_drive' => 'Test drive', 'negotiation' => 'Negotiating',
                      'closed' => 'Closed (sold)', 'lost' => 'Lost'][$newStatus];
            sdNotify($workerId, 'lead_status_changed', 'Lead moved to ' . $label,
                'The dealership moved one of your leads to ' . $label . '.',
                ['lead_id' => $leadId, 'link' => sdLeadLinkFor($workerId, $leadId, $dealerId)]);
        }
    }
    return [true, $msg];
}

/**
 * The commission flow when a lead closes (moved from app/dealer/leads.php, 7 Dec 2026; behaviour unchanged except:
 * the deal-closed email goes to the exec working the lead, the broker is told about a paid-listing sale, and every
 * notification links to the lead). Returns the message for the person, or null when no commission applies.
 */
function sdLeadCloseDeal(int $leadId, int $dealerId, string $dealerName, int $actorId): ?string
{
    require_once __DIR__ . '/vip_network.php';   // 4a: network bonus
    $pdo = Database::getInstance();
    $crmReady = sdCrmReady();
    $pushCol  = sdSchemaHas('leads', 'push_id') ? 'l.push_id,' : 'NULL AS push_id,';
    $carStmt  = $pdo->prepare("
        SELECT c.price, c.commission_type, c.commission_value,
               " . sdLeadCommissionSql('l', 'c') . ",
               c.make, c.model, c.year, c.uploaded_by_exec_id,
               l.broker_id, l.salesdesk_id, l.organization_id, {$pushCol}
               " . ($crmReady ? 'l.assigned_user_id,' : 'NULL AS assigned_user_id,') . "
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
    if (!$carData) {
        return null;
    }
    if ($dealerName === '') {
        $dn = $pdo->prepare("SELECT company_name FROM dealers WHERE id = ?");
        $dn->execute([$dealerId]);
        $dealerName = (string) $dn->fetchColumn();
    }
    $carTitle = "{$carData['year']} {$carData['make']} {$carData['model']}";

    // Platform sale (no broker): the dealer still pays the full commission. The row keeps the usual fee/net split
    // (the DB requires net > 0), but with no broker the net is never paid out (transitionCommissionStatus), so
    // SalesDesk keeps it all.
    $isPlatformSale = $carData['broker_id'] === null;
    $feePercent = getPlatformConfigInt('platform_fee_percent', 10);
    // 0032: the commission and price locked on the lead when the buyer enquired.
    $gross = sdCommissionGross($carData['comm_type'], $carData['comm_value'], $carData['comm_price']);
    // 4a: network bonus locked in on the lead, part of the commission.
    $bonus = $isPlatformSale ? 0.0 : sdBonusAmount($carData['network_bonus_type'], $carData['network_bonus_value'], $carData['comm_price']);
    $gross = round($gross + $bonus, 2);
    $fee   = round($gross * $feePercent / 100, 2);
    $net   = round($gross - $fee, 2);

    if (!($gross > 0 && $net > 0)) {
        // A4: a paid-listing car earns no commission, but its broker still hears that it sold through their desk.
        if (!$isPlatformSale) {
            sdNotify((int) $carData['broker_id'], 'deal_closed', 'Sold through your desk — ' . $carTitle,
                !empty($carData['push_id'])
                    ? 'The ' . $carTitle . ' sold through your desk. It was a paid listing, so there’s no commission on it: the dealership paid you the listing fee.'
                    : 'The ' . $carTitle . ' sold through your desk. There was no commission on it.',
                ['lead_id' => $leadId, 'link' => '/app/broker/leads?id=' . $leadId]);
        }
        return null;
    }

    $existsCheck = $pdo->prepare("SELECT id FROM commissions WHERE lead_id = ?");
    $existsCheck->execute([$leadId]);
    if ($existsCheck->fetch()) {
        return null;
    }

    $commUuid = generateUuidV4();
    // 0016: record who closed the deal (four-eyes on payouts).
    [$closedBy, $closedVia] = sdCurrentCloser();
    if (sdMoneySchemaReady()) {
        $pdo->prepare("
            INSERT INTO commissions
                (uuid, lead_id, broker_id, organization_id, dealer_id, closed_by_user_id, closed_via,
                 gross_amount, platform_fee, net_amount, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW(), NOW())
        ")->execute([$commUuid, $leadId, $carData['broker_id'], $carData['organization_id'], $dealerId,
                     $closedBy ?: null, $closedVia, $gross, $fee, $net]);
    } else {
        $pdo->prepare("
            INSERT INTO commissions
                (uuid, lead_id, broker_id, organization_id, dealer_id, gross_amount, platform_fee, net_amount, status, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW(), NOW())
        ")->execute([$commUuid, $leadId, $carData['broker_id'], $carData['organization_id'], $dealerId, $gross, $fee, $net]);
    }
    $commId = (int) $pdo->lastInsertId();
    if ($bonus > 0) {
        $pdo->prepare("UPDATE commissions SET network_bonus = ? WHERE id = ?")->execute([$bonus, $commId]);
    }
    writeAuditLog('commission.created', 'commission', $commId, null,
        ['status' => 'pending', 'gross' => $gross, 'network_bonus' => $bonus, 'net' => $net,
         'closed_by' => $closedBy, 'closed_via' => $closedVia]);

    // 0017: SalesDesk staff closed a deal on a principal's dealership → the principal confirms it before any invoice
    // goes out or money moves.
    $needsConfirm = sdDealNeedsConfirmation($dealerId, $closedVia);
    if ($needsConfirm) {
        $pdo->prepare("UPDATE commissions SET dealer_confirmation = 'pending' WHERE id = ?")->execute([$commId]);
        $principalId = (int) sdDealerPrincipalId($dealerId);
        sdNotify($principalId, 'deal_confirmation', 'Please confirm a sale — ' . $carTitle,
            'SalesDesk marked this lead as sold while helping run your dealership. Nothing is invoiced until you confirm.',
            ['lead_id' => $leadId, 'commission_id' => $commId, 'link' => '/app/dealer/leads?id=' . $leadId]);
        $pEmail = $pdo->prepare("SELECT email FROM users WHERE id = ?");
        $pEmail->execute([$principalId]);
        sendDealConfirmationRequest((string) $pEmail->fetchColumn(), $dealerName, $carTitle, $gross, $leadId);
    }

    if (!$isPlatformSale) {
        sdNotify((int) $carData['broker_id'], 'deal_closed', 'Deal closed — commission pending',
            "Your lead on {$carTitle} has been closed.",
            ['lead_id' => $leadId, 'commission_id' => $commId, 'link' => '/app/broker/leads?id=' . $leadId]);
    }

    // The invoice goes to the dealership's contacts: the principal, or (0015) for an admin-run dealership its active
    // managing admins, not simply whoever clicked "closed".
    $invoiceTo = array_column(getDealerContacts($dealerId), 'email');
    if (!$invoiceTo) {
        $de = $pdo->prepare("SELECT email FROM users WHERE id = ?");
        $de->execute([$actorId]);
        $invoiceTo = [(string) $de->fetchColumn()];
    }
    $li = $pdo->prepare("
        SELECT l.uuid, l.buyer_name, l.buyer_email,
               c.make AS car_make, c.model AS car_model, c.year AS car_year, c.price AS car_price
        FROM leads l JOIN cars c ON c.id = l.car_id WHERE l.id = ?
    ");
    $li->execute([$leadId]);
    $invoiceLead = $li->fetch();
    if (!$needsConfirm) {   // 0079: money already on the dealership's account pays the invoice
        require_once __DIR__ . '/account_payments.php';
        sdAccountApplyDealer($dealerId, $actorId);
    }
    foreach ($needsConfirm ? [] : array_unique(array_filter($invoiceTo)) as $dealerEmail) {   // 0017: held back until confirmed
        sendDealerCommissionInvoice(
            ['email' => $dealerEmail, 'company_name' => $dealerName],
            $invoiceLead,
            ['id' => $commId, 'gross_amount' => $gross, 'network_bonus' => $bonus,
             'platform_fee' => $fee, 'net_amount' => $net, 'is_platform' => $isPlatformSale]
        );
    }

    // The broker's email: lighter than the invoice, no banking details (the broker isn't the payee).
    if (!$isPlatformSale) {
        sendDealClosedEmail(
            $carData['broker_email'] ?? '',
            trim(($carData['broker_first'] ?? '') . ' ' . ($carData['broker_last'] ?? '')),
            'broker',
            ['buyer_name' => $invoiceLead['buyer_name'] ?? '', 'car_make' => $carData['make'],
             'car_model' => $carData['model'], 'car_year' => $carData['year'], 'net_amount' => $net]
        );
    }

    // B5: the exec working the lead hears about the sale (before 0027: the verified exec who listed the car), and only
    // while they work at this dealership.
    $exec = sdLeadDealExec($leadId, $dealerId, $crmReady ? ($carData['assigned_user_id'] !== null ? (int) $carData['assigned_user_id'] : null) : null,
        $crmReady ? null : ($carData['uploaded_by_exec_id'] !== null ? (int) $carData['uploaded_by_exec_id'] : null));
    if ($exec && (int) $exec['user_id'] !== $actorId) {
        sendDealClosedEmail($exec['email'], $exec['first_name'] ?? '', 'sales_exec',
            ['buyer_name' => $invoiceLead['buyer_name'] ?? '', 'car_make' => $carData['make'],
             'car_model' => $carData['model'], 'car_year' => $carData['year']]);   // no commission figure for execs
    }

    return $isPlatformSale
        ? 'Deal closed. It came in through SalesDesk with no broker, so a commission invoice of R ' . number_format($gross, 0) . ' goes to your dealership.'
        : 'Deal closed. Commission of R ' . number_format($net, 0) . ' created for the broker.';
}

/**
 * The verified, active sales exec of this dealership who works a lead: the assignee (once 0027 has run), or the exec
 * who listed the car. Null when that person isn't an exec here (a principal, someone who left, another dealership).
 *
 * @return array{user_id:int, email:string, first_name:?string}|null
 */
function sdLeadDealExec(int $leadId, int $dealerId, ?int $assigneeUserId, ?int $uploaderExecId): ?array
{
    if ($assigneeUserId === null && $uploaderExecId === null) {
        return null;
    }
    $st = Database::getInstance()->prepare("
        SELECT u.id AS user_id, u.email, p.first_name
        FROM sales_executives se
        JOIN users u ON u.id = se.user_id AND u.status = 'active'
        LEFT JOIN profiles p ON p.user_id = u.id
        WHERE se.dealer_id = ? AND se.verification_status = 'verified'
          AND " . ($assigneeUserId !== null ? 'se.user_id = ?' : 'se.id = ?') . "
        LIMIT 1
    ");
    $st->execute([$dealerId, $assigneeUserId ?? $uploaderExecId]);
    $r = $st->fetch();
    return $r ? ['user_id' => (int) $r['user_id'], 'email' => (string) $r['email'], 'first_name' => $r['first_name']] : null;
}

// ── The car sells ────────────────────────────────────────────

/**
 * A1 + A3: a lead on this car closed, so the car comes off SalesDesk and its other open leads end as
 * "Car sold to another buyer". $soldLeadId null = the car sold to someone who isn't one of its leads.
 *
 * @return array{0:bool, 1:int} whether the car was marked sold just now, and how many other leads were marked lost
 */
function sdSaleCarSold(int $carId, int $dealerId, ?int $soldLeadId): array
{
    $pdo = Database::getInstance();
    $up  = $pdo->prepare("UPDATE cars SET status = 'sold', sold_at = NOW(), updated_at = NOW()
                          WHERE id = ? AND dealer_id = ? AND status IN ('active', 'paused')");
    $up->execute([$carId, $dealerId]);
    $soldNow = $up->rowCount() === 1;
    if ($soldNow) {
        writeAuditLog('car.status_changed', 'car', $carId, null,
            ['status' => 'sold', 'via' => $soldLeadId ? 'lead_closed' : 'sold_elsewhere', 'lead_id' => $soldLeadId]);
    }
    return [$soldNow, sdSaleLoseOtherLeads($carId, $dealerId, $soldLeadId)];
}

/** A3: the car's open leads (except the one that bought it) are marked lost; their brokers are told. Returns how many. */
function sdSaleLoseOtherLeads(int $carId, int $dealerId, ?int $soldLeadId): int
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT l.id, l.broker_id, c.year, c.make, c.model FROM leads l JOIN cars c ON c.id = l.car_id
                          WHERE l.car_id = ? AND l.dealer_id = ? AND l.status IN ('new', 'contacted', 'test_drive', 'negotiation')
                            AND l.id <> ?");
    $st->execute([$carId, $dealerId, (int) $soldLeadId]);
    $n = 0;
    foreach ($st->fetchAll() as $o) {
        [$ok] = sdLeadSetStage((int) $o['id'], $dealerId, 'lost', [
            'lost_reason' => SD_LEAD_LOST_SOLD_OTHER, 'cancel_tasks' => true, 'quiet' => true,
            'because_lead_id' => (int) $soldLeadId,
        ]);
        if (!$ok) {
            continue;
        }
        $n++;
        if ($o['broker_id']) {
            $car = trim("{$o['year']} {$o['make']} {$o['model']}");
            sdNotify((int) $o['broker_id'], 'lead_lost', 'The ' . $car . ' has sold',
                'The ' . $car . ' was sold to another buyer, so your lead on it has ended. The car is off your desk.',
                ['lead_id' => (int) $o['id'], 'link' => '/app/broker/leads?id=' . (int) $o['id']]);
        }
    }
    return $n;
}

/**
 * The principal disputed a sale (sdDisputeDeal() put the lead back in negotiation): undo what the sale did. The car
 * comes back paused (the dealership resumes it from Cars if it's still for sale) and the leads it closed as
 * "sold to another buyer" go back to the stage they were at.
 */
function sdSaleUndo(int $leadId, int $dealerId): void
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT car_id FROM leads WHERE id = ? AND dealer_id = ?");
    $st->execute([$leadId, $dealerId]);
    $carId = (int) $st->fetchColumn();
    if (!$carId) {
        return;
    }
    $closed = $pdo->prepare("SELECT COUNT(*) FROM leads WHERE car_id = ? AND status = 'closed'");
    $closed->execute([$carId]);
    if ((int) $closed->fetchColumn() === 0) {
        $up = $pdo->prepare("UPDATE cars SET status = 'paused', sold_at = NULL, updated_at = NOW() WHERE id = ? AND dealer_id = ? AND status = 'sold'");
        $up->execute([$carId, $dealerId]);
        if ($up->rowCount()) {
            writeAuditLog('car.status_changed', 'car', $carId, ['status' => 'sold'], ['status' => 'paused', 'via' => 'deal_disputed', 'lead_id' => $leadId]);
        }
    }
    if (!sdCrmReady()) {
        return;
    }
    // The leads this sale ended: their last stage change says so (meta.because_lead_id).
    $acts = $pdo->prepare("
        SELECT a.lead_id, a.meta FROM lead_activities a
        JOIN leads l ON l.id = a.lead_id AND l.status = 'lost'
        WHERE a.dealer_id = ? AND a.type = 'status_change' AND l.car_id = ?
          AND a.id = (SELECT MAX(a2.id) FROM lead_activities a2 WHERE a2.lead_id = a.lead_id AND a2.type = 'status_change')
    ");
    $acts->execute([$dealerId, $carId]);
    foreach ($acts->fetchAll() as $a) {
        $m = json_decode((string) $a['meta'], true) ?: [];
        if ((int) ($m['because_lead_id'] ?? 0) !== $leadId || !in_array($m['from'] ?? '', SD_LEAD_OPEN_STATUSES, true)) {
            continue;
        }
        $lid = (int) $a['lead_id'];
        $pdo->prepare("UPDATE leads SET status = ?, status_updated_at = NOW(), updated_at = NOW() WHERE id = ? AND status = 'lost'")
            ->execute([$m['from'], $lid]);
        writeAuditLog('lead.status_changed', 'lead', $lid, ['status' => 'lost'], ['status' => $m['from'], 'via' => 'sale_disputed', 'lead_id' => $leadId]);
        sdCrmInsertActivity(['id' => $lid, 'dealer_id' => $dealerId], 'status_change', null, null,
            ['from' => 'lost', 'to' => $m['from'], 'reopened_because' => 'sale_disputed']);
    }
}

/** Open leads on a car, for "Who bought it?" when it's marked sold by hand. */
function sdSaleOpenLeads(int $carId, int $dealerId): array
{
    $st = Database::getInstance()->prepare("
        SELECT l.id, l.buyer_name, l.status, l.created_at, sd.display_name AS desk_name
        FROM leads l LEFT JOIN salesdesks sd ON sd.id = l.salesdesk_id
        WHERE l.car_id = ? AND l.dealer_id = ? AND l.status IN ('new', 'contacted', 'test_drive', 'negotiation')
        ORDER BY FIELD(l.status, 'negotiation', 'test_drive', 'contacted', 'new'), l.created_at DESC
    ");
    $st->execute([$carId, $dealerId]);
    return $st->fetchAll();
}

/**
 * A2: the dealership said what happened to a car marked sold by hand. $leadId = the lead that bought it (closed with
 * the commission flow); 0 = someone who isn't one of these buyers (the car is sold, its leads are marked lost).
 */
function sdSaleRecordOutcome(int $carId, int $dealerId, int $leadId, string $dealerName): array
{
    $car = Database::getInstance()->prepare("SELECT status FROM cars WHERE id = ? AND dealer_id = ?");
    $car->execute([$carId, $dealerId]);
    $status = $car->fetchColumn();
    if (!in_array($status, ['active', 'paused', 'sold'], true)) {
        return [false, 'That car isn’t available.'];
    }
    if ($leadId > 0) {
        $chk = Database::getInstance()->prepare("SELECT id FROM leads WHERE id = ? AND car_id = ? AND dealer_id = ?");
        $chk->execute([$leadId, $carId, $dealerId]);
        if (!$chk->fetch()) {
            return [false, 'That lead isn’t on this car.'];
        }
        return sdLeadSetStage($leadId, $dealerId, 'closed', ['cancel_tasks' => true, 'dealer_name' => $dealerName]);
    }
    [$soldNow, $others] = sdSaleCarSold($carId, $dealerId, null);
    return [true, ($soldNow || $status === 'sold' ? 'Marked as sold. The car has come off SalesDesk.' : 'Saved.')
        . ($others ? " {$others} lead" . ($others === 1 ? '' : 's') . ' on it ' . ($others === 1 ? 'was' : 'were') . ' marked lost.' : '')];
}

/** SQL (alias l, with cars c joined) for an open lead on a car that has sold: the "Car sold" list. */
function sdSaleSoldCarWhere(): string
{
    return "l.status IN ('new', 'contacted', 'test_drive', 'negotiation') AND c.status = 'sold'";
}

/**
 * A2 for cars an importer (or a CSV re-import) marked sold: tell the dealership once per car that its open leads need
 * an outcome. Run by the CRM alerts job. Returns log lines.
 */
function sdSaleSoldCarNotices(): array
{
    if (!sdCrmReady()) {
        return [];
    }
    $pdo  = Database::getInstance();
    $rows = $pdo->query("
        SELECT c.id AS car_id, c.dealer_id, c.year, c.make, c.model, COUNT(*) AS n, MIN(l.id) AS first_lead
        FROM leads l JOIN cars c ON c.id = l.car_id
        WHERE " . sdSaleSoldCarWhere() . "
          AND c.sold_at >= NOW() - INTERVAL 14 DAY   -- older sales still show on the list, without a flood of notices on day one
          AND NOT EXISTS (SELECT 1 FROM lead_activities a WHERE a.lead_id = l.id AND a.type = 'system' AND a.outcome = 'car_sold_notice')
        GROUP BY c.id, c.dealer_id, c.year, c.make, c.model
        LIMIT 200
    ")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $car = trim("{$r['year']} {$r['make']} {$r['model']}");
        $ids = $pdo->prepare("SELECT l.id FROM leads l JOIN cars c ON c.id = l.car_id WHERE l.car_id = ? AND " . sdSaleSoldCarWhere());
        $ids->execute([(int) $r['car_id']]);
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $lid) {
            $pdo->prepare("INSERT INTO lead_activities (lead_id, dealer_id, type, outcome, meta, created_at) VALUES (?, ?, 'system', 'car_sold_notice', NULL, NOW())")
                ->execute([(int) $lid, (int) $r['dealer_id']]);
        }
        $n = (int) $r['n'];
        foreach (getLeadContacts((int) $r['dealer_id']) as $ct) {   // D4: the SalesDesk team on a dealership SalesDesk runs
            sdNotify($ct['user_id'], 'car_sold_leads', 'The ' . $car . ' has sold: who bought it?',
                "It came off SalesDesk with {$n} open lead" . ($n === 1 ? '' : 's') . '. Close the one that bought it, or mark them lost, so the brokers see the outcome.',
                ['dealer_id' => (int) $r['dealer_id'], 'link' => sdDealerContactLink($ct, (int) $r['dealer_id'], '/app/dealer/leads?view=car_sold')]);
        }
        $out[] = "car {$r['car_id']}: {$n} open lead(s), dealership told";
    }
    return $out;
}

// ── An exec asks the dealership to close (D2, needs 0057) ────

/** @return array{0:bool,1:string} */
function sdLeadRequestClose(int $leadId, int $dealerId, int $execUserId, string $kind, string $note): array
{
    if (!sdLeadOutcomesReady()) {
        return [false, 'This needs the latest database update.'];
    }
    if (!in_array($kind, ['sold', 'lost'], true)) {
        return [false, 'Choose sold or lost.'];
    }
    $lead = sdCrmLeadInScope($leadId, $dealerId, $execUserId);
    if (!$lead) {
        return [false, 'That lead isn’t assigned to you any more.'];
    }
    if (!in_array($lead['status'], SD_LEAD_OPEN_STATUSES, true)) {
        return [false, 'This lead is already ' . ($lead['status'] === 'closed' ? 'closed' : 'lost') . '.'];
    }
    $note = mb_substr(trim($note), 0, SD_CRM_BODY_MAX);
    $pdo  = Database::getInstance();
    $pdo->prepare("UPDATE leads SET close_request = ?, close_requested_at = NOW(), close_requested_by = ? WHERE id = ?")
        ->execute([$kind, $execUserId, $leadId]);
    sdCrmInsertActivity($lead, 'system', $note !== '' ? $note : null, $kind === 'sold' ? 'close_requested_sold' : 'close_requested_lost');
    writeAuditLog('lead.close_requested', 'lead', $leadId, null, ['request' => $kind, 'has_note' => $note !== '']);

    $who = sdCrmUserNames([$execUserId])[$execUserId] ?? 'Your sales exec';
    $car = Database::getInstance()->prepare("SELECT CONCAT_WS(' ', c.year, c.make, c.model) FROM leads l JOIN cars c ON c.id = l.car_id WHERE l.id = ?");
    $car->execute([$leadId]);
    $title = (string) $car->fetchColumn();
    foreach (getLeadContacts($dealerId) as $ct) {
        sdNotify($ct['user_id'], 'lead_close_request', ($kind === 'sold' ? 'Ready to close: ' : 'Close as lost: ') . $title,
            $who . ($kind === 'sold' ? ' says this buyer bought the car. Close the deal to raise the commission.' : ' says this buyer won’t buy. Mark the lead lost.'),
            ['lead_id' => $leadId, 'link' => sdDealerContactLink($ct, $dealerId, '/app/dealer/leads?id=' . $leadId)]);
    }
    return [true, $kind === 'sold' ? 'Sent. The dealership will close the deal.' : 'Sent. The dealership will mark it lost.'];
}

/** Withdraw an exec's own request to close. */
function sdLeadCancelCloseRequest(int $leadId, int $dealerId, int $execUserId): array
{
    if (!sdLeadOutcomesReady() || !($lead = sdCrmLeadInScope($leadId, $dealerId, $execUserId))) {
        return [false, 'That lead isn’t assigned to you any more.'];
    }
    Database::getInstance()->prepare("UPDATE leads SET close_request = NULL, close_requested_at = NULL, close_requested_by = NULL WHERE id = ?")
        ->execute([$leadId]);
    sdCrmInsertActivity($lead, 'system', null, 'close_request_withdrawn');
    return [true, 'Request withdrawn.'];
}
