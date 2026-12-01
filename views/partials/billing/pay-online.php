<?php
/**
 * 0043: "Pay now" through Stitch on a printable invoice (push credit top-up, Enterprise invoice, commission invoice).
 * Needs: $payPurpose ('topup' | 'invoice' | 'commission'), $payId (int), $payAmountCents (int).
 * Shown only when Stitch is set up; EFT details stay on the invoice either way. Styles: assets/css/invoice.css.
 */
if (!function_exists('sdStitchPaymentsOn')) {
    require_once __DIR__ . '/../../../includes/stitch_payments.php';
}
if (!function_exists('csrf_hidden_field')) {
    require_once __DIR__ . '/../../../includes/csrf.php';
}
if (sdStitchPaymentsOn() && ($_SESSION['user_role'] ?? '') !== 'admin'):   // customers pay; SalesDesk staff don't
    $payLast = sdStitchLatestPayment($payPurpose, (int) $payId);
    $payBusy = $payLast && in_array($payLast['status'], ['started', 'pending'], true) && strtotime((string) $payLast['created_at']) > time() - 3600; ?>
<section class="inv-online" aria-labelledby="invOnlineTitle">
  <div>
    <h2 id="invOnlineTitle">Pay online</h2>
    <p>Pay <?= htmlspecialchars('R ' . number_format($payAmountCents / 100, 2, '.', ',')) ?> now online, securely through Stitch (card, or another way Stitch offers you). It’s marked paid straight away.</p>
    <?php if ($payBusy): ?><p class="inv-online__note">You started a payment a few minutes ago. If you finished it, it’s confirmed shortly; you won’t be charged twice.</p><?php endif; ?>
  </div>
  <form method="post" action="/app/billing/stitch-pay">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="purpose" value="<?= htmlspecialchars($payPurpose) ?>">
    <input type="hidden" name="id" value="<?= (int) $payId ?>">
    <button class="inv-online__btn" type="submit">Pay now</button>
  </form>
</section>
<?php endif; ?>
