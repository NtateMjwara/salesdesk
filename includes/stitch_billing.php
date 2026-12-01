<?php
/**
 * SalesDesk — Monthly plans on Stitch Subscriptions (0043).
 * Spec: docs/decisions/payments-stitch.md §Monthly plans.
 *
 * Sfiso (1 Dec 2026): broker Pro / Elite and Business Pro are collected by Stitch every month (debit order or card,
 * whichever the customer chooses on Stitch's page). Customers already on PayFast stay on PayFast until their
 * subscription ends; every new sign-up uses Stitch once it's set up.
 *
 * FLOW (the same billing_checkouts / subscriptions rows as PayFast, provider 'stitch')
 *   1. Upgrade   sdBillingStartCheckout() → sdStitchStartSubscription(): a Stitch subscription plan for the plan and
 *                its price (made once, kept in stitch_plans), then a subscription collection for this customer
 *                (contractReference = our checkout ref, collected monthly on today's day of the month).
 *   2. Approve   /app/billing/pay?ref= sends them to Stitch's page to approve the debit order or card.
 *   3. Webhooks  /api/billing/stitch-webhook → sdStitchHandleSubscriptionEvent():
 *                  collection approved (SubscriptionCollectionActive) → on the plan now, paid-through
 *                      SD_STITCH_FIRST_DEBIT_DAYS ahead, so the first collection can clear
 *                  a collection succeeded (TransactionSuccess)          → paid-through moves on a month (+ grace)
 *                  a collection failed (TransactionFailure)             → past_due (plan kept to the paid-through date)
 *                  cancelled (SubscriptionCollectionCancelled)          → runs to the paid-through date, then Free
 *                  expired before approval                               → checkout expired
 *                Each collection is logged in billing_events (provider 'stitch') for the billing reports.
 *   4. Cancel    sdBillingCancel() → sdStitchCancelSubscription().
 *   5. Lapse     unchanged: sdBillingLapse() ends anything past its paid-through date.
 *
 * Stitch's public docs give the fields of these operations but not their names. The names below are checked by
 * Admin → Stitch → "Check connection" against Stitch's live schema before anyone is charged.
 */

declare(strict_types=1);

require_once __DIR__ . '/stitch.php';

const SD_STITCH_FIRST_DEBIT_DAYS = 7;   // after approval, time for the first collection to clear
const SD_STITCH_APPROVE_HOURS    = 24;  // the customer must approve within this
const SD_STITCH_SORRY = 'Paying online isn’t available right now. Please try again in a few minutes, or contact us and we’ll sort it out.';

const SD_STITCH_GQL_PLAN_CREATE = 'mutation CreateSubscriptionPlan($input: SubscriptionPlanCreateInput!) {
    clientSubscriptionPlanCreate(input: $input) { subscriptionPlan { id active } }
}';
const SD_STITCH_GQL_COLLECTION_CREATE = 'mutation CreateSubscriptionCollection($input: SubscriptionCollectionCreateInput!) {
    clientSubscriptionCollectionCreate(input: $input) { subscriptionCollection { id url } }
}';
const SD_STITCH_GQL_COLLECTION_CANCEL = 'mutation CancelSubscriptionCollection($input: SubscriptionCollectionCancelInput!) {
    clientSubscriptionCollectionCancel(input: $input) { subscriptionCollection { id } }
}';

/** New monthly sign-ups go to Stitch? (Settings + 0043 + the 0022 billing tables.) */
function sdStitchBillingOn(): bool
{
    return sdStitchOn() && function_exists('sdBillingReady') && sdBillingReady();
}

