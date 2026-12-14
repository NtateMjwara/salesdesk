<?php
/**
 * SalesDesk — Printable push credit invoice (paid distribution step 3, 0040).
 * Route: /app/billing/topup?id=N
 *
 * Shown to the account's billing contacts, the person who asked for the top-up, and superadmins
 * (sdCreditTopupViewable). Prices exclude VAT. Styles: assets/css/invoice.css. Script: assets/js/invoice.js (Print).
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/assets.php';
require_once '../../includes/credit.php';

applyCachePolicy('auth');
requireLogin();

$userId = (int) $_SESSION['user_id'];
$role   = (string) ($_SESSION['user_role'] ?? '');
$t      = sdCreditTopup((int) ($_GET['id'] ?? 0));
if (!$t || !sdCreditTopupViewable($t, $userId)) {
    http_response_code(404);
    exit('Invoice not found.');
}

$e       = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$money   = static fn (int $c): string => 'R ' . number_format($c / 100, 2, '.', ',');
$status  = ['awaiting' => 'Open', 'paid' => 'Paid', 'cancelled' => 'Void'][$t['status']] ?? 'Open';
$back    = $role === 'admin' ? '/app/admin/credit' : ($role === 'sales_exec' ? '/app/exec/credit' : '/app/dealer/credit');
$company = getPlatformConfig('salesdesk_bank_holder', 'SalesDesk (Pty) Ltd');
$feeCents = (int) ($t['fee_cents'] ?? 0);
?><!DOCTYPE html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Invoice <?= $e($t['invoice_number']) ?> | SalesDesk</title>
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
        <p class="inv-num"><?= $e($t['invoice_number']) ?></p>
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
        <p><strong><?= $e($t['billed_to']) ?></strong></p>
      </div>
      <div>
        <h2>Dates</h2>
        <p>Issued <?= $e(date('j M Y', strtotime((string) $t['requested_at']))) ?><br>
           Due <?= $e(date('j M Y', strtotime((string) $t['due_at']))) ?>
           <?php if ($t['status'] === 'paid' && $t['paid_at']): ?><br>Paid <?= $e(date('j M Y', strtotime((string) $t['paid_at']))) ?><?php endif; ?></p>
      </div>
    </section>

    <table class="inv-lines">
      <thead><tr><th scope="col">Description</th><th scope="col">Type</th><th scope="col" class="num">Amount</th></tr></thead>
      <tbody>
        <tr>
          <td>SalesDesk listing credit<?= $feeCents > 0 ? ': ' . $e(sdCreditsText((int) $t['amount_cents'])) : '' ?></td>
          <td>Prepaid credit (no expiry; unused credit refundable on request within 7 days of payment)</td>
          <td class="num"><?= $e($money((int) $t['amount_cents'])) ?></td>
        </tr>
        <?php if ($feeCents > 0): /* new pricing (0052): the plan's top-up fee */ ?>
        <tr>
          <td>Top-up fee</td>
          <td><?= (int) ($t['fee_pct'] ?? 0) ?>% on your plan</td>
          <td class="num"><?= $e($money($feeCents)) ?></td>
        </tr>
        <?php endif; ?>
      </tbody>
      <tfoot>
        <tr><th scope="row" colspan="2">Total due</th><td class="num"><?= $e($money($t['status'] === 'awaiting' ? sdCreditTopupTotal($t) : 0)) ?></td></tr>
      </tfoot>
    </table>
    <p class="inv-vat">Prices exclude VAT. SalesDesk is not registered for VAT.</p>

    <?php if ($t['status'] === 'awaiting'): ?>
    <?php $payPurpose = 'topup'; $payId = (int) $t['id']; $payAmountCents = sdCreditTopupTotal($t);
          require __DIR__ . '/../../views/partials/billing/pay-online.php';   /* 0043 */ ?>
    <section class="inv-pay">
      <h2>Pay by EFT</h2>
      <dl>
        <div><dt>Bank</dt><dd><?= $e(getPlatformConfig('salesdesk_bank_name', 'FNB')) ?></dd></div>
        <div><dt>Account holder</dt><dd><?= $e($company) ?></dd></div>
        <div><dt>Account number</dt><dd><?= $e(getPlatformConfig('salesdesk_bank_account', '62000000000')) ?></dd></div>
        <div><dt>Branch code</dt><dd><?= $e(getPlatformConfig('salesdesk_bank_branch', '250655')) ?></dd></div>
        <div><dt>Reference</dt><dd><strong><?= $e($t['invoice_number']) ?></strong></dd></div>
      </dl>
    </section>
    <p class="inv-note">The credit is added to your account when the payment arrives.</p>
    <?php elseif ($t['status'] === 'paid'): ?>
    <p class="inv-note">Paid, thank you. The credit has been added.<?= $t['paid_reference'] ? ' Reference: ' . $e($t['paid_reference']) . '.' : '' ?></p>
    <?php else: ?>
    <p class="inv-note">This invoice was cancelled<?= $t['cancel_reason'] ? ': ' . $e($t['cancel_reason']) : '' ?>. Nothing is owed on it.</p>
    <?php endif; ?>
  </main>
  <script src="<?= sdAsset('/assets/js/invoice.js') ?>" defer></script>
</body>
</html>
