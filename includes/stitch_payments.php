<?php
/**
 * SalesDesk — Paying online through Stitch (0043): push credit top-ups, Enterprise invoices and commission invoices.
 * Spec: docs/decisions/payments-stitch.md.
 *
 *   1. The customer presses "Pay now" (POST /app/billing/stitch-pay) → sdStitchStartPayment(): a Stitch payment
 *      request for exactly what's owed, our own reference (externalReference), and a return address.
 *   2. They pay on Stitch's page (Pay by Bank, or card where the Stitch client has it) and come back to
 *      /app/billing/stitch-return?ref=…
 *   3. SalesDesk asks Stitch for the payment's state (never trusting the return address's query string) — on return,
 *      on every `payment` webhook, and in the daily reconcile — and when Stitch says it's complete for the full
 *      amount, it's applied once: the top-up's credit is added, the invoice is marked paid, or the commission is
 *      recorded as paid by the dealer.
 *
 * EFT stays possible for all three (the invoice still shows the bank details).
 */

declare(strict_types=1);

require_once __DIR__ . '/stitch.php';

const SD_STITCH_PAY_EXPIRE_HOURS = 24;   // a payment request lives this long
const SD_STITCH_PAY_REUSE_MIN    = 30;   // pressing Pay again within this reuses the same request

/** Online payment possible right now? */
function sdStitchPaymentsOn(): bool
{
    return sdStitchOn();
}

/** The commission invoice number the dealer was emailed (sendDealerCommissionInvoice()). */
function sdCommissionInvoiceNumber(array $c): string
{
    $year = date('Y', strtotime((string) ($c['created_at'] ?? 'now')) ?: time());
    return getPlatformConfig('invoice_number_prefix', 'INV') . '-' . $year . '-' . str_pad((string) (int) $c['id'], 5, '0', STR_PAD_LEFT);
}

/**
 * What a payment is for, if it can be paid now.
 *
 * @return array{ok:bool, why:string, amount_cents:int, reference:string, label:string, back:string, row:?array}
 */
function sdStitchPayTarget(string $purpose, int $id): array
{
    $out = ['ok' => false, 'why' => 'That can’t be paid online.', 'amount_cents' => 0, 'reference' => '', 'label' => '', 'back' => '/', 'row' => null];
    $pdo = Database::getInstance();
    if ($purpose === 'topup') {
        require_once __DIR__ . '/credit.php';
        $t = sdCreditTopup($id);
        if (!$t) {
            return $out;
        }
        $out['row']  = $t;
        $out['back'] = sdCreditPagePath((string) $t['owner_type']);
        $out['label'] = 'Push credit, invoice ' . $t['invoice_number'];
        if ($t['status'] !== 'awaiting') {
            $out['why'] = $t['status'] === 'paid' ? 'This top-up is already paid.' : 'This top-up was cancelled.';
            return $out;
        }
        return ['ok' => true, 'why' => '', 'amount_cents' => (int) $t['amount_cents'], 'reference' => (string) $t['invoice_number'],
                'label' => 'Push credit, invoice ' . $t['invoice_number'], 'back' => $out['back'], 'row' => $t];
    }
    if ($purpose === 'invoice') {
        require_once __DIR__ . '/invoicing.php';
        $inv = sdInvoice($id);
        if (!$inv) {
            return $out;
        }
        $out['row']  = $inv;
        $out['back'] = '/app/billing/invoice?id=' . $id;
        $out['label'] = 'SalesDesk invoice ' . $inv['invoice_number'];
        if ($inv['status'] !== 'open') {
            $out['why'] = $inv['status'] === 'paid' ? 'This invoice is already paid.' : 'This invoice was cancelled.';
            return $out;
        }
        return ['ok' => true, 'why' => '', 'amount_cents' => (int) $inv['amount_cents'], 'reference' => (string) $inv['invoice_number'],
                'label' => 'SalesDesk invoice ' . $inv['invoice_number'], 'back' => $out['back'], 'row' => $inv];
    }
    if ($purpose === 'commission') {
        $cols = 'c.id, c.dealer_id, c.status, c.gross_amount, c.created_at, c.broker_id'
              . (sdStitchReady() ? ', c.dealer_paid_at, c.dealer_paid_reference' : ', NULL AS dealer_paid_at, NULL AS dealer_paid_reference')
              . (function_exists('sdPhase3Ready') && sdPhase3Ready() ? ', c.dealer_confirmation' : ", 'not_required' AS dealer_confirmation");
        $st = $pdo->prepare("SELECT {$cols}, cars.year, cars.make, cars.model FROM commissions c JOIN leads l ON l.id = c.lead_id JOIN cars ON cars.id = l.car_id WHERE c.id = ?");
        $st->execute([$id]);
        $c = $st->fetch();
        if (!$c) {
            return $out;
        }
        $out['row']  = $c;
        $out['back'] = '/app/billing/commission?id=' . $id;
        $out['label'] = 'Commission, invoice ' . sdCommissionInvoiceNumber($c);
        if (!empty($c['dealer_paid_at'])) {
            $out['why'] = 'This commission invoice is already paid.';
            return $out;
        }
        if (($c['dealer_confirmation'] ?? '') === 'pending') {
            $out['why'] = 'Confirm the sale first; the invoice is issued once you do.';
            return $out;
        }
        if ($c['broker_id'] === null && $c['status'] === 'paid') {
            $out['why'] = 'This commission invoice is already settled.';
            return $out;
        }
        $num = sdCommissionInvoiceNumber($c);
        return ['ok' => true, 'why' => '', 'amount_cents' => (int) round(((float) $c['gross_amount']) * 100), 'reference' => $num,
                'label' => 'Commission, invoice ' . $num . ' (' . trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model']) . ')', 'back' => $out['back'], 'row' => $c];
    }
    return $out;
}

