<?php
/**
 * SalesDesk — Dealer portal: Your business plan  (hybrid business billing, 0026)
 * Route: /app/dealer/plan
 *
 * The business's plan, what it uses (dealerships, network brokers,
 * invitations, VIP perks) and the business plans side by side.
 *
 *   • Business Pro is paid online: "Upgrade to Pro" starts a PayFast
 *     monthly subscription (app/billing/pay.php); Cancel / Update card here.
 *   • Enterprise is invoiced by SalesDesk: "Talk to us about Enterprise"
 *     sends a request to the superadmins; invoices are listed here with a
 *     printable view (app/billing/invoice.php).
 *   • Without PayFast configured, Pro is requested the same way.
 *   • Since 0079 (docs/decisions/manual-payments.md) and while online payment is off, every paid plan is ordered here:
 *     an invoice paid by EFT with the business's account number; the plan starts the day the money arrives. The business
 *     can cancel an unpaid order, stop its plan and carry on with a stopped one.
 *
 * Everyone in the dealer workspace can see it; only the principal of a
 * single-dealership business or the business owner can pay, cancel or ask
 * (sdCanManageBilling).
 *
 * New pricing, phase 7: once "New pricing live" is on ($np) the page shows the business's sales exec seats and listing
 * credit, compares Free / Pro / Elite only (plans retired at go-live are left out unless it's still on one), and
 * describes each with the new pricing's wording (includes/pricing.php). Until then the page is exactly as before.
 *
 * Logic: includes/billing.php, includes/invoicing.php, includes/entitlements.php.
 * Styles: assets/css/plans.css. Scripts: admin.js (confirm), billing-return.js.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/org_membership.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/billing.php';
require_once '../../includes/invoicing.php';
require_once '../../includes/pricing.php';   // 0038: paid distribution plan lines
require_once '../../includes/pricing_model.php';   // phase 7: sdNewPricingLive()
require_once '../../includes/pricing_golive.php';  // phase 8: auto-debit for a plan that was invoiced

applyCachePolicy('auth');
$ws = requireDealerWorkspace();

$actorId  = (int) $_SESSION['user_id'];
$dealerId = (int) $ws['dealer_id'];
$self     = '/app/dealer/plan';
$orgId    = sdNetworksReady() ? (int) sdEnsureDealerOrganization($dealerId, $actorId) : 0;
$canBill  = $orgId && sdCanManageBilling($ws, $orgId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    if (!$canBill) {
        $_SESSION['flash_error'] = 'Only the business owner can change the plan. Nothing was changed.';
        redirect($self);
    }
    if ($action === 'checkout') {
        [$ok, $msg, $ref] = sdBillingStartCheckout('organization', $orgId, (string) ($_POST['plan_code'] ?? ''), $actorId);
        if ($ok) {
            redirect('/app/billing/pay?ref=' . $ref);
        }
        $_SESSION['flash_error'] = $msg;
    } elseif ($action === 'cancel_billing') {
        [$ok, $msg] = sdBillingCancel('organization', $orgId, $actorId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    } elseif ($action === 'order' && sdAccountsReady()) {   // 0079: paid by EFT, the plan starts when the money arrives
        [$ok, $msg, $newInv] = sdPlanOrder($orgId, (string) ($_POST['plan_code'] ?? ''), $actorId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        if ($ok && $newInv) {
            redirect($self . '#waiting');
        }
    } elseif ($action === 'cancel_order' && sdAccountsReady()) {
        [$ok, $msg] = sdPlanOrderCancel($orgId, (int) ($_POST['invoice_id'] ?? 0), $actorId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    } elseif ($action === 'stop_invoicing' && sdAccountsReady()) {
        [$ok, $msg] = sdStopInvoicing($orgId, $actorId, true);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    } elseif ($action === 'request_upgrade') {
        [$ok, $msg] = sdRequestBusinessUpgrade($orgId, (string) ($_POST['plan_code'] ?? ''), $actorId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    }
    redirect($self);
}

$ready   = sdPlansReady() && $orgId;
$plan    = $ready ? sdAccountPlan('organization', $orgId) : null;
$sub     = $plan['subscription'] ?? null;
$np      = $ready && sdNewPricingLive();   // phase 7
$plans   = $ready ? array_values(array_filter(sdPlans('organization'), static fn ($p) => ($p['is_active'] && !($np && sdNewPricingPlanRole((string) $p['code']) === 'retiring'))
                                                                          || ($plan && $p['id'] === $plan['id']))) : [];
if ($np) {   // phase 7: exec seats and listing credit
    require_once '../../includes/exec_seats.php';
    require_once '../../includes/credit.php';
    $seats     = sdExecSeatsSummary($dealerId);
    $credit    = sdCreditBalance(sdCreditReady() ? sdCreditAccount('organization', $orgId) : null);
    $included  = (int) entitlement('organization', $orgId, 'included_credits');
}
$netsOn  = !sdNetworksRetired();   // phase 6: network lines go once business networks are retired
$sum     = $orgId && $netsOn ? sdNetworkSummary($orgId) : null;
$dealers = $orgId ? sdOrgDealerCount($orgId) : 1;
$dLimit  = $orgId ? entitlement('organization', $orgId, 'max_dealerships') : 1;
$vip     = $orgId && canDo('organization', $orgId, 'vip_perks');
$orgName = $orgId ? (string) Database::getInstance()->query('SELECT name FROM organizations WHERE id = ' . $orgId)->fetchColumn() : $ws['company_name'];

$billingOn   = sdBillingAvailable();
$isOnline    = sdSubIsOnline($sub);   // 0043: PayFast or Stitch
$isInvoiced  = $sub && ($sub['provider'] ?? '') === 'invoice' && sdSubscriptionGrants($sub);
$cancelling  = $isOnline && (int) ($sub['cancel_at_period_end'] ?? 0);
$pastDue     = $sub && $sub['status'] === 'past_due' && ($isOnline || $isInvoiced);
$paidThrough = $isOnline ? date('j M Y', strtotime((string) $sub['current_period_end'] . ' -' . SD_BILLING_GRACE_DAYS . ' days')) : '';
$autoDebit   = $np ? sdGoLiveAutoDebit($sub) : null;   // phase 8: an invoiced plan that has stopped moves to auto-debit
$cardUrl     = $isOnline && !$cancelling && ($sub['provider'] ?? '') === 'payfast' ? sdPayfastUpdateCardUrl((string) $sub['provider_ref'], SITE_URL . $self) : null;
$invoices    = $orgId ? sdOrgInvoices($orgId) : [];
$openInv     = array_values(array_filter($invoices, static fn ($i) => $i['status'] === 'open' && !sdInvoiceIsOrder($i)));
// 0079: paid by EFT with the business's account number; a plan ordered here starts when it's paid.
$eft         = sdAccountsReady() && !$billingOn;
$orders      = array_values(array_filter($invoices, 'sdInvoiceIsOrder'));
$orderFor    = array_column($orders, null, 'plan_id');
$payRef      = $orgId ? sdPayReference('organization', $orgId) : '';
$stopped     = $isInvoiced && (int) $sub['cancel_at_period_end'];
$invEnds     = $isInvoiced ? date('j M Y', strtotime((string) $sub['current_period_end'])) : '';
$lastReq     = $orgId ? sdLastBusinessUpgradeRequest($orgId) : null;
$requested   = $lastReq && strtotime($lastReq) > strtotime('-7 days');
$checkoutQs  = is_string($_GET['checkout'] ?? null) ? $_GET['checkout'] : '';
$checkoutRef = is_string($_GET['ref'] ?? null) && preg_match('/^[0-9a-f\-]{36}$/', $_GET['ref']) ? $_GET['ref'] : '';
$money       = static fn (int $c): string => 'R ' . number_format($c / 100, 2, '.', ',');
$pct         = static fn (int $used, ?int $limit): int => $limit === null || $limit <= 0 ? 0 : (int) min(100, round($used / $limit * 100));

$pageTitle = 'Business plan';
ob_start();
?>
<?php require_once __DIR__ . '/../../includes/ui.php'; /* UX phase 2: shared page header */ ?>
<?= sdUiPageHeader('Your *plan*', $orgName . '’s SalesDesk business plan. Prices exclude VAT.') ?>

