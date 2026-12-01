<?php
/**
 * SalesDesk — Commission invoice (printable, with Pay now)  (0043)
 * Route: /app/billing/commission?id={commission id}
 *
 * The invoice a dealership is emailed when it closes a sale (sendDealerCommissionInvoice), as a page: what's owed,
 * the EFT details, and "Pay now" through Stitch. Seen by the dealer (principal, or the business owner for any of the
 * business's dealerships) and by superadmins. Prices exclude VAT.
 *
 * Styles: assets/css/invoice.css. Script: assets/js/invoice.js (Print).
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/assets.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/stitch_payments.php';

applyCachePolicy('auth');
requireLogin();

$userId = (int) $_SESSION['user_id'];
$role   = (string) ($_SESSION['user_role'] ?? '');
$c      = getCommissionById((int) ($_GET['id'] ?? 0));
$ok     = false;
if ($c) {
    if ($role === 'admin') {
        $ok = isSuperadmin($userId);
    } elseif ($role === 'dealer') {
        $ctx = sdResolveDealerAccess($userId, 'dealer', (int) $c['dealer_id']);
        $ok  = $ctx && (int) $ctx['dealer_id'] === (int) $c['dealer_id'];
    }
}
if (!$ok || (function_exists('sdPhase3Ready') && sdPhase3Ready() && ($c['dealer_confirmation'] ?? '') === 'pending')) {
    http_response_code(404);
    exit('Invoice not found.');
}

$e        = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$money    = static fn (int $cents): string => 'R ' . number_format($cents / 100, 2, '.', ',');
$cents    = (int) round(((float) $c['gross_amount']) * 100);
$num      = sdCommissionInvoiceNumber($c);
$paid     = !empty($c['dealer_paid_at']) || ($c['broker_id'] === null && $c['status'] === 'paid');
$status   = $paid ? 'Paid' : 'Open';
$back     = $role === 'admin' ? '/app/admin/payouts' : '/app/dealer/leads';
$company  = getPlatformConfig('salesdesk_bank_holder', 'SalesDesk (Pty) Ltd');
$car      = trim($c['car_year'] . ' ' . $c['car_make'] . ' ' . $c['car_model']);
?><!DOCTYPE html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Invoice <?= $e($num) ?> | SalesDesk</title>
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
        <p class="inv-num"><?= $e($num) ?></p>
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
        <p><strong><?= $e($c['dealer_company']) ?></strong></p>
      </div>
      <div>
        <h2>Dates</h2>
        <p>Issued <?= $e(date('j M Y', strtotime((string) $c['created_at']))) ?><br>
           Due <?= $e(date('j M Y', strtotime((string) $c['created_at'] . ' +7 days'))) ?>
           <?php if (!empty($c['dealer_paid_at'])): ?><br>Paid <?= $e(date('j M Y', strtotime((string) $c['dealer_paid_at']))) ?><?php endif; ?></p>
      </div>
    </section>

    <table class="inv-lines">
      <thead><tr><th scope="col">Description</th><th scope="col">Sale</th><th scope="col" class="num">Amount</th></tr></thead>
      <tbody>
        <tr>
          <td><?= $c['broker_id'] === null ? 'SalesDesk sales commission' : 'Sales commission (broker via SalesDesk)' ?></td>
          <td><?= $e($car) ?><br><span class="inv-sub">Lead <?= $e(substr((string) $c['lead_uuid'], 0, 8)) ?></span></td>
          <td class="num"><?= $e($money($cents)) ?></td>
        </tr>
      </tbody>
      <tfoot>
        <tr><th scope="row" colspan="2">Total due</th><td class="num"><?= $e($money($paid ? 0 : $cents)) ?></td></tr>
      </tfoot>
    </table>
    <p class="inv-vat">Prices exclude VAT. SalesDesk is not registered for VAT.</p>

    <?php if (!$paid): ?>
    <?php $payPurpose = 'commission'; $payId = (int) $c['id']; $payAmountCents = $cents;
          require __DIR__ . '/../../views/partials/billing/pay-online.php'; ?>
    <section class="inv-pay">
      <h2>Pay by EFT</h2>
      <dl>
        <div><dt>Bank</dt><dd><?= $e(getPlatformConfig('salesdesk_bank_name', 'FNB')) ?></dd></div>
        <div><dt>Account holder</dt><dd><?= $e($company) ?></dd></div>
        <div><dt>Account number</dt><dd><?= $e(getPlatformConfig('salesdesk_bank_account', '62000000000')) ?></dd></div>
        <div><dt>Branch code</dt><dd><?= $e(getPlatformConfig('salesdesk_bank_branch', '250655')) ?></dd></div>
        <div><dt>Reference</dt><dd><strong><?= $e($num) ?></strong></dd></div>
      </dl>
    </section>
    <p class="inv-note">Payment is due within 7 days. Questions? accounts@salesdesk.co.za</p>
    <?php else: ?>
    <p class="inv-note">Paid, thank you.<?= !empty($c['dealer_paid_reference']) ? ' Reference: ' . $e($c['dealer_paid_reference']) . '.' : '' ?></p>
    <?php endif; ?>
  </main>
  <script src="<?= sdAsset('/assets/js/invoice.js') ?>" defer></script>
</body>
</html>