/**
 * Starts (or reuses) a payment request. The caller has already checked this person may pay it.
 *
 * @return array{0:bool,1:string,2:?string} [ok, message, URL to send them to]
 */
function sdStitchStartPayment(string $purpose, int $id, int $userId): array
{
    if (!sdStitchPaymentsOn()) {
        return [false, 'Paying online isn’t switched on yet. Please pay by EFT using the details on the invoice.', null];
    }
    $tgt = sdStitchPayTarget($purpose, $id);
    if (!$tgt['ok']) {
        return [false, $tgt['why'], null];
    }
    if ($tgt['amount_cents'] < 100) {
        return [false, 'Amounts under R1 can’t be paid online.', null];
    }
    $pdo = Database::getInstance();
    // Pressed Pay twice? Send them back to the same request rather than opening a second one.
    $st = $pdo->prepare("SELECT * FROM stitch_payments WHERE purpose = ? AND purpose_id = ? AND user_id = ? AND status IN ('started','pending')
                         AND amount_cents = ? AND url IS NOT NULL AND created_at > NOW() - INTERVAL " . SD_STITCH_PAY_REUSE_MIN . " MINUTE ORDER BY id DESC LIMIT 1");
    $st->execute([$purpose, $id, $userId, $tgt['amount_cents']]);
    if ($p = $st->fetch()) {
        return [true, '', sdStitchRedirectUrl((string) $p['url'], (string) $p['external_reference'])];
    }

    $ref = generateUuidV4();
    [$ok, $res] = sdStitchGql('payments', 'mutation CreatePaymentRequest($amount: MoneyInput!, $payerReference: String!, $beneficiaryReference: String!,
            $externalReference: String, $expireAt: Date, $payerInformation: PayerInformationInput) {
        clientPaymentInitiationRequestCreate(input: { amount: $amount, payerReference: $payerReference, beneficiaryReference: $beneficiaryReference,
            externalReference: $externalReference, expireAt: $expireAt, payerInformation: $payerInformation }) {
            paymentInitiationRequest { id url }
        }
    }', [
        'amount'               => sdStitchMoney($tgt['amount_cents']),
        'payerReference'       => 'SalesDesk',                                   // on the payer's statement (max 12)
        'beneficiaryReference' => mb_substr($tgt['reference'], 0, 20),           // on SalesDesk's statement (max 20)
        'externalReference'    => $ref,
        'expireAt'             => gmdate('Y-m-d\TH:i:s.000\Z', time() + SD_STITCH_PAY_EXPIRE_HOURS * 3600),
        'payerInformation'     => ['payerId' => 'user-' . $userId],
    ]);
    if (!$ok) {
        error_log('[SalesDesk Stitch] payment request for ' . $purpose . ' #' . $id . ': ' . $res);
        return [false, 'Paying online isn’t available right now. Please try again in a few minutes, or pay by EFT using the details on the invoice.', null];
    }
    $req = (array) ($res['clientPaymentInitiationRequestCreate']['paymentInitiationRequest'] ?? []);
    if (empty($req['id']) || empty($req['url'])) {
        return [false, 'Stitch didn’t return a payment page. Please pay by EFT.', null];
    }
    $pdo->prepare("INSERT INTO stitch_payments (external_reference, stitch_id, purpose, purpose_id, amount_cents, status, url, user_id, created_at)
                   VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, NOW())")
        ->execute([$ref, (string) $req['id'], $purpose, $id, $tgt['amount_cents'], (string) $req['url'], $userId]);
    writeAuditLog('stitch.payment_started', 'stitch_payment', (int) $pdo->lastInsertId(), null,
        ['purpose' => $purpose, 'purpose_id' => $id, 'amount_cents' => $tgt['amount_cents'], 'stitch_id' => $req['id']], $userId);
    return [true, '', sdStitchRedirectUrl((string) $req['url'], $ref)];
}