<?php if (!$ready): ?>
<div class="alert alert-warn"><span class="alert-icon">!</span><div>Business plans are being switched on. Everything works as usual in the meantime.</div></div>
<?php else: ?>

<?php if ($checkoutQs === 'return' && $isOnline): ?>
<div class="alert alert-success plan-billing-alert">
  <i class="fa-solid fa-circle-check alert-icon" aria-hidden="true"></i>
  <div><strong>You’re on <?= htmlspecialchars($plan['name']) ?>.</strong> Payment received — thank you. It renews monthly until you cancel.</div>
</div>
<?php elseif ($checkoutQs === 'return'): ?>
<div class="alert alert-info plan-billing-alert" data-billing-waiting="<?= htmlspecialchars($checkoutRef) ?>">
  <i class="fa-solid fa-hourglass-half alert-icon" aria-hidden="true"></i>
  <div><strong>Confirming your payment…</strong> This usually takes a few seconds.
    <span data-billing-slow hidden>It’s taking longer than usual. You’ll get a notification as soon as it’s confirmed. If you were charged and nothing changes within an hour, contact us.</span></div>
</div>
<?php elseif ($checkoutQs === 'cancelled'): ?>
<div class="alert alert-info plan-billing-alert">
  <i class="fa-solid fa-circle-info alert-icon" aria-hidden="true"></i><div>Payment cancelled. Nothing was charged.</div>
