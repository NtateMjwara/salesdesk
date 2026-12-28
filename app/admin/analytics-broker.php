<?php
/**
 * SalesDesk — Admin: Analytics, one broker (?desk=) (28 Dec 2026, docs/decisions/analytics.md "Admin").
 * The report dealerships see, with the dealerships on the desk for superadmins. includes/analytics_admin.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/analytics_admin.php';

applyCachePolicy('auth');
requireRole('admin');
$a = sdAnAdmin();

$pageContent = sdAnBrokerPage(sdAnAdminWho($a, sdAnPeriodKey($_GET['range'] ?? null)), $_GET);
if ($pageContent === null) {
    $_SESSION['flash_error'] = 'That broker’s desk isn’t on SalesDesk any more.';
    redirect(SD_AN_ADMIN . '-brokers');
}
$pageTitle   = 'Broker analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
require_once '../../views/layout-app.php';
