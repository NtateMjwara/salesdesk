<?php
/**
 * SalesDesk — when a sales exec stops working at a dealership, and when they come back (decided by Sfiso, 7 Dec 2026;
 * docs/audits/2026-12-roles-alignment.md, B3, B4 and C2).
 *
 * One rule for every way an exec stops working: suspended (by the principal, an admin, or a plan with fewer exec
 * seats), declined, removed from the team, or leaving. Their cars at that dealership come off every desk (paused) and
 * their paid listings end. Their open leads go back to Unassigned (sdCrmReleaseExecLeads()).
 *
 * Coming back (reinstated, approved again, a seat free again) puts back only the cars the exit paused (cars.exec_paused_at,
 * 0057): never a car on a SalesDesk hold, never a car someone paused on purpose, never a car at another dealership.
 * Paid listings that ended stay ended (the dealership can pay for new ones).
 *
 * Leaving and being removed (0057): the exec's status becomes 'left'. They are unplaced again, so they can apply to or
 * be invited by another dealership. Their row keeps the old dealership until they move, so history still shows who
 * listed what.
 *
 * Mutating functions return [bool $ok, string $message] where a page shows the result.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/principal_controls.php';   // sdNotify(), sdPhase3Ready()
require_once __DIR__ . '/crm.php';                  // sdCrmReleaseExecLeads()

/** Why the cars came off, for paid listings' end reason and the audit log. */
const SD_EXEC_EXIT_REASON = 'The sales exec who listed this car stopped working at the dealership';

/** True once 0057 has added 'left' and cars.exec_paused_at. */
function sdExecLifecycleReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('cars', 'exec_paused_at') && sdSchemaHas('sales_executives', 'left_at');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * B3: take the exec's cars at this dealership off every desk (pause them) and end their paid listings.
 *
 * @return array{paused:int, ended:int}
 */
