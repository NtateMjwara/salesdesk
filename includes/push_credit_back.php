<?php
/**
 * SalesDesk — credit back for unused paid listing days (0077, decided by Sfiso, 27 Dec 2026).
 * Spec: docs/decisions/paid-distribution.md, "Unused days".
 *
 * The one exception to "paid listings aren't refunded": when SalesDesk suspends a broker, their desk goes offline
 * through no fault of the dealership. The paid listings running on it end, and whoever paid gets credit back for the
 * days that weren't shown.
 *
 *   - Days are counted from the start of the listing's current 30 days to the moment the desk went offline
 *     (salesdesks.suspended_at). A day that has started counts as shown. The amount is rounded to the cent.
 *   - Bought and promotional credit go back in the split they were paid with, to the account that paid. An exec's
 *     monthly limit gets it back too, when the listing was paid for this month.
 *   - The broker keeps the fee for the days shown. A period already in a payout stays as it is there, so SalesDesk
 *     funds the credit for it.
 *   - Listings don't come back when the broker is reactivated; the dealership can place new ones.
 *   - Runs when the broker is suspended (sdDeskOff()), and hourly for anything left (sdPushesRun()). Never twice for
 *     the same 30 days.
 */

declare(strict_types=1);

require_once __DIR__ . '/pushes.php';
require_once __DIR__ . '/desk_offline.php';

const SD_PUSH_UNUSED_BATCH  = 500;   // listings per transaction
const SD_PUSH_UNUSED_REASON = 'The broker’s desk went offline. Unused days credited back';

/** True once 0077 has run. Before that, running listings on a suspended broker's desk stay and don't renew. */
function sdPushUnusedReady(): bool
{
    static $ready = null;
    return $ready ??= sdSchemaHas('push_periods', 'returned_at') && sdDeskOfflineReady() && sdPushReady() && sdPushEarningsReady();
}

/** [paid, promo] cents to return for a period paid with $paid + $promo cents that was shown for $seconds. */
function sdPushUnusedSplit(int $paid, int $promo, int $seconds): array
{
    $shown  = min(SD_PUSH_PERIOD_DAYS, max(0, (int) ceil($seconds / 86400)));
    $unused = SD_PUSH_PERIOD_DAYS - $shown;
    $total  = (int) round(($paid + $promo) * $unused / SD_PUSH_PERIOD_DAYS);
    $backPaid = min($paid, $total, (int) round($paid * $unused / SD_PUSH_PERIOD_DAYS));
    return [$backPaid, min($promo, $total - $backPaid)];
}

/**
 * End the running paid listings on a suspended broker's desk and credit their unused days back.
 *
 * @return array{ended:int,cents:int,funded:int,left:int} listings ended, credit returned, the part of it the broker had
 *         already been paid out (SalesDesk funds it), and listings that couldn't be ended (the hourly job tries again)
 */
