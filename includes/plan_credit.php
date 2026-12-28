<?php
/**
 * SalesDesk — Listing credit included with a dealer plan (new pricing, phase 2, 0052).
 * Spec: docs/decisions/pricing-model.md §Dealer plans, §Credits and top-ups.
 *
 *   Pro includes 10 000 credits (R5 000) a month and Elite 20 000 (R10 000) since 0080 (3 000 and 5 000 before): the
 *   plan setting included_credits, so it changes in Admin → Plans. An invoice carries the credits of the price it was
 *   issued at (0079, business_invoices.included_credits), added once when it's paid: sdPlanCreditGrantForInvoice(). A
 *   card subscription still paying an old price gets that price's credits. The credit lands each time the plan is paid for, once per paid period
 *   (plan_credit_grants, one row per business per period). It's bought credit (paid for with the plan), never
 *   expires and isn't refunded.
 *
 *   Lands only when:
 *     - the new pricing is live, and the payment was made after it went live (sdNewPricingLiveSince());
 *     - a payment (a renewal, or the plan starting) was recorded since the last time credit landed, so changing a
 *       plan's paid-until date by hand never adds credit twice;
 *     - the plan is paid ('active'): not comped (a free plan includes no free credit; award promotional credit for
 *       that), and not 'past_due' (it lands once the overdue payment comes in).
 *
 *   Called right after a plan payment is recorded (sdPlanChangedRecheck() and the renewals in billing.php and
 *   stitch_billing.php), and by the daily billing job as a safety net. Safe to call any number of times.
 */

declare(strict_types=1);

require_once __DIR__ . '/credit.php';
require_once __DIR__ . '/pricing_model.php';

function sdPlanCreditReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdCreditReady() && sdSchemaHasTables('plan_credit_grants') && sdSchemaHas('credit_topups', 'fee_cents');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** The paid period a subscription is in: "p20270107" (paid through 7 Jan 2027), or "m202701" with no end date. */
function sdPlanCreditPeriodKey(array $sub): string
{
    $end = (string) ($sub['current_period_end'] ?? '');
    return $end !== '' && strtotime($end) !== false ? 'p' . date('Ymd', strtotime($end)) : 'm' . date('Ym');
}

/**
 * Add this business's included credit for its current paid period, if it's due and hasn't been added.
 *
 * @return array{0:bool,1:int,2:string}  [added?, cents added, why not / what happened]
 */
function sdPlanCreditGrantDue(int $orgId): array
{
    if (!sdPlanCreditReady() || !sdNewPricingLive()) {
        return [false, 0, 'not live'];
    }
    $sub = sdSubscription('organization', $orgId);
    if (!$sub || $sub['status'] !== 'active' || !sdSubscriptionGrants($sub)) {
        return [false, 0, 'no paid plan'];
    }
    if (($sub['provider'] ?? '') === 'invoice' && sdPlanCreditByInvoice()) {
        return [false, 0, 'comes with its invoice'];
    }
    // The latest payment: a renewal (last_payment_at) or the plan starting (started_at), whichever is later.
    $paidAt = max((int) strtotime((string) ($sub['last_payment_at'] ?? '')), (int) strtotime((string) ($sub['started_at'] ?? '')));
    $since  = sdNewPricingLiveSince();
    if ($since > 0 && $paidAt < $since) {
        return [false, 0, 'paid before the new pricing'];
    }
    // Credit follows a payment: none since the last grant means nothing new is due (an admin moving the
    // paid-until date doesn't add credit again).
    $last = Database::getInstance()->prepare("SELECT MAX(created_at) FROM plan_credit_grants WHERE organization_id = ?");
    $last->execute([$orgId]);
    $lastAt = $last->fetchColumn();
    if ($lastAt && $paidAt <= (int) strtotime((string) $lastAt)) {
        return [false, 0, 'no payment since the last credit'];
    }
    sdAccountPlan('organization', $orgId, true);
    $credits = entitlement('organization', $orgId, 'included_credits');
    if ($credits === null || $credits <= 0) {
        return [false, 0, 'plan includes no credit'];
    }
    $credits = sdPlanCreditForPrice($sub, $credits);
    return sdPlanCreditAdd($orgId, sdPlanCreditPeriodKey($sub), (int) $sub['id'], (int) $sub['plan_id'], $credits);
}

/** 0079: does the credit of an invoiced plan come with each paid invoice? */
function sdPlanCreditByInvoice(): bool
{
    return sdSchemaHas('business_invoices', 'included_credits');
}

/** A card subscription keeps the price it started at: at an old price it gets that price's credits. */
function sdPlanCreditForPrice(array $sub, int $credits): int
{
    $paid  = (int) ($sub['amount_cents'] ?? 0);
    $price = (int) (sdPlans(null, true)[(int) $sub['plan_id']]['price_cents'] ?? 0);
    if (!in_array((string) ($sub['provider'] ?? ''), ['stitch', 'payfast'], true) || $paid <= 0 || $paid >= $price) {
        return $credits;
    }
    return min($credits, [300000 => 3000, 450000 => 5000][$paid] ?? (int) floor($credits * $paid / $price));
}

/**
 * 0079: the credits that come with a paid invoice, once per invoice.
 *
 * @return array{0:bool,1:int,2:string}
 */
function sdPlanCreditGrantForInvoice(int $invoiceId): array
{
    if (!sdPlanCreditReady() || !sdNewPricingLive() || !sdPlanCreditByInvoice()) {
        return [false, 0, 'not live'];
    }
    $st = Database::getInstance()->prepare("SELECT * FROM business_invoices WHERE id = ? AND status = 'paid'");
    $st->execute([$invoiceId]);
    $inv = $st->fetch();
    if (!$inv || !$inv['organization_id'] || (int) $inv['included_credits'] <= 0) {
        return [false, 0, 'no credit on this invoice'];
    }
    $sub = sdSubscription('organization', (int) $inv['organization_id']);
    return sdPlanCreditAdd((int) $inv['organization_id'], 'i' . $invoiceId, $sub ? (int) $sub['id'] : null, (int) $inv['plan_id'], (int) $inv['included_credits']);
}

