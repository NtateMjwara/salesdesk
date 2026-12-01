<?php
/**
 * SalesDesk — Start an online payment through Stitch (0043)
 * Route: POST /app/billing/stitch-pay   (purpose = topup | invoice | commission, id)
 *
 * Checks the signed-in person may pay it, then sends them to Stitch's payment page (includes/stitch_payments.php).
 *   topup       the account's billing contacts or the person who asked for it (sdCreditTopupViewable)
 *   invoice     the principal / owner of a dealership in the invoiced business (sdInvoiceViewable)
 *   commission  a dealer with write access to the dealership that owes it
 * SalesDesk staff don't pay on a customer's behalf.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/stitch_payments.php';

applyCachePolicy('auth');
requireLogin();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}
validateCSRF();

$userId  = (int) $_SESSION['user_id'];
$role    = (string) ($_SESSION['user_role'] ?? '');
$purpose = (string) ($_POST['purpose'] ?? '');
$id      = (int) ($_POST['id'] ?? 0);
$tgt     = sdStitchPayTarget($purpose, $id);
$back    = $tgt['back'] ?: '/';

$allowed = false;
if ($role !== 'admin' && $tgt['row']) {
    if ($purpose === 'topup') {
        require_once '../../includes/credit.php';
        $allowed = sdCreditTopupViewable($tgt['row'], $userId);
    } elseif ($purpose === 'invoice') {
        require_once '../../includes/invoicing.php';
        $allowed = sdInvoiceViewable($tgt['row'], $userId, $role);
    } elseif ($purpose === 'commission' && $role === 'dealer') {
        require_once '../../includes/dealer_context.php';
        $ctx     = sdResolveDealerAccess($userId, 'dealer', (int) $tgt['row']['dealer_id']);
        $allowed = $ctx && (int) $ctx['dealer_id'] === (int) $tgt['row']['dealer_id'] && !empty($ctx['can_write']);
    }
}
if (!$allowed) {
    http_response_code(404);
    exit('Not found.');
}

[$ok, $msg, $url] = sdStitchStartPayment($purpose, $id, $userId);
if (!$ok || !$url) {
    $_SESSION['flash_error'] = $msg;
    redirect('/app/billing/stitch-return?error=1&purpose=' . rawurlencode($purpose) . '&id=' . $id);
}
header('Location: ' . $url, true, 303);   // Stitch's payment page
exit;
