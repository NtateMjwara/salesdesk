<?php
/**
 * SalesDesk — Commission payouts: paid / failed (0043: moved here from app/admin/payouts.php, unchanged, so a
 * Stitch disbursement and a hand-recorded EFT finish a payout the same way).
 *
 * Four-eyes and the confirmation rule are enforced by transitionCommissionStatus() (includes/functions.php) as before;
 * app/admin/payouts.php still checks them up front for a clear message.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';

/**
 * The broker has been paid: commission → paid (through processing), payout row paid with the reference, broker told.
 * $via: 'manual' (EFT reference typed by a superadmin) or 'stitch' (the disbursement cleared).
 *
 * @return array{0:bool,1:string}
 */
function sdCommissionPayoutPaid(int $payoutId, int $commissionId, string $reference, int $actorId, string $via = 'manual'): array
{
    $pdo       = Database::getInstance();
    $reference = mb_substr(trim($reference), 0, 100);
    if ($payoutId <= 0 || $commissionId <= 0 || $reference === '') {
        return [false, 'Missing payout ID, commission ID, or EFT reference number.'];
    }
    $st = $pdo->prepare("SELECT status FROM commissions WHERE id = ?");
    $st->execute([$commissionId]);
    $status = (string) $st->fetchColumn();
    // 0016: only record the payout as paid if BOTH transitions actually happen.
    $okProcessing = $status === 'processing' || transitionCommissionStatus($commissionId, 'processing', $actorId);
    $okPaid       = $okProcessing
        && transitionCommissionStatus($commissionId, 'paid', $actorId, ($via === 'stitch' ? 'Paid by Stitch: ' : 'EFT ref: ') . $reference);
    if (!$okPaid) {
        return [false, 'Could not mark this payout as paid — the commission is not in a payable state. Nothing was recorded.'];
    }
    $pdo->prepare("UPDATE payouts SET status = 'paid', reference_number = ?, processed_at = NOW() WHERE id = ?")
        ->execute([$reference, $payoutId]);
    writeAuditLog('payout.paid', 'payout', $payoutId, ['status' => 'scheduled'],
        ['status' => 'paid', 'reference_number' => $reference, 'via' => $via], $actorId);

    $commission = getCommissionById($commissionId);
    if ($commission) {
        $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'payout_paid', ?, ?, ?, NOW())")
            ->execute([
                $commission['broker_id'],
                'Commission paid — ' . formatZAR((float) $commission['net_amount']),
                "EFT reference {$reference} processed successfully.",
                json_encode(['commission_id' => $commissionId, 'payout_id' => $payoutId, 'link' => '/app/broker/earnings']),
            ]);
        sendPayoutPaidEmail($commission, $reference);
    }
    return [true, 'Payout marked as paid. Broker notified.'];
}

/**
 * The EFT bounced (or Stitch's disbursement failed): commission → failed, payout failed with the reason, broker asked
 * to check their bank details. Moves no money, so the four-eyes rule doesn't block it.
 *
 * @return array{0:bool,1:string}
 */
function sdCommissionPayoutFailed(int $payoutId, int $commissionId, string $errorMsg, int $actorId): array
{
    if ($payoutId <= 0 || $commissionId <= 0) {
        return [false, 'Missing payout ID or commission ID.'];
    }
    $pdo      = Database::getInstance();
    $errorMsg = mb_substr(trim($errorMsg), 0, 500) ?: 'EFT returned — please verify bank details.';
    $st = $pdo->prepare("SELECT status FROM commissions WHERE id = ?");
    $st->execute([$commissionId]);
    if ($st->fetchColumn() === 'scheduled') {
        transitionCommissionStatus($commissionId, 'processing', $actorId);
    }
    transitionCommissionStatus($commissionId, 'failed', $actorId, "EFT bounced: {$errorMsg}");
    $pdo->prepare("UPDATE payouts SET status = 'failed', error_message = ?, processed_at = NOW() WHERE id = ?")->execute([$errorMsg, $payoutId]);
    writeAuditLog('payout.failed', 'payout', $payoutId, ['status' => 'scheduled'], ['status' => 'failed', 'error_message' => $errorMsg], $actorId);

    $commission = getCommissionById($commissionId);
    if ($commission) {
        $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at)
                       VALUES (?, 'payout_failed', 'Action required — payout unsuccessful', ?, ?, NOW())")
            ->execute([
                $commission['broker_id'],
                'Please verify your banking details. We were unable to process your commission payout.',
                json_encode(['commission_id' => $commissionId, 'payout_id' => $payoutId, 'link' => '/app/broker/earnings#bank']),
            ]);
        sendPayoutFailedEmail($commission);
    }
    return [true, 'Payout marked as failed. Broker has been notified to verify their bank details.'];
}
