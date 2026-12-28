<?php
/**
 * SalesDesk — Sales exec: Payments (0079; includes/account_payments.php).
 * Route: /app/exec/account
 *
 * The exec's own account number, our banking details, their top-up invoices and their statement.
 * Page: views/partials/billing/account-page.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/payments_ui.php';
require_once '../../includes/stitch_payments.php';

applyCachePolicy('auth');
requireExecVerified();

$self = '/app/exec/account';
$acct = sdAccountFor('exec', (int) $_SESSION['user_id']);
if (!$acct) {
    redirect('/app/exec/credit');
}
$canPrint = true;
$payIntro = 'What you pay SalesDesk for your own listing credit.';

ob_start();
require __DIR__ . '/../../views/partials/billing/account-page.php';
$pageContent = ob_get_clean();
$pageTitle   = 'Payments';
$pageStyles  = ['/assets/css/payments.css'];
require_once '../../views/layout-app.php';