</div>
<?php endif; ?>

<?php if (!$canBill): ?>
<div class="alert alert-info plan-billing-alert">
  <i class="fa-solid fa-building alert-icon" aria-hidden="true"></i>
  <div>Only the business owner can change the plan or pay for it. You can see the plan and invoices here.</div>
</div>
<?php endif; ?>

<?php if ($openInv): $oi = $openInv[0]; $late = sdInvoiceOverdue($oi); ?>
<div class="alert <?= $late ? 'alert-error' : 'alert-warn' ?> plan-billing-alert">
  <i class="fa-solid fa-file-invoice alert-icon" aria-hidden="true"></i>
  <div><strong>Invoice <?= htmlspecialchars($oi['invoice_number']) ?> — <?= htmlspecialchars($money((int) $oi['amount_cents'])) ?></strong>
    <?= $late ? 'was due' : 'is due' ?> <?= htmlspecialchars(date('j M Y', strtotime((string) $oi['due_at']))) ?>.
    Pay by EFT with <?= $payRef !== '' ? '<strong>' . htmlspecialchars($payRef) . '</strong>' : 'the invoice number' ?> as the reference.
    <?php if ($late): ?>Your plan moves to Free on <?= htmlspecialchars(date('j M Y', strtotime($oi['due_at'] . ' +' . SD_INVOICE_GRACE_DAYS . ' days'))) ?> unless it’s paid.<?php endif; ?>
    <a href="/app/billing/invoice?id=<?= (int) $oi['id'] ?>">View invoice</a></div>
</div>
<?php endif; ?>

<?php foreach ($orders as $oi): $orderGot = sdItemReceived('invoice', (int) $oi['id']); ?>
<div class="alert alert-info plan-billing-alert" id="waiting">
  <i class="fa-solid fa-file-invoice alert-icon" aria-hidden="true"></i>
  <?php $orderWait = sdOrderWaitsUntil($oi); if ($orderGot >= (int) $oi['amount_cents']): ?>
  <div><strong><?= htmlspecialchars($oi['plan_name']) ?> is paid and starts on <?= date('j M Y', strtotime($orderWait ?? 'tomorrow')) ?></strong>, when <?= htmlspecialchars($plan['name']) ?> ends.</div>
