<?php
/**
 * SalesDesk — Private cars for a sales exec (0072, docs/decisions/private-sellers.md, includes/private_offers.php).
 * The same page as the dealership's (views/partials/private-dealer.php): a verified exec makes offers for their
 * dealership, and sees every offer the dealership made. The daily email setting stays with the dealership.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/car_thumbs.php';
require_once '../../includes/price_context.php';
require_once '../../includes/car_listing.php';      // sdCarFieldOptions()
require_once '../../includes/vehicle_taxonomy.php';
require_once '../../includes/private_offers.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
$exec = requireExecVerified();

$pd = [
    'dealer_id' => (int) $exec['dealer_id'],
    'user_id'   => (int) $_SESSION['user_id'],
    'self'      => '/app/exec/private-cars',
    'can_write' => true,
    'can_email' => false,
];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    redirect(sdPrivateDealerHandlePost($pd));
}

$pageTitle  = 'Private cars';
$pageStyles = ['/assets/css/crm.css', '/assets/css/client-locks.css', '/assets/css/private-cars.css'];
ob_start();
require __DIR__ . '/../../views/partials/private-dealer.php';
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
