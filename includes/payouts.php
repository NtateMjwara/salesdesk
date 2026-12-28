<?php
/**
 * SalesDesk — Commission payouts: schedule, pay, paid, failed, retry (0043: paid / failed moved here from
 * app/admin/payouts.php so a Stitch disbursement and a hand-recorded EFT finish a payout the same way; 0083: the rest).
 * Spec: docs/decisions/broker-payouts.md.
 *
 * Four-eyes and the confirmation rule are enforced by transitionCommissionStatus() (includes/functions.php) as before;
 * app/admin/payouts.php still checks them up front for a clear message.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/principal_controls.php';   // sdConfirmationBlock()
require_once __DIR__ . '/bank_accounts.php';   // 0083: encrypted account numbers, and whether brokers can be paid

/**
 * approved → scheduled, into the broker's own bank account. Without one the commission stays approved, the broker is
 * asked to add it, and saving it schedules this by itself (sdBankAccountSave()).
 *
 * @return array{0:bool,1:string}
 */
function sdCommissionSchedule(int $commissionId, int $actorId, bool $ask = true): array
{
    $c = getCommissionById($commissionId);
    if (!$c || $c['broker_id'] === null || $c['status'] !== 'approved') {
        return [false, 'That commission isn’t waiting to be scheduled.'];
    }
    $brokerId = (int) $c['broker_id'];
    $orgId    = $c['organization_id'] ? (int) $c['organization_id'] : null;
    $bank     = getBrokerBankAccount($brokerId);
    if (!$bank) {
        if ($ask) {
            sdBankTell($brokerId, 'Add your bank account to be paid ' . formatZAR((float) $c['net_amount']),
                'Your commission was approved, but we have no bank account to pay it into. Add yours on your Earnings page and the payout is scheduled by itself.', true);
        }
        return [false, 'The broker has no bank account yet. We’ve asked them to add one; the payout is scheduled by itself when they do.'];
    }
    if (!transitionCommissionStatus($commissionId, 'scheduled', $actorId)) {
        return [false, 'Could not schedule the payout.'];
    }
    createPayoutRecord($commissionId, $brokerId, (int) $bank['id'], (float) $c['net_amount'], $actorId, $orgId);
    return [true, 'Payout scheduled.'];
}

/** The broker added a bank account: schedule their approved commissions that were waiting for one. How many. */
function sdCommissionsScheduleWaiting(int $brokerId, int $actorId): int
{
    $st = Database::getInstance()->prepare("SELECT id FROM commissions WHERE broker_id = ? AND status = 'approved'");
    $st->execute([$brokerId]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $n += sdCommissionSchedule((int) $id, $actorId, false)[0] ? 1 : 0;
    }
    return $n;
}

/**
 * One payout, commission or listing fees, in the same shape for the Pay page. $type: 'commission' | 'listing'.
 */
