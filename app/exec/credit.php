<?php
/**
 * SalesDesk — Sales exec: Push credit (paid distribution step 3, 0040; includes/credit.php).
 *
 * An exec's own credit (they top up by EFT invoice), and, when their business allows it, what's left of their monthly
 * limit on the business's credit. Execs of Business Free dealerships can't push, even with credit of their own.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/entitlements.php';
require_once '../../includes/credit.php';
require_once '../../includes/stitch_payments.php';   // 0043: pay top-ups online
require_once '../../includes/ui.php';

applyCachePolicy('auth');
requireExecVerified();

$userId = (int) $_SESSION['user_id'];
$self   = '/app/exec/credit';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'topup') {
        [$ok, $msg, $newId] = sdCreditRequestTopup('exec', $userId, (string) ($_POST['amount'] ?? ''), $userId) + [2 => null];
    } elseif ($action === 'cancel_topup') {
        $t = sdCreditTopup((int) ($_POST['topup_id'] ?? 0));
        [$ok, $msg] = $t && $t['owner_type'] === 'exec' && (int) $t['owner_id'] === $userId
            ? sdCreditTopupCancel((int) $t['id'], 'Cancelled by the exec', $userId, true) : [false, 'That top-up wasn’t found.'];
    } else {
        [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
    }
    // 0043: with Stitch, a new top-up goes straight to payment (the invoice stays for anyone who'd rather pay by EFT).
    if ($action === 'topup' && $ok && !empty($newId) && sdStitchPaymentsOn()) {
        [$pok, $pmsg, $url] = sdStitchStartPayment('topup', (int) $newId, $userId);
        if ($pok && $url) {
            header('Location: ' . $url, true, 303);
            exit;
        }
        $msg .= ' ' . $pmsg;
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self);
}

$ready    = sdCreditReady();
$launched = sdPushLaunched();
$ctx      = sdCreditExecContext($userId);
$canPush  = $ready && sdCreditOwnerCanPush('exec', $userId);
$acct     = $ready ? sdCreditAccount('exec', $userId) : null;
$bal      = sdCreditBalance($acct);
$topups   = $acct ? sdCreditTopups((int) $acct['id'], 12) : [];
$awaiting = array_values(array_filter($topups, static fn($t) => $t['status'] === 'awaiting'));
$ledger   = $acct ? sdCreditStatement((int) $acct['id'], 50) : [];
$biz      = $ready && $ctx && $ctx['org_id'] ? sdCreditAccount('organization', (int) $ctx['org_id']) : null;
$access   = $biz ? sdCreditExecAccess((int) $biz['id'], $userId) : null;
$payOnline = sdStitchPaymentsOn();   // 0043
$bizLeft  = $access ? sdCreditSpendable($biz, $userId) : 0;
$bizSpent = $access ? sdCreditExecMonthSpent((int) $biz['id'], $userId) : 0;
$csrf     = generateCSRFToken();
// New pricing (0052): amounts in credits (1 credit = R0.50) and the dealership's plan's top-up fee.
$newPricing = sdNewPricingLive();
$feePct     = sdCreditTopupFeePct('exec', $userId);

ob_start();
?>
<?= sdUiPageHeader('Listing *credit*', 'Credit for your dealership’s paid listings on brokers’ desks. Prices exclude VAT.') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Listing credit isn’t on yet', 'It arrives with paid listings. Check back soon.', [], 'fa-solid fa-wallet') ?>
<?php elseif (!$canPush): ?>
<?= sdUiEmpty('Your dealership’s plan doesn’t include paid listings',
    'Placing paid listings on brokers’ desks comes with ' . ($newPricing ? 'Pro and Elite' : 'Business Pro and Enterprise') . '. Ask your dealer principal about upgrading.'
    . ($newPricing && ($bal['available'] + $bal['held']) > 0 ? ' Your ' . sdCreditAmount($bal['available'] + $bal['held']) . ' are kept and work again once the plan includes paid listings.' : ''),
    [], 'fa-solid fa-paper-plane') ?>
<?php else: ?>

<div class="ui-stats">
  <?= sdUiStat(sdCreditAmount($bal['available']), 'Your credit', $bal['promo'] > 0 ? sdCreditAmount($bal['promo']) . ' promotional, spent first' : 'Doesn’t expire', null, 'green') ?>
  <?= sdUiStat(sdCreditAmount($bal['held']), 'Set aside', 'For paid listings waiting for a broker') ?>
  <?php if ($access): ?>
  <?= sdUiStat(sdCreditAmount($bizLeft), 'Business credit you can use', 'Spent ' . sdCreditAmount($bizSpent) . ' of ' . sdCreditAmount((int) $access['monthly_limit_cents']) . ' this month', null, 'blue') ?>
  <?php endif; ?>
</div>
<?php if (!$access && $ctx): ?>
<p class="credit-fine"><?= htmlspecialchars($ctx['company_name']) ?> can also let you spend the business’s credit, up to a monthly limit. Ask your dealer principal.</p>
<?php endif; ?>

<?php if ($launched): ?>
<?= sdUiCard('Top *up*',
    '<form method="post" action="' . $self . '" class="credit-topup">'
    . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '"><input type="hidden" name="action" value="topup">'
    . sdUiField('Amount (rand)', '<input class="ui-input" id="ctAmount" name="amount" inputmode="decimal" required maxlength="12" placeholder="100">', 'ctAmount',
        $newPricing
          ? 'From ' . sdCreditMoney(SD_CREDIT_MIN_TOPUP_CENTS) . ' (' . sdCreditsText(SD_CREDIT_MIN_TOPUP_CENTS) . '). 1 credit is R0.50.'
            . ($feePct > 0 ? ' Your dealership’s plan adds a ' . $feePct . '% top-up fee to the invoice.' : '')
          : 'From ' . sdCreditMoney(SD_CREDIT_MIN_TOPUP_CENTS) . '. A paid listing on a Pro desk is 50c per car per 30 days, so R100 covers 200 cars for a month.')
    . '<div class="credit-topup__go">' . ($payOnline ? sdUiButton('Pay now', null, 'primary', 'fa-solid fa-lock', ['type' => 'submit'])
                                                     : sdUiButton('Get the invoice', null, 'primary', 'fa-solid fa-file-invoice', ['type' => 'submit'])) . '</div>'
    . '</form><p class="credit-fine">' . ($payOnline
        ? 'You pay online through Stitch (card, or another way Stitch offers you) and the credit is added as soon as it’s paid. You also get an invoice; you can pay that by EFT instead.'
        : 'You pay by EFT with ' . (sdAccountsReady() ? 'your account number, ' . sdPayReference('exec', $userId) . ',' : 'the invoice number') . ' as the reference; the credit is added when the payment arrives.') . ' Credit doesn’t expire. Unused credit is refunded if you ask within 7 days of paying; after that it isn’t refundable (<a href="/terms#refunds">terms</a>).</p>',
    '', 'credit-card') ?>
<?php else: ?>
<p class="credit-fine">Top-ups open when paid listings go live.</p>
<?php endif; ?>

<?php if ($awaiting): ?>
<section aria-labelledby="creditAwaiting">
  <h2 class="ui-section-title" id="creditAwaiting">Invoices to pay</h2>
  <div class="ui-list">
    <?php foreach ($awaiting as $t): ?>
    <?= sdUiRow(['icon' => 'fa-solid fa-file-invoice', 'title' => sdCreditMoney(sdCreditTopupTotal($t)) . ($payOnline ? ' to pay' : ' by EFT'),
        'sub' => $t['invoice_number'] . ' · pay with reference ' . sdPayReference('exec', $userId, (string) $t['invoice_number']) . ((int) ($t['fee_cents'] ?? 0) > 0 ? ' · ' . sdCreditsText((int) $t['amount_cents']) . ' + ' . (int) $t['fee_pct'] . '% top-up fee' : ''), 'meta' => ['Due ' . date('j M Y', strtotime((string) $t['due_at']))],
        'href' => '/app/billing/topup?id=' . (int) $t['id']]) ?>
    <?php endforeach; ?>
  </div>
  <?php foreach ($awaiting as $t): ?>
  <div class="credit-actions"><?php if ($payOnline): /* 0043 */ ?><?= sdUiPostButton('Pay ' . $t['invoice_number'] . ' now', ['csrf_token' => $csrf, 'purpose' => 'topup', 'id' => (string) (int) $t['id']], 'secondary', 'fa-solid fa-lock', '', '/app/billing/stitch-pay') ?><?php endif; ?>
  <div class="credit-cancel"><?= sdUiPostButton('Cancel ' . $t['invoice_number'], ['csrf_token' => $csrf, 'action' => 'cancel_topup', 'topup_id' => (string) (int) $t['id']], 'ghost', 'fa-solid fa-xmark',
      sdUiConfirmAttrs('Cancel invoice ' . $t['invoice_number'] . '?', 'Only if you won’t pay it. Nothing is owed on a cancelled invoice.', 'Cancel invoice'), $self) ?></div></div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<section aria-labelledby="creditStatement">
  <h2 class="ui-section-title" id="creditStatement">Your statement</h2>
  <?php if (!$ledger): ?>
  <?= sdUiEmpty('Nothing yet', 'Top-ups, promotional credit and paid listings show here.', [], 'fa-solid fa-file-invoice') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($ledger as $l):
      $delta = (int) $l['paid_delta'] + (int) $l['promo_delta']; ?>
    <?= sdUiRow(['icon' => $delta > 0 ? 'fa-solid fa-plus' : 'fa-solid fa-paper-plane', 'tone' => $delta > 0 ? 'green' : '',
        'title' => sdCreditLedgerLabel($l), 'sub' => date('j M Y, H:i', strtotime((string) $l['created_at'])),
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
