<?php
/**
 * SalesDesk — Admin: Analytics, overview (28 Dec 2026, docs/decisions/analytics.md "Admin").
 * All of SalesDesk for a superadmin; the dealerships they manage for any other admin. includes/analytics_admin.php.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/analytics_admin.php';

applyCachePolicy('auth');
requireRole('admin');
$a = sdAnAdmin();

$pageContent = sdAnAdminOverview($a, $_GET);
$pageTitle   = 'Analytics';
$pageStyles  = ['/assets/css/analytics.css'];
$pageScripts = ['/assets/js/analytics.js'];
require_once '../../views/layout-app.php';
