<?php
/**
 * Business networks retired (new pricing, phase 6): what /app/broker/networks and /app/dealer/network show once the new
 * pricing is live (sdNetworksRetired()). Old links and bookmarks keep working; nothing can be changed (a POST is turned
 * away with a message). Past records stay in the database.
 *
 * Expects $retiredFor = 'broker' | 'dealer' and $self (the page's path). Renders the page and exits.
 */
require_once __DIR__ . '/../../includes/ui.php';
require_once __DIR__ . '/../../includes/org_membership.php';   // SD_NETWORKS_RETIRED_MSG

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $_SESSION['flash_error'] = SD_NETWORKS_RETIRED_MSG;
    redirect($self);
}

$pushOn = sdPushLaunched();
ob_start();
if ($retiredFor === 'dealer') {
    echo sdUiPageHeader('Your *network*', 'Brokers who shared your cars as part of your business.');
    echo sdUiEmpty('Business networks have been retired',
        'Every broker can now list any of your cars, and you put cars on the desks you choose with paid listings. Network-only marks and the network bonus are off. Leads that already carry a network bonus keep it.',
        array_values(array_filter([$pushOn ? ['Paid listings', '/app/dealer/push'] : null, ['Your cars', '/app/dealer/inventory', 'secondary']])),
        'fa-solid fa-people-group');
} else {
    echo sdUiPageHeader('My *networks*', 'Dealership and brand networks you belonged to.');
    echo sdUiEmpty('Business networks have been retired',
        'You no longer need to join a network: every car on SalesDesk is open to you, and dealerships can pay to put their cars on your desk. Your commission is always paid to you in full, and leads that already carry a network bonus keep it.',
        array_values(array_filter([['Marketplace', '/app/broker/inventory'], $pushOn ? ['Paid listings', '/app/broker/pushes', 'secondary'] : null])),
        'fa-solid fa-people-group');
}
$pageContent = ob_get_clean();
$pageTitle   = $retiredFor === 'dealer' ? 'Network' : 'My networks';
require __DIR__ . '/../layout-app.php';
exit;