/** The Stitch subscription plan for one of our plans at a price (made on first use). */
function sdStitchPlanFor(array $plan, int $amountCents): array
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT stitch_plan_id FROM stitch_plans WHERE plan_id = ? AND amount_cents = ?");
    $st->execute([(int) $plan['id'], $amountCents]);
    if ($id = $st->fetchColumn()) {
        return [true, (string) $id];
    }
    $ref = 'sd-plan-' . (int) $plan['id'] . '-' . $amountCents;
    [$ok, $res] = sdStitchGql('subscriptions', SD_STITCH_GQL_PLAN_CREATE, ['input' => [
        'nonce'         => $ref,
        'planReference' => $ref,
        'planName'      => mb_substr('SalesDesk ' . $plan['name'], 0, 40),   // may appear on the customer's bank statement
        'amount'        => sdStitchMoney($amountCents),
        'billingModel'  => 'fixed',
        'frequency'     => 'monthly',
        'due'           => ['period' => 'days', 'periodValue' => SD_BILLING_GRACE_DAYS],
    ]]);
    if (!$ok) {
        return [false, $res];
    }
    $sid = (string) ($res['clientSubscriptionPlanCreate']['subscriptionPlan']['id'] ?? '');
    if ($sid === '') {
        return [false, 'Stitch didn’t return a plan id.'];
    }
    $pdo->prepare("INSERT INTO stitch_plans (plan_id, amount_cents, stitch_plan_id, created_at) VALUES (?, ?, ?, NOW())
                   ON DUPLICATE KEY UPDATE stitch_plan_id = VALUES(stitch_plan_id)")->execute([(int) $plan['id'], $amountCents, $sid]);
    return [true, $sid];
}

/**
 * Creates the customer's subscription collection for a checkout (provider 'stitch'). Stores Stitch's collection id
 * and approval page on the checkout.
 *
 * @return array{0:bool,1:string} [ok, error]
 */
function sdStitchStartSubscription(array $checkout): array
{
    $pdo  = Database::getInstance();
    $plan = sdPlans(null, true)[(int) $checkout['plan_id']] ?? null;
    if (!$plan) {
        return [false, 'That plan isn’t available.'];
    }
    $u = $pdo->prepare("SELECT u.email, p.first_name, p.last_name, p.phone FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?");
    $u->execute([(int) $checkout['user_id']]);
    $u = $u->fetch();
    $phone = preg_replace('/[^\d+]/', '', (string) ($u['phone'] ?? ''));
    if (!$u || strlen($phone) < 9) {
        return [false, 'Add your mobile number in Settings first: Stitch needs it to set up the debit order.'];
    }
    [$ok, $planId] = sdStitchPlanFor($plan, (int) $checkout['recurring_cents']);
    if (!$ok) {
        error_log('[SalesDesk Stitch] subscription plan: ' . $planId);
        return [false, SD_STITCH_SORRY];
    }
    $day = (int) date('j');
    [$ok, $res] = sdStitchGql('subscriptions', SD_STITCH_GQL_COLLECTION_CREATE, ['input' => [
        'nonce'              => (string) $checkout['m_payment_id'],
        'contractReference'  => (string) $checkout['m_payment_id'],
        'subscriptionPlanId' => $planId,
        'payerInformation'   => [
            'payerId'      => $checkout['account_type'] . '-' . (int) $checkout['account_id'],
            'fullName'     => trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')) ?: (string) $u['email'],
            'mobileNumber' => $phone,
            'email'        => (string) $u['email'],
        ],
        'expireAt'           => gmdate('Y-m-d\TH:i:s.000\Z', time() + SD_STITCH_APPROVE_HOURS * 3600),
        'collectionDay'      => $day > 28 ? 99 : $day,   // 99 = the last day of the month
    ]]);
    if (!$ok) {
        error_log('[SalesDesk Stitch] subscription collection: ' . $res);
        return [false, SD_STITCH_SORRY];
    }
    $col = (array) ($res['clientSubscriptionCollectionCreate']['subscriptionCollection'] ?? []);
    $url = (string) ($col['url'] ?? ($res['clientSubscriptionCollectionCreate']['url'] ?? ''));
    if (empty($col['id']) || $url === '') {
        error_log('[SalesDesk Stitch] subscription collection: no id / url in ' . json_encode($res));
        return [false, SD_STITCH_SORRY];
    }
    $pdo->prepare("UPDATE billing_checkouts SET provider_ref = ?, redirect_url = ? WHERE id = ?")
        ->execute([mb_substr((string) $col['id'], 0, 120), $url, (int) $checkout['id']]);
    return [true, ''];
}

/** Where /app/billing/pay sends the customer for a Stitch checkout. */
function sdStitchCheckoutRedirect(array $checkout): ?string
{
    if (empty($checkout['redirect_url'])) {
        return null;
    }
    $back = rtrim(SITE_URL, '/') . '/app/billing/stitch-return?checkout=' . rawurlencode((string) $checkout['m_payment_id']);
    $url  = (string) $checkout['redirect_url'];
    return $url . (str_contains($url, '?') ? '&' : '?') . 'redirect_uri=' . rawurlencode($back);
}

