<?php
/**
 * SalesDesk — Business invoice (printable)  (hybrid business billing, 0026)
 * Route: /app/billing/invoice?id={invoice id}
 *
 * A clean, print-ready page for one monthly business invoice. Seen by
 * superadmins, and by the principal / owner of a dealership in the
 * invoiced business (sdInvoiceViewable). Prices exclude VAT.
 *
 * Styles: assets/css/invoice.css. Script: assets/js/invoice.js (Print).
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/assets.php';
require_once '../../includes/invoicing.php';

applyCachePolicy('auth');
requireLogin();

$userId = (int) $_SESSION['user_id'];
$role   = (string) ($_SESSION['user_role'] ?? '');
$inv    = sdInvoice((int) ($_GET['id'] ?? 0));
if (!$inv || !sdInvoiceViewable($inv, $userId, $role)) {
    http_response_code(404);
    exit('Invoice not found.');
}

$e       = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$order   = sdInvoiceIsOrder($inv);   // 0079: the plan starts when this is paid
$got     = $inv['status'] === 'open' ? sdItemReceived('invoice', (int) $inv['id']) : 0;
$money   = static fn (int $c): string => 'R ' . number_format($c / 100, 2, '.', ',');
$status  = sdInvoiceStatusLabel($inv);
$back    = $role === 'admin' ? '/app/admin/plans#invoices' : '/app/dealer/plan';
$company = sdBankHolder();
?><!DOCTYPE html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Invoice <?= $e($inv['invoice_number']) ?> | SalesDesk</title>
  <link rel="icon" href="/assets/img/brand/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/invoice.css') ?>">
</head>
<body>
  <nav class="inv-bar" aria-label="Invoice actions">
    <a class="inv-bar__back" href="<?= $e($back) ?>">← Back</a>
    <button class="inv-bar__print" type="button" data-print>Print or save as PDF</button>
  </nav>

  <main class="inv-page">
    <header class="inv-head">
      <img class="inv-logo" src="/assets/img/brand/salesdesk-logo-ink-transparent.png" alt="SalesDesk" width="180">
      <div class="inv-title">
        <h1>Invoice</h1>
        <p class="inv-num"><?= $e($inv['invoice_number']) ?></p>
        <span class="inv-status inv-status--<?= strtolower($e($status)) ?>"><?= $e($status) ?></span>
      </div>
    </header>

    <section class="inv-parties">
      <div>
        <h2>From</h2>
        <p><strong><?= $e($company) ?></strong><br>salesdesk.co.za</p>
      </div>
      <div>
        <h2>Billed to</h2>
        <p><strong><?= $e($inv['billed_to']) ?></strong></p>
      </div>
      <div>
        <h2>Dates</h2>
        <p>Issued <?= $e(date('j M Y', strtotime((string) $inv['issued_at']))) ?><br>
           Due <?= $e(date('j M Y', strtotime((string) $inv['due_at']))) ?>
           <?php if ($inv['status'] === 'paid' && $inv['paid_at']): ?><br>Paid <?= $e(date('j M Y', strtotime((string) $inv['paid_at']))) ?><?php endif; ?></p>
      </div>
    </section>

    <table class="inv-lines">
      <thead><tr><th scope="col">Description</th><th scope="col">Period</th><th scope="col" class="num">Amount</th></tr></thead>
      <tbody>
        <tr>
          <td>SalesDesk <?= $e($inv['plan_name']) ?> business plan (monthly)<?php if ((int) ($inv['included_credits'] ?? 0) > 0): ?><br><span class="inv-sub">Includes <?= $e(number_format((int) $inv['included_credits'], 0, '.', ' ')) ?> listing credits</span><?php endif; ?></td>
          <td><?php if ($order): ?>One month from the day it’s paid<?php else: ?><?= $e(date('j M Y', strtotime((string) $inv['period_start']))) ?> – <?= $e(date('j M Y', strtotime($inv['period_end'] . ' -1 day'))) ?><?php endif; ?></td>
          <td class="num"><?= $e($money((int) $inv['amount_cents'])) ?></td>
        </tr>
      </tbody>
      <tfoot>
        <?php if ($got > 0): ?><tr class="inv-got"><th scope="row" colspan="2">Already received</th><td class="num">− <?= $e($money($got)) ?></td></tr><?php endif; ?>
        <tr><th scope="row" colspan="2">Total due</th><td class="num"><?= $e($money($inv['status'] === 'open' ? (int) $inv['amount_cents'] - $got : 0)) ?></td></tr>
      </tfoot>
    </table>
    <p class="inv-vat">Prices exclude VAT. SalesDesk is not registered for VAT.</p>

    <?php if ($inv['status'] === 'open'): ?>
    <?php $payPurpose = 'invoice'; $payId = (int) $inv['id']; $payAmountCents = (int) $inv['amount_cents'] - $got;
          require __DIR__ . '/../../views/partials/billing/pay-online.php';   /* 0043 */ ?>
    <?php $eftReference = sdPayReference('organization', (int) $inv['organization_id'], (string) $inv['invoice_number']);
          require __DIR__ . '/../../views/partials/billing/eft.php';   /* 0079 */ ?>
    <?php if ($order): ?><p class="inv-note">Your plan starts the day the payment arrives. Nothing is owed if you change your mind before then.</p><?php endif; ?>
    <?php elseif ($inv['status'] === 'paid'): ?>
    <p class="inv-note">Paid — thank you.<?= $inv['paid_reference'] ? ' Reference: ' . $e($inv['paid_reference']) . '.' : '' ?></p>
    <?php else: ?>
    <p class="inv-note">This invoice was cancelled<?= $inv['void_reason'] ? ': ' . $e($inv['void_reason']) : '' ?>. Nothing is owed on it.</p>
    <?php endif; ?>
  </main>
  <script src="<?= sdAsset('/assets/js/invoice.js') ?>" defer></script>
</body>
</html>
