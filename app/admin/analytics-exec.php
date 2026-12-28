<?php
/**
 * SalesDesk — Admin: Analytics, one sales exec (?id=) (28 Dec 2026, docs/decisions/analytics.md "Admin").
 * The report on their own Analytics page. includes/analytics_admin.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/analytics_admin.php';

applyCachePolicy('auth');
requireRole('admin');
$a = sdAnAdmin();

$pageContent = sdAnAdminExecPage($a, $_GET);
if ($pageContent === null) {
    $_SESSION['flash_error'] = 'That sales exec was not found, or you don’t manage their dealership.';
    redirect(SD_AN_ADMIN . '-execs');
}
$pageTitle   = 'Sales exec analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
require_once '../../views/layout-app.php';
