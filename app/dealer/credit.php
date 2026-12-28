<?php
/**
 * SalesDesk — Dealer: Push credit (paid distribution step 3, 0040; includes/credit.php).
 *
 * One balance per business, shared by its dealerships. The business owner (or the principal of a one-dealership
 * business: sdCanManageBilling) tops up by EFT invoice and decides which execs may spend it, with a monthly limit
 * each. Everyone in the workspace sees the balance and statement. Only Business Pro / Enterprise can push; the page is
 * in the menu once paid distribution launches.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/billing.php';
require_once '../../includes/credit.php';
require_once '../../includes/plan_credit.php';      // new pricing (0052): included credit, top-up fee
require_once '../../includes/stitch_payments.php';   // 0043: pay top-ups online
require_once '../../includes/ui.php';

applyCachePolicy('auth');
$ws = requireDealerWorkspace();

$actorId = (int) $ws['actor_id'];
$orgId   = (int) (sdDealerOrgId((int) $ws['dealer_id']) ?? 0);
$self    = '/app/dealer/credit';
$manage  = $orgId > 0 && sdCanManageBilling($ws, $orgId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    if (!$manage && $action !== '') {
        [$ok, $msg] = [false, 'Only the business owner can manage listing credit.'];
    } elseif ($action === 'topup') {
        [$ok, $msg, $newId] = sdCreditRequestTopup('organization', $orgId, (string) ($_POST['amount'] ?? ''), $actorId);
    } elseif ($action === 'cancel_topup') {
        $t = sdCreditTopup((int) ($_POST['topup_id'] ?? 0));
        [$ok, $msg] = $t && $t['owner_type'] === 'organization' && (int) $t['owner_id'] === $orgId
            ? sdCreditTopupCancel((int) $t['id'], 'Cancelled by the business', $actorId, true)
            : [false, 'That top-up wasn’t found.'];
    } elseif ($action === 'exec_access') {
        [$ok, $msg] = sdCreditSetExecAccess($orgId, (int) ($_POST['exec_id'] ?? 0), (string) ($_POST['limit'] ?? ''), $actorId);
    } elseif ($action === 'exec_off') {
        [$ok, $msg] = sdCreditSetExecAccess($orgId, (int) ($_POST['exec_id'] ?? 0), null, $actorId);
    } else {
        [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
    }
    // 0043: with Stitch, a new top-up goes straight to payment (the invoice stays for anyone who'd rather pay by EFT).
    if ($action === 'topup' && $ok && !empty($newId) && sdStitchPaymentsOn()) {
        [$pok, $pmsg, $url] = sdStitchStartPayment('topup', (int) $newId, $actorId);
        if ($pok && $url) {
            header('Location: ' . $url, true, 303);
            exit;
        }
        $msg .= ' ' . $pmsg;
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self . ($action === 'exec_access' || $action === 'exec_off' ? '#execs' : ''));
}

$ready    = sdCreditReady();
$launched = sdPushLaunched();
$canPush  = sdCreditOrgCanPush($orgId ?: null);
$acct     = $ready && $orgId ? sdCreditAccount('organization', $orgId) : null;
$bal      = sdCreditBalance($acct);
$topups   = $acct ? sdCreditTopups((int) $acct['id'], 12) : [];
$awaiting = array_values(array_filter($topups, static fn($t) => $t['status'] === 'awaiting'));
$ledger   = $acct ? sdCreditStatement((int) $acct['id'], 50) : [];
$execs    = $ready && $orgId && $manage ? sdCreditExecList($orgId) : [];
$csrf     = generateCSRFToken();
$payOnline = sdStitchPaymentsOn();   // 0043
// New pricing (0052): amounts in credits (1 credit = R0.50), the plan's top-up fee and included credit.
$newPricing = sdNewPricingLive();
$feePct     = $orgId ? sdCreditTopupFeePct('organization', $orgId) : 0;
$included   = $newPricing && $orgId ? sdPlanCreditMonthly($orgId) : 0;
$plansText  = $newPricing ? 'Pro and Elite' : 'Business Pro and Enterprise';

ob_start();
?>
<?= sdUiPageHeader('Listing *credit*', 'Credit for paid listings on brokers’ desks. Shared by every dealership in your business. Prices exclude VAT.') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Listing credit isn’t on yet', 'It arrives with paid listings. Check back soon.', [], 'fa-solid fa-wallet') ?>
<?php elseif (!$canPush && $newPricing && ($bal['available'] + $bal['held']) > 0): /* credit frozen on Free (0052) */ ?>
<?= sdUiEmpty('Your credit is kept, ready for when you upgrade',
    'You have ' . sdCreditAmount($bal['available'] + $bal['held']) . '. Paid listings come with Pro and Elite, so the credit can’t be spent on your current plan. '
    . 'It doesn’t expire: it works again as soon as you move to Pro or Elite.',
    [['See plans', '/app/dealer/plan']], 'fa-solid fa-piggy-bank') ?>