/** Cancel a customer's collection at Stitch (the plan runs to its paid-through date). */
function sdStitchCancelSubscription(array $sub, string $reason): array
{
    [$ok, $res] = sdStitchGql('subscriptions', SD_STITCH_GQL_COLLECTION_CANCEL, ['input' => ['id' => (string) $sub['provider_ref'], 'reason' => mb_substr($reason, 0, 200)]]);
    return $ok ? [true, ''] : [false, $res];
}

// ── Webhooks ─────────────────────────────────────────────────

const SD_STITCH_SUB_STATES = ['SubscriptionCollectionActive', 'SubscriptionCollectionCancelled', 'SubscriptionCollectionExpired',
                              'SubscriptionCollectionPending', 'TransactionSuccess', 'TransactionFailure', 'TransactionPending'];

/**
 * A `collection`, `payment-consent-request` or `transaction` webhook about a subscription.
 * Payload shapes vary, so the collection id, our reference and the state are looked for anywhere in it.
 */
function sdStitchHandleSubscriptionEvent(array $payload): string
{
    $flat  = sdStitchFlatten($payload);
    $state = sdStitchState($flat, SD_STITCH_SUB_STATES);
    $type  = (string) ($payload['type'] ?? '');
    if ($state === null) {
        $raw = strtolower((string) (sdStitchPick($flat, ['status', 'state']) ?? ''));
        $state = match (true) {
            $type === 'transaction' && in_array($raw, ['success', 'successful', 'completed', 'complete'], true) => 'TransactionSuccess',
            $type === 'transaction' && in_array($raw, ['failure', 'failed'], true)                              => 'TransactionFailure',
            in_array($raw, ['active', 'approved'], true)                                                        => 'SubscriptionCollectionActive',
            in_array($raw, ['cancelled', 'canceled'], true)                                                     => 'SubscriptionCollectionCancelled',
            $raw === 'expired'                                                                                 => 'SubscriptionCollectionExpired',
            default                                                                                            => null,
        };
    }
    if ($state === null) {
        return 'ignored: no subscription state';
    }
    $colId = sdStitchPick($flat, ['subscriptionCollectionId', 'collectionId']);
    if ($colId === null && $type !== 'transaction') {
        $colId = isset($payload['data']['id']) ? (string) $payload['data']['id'] : sdStitchPick($flat, ['id']);
    }
    $contract = sdStitchPick($flat, ['contractReference']);
    $pdo = Database::getInstance();

    $checkout = null;
    if ($contract !== null) {
        $st = $pdo->prepare("SELECT * FROM billing_checkouts WHERE m_payment_id = ? AND provider = 'stitch' LIMIT 1");
        $st->execute([$contract]);
        $checkout = $st->fetch() ?: null;
    }
    if (!$checkout && $colId !== null) {
        $st = $pdo->prepare("SELECT * FROM billing_checkouts WHERE provider = 'stitch' AND provider_ref = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$colId]);
        $checkout = $st->fetch() ?: null;
    }
    $colId ??= $checkout['provider_ref'] ?? null;
    $sub = null;
    if ($colId !== null) {
        $st = $pdo->prepare("SELECT * FROM subscriptions WHERE provider = 'stitch' AND provider_ref = ? LIMIT 1");
        $st->execute([$colId]);
        $sub = $st->fetch() ?: null;
    }
    if (!$checkout && !$sub) {
        return 'ignored: unknown subscription';
    }
    $amount = null;
    foreach (['amount', 'amount.quantity'] as $k) {
        foreach ($flat as $path => $v) {
            if (str_ends_with((string) $path, $k) && is_numeric($v)) {
                $amount = (int) round(((float) $v) * 100);
                break 2;
            }
        }
    }
    $txId = $type === 'transaction' ? (sdStitchPick($flat, ['transactionId']) ?? (isset($payload['data']['id']) ? (string) $payload['data']['id'] : null)) : null;

    return match ($state) {
        'SubscriptionCollectionActive'    => $sub ? 'ignored: already active' : sdStitchSubActivate($checkout, (string) $colId, false),
        'TransactionSuccess'              => sdStitchSubPaid($sub, $checkout, (string) $colId, $amount, $txId),
        'TransactionFailure'              => sdStitchSubFailed($sub, $checkout, $txId),
        'SubscriptionCollectionCancelled' => sdStitchSubCancelled($sub, $checkout),
        'SubscriptionCollectionExpired'   => sdStitchSubExpired($checkout),
        default                           => 'ignored: ' . $state,
    };
}

/** Logs a collection in billing_events (for Admin → Plans and the "received in 30 days" figure). */
function sdStitchBillingEvent(?array $sub, ?array $checkout, string $status, ?int $amount, string $outcome, ?string $txId): void
{
    $acct = $sub ?: $checkout;
    try {
        Database::getInstance()->prepare("
            INSERT INTO billing_events (provider, m_payment_id, pf_payment_id, token, payment_status, amount_gross_cents, account_type, account_id,
                                        signature_ok, source_ok, amount_ok, server_ok, outcome, payload, created_at)
            VALUES ('stitch', ?, ?, ?, ?, ?, ?, ?, 1, 1, 1, 1, ?, NULL, NOW())
        ")->execute([
            $checkout['m_payment_id'] ?? null, $txId !== null ? mb_substr($txId, 0, 40) : null,
            mb_substr((string) ($sub['provider_ref'] ?? $checkout['provider_ref'] ?? ''), 0, 64) ?: null,
            $status, $amount, $acct['account_type'] ?? null, isset($acct['account_id']) ? (int) $acct['account_id'] : null, mb_substr($outcome, 0, 80),
        ]);
    } catch (Throwable $e) {
        error_log('[SalesDesk Stitch] billing event: ' . $e->getMessage());
    }
}

