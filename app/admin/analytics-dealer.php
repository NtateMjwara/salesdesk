<?php
/**
 * SalesDesk — Admin: Analytics, one dealership (?id=) (28 Dec 2026, docs/decisions/analytics.md "Admin").
 * The report on its own Analytics page. includes/analytics_admin.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/analytics_admin.php';

applyCachePolicy('auth');
requireRole('admin');
$a = sdAnAdmin();

$pageContent = sdAnAdminDealerPage($a, $_GET);
if ($pageContent === null) {
    $_SESSION['flash_error'] = 'That dealership was not found, or you don’t manage it.';
    redirect(SD_AN_ADMIN . '-dealers');
}
$pageTitle   = 'Dealership analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
require_once '../../views/layout-app.php';