function sdPushCreditUnused(int $brokerId, ?int $actorId = null): array
{
    $out = ['ended' => 0, 'cents' => 0, 'funded' => 0, 'left' => 0];
    if (!sdPushUnusedReady()) {
        return $out;
    }
    $pdo = Database::getInstance();
    // One group per account and spender, so each gets one line on the statement. this_month: the credit was spent this
    // calendar month (a listing that waited for the broker was paid for when it was placed, a renewal when it renewed).
    $st = $pdo->prepare("
        SELECT p.id, p.account_id, p.pushed_by, sd.display_name AS desk,
               DATE_FORMAT(IF(p.period_start < p.pushed_at + INTERVAL 10 DAY, p.pushed_at, p.period_start), '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m') AS this_month
        FROM car_pushes p JOIN salesdesks sd ON sd.id = p.salesdesk_id
        WHERE p.broker_user_id = ? AND p.status = 'active' AND sd.is_active = 0 AND sd.suspended_at IS NOT NULL
        ORDER BY p.id
    ");
    $st->execute([$brokerId]);
    $groups = [];
    $desk   = '';
    foreach ($st->fetchAll() as $r) {
        $desk = (string) $r['desk'];
        $groups[$r['account_id'] . '|' . $r['pushed_by'] . '|' . (int) $r['this_month']][] = (int) $r['id'];
    }
    $byAccount = $bySpender = [];
    foreach ($groups as $key => $ids) {
        [$accountId, $spender, $thisMonth] = array_map('intval', explode('|', $key));
        foreach (array_chunk($ids, SD_PUSH_UNUSED_BATCH) as $chunk) {
            $r = sdPushCreditUnusedBatch($accountId, $spender, $thisMonth === 1, $chunk, $desk, $actorId);
            if ($r === null) {
                $out['left'] += count($chunk);
                continue;
            }
            $out['ended']  += $r['ended'];
            $out['cents']  += $r['cents'];
            $out['funded'] += $r['funded'];
            $byAccount[$accountId] = [($byAccount[$accountId][0] ?? 0) + $r['ended'], ($byAccount[$accountId][1] ?? 0) + $r['cents']];
            $who = $accountId . '|' . $spender;
            $bySpender[$who] = [($bySpender[$who][0] ?? 0) + $r['ended'], ($bySpender[$who][1] ?? 0) + $r['cents']];
        }
    }
    sdPushUnusedNotify($desk, $byAccount, $bySpender);
    return $out;
}

/** One transaction: the account, its listings and their current 30 days move together, or not at all (null). */
function sdPushCreditUnusedBatch(int $accountId, int $spender, bool $thisMonth, array $ids, string $desk, ?int $actorId): ?array
{
    $pdo = Database::getInstance();
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $pdo->beginTransaction();
    try {
        $a  = sdCreditLockAccount($accountId);
        $st = $pdo->prepare("SELECT p.id, TIMESTAMPDIFF(SECOND, p.period_start, LEAST(sd.suspended_at, NOW())) AS shown_s
                             FROM car_pushes p JOIN salesdesks sd ON sd.id = p.salesdesk_id
                             WHERE p.id IN ({$in}) AND p.status = 'active' AND sd.is_active = 0 AND sd.suspended_at IS NOT NULL FOR UPDATE");
        $st->execute($ids);
        $shown = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!$shown) {
            $pdo->rollBack();
            return ['ended' => 0, 'cents' => 0, 'funded' => 0];
        }
        $st = $pdo->prepare("SELECT pp.* FROM push_periods pp JOIN car_pushes p ON p.id = pp.push_id AND p.period_start = pp.period_start
                             WHERE pp.push_id IN ({$in}) AND pp.returned_at IS NULL FOR UPDATE");
        $st->execute($ids);
        $periods = [];
        foreach ($st->fetchAll() as $pp) {
            $periods[(int) $pp['push_id']] = $pp;
        }

        $mark  = $pdo->prepare("UPDATE push_periods SET returned_paid_cents = ?, returned_promo_cents = ?, returned_at = NOW(),
                                       price_cents = ?, paid_cents = ?, promo_cents = ?, fee_cents = ?, net_cents = ? WHERE id = ?");
        $close = $pdo->prepare("UPDATE car_pushes SET status = 'ended', ended_at = NOW(), end_reason = ? WHERE id = ?");
        $off   = $pdo->prepare("DELETE FROM broker_inventory WHERE push_id = ?");
        $paidBack = $promoBack = $funded = 0;
        $done = [];
        foreach ($shown as $id => $seconds) {
            $bPaid = $bPromo = 0;
            if ($pp = $periods[(int) $id] ?? null) {
                [$price, $paid, $promo, $fee, $net] = [(int) $pp['price_cents'], (int) $pp['paid_cents'], (int) $pp['promo_cents'], (int) $pp['fee_cents'], (int) $pp['net_cents']];
                [$bPaid, $bPromo] = sdPushUnusedSplit($paid, $promo, (int) $seconds);
                if ($pp['payout_id'] !== null) {
                    $funded += $bPaid + $bPromo;          // the payout keeps adding up to its periods
                } else {
                    // The broker's earnings and SalesDesk's fee shrink to the days shown.
                    $left  = $price - $bPaid - $bPromo;
                    $fee   = $price > 0 ? (int) round($fee * $left / $price) : 0;
                    $net   = $left - $fee;
                    $price = $left;
                    $paid -= $bPaid;
                    $promo -= $bPromo;
                }
                $mark->execute([$bPaid, $bPromo, $price, $paid, $promo, $fee, $net, (int) $pp['id']]);
            }
            $off->execute([(int) $id]);
            $close->execute([SD_PUSH_UNUSED_REASON, (int) $id]);
            $paidBack  += $bPaid;
            $promoBack += $bPromo;
            $done[(int) $id] = $bPaid + $bPromo;
        }
        $n = count($done);
        if ($paidBack + $promoBack > 0) {
            $paidAfter  = (int) $a['paid_cents'] + $paidBack;
            $promoAfter = (int) $a['promo_cents'] + $promoBack;
            $pdo->prepare("UPDATE credit_accounts SET paid_cents = ?, promo_cents = ? WHERE id = ?")->execute([$paidAfter, $promoAfter, $accountId]);
            sdCreditLedgerAdd($accountId, 'unused', $paidBack, $promoBack, $paidAfter, $promoAfter,
                ['ref_type' => 'push', 'ref_id' => $n === 1 ? (int) array_key_first($done) : null, 'spent_by' => $thisMonth ? $spender : null,
                 'actor_id' => $actorId, 'note' => $n . ' listing' . ($n === 1 ? '' : 's') . ' on ' . $desk]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[SalesDesk unused days] account ' . $accountId . ': ' . $e->getMessage());
        return null;
    }
    foreach ($done as $id => $cents) {
        writeAuditLog('push.ended', 'push', $id, ['status' => 'active'], ['status' => 'ended', 'reason' => SD_PUSH_UNUSED_REASON, 'returned_cents' => $cents], $actorId);
    }
    if ($paidBack + $promoBack > 0) {
        writeAuditLog('credit.unused_days_returned', 'credit_account', $accountId, null,
            ['listings' => $n, 'paid_cents' => $paidBack, 'promo_cents' => $promoBack, 'already_paid_out_cents' => $funded], $actorId);
    }
    return ['ended' => $n, 'cents' => $paidBack + $promoBack, 'funded' => $funded];
}

/** Tell whoever manages each account, and an exec who placed listings with their business's credit. */
function sdPushUnusedNotify(string $desk, array $byAccount, array $bySpender): void
{
    $say = static function (int $n, int $cents, string $where) use ($desk): array {
        $one = $n === 1;
        return [$n . ' paid listing' . ($one ? '' : 's') . ' ended early on ' . $desk,
            'The desk is offline, so your car' . ($one ? ' has' : 's have') . ' come off it. '
            . ($cents > 0 ? sdCreditAmount($cents) . ' for the unused days ' . (sdNewPricingLive() && $cents === SD_CREDIT_UNIT_CENTS ? 'is' : 'are') . ' back in ' . $where . ' to use on another desk.' : 'No unused days were left.')];
    };
    $told = [];
    foreach ($byAccount as $accountId => [$n, $cents]) {
        $acct = $n > 0 ? sdCreditAccountById((int) $accountId) : null;
        if (!$acct) {
            continue;
        }
        [$title, $body] = $say($n, $cents, 'your listing credit');
        sdCreditNotify((string) $acct['owner_type'], (int) $acct['owner_id'], $title, $body, sdCreditPagePath((string) $acct['owner_type']));
        $told[(int) $accountId] = array_map('intval', sdCreditContacts((string) $acct['owner_type'], (int) $acct['owner_id']));
    }
    $st = Database::getInstance()->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'credit', ?, ?, ?, NOW())");
    foreach ($bySpender as $key => [$n, $cents]) {
        [$accountId, $spender] = array_map('intval', explode('|', (string) $key));
        if ($n < 1 || !isset($told[$accountId]) || in_array($spender, $told[$accountId], true) || !sdCreditExecContext($spender)) {
            continue;
        }
        [$title, $body] = $say($n, $cents, 'your dealership’s listing credit');
        try {
            $st->execute([$spender, $title, $body, json_encode(['link' => '/app/exec/push?view=ended'])]);
        } catch (Throwable $e) {
            error_log('[SalesDesk unused days] notify: ' . $e->getMessage());
        }
    }
}

/** Hourly: listings still running on the desks of suspended brokers. Returns [ended, cents]. */
function sdPushCreditUnusedSweep(): array
{
    $ended = $cents = 0;
    if (sdPushUnusedReady()) {
        $ids = Database::getInstance()->query("SELECT DISTINCT p.broker_user_id FROM car_pushes p JOIN salesdesks sd ON sd.id = p.salesdesk_id
                                               WHERE p.status = 'active' AND sd.is_active = 0 AND sd.suspended_at IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $r = sdPushCreditUnused((int) $id);
            $ended += $r['ended'];
            $cents += $r['cents'];
        }
    }
    return [$ended, $cents];
}
