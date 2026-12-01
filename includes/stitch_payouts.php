<?php
/**
 * SalesDesk — Paying brokers through Stitch disbursements (0043): commission payouts and push fee payouts.
 * Spec: docs/decisions/payments-stitch.md §Payouts.
 *
 * Sfiso (1 Dec 2026): a superadmin presses "Pay with Stitch" and Stitch pays the broker's own bank account. Nothing
 * else about paying changes: superadmins only, the step-up code, bank encryption switched on, and four-eyes (the
 * closer of a commission, the broker themself, or whoever pushed the cars can't pay it). Recording an EFT by hand
 * stays available as a backup. Stitch pays from SalesDesk's float account at Stitch, which must hold enough money:
 * a short float pauses the disbursement (shown in Admin → Payouts) until it's topped up.
 *
 *   Pay with Stitch → clientDisbursementCreate (nonce = our payout, so a retried request never pays twice)
 *                   → payout "processing" (commission → processing)
 *   `disbursement` webhook / daily reconcile:
 *       DisbursementCompleted                 → paid (the same steps as an EFT recorded by hand; broker told)
 *       DisbursementError / Cancelled         → failed (broker asked to check their bank details; Retry as before)
 *       DisbursementPaused                    → still processing; superadmins told to top up the float
 *       DisbursementReversed (after paying)   → superadmins told; sorted out by hand
 */

declare(strict_types=1);

require_once __DIR__ . '/stitch.php';
require_once __DIR__ . '/payouts.php';
require_once __DIR__ . '/push_earnings.php';

function sdStitchPayoutsOn(): bool
{
    return sdStitchOn();
}

/** Stitch's bankBeneficiary for one of our bank_accounts rows. @return array{0:bool,1:array|string} */
function sdStitchBeneficiary(array $bank): array
{
    $bankId = sdStitchBankId((string) $bank['bank_name']);
    if ($bankId === null) {
        return [false, 'Stitch can’t pay into “' . $bank['bank_name'] . '” accounts. Pay this one by EFT.'];
    }
    try {
        require_once __DIR__ . '/encryption.php';
        $number = preg_replace('/\D/', '', getBankAccountNumberPlain($bank));
    } catch (Throwable $e) {
        return [false, 'The bank account number couldn’t be read (' . $e->getMessage() . ').'];
    }
    if (strlen((string) $number) < 6) {
        return [false, 'The bank account number looks wrong.'];
    }
    return [true, [
        'name'          => mb_substr((string) $bank['account_holder'], 0, 60),
        'bankId'        => $bankId,
        'accountNumber' => (string) $number,
        'accountType'   => sdStitchAccountType((string) $bank['account_type']),
    ]];
}

/** Can this bank account be paid by Stitch? (For showing the button.) */
function sdStitchCanPayBank(?string $bankName): bool
{
    return $bankName !== null && sdStitchBankId($bankName) !== null;
}

/**
 * Sends one disbursement. @return array{0:bool,1:string} [ok, Stitch's id or the error]
 */
function sdStitchDisburse(string $nonce, int $cents, array $beneficiary, string $reference, string $external, array $payee): array
{
    // Variable types as in Stitch's disbursement guide (docs.stitch.money/payment-products/payouts/disbursements).
    [$ok, $res] = sdStitchGql('payouts', 'mutation CreateDisbursement($amount: MoneyInput!, $type: DisbursementType!, $nonce: String!,
            $externalReference: String, $beneficiaryReference: String!, $name: String!, $accountNumber: String!, $accountType: AccountType,
            $bankId: DisbursementBankBeneficiaryBankId!, $payeeInformation: DisbursementCreateRecipientAccountHolderDetailsInput!) {
        clientDisbursementCreate(input: {
            amount: $amount, nonce: $nonce, externalReference: $externalReference,
            bankBeneficiary: { name: $name, bankId: $bankId, accountNumber: $accountNumber, accountType: $accountType },
            disbursementType: $type, beneficiaryReference: $beneficiaryReference, recipientAccountHolder: $payeeInformation
        }) {
            disbursement { id status { __typename } }
        }
    }', [
        'amount'               => sdStitchMoney($cents),
        'type'                 => 'DEFAULT',
        'nonce'                => $nonce,
        'externalReference'    => $external,
        'beneficiaryReference' => mb_substr($reference, 0, 20),
        'name'                 => $beneficiary['name'],
        'accountNumber'        => $beneficiary['accountNumber'],
        'accountType'          => $beneficiary['accountType'],
        'bankId'               => $beneficiary['bankId'],
        'payeeInformation'     => $payee,
    ]);
    if (!$ok) {
        return [false, $res];
    }
    $id = (string) ($res['clientDisbursementCreate']['disbursement']['id'] ?? '');
    return $id !== '' ? [true, $id] : [false, 'Stitch didn’t return a disbursement id.'];
}

