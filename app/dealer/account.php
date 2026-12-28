<?php
/**
 * SalesDesk — Dealer: Payments (0079; includes/account_payments.php).
 * Route: /app/dealer/account
 *
 * The business's account number, our banking details, what it has to pay (plan, top-ups, commission invoices of all its
 * dealerships) and its statement. Everyone in the workspace can see it, like the Plan page; the printable statement is
 * for the people who hear about billing. Page: views/partials/billing/account-page.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/business.php';
require_once '../../includes/billing.php';
require_once '../../includes/payments_ui.php';
require_once '../../includes/stitch_payments.php';

applyCachePolicy('auth');
$ws = requireDealerWorkspace();

$self  = '/app/dealer/account';
$orgId = (int) (sdDealerOrgId((int) $ws['dealer_id']) ?? 0);
$acct  = sdAccountFor('organization', $orgId);
if (!$acct) {
    redirect('/app/dealer/plan');
}
$canPrint = sdAccountViewable($acct, (int) $_SESSION['user_id']);
$payIntro = 'What ' . sdAccountOwnerName($acct) . ' pays SalesDesk: its plan, listing credit and commission invoices.';

ob_start();
require __DIR__ . '/../../views/partials/billing/account-page.php';
$pageContent = ob_get_clean();
$pageTitle   = 'Payments';
$pageStyles  = ['/assets/css/payments.css'];
require_once '../../views/layout-app.php';
