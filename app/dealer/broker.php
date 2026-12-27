<?php
/**
 * SalesDesk — Dealer: one broker's analytics (?desk=), the whole desk or our cars on it (0074; Sfiso, 27 Dec 2026).
 * includes/analytics_brokers.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/analytics_brokers.php';

applyCachePolicy('auth');
$ws  = requireDealerWorkspace();
$who = ['role' => 'dealer', 'dealer' => (int) $ws['dealer_id'], 'exec' => null, 'base' => '/app/dealer', 'can_place' => !empty($ws['can_write'])];

$pageContent = sdAnBrokerPage($who, $_GET);
if ($pageContent === null) {
    $_SESSION['flash_error'] = 'That broker’s desk isn’t on SalesDesk any more.';
    redirect('/app/dealer/brokers');
}
$pageTitle   = 'Broker analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
require_once '../../views/layout-app.php';