</div>
  <?php continue; endif; ?>
  <div><strong><?= htmlspecialchars($oi['plan_name']) ?> starts when you’ve paid <?= htmlspecialchars(sdPayMoney((int) $oi['amount_cents'] - $orderGot)) ?></strong><?= $orderGot > 0 ? ' (we have ' . htmlspecialchars(sdPayMoney($orderGot)) . ' already)' : '' ?>.
    Pay by EFT with <strong><?= htmlspecialchars($payRef) ?></strong> as the reference. <?= $orderWait ? 'It starts on ' . date('j M Y', strtotime($orderWait)) . ', when ' . htmlspecialchars($plan['name']) . ' ends.' : 'Your month runs from the day the payment arrives.' ?>
    <span class="plan-order__links"><a href="/app/billing/invoice?id=<?= (int) $oi['id'] ?>">See the invoice and our banking details</a>
    <?php if ($canBill && $orderGot === 0): ?>
    <form method="POST" action="<?= $self ?>" class="plan-order__cancel" data-confirm="Cancel invoice <?= htmlspecialchars($oi['invoice_number'], ENT_QUOTES) ?>? Nothing is owed on it.">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="cancel_order"><input type="hidden" name="invoice_id" value="<?= (int) $oi['id'] ?>">
      <button class="plan-link" type="submit">Cancel it</button>
    </form>
    <?php endif; ?></span></div>
</div>
<?php endforeach; ?>

