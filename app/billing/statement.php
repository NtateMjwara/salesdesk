<?php
/**
 * SalesDesk — Statement of account (printable) (0079).
 * Route: /app/billing/statement?n=DL4827153&period=3m|12m|all
 *
 * Seen by the account's billing contacts (sdAccountViewable) and superadmins. Prices exclude VAT.
 * Styles: assets/css/invoice.css. Script: assets/js/invoice.js (Print).
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/assets.php';
require_once '../../includes/account_payments.php';

applyCachePolicy('auth');
requireLogin();

$acct = sdAccountByNumber(is_string($_GET['n'] ?? null) ? $_GET['n'] : '');
if (!$acct || $acct['owner_type'] === 'broker' || !sdAccountViewable($acct, (int) $_SESSION['user_id'])) {
    http_response_code(404);
    exit('Statement not found.');
}
$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$money  = static fn(int $c): string => ($c < 0 ? '− ' : '') . 'R ' . number_format(abs($c) / 100, 2, '.', ',');
$period = is_string($_GET['period'] ?? null) && isset(SD_STATEMENT_PERIODS[$_GET['period']]) ? $_GET['period'] : '12m';
$from   = sdStatementFrom($period);
$s      = sdAccountStatement($acct, $from);
$n      = sdAccountNumber($acct);
$back   = ($_SESSION['user_role'] ?? '') === 'admin' ? '/app/admin/payments-account?n=' . $n : sdAccountPage($acct);
?><!DOCTYPE html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Statement <?= $e($n) ?> | SalesDesk</title>
  <link rel="icon" href="/assets/img/brand/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/invoice.css') ?>">
</head>
<body>
  <nav class="inv-bar" aria-label="Statement actions">
    <a class="inv-bar__back" href="<?= $e($back) ?>">← Back</a>
    <button class="inv-bar__print" type="button" data-print>Print or save as PDF</button>
  </nav>

  <main class="inv-page">
    <header class="inv-head">
      <img class="inv-logo" src="/assets/img/brand/salesdesk-logo-ink-transparent.png" alt="SalesDesk" width="180">
      <div class="inv-title">
        <h1>Statement</h1>
        <p class="inv-num"><?= $e($n) ?></p>
      </div>
    </header>

    <section class="inv-parties">
      <div><h2>From</h2><p><strong><?= $e(sdBankHolder()) ?></strong><br>salesdesk.co.za</p></div>
      <div><h2>Account</h2><p><strong><?= $e(sdAccountOwnerName($acct)) ?></strong><br><?= $e($n) ?></p></div>
      <div><h2>Period</h2><p><?= $from ? $e(date('j M Y', strtotime($from))) . ' to ' . date('j M Y') : 'Everything up to ' . date('j M Y') ?></p></div>
    </section>

    <div class="inv-scroll">
    <table class="inv-lines">
      <thead><tr><th scope="col">Date</th><th scope="col">Description</th><th scope="col" class="num">Invoiced</th><th scope="col" class="num">Paid</th><th scope="col" class="num">Balance</th></tr></thead>
      <tbody>
        <?php if ($from): ?><tr><td><?= date('j M Y', strtotime($from)) ?></td><td>Balance brought forward</td><td class="num"></td><td class="num"></td><td class="num"><?= $e($money(-$s['opening'])) ?></td></tr><?php endif; ?>
        <?php foreach ($s['lines'] as $l): ?>
        <tr><td><?= date('j M Y', strtotime($l['date'])) ?></td>
          <td><?= $e($l['text']) ?><?php if ($l['ref'] !== ''): ?><br><span class="inv-sub"><?= $e($l['ref']) ?></span><?php endif; ?></td>
          <td class="num"><?= $l['debit'] ? $e($money($l['debit'])) : '' ?></td><td class="num"><?= $l['credit'] ? $e($money($l['credit'])) : '' ?></td><td class="num"><?= $e($money(-$l['balance'])) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$s['lines']): ?><tr><td colspan="5">No invoices or payments in this period.</td></tr><?php endif; ?>
      </tbody>
      <tfoot><tr><th scope="row" colspan="4"><?= $s['closing'] > 0 ? 'In credit' : 'To pay' ?></th><td class="num"><?= $e($money(abs($s['closing']))) ?></td></tr></tfoot>
    </table>
    </div>
    <p class="inv-vat">Prices exclude VAT. SalesDesk is not registered for VAT. A balance with a minus sign is money in your favour. Orders you haven’t paid for yet aren’t included, because nothing is owed on them.</p>

    <?php if ($s['closing'] < 0) { $eftReference = $n; require __DIR__ . '/../../views/partials/billing/eft.php'; } ?>
  </main>
  <script src="<?= sdAsset('/assets/js/invoice.js') ?>" defer></script>
</body>
</html>