/** Stitch's payment page plus where to send the customer afterwards. */
function sdStitchRedirectUrl(string $url, string $ref): string
{
    $back = rtrim(SITE_URL, '/') . '/app/billing/stitch-return?ref=' . rawurlencode($ref);
    return $url . (str_contains($url, '?') ? '&' : '?') . 'redirect_uri=' . rawurlencode($back);
}

function sdStitchPaymentByRef(string $ref): ?array
{
    if (!sdStitchReady() || !preg_match('/^[0-9a-f\-]{36}$/', $ref)) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM stitch_payments WHERE external_reference = ?");
    $st->execute([$ref]);
    return $st->fetch() ?: null;
}

/**
 * Asks Stitch what happened to a payment request.
 *
 * @return array{0:bool,1:array|string} [ok, ['state' => complete|pending|cancelled|expired, 'amount_cents' => ?int, 'payer_bank' => ?string] or error]
 */
function sdStitchPaymentState(string $stitchId): array
{
    [$ok, $res] = sdStitchGql('payments', 'query GetPaymentRequestStatus($id: ID!) {
        node(id: $id) {
            ... on PaymentInitiationRequest {
                id externalReference
                state {
                    __typename
                    ... on PaymentInitiationRequestCompleted { date amount payer { ... on PaymentInitiationBankAccountPayer { bankId } } }
                    ... on PaymentInitiationRequestCancelled { date reason }
                    ... on PaymentInitiationRequestExpired { date }
                }
            }
        }
    }', ['id' => $stitchId]);
    if (!$ok) {
        return [false, $res];
    }
    $state = (array) ($res['node']['state'] ?? []);
    $type  = (string) ($state['__typename'] ?? '');
    return [true, [
        'state' => match ($type) {
            'PaymentInitiationRequestCompleted' => 'complete',
            'PaymentInitiationRequestCancelled' => 'cancelled',
            'PaymentInitiationRequestExpired'   => 'expired',
            default                             => 'pending',
        },
        'amount_cents' => isset($state['amount']) ? sdStitchCents($state['amount']) : null,
        'payer_bank'   => isset($state['payer']['bankId']) ? (string) $state['payer']['bankId'] : null,
        'reason'       => (string) ($state['reason'] ?? ''),
    ]];
}

/**
 * Brings one payment up to date with Stitch and applies it when complete. Safe to call any number of times.
 *
 * @return string what happened (for logs and the return page)
 */
