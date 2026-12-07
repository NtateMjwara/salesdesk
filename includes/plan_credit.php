<?php
/**
 * SalesDesk — Listing credit included with a dealer plan (new pricing, phase 2, 0052).
 * Spec: docs/decisions/pricing-model.md §Dealer plans, §Credits and top-ups.
 *
 *   Pro includes 3 000 credits (R1 500) a month and Elite 5 000 (R2 500): the plan setting included_credits, so it
 *   changes in Admin → Plans. The credit lands each time the plan is paid for, once per paid period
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
    $cents = $credits * SD_CREDIT_UNIT_CENTS;
    $key   = sdPlanCreditPeriodKey($sub);
    $acct  = sdCreditAccount('organization', $orgId, true);
    if (!$acct) {
        return [false, 0, 'no credit account'];
    }

    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO plan_credit_grants (organization_id, period_key, subscription_id, plan_id, credits, cents)
                              VALUES (?, ?, ?, ?, ?, ?)");
        $ins->execute([$orgId, $key, (int) $sub['id'], (int) $sub['plan_id'], $credits, $cents]);
        if ($ins->rowCount() !== 1) {
            $pdo->rollBack();
            return [false, 0, 'already added for this period'];
        }
        $grantId   = (int) $pdo->lastInsertId();
        $a         = sdCreditLockAccount((int) $acct['id']);
        $paidAfter = (int) $a['paid_cents'] + $cents;
        $pdo->prepare("UPDATE credit_accounts SET paid_cents = ? WHERE id = ?")->execute([$paidAfter, (int) $a['id']]);
        $planName  = sdPlans()[(int) $sub['plan_id']]['name'] ?? 'your plan';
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
        ['credits' => $credits, 'cents' => $cents, 'period' => $key, 'plan' => sdPlans()[(int) $sub['plan_id']]['code'] ?? null], null);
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
