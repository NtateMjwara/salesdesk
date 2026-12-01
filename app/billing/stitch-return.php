<?php
/**
 * SalesDesk — Back from Stitch (0043)
 * Routes:
 *   /app/billing/stitch-return?ref={our payment reference}   after paying a top-up / invoice / commission invoice
 *   /app/billing/stitch-return?checkout={checkout ref}        after approving (or leaving) a monthly debit order
 *   /app/billing/stitch-return?error=1&purpose=…&id=…         the payment couldn't be started
 *
 * Stitch adds ?id=…&status=complete|closed|failed. That query string is never trusted: for a payment SalesDesk asks
 * Stitch itself (sdStitchSyncPayment, which applies it once); for a monthly plan the webhook does the work and the
 * Plan page waits for it.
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
$status = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';

// ── Monthly plan (Stitch Subscriptions) ──
if (is_string($_GET['checkout'] ?? null) && preg_match('/^[0-9a-f\-]{36}$/', $_GET['checkout'])) {
    $st = Database::getInstance()->prepare("SELECT account_type FROM billing_checkouts WHERE m_payment_id = ? AND user_id = ?");
    $st->execute([$_GET['checkout'], $userId]);
    $type = $st->fetchColumn();
    if (!$type) {
        redirect('/app/settings');
    }
    redirect(sdBillingPlanPage((string) $type) . ($status === 'complete'
        ? '?checkout=return&ref=' . rawurlencode($_GET['checkout'])
        : '?checkout=cancelled'));
}

// ── One-off payment ──
$p     = sdStitchPaymentByRef(is_string($_GET['ref'] ?? null) ? $_GET['ref'] : '');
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
    in_array($state, ['started', 'pending'], true) && $status === 'complete' => ['fa-solid fa-hourglass-half', 'Confirming your payment', 'Stitch is confirming it with your bank. This usually takes a moment; you’ll get a notification when it’s done. You won’t be charged twice.', ''],
    in_array($state, ['started', 'pending'], true) => ['fa-solid fa-circle-info', 'Payment not finished', 'Nothing was taken. You can try again, or pay by EFT using the details on the invoice.', ''],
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
