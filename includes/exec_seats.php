<?php
/**
 * SalesDesk — Sales exec seats per dealer plan (new pricing, phase 2, 0052).
 * Spec: docs/decisions/pricing-model.md §Dealer plans, §Exec seats on downgrade.
 *
 *   Free 1 exec, Pro 15, Elite 30: the plan setting max_execs (Admin → Plans, or a custom limit per business).
 *   A seat is a verified exec. Until the new pricing is live, seats are unlimited, as today.
 *
 *   - Approving, reinstating or placing an exec needs a free seat (sdExecSeatGuard()).
 *   - When a dealership has more verified execs than seats (a downgrade, or a lower custom limit), the most recently
 *     added execs are suspended first (last in, first out). They keep their account and history; their open leads go
 *     back to Unassigned, where the dealer principal hands them out. Since 0057 (roles audit, B3) their cars at the
 *     dealership come off SalesDesk too, and come back with them.
 *   - When seats free up (an upgrade), execs suspended for want of a seat come back in joining order.
 *   - An exec a person suspended by hand is never restored automatically.
 *
 *   Runs after every plan or limit change (sdPlanChangedRecheck()) and in the daily billing job.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/entitlements.php';
require_once __DIR__ . '/pricing_model.php';

const SD_EXEC_SEAT_REASON = 'Your dealership’s plan has no free exec seat.';

function sdExecSeatsReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('sales_executives', 'seat_suspended_at');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The dealership's business account, or null. */
function sdExecSeatsOrgId(int $dealerId): ?int
{
    $st = Database::getInstance()->prepare("SELECT organization_id FROM dealers WHERE id = ?");
    $st->execute([$dealerId]);
    $v = $st->fetchColumn();
    return $v ? (int) $v : null;
}

/** Exec seats for a dealership. null = unlimited (always, until the new pricing is live). */
function sdExecSeats(int $dealerId): ?int
{
    if (!sdNewPricingLive() || !sdPlansReady()) {
        return null;
    }
    $orgId = sdExecSeatsOrgId($dealerId);
    if ($orgId === null) {
        $free = sdDefaultPlan('organization');
        return $free ? sdPlanLimit($free, 'max_execs') : null;
    }
    return entitlement('organization', $orgId, 'max_execs');
}

/** Verified execs at a dealership (the seats in use). */
function sdExecSeatsUsed(int $dealerId): int
{
    $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM sales_executives WHERE dealer_id = ? AND verification_status = 'verified'");
    $st->execute([$dealerId]);
    return (int) $st->fetchColumn();
}

/** @return array{seats: ?int, used: int, live: bool} for the Team page. */
function sdExecSeatsSummary(int $dealerId): array
{
    return ['seats' => sdExecSeats($dealerId), 'used' => sdExecSeatsUsed($dealerId), 'live' => sdNewPricingLive()];
}

/**
 * Can one more exec be verified at this dealership? null = yes, otherwise the reason.
 * $execId: the exec being approved or reinstated (already verified execs don't need a new seat).
 */
function sdExecSeatGuard(int $dealerId, int $execId = 0): ?string
{
    $seats = sdExecSeats($dealerId);
    if ($seats === null) {
        return null;
    }
    if ($execId > 0) {
        $st = Database::getInstance()->prepare("SELECT verification_status FROM sales_executives WHERE id = ?");
        $st->execute([$execId]);
        if ($st->fetchColumn() === 'verified') {
            return null;
        }
    }
    if (sdExecSeatsUsed($dealerId) < $seats) {
        return null;
    }
    return match (true) {
        $seats === 0 => 'This dealership’s plan has no sales exec seats.',
        $seats === 1 => 'This dealership’s plan has one sales exec seat, and it’s in use. Move to a bigger plan, or suspend the exec, to make room.',
        default      => 'All ' . $seats . ' sales exec seats are in use on this dealership’s plan. Move to a bigger plan, or suspend an exec, to make room.',
    };
}

