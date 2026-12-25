<?php
/**
 * SalesDesk — Private cars for a dealership (0072, docs/decisions/private-sellers.md, includes/private_offers.php).
 * Cars private sellers want dealership offers on: make or raise an offer, and after the seller accepts, the seller's
 * details to book an inspection, then "We bought it" / "It fell through". Principals and workspace admins with write
 * access make offers; read-only workspace access can look. The page itself is views/partials/private-dealer.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/car_thumbs.php';
require_once '../../includes/price_context.php';
require_once '../../includes/car_listing.php';      // sdCarFieldOptions()
require_once '../../includes/vehicle_taxonomy.php';
require_once '../../includes/private_offers.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
$ws = requireDealerWorkspace();

$pd = [
    'dealer_id' => (int) $ws['dealer_id'],
    'user_id'   => (int) $_SESSION['user_id'],
    'self'      => '/app/dealer/private-cars',
    'can_write' => !empty($ws['can_write']),
    'can_email' => !empty($ws['can_write']),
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