<?php elseif (!$canPush): ?>
<?= sdUiEmpty('Paid listings come with ' . $plansText,
    'Paying business plans can place paid listings on brokers’ desks and buy credit for it.'
    . ($newPricing ? ' Pro includes ' . sdCreditsText(sdPlanCreditMonthlyFor('business_pro')) . ' a month and Elite ' . sdCreditsText(sdPlanCreditMonthlyFor('business_elite')) . '.' : ''),
    $launched ? [['See plans', '/app/dealer/plan']] : [], 'fa-solid fa-paper-plane') ?>
<?php else: ?>

<div class="ui-stats">
  <?= sdUiStat(sdCreditAmount($bal['available']), 'Available', $bal['promo'] > 0 ? sdCreditAmount($bal['promo']) . ' promotional, spent first'
      : ($included > 0 ? sdCreditsText($included) . ' included with your plan each month' : 'Doesn’t expire'), null, 'green') ?>
  <?= sdUiStat(sdCreditAmount($bal['held']), 'Set aside', 'For paid listings waiting for a broker') ?>
  <?= sdUiStat((string) count($awaiting), 'Invoices to pay', $awaiting ? sdCreditMoney(array_sum(array_map('sdCreditTopupTotal', $awaiting))) . ($payOnline ? ' to pay' : ' by EFT') : 'None waiting', null, $awaiting ? 'amber' : '') ?>
</div>

<?php if ($manage && $launched): ?>
<?= sdUiCard('Top *up*',
    '<form method="post" action="' . $self . '" class="credit-topup">'
    . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '"><input type="hidden" name="action" value="topup">'
    . sdUiField('Amount (rand)', '<input class="ui-input" id="ctAmount" name="amount" inputmode="decimal" required maxlength="12" placeholder="500">', 'ctAmount',
        $newPricing
          ? 'From ' . sdCreditMoney(SD_CREDIT_MIN_TOPUP_CENTS) . ' (' . sdCreditsText(SD_CREDIT_MIN_TOPUP_CENTS) . '). 1 credit is R0.50, so R500 buys 1 000 credits.'
            . ($feePct > 0 ? ' Your plan adds a ' . $feePct . '% top-up fee to the invoice (R500 of credit costs ' . sdCreditMoney(500 * 100 + sdCreditTopupFeeCents(50000, $feePct)) . ').' : '')
          : 'From ' . sdCreditMoney(SD_CREDIT_MIN_TOPUP_CENTS) . '. A paid listing on a Pro desk is 50c per car per 30 days, so R500 covers 1 000 cars for a month.')
    . '<div class="credit-topup__go">' . ($payOnline ? sdUiButton('Pay now', null, 'primary', 'fa-solid fa-lock', ['type' => 'submit'])
                                                     : sdUiButton('Get the invoice', null, 'primary', 'fa-solid fa-file-invoice', ['type' => 'submit'])) . '</div>'
    . '</form><p class="credit-fine">' . ($payOnline
        ? 'You pay online through Stitch (card, or another way Stitch offers you) and the credit is added as soon as it’s paid. You also get an invoice; you can pay that by EFT instead.'
        : 'You pay by EFT with ' . (sdAccountsReady() ? 'your account number, ' . sdPayReference('organization', $orgId) . ',' : 'the invoice number') . ' as the reference; the credit is added when the payment arrives.') . ' Credit doesn’t expire. Unused credit is refunded if you ask within 7 days of paying; after that it isn’t refundable (<a href="/terms#refunds">terms</a>).</p>',
    '', 'credit-card') ?>
<?php elseif (!$manage): ?>
<p class="credit-fine">Only the business owner can top up and choose which execs may spend this credit.</p>
<?php elseif (!$launched): ?>
<p class="credit-fine">Top-ups open when paid listings go live.</p>
<?php endif; ?>

