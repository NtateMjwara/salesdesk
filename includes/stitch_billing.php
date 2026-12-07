<?php
/**
 * SalesDesk — Monthly plans on Stitch Express card subscriptions (0043; rebuilt for Express on 1 Dec 2026).
 * Spec: docs/decisions/payments-stitch.md §Monthly plans.
 *
 * Sfiso (1 Dec 2026): broker Pro / Elite and Business Pro are charged by Stitch every month. Stitch Express offers
 * CARD subscriptions (no debit orders), and only once Stitch has switched on the client_recurringpaymentconsentrequest
 * scope for the account; SalesDesk uses them when stitch.config.php says define('STITCH_SUBSCRIPTIONS', true). Until
 * then new sign-ups stay on PayFast. Customers already on PayFast stay there until their subscription ends.
 *
 * FLOW (the same billing_checkouts / subscriptions rows as PayFast, provider 'stitch')
 *   1. Upgrade   sdBillingStartCheckout() → sdStitchStartSubscription(): POST /api/v1/subscriptions with the first
 *                month's price as initialAmount (charged when the customer saves their card), the monthly price as
 *                amount, recurring monthly from a month today (startDate, byMonthDay). Stitch's id and page are kept
 *                on the checkout; merchantReference = our checkout reference.
 *   2. Approve   /app/billing/pay?ref= sends them to Stitch's page; they come back to /app/billing/stitch-return.
 *   3. Express sends ONE webhook, payment.paid (type SUBSCRIPTION, subscriptionId). Everything else is read back:
 *                  return page / daily job: subscription AUTHORISED   → on the plan, paid through the first monthly date
 *                  payment.paid (webhook, or the daily job's catch-up)  → first payment logged / paid-through moves on a month
 *                  daily job: FAILED_AND_WILL_RETRY → past_due, the customer is told Stitch will try again
 *                  daily job: FAILED (Stitch retried daily for 3 days and stopped for good) → past_due and ending: the
 *                      plan stays on to the paid-through date, then Free; the customer is asked to subscribe again
 *                  daily job: CANCELLED / EXPIRED                       → runs to the paid-through date, then Free
 *                Each payment is logged in billing_events (provider 'stitch', pf_payment_id = Stitch's payment id, which
 *                also stops a payment being counted twice).
 *   4. Cancel    sdBillingCancel() → POST /api/v1/subscriptions/{id}/cancel.
 *   5. Lapse     unchanged: sdBillingLapse() ends anything past its paid-through date.
 */

declare(strict_types=1);

require_once __DIR__ . '/stitch.php';

const SD_STITCH_APPROVE_HOURS = 24;   // an unapproved sign-up is dropped (and cancelled at Stitch) after this
const SD_STITCH_SORRY = 'Paying online isn’t available right now. Please try again in a few minutes, or contact us and we’ll sort it out.';

/** New monthly sign-ups go to Stitch? (Settings + subscriptions switched on + 0043 + the 0022 billing tables.) */
function sdStitchBillingOn(): bool
{
    return sdStitchOn() && sdStitchSubscriptionsEnabled() && function_exists('sdBillingReady') && sdBillingReady();
}

/** The day each month the card is charged: today's, or the 28th at the end of a month (so every month has it). */
function sdStitchChargeDay(?int $day = null): int
{
    return min($day ?? (int) date('j'), 28);
}

/**
 * Creates the customer's Stitch subscription for a checkout (provider 'stitch'). Stores Stitch's id and page on it.
 *
 * @return array{0:bool,1:string} [ok, error]
 */
