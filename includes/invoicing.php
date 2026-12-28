<?php
/**
 * SalesDesk — Business invoicing  (hybrid business billing, migration 0026)
 *
 * Enterprise (and any business plan SalesDesk agrees to invoice) is paid
 * monthly by EFT against an invoice. Business Pro pays online instead
 * (includes/billing.php).
 *
 *   START   superadmin → sdStartInvoicing(): subscription provider 'invoice',
 *           first invoice for [today, +1 month), due in SD_INVOICE_DUE_DAYS
 *   EACH MONTH  cron (sdInvoiceDaily): the next invoice is issued
 *           SD_INVOICE_LEAD_DAYS before the current period ends, due on the
 *           day the new period starts; emailed to the business with EFT details
 *   PAID    superadmin → sdMarkInvoicePaid(reference): the plan is paid
 *           through that period (+ SD_INVOICE_GRACE_DAYS)
 *   LATE    unpaid after the due date → subscription past_due, reminder to
 *           the business and superadmins; still unpaid SD_INVOICE_GRACE_DAYS
 *           after the due date → current_period_end passes → the daily lapse
 *           moves the business to Free (and 3b's 7-day dealership window)
 *   STOP    superadmin → sdStopInvoicing(): no more invoices; the plan runs
 *           to its paid-through date
 *
 * subscriptions.current_period_end for invoiced businesses = the end of the
 * last paid period + grace (before the first payment: first due date + grace).
 *
 * Prices exclude VAT (SalesDesk isn't VAT-registered yet), so invoices carry
 * no VAT line.
 *
 * Since 0079 (28 Dec 2026, docs/decisions/manual-payments.md) every dealer plan is
 * paid this way, by EFT with the business's account number as the reference:
 *   ORDER   the business (Plan page) or a superadmin → sdPlanOrder(): an invoice
 *           with starts_on_payment = 1. Nothing is owed on it and no plan runs
 *           until the money arrives; the month then starts that day. Not paid
 *           two weeks after its due date → cancelled by itself.
 *   PAID    includes/account_payments.php settles it → sdMarkInvoicePaid(…, 'account')
 *   LAPSED  an unpaid monthly invoice becomes an order again, so paying late
 *           starts a full month instead of paying for days without a plan
 *   Each invoice carries the listing credits of its own price (included_credits),
 *   added once, when it's paid (sdPlanCreditGrantForInvoice()).
 */

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/entitlements.php';
require_once __DIR__ . '/billing.php';
require_once __DIR__ . '/account_payments.php';

const SD_INVOICE_DUE_DAYS   = 7;   // first invoice: pay within a week
const SD_INVOICE_LEAD_DAYS  = 7;   // monthly invoices go out a week before the period starts
const SD_INVOICE_GRACE_DAYS = 7;   // unpaid this long after the due date → the plan lapses
const SD_ORDER_EXPIRE_DAYS  = 14;  // 0079: a plan ordered but not paid this long after its due date is cancelled


// ============================================================
// READINESS + LOOKUPS
// ============================================================

function sdInvoicingReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHas('business_invoices');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

function sdInvoiceNumber(int $id, ?string $issuedAt = null): string
{
    $prefix = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) getPlatformConfig('business_invoice_prefix', 'SDB'))) ?: 'SDB';
    return $prefix . '-' . date('Y', $issuedAt ? strtotime($issuedAt) : time()) . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
}

function sdInvoice(int $id): ?array
{
    if (!sdInvoicingReady()) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT * FROM business_invoices WHERE id = ?");
    $s->execute([$id]);
    return $s->fetch() ?: null;
}