function sdPayoutView(string $type, int $id): ?array
{
    $pdo = Database::getInstance();
    if ($type === 'commission') {
        $st = $pdo->prepare('SELECT p.id, p.status, p.amount, p.broker_id, p.bank_account_id, p.commission_id, c.status AS commission_status, c.dealer_id,
                                    ' . (sdSchemaHas('commissions', 'dealer_paid_at') ? 'c.dealer_paid_at' : 'NULL') . ' AS dealer_paid_at,
                                    d.company_name AS dealer, cars.year, cars.make, cars.model
                             FROM payouts p JOIN commissions c ON c.id = p.commission_id JOIN dealers d ON d.id = c.dealer_id
                             JOIN leads l ON l.id = c.lead_id JOIN cars ON cars.id = l.car_id WHERE p.id = ?');
        $st->execute([$id]);
        if (!($p = $st->fetch())) {
            return null;
        }
        $p['for'] = 'Commission · ' . trim($p['year'] . ' ' . $p['make'] . ' ' . $p['model']);
    } else {
        require_once __DIR__ . '/push_earnings.php';
        $po = sdPushPayoutFind($id);
        if (!$po) {
            return null;
        }
        $p = ['id' => (int) $po['id'], 'status' => $po['status'], 'amount' => (int) $po['net_cents'] / 100, 'broker_id' => (int) $po['broker_user_id'],
              'bank_account_id' => $po['bank_account_id'], 'for' => 'Listing fees · ' . sdPushMonthLabel((string) $po['period_month'])];
    }
    $p['type'] = $type;
    $st = $pdo->prepare('SELECT u.email, u.status, pr.first_name, pr.last_name FROM users u LEFT JOIN profiles pr ON pr.user_id = u.id WHERE u.id = ?');
    $st->execute([(int) $p['broker_id']]);
    $u = $st->fetch() ?: [];
    $p['broker']        = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')) ?: (string) ($u['email'] ?? '');
    $p['broker_email']  = (string) ($u['email'] ?? '');
    $p['broker_active'] = ($u['status'] ?? '') === 'active';
    $st = $pdo->prepare('SELECT * FROM bank_accounts WHERE id = ? AND user_id = ?');
    $st->execute([(int) $p['bank_account_id'], (int) $p['broker_id']]);
    $p['bank'] = $st->fetch() ?: null;
    // A changed account is what a thief would want, so the Pay page says so for two weeks.
    $p['bank_changed'] = null;
    if ($p['bank'] && strtotime((string) $p['bank']['created_at']) > strtotime('-14 days')) {
        $st = $pdo->prepare('SELECT 1 FROM bank_accounts WHERE user_id = ? AND id < ? LIMIT 1');
        $st->execute([(int) $p['broker_id'], (int) $p['bank']['id']]);
        $p['bank_changed'] = $st->fetchColumn() ? (string) $p['bank']['created_at'] : null;
    }
    return $p;
}

/** Has the dealership paid SalesDesk for this commission? The terms: a commission is payable once it has. */
function sdCommissionDealerPaidBlock(int $commissionId): ?string
{
    if (!sdSchemaHas('commissions', 'dealer_paid_at')) {
        return null;
    }
    $st = Database::getInstance()->prepare('SELECT 1 FROM commissions WHERE id = ? AND dealer_paid_at IS NULL');
    $st->execute([$commissionId]);
    return $st->fetchColumn() ? 'The dealership hasn’t paid SalesDesk’s invoice for this sale yet. Record its payment first.' : null;
}

/** Null when $actorId may pay this payout now, else why not (sdPayoutView() row). */
function sdPayoutPayBlock(array $p, int $actorId): ?string
{
    if ($p['status'] !== 'scheduled') {
        return $p['status'] === 'paid' ? 'This payout was already paid.' : 'This payout isn’t waiting to be paid.';
    }
    if ($why = sdPayoutsOffReason()) {
        return $why;
    }
    if ($p['type'] === 'commission') {
        $cid = (int) $p['commission_id'];
        return sdConfirmationBlock($cid, 'paid') ?? sdFourEyesViolation($cid, $actorId, 'paid') ?? sdCommissionDealerPaidBlock($cid);
    }
    return sdPushPayoutBlock((int) $p['id'], $actorId);
}

/** The account the superadmin actually paid into, in case the broker changed theirs while the EFT was being made. */
function sdPayoutPaidInto(string $type, int $payoutId, int $bankAccountId): void
{
    [$table, $col] = $type === 'commission' ? ['payouts', 'broker_id'] : ['push_payouts', 'broker_user_id'];
    Database::getInstance()->prepare("UPDATE {$table} p JOIN bank_accounts b ON b.id = ? AND b.user_id = p.{$col}
                                      SET p.bank_account_id = b.id WHERE p.id = ? AND p.status = 'scheduled'")->execute([$bankAccountId, $payoutId]);
}

/**
 * A failed payout again, into the broker's current bank account, for the same amount.
 *
 * @return array{0:bool,1:string}
 */
function sdCommissionPayoutRetry(int $commissionId, int $actorId): array
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare('SELECT * FROM payouts WHERE commission_id = ? ORDER BY id DESC LIMIT 1');
    $st->execute([$commissionId]);
    $last = $st->fetch();
    if (!$last || $last['status'] !== 'failed') {
        return [false, 'Only a failed payout can be tried again.'];
    }
    $bank = getBrokerBankAccount((int) $last['broker_id']);   // first, or the commission would be scheduled with no payout
    if (!$bank) {
        return [false, 'The broker has no bank account on file yet.'];
    }
    if (!transitionCommissionStatus($commissionId, 'scheduled', $actorId, 'Retry initiated by admin')) {
        return [false, 'Cannot retry: the commission is not in a failed state.'];
    }
    $pdo->prepare("INSERT INTO payouts (uuid, commission_id, broker_id, organization_id, bank_account_id, amount, status, idempotency_key, retry_count, scheduled_at, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, 'scheduled', ?, ?, NOW(), NOW())")
        ->execute([generateUuidV4(), $commissionId, (int) $last['broker_id'], $last['organization_id'], (int) $bank['id'], $last['amount'],
                   'idem-retry-' . $commissionId . '-' . $last['id'], (int) $last['retry_count'] + 1]);
    writeAuditLog('payout.retry_scheduled', 'commission', $commissionId, ['status' => 'failed'], ['status' => 'scheduled', 'retry' => true], $actorId);
    return [true, 'Payout scheduled again, into the broker’s current bank account.'];
}

/**
 * The broker has been paid: commission → paid (through processing), payout row paid with the reference, broker told.
 * $via: 'manual' (EFT reference typed by a superadmin) or 'stitch' (the disbursement cleared).
 *
 * @return array{0:bool,1:string}
 */
function sdCommissionPayoutPaid(int $payoutId, int $commissionId, string $reference, int $actorId, string $via = 'manual'): array
{
    $pdo       = Database::getInstance();
    $reference = mb_substr(trim($reference), 0, 80);   // payouts.reference_number is 80
    if ($payoutId <= 0 || $commissionId <= 0 || $reference === '') {
        return [false, 'Missing payout ID, commission ID, or EFT reference number.'];
    }
    $st = $pdo->prepare("SELECT c.status FROM payouts p JOIN commissions c ON c.id = p.commission_id
                         WHERE p.id = ? AND c.id = ? AND p.status IN ('scheduled', 'processing')");   // 0083: this payout, of this commission
    $st->execute([$payoutId, $commissionId]);
    $status = $st->fetchColumn();
    if ($status === false) {
        return [false, 'That payout isn’t waiting to be paid. Nothing was recorded.'];
    }
    if ($via === 'manual' && ($why = sdPayoutsOffReason() ?? sdCommissionDealerPaidBlock($commissionId))) {
        return [false, $why];
    }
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
    $st = $pdo->prepare("SELECT 1 FROM payouts WHERE id = ? AND commission_id = ? AND status IN ('scheduled', 'processing')");
    $st->execute([$payoutId, $commissionId]);
    if (!$st->fetchColumn()) {   // 0083: never a payout that's already paid, or another commission's
        return [false, 'That payout isn’t waiting to be paid.'];
    }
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