function sdStitchStartSubscription(array $checkout): array
{
    $pdo = Database::getInstance();
    $u   = $pdo->prepare("SELECT u.email, p.first_name, p.last_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?");
    $u->execute([(int) $checkout['user_id']]);
    $u = $u->fetch();
    if (!$u || !filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL)) {
        return [false, 'Your account needs a valid email address first.'];
    }
    $day   = sdStitchChargeDay();
    $next  = (new DateTimeImmutable('now', new DateTimeZone('Africa/Johannesburg')))->modify('first day of next month');
    $start = $next->setDate((int) $next->format('Y'), (int) $next->format('n'), $day);   // first monthly charge (that day)
    $name  = trim((string) ($u['first_name'] ?? '') . ' ' . (string) ($u['last_name'] ?? ''));
    if (mb_strlen($name) < 2) {
        $name = (string) strstr((string) $u['email'], '@', true);
    }
    $body = [
        'amount'            => (int) $checkout['recurring_cents'],
        'initialAmount'     => (int) $checkout['amount_cents'],
        'merchantReference' => sdStitchReference((string) $checkout['m_payment_id']),
        'startDate'         => $start->format('Y-m-d') . 'T00:00:00Z',   // the form in Stitch's own example
        'payerFullName'     => mb_substr(trim((string) preg_replace('/\s+/', ' ', $name)), 0, 20),   // Stitch allows 20
        'email'             => (string) $u['email'],
        'payerId'           => $checkout['account_type'] . '-' . (int) $checkout['account_id'],
        'recurrence'        => ['frequency' => 'MONTHLY', 'interval' => 1, 'byMonthDay' => $day],
    ];
    [$ok, $res] = sdStitchApi('subscriptions', 'POST', '/api/v1/subscriptions', $body);
    if (!$ok) {
        error_log('[SalesDesk Stitch] subscription: ' . $res);
        sdStitchLogProblem('subscription', (string) $checkout['m_payment_id'], $res,
            array_diff_key($body, ['email' => 1, 'payerFullName' => 1]) + ['payerFullName_length' => mb_strlen($body['payerFullName'])]);
        return [false, sdStitchRefusalMessage(SD_STITCH_SORRY, $res)];
    }
    $sub = (array) ($res['subscription'] ?? $res);
    if (empty($sub['id']) || empty($sub['url'])) {
        $why = 'no subscription id or page in Stitch’s reply (' . mb_substr((string) json_encode($res), 0, 200) . ')';
        error_log('[SalesDesk Stitch] subscription: ' . $why);
        sdStitchLogProblem('subscription', (string) $checkout['m_payment_id'], $why);
        return [false, sdStitchRefusalMessage(SD_STITCH_SORRY, $why)];
    }
    $pdo->prepare("UPDATE billing_checkouts SET provider_ref = ?, redirect_url = ? WHERE id = ?")
        ->execute([mb_substr((string) $sub['id'], 0, 120), (string) $sub['url'], (int) $checkout['id']]);
    return [true, ''];
}

/** Where /app/billing/pay sends the customer for a Stitch checkout (the session remembers which checkout it was). */
function sdStitchCheckoutRedirect(array $checkout): ?string
{
    if (empty($checkout['redirect_url'])) {
        return null;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['stitch_return'] = ['checkout', (string) $checkout['m_payment_id']];   // see sdStitchRememberPayment()
    }
    return sdStitchWithReturn((string) $checkout['redirect_url']);
}

/** Cancel a customer's subscription at Stitch (the plan runs to its paid-through date). */
function sdStitchCancelSubscription(array $sub, string $reason = ''): array
{
    [$ok, $res, $code] = sdStitchApi('subscriptions', 'POST', '/api/v1/subscriptions/' . rawurlencode((string) $sub['provider_ref']) . '/cancel', []);
    if ($ok || $code === 404) {   // 404: nothing left to cancel at Stitch
        return [true, ''];
    }
    return [false, $res];
}

/**
 * Stitch subscriptions created since $since (Express has no "get one subscription" call; the list is searched).
 *
 * @return array{0:bool,1:array|string} [ok, [id => subscription] or error]
 */
function sdStitchSubscriptionsSince(?string $since = null): array
{
    $q = '?limit=500' . ($since !== null ? '&startTime=' . rawurlencode((new DateTimeImmutable($since))->modify('-10 minutes')->format('Y-m-d\TH:i:sP')) : '');
    [$ok, $res] = sdStitchApi('subscriptions', 'GET', '/api/v1/subscriptions' . $q);
    if (!$ok) {
        return [false, $res];
    }
    $out = [];
    foreach ((array) ($res['subscriptions'] ?? []) as $s) {
        if (is_array($s) && !empty($s['id'])) {
            $out[(string) $s['id']] = $s;
        }
    }
    return [true, $out];
}

/**
 * Back from Stitch (return page): if the customer approved, they're on the plan now. Returns the subscription's status
 * at Stitch ('' if it couldn't be read).
 */