/** The customer approved the debit order / card: on the plan now. $paid: the first collection already succeeded. */
function sdStitchSubActivate(?array $checkout, string $colId, bool $paid): string
{
    if (!$checkout || $colId === '') {
        return 'ignored: no checkout to activate';
    }
    $pdo    = Database::getInstance();
    $type   = (string) $checkout['account_type'];
    $id     = (int) $checkout['account_id'];
    $before = sdSubscription($type, $id);
    if ($before && ($before['provider'] ?? '') === 'stitch' && $before['provider_ref'] === $colId) {
        return 'ignored: already active';
    }
    $end = $paid ? sdBillingPeriodEnd() : (new DateTimeImmutable('now'))->modify('+' . SD_STITCH_FIRST_DEBIT_DAYS . ' days')->format('Y-m-d 23:59:59');
    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO subscriptions
                (account_type, account_id, plan_id, status, started_at, current_period_end, provider, provider_ref,
                 amount_cents, cancel_at_period_end, last_payment_at, last_failed_at, note, updated_by, created_at, updated_at)
            VALUES (?, ?, ?, 'active', NOW(), ?, 'stitch', ?, ?, 0, ?, NULL, 'Paid monthly (Stitch)', NULL, NOW(), NOW())
            ON DUPLICATE KEY UPDATE
                plan_id = VALUES(plan_id), status = 'active', started_at = NOW(), current_period_end = VALUES(current_period_end),
                provider = 'stitch', provider_ref = VALUES(provider_ref), amount_cents = VALUES(amount_cents),
                cancel_at_period_end = 0, last_payment_at = VALUES(last_payment_at), last_failed_at = NULL,
                note = VALUES(note), updated_by = NULL, updated_at = NOW()
        ")->execute([$type, $id, (int) $checkout['plan_id'], $end, $colId, (int) $checkout['recurring_cents'], $paid ? date('Y-m-d H:i:s') : null]);
        $pdo->prepare("UPDATE billing_checkouts SET status = 'paid', provider_ref = ?, completed_at = NOW() WHERE id = ?")
            ->execute([$colId, (int) $checkout['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $planCode = sdPlans(null, true)[(int) $checkout['plan_id']]['code'] ?? null;
    $oldCode  = $before ? (sdPlans()[(int) $before['plan_id']]['code'] ?? null) : (sdDefaultPlan($type)['code'] ?? null);
    writeAuditLog('plan.changed', sdAuditEntity($type), $id, ['plan' => $oldCode],
        ['plan' => $planCode, 'status' => 'active', 'until' => $end, 'note' => 'Paid monthly (Stitch)'], null);
    sdBillingNotify($type, $id, 'You’re on ' . (sdPlans()[(int) $checkout['plan_id']]['name'] ?? 'your new plan'),
        $paid ? 'Payment received. Your plan renews monthly until you cancel. Manage it on your Plan page.'
              : 'Your debit order is set up. The first payment is collected shortly, then monthly until you cancel.');
    sdPlanChangedRecheck($type, $id);
    sdStitchBillingEvent(null, $checkout, 'APPROVED', null, 'activated', null);
    return 'activated';
}

/** A monthly collection succeeded. */
function sdStitchSubPaid(?array $sub, ?array $checkout, string $colId, ?int $amount, ?string $txId): string
{
    if (!$sub) {
        // Paid before (or without) the approval webhook arriving: put them on the plan now.
        if ($checkout && $colId !== '') {
            $r = sdStitchSubActivate($checkout, $colId, true);
            sdStitchBillingEvent(null, $checkout, 'COMPLETE', $amount, $r === 'activated' ? 'activated' : $r, $txId);
            return $r;
        }
        return 'ignored: no subscription for collection';
    }
    $want = (int) $sub['amount_cents'];
    if ($amount !== null && $want > 0 && abs($amount - $want) > 1) {
        sdStitchBillingEvent($sub, $checkout, 'COMPLETE', $amount, 'rejected: amount ' . $amount . ' ≠ ' . $want, $txId);
        return 'rejected: amount ' . $amount . ' ≠ ' . $want;
    }
    Database::getInstance()->prepare("UPDATE subscriptions SET status = 'active', current_period_end = ?, last_payment_at = NOW(), last_failed_at = NULL, updated_at = NOW() WHERE id = ?")
        ->execute([sdBillingPeriodEnd(), (int) $sub['id']]);
    if ($sub['status'] === 'past_due') {
        sdBillingNotify((string) $sub['account_type'], (int) $sub['account_id'], 'Payment received', 'Thanks. Your plan is up to date again.');
    }
    sdStitchBillingEvent($sub, $checkout, 'COMPLETE', $amount ?? $want, 'renewed', $txId);
    return 'renewed';
}

/** A monthly collection failed: keep the plan until the paid-through date, flag it. */
function sdStitchSubFailed(?array $sub, ?array $checkout, ?string $txId): string
{
    if (!$sub) {
        sdStitchBillingEvent(null, $checkout, 'FAILED', null, 'failed', $txId);
        return 'failed';
    }
    Database::getInstance()->prepare("UPDATE subscriptions SET status = 'past_due', last_failed_at = NOW(), updated_at = NOW() WHERE id = ?")
        ->execute([(int) $sub['id']]);
    sdBillingNotify((string) $sub['account_type'], (int) $sub['account_id'], 'Your payment didn’t go through',
        'Stitch couldn’t collect this month’s payment. Your plan stays on until ' . date('j M Y', strtotime((string) $sub['current_period_end']))
        . '. Make sure there’s money in the account, or cancel and subscribe again with another account on your Plan page.');
    sdStitchBillingEvent($sub, $checkout, 'FAILED', null, 'failed', $txId);
    return 'failed';
}

function sdStitchSubCancelled(?array $sub, ?array $checkout): string
{
    if (!$sub) {
        if ($checkout && $checkout['status'] === 'started') {
            Database::getInstance()->prepare("UPDATE billing_checkouts SET status = 'cancelled', completed_at = NOW() WHERE id = ?")->execute([(int) $checkout['id']]);
        }
        return 'cancelled';
    }
    if (!(int) $sub['cancel_at_period_end']) {
        Database::getInstance()->prepare("UPDATE subscriptions SET cancel_at_period_end = 1, updated_at = NOW() WHERE id = ?")->execute([(int) $sub['id']]);
        writeAuditLog('plan.cancelled', sdAuditEntity((string) $sub['account_type']), (int) $sub['account_id'], null,
            ['until' => $sub['current_period_end'], 'via' => 'stitch'], null);
        sdBillingNotify((string) $sub['account_type'], (int) $sub['account_id'], 'Subscription cancelled',
            'You won’t be charged again. Your plan stays on until ' . date('j M Y', strtotime((string) $sub['current_period_end'])) . ', then you’re on Free.');
    }
    sdStitchBillingEvent($sub, $checkout, 'CANCELLED', null, 'cancelled', null);
    return 'cancelled';
}

function sdStitchSubExpired(?array $checkout): string
{
    if ($checkout && $checkout['status'] === 'started') {
        Database::getInstance()->prepare("UPDATE billing_checkouts SET status = 'expired', completed_at = NOW() WHERE id = ?")->execute([(int) $checkout['id']]);
    }
    return 'expired';
}
