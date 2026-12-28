<?php
/**
 * 0079: Payments, for a dealership (app/dealer/account.php) and a sales exec (app/exec/account.php): the account number,
 * how to pay, what's waiting, and the statement. Needs: $acct (sdAccountFor()), $self, $canPrint (bool), $payIntro.
 */
$items   = sdAccountOpenItems($acct);
$owed    = sdAccountOwed($items);
$balance = sdAccountBalance((int) $acct['id']);
$payNow  = sdStitchPaymentsOn();
?>
<?= sdUiPageHeader('*Payments*', $payIntro) ?>

<?= sdUiCard('Your account *number*', sdPayNumberHtml($acct)
    . '<p class="pay-fine">Use it as the reference on every payment to SalesDesk, whatever you’re paying. It never changes.</p>') ?>

<div class="ui-stats pay-stats">
  <?= sdUiStat(sdPayMoney($owed), 'To pay', $owed ? 'See the invoices below' : 'You’re up to date', $owed ? '#waiting' : null, $owed ? 'amber' : 'green') ?>
  <?= sdUiStat(sdPayMoney($balance), 'Money on your account', $balance ? 'Pays your next invoice by itself' : 'Anything you pay extra waits here') ?>
</div>

<section aria-labelledby="payWaiting">
  <h2 class="ui-section-title" id="waiting"><span id="payWaiting">Invoices to pay</span></h2>
  <?php if (!$items): ?>
  <?= sdUiEmpty('Nothing to pay', 'New invoices show here and are emailed to you.', [], 'fa-solid fa-circle-check', 'done') ?>
  <?php else: ?>
  <?= sdPayItemsHtml($items) ?>
  <?php endif; ?>
</section>

<?= sdUiCard('How to *pay*', sdPayBankHtml(sdAccountNumber($acct))
    . '<p class="pay-fine">Pay by EFT from your banking app. We record payments on weekdays, and you get a receipt by email when we do. One payment can cover several invoices: the oldest is paid first.'
    . ($payNow ? ' You can also pay online: open the invoice and press Pay now.' : '') . '</p>', '', 'pay-how') ?>

<?= sdPayStatementHtml($acct, is_string($_GET['period'] ?? null) ? $_GET['period'] : '12m', $self . '?', $canPrint) ?>