/** A business's invoices, newest first. */
function sdOrgInvoices(int $orgId, int $limit = 24): array
{
    if (!sdInvoicingReady() || $orgId <= 0) {
        return [];
    }
    $s = Database::getInstance()->prepare("SELECT * FROM business_invoices WHERE organization_id = ?
                                           ORDER BY period_start DESC, id DESC LIMIT " . max(1, min(120, $limit)));
    $s->execute([$orgId]);
    return $s->fetchAll();
}

/** Is the business invoiced right now (an invoice subscription in force)? */
function sdOrgInvoiced(int $orgId): ?array
{
    $sub = sdSubscription('organization', $orgId);
    return $sub && ($sub['provider'] ?? '') === 'invoice' && sdSubscriptionGrants($sub) ? $sub : null;
}

/** 0079: a plan that starts when this invoice is paid (nothing is owed on it before that). */
function sdInvoiceIsOrder(array $inv): bool
{
    return $inv['status'] === 'open' && (int) ($inv['starts_on_payment'] ?? 0) === 1;
}

/** Overdue = open and past its due date. An order isn't owed, so it's never overdue. */
function sdInvoiceOverdue(array $inv): bool
{
    return $inv['status'] === 'open' && !sdInvoiceIsOrder($inv) && strtotime((string) $inv['due_at']) < time();
}

/** "Open", "Overdue", "Paid", "Void". */
function sdInvoiceStatusLabel(array $inv): string
{
    return $inv['status'] === 'open' ? (sdInvoiceOverdue($inv) ? 'Overdue' : 'Open') : ucfirst((string) $inv['status']);
}

function sdInvoiceGuard(int $actorId): ?string
{
    require_once __DIR__ . '/superadmin.php';
    if (!sdInvoicingReady()) {
        return 'Run 0026 Business billing in Admin → Migrations first.';
    }
    return isSuperadmin($actorId) ? null : 'Only a superadmin can manage business invoices.';
}


// ============================================================
// START / STOP
// ============================================================

/**
 * Put a business on monthly invoicing for a paid business plan.
 *
 * @return array{0:bool,1:string}
 */
function sdStartInvoicing(int $orgId, string $planCode, int $actorId): array
{
    if ($err = sdInvoiceGuard($actorId)) {
        return [false, $err];
    }
    if (sdAccountsReady()) {   // 0079: the plan starts when the money arrives
        [$ok, $msg] = sdPlanOrder($orgId, $planCode, $actorId);
        return [$ok, $msg];
    }
    $plan = sdPlanByCode($planCode);
    if (!$plan || $plan['audience'] !== 'organization' || $plan['is_default'] || (int) $plan['price_cents'] <= 0) {
        return [false, 'Choose a paid business plan.'];
    }
    $cur = sdSubscription('organization', $orgId);
    if ($cur && sdSubscriptionGrants($cur) && in_array((string) ($cur['provider'] ?? ''), ['payfast', 'stitch'], true) && !(int) $cur['cancel_at_period_end']) {
        return [false, 'This business pays online (' . ($cur['provider'] === 'stitch' ? 'Stitch' : 'PayFast') . '). Cancel that subscription first.'];
    }
    if ($cur && ($cur['provider'] ?? '') === 'invoice' && sdSubscriptionGrants($cur) && !(int) $cur['cancel_at_period_end']) {
        return [false, 'This business is already invoiced monthly.'];
    }
    if (!array_key_exists('max_dealerships', sdLimitOverrides('organization', $orgId))
        && ($e = sdDealershipLimitGuard($orgId, sdPlanLimit($plan, 'max_dealerships')))) {
        return [false, $e];
    }
    $pdo  = Database::getInstance();
    $org  = $pdo->prepare("SELECT id, name FROM organizations WHERE id = ? AND is_active = 1");
    $org->execute([$orgId]);
    $org  = $org->fetch();
    if (!$org) {
        return [false, 'That business wasn’t found.'];
    }
    $start = date('Y-m-d');
    $due   = date('Y-m-d 23:59:59', strtotime('+' . SD_INVOICE_DUE_DAYS . ' days'));
    $until = date('Y-m-d 23:59:59', strtotime($due . ' +' . SD_INVOICE_GRACE_DAYS . ' days'));
    $oldCode = $cur ? (sdPlans()[(int) $cur['plan_id']]['code'] ?? null) : (sdDefaultPlan('organization')['code'] ?? null);

    $pdo->prepare("
        INSERT INTO subscriptions
            (account_type, account_id, plan_id, status, started_at, current_period_end, provider, provider_ref,
             amount_cents, cancel_at_period_end, last_payment_at, last_failed_at, note, updated_by, created_at, updated_at)
        VALUES ('organization', ?, ?, 'active', NOW(), ?, 'invoice', NULL, ?, 0, NULL, NULL, 'Invoiced monthly (EFT)', ?, NOW(), NOW())
        ON DUPLICATE KEY UPDATE
            plan_id = VALUES(plan_id), status = 'active', started_at = NOW(), current_period_end = VALUES(current_period_end),
            provider = 'invoice', provider_ref = NULL, amount_cents = VALUES(amount_cents), cancel_at_period_end = 0,
            last_payment_at = NULL, last_failed_at = NULL, note = VALUES(note), updated_by = VALUES(updated_by), updated_at = NOW()
    ")->execute([$orgId, (int) $plan['id'], $until, (int) $plan['price_cents'], $actorId]);

    writeAuditLog('plan.changed', 'organization', $orgId, ['plan' => $oldCode],
        ['plan' => $plan['code'], 'status' => 'active', 'until' => $until, 'note' => 'Invoiced monthly (EFT)'], $actorId);
    $invId = sdIssueInvoice($orgId, $plan, $start, $due, $actorId);
    sdBillingNotify('organization', $orgId, 'You’re on ' . $plan['name'],
        'SalesDesk will invoice you monthly. Your first invoice is on your Plan page — please pay by EFT within '
        . SD_INVOICE_DUE_DAYS . ' days.');
    sdPlanChangedRecheck('organization', $orgId);
    return [true, "{$org['name']} is now on {$plan['name']}, invoiced monthly. Invoice " . sdInvoiceNumber($invId) . ' was issued and emailed.'];
}

/**
 * 0079: order a paid plan. An invoice goes out; the plan starts the day it's paid. Asked for by the business on its
 * Plan page (the caller checks sdCanManageBilling()) or by a superadmin for them. Carrying on with a plan that was
 * stopped follows on from the month already paid for; moving up starts a new month at once, and the rest of the month
 * already paid for isn't refunded (terms).
 *
 * @return array{0:bool,1:string,2:?int} [ok, message, invoice id]
 */
function sdPlanOrder(int $orgId, string $planCode, int $actorId): array
{
    if (!sdAccountsReady() || !sdPlansReady()) {
        return [false, 'Invoices aren’t ready yet.', null];
    }
    $plan = sdPlanByCode($planCode);
    if (!$plan || !sdPlanCanOrder($plan)) {
        return [false, 'That plan isn’t available.', null];
    }
    $pdo = Database::getInstance();
    $org = $pdo->prepare('SELECT id, name FROM organizations WHERE id = ? AND is_active = 1');
    $org->execute([$orgId]);
    $org = $org->fetch();
    if (!$org) {
        return [false, 'That business wasn’t found.', null];
    }
    $cur     = sdSubscription('organization', $orgId);
    $grants  = $cur && sdSubscriptionGrants($cur) && $cur['status'] !== 'comped';
    $curPlan = $grants ? (sdPlans(null, true)[(int) $cur['plan_id']] ?? null) : null;
    if ($grants && sdSubIsOnline($cur) && !(int) $cur['cancel_at_period_end']) {
        return [false, 'This plan is paid by card. Cancel the card subscription first.', null];
    }
    if ($grants && $curPlan && (int) $curPlan['id'] === (int) $plan['id'] && $cur['provider'] === 'invoice') {
        return (int) $cur['cancel_at_period_end'] ? sdPlanResume($orgId, $cur, $plan, $actorId)
            : [false, $org['name'] . ' is already on ' . $plan['name'] . ', and the next invoice goes out by itself.', null];
    }
    if ($grants && $curPlan && (int) $curPlan['sort_order'] > (int) $plan['sort_order'] && !(int) $cur['cancel_at_period_end']) {
        return [false, 'To move down to ' . $plan['name'] . ', stop ' . $curPlan['name'] . ' first. It stays on until the end of the month that’s paid for, and ' . $plan['name'] . ' can start after it.', null];
    }
    if (!array_key_exists('max_dealerships', sdLimitOverrides('organization', $orgId))
        && ($e = sdDealershipLimitGuard($orgId, sdPlanLimit($plan, 'max_dealerships')))) {
        require_once __DIR__ . '/superadmin.php';
        return [false, isSuperadmin($actorId) ? $e : $plan['name'] . ' covers fewer dealerships than this business has. Contact SalesDesk and we’ll sort it out with you.', null];
    }
    $open = $pdo->prepare("SELECT * FROM business_invoices WHERE organization_id = ? AND status = 'open' AND starts_on_payment = 1 ORDER BY id");
    $open->execute([$orgId]);
    foreach ($open->fetchAll() as $o) {
        if ((int) $o['plan_id'] === (int) $plan['id'] && (int) $o['amount_cents'] === (int) $plan['price_cents']) {
            return [true, 'Invoice ' . $o['invoice_number'] . ' for ' . $plan['name'] . ' is already waiting. The plan starts when it’s paid.', (int) $o['id']];
        }
        sdInvoiceCancel((int) $o['id'], 'Replaced by an invoice for ' . $plan['name'], $actorId);   // changed their mind
    }
    $id  = sdIssueInvoice($orgId, $plan, date('Y-m-d'), date('Y-m-d 23:59:59', strtotime('+' . SD_INVOICE_DUE_DAYS . ' days')), $actorId, true);
    $inv = sdInvoice($id);
    if ($inv && $inv['status'] === 'paid') {
        return [true, 'Invoice ' . $inv['invoice_number'] . ' was paid from the money already on the account, so ' . $plan['name'] . ' has started.', $id];
    }
    return [true, 'Invoice ' . $inv['invoice_number'] . ' for ' . $plan['name'] . ' is ready and emailed. Pay ' . sdPayMoney((int) $inv['amount_cents'])
        . ' by EFT with ' . sdPayReference('organization', $orgId, (string) $inv['invoice_number']) . ' as the reference. The plan starts '
        . (($w = sdOrderWaitsUntil($inv)) ? 'when ' . $curPlan['name'] . ' ends on ' . date('j M Y', strtotime($w . ' -1 day')) . ', once it’s paid.' : 'the day the payment arrives.'), $id];
}

/** Carry on with a plan that was stopped and is still running: nothing to pay now, the next invoice goes out as usual. */
function sdPlanResume(int $orgId, array $sub, array $plan, int $actorId): array
{
    $pdo = Database::getInstance();
    $s   = $pdo->prepare("SELECT MAX(period_end) FROM business_invoices WHERE organization_id = ? AND status = 'paid'");
    $s->execute([$orgId]);
    $end   = $s->fetchColumn() ?: date('Y-m-d', strtotime($sub['current_period_end'] . ' +1 second'));
    $until = date('Y-m-d 23:59:59', strtotime($end . ' +' . SD_INVOICE_GRACE_DAYS . ' days'));
    $pdo->prepare('UPDATE subscriptions SET cancel_at_period_end = 0, current_period_end = ?, updated_by = ?, updated_at = NOW() WHERE id = ?')->execute([$until, $actorId, (int) $sub['id']]);
    // A smaller plan that was ordered to follow it isn't needed now; money it had received goes back to the balance.
    $o = $pdo->prepare("SELECT id FROM business_invoices WHERE organization_id = ? AND status = 'open' AND starts_on_payment = 1");
    $o->execute([$orgId]);
    foreach ($o->fetchAll(PDO::FETCH_COLUMN) as $oid) {
        sdInvoiceCancel((int) $oid, $plan['name'] . ' carries on', $actorId);
    }
    writeAuditLog('plan.resumed', 'organization', $orgId, null, ['plan' => $plan['code'], 'paid_until' => $end], $actorId);
    return [true, $plan['name'] . ' carries on. It’s paid until ' . date('j M Y', strtotime($end . ' -1 day')) . ', and we email the next invoice ' . SD_INVOICE_LEAD_DAYS . ' days before then.', null];
}

/**
 * A smaller plan ordered while a bigger one that was stopped still runs: it starts when that one ends, so nobody loses
 * a month they paid for. Returns that date (Y-m-d), or null when the order may start straight away.
 */
function sdOrderWaitsUntil(array $inv): ?string
{
    if (!sdInvoiceIsOrder($inv) || !$inv['organization_id']) {
        return null;
    }
    $cur = sdSubscription('organization', (int) $inv['organization_id']);
    if (!sdSubscriptionGrants($cur) || $cur['status'] === 'comped' || !(int) $cur['cancel_at_period_end'] || !$cur['current_period_end']) {
        return null;
    }
    $plans = sdPlans(null, true);
    return (int) ($plans[(int) $cur['plan_id']]['sort_order'] ?? 0) > (int) ($plans[(int) $inv['plan_id']]['sort_order'] ?? 0)
        ? date('Y-m-d', strtotime($cur['current_period_end'] . ' +1 second')) : null;
}

/** May a business order this plan itself? */
function sdPlanCanOrder(array $plan): bool
{
    require_once __DIR__ . '/pricing_model.php';
    return $plan['audience'] === 'organization' && !$plan['is_default'] && $plan['is_active'] && (int) $plan['price_cents'] > 0
        && !(sdNewPricingLive() && sdNewPricingPlanRole((string) $plan['code']) === 'retiring');
}

/** 0079: cancel an open invoice; anything it had received goes back to the account's balance. Callers check who may. */
function sdInvoiceCancel(int $invId, string $reason, ?int $actorId): bool
{
    $inv = sdInvoice($invId);
    $up  = Database::getInstance()->prepare("UPDATE business_invoices SET status = 'void', void_reason = ?, marked_by = ? WHERE id = ? AND status = 'open'");
    $up->execute([mb_substr($reason, 0, 255), $actorId, $invId]);
    if ($up->rowCount() !== 1) {
        return false;
    }
    if (sdAccountsReady()) {
        sdItemRelease('invoice', $invId);
    }
    writeAuditLog('invoice.voided', 'organization', (int) $inv['organization_id'], ['status' => 'open'], ['invoice' => $inv['invoice_number'], 'reason' => $reason], $actorId);
    return true;
}

/** 0079: the business cancels a plan it ordered and hasn't paid for (the caller checks sdCanManageBilling()). */
function sdPlanOrderCancel(int $orgId, int $invId, int $actorId): array
{
    $inv = sdInvoice($invId);
    if (!$inv || (int) $inv['organization_id'] !== $orgId || !sdInvoiceIsOrder($inv)) {
        return [false, 'That invoice can’t be cancelled here.'];
    }
    if (sdItemReceived('invoice', $invId) > 0) {
        return [false, 'We’ve already received part of this invoice. Contact SalesDesk and we’ll sort it out.'];
    }
    return sdInvoiceCancel($invId, 'Cancelled by the business', $actorId)
        ? [true, 'Invoice ' . $inv['invoice_number'] . ' cancelled. Nothing is owed on it.'] : [false, 'That invoice isn’t open any more.'];
}

/**
 * Stop invoicing: no more invoices; the plan runs until its paid-through
 * date (current_period_end), then Free. Open invoices stay open (0079: except one for a
 * month that hasn't started, which is cancelled).
 * $byOwner: the business stops it itself; the caller checked sdCanManageBilling().
 */
function sdStopInvoicing(int $orgId, int $actorId, bool $byOwner = false): array
{
    if (!$byOwner && ($err = sdInvoiceGuard($actorId))) {
        return [false, $err];
    }
    $sub = sdOrgInvoiced($orgId);
    if (!$sub) {
        return [false, 'This business isn’t invoiced.'];
    }
    if ((int) $sub['cancel_at_period_end']) {
        return [true, 'Invoicing is already stopped.'];
    }
    // Paid through = last paid period's end; before any payment, the plan ends now.
    $s = Database::getInstance()->prepare("SELECT MAX(period_end) FROM business_invoices WHERE organization_id = ? AND status = 'paid'");
    $s->execute([$orgId]);
    $paidThrough = $s->fetchColumn();
    $end = $paidThrough ? date('Y-m-d 23:59:59', strtotime($paidThrough . ' -1 day')) : date('Y-m-d H:i:s');
    Database::getInstance()->prepare("UPDATE subscriptions SET cancel_at_period_end = 1, current_period_end = ?, updated_by = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$end, $actorId, (int) $sub['id']]);
    if (sdAccountsReady()) {
        $next = Database::getInstance()->prepare("SELECT id FROM business_invoices WHERE organization_id = ? AND status = 'open' AND starts_on_payment = 0 AND period_start >= ?");
        $next->execute([$orgId, $paidThrough ?: date('Y-m-d')]);
        foreach ($next->fetchAll(PDO::FETCH_COLUMN) as $nid) {
            sdInvoiceCancel((int) $nid, 'The plan was stopped before this month', $actorId);
        }
    }
    writeAuditLog('plan.cancelled', 'organization', $orgId, null, ['until' => $end, 'via' => 'invoicing_stopped'], $actorId);
    sdBillingNotify('organization', $orgId, 'Invoicing stopped',
        'SalesDesk has stopped invoicing your plan. It stays on until ' . date('j M Y', strtotime($end)) . ', then you’re on Free.');
    return [true, 'Invoicing stopped. The plan stays on until ' . date('j M Y', strtotime($end)) . '.'];
}


// ============================================================
// ISSUE / EMAIL
// ============================================================

/** Create an invoice for one month from $periodStart and email it. Returns its id. */
function sdIssueInvoice(int $orgId, array $plan, string $periodStart, string $dueAt, ?int $actorId, bool $startsOnPayment = false): int
{
    $pdo  = Database::getInstance();
    $name = (string) $pdo->query('SELECT name FROM organizations WHERE id = ' . $orgId)->fetchColumn();
    $end  = date('Y-m-d', strtotime($periodStart . ' +1 month'));
    $pdo->prepare("
        INSERT INTO business_invoices (organization_id, billed_to, plan_id, plan_name, period_start, period_end, amount_cents, status, issued_at, due_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, 'open', NOW(), ?)
    ")->execute([$orgId, $name, (int) $plan['id'], (string) $plan['name'], $periodStart, $end, (int) $plan['price_cents'], $dueAt]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("UPDATE business_invoices SET invoice_number = ? WHERE id = ?")->execute([sdInvoiceNumber($id), $id]);
    if (sdAccountsReady()) {   // 0079: the credits that come with this price, fixed now
        $over    = sdLimitOverrides('organization', $orgId);
        $credits = array_key_exists('included_credits', $over) ? $over['included_credits']['limit_value'] : sdPlanLimit($plan, 'included_credits');
        $pdo->prepare('UPDATE business_invoices SET starts_on_payment = ?, included_credits = ? WHERE id = ?')->execute([$startsOnPayment ? 1 : 0, max(0, (int) $credits), $id]);
    }
    writeAuditLog('invoice.issued', 'organization', $orgId, null,
        ['invoice' => sdInvoiceNumber($id), 'period' => $startsOnPayment ? 'starts when paid' : $periodStart . '–' . $end, 'amount_cents' => (int) $plan['price_cents']], $actorId);
    sdAccountApply('organization', $orgId, $actorId);   // 0079: money already on the account pays it
    sdEmailInvoice($id);
    return $id;
}

/** Email an invoice to the business's billing contacts. Returns how many got it. */
function sdEmailInvoice(int $invId): int
{
    $inv = sdInvoice($invId);
    if (!$inv || !$inv['organization_id']) {
        return 0;
    }
    require_once __DIR__ . '/mailer.php';
    $pdo  = Database::getInstance();
    $ids  = sdBillingOrgContacts((int) $inv['organization_id']);
    $sent = 0;
    if ($ids) {
        $s = $pdo->query('SELECT email FROM users WHERE status = \'active\' AND id IN (' . implode(',', array_map('intval', $ids)) . ')');
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $email) {
            if (sendBusinessInvoice((string) $email, $inv)) {
                $sent++;
            }
        }
    }
    $pdo->prepare("UPDATE business_invoices SET emailed_at = NOW() WHERE id = ?")->execute([$invId]);
    if ($inv['status'] === 'paid') {
        return $sent;   // 0079: paid from the account's balance; the payment notice says so
    }
    $order = sdInvoiceIsOrder($inv);
    sdBillingNotify('organization', (int) $inv['organization_id'], 'Invoice ' . $inv['invoice_number'],
        'R' . number_format($inv['amount_cents'] / 100, 2, '.', ',') . ' for ' . $inv['plan_name']
        . ($order ? '. The plan starts the day your payment arrives. Pay by EFT'
                  : ', ' . date('j M', strtotime((string) $inv['period_start'])) . ' – ' . date('j M Y', strtotime($inv['period_end'] . ' -1 day'))
                    . '. Please pay by EFT by ' . date('j M Y', strtotime((string) $inv['due_at'])))
        . ' with ' . sdPayReference('organization', (int) $inv['organization_id'], (string) $inv['invoice_number']) . ' as the reference.');
    return $sent;
}


// ============================================================
// PAID / VOID
// ============================================================

/**
 * A superadmin records an EFT payment. The plan is then paid through the
 * invoice's period (+ grace). A late payment after a lapse puts the
 * business back on the plan.
 *
 * @return array{0:bool,1:string}
 */
function sdMarkInvoicePaid(int $invId, string $reference, int $actorId, string $via = 'eft'): array
{
    // 0043: paid online through Stitch (confirmed with Stitch, includes/stitch_payments.php): no superadmin needed.
    // 0079: 'account' = covered by payments a superadmin recorded (includes/account_payments.php).
    $online = $via === 'stitch' || $via === 'account';
    if (!$online && ($err = sdInvoiceGuard($actorId))) {
        return [false, $err];
    }
    if ($online && !sdInvoicingReady()) {
        return [false, 'Invoicing isn’t set up.'];
    }
    $markedBy = $actorId > 0 ? $actorId : null;
    $inv = sdInvoice($invId);
    if (!$inv || $inv['status'] !== 'open') {
        return [false, 'That invoice isn’t open.'];
    }
    $reference = mb_substr(trim($reference), 0, 80);
    if ($reference === '') {
        return [false, 'Enter the EFT reference (or a short note) so the payment can be traced.'];
    }
    $pdo = Database::getInstance();
    $up = $pdo->prepare("UPDATE business_invoices SET status = 'paid', paid_at = NOW(), paid_reference = ?, marked_by = ? WHERE id = ? AND status = 'open'");
    $up->execute([$reference, $markedBy, $invId]);
    if ($up->rowCount() !== 1) {
        return [false, 'That invoice was already paid.'];   // e.g. the online payment was confirmed twice at once
    }
    $orgId = (int) $inv['organization_id'];
    $ready = sdAccountsReady();
    if ($ready && $orgId && $inv['plan_id'] && ((int) $inv['starts_on_payment'] === 1 || !sdSubscriptionGrants(sdSubscription('organization', $orgId)))) {
        sdPlanStartFromInvoice($inv, $markedBy);
        writeAuditLog('invoice.paid', 'organization', $orgId, ['status' => 'open'], ['invoice' => $inv['invoice_number'], 'reference' => $reference, 'via' => $via], $markedBy);
        return [true, 'Invoice ' . $inv['invoice_number'] . ' marked paid.'];
    }
    if ($orgId) {
        $until = date('Y-m-d 23:59:59', strtotime($inv['period_end'] . ' +' . SD_INVOICE_GRACE_DAYS . ' days'));
        $sub   = sdSubscription('organization', $orgId);
        if ($sub && ($sub['provider'] ?? '') === 'invoice') {
            $newEnd = max(strtotime((string) $sub['current_period_end']), strtotime($until));
            // Stopped invoicing: paid through the period, no grace on top.
            if ((int) $sub['cancel_at_period_end']) {
                $newEnd = max(strtotime((string) $sub['current_period_end']), strtotime($inv['period_end'] . ' -1 day 23:59:59'));
            }
            $pdo->prepare("UPDATE subscriptions SET status = 'active', current_period_end = ?, last_payment_at = NOW(), last_failed_at = NULL, amount_cents = ?, updated_at = NOW() WHERE id = ?")
                ->execute([date('Y-m-d H:i:s', $newEnd), (int) $inv['amount_cents'], (int) $sub['id']]);
        } elseif (!$sub && $inv['plan_id'] && strtotime($until) > time()) {
            // Lapsed for non-payment, then paid: back on the plan, invoicing continues.
            $pdo->prepare("
                INSERT INTO subscriptions (account_type, account_id, plan_id, status, started_at, current_period_end, provider,
                                           amount_cents, cancel_at_period_end, last_payment_at, note, updated_by, created_at, updated_at)
                VALUES ('organization', ?, ?, 'active', NOW(), ?, 'invoice', ?, 0, NOW(), 'Invoiced monthly (EFT)', ?, NOW(), NOW())
            ")->execute([$orgId, (int) $inv['plan_id'], $until, (int) $inv['amount_cents'], $markedBy]);
            writeAuditLog('plan.changed', 'organization', $orgId, ['plan' => sdDefaultPlan('organization')['code'] ?? null],
                ['plan' => sdPlans(null, true)[(int) $inv['plan_id']]['code'] ?? null, 'status' => 'active', 'until' => $until, 'note' => 'Restored: invoice paid'], $markedBy);
        }
        sdBillingNotify('organization', $orgId, 'Payment received — thank you',
            'Invoice ' . $inv['invoice_number'] . ' is paid. Your plan is paid up to ' . date('j M Y', strtotime($inv['period_end'] . ' -1 day')) . '.');
        sdPlanChangedRecheck('organization', $orgId);
        sdInvoiceGrantCredit($invId);
    }
    writeAuditLog('invoice.paid', 'organization', $orgId, ['status' => 'open'],
        ['invoice' => $inv['invoice_number'], 'reference' => $reference, 'via' => $via], $markedBy);
    return [true, 'Invoice ' . $inv['invoice_number'] . ' marked paid.'];
}

/** 0079: the listing credit that comes with a paid invoice. Never lets it break the payment. */
function sdInvoiceGrantCredit(int $invId): void
{
    try {
        require_once __DIR__ . '/plan_credit.php';
        sdPlanCreditGrantForInvoice($invId);
    } catch (Throwable $e) {
        error_log('[SalesDesk invoicing] credit for invoice ' . $invId . ': ' . $e->getMessage());   // the daily job adds it
    }
}

/**
 * 0079: this invoice's plan starts now: the money has arrived. The month runs from today, or, when the business is
 * carrying on with the same plan, from the end of the month it has already paid for.
 */
function sdPlanStartFromInvoice(array $inv, ?int $actorId): void
{
    $pdo    = Database::getInstance();
    $orgId  = (int) $inv['organization_id'];
    $cur    = sdSubscription('organization', $orgId);
    $grants = sdSubscriptionGrants($cur) && $cur['status'] !== 'comped';
    $same   = $grants && (int) $cur['plan_id'] === (int) $inv['plan_id'];
    $start  = date('Y-m-d');
    if ($same) {
        $st = $pdo->prepare("SELECT MAX(period_end) FROM business_invoices WHERE organization_id = ? AND status = 'paid' AND id <> ? AND plan_id = ?");
        $st->execute([$orgId, (int) $inv['id'], (int) $inv['plan_id']]);
        $end = $st->fetchColumn() ?: ($cur['current_period_end'] ? date('Y-m-d', strtotime($cur['current_period_end'] . ' +1 second')) : null);
        if ($end && $end > $start) {
            $start = (string) $end;
        }
    }
    $end   = date('Y-m-d', strtotime($start . ' +1 month'));
    $until = date('Y-m-d 23:59:59', strtotime($end . ' +' . SD_INVOICE_GRACE_DAYS . ' days'));
    $pdo->prepare('UPDATE business_invoices SET period_start = ?, period_end = ? WHERE id = ?')->execute([$start, $end, (int) $inv['id']]);
    $pdo->prepare("
        INSERT INTO subscriptions
            (account_type, account_id, plan_id, status, started_at, current_period_end, provider, provider_ref,
             amount_cents, cancel_at_period_end, last_payment_at, last_failed_at, note, updated_by, created_at, updated_at)
        VALUES ('organization', ?, ?, 'active', NOW(), ?, 'invoice', NULL, ?, 0, NOW(), NULL, 'Invoiced monthly (EFT)', ?, NOW(), NOW())
        ON DUPLICATE KEY UPDATE
            started_at = IF(plan_id = VALUES(plan_id), started_at, NOW()), plan_id = VALUES(plan_id), status = 'active',
            current_period_end = VALUES(current_period_end), provider = 'invoice', provider_ref = NULL, amount_cents = VALUES(amount_cents),
            cancel_at_period_end = 0, last_payment_at = NOW(), last_failed_at = NULL, note = VALUES(note), updated_by = VALUES(updated_by), updated_at = NOW()
    ")->execute([$orgId, (int) $inv['plan_id'], $until, (int) $inv['amount_cents'], $actorId]);
    // A month of the old plan, or this plan's order, that was still waiting: nobody has to pay it now.
    $old = $pdo->prepare("SELECT id FROM business_invoices WHERE organization_id = ? AND status = 'open' AND id <> ?");
    $old->execute([$orgId, (int) $inv['id']]);
    foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $oid) {
        sdInvoiceCancel((int) $oid, 'Replaced: ' . $inv['plan_name'] . ' started with invoice ' . $inv['invoice_number'], $actorId);
    }
    $plans = sdPlans(null, true);
    writeAuditLog('plan.changed', 'organization', $orgId, ['plan' => $cur ? ($plans[(int) $cur['plan_id']]['code'] ?? null) : (sdDefaultPlan('organization')['code'] ?? null)],
        ['plan' => $plans[(int) $inv['plan_id']]['code'] ?? null, 'status' => 'active', 'until' => $until, 'note' => 'Started: invoice ' . $inv['invoice_number'] . ' paid'], $actorId);
    sdBillingNotify('organization', $orgId, $same ? $inv['plan_name'] . ' carries on' : 'You’re on ' . $inv['plan_name'],
        'Invoice ' . $inv['invoice_number'] . ' is paid, thank you. ' . $inv['plan_name'] . ' runs from ' . date('j M', strtotime($start)) . ' to '
        . date('j M Y', strtotime($end . ' -1 day')) . '. We send the next invoice a week before it ends.');
    sdPlanChangedRecheck('organization', $orgId);
    sdInvoiceGrantCredit((int) $inv['id']);
}

/** Cancel an invoice issued in error (it no longer counts as owed). */
function sdVoidInvoice(int $invId, string $reason, int $actorId): array
{
    if ($err = sdInvoiceGuard($actorId)) {
        return [false, $err];
    }
    $inv = sdInvoice($invId);
    if (!$inv || $inv['status'] !== 'open') {
        return [false, 'Only an open invoice can be voided.'];
    }
    $reason = mb_substr(trim($reason), 0, 255);
    if ($reason === '') {
        return [false, 'Say why the invoice is being voided.'];
    }
    $back = sdItemReceived('invoice', $invId);
    if (!sdInvoiceCancel($invId, $reason, $actorId)) {
        return [false, 'Only an open invoice can be voided.'];
    }
    return [true, 'Invoice ' . $inv['invoice_number'] . ' voided.' . ($back > 0 ? ' The ' . sdPayMoney($back) . ' it had received is back on the account.' : '')];
}

/** Superadmin: email an invoice again. */
function sdResendInvoice(int $invId, int $actorId): array
{
    if ($err = sdInvoiceGuard($actorId)) {
        return [false, $err];
    }
    $inv = sdInvoice($invId);
    if (!$inv || $inv['status'] === 'void') {
        return [false, 'That invoice can’t be sent.'];
    }
    $n  = sdEmailInvoice($invId);
    $to = $inv['organization_id'] ? count(sdBillingOrgContacts((int) $inv['organization_id'])) : 0;
    return [true, 'Invoice ' . $inv['invoice_number'] . ($n
        ? " emailed again to {$n} contact" . ($n === 1 ? '' : 's') . '.'
        : ($to ? ' could not be emailed just now (check the mail settings) — it’s on their Plan page and in their notifications.'
               : ' has no one to email (the business has no principal) — it’s on their Plan page.'))];
}


// ============================================================
// DAILY (cron/billing-daily.php)
// ============================================================

/**
 * Issue next month's invoices, flag overdue ones. (The lapse itself is
 * sdBillingLapse(): current_period_end passes.)
 *
 * @return string[] notes for the cron log
 */
function sdInvoiceDaily(): array
{
    if (!sdInvoicingReady() || !sdPlansReady()) {
        return ['Invoices: not ready (run 0026).'];
    }
    $pdo   = Database::getInstance();
    $notes = [];

    // 1. Next invoice, SD_INVOICE_LEAD_DAYS before the current period ends.
    $subs = $pdo->query("SELECT * FROM subscriptions WHERE account_type = 'organization' AND provider = 'invoice' AND cancel_at_period_end = 0")->fetchAll();
    foreach ($subs as $sub) {
        if (!sdSubscriptionGrants($sub)) {
            continue;
        }
        $orgId = (int) $sub['account_id'];
        $last  = $pdo->prepare("SELECT MAX(period_end) FROM business_invoices WHERE organization_id = ? AND status <> 'void'"
            . (sdAccountsReady() ? " AND NOT (status = 'open' AND starts_on_payment = 1)" : ''));   // an order's month starts when it's paid
        $last->execute([$orgId]);
        $lastEnd = $last->fetchColumn();
        if (!$lastEnd) {
            continue;   // started by sdStartInvoicing, which issues the first one
        }
        $guard = 0;
        while (strtotime((string) $lastEnd) <= strtotime('+' . SD_INVOICE_LEAD_DAYS . ' days') && $guard++ < 3) {
            $plan = sdPlans(null, true)[(int) $sub['plan_id']] ?? null;
            if (!$plan) {
                break;
            }
            $due = date('Y-m-d 23:59:59', max(strtotime((string) $lastEnd), strtotime('+' . SD_INVOICE_DUE_DAYS . ' days')));
            $id  = sdIssueInvoice($orgId, $plan, (string) $lastEnd, $due, null);
            $notes[] = 'invoice ' . sdInvoiceNumber($id) . " issued to business #{$orgId}";
            $lastEnd = date('Y-m-d', strtotime($lastEnd . ' +1 month'));
        }
    }

    // 0079: plans ordered but not paid: one reminder when the due date passes, then cancelled by themselves.
    $debts = '';
    if (sdAccountsReady()) {
        $debts  = ' AND starts_on_payment = 0';
        $orders = $pdo->query("SELECT * FROM business_invoices WHERE status = 'open' AND starts_on_payment = 1 AND due_at < NOW() AND organization_id IS NOT NULL")->fetchAll();
        foreach ($orders as $o) {
            $orgId = (int) $o['organization_id'];
            if (sdItemReceived('invoice', (int) $o['id']) >= (int) $o['amount_cents']) {
                continue;   // paid, waiting for a bigger plan to end
            }
            if (strtotime((string) $o['due_at']) < strtotime('-' . SD_ORDER_EXPIRE_DAYS . ' days') && sdItemReceived('invoice', (int) $o['id']) === 0) {
                sdInvoiceCancel((int) $o['id'], 'Not paid, so the order ended', null);
                $notes[] = 'invoice ' . $o['invoice_number'] . ' (plan never paid) cancelled';
            } elseif ($o['reminded_at'] === null) {
                sdBillingNotify('organization', $orgId, $o['plan_name'] . ' is waiting for your payment',
                    'We haven’t received payment for invoice ' . $o['invoice_number'] . ' yet, so ' . $o['plan_name'] . ' hasn’t started. It starts the day your EFT arrives, with '
                    . sdPayReference('organization', $orgId, (string) $o['invoice_number']) . ' as the reference. Changed your mind? Ignore this: nothing is owed, and the invoice is cancelled after '
                    . date('j M', strtotime($o['due_at'] . ' +' . SD_ORDER_EXPIRE_DAYS . ' days')) . '.', true);
                $pdo->prepare('UPDATE business_invoices SET reminded_at = NOW() WHERE id = ?')->execute([(int) $o['id']]);
                $notes[] = 'invoice ' . $o['invoice_number'] . ' (plan not paid yet) — reminder sent';
            }
        }
    }

    // 2. Overdue: past_due + one reminder (to the business and superadmins).
    $over = $pdo->query("SELECT * FROM business_invoices WHERE status = 'open' AND due_at < NOW() AND reminded_at IS NULL AND organization_id IS NOT NULL{$debts}")->fetchAll();
    foreach ($over as $inv) {
        $orgId = (int) $inv['organization_id'];
        $pdo->prepare("UPDATE subscriptions SET status = 'past_due', last_failed_at = NOW(), updated_at = NOW()
                       WHERE account_type = 'organization' AND account_id = ? AND provider = 'invoice' AND status = 'active'")
            ->execute([$orgId]);
        $lapse = date('j M Y', strtotime($inv['due_at'] . ' +' . SD_INVOICE_GRACE_DAYS . ' days'));
        sdBillingNotify('organization', $orgId, 'Invoice ' . $inv['invoice_number'] . ' is overdue',
            'We haven’t received ' . (sdItemReceived('invoice', (int) $inv['id']) > 0 ? 'the full amount' : 'payment') . ' yet. Please pay by EFT by ' . $lapse . ' (reference '
            . sdPayReference('organization', $orgId, (string) $inv['invoice_number']) . ') to keep your plan — after that the business moves to Free.', sdAccountsReady());
        require_once __DIR__ . '/plan_grace.php';
        foreach (sdGraceSuperadminIds() as $sa) {
            sdGraceNotifyUser($sa, $inv['billed_to'] . ': invoice ' . $inv['invoice_number'] . ' overdue',
                'R' . number_format($inv['amount_cents'] / 100, 2, '.', ',') . ' was due ' . date('j M', strtotime((string) $inv['due_at']))
                . '. The plan lapses on ' . $lapse . ' unless it’s marked paid.',
                '/app/admin/plans#invoices');
        }
        $pdo->prepare("UPDATE business_invoices SET reminded_at = NOW() WHERE id = ?")->execute([(int) $inv['id']]);
        $notes[] = 'invoice ' . $inv['invoice_number'] . ' overdue — reminders sent';
    }
    return $notes ?: ['Invoices: nothing to do.'];
}


// ============================================================
// REPORTING (Admin → Plans)
// ============================================================

/** Invoiced MRR, open and overdue totals, and the open invoices list. */
function sdInvoiceSummary(): array
{
    $out = ['invoiced' => 0, 'mrr_cents' => 0, 'open' => 0, 'open_cents' => 0, 'overdue' => 0, 'paid_30d_cents' => 0, 'rows' => []];
    if (!sdInvoicingReady()) {
        return $out;
    }
    $pdo = Database::getInstance();
    foreach ($pdo->query("SELECT * FROM subscriptions WHERE provider = 'invoice'") as $s) {
        if (sdSubscriptionGrants($s)) {
            $out['invoiced']++;
            if (!(int) $s['cancel_at_period_end']) {
                $out['mrr_cents'] += (int) $s['amount_cents'];
            }
        }
    }
    $out['rows'] = $pdo->query("
        SELECT i.*, (SELECT MIN(d.id) FROM dealers d WHERE d.organization_id = i.organization_id) AS dealer_id
        FROM business_invoices i WHERE i.status = 'open' ORDER BY i.due_at ASC LIMIT 100
    ")->fetchAll();
    foreach ($out['rows'] as $r) {
        if (sdInvoiceIsOrder($r)) {
            continue;   // 0079: nothing is owed until they pay
        }
        $out['open']++;
        $out['open_cents'] += (int) $r['amount_cents'];
        if (sdInvoiceOverdue($r)) {
            $out['overdue']++;
        }
    }
    $out['paid_30d_cents'] = (int) $pdo->query("SELECT COALESCE(SUM(amount_cents), 0) FROM business_invoices WHERE status = 'paid' AND paid_at > NOW() - INTERVAL 30 DAY")->fetchColumn();
    return $out;
}

/**
 * May this signed-in user see this invoice? Superadmins, or the principal
 * / owner of a dealership in the invoiced business.
 */
function sdInvoiceViewable(array $inv, int $userId, string $role): bool
{
    require_once __DIR__ . '/superadmin.php';
    if ($role === 'admin') {
        return isSuperadmin($userId);
    }
    if ($role !== 'dealer' || !$inv['organization_id']) {
        return false;
    }
    $s = Database::getInstance()->prepare("
        SELECT 1 FROM organizations o
        WHERE o.id = ? AND (o.owner_user_id = ? OR EXISTS (SELECT 1 FROM dealers d WHERE d.organization_id = o.id AND d.user_id = ?))
    ");
    $s->execute([(int) $inv['organization_id'], $userId, $userId]);
    return (bool) $s->fetchColumn();
}
