<?php
/**
 * SalesDesk — a broker's desk while the broker is suspended (0076, decided by Sfiso, 27 Dec 2026).
 *
 * Suspended: the desk goes offline. Its page is a 404, its car links open the car on SalesDesk instead, and enquiries
 * through its links are SalesDesk's (client locks wait for the broker, docs/decisions/client-locks.md). Paid listings
 * waiting for the broker's answer are released (credit back); running ones end and their unused days are credited back
 * (0077, includes/push_credit_back.php; before 0077 they stay and don't renew). The broker's leads, commission, cars on the desk and desk address stay as they are.
 *
 * Reactivated: only a desk the suspension took offline comes back (salesdesks.suspended_at).
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';

/** True once 0076 has run. Before that a suspended broker's desk stays as it was. */
function sdDeskOfflineReady(): bool
{
    static $ready = null;
    return $ready ??= sdSchemaHas('salesdesks', 'suspended_at');
}

/** Take the broker's desk offline. Returns a sentence for the admin's message, or ''. */
function sdDeskOff(int $brokerId, int $actorId): string
{
    if (!sdDeskOfflineReady()) {
        return '';
    }
    $pdo = Database::getInstance();
    $up  = $pdo->prepare('UPDATE salesdesks SET is_active = 0, suspended_at = NOW(), updated_at = NOW() WHERE user_id = ? AND is_active = 1');
    $up->execute([$brokerId]);
    $msg = $up->rowCount() > 0 ? ' Their desk is offline.' : '';

    if (sdSchemaHasTables('car_pushes')) {
        require_once __DIR__ . '/pushes.php';
        $st = $pdo->prepare("SELECT * FROM car_pushes WHERE broker_user_id = ? AND status IN ('pending', 'active')");
        $st->execute([$brokerId]);
        $released = $running = 0;
        foreach ($st->fetchAll() as $p) {
            if ($p['status'] === 'pending') {
                sdPushClose($p, 'lapsed', 'The broker’s desk is offline', $actorId);
                $released++;
            } else {
                $running++;
            }
        }
        require_once __DIR__ . '/push_credit_back.php';
        $back    = sdPushCreditUnused($brokerId, $actorId);
        $running = max(0, $running - $back['ended']);
        if ($back['ended'] > 0) {
            $msg .= " {$back['ended']} running paid listing" . ($back['ended'] === 1 ? '' : 's') . ' ended'
                . ($back['cents'] > 0 ? ' and ' . sdCreditMoney($back['cents']) . ' credited back for the unused days' : '') . '.'
                . ($back['funded'] > 0 ? ' ' . sdCreditMoney($back['funded']) . ' of that is already in a payout to this broker, so SalesDesk covers it.' : '');
        }
        if ($released > 0) {
            $msg .= " {$released} paid listing" . ($released === 1 ? '' : 's') . ' waiting for their answer released (credit back).';
        }
        if ($running > 0) {
            $msg .= " {$running} running paid listing" . ($running === 1 ? ' isn’t' : 's aren’t') . ' showing while the desk is offline'
                . ($back['left'] > 0 ? '; the credit for unused days goes back within the hour.' : '.');
        }
    }
    return $msg;
}

/** Bring back the desk the suspension took offline. Returns a sentence for the admin's message, or ''. */
function sdDeskBack(int $brokerId): string
{
    if (!sdDeskOfflineReady()) {
        return '';
    }
    $up = Database::getInstance()->prepare('UPDATE salesdesks SET is_active = 1, suspended_at = NULL, updated_at = NOW() WHERE user_id = ? AND suspended_at IS NOT NULL');
    $up->execute([$brokerId]);
    return $up->rowCount() > 0 ? ' Their desk is back online.' : '';
}
