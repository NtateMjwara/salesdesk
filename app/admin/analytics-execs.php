<?php
/**
 * SalesDesk — Admin: Analytics, sales execs (28 Dec 2026, docs/decisions/analytics.md "Admin").
 * Every exec's figures; other admins see the execs of dealerships they manage. includes/analytics_admin.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/analytics_admin.php';

applyCachePolicy('auth');
requireRole('admin');
$a = sdAnAdmin();

$pageContent = sdAnAdminExecsPage($a, $_GET);
$pageTitle   = 'Sales exec analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
require_once '../../views/layout-app.php';