function sdExecStopCars(int $execId, int $dealerId, ?int $actorId): array
{
    $pdo   = Database::getInstance();
    $ready = sdExecLifecycleReady();

    $pause = $pdo->prepare("UPDATE cars SET status = 'paused'" . ($ready ? ', exec_paused_at = NOW()' : '') . ", updated_at = NOW()
                            WHERE uploaded_by_exec_id = ? AND dealer_id = ? AND status = 'active'");
    $pause->execute([$execId, $dealerId]);
    $paused = $pause->rowCount();
    if ($ready && sdSchemaHas('cars', 'kept_paused_at')) {   // 0075: the dealership is offline, so these were paused with it: they don't come back without the exec
        $pdo->prepare("UPDATE cars c JOIN dealers d ON d.id = c.dealer_id AND d.is_active = 0 SET c.exec_paused_at = NOW()
                       WHERE c.uploaded_by_exec_id = ? AND c.dealer_id = ? AND c.status = 'paused' AND c.kept_paused_at IS NULL AND c.exec_paused_at IS NULL")
            ->execute([$execId, $dealerId]);
    }

    // Paid listings on the exec's cars end now (the hourly job would end them anyway, an hour later, with no reason).
    $ended = 0;
    if (sdSchemaHasTables('car_pushes')) {
        require_once __DIR__ . '/pushes.php';
        $st = $pdo->prepare("SELECT p.* FROM car_pushes p JOIN cars c ON c.id = p.car_id
                             WHERE c.uploaded_by_exec_id = ? AND c.dealer_id = ? AND p.status IN ('pending', 'active')");
        $st->execute([$execId, $dealerId]);
        foreach ($st->fetchAll() as $p) {
            $wasActive = $p['status'] === 'active';
            sdPushClose($p, $wasActive ? 'ended' : 'lapsed', SD_EXEC_EXIT_REASON, $actorId);
            $ended++;
            if ($wasActive) {
                sdNotify((int) $p['broker_user_id'], 'push_ended', 'A paid listing on your desk has ended',
                    'The dealership took this car off SalesDesk, so its paid listing on your desk has ended. What it earned so far is kept.',
                    ['link' => '/app/broker/pushes']);
            }
        }
    }
    return ['paused' => $paused, 'ended' => $ended];
}

/** B4: put back only the cars an exit paused, at this dealership, never one on a SalesDesk hold. Returns how many. */
function sdExecRestoreCars(int $execId, int $dealerId): int
{
    $pdo  = Database::getInstance();
    $hold = sdPhase3Ready() ? ' AND hold_reason IS NULL' : '';
    if (sdExecLifecycleReady()) {
        $up = $pdo->prepare("UPDATE cars SET status = 'active', exec_paused_at = NULL, updated_at = NOW()
                             WHERE uploaded_by_exec_id = ? AND dealer_id = ? AND status = 'paused' AND exec_paused_at IS NOT NULL{$hold}");
        $up->execute([$execId, $dealerId]);
        $n = $up->rowCount();
        // A car on a hold stays paused; its marker goes, so releasing the hold doesn't bring it back later by surprise.
        $pdo->prepare("UPDATE cars SET exec_paused_at = NULL WHERE uploaded_by_exec_id = ? AND dealer_id = ? AND exec_paused_at IS NOT NULL")
            ->execute([$execId, $dealerId]);
        return $n;
    }
    // Before 0057 there's no record of which cars the exit paused: the old behaviour, minus holds and other dealerships.
    $up = $pdo->prepare("UPDATE cars SET status = 'active', updated_at = NOW()
                         WHERE uploaded_by_exec_id = ? AND dealer_id = ? AND status = 'paused'{$hold}");
    $up->execute([$execId, $dealerId]);
    return $up->rowCount();
}

/** A sentence for a flash message: what happened to the exec's cars, listings and leads. */
function sdExecExitSummary(array $stopped, int $released, int $dealerId = 0): string
{
    $s = '';
    if ($stopped['paused'] > 0) {
        $s .= " {$stopped['paused']} of their car" . ($stopped['paused'] === 1 ? '' : 's') . ' came off SalesDesk (paused).';
    }
    if ($stopped['ended'] > 0) {
        $s .= " {$stopped['ended']} paid listing" . ($stopped['ended'] === 1 ? '' : 's') . ' ended.';
    }
    if ($released > 0) {
        $s .= " {$released} open lead" . ($released === 1 ? ' is ' : 's are ') . sdCrmBackToNobody($dealerId) . '.';   // D4
    }
    return $s;
}

/**
 * C2: the exec leaves the dealership ($by 'exec'), or the principal or an admin removes them ($by 'dealer' / 'admin').
 * A pending request is withdrawn the same way.
 *
 * @return array{0:bool, 1:string}
 */
function sdExecLeave(int $execId, int $dealerId, int $actorId, string $by, string $reason = ''): array
{
    if (!sdExecLifecycleReady()) {
        return [false, 'This needs the latest database update.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("
        SELECT se.id, se.user_id, se.verification_status, u.email, p.first_name, p.last_name, d.company_name
        FROM sales_executives se
        JOIN users u ON u.id = se.user_id
        LEFT JOIN profiles p ON p.user_id = se.user_id
        JOIN dealers d ON d.id = se.dealer_id
        WHERE se.id = ? AND se.dealer_id = ?
    ");
    $st->execute([$execId, $dealerId]);
    $x = $st->fetch();
    if (!$x) {
        return [false, 'That sales exec isn’t on this team.'];
    }
    $prev = $x['verification_status'];
    if (!in_array($prev, ['pending', 'verified', 'suspended'], true)) {
        return [false, $by === 'exec' ? 'You’re not on this dealership’s team.' : 'They’re not on the team.'];
    }
    $reason = mb_substr(trim($reason), 0, 255);
    $name   = trim(($x['first_name'] ?? '') . ' ' . ($x['last_name'] ?? '')) ?: (string) $x['email'];
    $dealer = (string) $x['company_name'];

    $up = $pdo->prepare("UPDATE sales_executives
                         SET verification_status = 'left', left_at = NOW(), seat_suspended_at = NULL,
                             rejection_reason = ?, updated_at = NOW()
                         WHERE id = ? AND verification_status = ?");
    $up->execute([$reason !== '' ? $reason : null, $execId, $prev]);
    if ($up->rowCount() !== 1) {
        return [false, 'Something changed meanwhile. Please try again.'];
    }

    $stopped  = $prev === 'pending' ? ['paused' => 0, 'ended' => 0] : sdExecStopCars($execId, $dealerId, $actorId);
    $released = sdCrmReleaseExecLeads((int) $x['user_id']);
    writeAuditLog($by === 'exec' ? 'sales_executive.left' : 'sales_executive.removed', 'sales_executive', $execId,
        ['verification_status' => $prev, 'dealer_id' => $dealerId],
        ['verification_status' => 'left', 'by' => $by, 'reason' => $reason, 'cars_paused' => $stopped['paused'],
         'listings_ended' => $stopped['ended'], 'leads_unassigned' => $released], $actorId);

    if ($by === 'exec') {
        foreach (getDealerContacts($dealerId) as $ct) {
            $link = !empty($ct['is_admin']) ? sdWorkspaceLink($dealerId, '/app/dealer/team') : '/app/dealer/team';
            sdNotify((int) $ct['user_id'], 'exec_left', $prev === 'pending' ? $name . ' withdrew their request' : $name . ' left ' . $dealer,
                $prev === 'pending' ? 'They no longer want to join the team.'
                    : 'They’re no longer on the team.' . sdExecExitSummary($stopped, $released, $dealerId),
                ['dealer_id' => $dealerId, 'link' => $link]);
        }
    } else {
        sdNotify((int) $x['user_id'], 'exec_removed', 'You’re no longer on the ' . $dealer . ' team',
            ($prev === 'pending' ? 'Your request to join was withdrawn.' : 'The dealership removed you from its team.')
            . ' You can apply to another dealership, or accept an invitation.',
            ['link' => '/app/exec/dashboard']);
    }

    // A seat is free: an exec waiting for one comes back.
    if ($prev !== 'pending') {
        require_once __DIR__ . '/exec_seats.php';
        if (sdExecSeatsReady()) {
            try {
                $d = $pdo->prepare("SELECT user_id, company_name, organization_id FROM dealers WHERE id = ?");
                $d->execute([$dealerId]);
                if ($dr = $d->fetch()) {
                    sdExecSeatsRecheckDealer($dealerId, $dr['user_id'] ? (int) $dr['user_id'] : null, (string) $dr['company_name'],
                        $dr['organization_id'] ? (int) $dr['organization_id'] : null);
                }
            } catch (Throwable $e) {
                error_log('[SalesDesk exec leave] seat recheck: ' . $e->getMessage());
            }
        }
    }

    if ($by === 'exec') {
        return [true, $prev === 'pending' ? 'Request withdrawn. You can apply to another dealership now.'
                                          : 'You’ve left ' . $dealer . '. You can apply to another dealership, or accept an invitation.'];
    }
    return [true, $prev === 'pending' ? "{$name}'s request was withdrawn." : "{$name} is no longer on the team." . sdExecExitSummary($stopped, $released, $dealerId)];
}

/**
 * C3: once a day, remind whoever runs the dealership about a join request waiting 2 days (once per request).
 * Run by the daily nudge job. Returns log lines.
 */
function sdExecRequestReminders(): array
{
    if (!sdExecLifecycleReady()) {
        return [];
    }
    $pdo  = Database::getInstance();
    $rows = $pdo->query("
        SELECT se.id, se.dealer_id, u.email, p.first_name, p.last_name, d.company_name
        FROM sales_executives se
        JOIN users u ON u.id = se.user_id AND u.status = 'active'
        LEFT JOIN profiles p ON p.user_id = se.user_id
        JOIN dealers d ON d.id = se.dealer_id AND d.is_active = 1
        WHERE se.verification_status = 'pending' AND se.request_reminded_at IS NULL
          AND se.updated_at <= NOW() - INTERVAL 2 DAY
        LIMIT 500
    ")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $mark = $pdo->prepare("UPDATE sales_executives SET request_reminded_at = NOW() WHERE id = ? AND request_reminded_at IS NULL");
        $mark->execute([(int) $r['id']]);
        if ($mark->rowCount() !== 1) {
            continue;
        }
        $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: (string) $r['email'];
        foreach (getDealerContacts((int) $r['dealer_id']) as $ct) {
            sdNotify((int) $ct['user_id'], 'exec_join_request', 'Still waiting: ' . $name . ' wants to join ' . $r['company_name'],
                'Their request has waited 2 days. Approve or decline it so they know where they stand.',
                ['dealer_id' => (int) $r['dealer_id'], 'link' => !empty($ct['is_admin']) ? '/app/admin/approvals?tab=execs' : '/app/dealer/team']);
        }
        $out[] = "exec {$r['id']}: join request reminder sent";
    }
    return $out;
}