/** The broker as Stitch's recipientAccountHolder. */
function sdStitchPayee(int $brokerId): array
{
    $st = Database::getInstance()->prepare("SELECT u.email, p.first_name, p.last_name, p.phone FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?");
    $st->execute([$brokerId]);
    $u = $st->fetch() ?: [];
    return [
        'payeeId'     => 'broker-' . $brokerId,
        'name'        => trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')) ?: (string) ($u['email'] ?? 'Broker'),
        'email'       => (string) ($u['email'] ?? ''),
        'phoneNumber' => preg_replace('/[^\d+]/', '', (string) ($u['phone'] ?? '')) ?: null,
    ];
}

/**
 * Pay a scheduled commission payout through Stitch. The page has already done step-up and the encryption gate.
 */
function sdStitchSendCommissionPayout(int $payoutId, int $actorId): array
{
    require_once __DIR__ . '/money_controls.php';
    require_once __DIR__ . '/superadmin.php';
    if (!sdStitchPayoutsOn()) {
        return [false, 'Stitch isn’t set up.'];
    }
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can pay brokers.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT p.*, c.status AS commission_status FROM payouts p JOIN commissions c ON c.id = p.commission_id WHERE p.id = ?");
    $st->execute([$payoutId]);
    $p = $st->fetch();
    if (!$p || $p['status'] !== 'scheduled' || $p['commission_status'] !== 'scheduled' || !empty($p['provider_ref'])) {
        return [false, 'That payout isn’t waiting to be paid.'];
    }
    $commissionId = (int) $p['commission_id'];
    if (($why = sdConfirmationBlock($commissionId, 'processing')) || ($why = sdFourEyesViolation($commissionId, $actorId, 'processing'))) {
        writeAuditLog('commission.four_eyes_blocked', 'commission', $commissionId, null, ['attempted' => 'stitch_pay'], $actorId);
        return [false, $why];
    }
    $b = $pdo->prepare("SELECT * FROM bank_accounts WHERE id = ?");
    $b->execute([(int) $p['bank_account_id']]);
    $bank = $b->fetch();
    if (!$bank) {
        return [false, 'The broker’s bank account is missing.'];
    }
    [$ok, $ben] = sdStitchBeneficiary($bank);
    if (!$ok) {
        return [false, $ben];
    }
    $cents = (int) round(((float) $p['amount']) * 100);
    [$ok, $did] = sdStitchDisburse('sd-payout-' . $payoutId . '-' . (int) $p['retry_count'], $cents, $ben, 'SalesDesk commission',
        'payout:' . $payoutId, sdStitchPayee((int) $p['broker_id']));
    if (!$ok) {
        return [false, 'Stitch didn’t accept the payout. Nothing was sent. ' . $did];
    }
    if (!transitionCommissionStatus($commissionId, 'processing', $actorId, 'Sent to Stitch ' . $did)) {
        error_log('[SalesDesk Stitch] payout #' . $payoutId . ' sent (' . $did . ') but the commission did not move to processing');
    }
    $pdo->prepare("UPDATE payouts SET status = 'processing', provider = 'stitch', provider_ref = ?, provider_status = 'DisbursementPending', provider_by = ? WHERE id = ?")
        ->execute([$did, $actorId, $payoutId]);
    writeAuditLog('payout.sent_stitch', 'payout', $payoutId, ['status' => 'scheduled'], ['status' => 'processing', 'disbursement' => $did, 'amount_cents' => $cents], $actorId);
    return [true, 'Sent to Stitch. It’s marked paid (and the broker told) when the bank confirms, usually the same day.'];
}

