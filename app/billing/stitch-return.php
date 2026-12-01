<?php
/**
 * SalesDesk — Back from Stitch (0043; Stitch Express)
 * Routes:
 *   /app/billing/stitch-return                               after paying, or after saving a card for a monthly plan
 *                                                            (registered with Stitch exactly, so it carries no reference:
 *                                                            the session remembers what this person just started)
 *   /app/billing/stitch-return?ref={our payment reference}   the same, with the reference (older links, tests)
 *   /app/billing/stitch-return?error=1&purpose=…&id=…         the payment couldn't be started
 *
 * Nothing in the query string is trusted: SalesDesk asks Stitch itself (sdStitchSyncPayment applies a payment once;
 * sdStitchSyncCheckout puts an approved subscription on the plan).
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/ui.php';
require_once '../../includes/billing.php';
require_once '../../includes/stitch_payments.php';

applyCachePolicy('auth');
requireLogin();

$userId = (int) $_SESSION['user_id'];

// ── Monthly plan (Stitch card subscription) ──
[$lastKind, $lastRef] = array_pad((array) ($_SESSION['stitch_return'] ?? []), 2, '');
$checkoutRef = is_string($_GET['checkout'] ?? null) ? $_GET['checkout'] : ($lastKind === 'checkout' ? (string) $lastRef : '');
$payRef      = is_string($_GET['ref'] ?? null) ? $_GET['ref'] : ($lastKind === 'payment' ? (string) $lastRef : '');
if ($checkoutRef !== '' && preg_match('/^[0-9a-f\-]{36}$/', $checkoutRef) && $payRef === '') {
    unset($_SESSION['stitch_return']);
    $st = Database::getInstance()->prepare("SELECT * FROM billing_checkouts WHERE m_payment_id = ? AND user_id = ?");
    $st->execute([$checkoutRef, $userId]);
    $checkout = $st->fetch();
    if (!$checkout) {
        redirect('/app/settings');
    }
    $subStatus = sdStitchSyncCheckout($checkout);
    redirect(sdBillingPlanPage((string) $checkout['account_type']) . (in_array($subStatus, ['AUTHORISED', ''], true)
        ? '?checkout=return&ref=' . rawurlencode($checkoutRef)
        : '?checkout=cancelled'));
}

// ── One-off payment ──
$p     = sdStitchPaymentByRef($payRef);
$error = isset($_GET['error']);
if ($p && (int) $p['user_id'] !== $userId) {
    $p = null;
}
$purpose = $p['purpose'] ?? (string) ($_GET['purpose'] ?? '');
$pid     = (int) ($p['purpose_id'] ?? ($_GET['id'] ?? 0));
$tgt     = $purpose !== '' ? sdStitchPayTarget($purpose, $pid) : null;
$back    = $tgt['back'] ?? '/';
$result  = $p ? sdStitchSyncPayment($p) : ($error ? 'error' : 'unknown');
if ($p) {
    $p = sdStitchPaymentByRef((string) $p['external_reference']);   // fresh state
}
$state   = $p['status'] ?? 'unknown';

[$icon, $title, $text, $tone] = match (true) {
    $state === 'complete' && empty($p['error']) => ['fa-solid fa-circle-check', 'Payment received', 'Thank you. ' . match ($purpose) {
        'topup'      => 'The credit is in your account now.',
        'invoice'    => 'Your invoice is paid.',
        'commission' => 'The commission invoice is paid.',
        default      => '',
    }, 'done'],
    $state === 'complete'                       => ['fa-solid fa-circle-info', 'Payment received', 'Thank you. SalesDesk is matching it to your account and will be in touch if anything is needed.', ''],
    in_array($state, ['started', 'pending'], true) => ['fa-solid fa-hourglass-half', 'Payment not confirmed yet', 'If you paid, Stitch confirms it in a moment and you’ll get a notification. If you didn’t finish, nothing was taken: you can try again, or pay by EFT using the details on the invoice.', ''],
    in_array($state, ['cancelled', 'expired'], true) => ['fa-solid fa-circle-info', 'Payment not finished', 'Nothing was taken. You can try again, or pay by EFT using the details on the invoice.', ''],
    $state === 'failed'                         => ['fa-solid fa-circle-exclamation', 'Payment didn’t go through', 'Please try again, or pay by EFT using the details on the invoice.', ''],
    default                                     => ['fa-solid fa-circle-info', $error ? 'Couldn’t start the payment' : 'Payment', $_SESSION['flash_error'] ?? 'Please try again, or pay by EFT using the details on the invoice.', ''],
};
unset($_SESSION['flash_error']);

ob_start();
?>
<?= sdUiPageHeader('Payment', $tgt['label'] ?? '') ?>
<?= sdUiEmpty($title, $text, [[$state === 'complete' ? 'Done' : 'Back to the invoice', $back, 'primary']], $icon, $tone) ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = $title;
require_once '../../views/layout-app.php';