function sdStitchSyncPayment(array $p): string
{
    if (in_array($p['status'], ['complete', 'cancelled', 'expired', 'failed'], true) && ($p['status'] !== 'complete' || $p['applied_at'])) {
        return $p['status'];
    }
    if (empty($p['stitch_id'])) {
        return 'no Stitch id';
    }
    [$ok, $st] = sdStitchPaymentState((string) $p['stitch_id']);
    if (!$ok) {
        return 'error: ' . $st;
    }
    $pdo = Database::getInstance();
    if ($st['state'] === 'pending') {
        return 'pending';
    }
    if ($st['state'] !== 'complete') {
        $pdo->prepare("UPDATE stitch_payments SET status = ?, error = ?, completed_at = NOW() WHERE id = ? AND status IN ('started','pending')")
            ->execute([$st['state'], mb_substr($st['reason'], 0, 255) ?: null, (int) $p['id']]);
        return $st['state'];
    }
    if ($st['amount_cents'] !== null && abs($st['amount_cents'] - (int) $p['amount_cents']) > 1) {
        $pdo->prepare("UPDATE stitch_payments SET status = 'failed', error = ?, completed_at = NOW() WHERE id = ?")
            ->execute(['Amount ' . $st['amount_cents'] . ' ≠ ' . $p['amount_cents'], (int) $p['id']]);
        error_log('[SalesDesk Stitch] payment #' . $p['id'] . ' amount mismatch: ' . $st['amount_cents'] . ' vs ' . $p['amount_cents']);
        return 'failed: amount mismatch';
    }
    // Claim it: only one caller (return page, webhook, reconcile) applies a payment.
    $claim = $pdo->prepare("UPDATE stitch_payments SET status = 'complete', payer_bank = ?, completed_at = COALESCE(completed_at, NOW()), applied_at = NOW()
                            WHERE id = ? AND applied_at IS NULL");
    $claim->execute([$st['payer_bank'], (int) $p['id']]);
    if ($claim->rowCount() !== 1) {
        return 'complete';
    }
    $result = sdStitchApplyPayment($p);
    if (str_starts_with($result, 'not applied')) {
        // The money arrived but what it was for changed meanwhile (e.g. a top-up was cancelled): a person sorts it out.
        $pdo->prepare("UPDATE stitch_payments SET error = ? WHERE id = ?")->execute([mb_substr($result, 0, 255), (int) $p['id']]);
        sdStitchNotifySuperadmins('Online payment needs a look',
            'Stitch payment ' . substr((string) $p['stitch_id'], -12) . ' (' . formatZAR(((int) $p['amount_cents']) / 100) . ', ' . $p['purpose'] . ' #' . $p['purpose_id']
            . ') was received but couldn’t be applied: ' . $result . '. Apply or refund it by hand.', '/app/admin/stitch');
    }
    writeAuditLog('stitch.payment_complete', 'stitch_payment', (int) $p['id'], null,
        ['purpose' => $p['purpose'], 'purpose_id' => (int) $p['purpose_id'], 'amount_cents' => (int) $p['amount_cents'], 'result' => $result], null);
    return 'complete: ' . $result;
}

/** Credits what a completed payment was for. */
function sdStitchApplyPayment(array $p): string
{
    $ref = 'Stitch ' . substr((string) $p['stitch_id'], -12);
    $id  = (int) $p['purpose_id'];
    if ($p['purpose'] === 'topup') {
        require_once __DIR__ . '/credit.php';
        [$ok, $msg] = sdCreditTopupMarkPaid($id, $ref, 0, 'stitch');
        return ($ok ? 'credit added' : 'not applied: ') . ($ok ? '' : $msg);
    }
    if ($p['purpose'] === 'invoice') {
        require_once __DIR__ . '/invoicing.php';
        [$ok, $msg] = sdMarkInvoicePaid($id, $ref, 0, 'stitch');
        return ($ok ? 'invoice paid' : 'not applied: ') . ($ok ? '' : $msg);
    }
    if ($p['purpose'] === 'commission') {
        $pdo = Database::getInstance();
        $up  = $pdo->prepare("UPDATE commissions SET dealer_paid_at = NOW(), dealer_paid_reference = ?, dealer_paid_via = 'stitch' WHERE id = ? AND dealer_paid_at IS NULL");
        $up->execute([$ref, $id]);
        if ($up->rowCount() !== 1) {
            return 'not applied: already recorded';
        }
        writeAuditLog('commission.dealer_paid', 'commission', $id, null, ['reference' => $ref, 'via' => 'stitch', 'amount_cents' => (int) $p['amount_cents']], null);
        sdStitchNotifySuperadmins('Commission invoice paid online',
            'A dealership paid commission invoice ' . sdCommissionInvoiceNumber(['id' => $id, 'created_at' => $pdo->query('SELECT created_at FROM commissions WHERE id = ' . $id)->fetchColumn()])
            . ' (' . formatZAR(((int) $p['amount_cents']) / 100) . ') through Stitch.', '/app/admin/payouts');
        return 'commission recorded as paid';
    }
    return 'unknown purpose';
}

function sdStitchNotifySuperadmins(string $title, string $body, string $link): void
{
    try {
        $pdo = Database::getInstance();
        $ids = $pdo->query("SELECT id FROM users WHERE role = 'admin' AND status = 'active' AND " . 'is_superadmin = 1')->fetchAll(PDO::FETCH_COLUMN);
        $ins = $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'stitch', ?, ?, ?, NOW())");
        foreach ($ids as $uid) {
            $ins->execute([(int) $uid, $title, $body, json_encode(['link' => $link])]);
        }
    } catch (Throwable) {
    }
}

