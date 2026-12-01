<?php
/**
 * SalesDesk — Admin: Plans  (PLANS-1, 0019)
 * Route: /app/admin/plans   — superadmin only
 *
 *   • Monthly recurring revenue and accounts per plan
 *   • The plan catalogue (broker + business): edit name, tagline, price
 *     and limits. Limits change here without a code deploy.
 *   • Recent plan changes (audit_logs plan.*)
 *   • Billing (Phase 3): PayFast set-up status, online MRR, every PayFast
 *     notification (billing_events) with its checks and outcome
 *   • Business invoices (0026): invoiced MRR, open / overdue invoices across
 *     every business (managed on each business's Business tab)
 *
 * Assigning a plan to one account: Users → broker → Edit → Plan & limits.
 * Business plans are assigned from plans Phase 2 (every dealership gets
 * its organisation = business account); prices and limits can be set now.
 *
 * Logic: includes/entitlements.php. Spec: project doc claude/plans-and-billing.md.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once __DIR__ . '/../../includes/ui.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/billing.php';   // Phase 3
require_once '../../includes/invoicing.php';  // 0026: business invoices

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/plans';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    if (($_POST['action'] ?? '') === 'update_plan') {
        $planId = (int) ($_POST['plan_id'] ?? 0);
        [$ok, $msg] = sdUpdatePlan($planId, $_POST, $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '#plan-' . $planId);
    }
    redirect($self);
}

$ready   = sdPlansReady();
$billReady = sdBillingReady();
$billOn    = sdBillingAvailable();
$billSum   = $billReady ? sdBillingSummary() : null;
$billEvts  = $billReady ? sdBillingRecentEvents(25) : [];
$billUrls  = sdBillingUrls();
$invSum    = sdInvoicingReady() ? sdInvoiceSummary() : null;   // 0026
$stats   = $ready ? sdPlanStats() : ['plans' => [], 'mrr_cents' => 0, 'brokers_total' => 0, 'businesses_total' => null];
$bizOn   = $stats['businesses_total'] !== null;   // 0020: every dealership has its business account
$groups  = [
    'broker'       => ['Broker plans',   'For individual brokers. Every broker without a plan is on Free.'],
    'organization' => ['Business plans', $bizOn
        ? 'For dealerships and brands. Every dealership is a business account on Free until you move it.'
        : 'For dealerships and brands. Assignable once 0020 Business orgs has run in Admin → Migrations.'],
];
$changes = $ready ? sdRecentPlanChanges(15) : [];
$paying  = array_sum(array_column($stats['plans'], 'paid'));
$comped  = array_sum(array_column($stats['plans'], 'comped'));

$planNames  = [];
foreach (sdPlans() as $pl) {
    $planNames[$pl['code']] = ($pl['audience'] === 'broker' ? 'Broker ' : 'Business ') . $pl['name'];
}
$pName      = static fn (?string $code): string => $code === null ? '—' : ($planNames[$code] ?? $code);
$kName      = static fn (?string $key): string => SD_LIMIT_KEYS[$key]['label'] ?? (string) $key;
$changeText = static function (array $c) use ($pName, $kName): string {
    $before = json_decode((string) $c['before_data'], true) ?: [];
    $after  = json_decode((string) $c['after_data'], true) ?: [];
    $who    = $c['entity_type'] === 'user'
        ? ($c['target_email'] ?: 'user #' . $c['entity_id'])
        : (($c['target_org'] ?? '') ?: 'business #' . $c['entity_id']);
    $val    = static fn (array $d): string => (SD_LIMIT_KEYS[$d['key'] ?? '']['type'] ?? 'count') === 'bool'
        ? strtolower(sdLimitText(isset($d['value']) ? (int) $d['value'] : null, (string) $d['key']))   // 0020: yes / no
        : (array_key_exists('value', $d) && $d['value'] === null ? 'unlimited' : (string) ($d['value'] ?? ''));
    return match ($c['action']) {
        'plan.changed'                => $who . ': ' . $pName($before['plan'] ?? null) . ' → ' . $pName($after['plan'] ?? null)
                                         . (!empty($after['status']) ? ($after['status'] === 'comped' ? ' (comped)' : ' (paid)') : '')
                                         . (!empty($after['until']) ? ' until ' . date('j M Y', strtotime($after['until'])) : ''),
        'plan.limit_override_set'     => $who . ': custom ' . strtolower($kName($after['key'] ?? null)) . ' limit = ' . $val($after),
        'plan.limit_override_cleared' => $who . ': custom ' . strtolower($kName($before['key'] ?? null)) . ' limit removed',
        'plan.catalogue_updated'      => 'Plan “' . ($after['name'] ?? '') . '” edited',
        'plan.upgrade_requested'      => $who . ' asked for ' . $pName($after['plan'] ?? null),
        'plan.cancelled'              => $who . ': online subscription cancelled'
                                         . (!empty($after['until']) ? ', ends ' . date('j M Y', strtotime($after['until'])) : ''),
        default                       => $c['action'],
    };
};

ob_start();
?>
<div class="adm-detail-head">
  <h1 class="ui-title">Plans</h1>
  <span class="adm-detail-sub">Prices exclude VAT</span>
</div>

<?php if (!$ready): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Run <strong>0019 Plans</strong> in <a href="/app/admin/migrations">Migrations</a> to turn plans on.
    Until then brokers keep their old car limits.</div></div>
<?php else: ?>

<div class="adm-stats plans-mrr">
  <div class="ui-stat"><span class="ui-stat__value"><?= htmlspecialchars(sdPriceText($stats['mrr_cents']) === 'Free' ? 'R0' : sdPriceText($stats['mrr_cents'])) ?></span><span class="ui-stat__label">Monthly recurring revenue</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $paying ?></span><span class="ui-stat__label">Paying accounts</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $comped ?></span><span class="ui-stat__label">Comped accounts</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $stats['brokers_total'] ?></span><span class="ui-stat__label">Brokers</span></div>
  <?php if ($bizOn): ?>
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $stats['businesses_total'] ?></span><span class="ui-stat__label">Business accounts</span></div>
  <?php endif; ?>
</div>

<p class="adm-muted adm-gap">
  “Paying” counts accounts that pay online (Stitch or PayFast) and accounts a superadmin marked <em>Paid</em>.
  To move one broker: <a href="/app/admin/users?role=broker">Users</a> → the broker → <strong>Edit</strong> → <strong>Plan &amp; limits</strong>.
  <?php if ($bizOn): ?>To move a business: <a href="/app/admin/dealerships">Dealerships</a> → the dealership → <strong>Business plan</strong>.<?php endif; ?>
</p>

<?php foreach ($groups as $audience => [$title, $blurb]): ?>
<h2 class="ui-section-title"><?= htmlspecialchars($title) ?></h2>
<p class="plan-phase-note"><?= htmlspecialchars($blurb) ?></p>
<div class="plans-grid">
  <?php foreach (sdPlans($audience) as $p):
    $st   = $stats['plans'][$p['id']] ?? ['accounts' => 0, 'paid' => 0, 'comped' => 0, 'mrr_cents' => 0];
    $keys = array_filter(SD_LIMIT_KEYS, static fn ($d) => $d['audience'] === $audience); ?>
  <div class="ui-card adm-card" id="plan-<?= $p['id'] ?>">
    <div class="card-body">
      <div class="plan-card-head">
        <span class="plan-card-name"><?= htmlspecialchars($p['name']) ?>
          <?php if ($p['is_default']): ?><span class="ui-pill ui-pill--green">Default</span><?php endif; ?>
          <?php if (!$p['is_active']): ?><span class="ui-pill ui-pill--red">Hidden</span><?php endif; ?>
        </span>
        <span class="plan-card-price"><?= htmlspecialchars(sdPlanPriceLabel($p)) ?></span>
      </div>
      <?php if ($p['tagline']): ?><p class="adm-sub"><?= htmlspecialchars($p['tagline']) ?></p><?php endif; ?>
      <?php if ($p['code'] === SD_ELITE_PLAN_CODE): /* 0038 */ ?>
      <p class="plan-phase-note"><?= $p['is_active']
          ? 'Offered: paid distribution is launched, so Elite and the push settings show on /pricing and the Plan pages.'
          : 'Not offered yet. Ticking “Offered” launches paid distribution: Elite and the push settings appear on /pricing and the Plan pages. Do it once pushing is built.' ?></p>
      <?php endif; ?>

      <div class="plan-card-stats">
        <span><strong><?= $audience === 'organization' && !$bizOn ? '—' : (int) $st['accounts'] ?></strong> accounts</span>
        <?php if (!$p['is_default']): ?>
        <span><strong><?= (int) $st['paid'] ?></strong> paid</span>
        <span><strong><?= (int) $st['comped'] ?></strong> comped</span>
        <span><strong><?= htmlspecialchars($st['mrr_cents'] > 0 ? sdPriceText($st['mrr_cents']) : 'R0') ?></strong>/mo</span>
        <?php endif; ?>
      </div>

      <ul class="plan-card-limits">
        <?php foreach ($keys as $key => $def): ?>
        <li><span><?= htmlspecialchars($def['label']) ?></span>
            <span><?= sdLimitText(sdPlanLimit($p, $key), $key) ?></span></li>
        <?php endforeach; ?>
      </ul>

      <details class="plan-edit">
        <summary>Edit plan</summary>
        <form method="POST" action="<?= $self ?>"
              data-ui-confirm="Save changes to the <?= htmlspecialchars($p['name'], ENT_QUOTES) ?> plan? Limits apply to every account on it straight away.">
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="update_plan">
          <input type="hidden" name="plan_id" value="<?= $p['id'] ?>">
          <div class="ui-field">
            <label class="ui-field__label" for="pn-<?= $p['id'] ?>">Name</label>
            <input class="ui-input" id="pn-<?= $p['id'] ?>" name="name" maxlength="60" required value="<?= htmlspecialchars($p['name']) ?>">
          </div>
          <div class="ui-field">
            <label class="ui-field__label" for="pt-<?= $p['id'] ?>">Tagline <span class="ui-reason__opt">optional</span></label>
            <input class="ui-input" id="pt-<?= $p['id'] ?>" name="tagline" maxlength="160" value="<?= htmlspecialchars((string) $p['tagline']) ?>">
          </div>
          <div class="ui-field">
            <label class="ui-field__label" for="pp-<?= $p['id'] ?>">Price per month (R, excl. VAT)</label>
            <input class="ui-input" id="pp-<?= $p['id'] ?>" name="price" inputmode="decimal" required
                   value="<?= htmlspecialchars(rtrim(rtrim(number_format($p['price_cents'] / 100, 2, '.', ''), '0'), '.')) ?>"
                   <?= $p['is_default'] ? 'readonly' : '' ?>>
          </div>
          <?php foreach ($keys as $key => $def):
            $val = sdPlanLimit($p, $key); ?>
          <div class="ui-field">
            <?php if ($def['type'] === 'bool'): ?>
            <label class="plan-unl"><input type="checkbox" name="limit[<?= $key ?>]" value="1" <?= ($val === null || $val > 0) ? 'checked' : '' ?>>
              <?= htmlspecialchars($def['label']) ?></label>
            <?php else: ?>
            <label class="ui-field__label" for="pl-<?= $p['id'] ?>-<?= $key ?>"><?= htmlspecialchars($def['label']) ?></label>
            <div class="plan-edit-limit">
              <input class="ui-input" id="pl-<?= $p['id'] ?>-<?= $key ?>" type="number" min="0" max="999999"
                     name="limit[<?= $key ?>]" value="<?= $val === null ? '' : (int) $val ?>">
              <label class="plan-unl"><input type="checkbox" name="unlimited[<?= $key ?>]" value="1" <?= $val === null ? 'checked' : '' ?>> Unlimited</label>
            </div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
          <?php if (!$p['is_default']): ?>
          <div class="ui-field">
            <label class="plan-unl"><input type="checkbox" name="is_active" value="1" <?= $p['is_active'] ? 'checked' : '' ?>> Offered (untick to hide it from new sign-ups)</label>
          </div>
          <?php else: ?>
          <input type="hidden" name="is_active" value="1">
          <?php endif; ?>
          <button class="ui-btn ui-btn--primary" type="submit">Save plan</button>
        </form>
      </details>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php endforeach; ?>

