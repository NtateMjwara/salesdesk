<?php
/**
 * SalesDesk — a dealership's cars when it is suspended or taken offline, and when it comes back (0075, 27 Dec 2026).
 *
 * One rule for both ways a dealership stops (suspendDealer(), adminSetDealerOnline()): its live cars are paused, and the
 * cars that were paused already are marked (cars.kept_paused_at). Coming back switches on every paused car except:
 *   - a car on a SalesDesk hold (0017): only releasing the hold and resuming it brings it back;
 *   - a car that was already paused: someone chose that;
 *   - a car taken off because its exec stopped working there (cars.exec_paused_at, 0057): it comes back with them.
 *     sdExecStopCars() marks these also while the dealership is offline and its cars are paused already.
 * Cars imported while the dealership was offline aren't marked, so they do come online with it.
 *
 * Call these inside the caller's transaction.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';

/** True once 0075 has run. */
function sdDealerOfflineReady(): bool
{
    static $ready = null;
    return $ready ??= sdSchemaHas('cars', 'kept_paused_at') && sdSchemaHas('dealers', 'suspended_at');
}

/** Pause the dealership's live cars, remembering which were paused already. Returns how many were paused now. */
function sdDealerCarsOff(int $dealerId): int
{
    $pdo = Database::getInstance();
    if (sdDealerOfflineReady()) {
        $pdo->prepare("UPDATE cars SET kept_paused_at = IF(status = 'paused', NOW(), NULL), updated_at = updated_at WHERE dealer_id = ?")
            ->execute([$dealerId]);
    }
    $st = $pdo->prepare("UPDATE cars SET status = 'paused', updated_at = NOW() WHERE dealer_id = ? AND status = 'active'");
    $st->execute([$dealerId]);
    return $st->rowCount();
}

/** Switch the dealership's cars back on, by the rule above. Returns [cars back on, cars still paused]. */
function sdDealerCarsBack(int $dealerId): array
{
    $pdo   = Database::getInstance();
    $ready = sdDealerOfflineReady();
    $gone  = "c.uploaded_by_exec_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM sales_executives se
              WHERE se.id = c.uploaded_by_exec_id AND se.dealer_id = c.dealer_id AND se.verification_status = 'verified')";
    $st = $pdo->prepare("UPDATE cars c SET c.status = 'active', c.updated_at = NOW() WHERE c.dealer_id = ? AND c.status = 'paused'"
        . (sdSchemaHas('cars', 'hold_reason') ? ' AND c.hold_reason IS NULL' : '')
        . (sdSchemaHas('cars', 'exec_paused_at') ? ' AND c.exec_paused_at IS NULL' : '')
        . ($ready ? ' AND c.kept_paused_at IS NULL' : " AND NOT ({$gone})"));   // before 0075 nothing is marked: leave out cars of execs who aren't there
    $st->execute([$dealerId]);
    $back = $st->rowCount();
    if ($ready) {
        $pdo->prepare('UPDATE cars SET kept_paused_at = NULL, updated_at = updated_at WHERE dealer_id = ? AND kept_paused_at IS NOT NULL')->execute([$dealerId]);
    }
    $left = $pdo->prepare("SELECT COUNT(*) FROM cars WHERE dealer_id = ? AND status = 'paused'");
    $left->execute([$dealerId]);
    return [$back, (int) $left->fetchColumn()];
}

/** " 2 stay paused (already paused, on a SalesDesk hold, or listed by an exec who stopped working there)." or ''. */
function sdDealerStillPausedText(int $n): string
{
    return $n > 0 ? ' ' . $n . ($n === 1 ? ' stays' : ' stay') . ' paused (already paused before, on a SalesDesk hold, or listed by an exec who stopped working there).' : '';
}