/** A `payment` webhook: find our payment by Stitch's id (or our reference) and sync it with Stitch. */
function sdStitchHandlePaymentEvent(array $payload): string
{
    $flat = sdStitchFlatten($payload);
    $sid  = sdStitchPick($flat, ['paymentInitiationRequests.node.id']) ?? null;
    $node = $payload['data']['client']['paymentInitiationRequests']['node'] ?? null;
    if (is_array($node) && !empty($node['id'])) {
        $sid = (string) $node['id'];
    }
    $ext = is_array($node) && !empty($node['externalReference']) ? (string) $node['externalReference'] : sdStitchPick($flat, ['externalReference']);
    $pdo = Database::getInstance();
    $p   = null;
    if ($sid) {
        $st = $pdo->prepare("SELECT * FROM stitch_payments WHERE stitch_id = ? LIMIT 1");
        $st->execute([$sid]);
        $p = $st->fetch() ?: null;
    }
    if (!$p && $ext) {
        $p = sdStitchPaymentByRef($ext);
    }
    if (!$p) {
        return 'ignored: not one of ours';
    }
    return sdStitchSyncPayment($p);
}

/** Daily: catch up on payments whose webhook never arrived; expire abandoned ones. */
function sdStitchReconcilePayments(): array
{
    if (!sdStitchOn()) {
        return ['Stitch payments: not set up; nothing to do.'];
    }
    $pdo   = Database::getInstance();
    $lines = [];
    $n = 0;
    foreach ($pdo->query("SELECT * FROM stitch_payments WHERE status IN ('started','pending') AND created_at < NOW() - INTERVAL 10 MINUTE
                          AND created_at > NOW() - INTERVAL 3 DAY ORDER BY id LIMIT 200")->fetchAll() as $p) {
        $r = sdStitchSyncPayment($p);
        if ($r !== 'pending') {
            $lines[] = '  payment #' . $p['id'] . ' (' . $p['purpose'] . ' #' . $p['purpose_id'] . '): ' . $r;
        }
        $n++;
    }
    $exp = $pdo->exec("UPDATE stitch_payments SET status = 'expired', completed_at = NOW() WHERE status IN ('started','pending') AND created_at <= NOW() - INTERVAL 3 DAY");
    $lines[] = 'Stitch payments: ' . $n . ' checked with Stitch, ' . (int) $exp . ' expired.';
    return $lines;
}

/** Recent online payments (Admin → Stitch). */
function sdStitchRecentPayments(int $limit = 30): array
{
    if (!sdStitchReady()) {
        return [];
    }
    return Database::getInstance()->query("SELECT p.*, u.email FROM stitch_payments p LEFT JOIN users u ON u.id = p.user_id ORDER BY p.id DESC LIMIT " . max(1, min(200, $limit)))->fetchAll();
}

/** The latest online payment for something (to show "paid online" / "payment on its way"). */
function sdStitchLatestPayment(string $purpose, int $id): ?array
{
    if (!sdStitchReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM stitch_payments WHERE purpose = ? AND purpose_id = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$purpose, $id]);
    return $st->fetch() ?: null;
}