/** Pay a scheduled push fee payout through Stitch. */
function sdStitchSendPushPayout(int $payoutId, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!sdStitchPayoutsOn() || !sdPushPayoutStitchCols()) {
        return [false, 'Stitch isn’t set up.'];
    }
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can pay brokers.'];
    }
    $po = sdPushPayoutFind($payoutId);
    if (!$po || $po['status'] !== 'scheduled' || !empty($po['provider_ref'])) {
        return [false, 'That payout isn’t waiting to be paid.'];
    }
    if ($why = sdPushPayoutBlock($payoutId, $actorId)) {
        writeAuditLog('push_payout.four_eyes_blocked', 'push_payout', $payoutId, null, ['attempted' => 'stitch_pay'], $actorId);
        return [false, $why];
    }
    $pdo = Database::getInstance();
    $b = $pdo->prepare("SELECT * FROM bank_accounts WHERE id = ?");
    $b->execute([(int) $po['bank_account_id']]);
    $bank = $b->fetch();
    if (!$bank) {
        return [false, 'The broker’s bank account is missing.'];
    }
    [$ok, $ben] = sdStitchBeneficiary($bank);
    if (!$ok) {
        return [false, $ben];
    }
    [$ok, $did] = sdStitchDisburse('sd-push-payout-' . $payoutId . '-' . (int) $po['retry_count'], (int) $po['net_cents'], $ben, 'SalesDesk push fees',
        'push_payout:' . $payoutId, sdStitchPayee((int) $po['broker_user_id']));
    if (!$ok) {
        return [false, 'Stitch didn’t accept the payout. Nothing was sent. ' . $did];
    }
    $pdo->prepare("UPDATE push_payouts SET status = 'processing', provider = 'stitch', provider_ref = ?, provider_status = 'DisbursementPending', provider_by = ? WHERE id = ?")
        ->execute([$did, $actorId, $payoutId]);
    writeAuditLog('push_payout.sent_stitch', 'push_payout', $payoutId, ['status' => 'scheduled'], ['status' => 'processing', 'disbursement' => $did], $actorId);
    return [true, 'Sent to Stitch. It’s marked paid (and the broker told) when the bank confirms, usually the same day.'];
}

/** Applies a disbursement's state to whichever payout it pays. */
function sdStitchApplyDisbursement(string $disbursementId, string $state, string $reason = ''): string
{
    $pdo  = Database::getInstance();
    $kind = 'commission';
    $st   = $pdo->prepare("SELECT * FROM payouts WHERE provider = 'stitch' AND provider_ref = ? LIMIT 1");
    $st->execute([$disbursementId]);
    $p = $st->fetch();
    if (!$p && sdPushPayoutStitchCols()) {
        $st = $pdo->prepare("SELECT * FROM push_payouts WHERE provider = 'stitch' AND provider_ref = ? LIMIT 1");
        $st->execute([$disbursementId]);
        $p    = $st->fetch();
        $kind = 'push';
    }
    if (!$p) {
        return 'ignored: not one of ours';
    }
    $table = $kind === 'push' ? 'push_payouts' : 'payouts';
    $pdo->prepare("UPDATE {$table} SET provider_status = ? WHERE id = ?")->execute([mb_substr($state, 0, 60), (int) $p['id']]);
    $actor = (int) ($p['provider_by'] ?? 0);
    $ref   = 'Stitch ' . substr($disbursementId, -12);

    if ($state === 'DisbursementCompleted') {
        if ($p['status'] !== 'processing') {
            return 'ignored: payout is ' . $p['status'];
        }
        [$ok, $msg] = $kind === 'push'
            ? sdPushPayoutMarkPaid((int) $p['id'], $ref, $actor, 'stitch')
            : sdCommissionPayoutPaid((int) $p['id'], (int) $p['commission_id'], $ref, $actor, 'stitch');
        return ($ok ? 'paid' : 'not applied: ' . $msg);
    }
    if (in_array($state, ['DisbursementError', 'DisbursementCancelled'], true)) {
        if (!in_array($p['status'], ['processing', 'scheduled'], true)) {
            return 'ignored: payout is ' . $p['status'];
        }
        $why = 'Stitch could not pay it' . ($reason !== '' ? ' (' . $reason . ')' : '') . '. Check the bank details.';
        [$ok, $msg] = $kind === 'push'
            ? sdPushPayoutMarkFailed((int) $p['id'], $why, $actor)
            : sdCommissionPayoutFailed((int) $p['id'], (int) $p['commission_id'], $why, $actor);
        return $ok ? 'failed' : 'not applied: ' . $msg;
    }
    if ($state === 'DisbursementPaused') {
        sdStitchNotifyAdmins('A payout is paused: top up the Stitch float',
            'Stitch paused a ' . ($kind === 'push' ? 'push fee' : 'commission') . ' payout because SalesDesk’s Stitch float is short. Top it up and Stitch pays it automatically.');
        return 'paused';
    }
    if ($state === 'DisbursementReversed') {
        sdStitchNotifyAdmins('A payout was reversed by the bank',
            'The bank returned a ' . ($kind === 'push' ? 'push fee' : 'commission') . ' payout Stitch had paid (' . $ref . '). Contact the broker and pay it again by hand.');
        writeAuditLog($kind === 'push' ? 'push_payout.reversed' : 'payout.reversed', $kind === 'push' ? 'push_payout' : 'payout', (int) $p['id'], null, ['disbursement' => $disbursementId], null);
        return 'reversed';
    }
    return 'noted: ' . $state;
}