<!-- Phase 3: online billing -->
<h2 class="ui-section-title" id="billing">Billing</h2>
<?php if (!$billReady): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Run <strong>0022 Billing</strong> in <a href="/app/admin/migrations">Migrations</a> to switch on online payments.</div></div>
<?php else: $billProv = sdBillingProvider(); /* 0043 */ ?>
<div class="ui-card adm-card adm-card-wide adm-gap">
  <div class="card-body">
    <div class="bill-status">
      <span class="ui-pill <?= $billOn ? 'ui-pill--green' : 'ui-pill--amber' ?>"><?= $billOn ? 'New sign-ups: ' . ($billProv === 'stitch' ? 'Stitch' : 'PayFast') : 'Not set up' ?></span>
      <?php if ($billProv === 'stitch'): ?><span class="ui-pill <?= sdStitchTestMode() ? 'ui-pill--amber' : 'ui-pill--green' ?>"><?= sdStitchTestMode() ? 'Stitch test mode' : 'Stitch live' ?></span>
      <?php elseif ($billOn): ?><span class="ui-pill <?= sdPayfastSandbox() ? 'ui-pill--amber' : 'ui-pill--green' ?>"><?= sdPayfastSandbox() ? 'PayFast sandbox' : 'PayFast live' ?></span><?php endif; ?>
    </div>
    <?php if ($billProv === 'stitch'): ?>
    <p class="adm-muted">Brokers (Pro, Elite) and businesses (Business Pro) subscribe by debit order or card through Stitch, collected monthly.
      Anyone who subscribed through PayFast before stays on PayFast until their subscription ends. Enterprise is invoiced (payable online too) — see Business invoices below.
      Set-up, the connection check and every Stitch payment: <a href="/app/admin/stitch">Admin → Stitch</a>.</p>
    <?php elseif ($billOn): ?>
    <p class="adm-muted">New sign-ups still go to PayFast because Stitch isn’t set up yet. Set it up in <a href="/app/admin/stitch">Admin → Stitch</a>: from then on new subscribers use Stitch and PayFast only serves those already on it.
      <?= sdPayfastSandbox() ? 'PayFast sandbox: no real money moves.' : '' ?></p>
    <?php else: ?>
    <p class="adm-muted">Brokers see “Request Pro” until online payments are set up. Set up Stitch in <a href="/app/admin/stitch">Admin → Stitch</a>.</p>
    <?php endif; ?>
    <?php if (sdPayfastConfigured()): ?>
    <dl class="biz-facts bill-urls">
      <div><dt>PayFast notify URL (existing subscribers)</dt><dd class="adm-mono"><?= htmlspecialchars($billUrls['notify']) ?></dd></div>
    </dl>
    <p class="adm-sub">Keep includes/payfast.config.php on the server until the last PayFast subscription has ended, so their renewals and cancellations are still recorded.</p>
    <?php endif; ?>
  </div>