<div class="plan-usage card">
  <div class="card-body">
    <div class="plan-usage__head">
      <div>
        <div class="plan-usage__name"><?= htmlspecialchars($plan['name']) ?> plan</div>
        <div class="plan-usage__meta">
          <?php if ($plan['is_default']): ?>
          Free — no card needed.
          <?php elseif ($isOnline && $cancelling): ?>
          Cancelled · stays on until <?= htmlspecialchars($paidThrough) ?>, then back to Free.
          <?php elseif ($isOnline && $pastDue): ?>
          <span class="plan-billing-warn">This month’s payment didn’t go through.</span> Your plan stays on until <?= htmlspecialchars($paidThrough) ?>.
          <?php elseif ($isOnline): ?>
          Paid monthly <?= htmlspecialchars(sdBillingMethodLabel($sub)) ?> · next payment around <?= htmlspecialchars($paidThrough) ?>.
          <?php elseif ($autoDebit): ?>
          Paid until <?= date('j M Y', $autoDebit['until']) ?> · <?= htmlspecialchars($plan['name']) ?> is now paid by monthly auto-debit.
          <?= $autoDebit['open'] ? 'Set it up now so your plan carries on without a break.' : 'You can set it up from ' . date('j M Y', $autoDebit['from']) . ', so you don’t pay twice.' ?>
          <?php elseif ($isInvoiced && (int) $sub['cancel_at_period_end']): ?>
          Invoicing stopped · stays on until <?= date('j M Y', strtotime((string) $sub['current_period_end'])) ?>, then Free.
          <?php elseif ($isInvoiced): ?>
          Invoiced monthly by SalesDesk · pay by EFT.<?= $pastDue ? ' <span class="plan-billing-warn">An invoice is overdue.</span>' : '' ?>
          <?php else: ?>
          <?= htmlspecialchars(sdSubStatusLabel($sub)) ?> (arranged with SalesDesk)
          <?php if (!empty($sub['current_period_end'])): ?> · until <?= date('j M Y', strtotime((string) $sub['current_period_end'])) ?><?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="plan-usage__price"><?= htmlspecialchars(sdPlanPriceLabel($plan)) ?></div>
    </div>

    <?php if ($isOnline && !$cancelling && $canBill): ?>
    <div class="plan-billing-actions">
      <?php if ($cardUrl): ?>
      <a class="btn btn-ghost btn-sm" href="<?= htmlspecialchars($cardUrl) ?>"><i class="fa-solid fa-credit-card" aria-hidden="true"></i> Update card</a>
      <?php endif; ?>
      <form method="POST" action="<?= $self ?>"
            data-confirm="Cancel your <?= htmlspecialchars($plan['name'], ENT_QUOTES) ?> subscription? You won’t be charged again, and your plan stays on until <?= htmlspecialchars($paidThrough, ENT_QUOTES) ?>. We don’t refund the rest of the month.">
        <?= csrf_hidden_field() ?>
        <input type="hidden" name="action" value="cancel_billing">
        <button class="btn btn-ghost btn-sm" type="submit">Cancel subscription</button>
      </form>
    </div>
    <?php endif; ?>

    <?php if ($eft && $isInvoiced && $canBill && !isset($orderFor[$plan['id']])): /* 0079 */ ?>
    <div class="plan-billing-actions">
      <?php if (!$stopped): ?>
      <form method="POST" action="<?= $self ?>" data-confirm="Stop <?= htmlspecialchars($plan['name'], ENT_QUOTES) ?>? No more invoices are sent. Your plan stays on until the month you’ve paid for ends, then you’re on Free.">
        <?= csrf_hidden_field() ?>
        <input type="hidden" name="action" value="stop_invoicing">
        <button class="btn btn-ghost btn-sm" type="submit">Stop this plan</button>
      </form>
      <?php elseif (sdPlanCanOrder($plan)): ?>
      <form method="POST" action="<?= $self ?>">
        <?= csrf_hidden_field() ?>
        <input type="hidden" name="action" value="order">
        <input type="hidden" name="plan_code" value="<?= htmlspecialchars($plan['code']) ?>">
        <button class="btn btn-primary btn-sm" type="submit"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Carry on with <?= htmlspecialchars($plan['name']) ?></button>
      </form>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($autoDebit && $autoDebit['open'] && $canBill && $billingOn): /* phase 8 */ ?>
    <div class="plan-billing-actions">
      <form method="POST" action="<?= $self ?>">
        <?= csrf_hidden_field() ?>
        <input type="hidden" name="action" value="checkout">
        <input type="hidden" name="plan_code" value="<?= htmlspecialchars($plan['code']) ?>">
        <button class="btn btn-primary btn-sm" type="submit"><i class="fa-solid fa-credit-card" aria-hidden="true"></i> Set up monthly auto-debit</button>
      </form>
    </div>
    <?php elseif ($autoDebit && $autoDebit['open'] && $canBill): ?>
    <p class="plan-option__fine">Online payment isn’t switched on yet. We’ll contact you to set up the auto-debit.</p>
    <?php endif; ?>

    <div class="plan-meters">
      <?php if ($np): /* phase 7 */ ?>
      <div class="plan-meter">
        <div class="plan-meter__label"><span>Sales execs</span><strong><?= (int) $seats['used'] ?> / <?= sdLimitText($seats['seats'], 'max_execs') ?></strong></div>
        <progress class="plan-meter__bar<?= $seats['seats'] === null ? ' is-unlimited' : ((int) $seats['used'] >= $seats['seats'] ? ' is-full' : '') ?>" max="100"
                  value="<?= $seats['seats'] === null ? 100 : $pct((int) $seats['used'], $seats['seats']) ?>" aria-label="Sales execs: <?= (int) $seats['used'] ?> of <?= sdLimitText($seats['seats'], 'max_execs') ?>"></progress>
        <p class="plan-meter__note"><a href="/app/dealer/team">Your team</a></p>
      </div>
      <div class="plan-meter">
        <div class="plan-meter__label"><span>Listing credit</span><strong><?= htmlspecialchars(sdCreditsText($credit['available'])) ?></strong></div>
        <p class="plan-meter__note"><?= $included > 0 ? htmlspecialchars(sdCreditsText($included * SD_CREDIT_UNIT_CENTS)) . ' land each month your plan renews. ' : 'Pro and Elite include listing credit every month. ' ?><a href="/app/dealer/credit">Listing credit</a></p>
      </div>
      <?php else: ?>
      <div class="plan-meter">
        <div class="plan-meter__label"><span>Dealerships</span><strong><?= $dealers ?> / <?= sdLimitText($dLimit, 'max_dealerships') ?></strong></div>
        <progress class="plan-meter__bar<?= $dLimit === null ? ' is-unlimited' : ($dealers >= $dLimit ? ' is-full' : '') ?>" max="100"
                  value="<?= $dLimit === null ? 100 : $pct($dealers, $dLimit) ?>" aria-label="Dealerships: <?= $dealers ?> of <?= sdLimitText($dLimit, 'max_dealerships') ?>"></progress>
      </div>
      <?php endif; ?>
      <?php if ($sum): ?>
      <div class="plan-meter">
        <div class="plan-meter__label"><span>Brokers in your network</span><strong><?= (int) $sum['verified'] ?> / <?= sdLimitText($sum['limit'], 'max_network_brokers') ?></strong></div>
        <progress class="plan-meter__bar<?= $sum['limit'] === null ? ' is-unlimited' : '' ?>" max="100"
                  value="<?= $sum['limit'] === null ? 100 : $pct((int) $sum['verified'], $sum['limit']) ?>" aria-label="Brokers in your network"></progress>
        <p class="plan-meter__note"><a href="/app/dealer/network">Your network</a></p>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($netsOn): ?>
    <ul class="plan-flags">
      <li class="<?= ($sum['can_invite'] ?? false) ? 'is-on' : '' ?>"><i class="fa-solid <?= ($sum['can_invite'] ?? false) ? 'fa-check' : 'fa-xmark' ?>" aria-hidden="true"></i> Invite brokers</li>
      <li class="<?= $vip ? 'is-on' : '' ?>"><i class="fa-solid <?= $vip ? 'fa-check' : 'fa-xmark' ?>" aria-hidden="true"></i> VIP perks — network bonus, network-only stock, dashboard, announcements, badge</li>
    </ul>
    <?php endif; ?>
  </div>