function sdStitchSyncCheckout(array $checkout): string
{
    if (($checkout['provider'] ?? '') !== 'stitch' || empty($checkout['provider_ref'])) {
        return '';
    }
    [$ok, $subs] = sdStitchSubscriptionsSince((string) $checkout['created_at']);
    $s = $ok ? ($subs[(string) $checkout['provider_ref']] ?? null) : null;
    if (!$s) {
        return '';
    }
    $status = strtoupper((string) ($s['status'] ?? ''));
    if ($status === 'AUTHORISED' && $checkout['status'] === 'started') {
        sdStitchSubActivate($checkout, (string) $checkout['provider_ref'], (string) ($s['startDate'] ?? ''));
    }
    return $status;
}

// ── payment.paid for a subscription ──────────────────────────

/** The checkout and subscription rows for a Stitch subscription id (or our merchantReference). */
function sdStitchSubRows(?string $subId, ?string $merchantRef = null): array
{
    $pdo = Database::getInstance();
    $checkout = null;
    if ($subId) {
        $st = $pdo->prepare("SELECT * FROM billing_checkouts WHERE provider = 'stitch' AND provider_ref = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$subId]);
        $checkout = $st->fetch() ?: null;
    }
    if (!$checkout && $merchantRef && preg_match('/^[0-9a-f\-]{36}$/', $merchantRef)) {
        $st = $pdo->prepare("SELECT * FROM billing_checkouts WHERE provider = 'stitch' AND m_payment_id = ? LIMIT 1");
        $st->execute([$merchantRef]);
        $checkout = $st->fetch() ?: null;
    }
    $subId = $subId ?: ($checkout['provider_ref'] ?? null);
    $sub = null;
    if ($subId) {
        $st = $pdo->prepare("SELECT * FROM subscriptions WHERE provider = 'stitch' AND provider_ref = ? LIMIT 1");
        $st->execute([$subId]);
        $sub = $st->fetch() ?: null;
    }
    return [$checkout, $sub, $subId];
}

/**
 * A payment Stitch took for a subscription (from a verified payment.paid webhook, or the daily catch-up).
 * Counted once per Stitch payment id.
 */
function sdStitchSubPayment(?string $subId, ?string $merchantRef, string $paymentId, ?int $amount): string
{
    [$checkout, $sub, $subId] = sdStitchSubRows($subId, $merchantRef);
    if (!$checkout && !$sub) {
        return 'ignored: unknown subscription';
    }
    $pdo = Database::getInstance();
    if ($paymentId !== '') {
        $st = $pdo->prepare("SELECT 1 FROM billing_events WHERE provider = 'stitch' AND pf_payment_id = ? LIMIT 1");
        $st->execute([mb_substr($paymentId, 0, 40)]);
        if ($st->fetchColumn()) {
            return 'ignored: payment already counted';
        }
    }
    if (!$sub) {
        // Paid before the return page / daily job saw the approval: put them on the plan now.
        $r = sdStitchSubActivate($checkout, (string) $subId, null);
        sdStitchBillingEvent(null, $checkout, 'COMPLETE', $amount, 'first payment', $paymentId);
        return $r === 'activated' ? 'activated (first payment)' : $r;
    }
    $st = $pdo->prepare("SELECT COUNT(*) FROM billing_events WHERE provider = 'stitch' AND token = ? AND payment_status = 'COMPLETE'");
    $st->execute([mb_substr((string) $subId, 0, 64)]);
    $first = (int) $st->fetchColumn() === 0 && strtotime((string) $sub['started_at']) > time() - 5 * 86400;
    if ($first) {
        // The first month (initialAmount), taken when the card was saved: the plan already runs to the first monthly date.
        $pdo->prepare("UPDATE subscriptions SET last_payment_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([(int) $sub['id']]);
        sdStitchBillingEvent($sub, $checkout, 'COMPLETE', $amount, 'first payment', $paymentId);
        return 'first payment';
    }
    return sdStitchSubPaid($sub, $checkout, $amount, $paymentId);
}

/** Logs a payment / change in billing_events (for Admin → Plans and the "received in 30 days" figure). */
function sdStitchBillingEvent(?array $sub, ?array $checkout, string $status, ?int $amount, string $outcome, ?string $txId): void
{
    $acct = $sub ?: $checkout;
    try {
        Database::getInstance()->prepare("
            INSERT INTO billing_events (provider, m_payment_id, pf_payment_id, token, payment_status, amount_gross_cents, account_type, account_id,
                                        signature_ok, source_ok, amount_ok, server_ok, outcome, payload, created_at)
            VALUES ('stitch', ?, ?, ?, ?, ?, ?, ?, 1, 1, 1, 1, ?, NULL, NOW())
        ")->execute([
            $checkout['m_payment_id'] ?? null, $txId !== null && $txId !== '' ? mb_substr($txId, 0, 40) : null,
            mb_substr((string) ($sub['provider_ref'] ?? $checkout['provider_ref'] ?? ''), 0, 64) ?: null,
            $status, $amount, $acct['account_type'] ?? null, isset($acct['account_id']) ? (int) $acct['account_id'] : null, mb_substr($outcome, 0, 80),
        ]);
    } catch (Throwable $e) {
        error_log('[SalesDesk Stitch] billing event: ' . $e->getMessage());
    }
}

/**
 * The customer saved their card: on the plan now, paid through the first monthly charge date (+ grace).
 * $startDate: Stitch's startDate for the subscription (null/'' = a month from today).
 */
function sdStitchSubActivate(?array $checkout, string $subId, ?string $startDate): string
{
    if (!$checkout || $subId === '') {
        return 'ignored: no checkout to activate';
    }
    $pdo    = Database::getInstance();
    $type   = (string) $checkout['account_type'];
    $id     = (int) $checkout['account_id'];
    $before = sdSubscription($type, $id);
    if ($before && ($before['provider'] ?? '') === 'stitch' && $before['provider_ref'] === $subId) {
        return 'ignored: already active';
    }
    try {
        // The first monthly charge date as Stitch has it (in its own time zone), plus the usual grace.
        $end = $startDate ? (new DateTimeImmutable($startDate))->modify('+' . SD_BILLING_GRACE_DAYS . ' days')->format('Y-m-d 23:59:59') : sdBillingPeriodEnd();
    } catch (Throwable) {
        $end = sdBillingPeriodEnd();
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO subscriptions
                (account_type, account_id, plan_id, status, started_at, current_period_end, provider, provider_ref,
                 amount_cents, cancel_at_period_end, last_payment_at, last_failed_at, note, updated_by, created_at, updated_at)
            VALUES (?, ?, ?, 'active', NOW(), ?, 'stitch', ?, ?, 0, NOW(), NULL, 'Paid monthly by card (Stitch)', NULL, NOW(), NOW())
            ON DUPLICATE KEY UPDATE
                plan_id = VALUES(plan_id), status = 'active', started_at = NOW(), current_period_end = VALUES(current_period_end),
                provider = 'stitch', provider_ref = VALUES(provider_ref), amount_cents = VALUES(amount_cents),
                cancel_at_period_end = 0, last_payment_at = NOW(), last_failed_at = NULL,
                note = VALUES(note), updated_by = NULL, updated_at = NOW()
        ")->execute([$type, $id, (int) $checkout['plan_id'], $end, $subId, (int) $checkout['recurring_cents']]);
        $pdo->prepare("UPDATE billing_checkouts SET status = 'paid', provider_ref = ?, completed_at = NOW() WHERE id = ?")
            ->execute([$subId, (int) $checkout['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $planCode = sdPlans(null, true)[(int) $checkout['plan_id']]['code'] ?? null;
    $oldCode  = $before ? (sdPlans()[(int) $before['plan_id']]['code'] ?? null) : (sdDefaultPlan($type)['code'] ?? null);
    writeAuditLog('plan.changed', sdAuditEntity($type), $id, ['plan' => $oldCode],
        ['plan' => $planCode, 'status' => 'active', 'until' => $end, 'note' => 'Paid monthly by card (Stitch)'], null);
    sdBillingNotify($type, $id, 'You’re on ' . (sdPlans()[(int) $checkout['plan_id']]['name'] ?? 'your new plan'),
        'Payment received. Your card is charged monthly until you cancel. Manage it on your Plan page.');
    sdPlanChangedRecheck($type, $id);
    sdStitchBillingEvent(null, $checkout, 'APPROVED', null, 'activated', null);
    return 'activated';
}

/** A monthly payment went through. */
function sdStitchSubPaid(array $sub, ?array $checkout, ?int $amount, string $paymentId): string
{
    $want = (int) $sub['amount_cents'];
    if ($amount !== null && $want > 0 && abs($amount - $want) > 1) {
        sdStitchBillingEvent($sub, $checkout, 'COMPLETE', $amount, 'rejected: amount ' . $amount . ' ≠ ' . $want, $paymentId);
        sdStitchNotifySuperadmins('Subscription payment needs a look', 'Stitch took ' . formatZAR($amount / 100) . ' for a subscription priced at '
            . formatZAR($want / 100) . '. The plan wasn’t extended; check it in Admin → Plans.', '/app/admin/plans');
        return 'rejected: amount ' . $amount . ' ≠ ' . $want;
    }
    Database::getInstance()->prepare("UPDATE subscriptions SET status = 'active', current_period_end = ?, last_payment_at = NOW(), last_failed_at = NULL, updated_at = NOW() WHERE id = ?")
        ->execute([sdBillingPeriodEnd(), (int) $sub['id']]);
    if ($sub['status'] === 'past_due') {
        sdBillingNotify((string) $sub['account_type'], (int) $sub['account_id'], 'Payment received', 'Thanks. Your plan is up to date again.');
    }
    require_once __DIR__ . '/plan_credit.php';   // 0052: the new period's included listing credit
    sdPlanCreditGrantQuietly((string) $sub['account_type'], (int) $sub['account_id']);
    sdStitchBillingEvent($sub, $checkout, 'COMPLETE', $amount ?? $want, 'renewed', $paymentId);
    return 'renewed';
}

/** Stitch couldn't charge the card (after its own retries it stops for good): keep the plan to the paid-through date. */
function sdStitchSubFailed(array $sub, ?array $checkout, bool $final): string
{
    if ($sub['status'] === 'past_due') {
        // Already told "Stitch will try again"; tell them once more when Stitch stops trying.
        $told = Database::getInstance()->prepare("SELECT COUNT(*) FROM billing_events WHERE provider = 'stitch' AND token = ? AND payment_status = 'FAILED'
                                                  AND outcome = 'failed' AND created_at >= ?");
        $told->execute([mb_substr((string) $sub['provider_ref'], 0, 64), (string) ($sub['last_failed_at'] ?? $sub['updated_at'])]);
        if (!$final || (int) $told->fetchColumn() > 0) {
            return 'ignored: already past due';
        }
    }
    // Final: Stitch won't charge this subscription again, so it ends at the paid-through date (and they can subscribe again).
    Database::getInstance()->prepare("UPDATE subscriptions SET status = 'past_due', last_failed_at = NOW(), cancel_at_period_end = IF(?, 1, cancel_at_period_end), updated_at = NOW() WHERE id = ?")
        ->execute([$final ? 1 : 0, (int) $sub['id']]);
    sdBillingNotify((string) $sub['account_type'], (int) $sub['account_id'], 'Your payment didn’t go through',
        'Stitch couldn’t charge your card this month. Your plan stays on until ' . date('j M Y', strtotime((string) $sub['current_period_end']))
        . ($final ? '. After that you’re on Free: subscribe again on your Plan page to keep it (you can use another card).'
                  : '. Stitch will try again over the next few days; make sure the card has money on it.'));
    sdStitchBillingEvent($sub, $checkout, 'FAILED', null, $final ? 'failed' : 'failed, retrying', null);
    return 'failed';
}

function sdStitchSubCancelled(array $sub, ?array $checkout): string
{
    if ((int) $sub['cancel_at_period_end']) {
        return 'ignored: already cancelled';
    }
    Database::getInstance()->prepare("UPDATE subscriptions SET cancel_at_period_end = 1, updated_at = NOW() WHERE id = ?")->execute([(int) $sub['id']]);
    writeAuditLog('plan.cancelled', sdAuditEntity((string) $sub['account_type']), (int) $sub['account_id'], null,
        ['until' => $sub['current_period_end'], 'via' => 'stitch'], null);
    sdBillingNotify((string) $sub['account_type'], (int) $sub['account_id'], 'Subscription cancelled',
        'You won’t be charged again. Your plan stays on until ' . date('j M Y', strtotime((string) $sub['current_period_end'])) . ', then you’re on Free.');
    sdStitchBillingEvent($sub, $checkout, 'CANCELLED', null, 'cancelled', null);
    return 'cancelled';
}

// ── Daily (billing_daily) ────────────────────────────────────

/**
 * Express only sends payment.paid, so once a day SalesDesk reads back what changed: approvals the return page missed,
 * failed and cancelled subscriptions, and any subscription payment whose webhook never arrived.
 */
function sdStitchReconcileSubscriptions(): array
{
    if (!sdStitchOn() || !function_exists('sdBillingReady') || !sdBillingReady()) {
        return ['Stitch subscriptions: not set up; nothing to do.'];
    }
    $pdo = Database::getInstance();
    $hasAny = (int) $pdo->query("SELECT (SELECT COUNT(*) FROM subscriptions WHERE provider = 'stitch') + (SELECT COUNT(*) FROM billing_checkouts WHERE provider = 'stitch' AND status = 'started')")->fetchColumn();
    if ($hasAny === 0) {
        return ['Stitch subscriptions: none yet.'];
    }
    [$ok, $subs] = sdStitchSubscriptionsSince(null);
    if (!$ok) {
        return ['Stitch subscriptions: couldn’t read them from Stitch (' . $subs . ').'];
    }
    $lines = [];

    // 1. Sign-ups: approved → on the plan; never approved → dropped.
    foreach ($pdo->query("SELECT * FROM billing_checkouts WHERE provider = 'stitch' AND status = 'started' AND provider_ref IS NOT NULL")->fetchAll() as $c) {
        $s = $subs[(string) $c['provider_ref']] ?? null;
        $status = strtoupper((string) ($s['status'] ?? ''));
        if ($status === 'AUTHORISED') {
            $lines[] = '  checkout ' . $c['m_payment_id'] . ': ' . sdStitchSubActivate($c, (string) $c['provider_ref'], (string) ($s['startDate'] ?? ''));
        } elseif (in_array($status, ['CANCELLED', 'EXPIRED', 'FAILED'], true)
               || strtotime((string) $c['created_at']) < time() - SD_STITCH_APPROVE_HOURS * 3600) {
            if (!in_array($status, ['CANCELLED', 'EXPIRED'], true)) {
                sdStitchCancelSubscription(['provider_ref' => $c['provider_ref']]);   // so the old approval page can't be used later
            }
            $pdo->prepare("UPDATE billing_checkouts SET status = 'expired', completed_at = NOW() WHERE id = ? AND status = 'started'")->execute([(int) $c['id']]);
            $lines[] = '  checkout ' . $c['m_payment_id'] . ': not approved, dropped';
        }
    }

    // 2. Payments whose webhook never arrived (the last 3 days).
    $since = (new DateTimeImmutable('-3 days'))->format('Y-m-d\TH:i:sP');
    [$pok, $pays] = sdStitchApi('payments', 'GET', '/api/v1/payment?limit=500&startTime=' . rawurlencode($since));
    if ($pok) {
        foreach ((array) ($pays['payments'] ?? []) as $p) {
            if (strtoupper((string) ($p['type'] ?? '')) !== 'SUBSCRIPTION' || empty($p['id'])) {
                continue;
            }
            $r = sdStitchSubPayment(null, (string) ($p['merchantReference'] ?? ''), (string) $p['id'], isset($p['amount']) ? (int) $p['amount'] : null);
            if (!str_starts_with($r, 'ignored')) {
                $lines[] = '  payment ' . $p['id'] . ': ' . $r;
            }
        }
    } else {
        $lines[] = '  couldn’t read payments: ' . $pays;
    }

    // 3. Subscriptions that failed or were cancelled at Stitch.
    $n = 0;
    foreach ($pdo->query("SELECT * FROM subscriptions WHERE provider = 'stitch' AND status IN ('active','past_due') AND current_period_end > NOW()")->fetchAll() as $sub) {
        $s = $subs[(string) $sub['provider_ref']] ?? null;
        if (!$s) {
            continue;
        }
        $n++;
        $status = strtoupper((string) ($s['status'] ?? ''));
        $r = match ($status) {
            'FAILED'                => sdStitchSubFailed($sub, null, true),
            'FAILED_AND_WILL_RETRY' => sdStitchSubFailed($sub, null, false),
            'CANCELLED', 'EXPIRED'  => sdStitchSubCancelled($sub, null),
            default                 => '',
        };
        if ($r !== '' && !str_starts_with($r, 'ignored')) {
            $lines[] = '  subscription #' . $sub['id'] . ' (' . $status . '): ' . $r;
        }
    }
    $lines[] = 'Stitch subscriptions: ' . $n . ' checked with Stitch.';
    return $lines;
}
