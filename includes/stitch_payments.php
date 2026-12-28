<?php
/**
 * SalesDesk — Paying online through Stitch (0043): push credit top-ups, Enterprise invoices and commission invoices.
 * Spec: docs/decisions/payments-stitch.md.
 *
 *   1. The customer presses "Pay now" (POST /app/billing/stitch-pay) → sdStitchStartPayment(): a Stitch Express
 *      payment link (POST /api/v1/payment-links) for exactly what's owed, with our own reference (merchantReference).
 *   2. They pay on Stitch's page (card, Capitec Pay and whatever else the Stitch account offers) and come back to
 *      /app/billing/stitch-return (the session remembers which payment).
 *   3. It's applied once, by whichever comes first: the payment.paid webhook (signed, so its amount is trusted), the
 *      return page or the daily reconcile (both ask Stitch: GET /api/v1/payment-links/{id}). Only for the full amount:
 *      the top-up's credit is added, the invoice is marked paid, or the commission is recorded as paid by the dealer.
 *
 * EFT stays possible for all three (the invoice still shows the bank details).
 */

declare(strict_types=1);

require_once __DIR__ . '/stitch.php';
require_once __DIR__ . '/account_payments.php';   // 0079: online payment is off until a superadmin switches it on

const SD_STITCH_PAY_EXPIRE_HOURS = 24;   // a payment link lives this long
const SD_STITCH_PAY_REUSE_MIN    = 30;   // pressing Pay again within this reuses the same link

/** Online payment possible right now? */
function sdStitchPaymentsOn(): bool
{
    return sdStitchOn() && sdOnlinePaymentsOn();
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
        $out['label'] = 'Listing credit, invoice ' . $t['invoice_number'];
        if ($t['status'] !== 'awaiting') {
            $out['why'] = $t['status'] === 'paid' ? 'This top-up is already paid.' : 'This top-up was cancelled.';
            return $out;
        }
        return ['ok' => true, 'why' => '', 'amount_cents' => sdCreditTopupTotal($t), 'reference' => (string) $t['invoice_number'],
                'label' => 'Listing credit, invoice ' . $t['invoice_number'], 'back' => $out['back'], 'row' => $t];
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
 * Starts (or reuses) a payment link. The caller has already checked this person may pay it.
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
    // Pressed Pay twice? Send them back to the same link rather than opening a second one.
    $st = $pdo->prepare("SELECT * FROM stitch_payments WHERE purpose = ? AND purpose_id = ? AND user_id = ? AND status IN ('started','pending')
                         AND amount_cents = ? AND url IS NOT NULL AND created_at > NOW() - INTERVAL " . SD_STITCH_PAY_REUSE_MIN . " MINUTE ORDER BY id DESC LIMIT 1");
    $st->execute([$purpose, $id, $userId, $tgt['amount_cents']]);
    if ($p = $st->fetch()) {
        sdStitchRememberPayment((string) $p['external_reference']);
        return [true, '', sdStitchRedirectUrl((string) $p['url'], (string) $p['external_reference'])];
    }

    $u = $pdo->prepare("SELECT u.email, p.first_name, p.last_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?");
    $u->execute([$userId]);
    $u = $u->fetch() ?: [];
    $ref = generateUuidV4();   // our merchantReference (letters, digits and hyphens: what Stitch allows)
    $body = [
        'amount'            => $tgt['amount_cents'],
        'payerName'         => sdStitchPayerName($u),
        'merchantReference' => $ref,
        'expiresAt'         => gmdate('Y-m-d\TH:i:s.000\Z', time() + SD_STITCH_PAY_EXPIRE_HOURS * 3600),
    ];
    if (!empty($u['email']) && filter_var($u['email'], FILTER_VALIDATE_EMAIL)) {
        $body['payerEmailAddress'] = (string) $u['email'];
    }
    [$ok, $res] = sdStitchApi('payments', 'POST', '/api/v1/payment-links', $body);
    if (!$ok) {
        error_log('[SalesDesk Stitch] payment link for ' . $purpose . ' #' . $id . ': ' . $res);
        sdStitchLogProblem('payment link', $purpose . ' #' . $id, $res, array_diff_key($body, ['payerName' => 1, 'payerEmailAddress' => 1]));
        return [false, sdStitchRefusalMessage('Paying online isn’t available right now. Please try again in a few minutes, or pay by EFT using the details on the invoice.', $res), null];
    }
    $link = (array) ($res['payment'] ?? $res);
    if (empty($link['id']) || empty($link['link'])) {
        return [false, 'Stitch didn’t return a payment page. Please pay by EFT.', null];
    }
    $pdo->prepare("INSERT INTO stitch_payments (external_reference, stitch_id, purpose, purpose_id, amount_cents, status, url, user_id, created_at)
                   VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, NOW())")
        ->execute([$ref, (string) $link['id'], $purpose, $id, $tgt['amount_cents'], (string) $link['link'], $userId]);
    writeAuditLog('stitch.payment_started', 'stitch_payment', (int) $pdo->lastInsertId(), null,
        ['purpose' => $purpose, 'purpose_id' => $id, 'amount_cents' => $tgt['amount_cents'], 'stitch_id' => $link['id']], $userId);
    sdStitchRememberPayment($ref);
    return [true, '', sdStitchRedirectUrl((string) $link['link'], $ref)];
}

/** Stitch wants 3 to 40 characters for the payer's name. */
function sdStitchPayerName(array $u): string
{
    $name = trim((string) ($u['first_name'] ?? '') . ' ' . (string) ($u['last_name'] ?? ''));
    if (mb_strlen($name) < 3) {
        $name = (string) strstr((string) ($u['email'] ?? ''), '@', true) ?: 'SalesDesk customer';
    }
    $name = mb_substr($name, 0, 40);
    return mb_strlen($name) < 3 ? 'SalesDesk customer' : $name;
}

/**
 * The return address is registered with Stitch exactly, so it can't carry our reference: the session remembers which
 * payment this person just started, and the return page looks it up there.
 */
function sdStitchRememberPayment(string $ref): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['stitch_return'] = ['payment', $ref];   // the latest thing sent to Stitch wins
    }
}