</div>

<?php if ($invoices): ?>
<h2 class="plan-compare__title" id="invoices">Invoices</h2>
<div class="plan-invoices card">
  <table class="plan-inv-table">
    <thead><tr><th scope="col">Invoice</th><th scope="col">Period</th><th scope="col" class="num">Amount</th><th scope="col">Due</th><th scope="col">Status</th><th scope="col"></th></tr></thead>
    <tbody>
    <?php foreach ($invoices as $iv): $st = sdInvoiceStatusLabel($iv); ?>
      <tr>
        <td class="mono"><?= htmlspecialchars($iv['invoice_number']) ?></td>
        <td><?php if (sdInvoiceIsOrder($iv)): ?>Starts when paid<?php else: ?><?= htmlspecialchars(date('j M', strtotime((string) $iv['period_start']))) ?> – <?= htmlspecialchars(date('j M Y', strtotime($iv['period_end'] . ' -1 day'))) ?><?php endif; ?></td>
        <td class="num"><?= htmlspecialchars($money((int) $iv['amount_cents'])) ?></td>
        <td><?= htmlspecialchars(date('j M Y', strtotime((string) $iv['due_at']))) ?></td>
        <td><span class="inv-pill inv-pill--<?= strtolower($st) ?>"><?= htmlspecialchars($st) ?></span></td>
        <td><a href="/app/billing/invoice?id=<?= (int) $iv['id'] ?>">View</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h2 class="plan-compare__title">Compare plans</h2>
