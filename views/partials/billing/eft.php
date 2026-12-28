<?php
/**
 * 0079: "Pay by EFT" on a printable invoice (business invoice, listing credit top-up, commission invoice).
 * Needs: $eftReference (the payer's account number, or the invoice number before 0079). Styles: assets/css/invoice.css.
 */
require_once __DIR__ . '/../../../includes/bank_details.php';
$eftLines = sdBankLines((string) $eftReference); ?>
<section class="inv-pay">
  <h2>Pay by EFT</h2>
  <?php if ($eftLines): ?>
  <dl>
    <?php foreach ($eftLines as $eftK => $eftV): ?>
    <div><dt><?= htmlspecialchars($eftK) ?></dt><dd<?= $eftK === 'Reference' ? ' class="inv-pay__ref"' : '' ?>><?= htmlspecialchars($eftV) ?></dd></div>
    <?php endforeach; ?>
  </dl>
  <p class="inv-pay__note">Use exactly this reference, so we know the payment is yours.</p>
  <?php else: ?>
  <p>Email <a href="mailto:support@salesdesk.co.za">support@salesdesk.co.za</a> for our banking details. Your reference is <strong><?= htmlspecialchars((string) $eftReference) ?></strong>.</p>
  <?php endif; ?>
</section>