/** Stitch's payment page plus where to send the customer afterwards. ($ref kept for callers; the session carries it.) */
function sdStitchRedirectUrl(string $url, string $ref = ''): string
{
    return sdStitchWithReturn($url);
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
 * Asks Stitch what happened to a payment link (GET /api/v1/payment-links/{id}).
 *
 * @return array{0:bool,1:array|string} [ok, ['state' => complete|pending|cancelled|expired, 'amount_cents' => ?int, 'payment_id' => ?string] or error]
 */
function sdStitchPaymentState(string $stitchId): array
{
    [$ok, $res] = sdStitchApi('payments', 'GET', '/api/v1/payment-links/' . rawurlencode($stitchId));
    if (!$ok) {
        return [false, $res];
    }
    $link = (array) ($res['payment'] ?? $res['paymentLink'] ?? $res);
    return [true, [
        'state' => match (strtoupper((string) ($link['status'] ?? ''))) {
            'PAID'      => 'complete',
            'CANCELLED' => 'cancelled',
            'EXPIRED'   => 'expired',
            default     => 'pending',
        },
        'amount_cents' => isset($link['amount']) && is_numeric($link['amount']) ? (int) $link['amount'] : null,
        'payment_id'   => !empty($link['paymentId']) ? (string) $link['paymentId'] : null,
        'reason'       => '',
    ]];
}

/**
 * Brings one payment up to date with Stitch and applies it when complete. Safe to call any number of times.
 * $known: the state from a verified payment.paid webhook (signature checked), so the webhook needn't call Stitch back.
 *
 * @return string what happened (for logs and the return page)
 */
function sdStitchSyncPayment(array $p, ?array $known = null): string
{
    if ($p['applied_at']) {
        return 'complete';
    }
    // Finished here already? Only a payment.paid webhook can still change that: Stitch treats PAID as final, even for a
    // link that expired or was cancelled meanwhile.
    if (in_array($p['status'], ['cancelled', 'expired', 'failed'], true) && ($known['state'] ?? '') !== 'complete') {
        return $p['status'];
    }
    if (empty($p['stitch_id'])) {
        return 'no Stitch id';
    }
    if ($known !== null) {
        $st = $known;
    } else {
        [$ok, $st] = sdStitchPaymentState((string) $p['stitch_id']);
        if (!$ok) {
            return 'error: ' . $st;
        }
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
        $pdo->prepare("UPDATE stitch_payments SET status = 'failed', error = ?, completed_at = NOW() WHERE id = ? AND applied_at IS NULL")
            ->execute(['Amount ' . $st['amount_cents'] . ' ≠ ' . $p['amount_cents'], (int) $p['id']]);
        error_log('[SalesDesk Stitch] payment #' . $p['id'] . ' amount mismatch: ' . $st['amount_cents'] . ' vs ' . $p['amount_cents']);
        sdStitchNotifySuperadmins('Online payment needs a look',
            'Stitch received ' . formatZAR($st['amount_cents'] / 100) . ' for ' . $p['purpose'] . ' #' . $p['purpose_id'] . ', but '
            . formatZAR(((int) $p['amount_cents']) / 100) . ' was owed, so it wasn’t applied. Apply or refund it by hand.', '/app/admin/stitch');
        return 'failed: amount mismatch';
    }
    // Claim it: only one caller (return page, webhook, reconcile) applies a payment. (payer_bank now keeps Stitch's
    // payment id: Express doesn't say which bank paid.)
    $claim = $pdo->prepare("UPDATE stitch_payments SET status = 'complete', payer_bank = ?, completed_at = COALESCE(completed_at, NOW()), applied_at = NOW()
                            WHERE id = ? AND applied_at IS NULL");
    $claim->execute([isset($st['payment_id']) ? mb_substr((string) $st['payment_id'], 0, 60) : null, (int) $p['id']]);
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

/**
 * A payment.paid webhook for a payment link (type LINK). The signature has been checked, so its amount is trusted;
 * nothing is asked of Stitch, which keeps the reply fast (Svix switches off endpoints that keep failing).
 */
function sdStitchHandlePaymentEvent(array $payload): string
{
    $linkId = (string) ($payload['linkId'] ?? '');
    if ($linkId === '') {
        return 'ignored: no linkId';
    }
    $st = Database::getInstance()->prepare("SELECT * FROM stitch_payments WHERE stitch_id = ? LIMIT 1");
    $st->execute([$linkId]);
    $p = $st->fetch();
    if (!$p) {
        return 'ignored: not one of ours';
    }
    return sdStitchSyncPayment($p, [
        'state'        => 'complete',
        'amount_cents' => isset($payload['amount']) && is_numeric($payload['amount']) ? (int) $payload['amount'] : null,
        'payment_id'   => (string) ($payload['id'] ?? ''),
        'reason'       => '',
    ]);
}

/** Daily: catch up on payments whose webhook never arrived; expire abandoned ones. (Stitch allows 120 lookups a minute.) */
function sdStitchReconcilePayments(): array
{
    if (!sdStitchOn()) {
        return ['Stitch payments: not set up; nothing to do.'];
    }
    $pdo   = Database::getInstance();
    $lines = [];
    $n = 0;
    foreach ($pdo->query("SELECT * FROM stitch_payments WHERE status IN ('started','pending') AND created_at < NOW() - INTERVAL 10 MINUTE
                          AND created_at > NOW() - INTERVAL 3 DAY ORDER BY id LIMIT 100")->fetchAll() as $p) {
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