function sdStitchNotifyAdmins(string $title, string $body): void
{
    require_once __DIR__ . '/stitch_payments.php';
    sdStitchNotifySuperadmins($title, $body, '/app/admin/payouts');
}

/** A `disbursement` webhook. */
function sdStitchHandleDisbursementEvent(array $payload): string
{
    $node = $payload['data']['client']['disbursements']['node'] ?? null;
    $flat = sdStitchFlatten($payload);
    $id   = is_array($node) && !empty($node['id']) ? (string) $node['id'] : sdStitchPick($flat, ['id']);
    $state = sdStitchState($flat, ['DisbursementPending', 'DisbursementSubmitted', 'DisbursementCompleted', 'DisbursementError',
                                   'DisbursementPaused', 'DisbursementCancelled', 'DisbursementReversed']);
    if (!$id || !$state) {
        return 'ignored: no disbursement state';
    }
    $reason = (string) (sdStitchPick($flat, ['reason']) ?? '');
    return sdStitchApplyDisbursement($id, $state, $reason);
}

/** Daily: ask Stitch about payouts still processing (a webhook may have been missed). */
function sdStitchReconcilePayouts(): array
{
    if (!sdStitchOn()) {
        return ['Stitch payouts: not set up; nothing to do.'];
    }
    $pdo  = Database::getInstance();
    $rows = $pdo->query("SELECT provider_ref FROM payouts WHERE provider = 'stitch' AND status = 'processing' AND provider_ref IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    if (sdPushPayoutStitchCols()) {
        $rows = array_merge($rows, $pdo->query("SELECT provider_ref FROM push_payouts WHERE provider = 'stitch' AND status = 'processing' AND provider_ref IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN));
    }
    $lines = [];
    foreach ($rows as $did) {
        [$ok, $res] = sdStitchGql('payouts', 'query D($id: ID!) { node(id: $id) { ... on Disbursement { id status { __typename } } } }', ['id' => (string) $did]);
        if (!$ok) {
            $lines[] = '  ' . $did . ': ' . $res;
            continue;
        }
        $state = (string) ($res['node']['status']['__typename'] ?? '');
        if ($state !== '' && !in_array($state, ['DisbursementPending', 'DisbursementSubmitted'], true)) {
            $lines[] = '  ' . $did . ': ' . $state . ' → ' . sdStitchApplyDisbursement((string) $did, $state);
        }
    }
    $lines[] = 'Stitch payouts: ' . count($rows) . ' still processing checked.';
    return $lines;
}

/** A short label for a disbursement's state (Admin → Payouts). */
function sdStitchDisbursementLabel(string $state): string
{
    return match ($state) {
        'DisbursementSubmitted' => 'Stitch: with the bank',
        'DisbursementPaused'    => 'Stitch: paused, top up the float',
        'DisbursementCompleted' => 'Stitch: paid',
        default                 => 'Sent to Stitch',
    };
}
