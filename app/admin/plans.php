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
 *   • 0051: the new pricing (docs/decisions/pricing-model.md): which plans are new, kept or retired at
 *     go-live, the Silver and Gold qualifying numbers, and the go-live checklist
 *
 * Logic: includes/entitlements.php, includes/pricing_model.php. Spec: project doc claude/plans-and-billing.md.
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
require_once '../../includes/pricing_model.php';  // 0051: the new pricing
require_once '../../includes/pricing_golive.php'; // phase 8: the go-live switch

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
    if (($_POST['action'] ?? '') === 'update_tiers') {   // 0051
        [$ok, $msg] = sdSaveTierThresholds($_POST, $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '#new-pricing');
    }
    if (in_array($_POST['action'] ?? '', ['go_live', 'switch_off'], true)) {   // phase 8: behind a fresh sign-in
        sdRequireStepUp($self);
        if (($_POST['confirm'] ?? '') !== '1') {
            $_SESSION['flash_error'] = 'Tick the box to confirm. Nothing was changed.';
            redirect($self . '#new-pricing');
        }
        [$ok, $msg] = $_POST['action'] === 'go_live' ? sdGoLive($adminId) : sdGoLiveSwitchOff($adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '#new-pricing');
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
$npReady = $ready && sdNewPricingReady();   // 0051
$npLive  = sdNewPricingLive();
$npTiers = $npReady ? sdTierThresholds() : [];
$npCheck = $npReady ? sdGoLiveChecklist() : null;
$npRole  = static fn (array $p): ?string => $npReady ? sdNewPricingPlanRole($p['code']) : null;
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
        'tier.thresholds_updated'     => 'Silver and Gold qualifying numbers changed',   // 0051
        'pricing.went_live'           => 'The new pricing went live',                    // phase 8
        'pricing.switched_off'        => 'The new pricing was switched off',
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
          <?php if (!$npLive && $npRole($p) === 'new'): ?><span class="ui-pill ui-pill--blue">New pricing</span><?php endif; ?>
          <?php if (!$npLive && $npRole($p) === 'retiring'): ?><span class="ui-pill ui-pill--amber">Retired at go-live</span><?php endif; ?>
        </span>
        <span class="plan-card-price"><?= htmlspecialchars(sdPlanPriceLabel($p)) ?></span>
      </div>
      <?php if ($p['tagline']): ?><p class="adm-sub"><?= htmlspecialchars($p['tagline']) ?></p><?php endif; ?>
      <?php if ($p['code'] === SD_ELITE_PLAN_CODE): /* 0038 */ ?>
      <p class="plan-phase-note"><?= $p['is_active']
          ? 'Offered: paid distribution is launched, so Elite and the paid listing settings show on the Plan pages.'
          : 'Not offered yet. Ticking “Offered” launches paid distribution: Elite and the paid listing settings appear on the Plan pages.' ?>
        <?= $npReady ? ' Under the new pricing this broker plan is retired; “Elite” then means the dealer plan.' : '' ?></p>
      <?php endif; ?>
      <?php if (!$npLive && $npRole($p) === 'new'): /* 0051 */ ?>
      <p class="plan-phase-note"><?= sdIsTierPlan($p['code'])
          ? 'A broker tier: free, and earned by audience or results, never bought.' . ($p['code'] === 'broker_bronze' ? ' Replaces Free as the default at go-live.' : '')
          : 'Offered when the new pricing goes live. Enterprise accounts move to it then.' ?>
        Settings can be prepared now; nobody is on it until go-live.</p>
      <?php elseif (!$npLive && $npRole($p) === 'retiring' && $p['code'] !== SD_ELITE_PLAN_CODE): ?>
      <p class="plan-phase-note"><?= $p['code'] === 'business_enterprise'
          ? 'Works as today until go-live, then its accounts move to Elite and it’s no longer offered.'
          : 'Works as today until go-live, then its brokers move to Bronze and it’s no longer offered.' ?></p>
      <?php elseif (!$npLive && $npRole($p) === 'kept'): ?>
      <p class="plan-phase-note">Carries over to the new pricing. Settings marked “from go-live” apply then.</p>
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
        <li><span><?= htmlspecialchars($def['label']) ?><?= !$npLive && ($def['launch'] ?? '') === 'pricing' ? ' <span class="np-golive">from go-live</span>' : '' ?></span>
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
                   <?= $p['is_default'] || sdIsTierPlan($p['code']) ? 'readonly' : '' ?>>
            <?php if (sdIsTierPlan($p['code'])): ?><p class="adm-sub">Broker tiers are always free.</p><?php endif; ?>
          </div>
          <?php foreach ($keys as $key => $def):
            $val = sdPlanLimit($p, $key); ?>
          <div class="ui-field">
            <?php if ($def['type'] === 'bool'): ?>
            <label class="plan-unl"><input type="checkbox" name="limit[<?= $key ?>]" value="1" <?= ($val === null || $val > 0) ? 'checked' : '' ?>>
              <?= htmlspecialchars($def['label']) ?></label>
            <?php else: ?>
            <label class="ui-field__label" for="pl-<?= $p['id'] ?>-<?= $key ?>"><?= htmlspecialchars($def['label']) ?><?= $def['type'] === 'percent' ? ' (%)' : '' ?></label>
            <div class="plan-edit-limit">
              <input class="ui-input" id="pl-<?= $p['id'] ?>-<?= $key ?>" type="number" min="0" max="<?= $def['type'] === 'percent' ? 100 : 999999 ?>"
                     name="limit[<?= $key ?>]" value="<?= $val === null ? '' : (int) $val ?>"<?= sdLimitKeyAllowsUnlimited($key) ? '' : ' required' ?>>
              <?php if (sdLimitKeyAllowsUnlimited($key)): ?>
              <label class="plan-unl"><input type="checkbox" name="unlimited[<?= $key ?>]" value="1" <?= $val === null ? 'checked' : '' ?>> Unlimited</label>
              <?php endif; ?>
            </div>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
          <?php if (!$npLive && $npRole($p) === 'new' && !$p['is_active']): /* 0051: offered at go-live, not before */ ?>
          <input type="hidden" name="is_active" value="0">
          <?php elseif (!$p['is_default']): ?>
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

<?php if ($npReady): /* 0051; phase 8: the switch */
  $npSince = sdNewPricingLiveSince(); ?>
<?php if ($npLive): ?>
<h2 class="ui-section-title" id="new-pricing">New pricing <span class="ui-pill ui-pill--green">Live<?= $npSince ? ' since ' . date('j M Y', $npSince) : '' ?></span></h2>
<p class="adm-muted adm-gap">Brokers are on Bronze, Silver or Gold (free, earned) and businesses on Free, Pro or Elite. The qualifying numbers are here;
  every broker’s tier is in <a href="/app/admin/tiers">Broker tiers</a>.</p>
<?php else: ?>
<h2 class="ui-section-title" id="new-pricing">New pricing <span class="ui-pill ui-pill--blue">Not live yet</span></h2>
<p class="adm-muted adm-gap">The Dec 2026 pricing (docs/decisions/pricing-model.md). Until it goes live, brokers and
  dealers see today’s plans. Prepare the new plans’ settings above; the qualifying numbers, the go-live checklist and the switch are here.</p>
<?php endif; ?>

<div class="ui-card adm-card adm-card-wide adm-gap">
  <div class="card-body">
    <h3 class="ui-section-title">Silver and Gold: what qualifies</h3>
    <p class="adm-sub">A broker moves up automatically the night they reach either number. Visitors and leads are counted over the last 90 days.
      Followers don’t count towards a tier: dealerships and sales execs see them as extra information.
      Tiers are re-checked on the 1st of each month once the new pricing is live.</p>
    <form method="POST" action="<?= $self ?>#new-pricing" data-ui-confirm="Save the Silver and Gold qualifying numbers?">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="update_tiers">
      <div class="ui-table-wrap">
        <table class="ui-table tier-form">
          <thead><tr><th>Route</th><th>Silver</th><th>Gold</th></tr></thead>
          <tbody>
          <?php foreach (SD_TIER_ROUTES as $route => $label): ?>
            <tr>
              <td><?= htmlspecialchars($label) ?></td>
              <?php foreach (['silver', 'gold'] as $tier): ?>
              <td><input class="ui-input" type="number" min="1" max="<?= SD_TIER_THRESHOLD_MAX ?>" required
                         name="threshold[<?= $tier ?>][<?= $route ?>]" value="<?= (int) $npTiers[$tier][$route] ?>"
                         aria-label="<?= htmlspecialchars(ucfirst($tier) . ': ' . $label) ?>"></td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <button class="ui-btn ui-btn--primary" type="submit">Save qualifying numbers</button>
    </form>
    <?php require_once __DIR__ . '/../../includes/tiers.php';   // 0053: tiers worked out nightly (a preview until go-live)
    if (sdTiersReady()): $npTierCounts = sdTierCounts(); ?>
    <p class="adm-sub adm-gap">Tonight’s numbers: <?= (int) $npTierCounts['gold'] ?> Gold, <?= (int) $npTierCounts['silver'] ?> Silver,
      <?= (int) $npTierCounts['bronze'] ?> Bronze. <a href="/app/admin/tiers">See every broker’s tier</a>.</p>
    <?php endif; ?>
  </div>
</div>

<?php if (!$npLive): ?>
<div class="ui-card adm-card adm-card-wide adm-gap">
  <div class="card-body">
    <h3 class="ui-section-title">Go-live checklist</h3>
    <ul class="adm-list">
      <li class="adm-list-row"><div>
        <span class="adm-strong">Business accounts with more than one dealership:
          <?= count($npCheck['multi_dealership']) ?></span><br>
        <span class="adm-sub"><?= $npCheck['multi_dealership']
            ? 'Every account holds one dealership in the new pricing. Each of these must be split before go-live.'
            : 'None. Every account already holds one dealership.' ?></span>
        <?php if ($npCheck['multi_dealership']): ?>
        <ul class="np-check-list">
          <?php foreach ($npCheck['multi_dealership'] as $m): ?>
          <li><a href="/app/admin/dealerships-view?id=<?= (int) $m['dealer_id'] ?>&amp;tab=business"><?= htmlspecialchars($m['name']) ?></a>
            <span class="adm-sub">· <?= (int) $m['dealerships'] ?> dealerships</span></li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </div></li>
      <li class="adm-list-row"><div>
        <span class="adm-strong">Dealerships with more sales execs than their plan’s seats:
          <?= count($npCheck['over_exec_seats']) ?></span><br>
        <span class="adm-sub"><?= $npCheck['over_exec_seats']
            ? 'At go-live the most recently added execs above the limit are suspended (their history is kept).'
            : 'None. No exec loses access at go-live.' ?></span>
        <?php if ($npCheck['over_exec_seats']): ?>
        <ul class="np-check-list">
          <?php foreach ($npCheck['over_exec_seats'] as $o): ?>
          <li><a href="/app/admin/dealerships-view?id=<?= (int) $o['dealer_id'] ?>"><?= htmlspecialchars($o['name']) ?></a>
            <span class="adm-sub">· <?= (int) $o['execs'] ?> execs, <?= htmlspecialchars($o['plan']) ?> allows <?= (int) $o['seats'] ?></span></li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </div></li>
      <li class="adm-list-row"><div>
        <span class="adm-strong">Accounts that move at go-live</span><br>
        <span class="adm-sub"><?= (int) $npCheck['moving']['broker_paid'] ?> broker<?= $npCheck['moving']['broker_paid'] === 1 ? '' : 's' ?> on Pro or Elite (card subscription cancelled, onto their tier) ·
          <?= (int) $npCheck['moving']['enterprise'] ?> Enterprise business<?= $npCheck['moving']['enterprise'] === 1 ? '' : 'es' ?> (to Elite<?= $npCheck['moving']['invoiced'] ? ', ' . (int) $npCheck['moving']['invoiced'] . ' invoiced today' : '' ?>)</span>
      </div></li>
      <?php $npNet = $npCheck['networks']; /* phase 6 */ ?>
      <li class="adm-list-row"><div>
        <span class="adm-strong">Dealerships with network-only cars: <?= count($npNet['network_only']) ?></span><br>
        <span class="adm-sub"><?= $npNet['network_only']
            ? 'Business networks retire at go-live, so these cars open to every broker. Tell these businesses beforehand.'
            : 'None. No car is limited to a network.' ?>
          <?= $npNet['parked'] ? (int) $npNet['parked'] . ' desk car' . ($npNet['parked'] === 1 ? ' paused for being network-only comes' : 's paused for being network-only come') . ' back the night after go-live.' : '' ?></span>
        <?php if ($npNet['network_only']): ?>
        <ul class="np-check-list">
          <?php foreach ($npNet['network_only'] as $n): ?>
          <li><a href="/app/admin/dealerships-view?id=<?= (int) $n['dealer_id'] ?>&amp;tab=business"><?= htmlspecialchars($n['name']) ?></a>
            <span class="adm-sub">· <?= (int) $n['cars'] ?> network-only car<?= $n['cars'] === 1 ? '' : 's' ?></span></li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </div></li>
      <li class="adm-list-row"><div>
        <span class="adm-strong">Broker networks</span><br>
        <span class="adm-sub"><?= (int) $npNet['members'] ?> broker membership<?= $npNet['members'] === 1 ? '' : 's' ?> and <?= (int) $npNet['waiting'] ?> waiting application<?= $npNet['waiting'] === 1 ? '' : 's' ?> or invitation<?= $npNet['waiting'] === 1 ? '' : 's' ?>.
          Networks, network bonuses and VIP perks switch off at go-live; the records are kept, and leads that already carry a network bonus keep it.</span>
      </div></li>
    </ul>
  </div>
</div>

<?php $npBlock = sdGoLiveBlockers(); $npWarn = sdGoLiveWarnings(); /* phase 8 */ ?>
<div class="ui-card adm-card adm-card-wide adm-gap" id="go-live">
  <div class="card-body">
    <h3 class="ui-section-title">Go live</h3>
    <p class="adm-sub">Switching on does all of this at once:</p>
    <ul class="np-check-list np-golive-steps">
      <li>Brokers paying for Pro or Elite by card are cancelled (no more charges) and every broker goes onto their tier, Bronze, Silver or Gold, as worked out last night. Each broker with a desk is told.</li>
      <li>Bronze, Silver, Gold and Elite are offered; broker Free, Pro and Elite and business Enterprise are not. Bronze becomes the default for new brokers.</li>
      <li>Enterprise businesses move to Elite, at Elite’s price from their next invoice.</li>
      <li>The Plan pages, paid listings, listing credit, exec seats and the tier pages switch to the new pricing; business networks and VIP perks switch off.</li>
    </ul>
    <?php foreach ($npBlock as $b): ?>
    <div class="adm-viewnote np-golive-note"><i class="fa-solid fa-lock" aria-hidden="true"></i><div><?= htmlspecialchars($b) ?></div></div>
    <?php endforeach; ?>
    <?php foreach ($npWarn as $w): ?>
    <div class="adm-viewnote np-golive-note"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div><?= htmlspecialchars($w) ?></div></div>
    <?php endforeach; ?>
    <form method="POST" action="<?= $self ?>#new-pricing" class="np-golive-form"
          data-ui-confirm="Switch the new pricing on now? Brokers and dealers see it straight away.">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="go_live">
      <label class="np-golive-confirm"><input type="checkbox" name="confirm" value="1" required<?= $npBlock ? ' disabled' : '' ?>>
        I’ve been through the checklist, and brokers and dealers should see the new pricing now.</label>
      <button class="ui-btn ui-btn--primary" type="submit"<?= $npBlock ? ' disabled' : '' ?>><i class="fa-solid fa-power-off" aria-hidden="true"></i> Switch the new pricing on</button>
      <p class="adm-sub">You’ll be asked to confirm it’s you first. It can be switched off again here.</p>
    </form>
  </div>
</div>
<?php else: ?>
<div class="ui-card adm-card adm-card-wide adm-gap" id="go-live">
  <div class="card-body">
    <details class="plan-edit">
      <summary>Switch the new pricing off</summary>
      <p class="adm-sub">Puts the plans back as they were before go-live and turns the switch off: brokers on a tier go back to Free, and
        business networks and VIP perks come back. Cancelled card subscriptions aren’t restarted, and businesses moved from Enterprise stay on Elite.</p>
      <form method="POST" action="<?= $self ?>#new-pricing" class="np-golive-form"
            data-ui-confirm="Switch the new pricing off? Brokers and dealers see today’s old plans again straight away.">
        <?= csrf_hidden_field() ?>
        <input type="hidden" name="action" value="switch_off">
        <label class="np-golive-confirm"><input type="checkbox" name="confirm" value="1" required> Switch it off for everyone.</label>
        <button class="ui-btn ui-btn--danger" type="submit">Switch the new pricing off</button>
      </form>
    </details>
  </div>
</div>
<?php endif; ?>
<?php endif; ?>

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
    <p class="adm-muted">Brokers (Pro, Elite) and businesses (Business Pro) subscribe by card through Stitch, charged monthly.
      Anyone who subscribed through PayFast before stays on PayFast until their subscription ends. Enterprise is invoiced (payable online too) — see Business invoices below.
      Set-up, the connection check and every Stitch payment: <a href="/app/admin/stitch">Admin → Stitch</a>.</p>
    <?php elseif ($billOn): ?>
    <p class="adm-muted">New sign-ups still go to PayFast because Stitch card subscriptions aren’t switched on yet. See <a href="/app/admin/stitch">Admin → Stitch</a>: from then on new subscribers use Stitch and PayFast only serves those already on it.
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
<p class="adm-muted adm-gap"><?= sdAccountsReady() ? 'Businesses order a plan on their Plan page, or you start it on the business’s <strong>Business</strong> tab. It’s paid by EFT and starts when you record the payment in <a href="/app/admin/payments">Payments</a>.'
  : 'Enterprise (and any business you agree to invoice) is billed monthly by EFT. Start invoicing, mark payments and void invoices on each business’s <strong>Business</strong> tab.' ?> Invoices go out <?= SD_INVOICE_LEAD_DAYS ?> days before each month starts;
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
        <td class="adm-muted"><?= sdInvoiceIsOrder($iv) ? 'Starts when paid' : htmlspecialchars(date('j M', strtotime((string) $iv['period_start'])) . ' – ' . date('j M Y', strtotime($iv['period_end'] . ' -1 day'))) ?></td>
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