/** Add included credit once per key (a paid period, or an invoice). */
function sdPlanCreditAdd(int $orgId, string $key, ?int $subId, int $planId, int $credits): array
{
    $cents = $credits * SD_CREDIT_UNIT_CENTS;
    $acct  = sdCreditAccount('organization', $orgId, true);
    if (!$acct) {
        return [false, 0, 'no credit account'];
    }

    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO plan_credit_grants (organization_id, period_key, subscription_id, plan_id, credits, cents)
                              VALUES (?, ?, ?, ?, ?, ?)");
        $ins->execute([$orgId, $key, $subId, $planId, $credits, $cents]);
        if ($ins->rowCount() !== 1) {
            $pdo->rollBack();
            return [false, 0, 'already added for this period'];
        }
        $grantId   = (int) $pdo->lastInsertId();
        $a         = sdCreditLockAccount((int) $acct['id']);
        $paidAfter = (int) $a['paid_cents'] + $cents;
        $pdo->prepare("UPDATE credit_accounts SET paid_cents = ? WHERE id = ?")->execute([$paidAfter, (int) $a['id']]);
        $planName  = sdPlans(null, true)[$planId]['name'] ?? 'your plan';
        sdCreditLedgerAdd((int) $a['id'], 'plan', $cents, 0, $paidAfter, (int) $a['promo_cents'],
            ['ref_type' => 'plan_credit', 'ref_id' => $grantId, 'note' => 'Included with ' . $planName]);
        $pdo->prepare("UPDATE plan_credit_grants SET ledger_id = ? WHERE id = ?")->execute([(int) $pdo->lastInsertId(), $grantId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk plan credit] org ' . $orgId . ': ' . $e->getMessage());
        return [false, 0, 'failed: ' . $e->getMessage()];
    }

    writeAuditLog('credit.plan_credit_added', 'organization', $orgId, null,
        ['credits' => $credits, 'cents' => $cents, 'period' => $key, 'plan' => sdPlans(null, true)[$planId]['code'] ?? null], null);
    sdCreditNotify('organization', $orgId, 'Listing credit added',
        number_format($credits, 0, '.', ' ') . ' listing credits came with your ' . $planName . ' plan this month. Credit doesn’t expire.',
        sdCreditPagePath('organization'));
    return [true, $cents, 'added'];
}

/** Never let included credit break a payment being recorded. */
function sdPlanCreditGrantQuietly(string $type, int $accountId): void
{
    if ($type !== 'organization' || $accountId <= 0) {
        return;
    }
    try {
        sdPlanCreditGrantDue($accountId);
    } catch (Throwable $e) {
        error_log('[SalesDesk plan credit] ' . $e->getMessage());
    }
}

/**
 * Daily safety net (billing job): every business on a paid plan gets its included credit for the current period
 * if a payment was recorded without it.
 *
 * @return string[] notes for the job log
 */
function sdPlanCreditDaily(): array
{
    if (!sdPlanCreditReady() || !sdNewPricingLive()) {
        return ['Included credit: waiting for the new pricing to go live.'];
    }
    $ids = Database::getInstance()->query("
        SELECT s.account_id FROM subscriptions s
        JOIN plan_limits l ON l.plan_id = s.plan_id AND l.limit_key = 'included_credits' AND l.limit_value > 0
        WHERE s.account_type = 'organization' AND s.status = 'active'
    ")->fetchAll(PDO::FETCH_COLUMN);
    $added = 0;
    $cents = 0;
    foreach ($ids as $id) {
        [$ok, $c] = sdPlanCreditGrantDue((int) $id);
        if ($ok) {
            $added++;
            $cents += $c;
        }
    }
    if (sdPlanCreditByInvoice()) {   // 0079: a paid invoice whose credit didn't land
        $st = Database::getInstance()->prepare("SELECT i.id FROM business_invoices i LEFT JOIN plan_credit_grants g ON g.organization_id = i.organization_id AND g.period_key = CONCAT('i', i.id)
            WHERE i.status = 'paid' AND i.included_credits > 0 AND i.organization_id IS NOT NULL AND i.paid_at >= ? AND g.id IS NULL");
        $st->execute([date('Y-m-d H:i:s', max(0, sdNewPricingLiveSince()))]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            [$ok, $c] = sdPlanCreditGrantForInvoice((int) $id);
            if ($ok) {
                $added++;
                $cents += $c;
            }
        }
    }
    return ["Included credit: {$added} business" . ($added === 1 ? '' : 'es') . ' topped up (' . sdCreditsText($cents) . ').'];
}

/** What this business's plan includes each month, in cents (0 when nothing). */
function sdPlanCreditMonthly(int $orgId): int
{
    $credits = $orgId > 0 ? entitlement('organization', $orgId, 'included_credits') : 0;
    return $credits === null || $credits <= 0 ? 0 : $credits * SD_CREDIT_UNIT_CENTS;
}

/** What a plan includes each month, in cents (0 when nothing or the plan doesn't exist). For the upgrade wording. */
function sdPlanCreditMonthlyFor(string $planCode): int
{
    $plan = sdPlansReady() ? sdPlanByCode($planCode) : null;
    $credits = $plan ? sdPlanLimit($plan, 'included_credits') : 0;
    return $credits === null || $credits <= 0 ? 0 : $credits * SD_CREDIT_UNIT_CENTS;
}