/** An exec was approved or reinstated by a person: they no longer wait for a seat. */
function sdExecSeatClear(int $execId): void
{
    if (!sdExecSeatsReady()) {
        return;
    }
    Database::getInstance()->prepare("UPDATE sales_executives SET seat_suspended_at = NULL WHERE id = ?")->execute([$execId]);
}

/**
 * Bring a business's dealerships in line with their exec seats: suspend the newest execs over the limit, or restore
 * execs who were suspended for want of a seat (oldest first) when there's room.
 *
 * @return array{suspended: int, restored: int}
 */
function sdExecSeatsRecheck(int $orgId): array
{
    $out = ['suspended' => 0, 'restored' => 0];
    if (!sdExecSeatsReady() || $orgId <= 0) {
        return $out;
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT id, user_id, company_name FROM dealers WHERE organization_id = ?");
    $st->execute([$orgId]);
    foreach ($st->fetchAll() as $d) {
        $r = sdExecSeatsRecheckDealer((int) $d['id'], $d['user_id'] ? (int) $d['user_id'] : null, (string) $d['company_name'], $orgId);
        $out['suspended'] += $r['suspended'];
        $out['restored']  += $r['restored'];
    }
    return $out;
}

/** @return array{suspended: int, restored: int} */
function sdExecSeatsRecheckDealer(int $dealerId, ?int $principalId, string $dealerName, ?int $orgId): array
{
    $out   = ['suspended' => 0, 'restored' => 0];
    $pdo   = Database::getInstance();
    $seats = sdExecSeats($dealerId);
    $used  = sdExecSeatsUsed($dealerId);

    if ($seats !== null && $used > $seats) {
        // Last in, first out: the most recently added verified execs go first.
        $st = $pdo->prepare("
            SELECT se.id, se.user_id FROM sales_executives se
            WHERE se.dealer_id = ? AND se.verification_status = 'verified'
            ORDER BY se.created_at DESC, se.id DESC LIMIT " . (int) ($used - $seats)
        );
        $st->execute([$dealerId]);
        require_once __DIR__ . '/crm.php';
        require_once __DIR__ . '/principal_controls.php';
        foreach ($st->fetchAll() as $x) {
            $up = $pdo->prepare("UPDATE sales_executives SET verification_status = 'suspended', seat_suspended_at = NOW(),
                                        rejection_reason = ?, updated_at = NOW()
                                 WHERE id = ? AND verification_status = 'verified'");
            $up->execute([SD_EXEC_SEAT_REASON, (int) $x['id']]);
            if ($up->rowCount() !== 1) {
                continue;
            }
            $released = sdCrmReleaseExecLeads((int) $x['user_id']);
            require_once __DIR__ . '/exec_lifecycle.php';
            $stopped = sdExecStopCars((int) $x['id'], $dealerId, null);   // 0057 audit (B3): one rule for every exec exit
            writeAuditLog('sales_executive.seat_suspended', 'sales_executive', (int) $x['id'], ['verification_status' => 'verified'],
                ['verification_status' => 'suspended', 'seats' => $seats, 'leads_unassigned' => $released,
                 'cars_paused' => $stopped['paused'], 'listings_ended' => $stopped['ended']], null);
            sdNotify((int) $x['user_id'], 'exec_seat', 'Your access to ' . $dealerName . ' is paused',
                'The dealership’s plan has fewer sales exec seats, so your access is paused and your cars are off SalesDesk for now. '
                . 'Your account and history are kept; you’ll be back, with your cars, as soon as a seat is free.', ['link' => '/app/exec/dashboard']);   // C4: a suspended exec can only open the dashboard
            $out['suspended']++;
        }
    } elseif ($seats === null || $used < $seats) {
        // Room again: execs who lost their seat come back in joining order.
        $room = $seats === null ? 1000 : $seats - $used;
        $st = $pdo->prepare("
            SELECT se.id, se.user_id FROM sales_executives se
            WHERE se.dealer_id = ? AND se.verification_status = 'suspended' AND se.seat_suspended_at IS NOT NULL
            ORDER BY se.created_at ASC, se.id ASC LIMIT " . (int) $room
        );
        $st->execute([$dealerId]);
        require_once __DIR__ . '/principal_controls.php';
        foreach ($st->fetchAll() as $x) {
            $up = $pdo->prepare("UPDATE sales_executives SET verification_status = 'verified', seat_suspended_at = NULL,
                                        rejection_reason = NULL, updated_at = NOW()
                                 WHERE id = ? AND verification_status = 'suspended' AND seat_suspended_at IS NOT NULL");
            $up->execute([(int) $x['id']]);
            if ($up->rowCount() !== 1) {
                continue;
            }
            require_once __DIR__ . '/exec_lifecycle.php';
            $restored = sdExecRestoreCars((int) $x['id'], $dealerId);   // 0057 audit (B4): only the cars the seat change paused
            writeAuditLog('sales_executive.seat_restored', 'sales_executive', (int) $x['id'], ['verification_status' => 'suspended'],
                ['verification_status' => 'verified', 'seats' => $seats, 'cars_restored' => $restored], null);
            sdNotify((int) $x['user_id'], 'exec_seat', 'You’re back at ' . $dealerName,
                'A sales exec seat is free again on the dealership’s plan, so your access is restored.', ['link' => '/app/exec/dashboard']);
            $out['restored']++;
        }
    }

    if ($out['suspended'] || $out['restored']) {
        $who = $principalId ? [$principalId] : [];
        if (!$who && $orgId) {
            require_once __DIR__ . '/billing.php';
            $who = sdBillingOrgContacts($orgId);
        }
        $msg = $out['suspended']
            ? $out['suspended'] . ' sales exec' . ($out['suspended'] === 1 ? ' was' : 's were') . ' paused because the plan has '
              . $seats . ' exec seat' . ($seats === 1 ? '' : 's') . ' (the most recently added first). Their cars are off SalesDesk and their open leads are in Unassigned.'
            : $out['restored'] . ' sales exec' . ($out['restored'] === 1 ? ' is' : 's are') . ' back now that the plan has room, with their cars.';
        foreach ($who as $uid) {
            sdNotify((int) $uid, 'exec_seat', 'Sales exec seats changed at ' . $dealerName, $msg, ['link' => '/app/dealer/team']);
        }
    }
    return $out;
}

/** Never let a seat check break a plan change. */
function sdExecSeatsRecheckQuietly(int $orgId): void
{
    try {
        sdExecSeatsRecheck($orgId);
    } catch (Throwable $e) {
        error_log('[SalesDesk exec seats] org ' . $orgId . ': ' . $e->getMessage());
    }
}

/**
 * Daily (billing job): every dealership with execs, so lapsed plans and changed limits are followed.
 * @return string[] notes
 */
function sdExecSeatsDaily(): array
{
    if (!sdExecSeatsReady()) {
        return [];
    }
    $live = sdNewPricingLive();
    $rows = Database::getInstance()->query("
        SELECT DISTINCT d.id, d.user_id, d.company_name, d.organization_id
        FROM dealers d JOIN sales_executives se ON se.dealer_id = d.id
        WHERE " . ($live ? "se.verification_status IN ('verified', 'suspended')" : "se.seat_suspended_at IS NOT NULL")
    )->fetchAll();
    $s = $r = 0;
    foreach ($rows as $d) {
        try {
            $x = sdExecSeatsRecheckDealer((int) $d['id'], $d['user_id'] ? (int) $d['user_id'] : null, (string) $d['company_name'],
                $d['organization_id'] ? (int) $d['organization_id'] : null);
            $s += $x['suspended'];
            $r += $x['restored'];
        } catch (Throwable $e) {
            error_log('[SalesDesk exec seats] dealer ' . $d['id'] . ': ' . $e->getMessage());
        }
    }
    return [$live ? "Exec seats: {$s} paused, {$r} restored." : "Exec seats: not live; {$r} restored."];
}