</div>

<div class="adm-stats plans-mrr">
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $billSum['online'] ?></span><span class="ui-stat__label">Paying online</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= htmlspecialchars($billSum['mrr_cents'] > 0 ? sdPriceText($billSum['mrr_cents']) : 'R0') ?></span><span class="ui-stat__label">Online MRR</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= htmlspecialchars($billSum['received_30d_cents'] > 0 ? sdPriceText($billSum['received_30d_cents']) : 'R0') ?></span><span class="ui-stat__label">Received, last 30 days</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $billSum['cancelling'] ?></span><span class="ui-stat__label">Cancelled, still active</span></div>
  <div class="ui-stat"><span class="adm-stat-n<?= $billSum['past_due'] ? ' adm-text-red' : '' ?>"><?= (int) $billSum['past_due'] ?></span><span class="ui-stat__label">Payment failed</span></div>
</div>

<h3 class="ui-section-title">Subscription payments (Stitch and PayFast)</h3>
<?php if (!$billEvts): ?>
<?= sdUiEmpty('None yet. Each payment, renewal, failure and cancellation Stitch or PayFast reports appears here.', '', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap adm-card-wide">
  <table class="ui-table bill-events">
    <thead><tr><th>When</th><th>Account</th><th>Status</th><th>Amount</th><th>Checks</th><th>Outcome</th></tr></thead>
    <tbody>
    <?php foreach ($billEvts as $e):
      $okAll = $e['signature_ok'] && $e['source_ok'] && $e['amount_ok'] && $e['server_ok'];
      $bad   = str_starts_with((string) $e['outcome'], 'rejected') || str_starts_with((string) $e['outcome'], 'error'); ?>
      <tr>
        <td class="adm-muted"><?= date('j M, H:i', strtotime($e['created_at'])) ?></td>
        <td><?php if ($e['account_type'] === 'broker' && $e['account_id']): ?>
              <a href="/app/admin/users-view?id=<?= (int) $e['account_id'] ?>&amp;tab=edit#plan"><?= htmlspecialchars((string) ($e['email'] ?: 'broker #' . $e['account_id'])) ?></a>
            <?php elseif ($e['account_type'] === 'organization' && $e['account_id']): /* 0026 */ ?>
              <a href="/app/admin/dealerships-view?id=<?= (int) $e['org_dealer_id'] ?>&amp;tab=business#billing"><?= htmlspecialchars((string) ($e['org_name'] ?: 'business #' . $e['account_id'])) ?></a>
            <?php else: ?><span class="adm-sub">—</span><?php endif; ?></td>
        <td class="adm-mono"><?= htmlspecialchars((string) ($e['payment_status'] ?? '—')) ?></td>
        <td class="adm-mono"><?= $e['amount_gross_cents'] !== null ? htmlspecialchars(sdPayfastAmount((int) $e['amount_gross_cents'])) : '—' ?></td>
        <td class="adm-mono bill-checks" title="signature · source · amount · server confirmation">
          <?= $e['signature_ok'] ? '✓' : '✗' ?> <?= $e['source_ok'] ? '✓' : '✗' ?> <?= $e['amount_ok'] ? '✓' : '✗' ?> <?= $e['server_ok'] ? '✓' : '✗' ?>
        </td>
        <td><span class="ui-pill <?= $bad ? 'ui-pill--red' : ($okAll ? 'ui-pill--green' : 'ui-pill--blue') ?>"><?= htmlspecialchars((string) $e['outcome']) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<p class="adm-sub">PayFast checks: signature (with your passphrase) · came from PayFast · amount matches · PayFast confirmed it. Stitch notifications are signed and checked before they arrive here. Anything “rejected” changed nothing.</p>
<?php endif; ?>
<?php endif; ?>

<!-- 0026: business invoices (Enterprise, EFT) -->
<h2 class="ui-section-title" id="invoices">Business invoices</h2>
<?php if (!$invSum): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>Run <strong>0026 Business billing</strong> in <a href="/app/admin/migrations">Migrations</a> to invoice businesses.</div></div>
<?php else: ?>
<p class="adm-muted adm-gap">Enterprise (and any business you agree to invoice) is billed monthly by EFT. Start invoicing, mark payments and void
  invoices on each business’s <strong>Business</strong> tab. Invoices go out <?= SD_INVOICE_LEAD_DAYS ?> days before each month starts;
  a plan lapses <?= SD_INVOICE_GRACE_DAYS ?> days after an unpaid due date.</p>
<div class="adm-stats plans-mrr">
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $invSum['invoiced'] ?></span><span class="ui-stat__label">Invoiced businesses</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= htmlspecialchars($invSum['mrr_cents'] > 0 ? sdPriceText($invSum['mrr_cents']) : 'R0') ?></span><span class="ui-stat__label">Invoiced MRR</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $invSum['open'] ?> · <?= htmlspecialchars($invSum['open_cents'] > 0 ? sdPriceText($invSum['open_cents']) : 'R0') ?></span><span class="ui-stat__label">Open invoices</span></div>
  <div class="ui-stat"><span class="adm-stat-n<?= $invSum['overdue'] ? ' adm-text-red' : '' ?>"><?= (int) $invSum['overdue'] ?></span><span class="ui-stat__label">Overdue</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= htmlspecialchars($invSum['paid_30d_cents'] > 0 ? sdPriceText($invSum['paid_30d_cents']) : 'R0') ?></span><span class="ui-stat__label">Paid, last 30 days</span></div>
</div>
<?php if ($invSum['rows']): ?>
<div class="ui-table-wrap adm-card-wide">
  <table class="ui-table inv-admin-table">
    <thead><tr><th>Invoice</th><th>Business</th><th>Period</th><th>Amount</th><th>Due</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($invSum['rows'] as $iv): $ist = sdInvoiceStatusLabel($iv); ?>
      <tr>
        <td><a class="adm-mono" href="/app/billing/invoice?id=<?= (int) $iv['id'] ?>" target="_blank" rel="noopener"><?= htmlspecialchars($iv['invoice_number']) ?></a></td>
        <td><?php if ($iv['dealer_id']): ?><a href="/app/admin/dealerships-view?id=<?= (int) $iv['dealer_id'] ?>&amp;tab=business#billing"><?= htmlspecialchars($iv['billed_to']) ?></a><?php else: ?><?= htmlspecialchars($iv['billed_to']) ?><?php endif; ?></td>
        <td class="adm-muted"><?= htmlspecialchars(date('j M', strtotime((string) $iv['period_start']))) ?> – <?= htmlspecialchars(date('j M Y', strtotime($iv['period_end'] . ' -1 day'))) ?></td>
        <td class="adm-mono"><?= htmlspecialchars(sdPriceText((int) $iv['amount_cents'])) ?></td>
        <td class="adm-muted"><?= htmlspecialchars(date('j M Y', strtotime((string) $iv['due_at']))) ?></td>
        <td><span class="ui-pill <?= $ist === 'Overdue' ? 'ui-pill--red' : 'ui-pill--amber' ?>"><?= $ist ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php else: ?>
<?= sdUiEmpty('No open invoices.', '', [], 'fa-solid fa-circle-check', 'done') ?>
<?php endif; ?>
<?php endif; ?>

<h2 class="ui-section-title">Recent plan changes</h2>
<?php if (!$changes): ?>
<?= sdUiEmpty('No plan changes yet.', '', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<ul class="adm-list adm-card-wide">
  <?php foreach ($changes as $c): ?>
  <li class="adm-list-row"><div>
    <span class="adm-strong"><?= htmlspecialchars($changeText($c)) ?></span><br>
    <span class="adm-sub"><?= htmlspecialchars(trim((string) $c['actor_name']) ?: ((string) $c['actor_email'] ?: 'SalesDesk (automatic)')) ?> · <?= date('j M Y, H:i', strtotime($c['created_at'])) ?></span>
  </div></li>
  <?php endforeach; ?>
</ul>
<?php endif; ?>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Plans | Admin';
$pageStyles  = ['/assets/css/admin.css'];
require_once '../../views/layout-app.php';