<div class="plan-compare">
  <?php foreach ($plans as $p):
    $isCurrent = $plan && $p['id'] === $plan['id'];
    $isUp      = !$p['is_default'] && (int) $p['price_cents'] > (int) $plan['price_cents'];
    $invoiced  = sdPlanIsInvoiced($p);
    $pd = sdPlanLimit($p, 'max_dealerships'); $pb = sdPlanLimit($p, 'max_network_brokers');
    $pi = sdPlanLimit($p, 'can_invite_brokers'); $pv = sdPlanLimit($p, 'vip_perks'); ?>
  <div class="plan-option<?= $isCurrent ? ' is-current' : '' ?><?= !$p['is_default'] ? ' is-paid' : '' ?>">
    <div class="plan-option__head">
      <span class="plan-option__name"><?= htmlspecialchars($p['name']) ?></span>
      <?php if ($isCurrent): ?><span class="plan-option__tag">Your plan</span><?php endif; ?>
    </div>
    <div class="plan-option__price">
      <strong><?= htmlspecialchars((int) $p['price_cents'] > 0 ? sdPriceText((int) $p['price_cents']) : 'R0') ?></strong><span>/month</span>
    </div>
    <?php $tagline = sdNewPricingTagline($p); if ($tagline !== ''): ?><p class="plan-option__tagline"><?= htmlspecialchars($tagline) ?></p><?php endif; ?>
    <ul class="plan-option__list">
      <?php if ($np): /* phase 7: the new pricing's wording, the same as /pricing */ ?>
      <li><i class="fa-solid fa-store" aria-hidden="true"></i> 1 dealership, unlimited cars on commission</li>
      <?php foreach (sdPricingDecorate($p, false)['features'] as $f): if (in_array($f['key'], ['max_dealerships'], true)) continue; ?>
      <li><i class="fa-solid <?= htmlspecialchars($f['on'] ? $f['icon'] : 'fa-xmark') ?>" aria-hidden="true"></i> <?= htmlspecialchars($f['text']) ?></li>
      <?php endforeach; ?>
      <li><i class="fa-solid fa-file-invoice-dollar" aria-hidden="true"></i> <?= $p['is_default'] ? 'No monthly fee' : ($invoiced || $eft ? 'Invoiced monthly, pay by EFT · stop any time' : 'Monthly auto-debit · cancel any time') ?></li>
      <?php else: ?>
      <li><i class="fa-solid fa-store" aria-hidden="true"></i> <?= $pd === null ? 'Several dealerships' : ($pd === 1 ? '1 dealership' : $pd . ' dealerships') ?></li>
      <?php if ($netsOn): ?>
      <li><i class="fa-solid fa-people-group" aria-hidden="true"></i> <?= $pb === null ? 'Unlimited network brokers' : 'Up to ' . $pb . ' network brokers' ?></li>
      <li><i class="fa-solid <?= ($pi === null || $pi > 0) ? 'fa-envelope-open-text' : 'fa-xmark' ?>" aria-hidden="true"></i> <?= ($pi === null || $pi > 0) ? 'Invite brokers' : 'Brokers apply to join' ?></li>
      <li><i class="fa-solid <?= ($pv === null || $pv > 0) ? 'fa-crown' : 'fa-xmark' ?>" aria-hidden="true"></i> <?= ($pv === null || $pv > 0) ? 'VIP perks' : 'No VIP perks' ?></li>
      <?php endif; ?>
      <?php $pdm = sdPlanLimit($p, 'biz_demand_detail'); ?>
      <li><i class="fa-solid fa-chart-line" aria-hidden="true"></i> <?= ($pdm === null || $pdm > 0) ? 'Full buyer demand: by province, make and budget' : 'Buyer demand: the top 3 searches' ?></li>
      <?php foreach (sdPlanPushFeatures($p) as $pf): /* 0038: paid distribution, once launched */ ?>
      <li><i class="fa-solid <?= htmlspecialchars($pf['on'] ? $pf['icon'] : 'fa-xmark') ?>" aria-hidden="true"></i> <?= htmlspecialchars($pf['text']) ?></li>
      <?php endforeach; ?>
      <li><i class="fa-solid fa-file-invoice-dollar" aria-hidden="true"></i> <?= $p['is_default'] ? 'No monthly fee' : ($invoiced || $eft ? 'Invoiced monthly · EFT' : 'Pay monthly by card · cancel any time') ?></li>
      <?php endif; ?>
    </ul>

    <?php if ($isCurrent): ?>
    <button class="btn btn-ghost btn-sm plan-option__cta" type="button" disabled>Current plan</button>
    <?php elseif ($eft && $canBill && isset($orderFor[$p['id']])): /* 0079 */ ?>
    <a class="btn btn-ghost btn-sm plan-option__cta" href="/app/billing/invoice?id=<?= (int) $orderFor[$p['id']]['id'] ?>">See the invoice</a>
    <p class="plan-option__fine">Starts when it’s paid.</p>
    <?php elseif ($eft && $canBill && !$isOnline && sdPlanCanOrder($p) && ($isUp || ($stopped && !$isCur))): ?>
    <form method="POST" action="<?= $self ?>" data-confirm="Order <?= htmlspecialchars($p['name'], ENT_QUOTES) ?> for <?= htmlspecialchars(sdPriceText((int) $p['price_cents']), ENT_QUOTES) ?> a month? You get an invoice to pay by EFT, and the plan starts <?= $isUp ? 'the day your payment arrives' : 'when ' . htmlspecialchars($plan['name'], ENT_QUOTES) . ' ends' ?>.<?= $isInvoiced && $isUp ? ' Your ' . htmlspecialchars($plan['name'], ENT_QUOTES) . ' month ends that day; the rest of it isn’t refunded.' : '' ?>">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="order">
      <input type="hidden" name="plan_code" value="<?= htmlspecialchars($p['code']) ?>">
      <button class="btn btn-primary btn-sm plan-option__cta" type="submit"><?= $isUp ? 'Upgrade to ' : 'Order ' ?><?= htmlspecialchars($p['name']) ?></button>
    </form>
    <p class="plan-option__fine">You get an invoice to pay by EFT. The plan starts <?= $isUp ? 'the day your payment arrives' : 'when ' . htmlspecialchars($plan['name']) . ' ends' ?>.</p>
    <?php elseif ($eft && $canBill && $isInvoiced && !$isUp && !$p['is_default']): ?>
    <p class="plan-option__fine">To move down, stop <?= htmlspecialchars($plan['name']) ?> first. You can then order <?= htmlspecialchars($p['name']) ?> to start when it ends.</p>
    <?php elseif (!$canBill || !$isUp): ?>
    <?php if ($isUp || !$p['is_default']): ?><p class="plan-option__fine"><?= $canBill ? 'Contact SalesDesk to change plans.' : 'The business owner can change plans.' ?></p><?php endif; ?>
    <?php elseif (($isInvoiced || ($sub && !$isOnline && !$plan['is_default'])) && !$invoiced): ?>
    <p class="plan-option__fine">Your plan is arranged with SalesDesk — contact us to change it.</p>
    <?php elseif (!$invoiced && $billingOn && !$isOnline): /* Business Pro: pay online */ ?>
    <form method="POST" action="<?= $self ?>">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="checkout">
      <input type="hidden" name="plan_code" value="<?= htmlspecialchars($p['code']) ?>">
      <button class="btn btn-primary btn-sm plan-option__cta" type="submit">Upgrade to <?= htmlspecialchars($p['name']) ?></button>
    </form>
    <p class="plan-option__fine"><?= sdBillingProvider() === 'stitch' ? 'Pay monthly by card through Stitch. Cancel any time; we don’t refund the rest of a month.' : 'Pay monthly by card through PayFast. Cancel any time; we don’t refund the rest of a month.' ?></p>
    <?php elseif (!$invoiced && $isOnline && $cancelling): ?>
    <button class="btn btn-ghost btn-sm plan-option__cta" type="button" disabled>Available after <?= htmlspecialchars($paidThrough) ?></button>
    <?php elseif ($requested): ?>
    <button class="btn btn-ghost btn-sm plan-option__cta" type="button" disabled><i class="fa-solid fa-check" aria-hidden="true"></i> Requested <?= date('j M', strtotime($lastReq)) ?></button>
    <p class="plan-option__fine">We’ll contact you to set it up.</p>
    <?php else: /* Enterprise (invoiced), or Pro while online payment is off */ ?>
    <form method="POST" action="<?= $self ?>">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="request_upgrade">
      <input type="hidden" name="plan_code" value="<?= htmlspecialchars($p['code']) ?>">
      <button class="btn btn-primary btn-sm plan-option__cta" type="submit"><?= $invoiced ? 'Talk to us about ' . htmlspecialchars($p['name']) : 'Request ' . htmlspecialchars($p['name']) ?></button>
    </form>
    <p class="plan-option__fine"><?= $invoiced ? 'Set up with SalesDesk and invoiced monthly — pay by EFT.' : 'Online payment is coming soon — we’ll contact you to set it up.' ?></p>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
</div>
<p class="plan-compare__fine">Prices exclude VAT. <?= $np ? 'Commission works the same on every plan: you pay it only when a car sells.' : 'Broker commission and the SalesDesk fee work the same on every plan.' ?></p>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageStyles  = ['/assets/css/plans.css'];
$pageScripts = ['/assets/js/admin.js', '/assets/js/billing-return.js'];   // data-confirm + waiting-for-PayFast refresh
require_once '../../views/layout-app.php';