<?php if ($awaiting): ?>
<section aria-labelledby="creditAwaiting">
  <h2 class="ui-section-title" id="creditAwaiting">Invoices to pay</h2>
  <div class="ui-list">
    <?php foreach ($awaiting as $t): ?>
    <?= sdUiRow(['icon' => 'fa-solid fa-file-invoice', 'title' => sdCreditMoney(sdCreditTopupTotal($t)) . ($payOnline ? ' to pay' : ' by EFT'),
        'sub' => $t['invoice_number'] . ' · pay with reference ' . sdPayReference('organization', $orgId, (string) $t['invoice_number']) . ((int) ($t['fee_cents'] ?? 0) > 0 ? ' · ' . sdCreditsText((int) $t['amount_cents']) . ' + ' . (int) $t['fee_pct'] . '% top-up fee' : ''), 'meta' => ['Due ' . date('j M Y', strtotime((string) $t['due_at']))],
        'href' => '/app/billing/topup?id=' . (int) $t['id']]) ?>
    <?php endforeach; ?>
  </div>
  <?php if ($manage): foreach ($awaiting as $t): ?>
  <div class="credit-actions"><?php if ($payOnline): /* 0043 */ ?><?= sdUiPostButton('Pay ' . $t['invoice_number'] . ' now', ['csrf_token' => $csrf, 'purpose' => 'topup', 'id' => (string) (int) $t['id']], 'secondary', 'fa-solid fa-lock', '', '/app/billing/stitch-pay') ?><?php endif; ?>
  <div class="credit-cancel"><?= sdUiPostButton('Cancel ' . $t['invoice_number'], ['csrf_token' => $csrf, 'action' => 'cancel_topup', 'topup_id' => (string) (int) $t['id']], 'ghost', 'fa-solid fa-xmark',
      sdUiConfirmAttrs('Cancel invoice ' . $t['invoice_number'] . '?', 'Only if you won’t pay it. Nothing is owed on a cancelled invoice.', 'Cancel invoice'), $self) ?></div></div>
  <?php endforeach; endif; ?>
</section>
<?php endif; ?>

<?php if ($manage): ?>
<section aria-labelledby="creditExecs" id="execs">
  <h2 class="ui-section-title" id="creditExecs">Execs who can spend this credit</h2>
  <?php if (!$execs): ?>
  <?= sdUiEmpty('No sales execs yet', 'When your execs join, you can let each one place paid listings using the business’s credit, up to a monthly limit you set.', [['Team', '/app/dealer/team', 'secondary']], 'fa-solid fa-users') ?>
  <?php else: foreach ($execs as $x):
    $on   = $x['monthly_limit_cents'] !== null;
    $name = trim((string) $x['name']) !== '' ? $x['name'] : $x['email']; ?>
  <div class="ui-card credit-exec">
    <div class="credit-exec__head">
      <strong><?= htmlspecialchars($name) ?></strong>
      <?= $on ? sdUiPill('on', 'Can spend', 'green') : sdUiPill('off', 'No access', 'grey') ?>
    </div>
    <p class="credit-fine"><?= htmlspecialchars($x['company_name']) ?><?= $on ? ' · spent ' . sdCreditMoney((int) $x['spent_month']) . ' of ' . sdCreditMoney((int) $x['monthly_limit_cents']) . ' this month' : '' ?></p>
    <div class="credit-exec__row">
      <form method="post" action="<?= $self ?>" class="credit-exec__form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="action" value="exec_access">
        <input type="hidden" name="exec_id" value="<?= (int) $x['user_id'] ?>">
        <?= sdUiField('Monthly limit (rand)', '<input class="ui-input" id="ceL' . (int) $x['user_id'] . '" name="limit" inputmode="decimal" required maxlength="12" placeholder="200" value="'
            . ($on ? htmlspecialchars(rtrim(rtrim(number_format(((int) $x['monthly_limit_cents']) / 100, 2, '.', ''), '0'), '.')) : '') . '">', 'ceL' . (int) $x['user_id']) ?>
        <?= sdUiButton($on ? 'Save limit' : 'Let them spend', null, 'secondary', 'fa-solid fa-check', ['type' => 'submit']) ?>
      </form>
      <?php if ($on): ?>
      <?= sdUiPostButton('Turn off', ['csrf_token' => $csrf, 'action' => 'exec_off', 'exec_id' => (string) (int) $x['user_id']], 'ghost', 'fa-solid fa-xmark', '', $self) ?>
      <?php endif; ?>
    </div>
  </div>
  <?php endforeach; endif; ?>
</section>
<?php endif; ?>

<section aria-labelledby="creditStatement">
  <h2 class="ui-section-title" id="creditStatement">Statement</h2>
  <?php if (!$ledger): ?>
  <?= sdUiEmpty('Nothing yet', 'Top-ups, promotional credit and paid listings show here.', [], 'fa-solid fa-file-invoice') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($ledger as $l):
      $delta = (int) $l['paid_delta'] + (int) $l['promo_delta']; ?>
    <?= sdUiRow(['icon' => $delta > 0 ? 'fa-solid fa-plus' : 'fa-solid fa-paper-plane', 'tone' => $delta > 0 ? 'green' : '',
        'title' => sdCreditLedgerLabel($l),
        'sub' => date('j M Y, H:i', strtotime((string) $l['created_at'])) . (trim((string) $l['spender_name']) !== '' && in_array($l['kind'], ['hold', 'charge', 'release'], true) ? ' · ' . $l['spender_name'] : ''),
        'meta' => ['Balance ' . sdCreditAmount((int) $l['paid_after'] + (int) $l['promo_after'])],
        'value' => $delta === 0 ? '—' : ($delta > 0 ? '+' : '') . sdCreditAmount($delta)]) ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Listing credit';
$pageStyles  = ['/assets/css/credit.css'];
require_once '../../views/layout-app.php';
